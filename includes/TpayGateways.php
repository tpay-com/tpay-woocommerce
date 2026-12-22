<?php

namespace Tpay;

use stdClass;
use Throwable;
use Tpay\Api\Client;
use Tpay\Api\Dtos\Channel;
use Tpay\Api\Transactions;
use Tpay\Ipn\IpnContext;
use WC_Admin_Settings;
use WC_Order;
use WC_Payment_Gateway;

defined('ABSPATH') || exit();

abstract class TpayGateways extends WC_Payment_Gateway
{
    /** Secret fields are rendered empty; an empty submission keeps the stored value. */
    public const SECRET_FIELDS = ['security_code', 'api_key_password'];

    public const SECRET_MASK = '********';

    /** REST v4 gateway settings route (feature "rest-api-v4"). */
    private const REST_V4_GATEWAY_ROUTE = '#^/wc/v4/settings/payment-gateways/([\w-]+)/?$#i';

    /** WooCommerce Admin routes returning raw option values: options (GET) and the Blueprint export. */
    private const REST_OPTION_ROUTES = '#^/wc-admin/(options|blueprint/export)/?$#i';

    public $has_terms_checkbox;
    public $id_seller;
    public $security_code;
    public $api_key;
    public $api_key_password;
    public $shipping;
    public $gateway_helper;
    public $request;
    public $payment_data;
    public $additional_payment_data;
    public $crc;
    public $site_domain;
    public $valid_mid = false;
    protected $tpay_numeric_id;
    protected $enable_for_shipping;
    protected static $banksGroupMicrocache = [];
    protected $cache;
    protected $config;

    /** @var Transactions */
    protected $transactions;

    /**
     * Setup general properties for the gateway.
     *
     * @param string     $id
     * @param null|mixed $tpay_numeric_id
     */
    public function __construct($id, $tpay_numeric_id = null)
    {
        $this->id = $id;
        $this->tpay_numeric_id = $tpay_numeric_id;
        $this->cache = new Helpers\Cache();

        $this->request = new Helpers\RequestHelper();
        $this->gateway_helper = new Helpers\GatewayHelper();
        $this->shipping = new Helpers\ShippingHelper();
        $this->transactions = new Transactions(new Client(null, $this->cache), $this->cache);

        $gatewaysList = self::gateways_list();
        if (!isset($gatewaysList[$this->id]) && 1 !== preg_match('/^tpaygeneric-[1-9]\d*$/D', (string) $this->id)) {
            return;
        }

        $this->setup_properties($id);
        $this->init_form_fields();
        $this->init_settings();

        if ('no' === $this->get_option('use_global')) {
            $localConfig = $this->get_config();
            $scopeSuffix = substr(hash('sha256', (string) ($localConfig['api_key'] ?? $this->id)), 0, 16);
            $this->cache = new Helpers\Cache($scopeSuffix);
            $this->transactions = new Transactions(new Client($localConfig, $this->cache), $this->cache);
        }

        $this->icon = apply_filters('woocommerce_tpay_icon', plugin_dir_url(__FILE__).'../views/img/tpay.svg');
        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description', ' ');
        $this->enable_for_shipping = $this->get_option('enable_for_shipping', []);
        $this->site_domain = rtrim(preg_replace('/\?.*/', '', str_replace('http://', 'https://', home_url('/'))), '/');

        // Saving hook
        add_action('woocommerce_update_options_payment_gateways_'.$this->id, [$this, 'process_admin_options']);

        // Payment listener/API hook
        add_action('woocommerce_api_'.$this->id, [$this, 'gateway_ipn']);
        add_filter('woocommerce_available_payment_gateways', [$this, 'unset_gateway']);
    }

    /**
     * @param array<Channel> $list
     *
     * @return array<Channel>
     */
    public function filter_out_constraints(array $list): array
    {
        return array_filter($list, function (Channel $channel) {
            foreach ($channel->constraints as $constraint) {
                if ('amount' === $constraint->field) {
                    $cart_content_total = $this->getCartTotal();

                    if ('min' == $constraint->type && $cart_content_total < $constraint->value) {
                        return false;
                    }

                    if ('max' == $constraint->type && $cart_content_total > $constraint->value) {
                        return false;
                    }
                }
            }

            return true;
        });
    }

