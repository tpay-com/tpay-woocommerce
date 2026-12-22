<?php

namespace Tpay\Blocks;

defined('ABSPATH') || exit();

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Throwable;
use Tpay\Tpay;

final class TpayBlock extends AbstractPaymentMethodType
{
    protected $name = 'tpaypbl';
    protected $settings;

    /** @var Tpay */
    private $gateway;

    public function initialize()
    {
        $this->settings = get_option('woocommerce_tpaypbl_settings', []);
        $this->gateway = new Tpay();
    }

    public function is_active(): bool
    {
        return $this->gateway->is_available();
    }

    public function get_payment_method_script_handles(): array
    {
        $assetPath = __DIR__.'/../../views/assets/checkout-blocks.min.asset.php';
        $dependencies = [
            'wc-blocks-registry',
            'wc-settings',
            'wp-element',
            'wp-html-entities',
            'wp-i18n',
            'react',
        ];
        $version = TPAY_PLUGIN_VERSION;

        if (file_exists($assetPath)) {
            $asset = require $assetPath;
            $version = $asset['version'] ?? TPAY_PLUGIN_VERSION;
            $dependencies = !empty($asset['dependencies']) ? $asset['dependencies'] : $dependencies;
        }

        wp_register_script(
            'tpaypbl',
            plugin_dir_url(__DIR__).'../views/assets/checkout-blocks.min.js',
            $dependencies,
            $version,
            true
        );

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations('tpay-blocks-integration');
        }

        return ['tpaypbl'];
    }

    public function get_payment_method_data(): array
    {
        ob_start();
        $this->gateway->payment_fields();
        $fields = ob_get_clean();

        try {
            $channels = $this->gateway->channels();
        } catch (Throwable $e) {
            $this->gateway->gateway_helper->tpay_logger('Błąd pobierania kanałów płatności: '.$e->getMessage());
            $channels = [];
        }

        return [
            'title' => $this->gateway->title,
            'description' => $this->gateway->description,
            'channels' => $channels,
            'icon' => $this->gateway->icon,
            'tpayDirect' => $this->gateway->isBankSelectionHidden(),
            'cartTotal' => $this->gateway->getCartTotal(),
            'fields' => $fields,
            'supports' => array_filter($this->gateway->supports, [$this->gateway, 'supports']),
            'channelNotSelectedMessage' => __('Select a bank', 'tpay'),
        ];
    }
}
