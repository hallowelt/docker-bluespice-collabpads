<?php

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.NotMatch
// Kept in one file, so that it can be copied into a running backend container as it is.

/**
 * Session simulator: database load of CollabPads backend nodes with users editing.
 *
 * Produces the database traffic of one or more backend nodes serving editing
 * sessions, without WebSockets, rebasing or a wiki. It uses the backend's own
 * SqlSessionStore and ChangeWriter, so the SQL statements, transactions and
 * batching are exactly those of the backend; only the users are simulated.
 *
 * Every node is a separate process with its own connection and node ID and
 * follows bin/server.php and SessionManager:
 *  - first join of a session: findSession, createSession, claimSession, getHistoryLength,
 *    (getChangeStartAtOrBefore), loadHistory, loadAuthors, loadContributorIds
 *  - every join: insertAuthor for a new author; initDoc reads history that is not in
 *    memory any more; the client's changeAuthor queues an author update
 *  - users type (Poisson), submissions throttled to one per 250 ms per user like
 *    ve.dm.SurfaceSynchronizer; each submission is one change row of 1..n transactions
 *  - write-behind flush every flush interval: one transaction with the fencing
 *    SELECT ... FOR UPDATE and multi-row INSERTs, then author updates
 *  - lease renewal every lease/3 seconds, idle unload (release) every 10 seconds
 *  - sessions end after their lifetime: saved (deleteSession) or left (unloaded once idle,
 *    later reopened with its history)
 *
 * Writes only rows with its own wiki ID, by default into tables with the prefix
 * "cpsim_", and deletes its rows at the end.
 *
 * Run with --help for the options.
 */

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Bench;

use MediaWiki\Extension\CollabPads\Backend\Db\ConnectionFactory;
use MediaWiki\Extension\CollabPads\Backend\Db\DbConfig;
use MediaWiki\Extension\CollabPads\Backend\Db\Migrator;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Model\Transaction;
use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;
use MediaWiki\Extension\CollabPads\Backend\Storage\ChangeWriter;
use MediaWiki\Extension\CollabPads\Backend\Storage\ISessionStore;
use MediaWiki\Extension\CollabPads\Backend\Storage\PendingChange;
use MediaWiki\Extension\CollabPads\Backend\Storage\SqlSessionStore;
use PDO;
use Psr\Log\AbstractLogger;
use Throwable;

// Before the classes below, which implement interfaces of the backend.
// Inside the backend container, the script may be copied anywhere
foreach ( [
	dirname( __DIR__, 2 ) . '/vendor/autoload.php',
	getcwd() . '/vendor/autoload.php',
	'/usr/src/CollabpadsBackend/vendor/autoload.php',
] as $autoload ) {
	if ( is_file( $autoload ) ) {
		require_once $autoload;
		break;
	}
}
if ( !class_exists( SqlSessionStore::class ) ) {
	fwrite( STDERR, "Backend autoloader not found: run from the backend directory\n" );
	exit( 2 );
}

/**
 * Latency histogram with logarithmic buckets (~2.5 % resolution), mergeable across processes
 */
class Histogram {
	private const BASE = 1.05;
	private const MIN_MS = 0.01;

	/** @var int[] bucket => count */
	public array $buckets = [];
	/** @var int */
	public int $count = 0;
	/** @var float */
	public float $sum = 0.0;
	/** @var float */
	public float $max = 0.0;

	/**
	 * @param float $ms
	 */
	public function add( float $ms ): void {
		$bucket = $ms <= self::MIN_MS ? 0 : (int)ceil( log( $ms / self::MIN_MS ) / log( self::BASE ) );
		$this->buckets[$bucket] = ( $this->buckets[$bucket] ?? 0 ) + 1;
		$this->count++;
		$this->sum += $ms;
		$this->max = max( $this->max, $ms );
	}

	/**
	 * @param array $data As toArray() returns it
	 */
	public function merge( array $data ): void {
		foreach ( $data['b'] as $bucket => $count ) {
			$this->buckets[(int)$bucket] = ( $this->buckets[(int)$bucket] ?? 0 ) + $count;
		}
		$this->count += $data['n'];
		$this->sum += $data['s'];
		$this->max = max( $this->max, $data['m'] );
	}

	/**
	 * @param float $p 0..100
	 * @return float Upper bound of the bucket, at most the maximum
	 */
	public function percentile( float $p ): float {
		if ( !$this->count ) {
			return 0.0;
		}
		ksort( $this->buckets );
		$rank = max( 1, (int)ceil( $p / 100 * $this->count ) );
		$seen = 0;
		foreach ( $this->buckets as $bucket => $count ) {
			$seen += $count;
			if ( $seen >= $rank ) {
				return min( $this->max, self::MIN_MS * self::BASE ** $bucket );
			}
		}
		return $this->max;
	}

	/**
	 * @return float
	 */
	public function avg(): float {
		return $this->count ? $this->sum / $this->count : 0.0;
	}

	/**
	 * @return array
	 */
	public function toArray(): array {
		return [ 'b' => $this->buckets ?: (object)[], 'n' => $this->count, 's' => $this->sum, 'm' => $this->max ];
	}
}

/**
 * Counters, gauges and latency histograms of one node for one report interval
 */
class Metrics {
	/** @var Histogram[] */
	public array $ops = [];
	/** @var int[] */
	public array $errors = [];
	/** @var int[] */
	public array $counters = [];
	/** @var float[] Maximum of the interval */
	public array $gauges = [];
	/** @var string[] First error messages */
	public array $messages = [];

	/**
	 * @param string $op
	 * @param float $ms
	 */
	public function time( string $op, float $ms ): void {
		$this->ops[$op] ??= new Histogram();
		$this->ops[$op]->add( $ms );
	}

	/**
	 * @param string $op
	 * @param Throwable|string $error
	 */
	public function error( string $op, $error ): void {
		$this->errors[$op] = ( $this->errors[$op] ?? 0 ) + 1;
		if ( count( $this->messages ) < 5 ) {
			$this->messages[] = "$op: " . ( $error instanceof Throwable ? $error->getMessage() : $error );
		}
	}

	/**
	 * @param string $name
	 * @param int|float $by
	 */
	public function count( string $name, $by = 1 ): void {
		$this->counters[$name] = ( $this->counters[$name] ?? 0 ) + $by;
	}

	/**
	 * @param string $name
	 * @param float $value
	 */
	public function gauge( string $name, float $value ): void {
		$this->gauges[$name] = max( $this->gauges[$name] ?? $value, $value );
	}

	/**
	 * @return array
	 */
	public function toArray(): array {
		return [
			'ops' => array_map( static fn ( Histogram $h ) => $h->toArray(), $this->ops ),
			'errors' => $this->errors,
			'counters' => $this->counters,
			'gauges' => $this->gauges,
			'messages' => $this->messages,
		];
	}
}

/**
 * ISessionStore decorator that times every call
 */
class TimedStore implements ISessionStore {
	/** @var ISessionStore */
	private ISessionStore $inner;
	/** @var Metrics */
	public Metrics $metrics;
	/** @var float Total milliseconds spent in the database (the event loop is blocked meanwhile) */
	public float $busyMs = 0.0;

	/**
	 * @param ISessionStore $inner
	 */
	public function __construct( ISessionStore $inner ) {
		$this->inner = $inner;
		$this->metrics = new Metrics();
	}

	/**
	 * @param string $op
	 * @param callable $call
	 * @return mixed
	 */
	private function timed( string $op, callable $call ) {
		$started = hrtime( true );
		try {
			return $call();
		} catch ( Throwable $e ) {
			$this->metrics->error( $op, $e );
			throw $e;
		} finally {
			$ms = ( hrtime( true ) - $started ) / 1e6;
			$this->busyMs += $ms;
			$this->metrics->time( $op, $ms );
		}
	}

	/** @inheritDoc */
	public function findSession( string $wikiId, int $namespace, string $title ): ?array {
		return $this->timed( 'findSession', fn () => $this->inner->findSession( $wikiId, $namespace, $title ) );
	}

	/** @inheritDoc */
	public function createSession( string $wikiId, int $namespace, string $title, string $token, int $ownerId ): array {
		return $this->timed( 'createSession',
			fn () => $this->inner->createSession( $wikiId, $namespace, $title, $token, $ownerId ) );
	}

	/** @inheritDoc */
	public function deleteSession( int $sessionId ): void {
		$this->timed( 'deleteSession', fn () => $this->inner->deleteSession( $sessionId ) );
	}

	/** @inheritDoc */
	public function loadAuthors( int $sessionId ): array {
		return $this->timed( 'loadAuthors', fn () => $this->inner->loadAuthors( $sessionId ) );
	}

	/** @inheritDoc */
	public function insertAuthor( int $sessionId, AuthorState $author ): bool {
		return $this->timed( 'insertAuthor', fn () => $this->inner->insertAuthor( $sessionId, $author ) );
	}

	/** @inheritDoc */
	public function updateAuthor( int $sessionId, AuthorState $author ): void {
		$this->timed( 'updateAuthor', fn () => $this->inner->updateAuthor( $sessionId, $author ) );
	}

	/** @inheritDoc */
	public function loadHistory( int $sessionId, int $from = 0, ?int $until = null ): Change {
		return $this->timed( 'loadHistory', fn () => $this->inner->loadHistory( $sessionId, $from, $until ) );
	}

	/** @inheritDoc */
	public function getHistoryLength( int $sessionId ): int {
		return $this->timed( 'getHistoryLength', fn () => $this->inner->getHistoryLength( $sessionId ) );
	}

	/** @inheritDoc */
	public function loadContributorIds( int $sessionId ): array {
		return $this->timed( 'loadContributorIds', fn () => $this->inner->loadContributorIds( $sessionId ) );
	}

