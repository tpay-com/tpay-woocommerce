<?php

/**
 * Plugin Name: Tpay Payment Gateway
 * Plugin URI: https://tpay.com
 * Description: Tpay payment gateway for WooCommerce
 * Version: 2.0.0
 * Author: Krajowy Integrator Płatności S.A.
 * Author URI: http://www.tpay.com
 * License: LGPL 3.0
 * Text Domain: tpay
 * Domain Path: /lang
 * WC requires at least: 5.5
 * WC tested up to: 5.5
 */

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Tpay\Api\Client;
use Tpay\Blocks\PekaoInstallmentsBlock;
use Tpay\Blocks\TpayBlikBlock;
use Tpay\Blocks\TpayBlock;
use Tpay\Blocks\TpayCCBlock;
use Tpay\Blocks\TpayGenericBlock;
use Tpay\Blocks\TpaySFBlock;
use Tpay\Helpers\ApiConnection;
use Tpay\Helpers\CancelService;
use Tpay\Helpers\GatewayHelper;
use Tpay\Helpers\GatewaySettingsGuard;
use Tpay\Helpers\LegacyOrderMetaCleanup;
use Tpay\Helpers\MerchantId;
use Tpay\OpenApi\Utilities\Logger;
use Tpay\PekaoInstallments;
use Tpay\Tpay;
use Tpay\TpayBlik;
use Tpay\TpayCC;
use Tpay\TpayGateways;
use Tpay\TpayGeneric;
use Tpay\TpayLogger;
use Tpay\TpaySettings;
use Tpay\TpaySF;

defined('ABSPATH') || exit();

define('TPAY_PLUGIN_VERSION', '2.0.0');
define('TPAY_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('TPAY_PLUGIN_DIR', dirname(TPAY_PLUGIN_BASENAME));

require_once 'tpay-functions.php';

add_action('plugins_loaded', 'init_gateway_tpay');
register_activation_hook(__FILE__, 'tpay_on_activate');

const TPAYPBL = null;
const TPAYPBL_ID = 'tpaypbl';
const TPAYCC = 103;
const TPAYCC_ID = 'tpaycc';
const TPAYSF = 103;
const TPAYSF_ID = 'tpaysf';
const TPAYBLIK = 150;
const TPAYBLIK_ID = 'tpayblik';
const TPAYPEKAOINSTALLMENTS = 169;
const TPAYPEKAOINSTALLMENTS_ID = 'pekaoinstallments';

const TPAY_CLASSMAP = [
    TPAYPBL_ID => Tpay::class,
    TPAYBLIK_ID => TpayBlik::class,
    TPAYCC_ID => TpayCC::class,
    TPAYSF_ID => TpaySF::class,
    TPAYPEKAOINSTALLMENTS_ID => PekaoInstallments::class,
];

add_filter('upgrader_post_install', function ($response, $hook_extra, $result) {
    if (empty($hook_extra['type']) || 'plugin' !== $hook_extra['type'] || !is_array($result)) {
        return $response;
    }

    $normalizePath = static function ($path): string {
        if (!is_string($path) || '' === $path) {
            return '';
        }
        $normalized = function_exists('wp_normalize_path')
            ? wp_normalize_path($path)
            : str_replace('\\', '/', $path);

        return rtrim($normalized, '/');
    };

    $currentDir = $normalizePath(__DIR__);
    $destDir = $normalizePath($result['destination'] ?? '');

    if ('' === $destDir) {
        return $response;
    }

    $isSameDir = ('\\' === DIRECTORY_SEPARATOR)
        ? (0 === strcasecmp($currentDir, $destDir))
        : ($currentDir === $destDir);

    if ($isSameDir) {
        return $response;
    }

    $sourceFiles = isset($result['source_files']) && is_array($result['source_files']) ? $result['source_files'] : [];
    $currentFile = basename(__FILE__);
    if (in_array($currentFile, $sourceFiles, true)) { // check if tpay.php already exists
        global $wp_filesystem;
        if (!$wp_filesystem) {
            require_once ABSPATH.'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        $plugin_folder_name = $result['destination'];
        if ($wp_filesystem) {
            $wp_filesystem->delete($plugin_folder_name, true);
        }

        return new WP_Error(
            'duplicate_plugin',
            __('Payment Gateway is already installed. Remove it before uploading a new version.', 'tpay')
        );
    }

    return $response;
}, 10, 3);

if (in_array(tpayOption('global_enable_fee'), ['amount', 'percentage'], true)) {
    add_action('woocommerce_cart_calculate_fees', 'tpay_add_checkout_fee_for_gateway');
    add_action('woocommerce_after_checkout_form', 'tpay_refresh_checkout_on_payment_methods_change');
}

add_action('before_woocommerce_init', function () {
    if (class_exists(FeaturesUtil::class)) {
        FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__);
        FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__);
    }

    Logger::setLogger(new TpayLogger());
});

