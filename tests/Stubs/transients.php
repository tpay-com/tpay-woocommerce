<?php

// Transients API backed by $GLOBALS['tpay_test_transients'] (key => value), without expiration.
if (!function_exists('get_transient')) {
    function get_transient($transient)
    {
        return $GLOBALS['tpay_test_transients'][$transient] ?? false;
    }
}

if (!function_exists('set_transient')) {
    function set_transient($transient, $value, $expiration = 0)
    {
        $GLOBALS['tpay_test_transients'][$transient] = $value;

        return true;
    }
}

if (!function_exists('delete_transient')) {
    function delete_transient($transient)
    {
        unset($GLOBALS['tpay_test_transients'][$transient]);

        return true;
    }
}
