<?php

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use Tpay\Api\Client;
use Tpay\Api\Transactions;
use Tpay\Helpers\BlikZeroPolicy;
use Tpay\Helpers\Cache;
use Tpay\Helpers\GatewayHelper;
use Tpay\Helpers\MerchantId;
use Tpay\Helpers\OrderLock;
use Tpay\Repository\OrderRepository;
use Tpay\Tpay;
use Tpay\TpayBlik;
use Tpay\TpayGateways;
use Tpay\TpayGeneric;
use Tpay\Vendor\Composer\InstalledVersions;

defined('ABSPATH') || exit();

function tpay_get_cached_generic_gateways()
{
    $cache_key = 'tpay_generic_gateways';
    $fallback_option = 'tpay_generic_gateways_last_known';
    $cached = get_transient($cache_key);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    try {
        $transactions = new Transactions(new Client(), new Cache());
        $channels = $transactions->channels();

        $gateways = [];

        foreach ($channels as $channel) {
            $gateways["tpaygeneric-{$channel->id}"] = [
                'name' => $channel->name,
                'front_name' => $channel->fullName,
                'default_description' => '',
                'api' => 'tpaygeneric-'.$channel->id,
                'group_id' => null,
            ];
        }

        if (!empty($gateways)) {
            set_transient($cache_key, $gateways, 15 * MINUTE_IN_SECONDS);
            update_option($fallback_option, $gateways, false);
        } else {
            $lastKnown = get_option($fallback_option, []);
            if (is_array($lastKnown) && !empty($lastKnown)) {
                $gateways = $lastKnown;
            }
        }
    } catch (Throwable $e) {
        error_log('[Tpay] Failed to load generic gateways: '.$e->getMessage());
        $lastKnown = get_option($fallback_option, []);
        $gateways = is_array($lastKnown) ? $lastKnown : [];
    }

    $configured = tpayOption('global_generic_payments');
    if (is_array($configured)) {
        foreach ($configured as $rawId) {
            $channelId = (int) $rawId;
            if ($channelId > 0 && !isset($gateways["tpaygeneric-{$channelId}"])) {
                $gateways["tpaygeneric-{$channelId}"] = [
                    'name' => 'Tpay #'.$channelId,
                    'front_name' => 'Tpay',
                    'default_description' => '',
                    'api' => 'tpaygeneric-'.$channelId,
                    'group_id' => null,
                ];
            }
        }
    }

    return $gateways;
}

/**
 * @return null|mixed
 */
function tpayOption(?string $optionName = null, string $optionScope = 'tpay_settings_option_name')
{
    $options = get_option($optionScope);

    if (empty($options)) {
        return null;
    }

    if (null === $optionName) {
        return $options;
    }

    return $options[$optionName] ?? null;
}

function tpay_add_checkout_fee_for_gateway()
{
    if (!function_exists('WC') || null === WC()->session || null === WC()->cart) {
        return;
    }

    $chosen_gateway = WC()->session->get('chosen_payment_method');
    if (!is_string($chosen_gateway) || '' === $chosen_gateway) {
        return;
    }

    $type = tpayOption('global_enable_fee');
    $fee = null; // no fee unless one is enabled

    switch ($type) {
        case 'amount':
            $rawAmount = tpayOption('global_amount_fee');
            $fee = is_numeric($rawAmount) ? (float) $rawAmount : null;
            break;
        case 'percentage':
            $rawPercentage = tpayOption('global_percentage_fee');
            if (is_numeric($rawPercentage)) {
                $percentage = (float) $rawPercentage;
                $cart = WC()->cart;
                $contentsTotal = method_exists($cart, 'get_cart_contents_total')
                    ? (float) $cart->get_cart_contents_total()
                    : (float) ($cart->cart_contents_total ?? 0);
                $contentsTax = method_exists($cart, 'get_cart_contents_tax')
                    ? (float) $cart->get_cart_contents_tax()
                    : (float) ($cart->tax_total ?? 0);
                $shippingTotal = method_exists($cart, 'get_shipping_total')
                    ? (float) $cart->get_shipping_total()
                    : (float) ($cart->shipping_total ?? 0);
                $shippingTax = method_exists($cart, 'get_shipping_tax')
                    ? (float) $cart->get_shipping_tax()
                    : (float) ($cart->shipping_tax_total ?? 0);

                $amount = $contentsTotal + $contentsTax + $shippingTotal + $shippingTax;
                $fee = ($percentage / 100.0) * $amount;
            }
            break;
    }

    if (is_numeric($fee) && $fee > 0) {
        $fee = round((float) $fee, 2);

        if (array_key_exists($chosen_gateway, TpayGateways::gateways_list()) || 0 === strpos($chosen_gateway, 'tpaygeneric-')) {
            WC()->cart->add_fee(__('Transaction fee', 'tpay'), $fee);
        }
    }
}