add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists(AbstractPaymentMethodType::class)) {
        return;
    }

    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function (PaymentMethodRegistry $paymentMethodRegistry) {
            $paymentMethodRegistry->register(new TpayBlock());
            $paymentMethodRegistry->register(new TpayBlikBlock());
            $paymentMethodRegistry->register(new TpaySFBlock());
            $paymentMethodRegistry->register(new TpayCCBlock());
            $paymentMethodRegistry->register(new PekaoInstallmentsBlock());

            $generics = tpayOption('global_generic_payments');

            if (!empty($generics)) {
                $paymentMethodRegistry->register(new TpayGenericBlock());
            }
        }
    );
});

function init_gateway_tpay()
{
    if (!class_exists('WC_Payment_Gateway')) {
        childPluginHasParentPlugin();

        return;
    }

    add_action('init', function () {
        load_plugin_textdomain('tpay', false, dirname(plugin_basename(__FILE__)).'/lang/');

        if (!wp_next_scheduled('tpay_cancel_transactions') && !wp_installing()) {
            wp_schedule_event(time(), 'hourly', 'tpay_cancel_transactions');
        }
    });

    if (!file_exists(__DIR__.'/vendor/autoload.php')) {
        exit('Please download release version of module from: '
            .'<a href="https://github.com/tpay-com/tpay-woocommerce/releases/latest">'
            .'https://github.com/tpay-com/tpay-woocommerce/releases/latest</a>');
    }
    require_once realpath(__DIR__.'/vendor/autoload.php');
    Logger::setLogger(new TpayLogger());

    add_filter('woocommerce_payment_gateways', 'add_tpay_gateways');
    // mask the Tpay secrets in the WooCommerce REST API
    add_filter('woocommerce_rest_prepare_payment_gateway', [TpayGateways::class, 'mask_rest_secrets'], 10, 2);
    // REST v4 (feature "rest-api-v4", /wc/v4/settings/payment-gateways/<id>)
    add_filter('rest_post_dispatch', [TpayGateways::class, 'mask_rest_v4_secrets'], 10, 3);
    // raw option values: /wc-admin/options and the Blueprint export (/wc-admin/blueprint/export)
    add_filter('rest_post_dispatch', [TpayGateways::class, 'mask_rest_option_secrets'], 10, 3);
    // gateway and global settings writes (REST, WP-CLI, ...): empty / masked secret = no change, Merchant ID and RSA key validated
    add_filter('pre_update_option', [GatewaySettingsGuard::class, 'filterOptionUpdate'], 10, 3);
    $genericsSelected = tpayOption('global_generic_payments') ?? [];
    if (!is_array($genericsSelected)) {
        $genericsSelected = [];
    } else {
        $genericsSelected = array_values(array_unique(array_filter(
            array_map('intval', $genericsSelected),
            static function ($id) {
                return $id > 0;
            }
        )));
    }

    if (is_admin() && (!function_exists('wp_doing_ajax') || !wp_doing_ajax())) {
        add_action('init', function () {
            new TpaySettings();
        });
        add_action('admin_notices', 'tpay_merchant_id_admin_notice');
        // one-time removal of the unused `md5_checksum` order meta
        add_action('admin_init', [LegacyOrderMetaCleanup::class, 'maybe_run']);
        // one-time removal of the OAuth token cache of older versions (the token is cached by tpay-openapi-php only)
        add_action('admin_init', [ApiConnection::class, 'remove_legacy_token_cache']);
    }

    add_filter('woocommerce_payment_gateways', function ($gateways) use ($genericsSelected) {
        $generics = [];
        try {
            $generics = array_map(static function (int $id) {
                return new class ($id) extends TpayGeneric {
                    /** @param null|int $id Tpay channel id */
                    public function __construct($id = null)
                    {
                        parent::__construct("tpaygeneric-{$id}", $id);
                        $channels = $this->channels();

                        foreach ($channels as $channel) {
                            if ($channel->id === $id) {
                                $this->set_icon($channel->image->url);
                            }
                        }
                    }
                };
            }, $genericsSelected);
        } catch (Throwable $e) {
            wc_get_logger()->notice(
                'Failed to get Tpay gateways',
                ['reason' => $e->getMessage()]
            );
        }

        return array_merge($gateways, $generics);
    });
}