    public function try_disable_gateway_by_cart_total($gatewayId = null)
    {
        $id = $this->id;

        if ($gatewayId) {
            $id = $gatewayId;
        }

        $values = $this->get_installments_values($id) + $this->get_generic_constraints();

        if (!isset($values[$id])) {
            return false;
        }

        if (empty($values[$id])) {
            return true;
        }

        $min = $values[$id]['min'];
        $max = $values[$id]['max'];

        $cart_content_total = $this->getCartTotal();

        return (bool) ($cart_content_total < $min || $cart_content_total > $max);
    }

    public function getCartTotal()
    {
        $orderId = absint(get_query_var('order-pay'));

        if ($orderId) {
            // the order total requires a valid order key (and owner)
            $order = wc_get_order($orderId);
            $orderKey = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : '';

            if ($order instanceof WC_Order && Helpers\OrderPayAccess::canExpose($order, $orderKey, get_current_user_id())) {
                return (float) $order->get_total();
            }

            return 0;
        }

        if (!is_admin() && function_exists('WC') && WC()->cart) {
            return self::calculate_cart_gross_total(WC()->cart);
        }

        return 0;
    }

    /** Gross cart total (with taxes and shipping), without side effects. */
    public static function calculate_cart_gross_total($cart = null): float
    {
        if (null === $cart && function_exists('WC') && null !== WC()) {
            $cart = WC()->cart;
        }

        if (!is_object($cart)) {
            return 0.0;
        }

        if (method_exists($cart, 'get_total')) {
            $total = (float) $cart->get_total('edit');
            if ($total > 0) {
                return $total;
            }
        }

        $gross = method_exists($cart, 'get_cart_contents_total')
            ? (float) $cart->get_cart_contents_total()
            : (float) ($cart->cart_contents_total ?? 0);
        if (method_exists($cart, 'get_cart_contents_tax')) {
            $gross += (float) $cart->get_cart_contents_tax();
        }
        if (method_exists($cart, 'get_shipping_total')) {
            $gross += (float) $cart->get_shipping_total();
        }
        if (method_exists($cart, 'get_shipping_tax')) {
            $gross += (float) $cart->get_shipping_tax();
        }

        return $gross;
    }

    public function process_admin_options()
    {
        $saved = parent::process_admin_options();
        $this->config = null;
        (new Helpers\Cache())->erase();
        $this->cache->erase();
        Transactions::resetMicroCache();
        self::$banksGroupMicrocache = [];
        Helpers\ApiConnection::reset();

        return $saved;
    }

    /**
     * Connection with the credentials of this gateway (global or its own); one connection per set of credentials.
     *
     * @return false|OpenApi\Api\TpayApi false when the Tpay API is unavailable (missing or wrong credentials)
     */
    public function tpay_api()
    {
        $config = $this->get_config();
        $this->api_key = $config['api_key'];
        $this->api_key_password = $config['api_key_password'];
        $this->security_code = $config['security_code'];

        $this->set_id_seller($this->api_key);
        try {
            $isProd = $this->gateway_helper->is_prod();

            return Helpers\ApiConnection::connect($this->cache, $this->api_key, $this->api_key_password, $isProd, buildInfo());
        } catch (Throwable $exception) {
            $this->gateway_helper->tpay_logger('Bramka Tpay nie została uruchomiona - brak danych lub dane niepoprawne');
            if (is_admin() && function_exists('add_settings_error') && false !== strpos($exception->getMessage(), 'Authorization error')) {
                add_settings_error('general', 'settings_updated', 'Tpay: Authorization error, wrong credentials.', 'error');
            }

            return false;
        }
    }

    /**
     * Sanitizes the per-gateway Merchant ID (used when "Use global values" is off).
     * Called by WC_Settings_API::process_admin_options() for the `merchant_id` field.
     *
     * @param string $key
     */
    public function validate_merchant_id_field($key, $value): string
    {
        $value = is_string($value) ? wp_unslash($value) : $value;

        if (Helpers\MerchantId::isInvalidInput($value)) {
            WC_Admin_Settings::add_error(__('Tpay: Merchant ID must be a positive integer. The previous value has been kept.', 'tpay'));

            return Helpers\MerchantId::sanitize($this->get_option($key));
        }

        return Helpers\MerchantId::sanitize($value);
    }

