<?php

namespace Tpay\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Throwable;
use Tpay\TpayGeneric;

defined('ABSPATH') || exit();

final class TpayGenericBlock extends AbstractPaymentMethodType
{
    protected $name = 'tpaygeneric';
    protected $settings;

    /** @var TpayGeneric */
    private $gateway;

    public function initialize()
    {
        $this->settings = get_option('woocommerce_tpaygeneric_settings', []);
        $this->gateway = new class () extends TpayGeneric {
            public function __construct($id = null)
            {
                parent::__construct('tpaygeneric-1');
                try {
                    $channels = $this->channels();
                } catch (Throwable $e) {
                    $this->gateway_helper->tpay_logger('Błąd pobierania kanałów płatności: '.$e->getMessage());
                    $channels = [];
                }

                foreach ($channels as $channel) {
                    if ($channel->id === $id) {
                        $this->set_icon($channel->image->url);
                    }
                }
            }
        };
    }

    public function is_active(): bool
    {
        $generics = tpayOption('global_generic_payments');

        return is_array($generics) && !empty($generics);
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
            'tpaygeneric',
            plugin_dir_url(__DIR__).'../views/assets/checkout-blocks.min.js',
            $dependencies,
            $version,
            true
        );

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations('tpay-blocks-integration');
        }

        return ['tpaygeneric'];
    }

    public function get_payment_method_data(): array
    {
        $this->gateway->description = '';

        ob_start();
        $this->gateway->payment_fields();
        $fields = ob_get_clean();
        $config = [];

        try {
            $channels = $this->gateway->channels();
        } catch (Throwable $e) {
            $this->gateway->gateway_helper->tpay_logger('Błąd pobierania kanałów płatności: '.$e->getMessage());
            $channels = [];
        }
        $generics = tpayOption('global_generic_payments');
        if (!is_array($generics)) {
            $generics = [];
        }

        $generics = array_values(array_unique(array_filter(
            array_map('intval', $generics),
            static function ($id) {
                return $id > 0;
            }
        )));

        try {
            $availablePayments = WC()->payment_gateways()->get_available_payment_gateways();
        } catch (Throwable $e) {
            $this->gateway->gateway_helper->tpay_logger('Błąd podczas pobierania metod płatności: '.$e->getMessage());
            $availablePayments = [];
        }

        foreach ($channels as $channel) {
            if (in_array((int) $channel->id, $generics, true) && isset($availablePayments["tpaygeneric-{$channel->id}"])) {
                $paymentGateway = $availablePayments["tpaygeneric-{$channel->id}"];
                $description = wp_kses_post($paymentGateway->description);
                $fieldsCopy = wpautop(
                    $description
                ).$fields;

                if (TpayGeneric::BLIK_BNPL === $channel->id) {
                    $fieldsCopy = sprintf(
                        <<<'HTML'
            <small><p>%s</p></small>
            <div class="bottom">
            <span class="show-blik-info no-margin-left">
                %s
                <span class="tooltip-text">%s</span>
            </span>
        </div><br/><small>%s</small>
HTML
                        ,
                        $description,
                        __('What is BLIK Pay Later?', 'tpay'),
                        __('Shop now with BLIK Pay Later and settle your payment within 30 days – all in your bank\'s app.', 'tpay'),
                        $fields
                    );
                } else {
                    $fieldsCopy = '<small>'.$fieldsCopy.'</small>';
                }

                $config[$channel->id] = [
                    'id' => $channel->id,
                    'title' => $paymentGateway->title,
                    'description' => $description,
                    'icon' => $channel->image->url,
                    'fields' => $fieldsCopy,
                    'constraints' => $channel->constraints,
                    'total' => $this->gateway->getCartTotal(),
                    'supports' => array_filter($paymentGateway->supports, [$paymentGateway, 'supports']),
                ];
            }
        }

        return $config;
    }
}