	/** @inheritDoc */
	public function getChangeStartAtOrBefore( int $sessionId, int $position ): int {
		return $this->timed( 'getChangeStartAtOrBefore',
			fn () => $this->inner->getChangeStartAtOrBefore( $sessionId, $position ) );
	}

	/** @inheritDoc */
	public function appendChanges( array $changes, ?string $nodeId = null ): void {
		$this->timed( 'appendChanges', fn () => $this->inner->appendChanges( $changes, $nodeId ) );
	}

	/** @inheritDoc */
	public function claimSession( int $sessionId, string $nodeId, int $leaseSeconds ): bool {
		return $this->timed( 'claimSession',
			fn () => $this->inner->claimSession( $sessionId, $nodeId, $leaseSeconds ) );
	}

	/** @inheritDoc */
	public function renewLeases( string $nodeId, array $sessionIds, int $leaseSeconds ): array {
		return $this->timed( 'renewLeases', fn () => $this->inner->renewLeases( $nodeId, $sessionIds, $leaseSeconds ) );
	}

	/** @inheritDoc */
	public function releaseSessions( string $nodeId, array $sessionIds = [] ): void {
		$this->timed( 'releaseSessions', fn () => $this->inner->releaseSessions( $nodeId, $sessionIds ) );
	}

	/** @inheritDoc */
	public function purgeAbandonedSessions( int $maxAgeSeconds, int $limit = 100 ): int {
		return $this->timed( 'purgeAbandonedSessions',
			fn () => $this->inner->purgeAbandonedSessions( $maxAgeSeconds, $limit ) );
	}
}

/**
 * Builds changes with realistic payloads (as PendingChange encodes them)
 */
class EditFactory {
	private const CHARS = 'abcdefghijklmnopqrstuvwxyz      ';

	/** @var array */
	private array $cfg;

	/**
	 * @param array $cfg
	 */
	public function __construct( array $cfg ) {
		$this->cfg = $cfg;
	}

	/**
	 * @return float 0 < x <= 1
	 */
	public static function rand(): float {
		return ( mt_rand() + 1 ) / ( mt_getrandmax() + 1 );
	}

	/**
	 * @param float $mean
	 * @return float Exponentially distributed
	 */
	public static function exp( float $mean ): float {
		return -log( self::rand() ) * $mean;
	}

	/**
	 * One transaction: typing a character, deleting one or pasting text
	 *
	 * @param int &$docLength Updated
	 * @param int &$cursor Updated
	 * @param int $authorId
	 * @return Transaction
	 */
	public function makeTransaction( int &$docLength, int &$cursor, int $authorId ): Transaction {
		$cursor = max( 0, min( $cursor, $docLength ) );
		$r = self::rand();
		$remove = [];
		$insert = [];
		if ( $r < $this->cfg['paste-ratio'] ) {
			$length = max( 1, (int)round( self::exp( $this->cfg['paste-chars'] ) ) );
			for ( $i = 0; $i < $length; $i++ ) {
				$insert[] = self::CHARS[mt_rand( 0, strlen( self::CHARS ) - 1 )];
			}
		} elseif ( $r < $this->cfg['paste-ratio'] + $this->cfg['delete-ratio'] && $cursor > 0 ) {
			$cursor--;
			$remove[] = 'x';
		} else {
			$insert[] = self::CHARS[mt_rand( 0, strlen( self::CHARS ) - 1 )];
		}
		$ops = [];
		if ( $cursor > 0 ) {
			$ops[] = [ 'type' => 'retain', 'length' => $cursor ];
		}
		$ops[] = [ 'type' => 'replace', 'remove' => $remove, 'insert' => $insert ];
		$rest = $docLength - $cursor - count( $remove );
		if ( $rest > 0 ) {
			$ops[] = [ 'type' => 'retain', 'length' => $rest ];
		}
		$docLength += count( $insert ) - count( $remove );
		$cursor += count( $insert );
		return new Transaction( $ops, $authorId );
	}

	/**
	 * @param int $sessionId
	 * @param int $authorId
	 * @param int $seq
	 * @param int $transactions
	 * @param int &$docLength
	 * @param int &$cursor
	 * @return PendingChange
	 */
	public function makeChange(
		int $sessionId, int $authorId, int $seq, int $transactions, int &$docLength, int &$cursor
	): PendingChange {
		$list = [];
		for ( $i = 0; $i < $transactions; $i++ ) {
			$list[] = $this->makeTransaction( $docLength, $cursor, $authorId );
		}
		return new PendingChange( $sessionId, $authorId, new Change( $seq, $list ) );
	}
}

/**
 * Logger that counts warnings and errors of ChangeWriter into the metrics
 */
class MetricsLogger extends AbstractLogger {
	/** @var TimedStore */
	private TimedStore $store;

	/**
	 * @param TimedStore $store
	 */
	public function __construct( TimedStore $store ) {
		$this->store = $store;
	}

	/**
	 * @param mixed $level
	 * @param string|\Stringable $message
	 * @param array $context
	 */
	public function log( $level, $message, array $context = [] ): void {
		if ( in_array( $level, [ 'error', 'critical', 'alert', 'emergency' ], true ) ) {
			$replace = [];
			foreach ( $context as $key => $value ) {
				$replace['{' . $key . '}'] = is_scalar( $value ) ? (string)$value : '';
			}
			$this->store->metrics->error( 'writer', strtr( (string)$message, $replace ) );
		}
	}
}

/**
 * One simulated backend node: a single-threaded loop like bin/server.php
 */
class SimNode {
	/** @var array */
	private array $cfg;
	/** @var int */
	private int $index;
	/** @var string */
	private string $nodeId;
	/** @var TimedStore */
	private TimedStore $store;
	/** @var ChangeWriter */
	private ChangeWriter $writer;
	/** @var EditFactory */
	private EditFactory $edits;
	/** @var callable */
	private $emit;

	/** @var array[] Session slots: slot => session (see newSession()) */
	private array $slots = [];
	/** @var array[] Loaded sessions: id => session */
	private array $loaded = [];
	/** @var array[] Sessions that were left and unloaded, for reopening */
	private array $pool = [];
	/** @var int */
	private int $pageCounter = 0;
	/** @var array sessionId => list of [ seqEnd, enqueuedAt ] */
	private array $lag = [];
	/** @var bool */
	public bool $stop = false;
	/** @var array */
	private array $lastWriterStats = [];

	/**
	 * @param array $cfg
	 * @param int $index
	 * @param DbConfig $dbConfig
	 * @param callable $emit Receives a message array
	 */
	public function __construct( array $cfg, int $index, DbConfig $dbConfig, callable $emit ) {
		$this->cfg = $cfg;
		$this->index = $index;
		$this->nodeId = $cfg['node-prefix'] . '-' . $index;
		$this->emit = $emit;
		mt_srand( $cfg['seed'] * 1000 + $index );
		$this->store = new TimedStore( new SqlSessionStore( $dbConfig ) );
		$this->writer = new ChangeWriter( $this->store, new MetricsLogger( $this->store ), $this->nodeId );
		$this->writer->addPersistedListener( fn ( int $id, int $length ) => $this->onPersisted( $id, $length ) );
		$this->writer->addFailedListener( function ( int $id, int $dropped ) {
			$this->store->metrics->count( 'changesDropped', $dropped );
			$this->store->metrics->count( 'sessionsFailed' );
			$this->unloadFailed( $id );
		} );
		$this->edits = new EditFactory( $cfg );
		$this->lastWriterStats = $this->writer->getStats();
		// Prefilled sessions (sessionSimPrefill()) can be reopened: loads of long histories
		for ( $s = $index; $s < $cfg['prefill-sessions']; $s += $cfg['nodes'] ) {
			$names = [];
			for ( $a = 1; $a <= $cfg['users'][1]; $a++ ) {
				$names[] = "Prefill $s-$a";
			}
			$this->pool[] = [ 'title' => "Prefill_$s", 'userNames' => $names ];
		}
	}

	/**
	 * @param int $sessionId
	 * @param int $length
	 */
	private function onPersisted( int $sessionId, int $length ): void {
		$now = microtime( true );
		if ( isset( $this->lag[$sessionId] ) ) {
			$queue = &$this->lag[$sessionId];
			while ( $queue && $queue[0][0] <= $length ) {
				$this->store->metrics->time( 'persistLag', ( $now - $queue[0][1] ) * 1000 );
				array_shift( $queue );
			}
			unset( $queue );
		}
		if ( isset( $this->loaded[$sessionId] ) ) {
			$session = &$this->loaded[$sessionId];
			$session['persisted'] = max( $session['persisted'], $length );
			// SessionManager::trimHistory()
			if ( $session['head'] - $session['memStart'] > $this->cfg['history-memory-limit'] * 1.5 ) {
				$target = min( $session['head'] - $this->cfg['history-memory-limit'], $session['persisted'] );
				$session['memStart'] = max( $session['memStart'], $target );
			}
			unset( $session );
		}
	}

	/**
	 * @param int $sessionId
	 */
	private function unloadFailed( int $sessionId ): void {
		unset( $this->loaded[$sessionId], $this->lag[$sessionId] );
		try {
			$this->store->releaseSessions( $this->nodeId, [ $sessionId ] );
		} catch ( Throwable $e ) {
			// Counted
		}
		foreach ( $this->slots as $slot => $session ) {
			if ( $session['id'] === $sessionId ) {
				$this->slots[$slot] = $this->newSession( microtime( true ) + 1 );
			}
		}
	}