    /**
     * Secret fields are rendered empty (a placeholder shows that a value is stored).
     *
     * @param string $key
     * @param array  $data
     */
    public function generate_password_html($key, $data)
    {
        if (!in_array($key, self::SECRET_FIELDS, true)) {
            return parent::generate_password_html($key, $data);
        }

        $data['placeholder'] = '' !== (string) $this->get_option($key) ? self::SECRET_MASK : '';
        $stored = $this->settings[$key] ?? null;
        $this->settings[$key] = '';

        try {
            return $this->generate_text_html($key, array_merge($data, ['type' => 'password']));
        } finally {
            $this->settings[$key] = $stored;
        }
    }

    /**
     * An empty secret field keeps the stored secret.
     *
     * @param string $key
     */
    public function validate_password_field($key, $value)
    {
        if (!in_array($key, self::SECRET_FIELDS, true)) {
            return parent::validate_password_field($key, $value);
        }

        $value = preg_replace('/\s+/', '', (string) (is_string($value) ? wp_unslash($value) : ''));

        if ('' === $value || self::SECRET_MASK === $value) {
            return (string) $this->get_option($key);
        }

        return $value;
    }

    public static function mask_secret($value): string
    {
        return is_scalar($value) && '' !== (string) $value ? self::SECRET_MASK : '';
    }

    /**
     * Masks the Tpay secrets in GET /wc/v3/payment_gateways (filter woocommerce_rest_prepare_payment_gateway).
     *
     * @param mixed $response WP_REST_Response
     */
    public static function mask_rest_secrets($response, $gateway)
    {
        if (!$gateway instanceof self || !is_object($response) || !method_exists($response, 'get_data')) {
            return $response;
        }

        $data = $response->get_data();

        // after PUT the response is built from the submitted values: show what was stored
        $stored = function_exists('get_option') ? get_option($gateway->get_option_key()) : false;

        if (is_array($stored)) {
            foreach ([Helpers\MerchantId::OPTION_KEY, Helpers\GatewaySettingsGuard::RSA_FIELD] as $field) {
                if (isset($data['settings'][$field]) && is_array($data['settings'][$field]) && array_key_exists($field, $stored)) {
                    $data['settings'][$field]['value'] = $stored[$field];
                }
            }
        }

        foreach (self::SECRET_FIELDS as $field) {
            if (isset($data['settings'][$field]['value'])) {
                $data['settings'][$field]['value'] = self::mask_secret($data['settings'][$field]['value']);
            }
        }

        $response->set_data($data);

        return $response;
    }

    /**
     * Masks the Tpay secrets in REST v4 (`/wc/v4/settings/payment-gateways/<id>`), which has no gateway filter.
     *
     * @param mixed $result  WP_REST_Response
     * @param mixed $server  WP_REST_Server
     * @param mixed $request WP_REST_Request
     */
    public static function mask_rest_v4_secrets($result, $server = null, $request = null)
    {
        // WordPress matches REST routes case-insensitively: /wc/v4/SETTINGS/... reaches the same controller
        if (!is_object($request) || !method_exists($request, 'get_route')
            || 1 !== preg_match(self::REST_V4_GATEWAY_ROUTE, (string) $request->get_route(), $matches)
            || !Helpers\GatewaySettingsGuard::isTpayGatewayOption('woocommerce_'.$matches[1].'_settings')
            || !is_object($result) || !method_exists($result, 'get_data')
        ) {
            return $result;
        }

        $data = $result->get_data();

        if (!is_array($data)) {
            return $result;
        }

        foreach (self::SECRET_FIELDS as $field) {
            if (isset($data['values']) && is_array($data['values']) && array_key_exists($field, $data['values'])) {
                $data['values'][$field] = self::mask_secret($data['values'][$field]);
            }
        }

        if (isset($data['groups']) && is_array($data['groups'])) {
            $data['groups'] = self::mask_secret_fields_recursive($data['groups']);
        }

        $result->set_data($data);

        return $result;
    }

    /**
     * Masks the Tpay secrets in the WooCommerce Admin responses that return raw option values:
     * GET /wc-admin/options?options=... and POST /wc-admin/blueprint/export (gateway settings, WooCommerce < 11.2).
     * Values of the Tpay options are masked by option name and every stored Tpay secret is masked wherever it appears
     * (option names are matched by the database without regard to case, so the response key may differ).
     *
     * @param mixed $result  WP_REST_Response
     * @param mixed $server  WP_REST_Server
     * @param mixed $request WP_REST_Request
     */
    public static function mask_rest_option_secrets($result, $server = null, $request = null)
    {
        if (!is_object($request) || !method_exists($request, 'get_route')
            || 1 !== preg_match(self::REST_OPTION_ROUTES, (string) $request->get_route())
            || !is_object($result) || !method_exists($result, 'get_data') || !method_exists($result, 'set_data')
        ) {
            return $result;
        }

        $result->set_data(self::mask_option_secrets_recursive($result->get_data(), self::stored_secrets()));

        return $result;
    }

