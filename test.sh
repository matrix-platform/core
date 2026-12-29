#!/usr/bin/env bash
#
# 唯一的測試執行入口。每個工作在各自斷網的容器內執行，資料庫建在容器裡，結束後全部刪除。
#
#   ./test.sh                        # 全部：Unit、Integration，PHP 7.4 與 8.5
#   ./test.sh --layer Unit           # 只跑一層
#   ./test.sh --filter Backend       # 只跑名稱符合的測試，可與 --layer 一起用
#   ./test.sh --php 7.4              # 只用一個 PHP 版本
#   ./test.sh --coverage             # 同時收集覆蓋率，跑全部時與 tests/README.md 的基準比對
#   ./test.sh --detailed             # 結束時印出完整輸出
#
# 結束碼：0 通過；1 測試失敗；2 參數錯誤或環境未就緒。

set -euo pipefail

cd "$(dirname "$0")"

LAYER=All
FILTER=
VERSIONS='7.4 8.5'
COVERAGE=
DETAILED=
SHARDS=4

fail() { echo "$1" >&2; exit 2; }

while [ $# -gt 0 ]; do
    case $1 in
    --layer) LAYER=${2:-}; shift ;;
    --filter) FILTER=${2:-}; [ -n "$FILTER" ] || fail '--filter 需要名稱'; shift ;;
    --php) VERSIONS=${2:-}; shift ;;
    --coverage) COVERAGE=1 ;;
    --detailed) DETAILED=1 ;;
    *) fail "不認得的參數：$1" ;;
    esac
    shift
done

case $LAYER in All|Unit|Integration) ;; *) fail '--layer 只能是 Unit、Integration、All' ;; esac
case $VERSIONS in '7.4 8.5'|7.4|8.5) ;; *) fail '--php 只能是 7.4、8.5' ;; esac

for version in $VERSIONS; do
    docker build -q -t "matrix-core-test:$version" --build-arg "PHP=$version" -f tests/tools/Dockerfile . >/dev/null || fail "建立 PHP $version 測試映像失敗"
done

mkdir -p TestResults
RESULTS=$(mktemp -d "$PWD/TestResults/$(date +%Y%m%d-%H%M%S).XXXX")
chmod 777 "$RESULTS"
[ -z "$COVERAGE" ] || { mkdir "$RESULTS/coverage"; chmod 777 "$RESULTS/coverage"; }

# 程式唯讀掛載
run() {
    docker run --rm --init --network none --user www-data \
        -v "$PWD:/app:ro" -v "$RESULTS:/results" --tmpfs /tmp:mode=1777,exec \
        -e HOME=/tmp ${COVERAGE:+-e TEST_COVERAGE=/results/coverage} "$@"
}

job() {
    local name=$1 version=$2 suite=$3 shard=${4:-} code=0

    run ${shard:+-e TEST_SHARD="$shard/$SHARDS"} "matrix-core-test:$version" \
        bash tests/run.sh "$suite" --log-junit "/results/$name.xml" ${FILTER:+--filter "$FILTER"} > "$RESULTS/$name.log" 2>&1 || code=$?

    echo "$code" > "$RESULTS/$name.exit"
}

for version in $VERSIONS; do
    [ "$LAYER" = Integration ] || job "Unit-$version" "$version" Unit &

    if [ "$LAYER" != Unit ]; then
        for shard in $(seq $SHARDS); do job "Integration-$version-$shard" "$version" Integration "$shard" & done
    fi
done
wait

[ -z "$DETAILED" ] || cat "$RESULTS"/*.log

code=0
image="matrix-core-test:${VERSIONS##* }"
run "$image" php tests/Support/judge.php /results || code=1

if [ -n "$COVERAGE" ]; then
    below=0
    run "$image" php tests/Support/coverage-report.php /results/coverage /results/coverage.md || below=1
    if [ "$LAYER" = All ] && [ -z "$FILTER" ] && [ "$VERSIONS" = '7.4 8.5' ] && [ $below = 1 ]; then code=1; fi
    find "$RESULTS/coverage" -name '*.json' -delete && rmdir "$RESULTS/coverage"
fi

echo "結果：${RESULTS#"$PWD"/}/summary.md"
exit $code