	/**
	 * @param float $startAt
	 * @return array
	 */
	private function newSession( float $startAt ): array {
		$cfg = $this->cfg;
		[ $min, $max ] = $cfg['users'];
		$userCount = mt_rand( $min, $max );
		$reopen = null;
		if ( $this->pool && EditFactory::rand() <= $cfg['reopen-ratio'] ) {
			$reopen = array_splice( $this->pool, mt_rand( 0, count( $this->pool ) - 1 ), 1 )[0];
		}
		$title = $reopen['title'] ?? sprintf( 'Sim_%d_%d', $this->index, $this->pageCounter++ );
		$users = [];
		for ( $i = 0; $i < $userCount; $i++ ) {
			$users[] = [
				// Users of a reopened page come back (existing authors)
				'name' => $reopen['userNames'][$i] ?? sprintf( 'SimUser %d-%s-%d', $this->index, $title, $i ),
				'joinAt' => $startAt + ( $i === 0 ? 0 : EditFactory::rand() * $cfg['join-spread'] ),
				'joined' => false,
				'authorId' => 0,
				'nextEdit' => 0.0,
				'burstUntil' => 0.0,
				'pending' => 0,
				'lastSubmit' => 0.0,
				'cursor' => 0,
			];
		}
		$lifetime = $cfg['session-lifetime'];
		return [
			'id' => 0,
			'title' => $title,
			'startAt' => $startAt,
			'endAt' => $lifetime > 0 ? $startAt + $lifetime * ( 0.5 + EditFactory::rand() ) : INF,
			'users' => $users,
			'reopened' => $reopen !== null,
		];
	}

	/**
	 * SessionManager::openSession() of a session that is not loaded
	 *
	 * @param string $title
	 * @return array|null Loaded session
	 */
	private function openSession( string $title ): ?array {
		$started = hrtime( true );
		$wiki = $this->cfg['wiki-id'];
		try {
			$row = $this->store->findSession( $wiki, 0, $title );
			if ( !$row ) {
				$row = $this->store->createSession( $wiki, 0, $title, bin2hex( random_bytes( 16 ) ), 1 );
				$this->store->metrics->count( 'sessionsCreated' );
			} else {
				$this->store->metrics->count( 'sessionsReopened' );
			}
			$id = (int)$row['id'];
			if ( $this->writer->hasPending( $id ) ) {
				$this->writer->flush();
			}
			if ( !$this->store->claimSession( $id, $this->nodeId, $this->cfg['lease-seconds'] ) ) {
				$this->store->metrics->error( 'openSession', "session $id is held by another node" );
				return null;
			}
			$length = $this->store->getHistoryLength( $id );
			$from = 0;
			if ( $length > $this->cfg['history-memory-limit'] ) {
				$from = $this->store->getChangeStartAtOrBefore( $id, $length - $this->cfg['history-memory-limit'] );
			}
			$history = $this->store->loadHistory( $id, $from );
			$authors = $this->store->loadAuthors( $id );
			$this->store->loadContributorIds( $id );
		} catch ( Throwable $e ) {
			$this->store->metrics->error( 'openSession', $e );
			return null;
		}
		$this->store->metrics->time( 'openSession', ( hrtime( true ) - $started ) / 1e6 );
		$byName = [];
		foreach ( $authors as $author ) {
			$byName[$author->name] = $author;
		}
		return [
			'id' => $id,
			'head' => $length,
			'persisted' => $length,
			'memStart' => $from,
			// Document length is not tracked across loads; it only shapes the retain lengths
			'docLength' => (int)( $length * 0.8 ) + 200,
			'authors' => $byName,
			'nextAuthorId' => $authors ? max( array_keys( $authors ) ) + 1 : 1,
			'connected' => 0,
			'touched' => microtime( true ),
			'title' => $title,
		];
	}

	/**
	 * A user connects: open the session, join the author, send initDoc, changeAuthor
	 *
	 * @param array &$slotSession
	 * @param array &$user
	 * @param float $now
	 * @return bool
	 */
	private function join( array &$slotSession, array &$user, float $now ): bool {
		$started = hrtime( true );
		$id = $slotSession['id'];
		if ( !$id || !isset( $this->loaded[$id] ) ) {
			$loaded = $this->openSession( $slotSession['title'] );
			if ( !$loaded ) {
				return false;
			}
			$id = $loaded['id'];
			$slotSession['id'] = $id;
			$this->loaded[$id] = $loaded;
		}
		$session = &$this->loaded[$id];
		// SessionManager::joinAuthor()
		$author = $session['authors'][$user['name']] ?? null;
		try {
			if ( !$author ) {
				$author = new AuthorState(
					$session['nextAuthorId'], $user['name'], 'Sim ' . $user['name'],
					sprintf( '%06X', mt_rand( 0, 0xFFFFFF ) )
				);
				if ( !$this->store->insertAuthor( $id, $author ) ) {
					$this->store->metrics->error( 'join', 'author exists' );
					return false;
				}
				$session['authors'][$author->name] = $author;
				$session['nextAuthorId']++;
			}
			// CollabServer::buildInitDoc(): history that is not in memory is read from the database
			for ( $from = 0; $from < $session['memStart']; ) {
				$until = min( $session['memStart'], $from + max( 1000, $this->cfg['history-memory-limit'] ) );
				$part = $this->store->loadHistory( $id, $from, $until );
				if ( !$part->getLength() ) {
					break;
				}
				$from += min( $part->getLength(), $session['memStart'] - $from );
				$this->store->metrics->count( 'initDocDbReads' );
			}
		} catch ( Throwable $e ) {
			$this->store->metrics->error( 'join', $e );
			return false;
		}
		// The client sends changeAuthor after connecting; a changed colour is written behind
		if ( EditFactory::rand() <= $this->cfg['author-update-ratio'] ) {
			$author->color = sprintf( '%06X', mt_rand( 0, 0xFFFFFF ) );
			$this->writer->enqueueAuthorUpdate( $id, $author );
		}
		$user['joined'] = true;
		$user['authorId'] = $author->id;
		$user['cursor'] = mt_rand( 0, $session['docLength'] );
		$user['burstUntil'] = $this->cfg['think-time'] > 0 ? $now + EditFactory::exp( $this->cfg['burst'] ) : INF;
		$user['nextEdit'] = $now + EditFactory::exp( 1 / $this->cfg['rate'] );
		$session['connected']++;
		$session['touched'] = $now;
		unset( $session );
		$this->store->metrics->count( 'joins' );
		$this->store->metrics->time( 'join', ( hrtime( true ) - $started ) / 1e6 );
		return true;
	}

	/**
	 * Users type; a user submits at most every 250 ms (ve.dm.SurfaceSynchronizer)
	 *
	 * @param array &$user
	 * @param array &$session Loaded session
	 * @param float $now
	 */
	private function type( array &$user, array &$session, float $now ): void {
		$cfg = $this->cfg;
		while ( $user['nextEdit'] <= $now ) {
			if ( $user['nextEdit'] > $user['burstUntil'] ) {
				// Pause, then the next burst of typing
				$resume = $user['burstUntil'] + EditFactory::exp( $cfg['think-time'] );
				$user['burstUntil'] = $resume + EditFactory::exp( $cfg['burst'] );
				$user['nextEdit'] = $resume + EditFactory::exp( 1 / $cfg['rate'] );
				continue;
			}
			$user['pending']++;
			$user['nextEdit'] += EditFactory::exp( 1 / $cfg['rate'] );
		}
		if ( $user['pending'] && $now - $user['lastSubmit'] >= $cfg['submit-interval'] ) {
			$change = $this->edits->makeChange(
				$session['id'], $user['authorId'], $session['head'], $user['pending'],
				$session['docLength'], $user['cursor']
			);
			// SessionManager::recordChange()
			$this->writer->enqueue( $change );
			$session['head'] += $change->length;
			$session['touched'] = $now;
			$this->lag[$session['id']][] = [ $session['head'], $now ];
			$this->store->metrics->count( 'edits', $user['pending'] );
			$this->store->metrics->count( 'submits' );
			$user['pending'] = 0;
			$user['lastSubmit'] = $now;
		}
	}

	/**
	 * Users leave a session at the end of its lifetime
	 *
	 * @param int $slot
	 * @param float $now
	 */
	private function endSession( int $slot, float $now ): void {
		$slotSession = $this->slots[$slot];
		$id = $slotSession['id'];
		$this->slots[$slot] = $this->newSession( $now + EditFactory::rand() * 2 );
		if ( !$id || !isset( $this->loaded[$id] ) ) {
			return;
		}
		$session = &$this->loaded[$id];
		$session['connected'] = 0;
		$session['touched'] = $now;
		$session['userNames'] = array_column( $slotSession['users'], 'name' );
		unset( $session );
		if ( EditFactory::rand() <= $this->cfg['save-ratio'] ) {
			// Saved: the session is deleted (CollabServer::onDeleteSession)
			try {
				$this->store->deleteSession( $id );
				$this->writer->discard( $id );
				unset( $this->loaded[$id], $this->lag[$id] );
				$this->store->metrics->count( 'sessionsDeleted' );
			} catch ( Throwable $e ) {
				// Counted; unloaded when idle
			}
		}
		// Otherwise left without saving: unloaded once idle, may be reopened later
	}