if (is_admin()) {
    add_action('admin_enqueue_scripts', 'enqueue_tpay_admin_assets');
} else {
    add_action('wp_enqueue_scripts', 'enqueue_tpay_gateway_assets');
}

add_action('woocommerce_before_thankyou', function ($orderId) {
    $order = wc_get_order($orderId);

    if (!$order instanceof WC_Order) {
        return;
    }

    $paymentMethod = (string) $order->get_payment_method();
    $tpayFound = in_array($paymentMethod, array_keys(TPAY_CLASSMAP), true)
        || (0 === strpos($paymentMethod, 'tpaygeneric-'));

    if (!$tpayFound || TPAYSF_ID === $paymentMethod) {
        return;
    }

    if ('' === (string) $order->get_meta('blik0')) {
        $status = null;
        $transactionId = trim((string) $order->get_transaction_id());
        if ('' !== $transactionId) {
            try {
                $status = (new Tpay())->checkTransactionStatus($transactionId);
            } catch (Throwable $e) {
                // TpayException (e.g. empty / malformed transaction id) or an unavailable API connection
                wc_get_logger()->notice(
                    'Failed to check Tpay transaction status',
                    [
                        'transaction_id' => $transactionId,
                        'order_id' => $order->get_id(),
                        'reason' => $e->getMessage(),
                    ]
                );
            }
        }
        wp_enqueue_style(
            'tpay-thank-you',
            plugin_dir_url(__FILE__).'views/assets/thank-you.css',
            [],
            TPAY_PLUGIN_VERSION
        );

        if ((isset($status['status']) && in_array($status['status'], ['correct', 'success', 'paid'], true)) || $order->is_paid()) {
            require 'views/html/tpay-thank-you.php';
        } else {
            require 'views/html/tpay-thank-you-error.php';
        }

        return;
    }

    wp_register_script(
        'tpay-thank-you',
        plugin_dir_url(__FILE__).'views/assets/thank-you.min.js',
        ['jquery'],
        TPAY_PLUGIN_VERSION,
        true
    );
    wp_localize_script(
        'tpay-thank-you',
        'tpayThankYou',
        [
            'url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(tpay_ajax_order_nonce_action($order)),
            'orderId' => $order->get_id(),
            'orderKey' => $order->get_order_key(),
        ]
    );
    wp_enqueue_script('tpay-thank-you');
    wp_enqueue_style('tpay-thank-you', plugin_dir_url(__FILE__).'views/assets/thank-you.css', [], TPAY_PLUGIN_VERSION);

    require 'views/html/thank-you-blik0.php';
}, 10, 1);

add_action('wp_ajax_tpay_blik0_transaction_status', 'tpay_blik0_transaction_status');
add_action('wp_ajax_nopriv_tpay_blik0_transaction_status', 'tpay_blik0_transaction_status');

add_action('wp_ajax_tpay_pay_by_transfer', 'tpay_pay_by_transfer');
add_action('wp_ajax_nopriv_tpay_pay_by_transfer', 'tpay_pay_by_transfer');

add_action('wp_ajax_tpay_blik0_repay', 'tpay_blik0_repay');
add_action('wp_ajax_nopriv_tpay_blik0_repay', 'tpay_blik0_repay');

add_filter('tpay_generic_gateway_list', function ($gateways) {
    $genericGateways = tpay_get_cached_generic_gateways();
    if (empty($genericGateways)) {
        return $gateways;
    }

    return array_merge($gateways, $genericGateways);
});

add_action('woocommerce_after_add_to_cart_button', function () {
    if ('yes' !== tpayOption('tpay_settings_installments_product', 'woocommerce_pekaoinstallments_settings')) {
        return;
    }

    $merchantId = MerchantId::sanitize(tpayOption('tpay_settings_installments_merchant_id', 'woocommerce_pekaoinstallments_settings'));
    $baseUrl = 'sandbox' === tpayOption('global_tpay_environment')
        ? GatewayHelper::SANDBOX_PREFIX
        : GatewayHelper::PRODUCTION_PREFIX;
    $asset = require plugin_dir_path(__FILE__).'views/assets/product.min.asset.php';

    wp_register_script(
        'tpay-product',
        plugin_dir_url(__FILE__).'views/assets/product.min.js',
        $asset['dependencies'],
        $asset['version'],
        true
    );
    wp_localize_script(
        'tpay-product',
        'tpayProduct',
        [
            'merchantId' => $merchantId,
            'baseUrl' => $baseUrl,
            'thousands_separator' => wc_get_price_thousand_separator(),
            'decimal_separator' => wc_get_price_decimal_separator(),
            'translations' => [
                'button' => __('Calculate the installment!', 'tpay'),
            ],
        ]
    );
    wp_enqueue_script('tpay-product');
});

