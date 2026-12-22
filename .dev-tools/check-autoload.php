<?php

// Loads every class of tpay-openapi-php and of the prefixed PSR packages through the autoloader of the built plugin.
// Run by check-php-compat.sh on the minimum supported PHP, after php-scoper and "composer dump-autoload".
// It fails when the Composer platform check rejects the PHP version, or when the SDK refers to a class that is not
// shipped (e.g. an unprefixed Psr\... interface, while only Tpay\Vendor\Psr\... is in vendor_prefixed/).

$root = dirname(__DIR__);
$current = 'vendor/autoload.php';

register_shutdown_function(static function () use (&$current) {
    if (null !== $current) {
        fwrite(STDERR, sprintf("::error::Autoload check failed on PHP %s while loading %s\n", PHP_VERSION, $current));
    }
});

require $root.'/vendor/autoload.php';

$classMap = require $root.'/vendor/composer/autoload_classmap.php';
$loaded = 0;

foreach (array_keys($classMap) as $class) {
    if (0 !== strpos($class, 'Tpay\\OpenApi\\') && 0 !== strpos($class, 'Tpay\\Vendor\\Psr\\')) {
        continue;
    }

    $current = $class;
    if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
        exit(1);
    }
    $loaded++;
}

if (0 === $loaded) {
    $current = 'the class map (no Tpay\\OpenApi or Tpay\\Vendor\\Psr classes, run "composer dump-autoload --optimize")';

    exit(1);
}

$current = null;
echo sprintf("Autoload OK: %d classes of tpay-openapi-php and prefixed PSR packages\n", $loaded);
