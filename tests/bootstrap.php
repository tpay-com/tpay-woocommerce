<?php

// Unit tests of plugin logic without WordPress / WooCommerce. WP/WC classes used by the tested code are stubbed in
// tests/Stubs. tpay-openapi-php and its libraries are loaded from vendor/ (composer install) or from the directories
// given in TPAY_SDK_SRC (SDK sources), PSR_LOG_SRC (psr/log sources) and TPAY_VENDOR_DIR (a Composer vendor directory
// with psr/http-client, psr/http-factory, psr/http-message, phpseclib and paragonie/constant_time_encoding, needed by
// tpay-openapi-php 3.x); tests that need the SDK are skipped when it is unavailable.
// the plugin files end with exit() when loaded outside WordPress
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__.'/');
}

$vendor = rtrim(getenv('TPAY_VENDOR_DIR') ?: __DIR__.'/../vendor', '/');
$psr4 = [
    'Tpay\\OpenApi\\' => [getenv('TPAY_SDK_SRC') ?: $vendor.'/tpay-com/tpay-openapi-php/src'],
    'Psr\\Log\\' => [getenv('PSR_LOG_SRC') ?: $vendor.'/psr/log/Psr/Log'],
    'Psr\\Http\\Client\\' => [$vendor.'/psr/http-client/src'],
    'Psr\\Http\\Message\\' => [$vendor.'/psr/http-message/src', $vendor.'/psr/http-factory/src'],
    'phpseclib3\\' => [$vendor.'/phpseclib/phpseclib/phpseclib'],
    'ParagonIE\\ConstantTime\\' => [$vendor.'/paragonie/constant_time_encoding/src'],
    'Tpay\\Tests\\' => [__DIR__],
    'Tpay\\' => [__DIR__.'/../includes'],
];

spl_autoload_register(static function ($class) use ($psr4) {
    foreach ($psr4 as $prefix => $dirs) {
        if (0 !== strpos($class, $prefix)) {
            continue;
        }
        foreach ($dirs as $dir) {
            $file = rtrim($dir, '/').'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;

                return;
            }
        }

        return;
    }
});

require_once __DIR__.'/Stubs/wp.php';