add_action('woocommerce_proceed_to_checkout', function () {
    if ('yes' !== tpayOption('tpay_settings_installments_cart', 'woocommerce_pekaoinstallments_settings')) {
        return;
    }

    $merchantId = MerchantId::sanitize(tpayOption('tpay_settings_installments_merchant_id', 'woocommerce_pekaoinstallments_settings'));
    $baseUrl = 'sandbox' === tpayOption('global_tpay_environment')
        ? GatewayHelper::SANDBOX_PREFIX
        : GatewayHelper::PRODUCTION_PREFIX;
    $asset = require plugin_dir_path(__FILE__).'views/assets/cart.min.asset.php';

    wp_register_script(
        'tpay-cart',
        plugin_dir_url(__FILE__).'views/assets/cart.min.js',
        $asset['dependencies'],
        $asset['version'],
        true
    );
    wp_localize_script(
        'tpay-cart',
        'tpayCart',
        [
            'merchantId' => $merchantId,
            'baseUrl' => $baseUrl,
            'thousands_separator' => wc_get_price_thousand_separator(),
            'decimal_separator' => wc_get_price_decimal_separator(),
            'translations' => [
                'button' => __('Calculate the installment!', 'tpay'),
            ],
        ]
    );
    wp_enqueue_script('tpay-cart');
});

add_action('woocommerce_review_order_before_payment', function () {
    if ('yes' !== tpayOption('tpay_settings_installments_checkout', 'woocommerce_pekaoinstallments_settings')) {
        return;
    }

    $merchantId = MerchantId::sanitize(tpayOption('tpay_settings_installments_merchant_id', 'woocommerce_pekaoinstallments_settings'));
    $baseUrl = 'sandbox' === tpayOption('global_tpay_environment')
        ? GatewayHelper::SANDBOX_PREFIX
        : GatewayHelper::PRODUCTION_PREFIX;
    $amount = TpayGateways::calculate_cart_gross_total();

    $asset = require plugin_dir_path(__FILE__).'views/assets/checkout.min.asset.php';

    wp_register_script(
        'tpay-checkout',
        plugin_dir_url(__FILE__).'views/assets/checkout.min.js',
        $asset['dependencies'],
        $asset['version'],
        true
    );
    wp_localize_script(
        'tpay-checkout',
        'tpayCheckout',
        [
            'merchantId' => $merchantId,
            'baseUrl' => $baseUrl,
            'amount' => $amount,
            'translations' => [
                'button' => __('Calculate the installment!', 'tpay'),
            ],
        ]
    );
    wp_enqueue_script('tpay-checkout');
});

add_action('woocommerce_order_status_cancelled', function ($order_id) {
    $order = wc_get_order($order_id);

    if (!$order instanceof WC_Order) {
        return;
    }

    $method = (string) $order->get_payment_method();
    $tpayMethods = array_keys(TpayGateways::gateways_list());
    $isTpayOrder = in_array($method, $tpayMethods, true) || (0 === strpos($method, 'tpaygeneric-'));
    if (!$isTpayOrder) {
        return;
    }

    $transactionId = trim((string) $order->get_transaction_id());
    if ('' === $transactionId) {
        return;
    }

    try {
        $gateway = tpay_resolve_order_gateway($order);
        $api = null !== $gateway ? $gateway->tpay_api() : (new Client())->connect();
        if (false === $api) {
            throw new Exception('Tpay API unavailable');
        }
        $api->transactions()->cancelTransaction($transactionId);
    } catch (Throwable $e) {
        wc_get_logger()->notice('Failed to cancel Tpay transaction', ['transaction_id' => $transactionId, 'order_id' => $order_id, 'reason' => $e->getMessage()]);
    }
});

add_action('tpay_cancel_transactions', function () {
    if (!tpayOption('global_generic_auto_cancel_enabled')) {
        return;
    }

    $service = new CancelService();
    $service->process();
});