function displayChildPluginNotice()
{
    echo sprintf(
        '<div class="error"><p>%s <a target="_blank" href="https://wordpress.org/plugins/woocommerce/">%s</a></p></div>',
        __('Tpay requires a WooCommerce plugin,', 'tpay'),
        __('download it', 'tpay')
    );
}

/**
 * Notice for admins: the Merchant ID is required for BLIK One-Click alias notifications.
 */
function tpay_merchant_id_admin_notice()
{
    // Same capability as the Tpay settings page (default manage_options, filterable there as well).
    if (!current_user_can(apply_filters('tpay_settings_add_plugin_page_capability', 'manage_options', []))) {
        return;
    }

    if (null !== MerchantId::normalize(tpayOption('global_'.MerchantId::OPTION_KEY))) {
        return;
    }

    printf(
        '<div class="notice notice-warning"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
        esc_html__('Tpay:', 'tpay'),
        esc_html__('the Merchant ID (your login to the Tpay Merchant Panel) is not set. Fill it in, otherwise BLIK One-Click (BLIK alias) notifications from Tpay will be rejected.', 'tpay'),
        esc_url(admin_url('admin.php?page=tpay-settings')),
        esc_html__('Go to Tpay settings', 'tpay')
    );
}

function childPluginHasParentPlugin()
{
    if (is_admin() && current_user_can('activate_plugins')) {
        require_once ABSPATH.'wp-admin/includes/plugin.php';
        add_action('admin_notices', 'displayChildPluginNotice');
        $pluginBasename = defined('TPAY_PLUGIN_BASENAME')
            ? TPAY_PLUGIN_BASENAME
            : plugin_basename(__DIR__.'/tpay.php');
        deactivate_plugins($pluginBasename);

        if (filter_input(INPUT_GET, 'activate')) {
            unset($_GET['activate']);
        }
    }
}

function enqueue_tpay_admin_assets()
{
    wp_enqueue_script('tpay_admin_js', plugin_dir_url(__FILE__).'views/assets/admin.min.js', [], TPAY_PLUGIN_VERSION);
    wp_enqueue_style('tpay_admin_css', plugin_dir_url(__FILE__).'views/assets/admin.css', [], TPAY_PLUGIN_VERSION);
}

function buildInfo(): string
{
    return sprintf(
        'woocommerce:%s|wordpress:%s|tpay-woocommerce:%s|tpay-openapi-php:%s|PHP:%s',
        WC()->version,
        get_bloginfo('version'),
        TPAY_PLUGIN_VERSION,
        get_package_version(),
        phpversion()
    );
}

