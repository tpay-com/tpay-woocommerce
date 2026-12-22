#!/usr/bin/env sh
# Checks the built plugin on the PHP version it is run with (the workflows run it on the minimum supported PHP):
#  - every PHP file of the given paths passes "php -l" (e.g. php-scoper must not print code that only parses on PHP 8),
#  - every class of tpay-openapi-php and of the prefixed PSR packages can be loaded through vendor/autoload.php
#    (a reference to a library that was prefixed and removed from vendor/ ends with "Interface not found").
# Usage (after php-scoper and "composer dump-autoload"):
#   .dev-tools/check-php-compat.sh vendor vendor_prefixed includes views tpay.php tpay-functions.php
set -eu

[ "$#" -gt 0 ] || { echo "usage: $0 <path>..."; exit 2; }

echo "PHP $(php -r 'echo PHP_VERSION;')"

errors="$(find "$@" -type f -name '*.php' -exec php -d display_errors=1 -d error_reporting=-1 -l {} \; 2>&1 | grep -v '^No syntax errors detected in ' | grep -v '^$' || true)"
if [ -n "$errors" ]; then
    echo "::error::PHP files that do not parse on PHP $(php -r 'echo PHP_VERSION;'):"
    echo "$errors" | head -n 40
    exit 1
fi
echo "Lint OK: $(find "$@" -type f -name '*.php' | wc -l) files"

php -d display_errors=1 -d error_reporting=-1 "$(dirname "$0")/check-autoload.php"
