#!/usr/bin/env bash
#
# 在容器內執行一層測試。由 ./test.sh 呼叫，平常不直接執行。
#
#   tests/run.sh <Unit|Integration> [phpunit 參數]
#
# 環境變數：
#   TEST_SHARD=<n>/<總數>     Integration 只跑其中一份
#   TEST_COVERAGE=<目錄>      把執行到的行寫進目錄，由 tests/Support/coverage-report.php 合併

set -euo pipefail

cd "$(dirname "$0")/.."

suite=$1
shift
config=phpunit.xml

if [ "$suite" = Integration ]; then
    PG=$(mktemp -d)
    trap 'pg_ctl -D "$PG/data" stop -m fast >/dev/null 2>&1 || true' EXIT
    initdb -D "$PG/data" -A trust -U matrix -E UTF8 --locale=C >/dev/null
    pg_ctl -D "$PG/data" -l "$PG/log" -w -o "-k $PG -c listen_addresses='' -c fsync=off" start >/dev/null
    createdb -h "$PG" -U matrix matrix_test
    psql -h "$PG" -U matrix -d matrix_test -q -v ON_ERROR_STOP=1 -f doc/pgsql/sequence.sql -f doc/pgsql/table.sql -f doc/pgsql/data.sql >/dev/null
    export TEST_DB_DSN="pgsql:host=$PG;dbname=matrix_test" TEST_DB_USER=matrix

    if [ -n "${TEST_SHARD:-}" ]; then
        config=/tmp/phpunit.xml
        files=$(ls "$PWD"/tests/Feature/*Test.php | awk -v n="${TEST_SHARD%/*}" -v of="${TEST_SHARD#*/}" 'NR % of == n % of { printf "<file>%s</file>", $0 }')
        sed -e "s#<directory>tests/Feature</directory>#$files#" -e "s#bootstrap=\"#&$PWD/#" -e "s#<directory>#&$PWD/#" phpunit.xml > "$config"
    fi
fi

if [ -n "${TEST_COVERAGE:-}" ]; then
    # 測試另開的 PHP 行程也要收集，所以不用命令列參數
    mkdir /tmp/ini
    printf 'pcov.enabled = 1\npcov.directory = %s\n' "$PWD" > /tmp/ini/pcov.ini
    export PHP_INI_SCAN_DIR=:/tmp/ini
fi

echo "PHP $(php -r 'echo PHP_VERSION;')"
php "$PHPUNIT_VENDOR/bin/phpunit" -c "$config" --testsuite "$suite" "$@"