	/**
	 * SessionManager::unloadIdleSessions()
	 *
	 * @param float $now
	 * @param bool $all
	 */
	private function unloadIdle( float $now, bool $all = false ): void {
		$unload = [];
		foreach ( $this->loaded as $id => $session ) {
			if ( $this->writer->hasPending( $id ) ) {
				continue;
			}
			if ( $all || ( !$session['connected'] && $now - $session['touched'] >= $this->cfg['idle-seconds'] ) ) {
				$unload[] = $id;
			}
		}
		if ( !$unload ) {
			return;
		}
		try {
			$this->store->releaseSessions( $this->nodeId, $unload );
		} catch ( Throwable $e ) {
			// Counted; leases expire anyway
		}
		foreach ( $unload as $id ) {
			if ( isset( $this->loaded[$id]['userNames'] ) ) {
				$this->pool[] = [
					'title' => $this->loaded[$id]['title'], 'userNames' => $this->loaded[$id]['userNames']
				];
			}
			unset( $this->loaded[$id], $this->lag[$id] );
		}
		$this->store->metrics->count( 'sessionsUnloaded', count( $unload ) );
	}

	/**
	 * SessionManager::renewLeases()
	 */
	private function renewLeases(): void {
		if ( !$this->loaded ) {
			return;
		}
		try {
			$lost = $this->store->renewLeases(
				$this->nodeId, array_keys( $this->loaded ), $this->cfg['lease-seconds']
			);
		} catch ( Throwable $e ) {
			return;
		}
		foreach ( $lost as $id ) {
			$this->store->metrics->error( 'renewLeases', "lost lease of session $id" );
			$this->writer->discard( $id );
			$this->unloadFailed( $id );
		}
	}

	/**
	 * ChangeWriter::flush() on its timer
	 */
	private function flush(): void {
		$queued = $this->writer->getQueueLength();
		$this->store->metrics->gauge( 'backlog', $queued );
		$stats = $this->writer->getStats();
		if ( !$queued && !$stats['queuedAuthorUpdates'] ) {
			return;
		}
		$started = hrtime( true );
		$this->writer->flush();
		$this->store->metrics->time( 'flush', ( hrtime( true ) - $started ) / 1e6 );
	}

	/**
	 * @param float $startAt
	 * @param float $endAt
	 */
	public function run( float $startAt, float $endAt ): void {
		$cfg = $this->cfg;
		$this->store->releaseSessions( $this->nodeId );
		$this->store->metrics = new Metrics();
		$this->store->busyMs = 0.0;

		$count = intdiv( $cfg['sessions'], $cfg['nodes'] ) +
			( $this->index < $cfg['sessions'] % $cfg['nodes'] ? 1 : 0 );
		for ( $slot = 0; $slot < $count; $slot++ ) {
			$this->slots[$slot] = $this->newSession( $startAt + $cfg['ramp-up'] * $slot / max( 1, $count ) );
		}
		$interval = $cfg['flush-interval-ms'] / 1000;
		$nextFlush = $startAt + $interval;
		$nextRenew = $startAt + $cfg['lease-seconds'] / 3;
		$nextUnload = $startAt + 10;
		$reportIndex = 0;
		$nextReport = $startAt + $cfg['report-interval'];
		$intervalStart = $startAt;
		while ( microtime( true ) < $startAt ) {
			usleep( 10000 );
		}

		while ( !$this->stop ) {
			$now = microtime( true );
			if ( $now >= $endAt ) {
				break;
			}
			$connected = 0;
			$active = 0;
			foreach ( $this->slots as $slot => &$slotSession ) {
				if ( $now >= $slotSession['endAt'] ) {
					$this->endSession( $slot, $now );
					continue;
				}
				if ( $now < $slotSession['startAt'] ) {
					continue;
				}
				$sessionConnected = 0;
				foreach ( $slotSession['users'] as &$user ) {
					if ( !$user['joined'] ) {
						if ( $now < $user['joinAt'] ) {
							continue;
						}
						if ( !$this->join( $slotSession, $user, $now ) ) {
							// The client reconnects later
							$user['joinAt'] = $now + 2;
							continue;
						}
					}
					if ( !isset( $this->loaded[$slotSession['id']] ) ) {
						// Unloaded after a failure; a new session replaces it
						break;
					}
					$session = &$this->loaded[$slotSession['id']];
					$this->type( $user, $session, $now );
					unset( $session );
					$sessionConnected++;
				}
				unset( $user );
				$connected += $sessionConnected;
				$active += $sessionConnected ? 1 : 0;
			}
			unset( $slotSession );

			$now = microtime( true );
			if ( $now >= $nextFlush ) {
				// Periodic timers fire at most once when they are late (no catch-up)
				$nextFlush = max( $nextFlush + $interval, $now );
				$this->flush();
			}
			if ( $now >= $nextRenew ) {
				$nextRenew = $now + $cfg['lease-seconds'] / 3;
				$this->renewLeases();
			}
			if ( $now >= $nextUnload ) {
				$nextUnload = $now + 10;
				$this->unloadIdle( $now );
			}
			$this->store->metrics->gauge( 'users', $connected );
			$this->store->metrics->gauge( 'activeSessions', $active );
			$this->store->metrics->gauge( 'loadedSessions', count( $this->loaded ) );

			$now = microtime( true );
			if ( $now >= $nextReport ) {
				$this->report( 'interval', $reportIndex++, $now - $intervalStart );
				$intervalStart = $now;
				$nextReport += $cfg['report-interval'];
			}
			$sleep = min( $nextFlush, $nextReport, $now + 0.01 ) - microtime( true );
			if ( $sleep > 0 ) {
				usleep( (int)( $sleep * 1e6 ) );
			}
		}

		// Shutdown like bin/server.php: write what is queued, release all sessions
		$now = microtime( true );
		if ( $now - $intervalStart > 0.5 ) {
			$this->report( 'interval', $reportIndex, $now - $intervalStart );
		} else {
			$this->report( 'shutdown', -1, 0 );
		}
		for ( $i = 0; $i < 5 && !$this->writer->flush(); $i++ ) {
			usleep( 200000 );
		}
		$this->unloadIdle( microtime( true ), true );
		$this->report( 'shutdown', -1, microtime( true ) - $now );
	}

	/**
	 * @param string $type
	 * @param int $index
	 * @param float $seconds
	 */
	private function report( string $type, int $index, float $seconds ): void {
		$stats = $this->writer->getStats();
		$metrics = $this->store->metrics;
		foreach ( [ 'changesWritten', 'bytesWritten', 'flushes', 'failedFlushes', 'authorUpdatesWritten' ] as $key ) {
			$metrics->count( $key, $stats[$key] - $this->lastWriterStats[$key] );
		}
		$metrics->count( 'busyMs', $this->store->busyMs );
		$metrics->gauge( 'backlog', $stats['queued'] );
		$this->lastWriterStats = $stats;
		( $this->emit )( [
			'type' => $type, 'node' => $this->index, 'index' => $index, 'seconds' => $seconds,
			'metrics' => $metrics->toArray(),
		] );
		$this->store->metrics = new Metrics();
		$this->store->busyMs = 0.0;
	}
}

/**
 * Global status of the database server (all its clients, not only this run)
 */
class DbStatus {
	/** Counters, reported as rates */
	private const MYSQL_COUNTERS = [
		'Com_insert', 'Com_update', 'Com_delete', 'Com_select', 'Com_commit', 'Questions',
		'Innodb_rows_inserted', 'Innodb_rows_updated', 'Innodb_rows_deleted',
		'Innodb_data_written', 'Innodb_os_log_written', 'Innodb_os_log_fsyncs', 'Innodb_data_fsyncs',
		'Innodb_log_waits', 'Innodb_row_lock_waits', 'Innodb_row_lock_time', 'Innodb_buffer_pool_wait_free',
		'Slow_queries', 'Bytes_received',
		// Galera
		'wsrep_flow_control_paused_ns', 'wsrep_flow_control_sent', 'wsrep_flow_control_recv',
		'wsrep_local_cert_failures', 'wsrep_local_bf_aborts', 'wsrep_replicated_bytes',
	];
	/** Gauges, reported as values */
	private const MYSQL_GAUGES = [
		'Threads_running', 'Threads_connected', 'Innodb_row_lock_current_waits',
		'wsrep_local_send_queue', 'wsrep_local_recv_queue', 'wsrep_cluster_size',
	];

	/** @var PDO */
	private PDO $pdo;
	/** @var string */
	private string $type;
	/** @var bool */
	public bool $available = true;
	/** @var string */
	public string $unavailableReason = '';

	/**
	 * @param PDO $pdo
	 * @param string $type
	 */
	public function __construct( PDO $pdo, string $type ) {
		$this->pdo = $pdo;
		$this->type = $type;
	}

	/**
	 * @return array|null [ 'time' => float, 'counters' => [], 'gauges' => [] ]
	 */
	public function sample(): ?array {
		if ( !$this->available ) {
			return null;
		}
		try {
			return $this->type === DbConfig::TYPE_MYSQL ? $this->sampleMysql() : $this->samplePostgres();
		} catch ( Throwable $e ) {
			$this->available = false;
			$this->unavailableReason = $e->getMessage();
			return null;
		}
	}

	/**
	 * @return array
	 */
	private function sampleMysql(): array {
		$rows = $this->pdo->query( 'SHOW GLOBAL STATUS' )->fetchAll( PDO::FETCH_KEY_PAIR );
		$counters = [];
		$gauges = [];
		foreach ( self::MYSQL_COUNTERS as $name ) {
			if ( isset( $rows[$name] ) && is_numeric( $rows[$name] ) ) {
				$counters[$name] = (float)$rows[$name];
			}
		}
		foreach ( self::MYSQL_GAUGES as $name ) {
			if ( isset( $rows[$name] ) && is_numeric( $rows[$name] ) ) {
				$gauges[$name] = (float)$rows[$name];
			}
		}
		if ( empty( $gauges['wsrep_cluster_size'] ) ) {
			// Not a Galera cluster
			$notGalera = static fn ( $name ) => !str_starts_with( $name, 'wsrep_' );
			$counters = array_filter( $counters, $notGalera, ARRAY_FILTER_USE_KEY );
			$gauges = array_filter( $gauges, $notGalera, ARRAY_FILTER_USE_KEY );
		}
		return [ 'time' => microtime( true ), 'counters' => $counters, 'gauges' => $gauges ];
	}

