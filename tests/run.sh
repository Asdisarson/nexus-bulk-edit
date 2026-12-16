#!/bin/bash
# Runs the plugin's tests inside the Local "nexus" site with WP-CLI.
# Usage: tests/run.sh [test-file ...]   (default: every tests/test-*.php)
set -u
L="$HOME/Library/Application Support/Local"
SITE="${NBE_SITE_ID:-IDO8MthiC}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WP_PATH="$(cd "$ROOT/../../.." && pwd)"
PHP="$(ls -d "$L"/lightning-services/php-8.5*/bin/darwin-arm64/bin/php | head -1)"
MYSQL_BIN="$(ls -d "$L"/lightning-services/mysql-8*/bin/darwin-arm64/bin | head -1)"
export PATH="$MYSQL_BIN:$PATH"
wp() {
	"$PHP" -c "$L/run/$SITE/conf/php/php.ini" -d mysqli.default_socket="$L/run/$SITE/mysql/mysqld.sock" -d error_reporting=E_ALL\&~E_DEPRECATED \
		/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar --path="$WP_PATH" \
		--exec='define("WP_REDIS_DISABLED",true);' ${NBE_USER:+--user="$NBE_USER"} "$@" 2>&1 | grep -v "Object Cache Pro is temporarily disabled"
}
if [ "${1:-}" = "--wp" ]; then shift; wp "$@"; exit $?; fi
files=("$@"); [ ${#files[@]} -eq 0 ] && files=("$ROOT"/tests/test-*.php)
fail=0
for f in "${files[@]}"; do
	echo "== $(basename "$f")"
	out="$(wp eval-file "$f")"; echo "$out"
	echo "$out" | grep -q "^RESULT: PASS" || fail=1
done
exit $fail
