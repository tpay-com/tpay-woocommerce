<?php

namespace Tpay\Blocks;

defined('ABSPATH') || exit();

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Throwable;
use Tpay\PekaoInstallments;

final class PekaoInstallmentsBlock extends AbstractPaymentMethodType
{
    protected $name = 'pekaoinstallments';
    protected $settings;

    /** @var PekaoInstallments */
    private $gateway;

    public function initialize()
    {
        $this->settings = get_option('woocommerce_pekaoinstallments_settings', []);
        $this->gateway = new PekaoInstallments();
    }

    public function is_active(): bool
    {
        return $this->gateway->is_available();
    }

    public function get_payment_method_script_handles(): array
    {
        wp_register_script('pekaoinstallments', plugin_dir_url(__DIR__).'../views/assets/checkout-blocks.min.js', [
            'wc-blocks-registry',
            'wc-settings',
            'wp-element',
            'wp-html-entities',
            'wp-i18n',
            'react',
        ], null, true);

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations('tpay-blocks-integration');
        }

        return ['pekaoinstallments'];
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
            'cartTotal' => $this->gateway->getCartTotal(),
            'fields' => $fields,
            'channelNotSelectedMessage' => __('Select a bank', 'tpay'),
            'supports' => array_filter($this->gateway->supports, [$this->gateway, 'supports']),
        ];
    }
}
