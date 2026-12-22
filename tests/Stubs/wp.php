<?php

// Minimal stand-ins for WooCommerce / WordPress symbols used by UpdateOrderStatus.
// Every call to a state-changing WC_Order method is recorded, so tests can assert that nothing was changed.

if (!class_exists('WC_Order')) {
    class WC_Order
    {
        /** @var array<int, array{0: string, 1: array}> */
        public $calls = [];

        public $status = 'pending';
        public $datePaid;
        public $meta = [];
        public $paymentMethod = 'tpaypbl';
        public $customerId = 0;
        public $orderKey = 'wc_order_testkey';
        private $total;
        private $currency;

        public function __construct(string $total = '100.00', string $currency = 'PLN')
        {
            $this->total = $total;
            $this->currency = $currency;
        }

        public function __call($name, $arguments)
        {
            $this->calls[] = [$name, $arguments];
        }

        public function get_total()
        {
            return $this->total;
        }

        public function get_currency()
        {
            return $this->currency;
        }

        public function get_id()
        {
            return 123;
        }

        public function get_transaction_id()
        {
            return 'TR-TEST';
        }

        public function needs_processing()
        {
            return true;
        }

        public function get_status()
        {
            return $this->status;
        }

        public function has_status($status)
        {
            return in_array($this->status, (array) $status, true);
        }

        public function is_paid()
        {
            return in_array($this->status, ['processing', 'completed'], true);
        }

        public function needs_payment()
        {
            return in_array($this->status, ['pending', 'failed'], true) && $this->total > 0;
        }

        public function get_date_paid()
        {
            return $this->datePaid;
        }

        public function get_meta($key)
        {
            return $this->meta[$key] ?? '';
        }

        public function get_payment_method()
        {
            return $this->paymentMethod;
        }

        public function get_customer_id()
        {
            return $this->customerId;
        }

        public function get_order_key()
        {
            return $this->orderKey;
        }

        /**
         * Mirrors WC_Order::payment_complete(): changes only statuses valid for payment complete, and returns true
         * also when it changed nothing (false only when saving failed).
         */
        public function payment_complete($transactionId = '')
        {
            $this->calls[] = ['payment_complete', [$transactionId]];

            if (!in_array($this->status, ['on-hold', 'pending', 'failed', 'cancelled'], true)) {
                return true;
            }

            $this->status = 'processing';
            $this->datePaid = $this->datePaid ?: 'now';

            return true;
        }

        public function update_status($status, $note = '')
        {
            $this->calls[] = ['update_status', [$status, $note]];
            $this->status = $status;
        }

        public function update_meta_data($key, $value)
        {
            $this->calls[] = ['update_meta_data', [$key, $value]];
            $this->meta[$key] = $value;
        }

        /** Names of the state-changing methods called (in order). */
        public function calledMethods(): array
        {
            return array_map(static function ($call) {
                return $call[0];
            }, $this->calls);
        }
    }
}

if (!class_exists('WC_Payment_Gateway')) {
    /**
     * Minimal WC_Settings_API behaviour used by TpayGateways (rendering / validation of settings fields).
     */
    abstract class WC_Payment_Gateway
    {
        public $id = 'tpaypbl';
        public $settings = [];

        public function get_option($key, $empty_value = null)
        {
            return $this->settings[$key] ?? $empty_value;
        }

        public function get_option_key()
        {
            return 'woocommerce_'.$this->id.'_settings';
        }

        public function generate_text_html($key, $data)
        {
            return sprintf(
                '<input type="%s" name="woocommerce_%s_%s" value="%s" placeholder="%s" />',
                htmlspecialchars($data['type'] ?? 'text', ENT_QUOTES),
                $this->id,
                $key,
                htmlspecialchars((string) $this->get_option($key), ENT_QUOTES),
                htmlspecialchars((string) ($data['placeholder'] ?? ''), ENT_QUOTES)
            );
        }

        public function generate_password_html($key, $data)
        {
            $data['type'] = 'password';

            return $this->generate_text_html($key, $data);
        }

        public function validate_password_field($key, $value)
        {
            return trim(stripslashes((string) $value));
        }
    }
}

// apply_filters() without callbacks; a test may set $GLOBALS['tpay_test_filters'][hook] = callable.
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args)
    {
        return isset($GLOBALS['tpay_test_filters'][$hook]) ? $GLOBALS['tpay_test_filters'][$hook]($value, ...$args) : $value;
    }
}

