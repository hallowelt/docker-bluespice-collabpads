#!/bin/bash
# Runs the session simulator (tests/bench/sessionsim.php) against a throw-away MariaDB
# or PostgreSQL container, e.g. to try options before running it against a real
# database server. Needs Docker; vendor/ must be installed.
#
# Usage: tests/run-sessionsim.sh [mysql|postgres] [sessionsim options]
# Example: tests/run-sessionsim.sh mysql --nodes 2 --sessions 50 --users 2-8 --duration 120
set -euo pipefail
cd "$(dirname "$0")/.."

TARGET="${1:-mysql}"
shift || true
NET="collabpads-sim-$$"
PW="$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
IMAGE="collabpads-backend-test:php8.5"

cleanup() {
	docker rm -f "$NET-db" >/dev/null 2>&1 || true
	docker network rm "$NET" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker build -q -t "$IMAGE" tests/docker >/dev/null
docker network create "$NET" >/dev/null

wait_for() {
	for _ in $(seq 1 60); do
		if docker exec "$NET-db" "$@" >/dev/null 2>&1; then
			return 0
		fi
		sleep 1
	done
	echo "Database did not start" >&2
	docker logs "$NET-db" >&2
	return 1
}

case "$TARGET" in
	mysql)
		docker run -d --name "$NET-db" --network "$NET" \
			-e MARIADB_DATABASE=collabpads -e MARIADB_USER=collabpads -e MARIADB_PASSWORD="$PW" \
			-e MARIADB_ROOT_PASSWORD="$PW" mariadb:11.8 >/dev/null
		wait_for sh -c "mariadb -ucollabpads -p\"\$MARIADB_PASSWORD\" -e 'SELECT 1' collabpads"
		# SHOW GLOBAL STATUS needs no extra privilege; nothing else to grant
		;;
	postgres)
		docker run -d --name "$NET-db" --network "$NET" \
			-e POSTGRES_DB=collabpads -e POSTGRES_USER=collabpads -e POSTGRES_PASSWORD="$PW" \
			postgres:17-alpine >/dev/null
		wait_for sh -c "psql -U collabpads -h 127.0.0.1 -c 'SELECT 1' collabpads"
		;;
	*)
		echo "Usage: $0 [mysql|postgres] [sessionsim options]" >&2
		exit 2
		;;
esac

# Output files (--csv, --json) are written to tests/bench/out/
mkdir -p tests/bench/out
# A terminal passes Ctrl+C on: the simulator then writes what is pending and releases its sessions
TTY=()
if [ -t 0 ]; then
	TTY=(-it)
fi
docker run --rm "${TTY[@]}" --network "$NET" -u "$(id -u):$(id -g)" -v "$PWD:/app:ro" \
	-v "$PWD/tests/bench/out:/out" -w /app \
	-e COLLABPADS_TEST_DB_TYPE="$TARGET" -e COLLABPADS_TEST_DB_HOST="$NET-db" \
	-e COLLABPADS_TEST_DB_NAME=collabpads -e COLLABPADS_TEST_DB_USER=collabpads \
	-e COLLABPADS_TEST_DB_PASSWORD="$PW" -e COLLABPADS_TEST_DB_SCHEMA=public \
	"$IMAGE" php -d display_errors=1 -d memory_limit=1G tests/bench/sessionsim.php "$@"