function enqueue_tpay_gateway_assets(): void
{
    $asset = require plugin_dir_path(__FILE__).'views/assets/main.min.asset.php';

    wp_register_script(
        'tpay_gateway_js',
        plugin_dir_url(__FILE__).'views/assets/main.min.js',
        $asset['dependencies'],
        $asset['version'],
        true
    );
    wp_enqueue_script('tpay_gateway_js');

    wp_enqueue_style('tpay_gateway_css', plugin_dir_url(__FILE__).'views/assets/main.css', [], TPAY_PLUGIN_VERSION);

    if (
        class_exists(CartCheckoutUtils::class)
        && (CartCheckoutUtils::is_checkout_block_default() || CartCheckoutUtils::is_cart_block_default())
    ) {
        $asset = require plugin_dir_path(__FILE__).'views/assets/installments-blocks.min.asset.php';

        wp_register_script(
            'tpay-installments-blocks',
            plugin_dir_url(__FILE__).'views/assets/installments-blocks.min.js',
            $asset['dependencies'],
            $asset['version'],
            true
        );
        wp_localize_script(
            'tpay-installments-blocks',
            'tpayInstallmentsBlocks',
            [
                'merchantId' => MerchantId::sanitize(tpayOption(
                    'tpay_settings_installments_merchant_id',
                    'woocommerce_pekaoinstallments_settings'
                )),
                'baseUrl' => 'sandbox' === tpayOption('global_tpay_environment')
                    ? GatewayHelper::SANDBOX_PREFIX
                    : GatewayHelper::PRODUCTION_PREFIX,
                'installments' => [
                    'cart' => tpayOption('tpay_settings_installments_cart', 'woocommerce_pekaoinstallments_settings'),
                    'checkout' => tpayOption(
                        'tpay_settings_installments_checkout',
                        'woocommerce_pekaoinstallments_settings'
                    ),
                ],
                'translations' => [
                    'button' => __('Calculate the installment!', 'tpay'),
                ],
            ]
        );
        wp_enqueue_script('tpay-installments-blocks');
    }
}

function add_tpay_gateways($gateways)
{
    return array_merge($gateways, array_values(TPAY_CLASSMAP));
}

function generate_random_string($length = 10): string
{
    $characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $charactersLength = strlen($characters);
    $randomString = '';

    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[random_int(0, $charactersLength - 1)];
    }

    return $randomString;
}

function tpay_on_activate()
{
    global $wpdb;
    $sql = <<<SQL
CREATE TABLE if not exists `{$wpdb->prefix}tpay_cards` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `vendor` varchar(20) DEFAULT NULL,
  `hash` text DEFAULT NULL,
  `short_code` int(11) DEFAULT NULL,
  `crc` varchar(64) DEFAULT NULL,
  `token` varchar(64) DEFAULT NULL,
  `source_order` int(11) DEFAULT NULL,
  `valid` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci;
SQL;
    $wpdb->get_results($sql);
}

function tpay_resolve_order_gateway(WC_Order $order): ?TpayGateways
{
    $method = (string) $order->get_payment_method();
    if ('' === $method) {
        return null;
    }

    if (function_exists('WC') && null !== WC() && method_exists(WC(), 'payment_gateways') && null !== WC()->payment_gateways()) {
        $gateways = WC()->payment_gateways()->payment_gateways();
        if (is_array($gateways) && isset($gateways[$method]) && $gateways[$method] instanceof TpayGateways) {
            return $gateways[$method];
        }
    }

    if (defined('TPAY_CLASSMAP') && isset(TPAY_CLASSMAP[$method])) {
        $class = TPAY_CLASSMAP[$method];
        if (is_string($class) && class_exists($class)) {
            $instance = new $class();

            return $instance instanceof TpayGateways ? $instance : null;
        }
    }

    if (0 === strpos($method, 'tpaygeneric-')) {
        $channelId = (int) substr($method, strlen('tpaygeneric-'));
        if ($channelId > 0) {
            return new TpayGeneric($method, $channelId);
        }
    }

    return null;
}

function tpay_refresh_checkout_on_payment_methods_change()
{
    wc_enqueue_js(
        <<<JS

       $( 'form.checkout' ).on( 'change', 'input[name^=\'payment_method\']', function() {
           $('body').trigger('update_checkout');
        });
   
JS
    );
}

function get_package_version(): string
{
    return InstalledVersions::getPrettyVersion('tpay-com/tpay-openapi-php');
}

function tpay_ajax_order_nonce_action(WC_Order $order): string
{
    return 'tpay-thank-you-'.$order->get_id().'-'.$order->get_order_key();
}

