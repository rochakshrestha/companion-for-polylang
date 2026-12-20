#!/usr/bin/env bash
# Local Playwright sharding, like CI's four e2e-shard jobs. Playwright runs one worker per site
# (playwright.config.ts: tests change the shared site as they go), so a local full run is serial.
# This script gives each shard its own copied working tree, its own wp-env site on its own ports
# and runs `playwright test --shard=i/N` there; shards start in parallel.
#
# Usage: bin/e2e-local-shards.sh [--shards N] [--keep] [--] [playwright test args...]
#   --shards N   number of shards (default $E2E_SHARDS or 2; each shard starts a wp-env site)
#   --keep       leave the temporary trees and their wp-env sites for inspection
#   Any other argument is passed to every `playwright test` call, e.g. --project=block tests/e2e/dup.spec.ts
#   Ports for shard i: HTTP base+i*10 (default 8910), tests HTTP base+1+i*10 (8911), MySQL 33100+i*10
#   (33110), tests MySQL 33101+i*10 (33111). Override the bases with E2E_HTTP_PORT_BASE,
#   E2E_TESTS_HTTP_PORT_BASE, E2E_MYSQL_PORT_BASE, E2E_TESTS_MYSQL_PORT_BASE.
#   Requires Docker, curl and a working `node_modules` (npm ci).
set -uo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
SHARDS=${E2E_SHARDS:-2}
KEEP=0
PW_ARGS=()
while [[ $# -gt 0 ]]; do
	case "$1" in
		--shards)
			[[ "${2:-}" =~ ^[1-9][0-9]*$ ]] || { echo "--shards needs a positive number like 2"; exit 2; }
			SHARDS="$2"; shift ;;
		--keep) KEEP=1 ;;
		--help|-h)
			sed -n '2,15p' "$0"
			exit 0 ;;
		--)
			shift
			PW_ARGS+=("$@")
			break ;;
		*) PW_ARGS+=("$1") ;;
	esac
	shift
done

if [[ ! -e "$ROOT/node_modules" ]]; then
	echo "node_modules is missing: run npm ci first."
	exit 2
fi

# Each shard i uses base + i*10 so shard 1 (i=1) starts at base+10 (HTTP 8910 by default).
HTTP_BASE=${E2E_HTTP_PORT_BASE:-8900}
TESTS_HTTP_BASE=${E2E_TESTS_HTTP_PORT_BASE:-$(( HTTP_BASE + 1 ))}
MYSQL_BASE=${E2E_MYSQL_PORT_BASE:-33100}
TESTS_MYSQL_BASE=${E2E_TESTS_MYSQL_PORT_BASE:-$(( MYSQL_BASE + 1 ))}
# Under the repo's ignored build/ by default: Docker Desktop / remote daemons may not share /tmp, so a
# wp-env site mapped from there would be missing the plugin. Override with E2E_SHARD_ROOT if you like.
SHARD_ROOT=${E2E_SHARD_ROOT:-$ROOT/build/e2e-shards}
mkdir -p "$SHARD_ROOT"
declare -a DIRS=() PIDS=()
FAILED=0

cleanup() {
	local code=$?
	for pid in "${PIDS[@]:-}"; do
		[[ -n "$pid" ]] && kill "$pid" 2>/dev/null || true
	done
	if [[ $KEEP -eq 1 ]]; then
		for dir in "${DIRS[@]:-}"; do
			[[ -n "$dir" ]] && echo "Kept shard tree: $dir (stop it with: cd '$dir' && npx wp-env destroy --force)"
		done
	else
		for dir in "${DIRS[@]:-}"; do
			[[ -d "$dir" ]] || continue
			( cd "$dir" && npx wp-env destroy --force >/dev/null 2>&1 || true )
			rm -rf "$dir"
		done
	fi
	return "$code"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

for (( i = 1; i <= SHARDS; i++ )); do
	dir=$(mktemp -d "$SHARD_ROOT/shard-${i}-XXXXXX")
	DIRS+=("$dir")
	# Copy the working tree (modified and untracked files included) without the heavy generated dirs.
	tar -C "$ROOT" \
		--exclude=./node_modules --exclude=./vendor --exclude=./.git --exclude=./build --exclude=./dist \
		--exclude=./test-results --exclude=./playwright-report --exclude=./.wp-env.override.json \
		--exclude=./codedb.snapshot \
		-cf - . | tar -C "$dir" -xf -
	ln -s "$ROOT/node_modules" "$dir/node_modules"

	port=$(( HTTP_BASE + i * 10 ))
	tests_port=$(( TESTS_HTTP_BASE + i * 10 ))
	mysql_port=$(( MYSQL_BASE + i * 10 ))
	tests_mysql_port=$(( TESTS_MYSQL_BASE + i * 10 ))

	(
		set -euo pipefail
		cd "$dir"
		export WP_ENV_PORT="$port" WP_ENV_TESTS_PORT="$tests_port" \
			WP_ENV_MYSQL_PORT="$mysql_port" WP_ENV_TESTS_MYSQL_PORT="$tests_mysql_port"
		base_url="http://localhost:$port"
		echo "Starting wp-env on $base_url ..."
		npx wp-env start
		# Wait until Apache answers in the container: wp-env reports Done before the port is always reachable.
		ready=0
		for _ in $(seq 1 60); do
			if curl -fsS -o /dev/null "$base_url/" 2>/dev/null; then ready=1; break; fi
			sleep 1
		done
		if [[ $ready -ne 1 ]]; then
			echo "Site at $base_url did not answer within 60s"
			exit 1
		fi
		WP_BASE_URL="$base_url" npx playwright test --shard="$i/$SHARDS" "${PW_ARGS[@]}"
	) > >(sed -u "s/^/[shard $i] /") 2>&1 &
	PIDS+=($!)
done

for idx in "${!PIDS[@]}"; do
	if wait "${PIDS[$idx]}"; then
		echo "[shard $((idx + 1))] PASS"
	else
		echo "[shard $((idx + 1))] FAIL"
		FAILED=1
	fi
done
exit "$FAILED"
