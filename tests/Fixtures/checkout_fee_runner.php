<?php

// Runs tpay_add_checkout_fee_for_gateway() of tpay-functions.php in a separate PHP process (that file declares
// functions that tests/Stubs/wp.php stubs as well) and prints a JSON report: PHP warnings / notices and added fees.
// Usage: php checkout_fee_runner.php <value of the option global_enable_fee, "-" = not configured>

define('ABSPATH', __DIR__);

$GLOBALS['tpay_report'] = ['errors' => [], 'fees' => []];
set_error_handler(static function ($severity, $message) {
    $GLOBALS['tpay_report']['errors'][] = $message;

    return true;
});

$GLOBALS['tpay_options'] = ['global_amount_fee' => '5', 'global_percentage_fee' => '2'];
if ('-' !== $argv[1]) {
    $GLOBALS['tpay_options']['global_enable_fee'] = $argv[1];
}

function get_option($option, $default = false)
{
    return 'tpay_settings_option_name' === $option ? $GLOBALS['tpay_options'] : $default;
}

function WC()
{
    return (object) [
        'session' => new class () {
            public function get($key)
            {
                return 'tpaypbl';
            }
        },
        'cart' => new class () {
            public $cart_contents_total = 100.0;
            public $shipping_total = 0.0;

            public function add_fee($name, $amount)
            {
                $GLOBALS['tpay_report']['fees'][] = [$name, $amount];
            }
        },
    ];
}

require __DIR__.'/../../tpay-functions.php';

tpay_add_checkout_fee_for_gateway();

echo json_encode($GLOBALS['tpay_report']);