function tpay_get_authorized_ajax_order(): WC_Order
{
    $orderId = isset($_POST['orderId']) ? absint(wp_unslash($_POST['orderId'])) : 0;
    $orderKey = isset($_POST['orderKey']) ? sanitize_text_field(wp_unslash($_POST['orderKey'])) : '';

    if (!$orderId || !$orderKey) {
        wp_send_json(['status' => 'error', 'result' => 'error'], 403);
    }

    $order = wc_get_order($orderId);

    if (!$order instanceof WC_Order || !hash_equals($order->get_order_key(), $orderKey)) {
        wp_send_json(['status' => 'error', 'result' => 'error'], 403);
    }

    if (false === check_ajax_referer(tpay_ajax_order_nonce_action($order), 'nonce', false)) {
        wp_send_json(['status' => 'error', 'result' => 'error'], 403);
    }

    $customerId = (int) $order->get_customer_id();

    if ($customerId && (!is_user_logged_in() || $customerId !== get_current_user_id())) {
        wp_send_json(['status' => 'error', 'result' => 'error'], 403);
    }

    return $order;
}

/**
 * Returns at once; the thank you page polls this endpoint every few seconds.
 */
function tpay_blik0_transaction_status()
{
    $order = tpay_get_authorized_ajax_order();

    try {
        $result = (new TpayBlik())->blikZeroStatus($order);
    } catch (Throwable $e) {
        wc_get_logger()->notice('Failed to check Tpay BLIK transaction status', ['source' => 'tpay', 'order_id' => $order->get_id(), 'reason' => $e->getMessage()]);
        $result = ['status' => 'error', 'attemptsLeft' => 0];
    }

    wp_send_json(['status' => $result['status'], 'attemptsLeft' => $result['attemptsLeft']]);
}

/**
 * Only an unpaid BLIK level 0 order may be switched to a new bank transfer transaction.
 */
function tpay_pay_by_transfer()
{
    $order = tpay_get_authorized_ajax_order();
    $transferEnabled = 'yes' === (get_option('woocommerce_'.TPAYPBL_ID.'_settings')['enabled'] ?? 'no');

    if (!BlikZeroPolicy::canPayByTransfer($order, $transferEnabled)) {
        wp_send_json(['status' => 'error', 'result' => 'not_allowed'], 409);
    }

    $lock = new OrderLock();

    // same lock as the notifications: a late BLIK notification must not interleave with the switch to a transfer
    if (!$lock->acquire(OrderLock::ORDER_SCOPE, (int) $order->get_id(), 0)) {
        wp_send_json(['status' => 'error', 'result' => 'busy'], 429);
    }

    try {
        $order = (new OrderRepository())->reload($order) ?: $order;

        if (!BlikZeroPolicy::canPayByTransfer($order, $transferEnabled)) {
            $result = ['status' => 'error', 'http' => 409];
        } else {
            $result = (new Tpay())->payByTransfer($order);
        }
    } catch (Throwable $e) {
        wc_get_logger()->notice('Failed to create Tpay transfer transaction', ['source' => 'tpay', 'order_id' => $order->get_id(), 'reason' => $e->getMessage()]);
        $result = ['status' => 'error'];
    } finally {
        $lock->release(OrderLock::ORDER_SCOPE, (int) $order->get_id());
    }

    wp_send_json(['status' => $result['status'], 'payment_url' => $result['payment_url'] ?? null], $result['http'] ?? 200);
}

/**
 * Sends a new BLIK code and returns at once ("pending"); the result is read by polling the status.
 */
function tpay_blik0_repay()
{
    $order = tpay_get_authorized_ajax_order();
    $blikCode = isset($_POST['blikCode']) ? preg_replace('/\D/', '', sanitize_text_field(wp_unslash($_POST['blikCode']))) : '';
    $result = (new TpayBlik())->repayBlikZero($order, (string) $blikCode);

    wp_send_json(['result' => $result['result'], 'attemptsLeft' => $result['attemptsLeft']], $result['http']);
}

function tpay_lang(): string
{
    $locale = explode('_', get_locale());

    if (false === in_array($locale[0], ['pl', 'en', 'uk'])) {
        return 'en';
    }

    return $locale[0];
}