    /**
     * Secrets stored in the global Tpay settings and in the settings of the Tpay gateways.
     *
     * @return string[]
     */
    public static function stored_secrets(): array
    {
        $global = get_option(Helpers\GatewaySettingsGuard::GLOBAL_OPTION);
        $options = [Helpers\GatewaySettingsGuard::GLOBAL_OPTION => $global];
        $ids = Helpers\GatewaySettingsGuard::GATEWAY_IDS;

        if (is_array($global) && isset($global['global_generic_payments']) && is_array($global['global_generic_payments'])) {
            foreach ($global['global_generic_payments'] as $channelId) {
                $ids[] = 'tpaygeneric-'.(int) $channelId;
            }
        }

        foreach ($ids as $id) {
            $options['woocommerce_'.$id.'_settings'] = get_option('woocommerce_'.$id.'_settings');
        }

        $secrets = [];

        foreach ($options as $option => $value) {
            foreach (Helpers\GatewaySettingsGuard::secretFieldsOfOption($option) as $field) {
                if (is_array($value) && isset($value[$field]) && is_scalar($value[$field]) && '' !== (string) $value[$field]) {
                    $secrets[] = (string) $value[$field];
                }
            }
        }

        return array_values(array_unique($secrets));
    }

    public function set_id_seller($api_key = null)
    {
        if ($api_key) {
            if (false !== strpos($api_key, '-')) {
                $value = explode('-', $api_key);
                $this->id_seller = $value[0];
            }
        }
    }

    /** @return array */
    public static function gateways_list()
    {
        $list = [
            'tpaypbl' => [
                'name' => __('Tpay banks list', 'tpay'),
                'front_name' => __('Online payment by Tpay', 'tpay'),
                'default_description' => __('Choose payment method.', 'tpay'),
                'api' => TPAYPBL_ID,
                'group_id' => TPAYPBL,
            ],
            'tpayblik' => [
                'name' => __('Tpay Blik', 'tpay'),
                'front_name' => __('Online payment by BLIK', 'tpay'),
                'default_description' => '',
                'api' => TPAYBLIK_ID,
                'group_id' => TPAYBLIK,
            ],
            'pekaoinstallments' => [
                'name' => __('Pekao Installments', 'tpay'),
                'front_name' => __('Online payment by installments', 'tpay'),
                'default_description' => __('Installments', 'tpay'),
                'api' => TPAYPEKAOINSTALLMENTS_ID,
                'group_id' => TPAYPEKAOINSTALLMENTS,
            ],
            'tpaycc' => [
                'name' => __('Tpay Credit Card standard', 'tpay'),
                'front_name' => __('Online payment by Credit Card', 'tpay'),
                'default_description' => __('You will be redirected to tpay.com where you will enter your credit card details', 'tpay'),
                'api' => TPAYCC_ID,
                'group_id' => TPAYCC,
            ],
            'tpaysf' => [
                'name' => __('Tpay Credit Card SF', 'tpay'),
                'front_name' => __('Online payment by Credit Card SF', 'tpay'),
                'default_description' => '',
                'api' => TPAYSF_ID,
                'group_id' => TPAYSF,
            ],
        ];

        return apply_filters('tpay_generic_gateway_list', $list);
    }

    /**
     * @param string $field
     *
     * @return string
     */
    public function gateway_data($field)
    {
        $names = self::gateways_list();
        if (isset($names[$this->id][$field])) {
            return (string) $names[$this->id][$field];
        }

        if ('api' === $field) {
            return (string) $this->id;
        }

        if ('name' === $field || 'front_name' === $field) {
            return (string) ($this->get_option('title') ?: $this->id);
        }

        return '';
    }

    public function init_form_fields()
    {
        $this->tpay_init_form_fields();
    }

    /** @param bool $custom_order */
    public function tpay_init_form_fields($custom_order = false, $blik0 = false, $sf = false, $installments = false)
    {
        $gatewayNotificationUrl = add_query_arg('wc-api', $this->id, home_url('/'));

        $this->form_fields = array_merge(
            $this->get_form_fields_basic(),
            $this->get_form_field_config(),
            $this->get_form_field_info(),
            $custom_order ? Tpay::get_form_custom_order() : [],
            $blik0 ? TpayBlik::get_form_blik0() : [],
            $sf ? TpaySF::get_form_sf() : [],
            $installments ? PekaoInstallments::get_form_installments() : [],
            [
                'notifications_url' => [
                    'title' => __('Your address for notifications', 'tpay'),
                    'type' => 'title',
                    'description' => esc_html($gatewayNotificationUrl),
                ],
            ]
        );
    }