	/**
	 * @return array
	 */
	private function samplePostgres(): array {
		$counters = $this->pdo->query(
			'SELECT xact_commit, xact_rollback, tup_inserted, tup_updated, tup_deleted, deadlocks, blks_read ' .
			'FROM pg_stat_database WHERE datname = current_database()'
		)->fetch( PDO::FETCH_ASSOC );
		$counters = array_map( 'floatval', $counters ?: [] );
		try {
			$wal = $this->pdo->query( 'SELECT wal_bytes, wal_records, wal_buffers_full FROM pg_stat_wal' )
				->fetch( PDO::FETCH_ASSOC );
			$counters += array_map( 'floatval', $wal ?: [] );
		} catch ( Throwable $e ) {
			// PostgreSQL < 14
		}
		$gauges = [
			'active_connections' => (float)$this->pdo->query(
				"SELECT count(*) FROM pg_stat_activity WHERE state = 'active' AND datname = current_database()"
			)->fetchColumn(),
			'connections' => (float)$this->pdo->query(
				'SELECT count(*) FROM pg_stat_activity WHERE datname = current_database()'
			)->fetchColumn(),
		];
		try {
			// Needs pg_monitor (or superuser) to see the lag columns
			$lag = $this->pdo->query(
				'SELECT max(EXTRACT(EPOCH FROM replay_lag)) * 1000 FROM pg_stat_replication'
			)->fetchColumn();
			if ( $lag !== null && $lag !== false ) {
				$gauges['replica_replay_lag_ms'] = (float)$lag;
			}
		} catch ( Throwable $e ) {
			// Not permitted
		}
		return [ 'time' => microtime( true ), 'counters' => $counters, 'gauges' => $gauges ];
	}

	/**
	 * @param array $before
	 * @param array $after
	 * @return array name => rate per second (counters) or value (gauges)
	 */
	public static function delta( array $before, array $after ): array {
		$seconds = max( 0.001, $after['time'] - $before['time'] );
		$result = [];
		foreach ( $after['counters'] as $name => $value ) {
			if ( isset( $before['counters'][$name] ) ) {
				$result["$name/s"] = ( $value - $before['counters'][$name] ) / $seconds;
			}
		}
		foreach ( $after['gauges'] as $name => $value ) {
			$result[$name] = $value;
		}
		return $result;
	}

	/**
	 * Short summary for the interval line
	 *
	 * @param array $d As delta() returns it
	 * @return string
	 */
	public static function brief( array $d ): string {
		$parts = [];
		$add = static function ( string $label, ?float $value, string $format ) use ( &$parts ) {
			if ( $value !== null ) {
				$parts[] = $label . '=' . sprintf( $format, $value );
			}
		};
		$add( 'rowsIns/s', $d['Innodb_rows_inserted/s'] ?? $d['tup_inserted/s'] ?? null, '%.0f' );
		$add( 'commits/s', $d['xact_commit/s'] ?? null, '%.0f' );
		$add( 'redoKB/s',
			isset( $d['Innodb_os_log_written/s'] ) ? $d['Innodb_os_log_written/s'] / 1024 : null, '%.0f' );
		$add( 'walKB/s', isset( $d['wal_bytes/s'] ) ? $d['wal_bytes/s'] / 1024 : null, '%.0f' );
		$add( 'fsync/s', $d['Innodb_os_log_fsyncs/s'] ?? null, '%.0f' );
		$add( 'lockWaits/s', $d['Innodb_row_lock_waits/s'] ?? null, '%.1f' );
		$add( 'thrRun', $d['Threads_running'] ?? $d['active_connections'] ?? null, '%.0f' );
		$add( 'fcPaused%',
			isset( $d['wsrep_flow_control_paused_ns/s'] ) ? $d['wsrep_flow_control_paused_ns/s'] / 1e7 : null, '%.1f' );
		$add( 'sendQ', $d['wsrep_local_send_queue'] ?? null, '%.0f' );
		$add( 'replLagMs', $d['replica_replay_lag_ms'] ?? null, '%.0f' );
		return implode( ' ', $parts );
	}
}

/**
 * Aggregates the messages of all nodes, prints and records them
 */
class Reporter {
	/** @var array */
	private array $cfg;
	/** @var DbStatus|null */
	private ?DbStatus $dbStatus;
	/** @var array|null */
	private ?array $lastSample;
	/** @var array|null */
	private ?array $firstSample;
	/** @var array index => node => message */
	private array $pending = [];
	/** @var Histogram[] */
	private array $totalOps = [];
	/** @var int[] */
	private array $totalErrors = [];
	/** @var array */
	private array $totalCounters = [];
	/** @var array */
	private array $maxGauges = [];
	/** @var float[] node => max busy share */
	private array $maxBusy = [];
	/** @var string[] */
	private array $messages = [];
	/** @var array[] */
	public array $rows = [];
	/** @var resource|null */
	private $csv = null;
	/** @var float */
	private float $startAt;
	/** @var bool */
	private bool $headerPrinted = false;

	/**
	 * @param array $cfg
	 * @param DbStatus|null $dbStatus
	 * @param float $startAt
	 */
	public function __construct( array $cfg, ?DbStatus $dbStatus, float $startAt ) {
		$this->cfg = $cfg;
		$this->dbStatus = $dbStatus;
		$this->startAt = $startAt;
		$this->firstSample = $this->lastSample = $dbStatus ? $dbStatus->sample() : null;
		if ( $cfg['csv'] ) {
			$this->csv = fopen( $cfg['csv'], 'w' );
		}
	}

	/**
	 * @param array $message From a node
	 */
	public function handle( array $message ): void {
		$this->accumulate( $message );
		if ( $message['type'] !== 'interval' ) {
			return;
		}
		$this->pending[$message['index']][$message['node']] = $message;
		ksort( $this->pending );
		foreach ( $this->pending as $index => $messages ) {
			if ( count( $messages ) < $this->cfg['nodes'] ) {
				break;
			}
			$this->printInterval( $index, $messages );
			unset( $this->pending[$index] );
		}
	}

	/**
	 * Print intervals that not all nodes reported (a node failed or stopped early)
	 */
	public function flushPending(): void {
		foreach ( $this->pending as $index => $messages ) {
			$this->printInterval( $index, $messages );
		}
		$this->pending = [];
	}

	/**
	 * @param array $message
	 */
	private function accumulate( array $message ): void {
		$m = $message['metrics'];
		foreach ( $m['ops'] as $op => $data ) {
			$this->totalOps[$op] ??= new Histogram();
			$this->totalOps[$op]->merge( $data );
		}
		foreach ( $m['errors'] as $op => $count ) {
			$this->totalErrors[$op] = ( $this->totalErrors[$op] ?? 0 ) + $count;
		}
		foreach ( $m['counters'] as $name => $value ) {
			$this->totalCounters[$name] = ( $this->totalCounters[$name] ?? 0 ) + $value;
		}
		if ( $message['type'] === 'interval' ) {
			foreach ( $m['gauges'] as $name => $value ) {
				$this->maxGauges[$name] = max( $this->maxGauges[$name] ?? 0, $value );
			}
			if ( $message['seconds'] > 0 ) {
				$share = ( $m['counters']['busyMs'] ?? 0 ) / 10 / $message['seconds'];
				$this->maxBusy[$message['node']] = max( $this->maxBusy[$message['node']] ?? 0, $share );
			}
		}
		foreach ( $m['messages'] as $text ) {
			if ( count( $this->messages ) < 20 && !in_array( $text, $this->messages, true ) ) {
				$this->messages[] = "node {$message['node']}: $text";
			}
		}
	}

