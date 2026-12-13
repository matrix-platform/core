#!/bin/bash
set -euo pipefail

cd "$(dirname "$0")/.."

. tests/env.sh

PHPUNIT=tests/tools/vendor/bin/phpunit

if [ ! -x "$PHPUNIT" ]; then
    composer install -q -d tests/tools
fi

suite=${1:-all}
[ $# -gt 0 ] && shift

echo "PHP $("$PHP" -r 'echo PHP_VERSION;'), vendor $MATRIX_VENDOR"

if [ "$suite" = unit ]; then
    "$PHP" "$PHPUNIT" --testsuite unit "$@"
    exit
fi

if [ -z "${TEST_DB_DSN:-}" ]; then
    PG=$(mktemp -d)
    trap 'pg_ctl -D "$PG/data" stop -m fast >/dev/null 2>&1 || true; rm -rf "$PG"' EXIT
    initdb -D "$PG/data" -A trust -U "$(id -un)" >/dev/null
    pg_ctl -D "$PG/data" -l "$PG/log" -w -o "-k $PG -c listen_addresses=''" start >/dev/null
    createdb -h "$PG" matrix_test
    psql -h "$PG" -d matrix_test -q -v ON_ERROR_STOP=1 -f doc/pgsql/sequence.sql -f doc/pgsql/table.sql -f doc/pgsql/data.sql >/dev/null
    export TEST_DB_DSN="pgsql:host=$PG;dbname=matrix_test"
    export TEST_DB_USER="$(id -un)"
fi

case $suite in
    all) "$PHP" "$PHPUNIT" "$@" ;;
    integration) "$PHP" "$PHPUNIT" --testsuite integration "$@" ;;
    *) "$PHP" "$PHPUNIT" "$suite" "$@" ;;
esac