    /** @return false|string */
    public function tpay_get_option(array $key)
    {
        if (count($key) < 2) {
            return false;
        }

        $option = get_option($key[0]);

        if (false === is_array($option)) {
            return false;
        }

        return $option[$key[1]] ?? false;
    }

    /** Check If The Gateway Is Available For Use. */
    public function is_available(): bool
    {
        if (!parent::is_available()) {
            return false;
        }

        $orderPayId = absint(get_query_var('order-pay'));
        $isOrderPay = $orderPayId > 0;
        $order = null;

        if ($isOrderPay) {
            $order = wc_get_order($orderPayId);
            if (!$order instanceof WC_Order) {
                return false;
            }
        }

        if (!empty($this->enable_for_shipping)) {
            if ($order instanceof WC_Order) {
                $orderShippingItems = $order->get_shipping_methods();
                $virtualOrder = empty($orderShippingItems) && !$this->orderHasPhysicalProducts($order);

                if (!$virtualOrder) {
                    if (empty($orderShippingItems)) {
                        return false;
                    }

                    $canonicalRateIds = $this->shipping->get_canonical_order_shipping_item_rate_ids($orderShippingItems);
                    if (!count($this->shipping->get_matching_rates($canonicalRateIds, $this->enable_for_shipping))) {
                        return false;
                    }
                }
            } elseif (WC()->cart) {
                $products = WC()->cart->get_cart_contents();
                $virtualCart = !empty($products);

                foreach ($products as $product) {
                    if (!isset($product['data']) || !is_object($product['data']) || false === $product['data']->is_virtual()) {
                        $virtualCart = false;
                        break;
                    }
                }

                if (!$virtualCart && !empty($products)) {
                    $chosenShippingMethods = WC()->session ? WC()->session->get('chosen_shipping_methods') : [];
                    $canonicalRateIds = $this->shipping->get_canonical_package_rate_ids($chosenShippingMethods);

                    if (!count($this->shipping->get_matching_rates($canonicalRateIds, $this->enable_for_shipping))) {
                        return false;
                    }
                }
            }
        }

        return !($isOrderPay && !$this->tpay_api());
    }

    public function set_payment_data($order, $channelId)
    {
        $payer_data = $this->gateway_helper->payer_data($order, tpayOption('global_tax_id_meta_field_name'));
        $merchant_email = get_option('admin_email');

        if (tpayOption('global_merchant_email')) {
            $merchant_email = tpayOption('global_merchant_email');
        }

        $this->payment_data = [
            'description' => __('Order', 'tpay').' #'.$order->get_id(),
            'hiddenDescription' => $this->crc,
            'amount' => $order->get_total(),
            'pay' => [
                'channelId' => (int) $channelId,
                'method' => 'pay_by_link',
            ],
            'payer' => $payer_data,
            'lang' => tpay_lang(),
            'callbacks' => [
                'payerUrls' => [
                    'success' => $this->get_return_url($order),
                    'error' => wc_get_checkout_url(),
                ],
                'notification' => [
                    'url' => add_query_arg('wc-api', $this->gateway_data('api'), home_url('/')),
                    'email' => $merchant_email,
                ],
            ],
        ];
    }

    public function process_transaction(WC_Order $order)
    {
        $this->payment_data = apply_filters('tpay_transport_before_transaction', $this->payment_data, $order);
        $api = $this->tpay_api();
        if (!$api) {
            return [
                'result' => 'error',
                'message' => __('Unable to create transaction', 'tpay'),
            ];
        }

        try {
            $transaction = $api->transactions()->createTransactionWithInstantRedirection($this->payment_data);
            apply_filters('tpay_transport_after_transaction', $transaction, $order);
        } catch (Throwable $e) {
            $this->gateway_helper->tpay_logger(self::sanitize_log_message($e->getMessage()));

            return [
                'result' => 'error',
                'message' => __('Unable to create transaction', 'tpay'),
            ];
        }

        if (is_array($transaction) && isset($transaction['transactionPaymentUrl'])) {
            return $transaction;
        }

        return [
            'result' => 'error',
            'message' => __('Unable to create transaction', 'tpay'),
        ];
    }

