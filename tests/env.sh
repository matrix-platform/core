MATRIX_CORE=$(cd "${MATRIX_CORE:-$(dirname "${BASH_SOURCE[0]}")/..}" && pwd)

if [ -f "$MATRIX_CORE/tests/local.env" ]; then
    set -a
    . "$MATRIX_CORE/tests/local.env"
    set +a
fi

PHP=${PHP:-php}
PHP_SHORT_VERSION=$("$PHP" -r 'echo PHP_MAJOR_VERSION . PHP_MINOR_VERSION;')
PHP_CGI=${PHP_CGI:-$(dirname "$("$PHP" -r 'echo PHP_BINARY;')")/php-cgi}

if [ -z "${MATRIX_VENDOR:-}" ]; then
    eval "MATRIX_VENDOR=\${MATRIX_VENDOR_$PHP_SHORT_VERSION:-}"
fi

if [ -z "${MATRIX_VENDOR:-}" ]; then
    deps="$MATRIX_CORE/tests/deps/php$PHP_SHORT_VERSION"

    if [ ! -f "$deps/vendor/autoload.php" ] || ! cmp -s "$MATRIX_CORE/composer.json" "$deps/composer.json"; then
        mkdir -p "$deps"
        cp "$MATRIX_CORE/composer.json" "$deps/composer.json"

        if ! "$PHP" "$(command -v composer)" update -q --no-interaction -d "$deps"; then
            rm -f "$deps/composer.json"
            echo "Cannot install dependencies for PHP $PHP_SHORT_VERSION; set MATRIX_VENDOR_$PHP_SHORT_VERSION in tests/local.env" >&2
            exit 1
        fi
    fi

    MATRIX_VENDOR="$deps/vendor"
fi

export MATRIX_CORE MATRIX_VENDOR PHP PHP_CGI
