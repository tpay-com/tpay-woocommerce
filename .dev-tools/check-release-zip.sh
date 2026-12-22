#!/usr/bin/env sh
# Checks the release ZIP before it is published.
#  - no entry is writable by group / others (e.g. after "chmod 777 -R vendor"),
#  - no development files (.github, .dev-tools, _dev, tests, composer.lock, tool configs),
#  - the runtime files are present.
# Usage: .dev-tools/check-release-zip.sh tpay-woocommerce.zip   (requires zipinfo from Info-ZIP)
set -eu

ZIP="${1:?usage: $0 <zip>}"
fail=0

writable="$(zipinfo "$ZIP" | awk 'length($1) == 10 && (substr($1, 6, 1) == "w" || substr($1, 9, 1) == "w") { print $1, $NF }')"
if [ -n "$writable" ]; then
    echo "::error::Entries writable by group/others in $ZIP:"
    echo "$writable" | head -n 20
    fail=1
fi

forbidden="$(zipinfo -1 "$ZIP" | grep -E '^(\.github|\.dev-tools|\.phive|_dev|tests|cache)/|^(composer\.lock|\.php-cs-fixer\.php|\.phpcs\.xml|phpunit\.xml\.dist|\.gitignore|\.gitattributes)$' || true)"
if [ -n "$forbidden" ]; then
    echo "::error::Development files in $ZIP:"
    echo "$forbidden" | head -n 20
    fail=1
fi

for required in tpay.php tpay-functions.php vendor/autoload.php vendor/tpay-com/tpay-openapi-php/composer.json; do
    if ! zipinfo -1 "$ZIP" | grep -qxF "$required"; then
        echo "::error::Missing $required in $ZIP"
        fail=1
    fi
done

if ! zipinfo -1 "$ZIP" | grep -q '^vendor_prefixed/.*\.php$'; then
    echo "::error::Missing vendor_prefixed/*.php in $ZIP"
    fail=1
fi

[ "$fail" -eq 0 ] && echo "Release ZIP check OK: $ZIP"
exit "$fail"