    /** Random, not guessable CRC (32 hex characters, as before). */
    public function createCRC($order_id): string
    {
        return bin2hex(random_bytes(16));
    }

    /** @return array<Channel> */
    public function channels(): array
    {
        return $this->transactions->channels();
    }

    public function getBanksList($onlineOnly = false)
    {
        $scopeKey = ('no' === $this->get_option('use_global') ? $this->id : 'global').':'.($onlineOnly ? 'online' : 'all');
        if (array_key_exists($scopeKey, self::$banksGroupMicrocache) && null !== self::$banksGroupMicrocache[$scopeKey]) {
            return self::$banksGroupMicrocache[$scopeKey];
        }

        $cacheKey = 'tpay_getBanksList-'.($onlineOnly ? 'online' : 'all');
        $cached = $this->cache->get($cacheKey);

        if (is_array($cached) && !empty($cached)) {
            self::$banksGroupMicrocache[$scopeKey] = $cached;

            return $cached;
        }

        $api = $this->tpay_api();

        if (!$api) {
            return [];
        }
        $ttl = 1200;

        try {
            $result = $api->transactions()->getBankGroups($onlineOnly);
        } catch (Throwable $exception) {
            $result = ['groups' => [], 'result' => 'fail'];
        }

        if (!is_array($result) || !isset($result['result']) || 'success' !== $result['result']) {
            $ttl = 60;
            $this->gateway_helper->tpay_logger('Nieudana próba pobrania listy banków');
        }

        $groups = isset($result['groups']) && is_array($result['groups']) ? $result['groups'] : [];
        self::$banksGroupMicrocache[$scopeKey] = $groups;
        $this->cache->set($cacheKey, $groups, $ttl);

        return $groups;
    }