	/**
	 * @param int $index
	 * @param array[] $messages node => message
	 */
	private function printInterval( int $index, array $messages ): void {
		$ops = [];
		$counters = [];
		$gauges = [];
		$errors = 0;
		$seconds = 0.0;
		$busy = [];
		foreach ( $messages as $node => $message ) {
			$m = $message['metrics'];
			foreach ( $m['ops'] as $op => $data ) {
				$ops[$op] ??= new Histogram();
				$ops[$op]->merge( $data );
			}
			foreach ( $m['counters'] as $name => $value ) {
				$counters[$name] = ( $counters[$name] ?? 0 ) + $value;
			}
			foreach ( [ 'users', 'activeSessions', 'loadedSessions' ] as $name ) {
				$gauges[$name] = ( $gauges[$name] ?? 0 ) + ( $m['gauges'][$name] ?? 0 );
			}
			$gauges['backlog'] = max( $gauges['backlog'] ?? 0, $m['gauges']['backlog'] ?? 0 );
			$errors += array_sum( $m['errors'] );
			$seconds = max( $seconds, $message['seconds'] );
			$busy[] = $message['seconds'] > 0 ? ( $m['counters']['busyMs'] ?? 0 ) / 10 / $message['seconds'] : 0;
		}
		$seconds = max( 0.001, $seconds );
		$flush = $ops['appendChanges'] ?? new Histogram();
		$lag = $ops['persistLag'] ?? new Histogram();
		$db = [];
		if ( $this->dbStatus && $this->lastSample ) {
			$sample = $this->dbStatus->sample();
			if ( $sample ) {
				$db = DbStatus::delta( $this->lastSample, $sample );
				$this->lastSample = $sample;
			}
		}
		$row = [
			't' => (int)round( microtime( true ) - $this->startAt ),
			'nodes' => count( $messages ),
			'users' => (int)$gauges['users'],
			'sessions' => (int)$gauges['activeSessions'],
			'loaded' => (int)$gauges['loadedSessions'],
			'edits_s' => ( $counters['edits'] ?? 0 ) / $seconds,
			'changes_s' => ( $counters['changesWritten'] ?? 0 ) / $seconds,
			'kb_s' => ( $counters['bytesWritten'] ?? 0 ) / 1024 / $seconds,
			'flushes_s' => ( $counters['flushes'] ?? 0 ) / $seconds,
			'write_avg_ms' => $flush->avg(),
			'write_p95_ms' => $flush->percentile( 95 ),
			'write_max_ms' => $flush->max,
			'lag_p95_ms' => $lag->percentile( 95 ),
			'lag_max_ms' => $lag->max,
			'backlog' => (int)$gauges['backlog'],
			'busy_max_pct' => $busy ? max( $busy ) : 0,
			'errors' => $errors,
		];
		foreach ( $db as $name => $value ) {
			$row["db:$name"] = $value;
		}
		$this->rows[] = $row;
		if ( $this->csv ) {
			if ( count( $this->rows ) === 1 ) {
				fputcsv( $this->csv, array_keys( $row ), ',', '"', '' );
			}
			$values = array_map( static fn ( $v ) => is_float( $v ) ? round( $v, 3 ) : $v, $row );
			fputcsv( $this->csv, $values, ',', '"', '' );
			fflush( $this->csv );
		}
		if ( !$this->headerPrinted ) {
			printf( "%5s %6s %5s %7s %8s %7s %6s %21s %15s %7s %6s %4s  %s\n",
				't[s]', 'users', 'sess', 'edits/s', 'writes/s', 'KB/s', 'tx/s', 'write avg/p95/max ms',
				'lag p95/max ms', 'backlog', 'busy%', 'err', 'database server' );
			$this->headerPrinted = true;
		}
		printf( "%5d %6d %5d %7.0f %8.0f %7.1f %6.1f %21s %15s %7d %6.1f %4d  %s\n",
			$row['t'], $row['users'], $row['sessions'], $row['edits_s'], $row['changes_s'], $row['kb_s'],
			$row['flushes_s'],
			sprintf( '%.1f/%.1f/%.0f', $row['write_avg_ms'], $row['write_p95_ms'], $row['write_max_ms'] ),
			sprintf( '%.0f/%.0f', $row['lag_p95_ms'], $row['lag_max_ms'] ),
			$row['backlog'], $row['busy_max_pct'], $errors, DbStatus::brief( $db ) );
	}

	/**
	 * @param float $seconds Duration of the measurement
	 * @param array $extra Added to the JSON report
	 * @return array Summary
	 */
	public function summarize( float $seconds, array $extra ): array {
		$c = $this->totalCounters;
		$seconds = max( 0.001, $seconds );
		echo "\n== Summary\n";
		printf( "Duration %.0f s, %d node(s), up to %d users in %d sessions\n", $seconds, $this->cfg['nodes'],
			$this->maxGaugeSum( 'users' ), $this->maxGaugeSum( 'activeSessions' ) );
		printf( "Sessions: %d created, %d reopened, %d deleted (saved), %d unloaded, %d failed\n",
			$c['sessionsCreated'] ?? 0, $c['sessionsReopened'] ?? 0, $c['sessionsDeleted'] ?? 0,
			$c['sessionsUnloaded'] ?? 0, $c['sessionsFailed'] ?? 0 );
		printf( "Users joined: %d; edits: %d (%.0f/s); change rows written: %d (%.0f/s, %.1f KB/s); dropped: %d\n",
			$c['joins'] ?? 0, $c['edits'] ?? 0, ( $c['edits'] ?? 0 ) / $seconds,
			$c['changesWritten'] ?? 0, ( $c['changesWritten'] ?? 0 ) / $seconds,
			( $c['bytesWritten'] ?? 0 ) / 1024 / $seconds, $c['changesDropped'] ?? 0 );
		printf( "Write transactions (flushes): %d (%.1f/s), failed: %d; author updates: %d; initDoc DB reads: %d\n",
			$c['flushes'] ?? 0, ( $c['flushes'] ?? 0 ) / $seconds, $c['failedFlushes'] ?? 0,
			$c['authorUpdatesWritten'] ?? 0, $c['initDocDbReads'] ?? 0 );
		printf( "Max write backlog of a node: %d changes; max share of time a node waited for the database: %.1f %%\n",
			(int)( $this->maxGauges['backlog'] ?? 0 ), $this->maxBusy ? max( $this->maxBusy ) : 0 );

		echo "\nOperation latencies (ms; persistLag: from submission until written, flush: whole write-behind cycle)\n";
		printf( "%-26s %9s %7s %9s %9s %9s %9s %9s\n", 'operation', 'count', 'errors', 'avg', 'p50', 'p95', 'p99',
			'max' );
		ksort( $this->totalOps );
		$ops = [];
		foreach ( $this->totalOps as $op => $h ) {
			$ops[$op] = [
				'count' => $h->count, 'errors' => $this->totalErrors[$op] ?? 0, 'avg' => round( $h->avg(), 3 ),
				'p50' => round( $h->percentile( 50 ), 3 ), 'p95' => round( $h->percentile( 95 ), 3 ),
				'p99' => round( $h->percentile( 99 ), 3 ), 'max' => round( $h->max, 3 ),
			];
			printf( "%-26s %9d %7d %9.2f %9.2f %9.2f %9.2f %9.1f\n", $op, $h->count, $ops[$op]['errors'],
				$h->avg(), $ops[$op]['p50'], $ops[$op]['p95'], $ops[$op]['p99'], $h->max );
		}
		$otherErrors = array_diff_key( $this->totalErrors, $this->totalOps );
		foreach ( $otherErrors as $op => $count ) {
			printf( "%-26s %9s %7d\n", $op, '', $count );
		}
		if ( $this->messages ) {
			echo "\nErrors (first):\n  " . implode( "\n  ", $this->messages ) . "\n";
		}

		$db = null;
		if ( $this->dbStatus ) {
			$last = $this->dbStatus->sample();
			if ( $this->firstSample && $last ) {
				$db = DbStatus::delta( $this->firstSample, $last );
				echo "\nDatabase server over the whole run (global status: includes all other clients of the server)\n";
				foreach ( $db as $name => $value ) {
					printf( "  %-36s %14.1f\n", $name, $value );
				}
			} else {
				echo "\nDatabase server status not available: {$this->dbStatus->unavailableReason}\n";
			}
		}

		$assessment = $this->assess( $ops );
		echo "\nAssessment\n  " . implode( "\n  ", $assessment ) . "\n";

		$summary = [
			'config' => $this->cfg,
			'seconds' => $seconds,
			'counters' => $c,
			'maxBacklog' => $this->maxGauges['backlog'] ?? 0,
			'maxBusyPct' => $this->maxBusy,
			'operations' => $ops,
			'errors' => $this->messages,
			'database' => $db,
			'assessment' => $assessment,
			'intervals' => $this->rows,
		] + $extra;
		if ( $this->csv ) {
			fclose( $this->csv );
		}
		return $summary;
	}

	/**
	 * @param string $gauge
	 * @return int Maximum over the intervals of the sum over the nodes
	 */
	private function maxGaugeSum( string $gauge ): int {
		$key = [ 'users' => 'users', 'activeSessions' => 'sessions' ][$gauge];
		return $this->rows ? (int)max( array_column( $this->rows, $key ) ) : 0;
	}

	/**
	 * @param array $ops
	 * @return string[]
	 */
	private function assess( array $ops ): array {
		$interval = $this->cfg['flush-interval-ms'];
		$lines = [];
		$write = $ops['appendChanges'] ?? null;
		if ( $write ) {
			$lines[] = sprintf(
				'%s write transaction p95 %.1f ms, p99 %.1f ms (flush interval %d ms; a node writes once per interval)',
				$write['p99'] < $interval / 2 ? 'OK  ' : ( $write['p99'] < $interval ? 'WARN' : 'FAIL' ),
				$write['p95'], $write['p99'], $interval
			);
		}
		$busy = $this->maxBusy ? max( $this->maxBusy ) : 0;
		$lines[] = sprintf(
			'%s a node waited for the database up to %.1f %% of an interval (it can not serve its users meanwhile)',
			$busy < 25 ? 'OK  ' : ( $busy < 60 ? 'WARN' : 'FAIL' ), $busy
		);
		$backlog = (int)( $this->maxGauges['backlog'] ?? 0 );
		$lag = $ops['persistLag'] ?? null;
		if ( $lag ) {
			$lines[] = sprintf(
				'%s changes were written %.0f ms (p99) / %.0f ms (max) after submission; max backlog %d changes',
				$lag['p99'] < 1000 ? 'OK  ' : ( $lag['p99'] < 5000 ? 'WARN' : 'FAIL' ),
				$lag['p99'], $lag['max'], $backlog
			);
		}
		$errors = array_sum( $this->totalErrors );
		$lines[] = sprintf( '%s %d database errors', $errors ? 'FAIL' : 'OK  ', $errors );
		$lease = $ops['renewLeases'] ?? null;
		if ( $lease && $lease['max'] > $this->cfg['lease-seconds'] * 1000 / 3 ) {
			$lines[] = sprintf( 'FAIL lease renewal took up to %.0f ms; leases may expire', $lease['max'] );
		}
		return $lines;
	}
}

/**
 * @return string
 */