// get_current_user_id(): a test may set $GLOBALS['tpay_test_current_user_id'] (0 = guest).
if (!function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        return $GLOBALS['tpay_test_current_user_id'] ?? 0;
    }
}

// current_user_can(): a test may set $GLOBALS['tpay_test_user_can'] (false = no capability).
if (!function_exists('current_user_can')) {
    function current_user_can($capability, ...$args)
    {
        return $GLOBALS['tpay_test_user_can'] ?? true;
    }
}

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

if (!function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return is_string($value) ? stripslashes($value) : $value;
    }
}

foreach (['TPAYPBL_ID' => 'tpaypbl', 'TPAYBLIK_ID' => 'tpayblik'] as $tpayConst => $tpayValue) {
    if (!defined($tpayConst)) {
        define($tpayConst, $tpayValue);
    }
}

if (!function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return $text;
    }
}

// Same as tpayOption() of tpay-functions.php: the plugin settings are the option `tpay_settings_option_name`.
if (!function_exists('tpayOption')) {
    function tpayOption($name = null, $scope = 'tpay_settings_option_name')
    {
        $options = get_option($scope);

        if (empty($options)) {
            return;
        }

        return null === $name ? $options : ($options[$name] ?? null);
    }
}

if (!function_exists('buildInfo')) {
    function buildInfo(): string
    {
        return 'woocommerce:test|tpay-woocommerce:test';
    }
}

if (!function_exists('is_admin')) {
    function is_admin()
    {
        return !empty($GLOBALS['tpay_test_is_admin']);
    }
}

// Settings errors are recorded in $GLOBALS['tpay_test_settings_errors'].
if (!function_exists('add_settings_error')) {
    function add_settings_error($setting, $code, $message, $type = 'error')
    {
        $GLOBALS['tpay_test_settings_errors'][] = $message;
    }
}

// WC_Logger stand-in: messages are recorded in $GLOBALS['tpay_test_log'].
if (!function_exists('wc_get_logger')) {
    function wc_get_logger()
    {
        return new class () {
            public function __call($level, $arguments)
            {
                $GLOBALS['tpay_test_log'][] = [$level, $arguments[0] ?? null];
            }
        };
    }
}

// Options API backed by $GLOBALS['tpay_test_options'] (option name => value).
if (!function_exists('get_option')) {
    function get_option($option, $default = false)
    {
        return array_key_exists($option, $GLOBALS['tpay_test_options'] ?? []) ? $GLOBALS['tpay_test_options'][$option] : $default;
    }
}

if (!function_exists('update_option')) {
    function update_option($option, $value, $autoload = null)
    {
        $GLOBALS['tpay_test_options'][$option] = $value;

        return true;
    }
}

// wc_get_order(): $GLOBALS['tpay_test_order_by_id'][id] or a new WC_Order.
if (!function_exists('wc_get_order')) {
    function wc_get_order($id = false)
    {
        return $GLOBALS['tpay_test_order_by_id'][$id] ?? new WC_Order();
    }
}

// wc_get_orders() by meta: $GLOBALS['tpay_test_orders'][meta_key][meta_value] = orders; queries are recorded in
// $GLOBALS['tpay_test_order_queries'].
if (!function_exists('wc_get_orders')) {
    function wc_get_orders($args)
    {
        $GLOBALS['tpay_test_order_queries'][] = $args;

        return $GLOBALS['tpay_test_orders'][$args['meta_key'] ?? ''][$args['meta_value'] ?? ''] ?? [];
    }
}

// Notices for the customer, recorded in $GLOBALS['tpay_test_notices'].
if (!function_exists('wc_add_notice')) {
    function wc_add_notice($message, $notice_type = 'success', $data = [])
    {
        $GLOBALS['tpay_test_notices'][] = [$notice_type, $message];
    }
}

// URLs and language used when a transaction is created (Tpay::payByTransfer()).
if (!function_exists('tpay_lang')) {
    function tpay_lang(): string
    {
        return 'pl';
    }
}

if (!function_exists('wc_get_checkout_url')) {
    function wc_get_checkout_url()
    {
        return 'https://shop.example/checkout/';
    }
}

if (!function_exists('home_url')) {
    function home_url($path = '')
    {
        return 'https://shop.example'.$path;
    }
}

if (!function_exists('add_query_arg')) {
    function add_query_arg($key, $value, $url)
    {
        return $url.'?'.$key.'='.$value;
    }
}

require_once __DIR__.'/wc-enums.php';