    /**
     * @param int        $order_id
     * @param null|float $amount
     * @param string     $reason
     */
    public function process_refund($order_id, $amount = null, $reason = ''): bool
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return false;
        }

        $transactionId = trim((string) $order->get_transaction_id());
        if ('' === $transactionId) {
            $this->gateway_helper->tpay_logger('Nie udało się utworzyć zwrotu - brak transaction_id w zamówieniu '.$order->get_id());

            return false;
        }

        $api = $this->tpay_api();
        if (!$api) {
            $this->gateway_helper->tpay_logger('Nie udało się utworzyć zwrotu - brak połączenia z API Tpay');

            return false;
        }

        try {
            $result = $api->transactions()->createRefundByTransactionId(['amount' => $amount], $transactionId);

            if (is_array($result) && 'success' == ($result['result'] ?? null) && 'correct' == ($result['status'] ?? null)) {
                return true;
            }

            $maskedResult = OpenApi\Utilities\SensitiveDataMasker::maskData($result);
            $this->gateway_helper->tpay_logger('Nieudana próba zwrotu, odpowiedź z Tpay: '.self::sanitize_log_message((string) json_encode($maskedResult)));

            return false;
        } catch (Throwable $exception) {
            $this->gateway_helper->tpay_logger('Nie udało się utworzyć zwrotu: '.self::sanitize_log_message($exception->getMessage()));
            error_log("Can't process refund");

            return false;
        }
    }

    public function gateway_ipn()
    {
        // Plain text answer without request data; details go to the plugin log only.
        self::send_ipn_headers();

        if ('POST' !== $_SERVER['REQUEST_METHOD']) {
            http_response_code(404);
            echo 'Not Found';
            exit();
        }

        try {
            $context = new IpnContext();
            $context->handle($this->get_config());

            http_response_code(200);
            echo 'TRUE';
            exit();
        } catch (Throwable $exception) {
            $this->gateway_helper->tpay_logger('IPN error: '.self::sanitize_log_message($exception->getMessage()));

            http_response_code(400);
            echo 'FALSE';
            exit();
        }
    }

    /** Headers for every response of the notification endpoint. */
    public static function send_ipn_headers(): void
    {
        if (headers_sent()) {
            return;
        }

        header('Content-Type: text/plain; charset=UTF-8', true);
        header('X-Content-Type-Options: nosniff', true);
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'", true);
        header('Cache-Control: no-store', true);
    }

    /** Strips control chars and limits the length of a log message. */
    public static function sanitize_log_message(string $message): string
    {
        $message = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message);

        return strlen($message) > 500 ? substr($message, 0, 500).'...' : $message;
    }

    public function unset_gateway(array $gateways): array
    {
        if ('PLN' !== get_woocommerce_currency()
            || false === $this->payment_gateway_is_enabled()
            || true === $this->try_disable_gateway_by_cart_total()
            || false === $this->is_on_banks_list()
        ) {
            unset($gateways[$this->id]);
        }

        return $gateways;
    }

    public function payment_gateway_is_enabled(): bool
    {
        return 'yes' === $this->tpay_get_option(['woocommerce_'.$this->id.'_settings', 'enabled']);
    }

    protected function get_config(): array
    {
        if (!$this->config) {
            $this->config = (new Helpers\ConfigProvider())->get_config($this);
        }

        return $this->config;
    }

    /** @param string $id */
    protected function setup_properties($id)
    {
        $this->id = $id;
        $this->method_title = $this->gateway_data('name');
        $this->method_description = __('Official Tpay payment gateway for WooCommerce.', 'tpay');
        $this->has_fields = false;
        $this->supports = ['products', 'refunds'];
    }

    private function orderHasPhysicalProducts(WC_Order $order): bool
    {
        if (method_exists($order, 'needs_shipping_address') && $order->needs_shipping_address()) {
            return true;
        }

        if (!method_exists($order, 'get_items')) {
            return false;
        }

        $items = $order->get_items();
        if (empty($items)) {
            return false;
        }

        foreach ($items as $item) {
            if (is_object($item) && method_exists($item, 'get_product')) {
                $product = $item->get_product();
                if (is_object($product) && method_exists($product, 'is_virtual') && !$product->is_virtual()) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array */
    private function get_form_fields_basic()
    {
        return [
            'enabled' => [
                'title' => __('Launch payment', 'tpay'),
                'label' => __('Enable Tpay payment method', 'tpay'),
                'type' => 'checkbox',
                'description' => __(
                    'If you do not already have Tpay account, <a href="https://register.tpay.com/" target="_blank">please register</a>.',
                    'tpay'
                ),
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'tpay'),
                'type' => 'text',
                'description' => __('Title of Tpay Payment Gateway that users sees on Checkout page.', 'tpay'),
                'default' => self::gateways_list()[$this->id]['front_name'] ?? $this->id,
                'desc_tip' => true,
            ],
            'use_global' => [
                'title' => __('Use global values', 'tpay'),
                'type' => 'checkbox',
                'label' => __('Use global values.', 'tpay'),
                'default' => 'yes',
                'description' => __('Function uses data from Tpay Settings', 'tpay'),
                'desc_tip' => true,
                'custom_attributes' => ['data-toggle-global' => '1'],
            ],
        ];
    }

    /** @return array */
    private function get_form_field_config()
    {
        $config = [];

        $fields = TpaySettings::tpay_fields();
        $settings = [];
        foreach ($fields as $field => $desc) {
            $globalValue = $this->tpay_get_option(['tpay_settings_option_name', 'global_'.$field]);

            if (in_array($field, self::SECRET_FIELDS, true)) {
                // the global secrets are not shown on this page
                $settings[$field] = [
                    'title' => $desc['label'],
                    'type' => 'password',
                    'description' => $desc['description'],
                    'desc_tip' => true,
                    'custom_attributes' => [
                        'data-global' => 'can-be-global',
                        'global-value' => self::mask_secret($globalValue),
                        'autocomplete' => 'new-password',
                    ],
                ];

                continue;
            }

            $settings[$field] = [
                'title' => $desc['label'],
                'type' => 'text',
                'description' => $desc['description'],
                'desc_tip' => true,
                'custom_attributes' => [
                    'data-global' => 'can-be-global',
                    'global-value' => $globalValue,
                    'local-value' => $this->tpay_get_option(['woocommerce_'.$this->id.'_settings', $field]),
                ],
            ];
        }
        $config += $settings;

        return $config;
    }

    /** @return array */
    private function get_form_field_info()
    {
        return [
            'description' => [
                'title' => __('Description', 'tpay'),
                'type' => 'text',
                'description' => __('Description of Tpay Payment Gateway that users sees on Checkout page.', 'tpay'),
                'default' => self::gateways_list()[$this->id]['default_description'] ?? '',
                'desc_tip' => true,
            ],

            'enable_for_shipping' => [
                'title' => __('Enable for shipping methods', 'tpay'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'css' => 'width: 400px;',
                'default' => '',
                'description' => __(
                    'If Tpay is only available for certain methods, set it up here. Leave blank to enable for all methods.',
                    'tpay'
                ),
                'options' => $this->shipping->shipping_methods(),
                'desc_tip' => true,
                'custom_attributes' => [
                    'data-placeholder' => __('Select shipping methods', 'tpay'),
                ],
            ],
        ];
    }

    private function is_on_banks_list(): bool
    {
        if (null === $this->tpay_numeric_id && count($this->getBanksList())) {
            return true;
        }

        foreach ($this->getBanksList() as $item) {
            if ($item['id'] == $this->tpay_numeric_id) {
                return true;
            }
        }

        return false;
    }

    private function get_installments_values(string $id): array
    {
        $valuesNames = [
            TPAYPEKAOINSTALLMENTS => TPAYPEKAOINSTALLMENTS_ID,
        ];
        $values = [
            TPAYPEKAOINSTALLMENTS_ID => [],
        ];

        if (!in_array($id, array_values($valuesNames))) {
            return $values;
        }

        $lookedId = array_flip($valuesNames)[$id];

        $channels = [];
        try {
            $channels = $this->channels();
        } catch (Throwable $e) {
            $this->gateway_helper->tpay_logger('Błąd podczas pobierania kanałów płatności: '.$e->getMessage());
        }

        foreach ($channels as $channel) {
            $groupId = !empty($channel->groups) ? $channel->groups[0]->id : null;

            if ($groupId === $lookedId && isset($channel->constraints[1]->value)) {
                $values[$valuesNames[$groupId]] = [
                    'min' => (float) $channel->constraints[0]->value,
                    'max' => (float) $channel->constraints[1]->value,
                ];
            }
        }

        return $values;
    }

    private function get_generic_constraints(): array
    {
        $genericPayments = tpayOption('global_generic_payments') ?? [];
        $genericPayments = is_array($genericPayments) ? array_map('intval', $genericPayments) : [];

        $channels = [];
        try {
            $channels = $this->channels();
        } catch (Throwable $e) {
            $this->gateway_helper->tpay_logger('Błąd podczas pobierania kanałów płatności: '.$e->getMessage());
        }

        $values = [];
        foreach ($channels as $channel) {
            if (in_array((int) $channel->id, $genericPayments, true) && isset($channel->constraints[1]->value)) {
                $values['tpaygeneric-'.$channel->id] = [
                    'min' => (float) $channel->constraints[0]->value,
                    'max' => (float) $channel->constraints[1]->value,
                ];
            }
        }

        return $values;
    }

    /**
     * Option values keyed by a Tpay option name get their secret fields masked; any stored secret is masked as well.
     * Arrays and stdClass objects (the Blueprint export) are walked at any depth.
     *
     * @param string[] $secrets
     */
    private static function mask_option_secrets_recursive($data, array $secrets)
    {
        if (is_string($data)) {
            return in_array($data, $secrets, true) ? self::SECRET_MASK : $data;
        }

        $isObject = $data instanceof stdClass;

        if (!is_array($data) && !$isObject) {
            return $data;
        }

        $items = $isObject ? get_object_vars($data) : $data;

        foreach ($items as $key => $item) {
            $fields = Helpers\GatewaySettingsGuard::secretFieldsOfOption((string) $key);

            if ([] !== $fields && (is_array($item) || $item instanceof stdClass)) {
                $values = is_array($item) ? $item : get_object_vars($item);

                foreach ($fields as $field) {
                    if (array_key_exists($field, $values)) {
                        $values[$field] = self::mask_secret($values[$field]);
                    }
                }

                $item = is_array($item) ? $values : (object) $values;
            }

            $items[$key] = self::mask_option_secrets_recursive($item, $secrets);
        }

        return $isObject ? (object) $items : $items;
    }

    /** Field definitions (`['id' => 'security_code', 'value' => ...]`) at any depth get a masked value. */
    private static function mask_secret_fields_recursive(array $data): array
    {
        if (isset($data['id']) && is_string($data['id']) && in_array($data['id'], self::SECRET_FIELDS, true)) {
            foreach (['value', 'default'] as $key) {
                if (array_key_exists($key, $data)) {
                    $data[$key] = self::mask_secret($data[$key]);
                }
            }
        }

        foreach ($data as $key => $item) {
            if (is_array($item)) {
                $data[$key] = self::mask_secret_fields_recursive($item);
            }
        }

        return $data;
    }
}