function sessionSimUsage(): string {
	return <<<'TXT'
Simulates the database load of CollabPads backend nodes with users editing.

Usage: php sessionsim.php [options]

Load
  --nodes N               backend nodes (processes, each with its own connection)   [1]
  --sessions N            concurrent editing sessions (over all nodes)                [20]
  --users N | MIN-MAX     users per session                                           [5]
  --rate R                edits (transactions) per second of a typing user            [1]
                          (continuous typing is 3-5; the backend load test used 2)
  --burst S --think-time S  users type for ~S s, then pause ~S s (0: no pauses)       [30, 0]
  --duration S            measurement time in seconds                                 [60]
  --ramp-up S             sessions start spread over this time                        [10]
  --join-spread S         users of a session join within this time after the first    [5]
  --session-lifetime S    mean session length, then users leave (0: whole run)         [0]
  --save-ratio X          share of ended sessions that are saved (deleted)             [0.5]
  --reopen-ratio X        share of new sessions that reopen a left (unsaved) page      [0.3]
  --author-update-ratio X share of joins that write an author update (colour)          [0.5]
  --paste-ratio X         share of edits that paste text instead of typing a char      [0.01]
  --paste-chars N         mean pasted characters                                       [500]
  --delete-ratio X        share of edits that delete a character                       [0.1]
  --prefill-sessions N    create N old sessions before the run (bigger tables); they
                          can be reopened like left sessions (long history loads)     [0]
  --prefill-changes N     change rows per prefilled session                            [2000]
  --seed N                random seed                                                  [1]

Backend settings (as COLLABPADS_BACKEND_*)
  --flush-interval-ms N [100]  --lease-seconds N [30]  --idle-seconds N [60]
  --history-memory-limit N [5000]  --submit-interval S [0.25, client throttle]

Database: defaults from COLLABPADS_BACKEND_DB_* (as in the backend container), else COLLABPADS_TEST_DB_*
  --db-type mysql|postgres --db-host H --db-port N --db-name N --db-user U --db-password P
  --db-schema S (PostgreSQL)
  --prefix P              table prefix                                                 [cpsim_]
                          The tables are created if missing (needs CREATE). Rows of the run are
                          kept apart by a wiki ID of their own and deleted at the end.
  --keep-data             do not delete the rows of the run
  --drop-tables           drop the tables at the end (refused for the backend's own prefix)

Output
  --report-interval S     seconds per report line                                      [5]
  --csv FILE              report lines as CSV
  --json FILE             summary, settings and report lines as JSON

Report columns: writes/s = change rows written, tx/s = write transactions (flushes),
write = appendChanges transaction, lag = submission until written, backlog = changes
waiting for the next flush, busy% = share of time the node's loop waited for the
database. The database server columns are global status (all clients of the server).
Needs SHOW GLOBAL STATUS (MySQL) or pg_stat_* access; replica lag needs pg_monitor.
TXT;
}

/**
 * @param array $argv
 * @return array
 */
function sessionSimConfig( array $argv ): array {
	$defaults = [
		'nodes' => 1, 'sessions' => 20, 'users' => '5', 'rate' => 1.0, 'burst' => 30.0, 'think-time' => 0.0,
		'duration' => 60, 'ramp-up' => 10.0, 'join-spread' => 5.0, 'session-lifetime' => 0.0, 'save-ratio' => 0.5,
		'reopen-ratio' => 0.3, 'author-update-ratio' => 0.5, 'paste-ratio' => 0.01, 'paste-chars' => 500,
		'delete-ratio' => 0.1, 'prefill-sessions' => 0, 'prefill-changes' => 2000, 'seed' => 1,
		'flush-interval-ms' => 100, 'lease-seconds' => 30, 'idle-seconds' => 60, 'history-memory-limit' => 5000,
		'submit-interval' => 0.25, 'prefix' => 'cpsim_', 'report-interval' => 5.0, 'csv' => '', 'json' => '',
		'db-type' => '', 'db-host' => '', 'db-port' => '', 'db-name' => '', 'db-user' => '', 'db-password' => '',
		'db-schema' => '',
	];
	$flags = [ 'keep-data' => false, 'drop-tables' => false, 'help' => false ];
	$cfg = $defaults + $flags;
	for ( $i = 1; $i < count( $argv ); $i++ ) {
		$arg = $argv[$i];
		if ( !str_starts_with( $arg, '--' ) ) {
			fwrite( STDERR, "Unexpected argument $arg\n" );
			exit( 2 );
		}
		$arg = substr( $arg, 2 );
		$value = null;
		if ( str_contains( $arg, '=' ) ) {
			[ $arg, $value ] = explode( '=', $arg, 2 );
		}
		if ( array_key_exists( $arg, $flags ) ) {
			$cfg[$arg] = true;
			continue;
		}
		if ( !array_key_exists( $arg, $defaults ) ) {
			fwrite( STDERR, "Unknown option --$arg (see --help)\n" );
			exit( 2 );
		}
		$value ??= $argv[++$i] ?? '';
		$cfg[$arg] = is_int( $defaults[$arg] ) ? (int)$value : ( is_float( $defaults[$arg] ) ? (float)$value : $value );
	}
	if ( $cfg['help'] ) {
		echo sessionSimUsage() . "\n";
		exit( 0 );
	}
	if ( !preg_match( '/^(\d+)(?:-(\d+))?$/', (string)$cfg['users'], $m ) ) {
		fwrite( STDERR, "--users must be N or MIN-MAX\n" );
		exit( 2 );
	}
	$cfg['users'] = [ (int)$m[1], (int)( $m[2] ?? $m[1] ) ];
	$cfg['nodes'] = max( 1, $cfg['nodes'] );
	$cfg['rate'] = max( 0.001, $cfg['rate'] );
	$cfg['burst'] = max( 0.1, $cfg['burst'] );
	$cfg['report-interval'] = max( 1.0, $cfg['report-interval'] );
	$cfg['flush-interval-ms'] = max( 10, $cfg['flush-interval-ms'] );
	$cfg['lease-seconds'] = max( 10, $cfg['lease-seconds'] );
	return $cfg;
}

/**
 * @param array $cfg
 * @return DbConfig
 */
function sessionSimDbConfig( array $cfg ): DbConfig {
	$env = static function ( string $name ) use ( $cfg ) {
		$option = $cfg['db-' . strtolower( $name )] ?? '';
		if ( $option !== '' ) {
			return $option;
		}
		foreach ( [ 'COLLABPADS_BACKEND_DB_', 'COLLABPADS_TEST_DB_' ] as $prefix ) {
			$value = getenv( $prefix . $name );
			if ( $value !== false && $value !== '' ) {
				return $value;
			}
		}
		return null;
	};
	return DbConfig::fromArray( [
		'db-type' => $env( 'TYPE' ) ?? 'mysql',
		'db-host' => $env( 'HOST' ) ?? 'database',
		'db-port' => (int)( $env( 'PORT' ) ?? 0 ),
		'db-name' => $env( 'NAME' ) ?? 'collabpads',
		'db-user' => $env( 'USER' ) ?? '',
		'db-password' => $env( 'PASSWORD' ) ?? '',
		'db-schema' => $env( 'SCHEMA' ) ?? 'public',
		'db-prefix' => $cfg['prefix'],
	] );
}

/**
 * Old sessions with history, so that the tables are not empty
 *
 * @param array $cfg
 * @param SqlSessionStore $store
 */
function sessionSimPrefill( array $cfg, SqlSessionStore $store ): void {
	if ( $cfg['prefill-sessions'] <= 0 ) {
		return;
	}
	$started = microtime( true );
	$edits = new EditFactory( $cfg );
	for ( $s = 0; $s < $cfg['prefill-sessions']; $s++ ) {
		$row = $store->createSession( $cfg['wiki-id'], 0, "Prefill_$s", bin2hex( random_bytes( 16 ) ), 1 );
		$id = (int)$row['id'];
		for ( $a = 1; $a <= $cfg['users'][1]; $a++ ) {
			$store->insertAuthor( $id, new AuthorState( $a, "Prefill $s-$a", '', 'AABBCC' ) );
		}
		$docLength = 1000;
		$cursors = array_fill( 1, $cfg['users'][1], 500 );
		$seq = 0;
		$batch = [];
		for ( $i = 0; $i < $cfg['prefill-changes']; $i++ ) {
			$author = mt_rand( 1, $cfg['users'][1] );
			$change = $edits->makeChange( $id, $author, $seq, mt_rand( 1, 3 ), $docLength, $cursors[$author] );
			$seq += $change->length;
			$batch[] = $change;
			if ( count( $batch ) >= 1000 ) {
				$store->appendChanges( $batch );
				$batch = [];
			}
		}
		$store->appendChanges( $batch );
		if ( $s % 10 === 9 ) {
			printf( "\r  prefilled %d of %d sessions", $s + 1, $cfg['prefill-sessions'] );
		}
	}
	printf( "\rPrefilled %d sessions with %d changes each in %.0f s\n", $cfg['prefill-sessions'],
		$cfg['prefill-changes'], microtime( true ) - $started );
}

/**
 * @param array $cfg
 * @param DbConfig $dbConfig
 * @param PDO $pdo
 * @return string
 */
function sessionSimTableSizes( array $cfg, DbConfig $dbConfig, PDO $pdo ): string {
	$lines = [];
	try {
		foreach ( [ 'session', 'author', 'change' ] as $table ) {
			$name = $dbConfig->table( "collabpadsbackend_$table" );
			if ( $dbConfig->type === DbConfig::TYPE_MYSQL ) {
				$stmt = $pdo->prepare(
					'SELECT TABLE_ROWS, DATA_LENGTH + INDEX_LENGTH FROM information_schema.TABLES ' .
					'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
				);
				$stmt->execute( [ $name ] );
				[ $rows, $bytes ] = $stmt->fetch( PDO::FETCH_NUM ) ?: [ 0, 0 ];
				$lines[] = sprintf( '  %-36s ~%10d rows %10.1f MB', $name, $rows, $bytes / 1048576 );
			} else {
				$stmt = $pdo->prepare( 'SELECT pg_total_relation_size(?::regclass)' );
				$stmt->execute( [ $dbConfig->schema . '.' . $name ] );
				$lines[] = sprintf( '  %-36s %10.1f MB', $name, $stmt->fetchColumn() / 1048576 );
			}
		}
	} catch ( Throwable $e ) {
		$lines[] = '  not available: ' . $e->getMessage();
	}
	return implode( "\n", $lines );
}

/**
 * @param array $cfg
 * @param DbConfig $dbConfig
 */
function sessionSimCleanup( array $cfg, DbConfig $dbConfig ): void {
	$pdo = ConnectionFactory::create( $dbConfig );
	if ( !$cfg['keep-data'] ) {
		$started = microtime( true );
		$store = new SqlSessionStore( $dbConfig, $pdo );
		$stmt = $pdo->prepare( 'SELECT cps_id FROM ' . $dbConfig->table( 'collabpadsbackend_session' ) .
			' WHERE cps_wiki = ?' );
		$stmt->execute( [ $cfg['wiki-id'] ] );
		$ids = $stmt->fetchAll( PDO::FETCH_COLUMN );
		foreach ( $ids as $id ) {
			$store->deleteSession( (int)$id );
		}
		printf( "Deleted the %d sessions of this run in %.1f s\n", count( $ids ), microtime( true ) - $started );
	} else {
		echo "Kept the rows of this run (cps_wiki = '{$cfg['wiki-id']}')\n";
	}
	if ( $cfg['drop-tables'] ) {
		$backendPrefix = (string)getenv( 'COLLABPADS_BACKEND_DB_PREFIX' );
		if ( $cfg['prefix'] === '' || $cfg['prefix'] === $backendPrefix ) {
			echo "Not dropping the tables: prefix '{$cfg['prefix']}' may be the backend's own\n";
			return;
		}
		foreach ( [ 'change', 'author', 'session', 'schema' ] as $table ) {
			$pdo->exec( 'DROP TABLE IF EXISTS ' . $dbConfig->table( "collabpadsbackend_$table" ) );
		}
		echo "Dropped the tables with prefix '{$cfg['prefix']}'\n";
	}
}

/**
 * @param array $argv
 * @return int Exit code
 */
function sessionSimMain( array $argv ): int {
	$cfg = sessionSimConfig( $argv );
	$dbConfig = sessionSimDbConfig( $cfg );
	$runId = date( 'ymd-His' ) . '-' . bin2hex( random_bytes( 2 ) );
	$cfg['wiki-id'] = "/cpsim-$runId";
	$cfg['node-prefix'] = "cpsim-$runId";

	$canFork = function_exists( 'pcntl_fork' );
	if ( $cfg['nodes'] > 1 && !$canFork ) {
		fwrite( STDERR, "--nodes > 1 needs the pcntl extension; start several processes instead\n" );
		return 2;
	}
	echo "CollabPads session simulator, run $runId\n";
	printf( "Database: %s %s:%d/%s, tables %scollabpadsbackend_*\n", $dbConfig->type, $dbConfig->host,
		$dbConfig->port, $dbConfig->name, $dbConfig->prefix );
	printf( "Load: %d node(s), %d sessions x %s users, %.2f edits/s per typing user%s, %d s (+%.0f s ramp-up)\n",
		$cfg['nodes'], $cfg['sessions'], implode( '-', array_unique( $cfg['users'] ) ), $cfg['rate'],
		$cfg['think-time'] > 0 ? sprintf( ' (bursts ~%.0f s, pauses ~%.0f s)', $cfg['burst'], $cfg['think-time'] ) : '',
		$cfg['duration'], $cfg['ramp-up'] );

	$pdo = ConnectionFactory::create( $dbConfig );
	printf( "Server: %s\n", $pdo->query( 'SELECT VERSION()' )->fetchColumn() );
	$applied = ( new Migrator( $pdo, $dbConfig, new \Psr\Log\NullLogger() ) )->migrate();
	if ( $applied ) {
		echo 'Created/migrated tables (schema versions ' . implode( ', ', $applied ) . ")\n";
	}
	try {
		sessionSimPrefill( $cfg, new SqlSessionStore( $dbConfig, $pdo ) );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'Prefill failed: ' . $e->getMessage() . "\n" );
		sessionSimCleanup( $cfg, $dbConfig );
		return 1;
	}
	// Children must not inherit the connection (closing it there would close it here)
	$pdo = null;

	$startAt = microtime( true ) + 1;
	$endAt = $startAt + $cfg['ramp-up'] + $cfg['duration'];
	echo "\n";

	$exitCode = 0;
	if ( !$canFork ) {
		$dbStatus = new DbStatus( ConnectionFactory::create( $dbConfig ), $dbConfig->type );
		$reporter = new Reporter( $cfg, $dbStatus, $startAt );
		$node = new SimNode( $cfg, 0, $dbConfig, [ $reporter, 'handle' ] );
		try {
			$node->run( $startAt, $endAt );
		} catch ( Throwable $e ) {
			fwrite( STDERR, 'Node failed: ' . $e->getMessage() . "\n" );
			$exitCode = 1;
		}
	} else {
		$children = [];
		$streams = [];
		for ( $i = 0; $i < $cfg['nodes']; $i++ ) {
			[ $parentEnd, $childEnd ] = stream_socket_pair( STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP );
			$pid = pcntl_fork();
			if ( $pid === -1 ) {
				fwrite( STDERR, "fork failed\n" );
				return 1;
			}
			if ( $pid === 0 ) {
				fclose( $parentEnd );
				foreach ( $streams as $stream ) {
					fclose( $stream );
				}
				$code = 0;
				$node = null;
				try {
					$node = new SimNode( $cfg, $i, $dbConfig, static function ( array $message ) use ( $childEnd ) {
						fwrite( $childEnd, json_encode( $message ) . "\n" );
					} );
					pcntl_async_signals( true );
					$stopper = static function () use ( &$node ) {
						$node->stop = true;
					};
					pcntl_signal( SIGTERM, $stopper );
					pcntl_signal( SIGINT, $stopper );
					$node->run( $startAt, $endAt );
				} catch ( Throwable $e ) {
					$fatal = [ 'type' => 'fatal', 'node' => $i, 'message' => $e->getMessage() ];
					fwrite( $childEnd, json_encode( $fatal ) . "\n" );
					$code = 1;
				}
				fclose( $childEnd );
				exit( $code );
			}
			fclose( $childEnd );
			$children[$pid] = $i;
			$streams[$i] = $parentEnd;
		}
		$dbStatus = new DbStatus( ConnectionFactory::create( $dbConfig ), $dbConfig->type );
		$reporter = new Reporter( $cfg, $dbStatus, $startAt );
		pcntl_async_signals( true );
		$interrupted = false;
		$forward = static function () use ( &$children, &$interrupted ) {
			if ( !$interrupted ) {
				$interrupted = true;
				fwrite( STDERR, "\nStopping (writing pending changes, releasing sessions)...\n" );
				foreach ( array_keys( $children ) as $pid ) {
					posix_kill( $pid, SIGTERM );
				}
			}
		};
		pcntl_signal( SIGINT, $forward );
		pcntl_signal( SIGTERM, $forward );
		$buffers = [];
		while ( $streams ) {
			$read = array_values( $streams );
			$write = $except = null;
			// Interrupted by a signal
			// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
			if ( @stream_select( $read, $write, $except, 1 ) === false ) {
				continue;
			}
			foreach ( $read as $stream ) {
				$i = array_search( $stream, $streams, true );
				$data = fread( $stream, 1 << 20 );
				if ( $data === '' || $data === false ) {
					if ( feof( $stream ) ) {
						fclose( $stream );
						unset( $streams[$i] );
					}
					continue;
				}
				$buffers[$i] = ( $buffers[$i] ?? '' ) . $data;
				$pos = strpos( $buffers[$i], "\n" );
				for ( ; $pos !== false; $pos = strpos( $buffers[$i], "\n" ) ) {
					$message = json_decode( substr( $buffers[$i], 0, $pos ), true );
					$buffers[$i] = substr( $buffers[$i], $pos + 1 );
					if ( ( $message['type'] ?? '' ) === 'fatal' ) {
						fwrite( STDERR, "Node {$message['node']} failed: {$message['message']}\n" );
						$exitCode = 1;
					} elseif ( is_array( $message ) ) {
						$reporter->handle( $message );
					}
				}
			}
		}
		foreach ( array_keys( $children ) as $pid ) {
			pcntl_waitpid( $pid, $status );
		}
	}
	$reporter->flushPending();
	$seconds = min( microtime( true ), $endAt ) - $startAt;
	$pdo = ConnectionFactory::create( $dbConfig );
	$sizes = sessionSimTableSizes( $cfg, $dbConfig, $pdo );
	$summary = $reporter->summarize( $seconds, [ 'runId' => $runId ] );
	echo "\nTable sizes at the end (before cleanup; MySQL row counts are estimates)\n$sizes\n\n";
	if ( $cfg['json'] ) {
		file_put_contents( $cfg['json'], json_encode( $summary, JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR ) );
		echo "Wrote {$cfg['json']}\n";
	}
	$pdo = null;
	sessionSimCleanup( $cfg, $dbConfig );
	return $exitCode;
}

exit( sessionSimMain( $argv ) );
