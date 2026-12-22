<?php

namespace Tpay;

defined('ABSPATH') || exit();

use WC_Order;

class TpayGeneric extends TpayGateways
{
    public const BLIK_BNPL = 84;

    /** @var null|int */
    protected $channelId;

    public function __construct(string $id, ?int $channelId = null)
    {
        parent::__construct($id);

        $this->channelId = $channelId;

        add_filter('woocommerce_available_payment_gateways', [$this, 'unset_gateway']);
    }

    public function set_icon(string $icon)
    {
        $this->icon = $icon;
    }

    public function unset_gateway(array $gateways): array
    {
        $genericPayments = tpayOption('global_generic_payments');

        if ($this->channelId && !in_array($this->channelId, $genericPayments ?? [])) {
            unset($gateways[$this->id]);
        }

        return parent::unset_gateway($gateways);
    }

    public function init_form_fields()
    {
        parent::tpay_init_form_fields();
    }

    public function payment_fields()
    {
        $description = '';
        if ($this->description) {
            $description = wpautop(wp_kses_post($this->description));
        }

        $agreements = $this->gateway_helper->agreements_field();

        if (self::BLIK_BNPL === $this->channelId) {
            include plugin_dir_path(__FILE__).'../views/html/blik-bnpl.php';
        } else {
            echo $description;

            include plugin_dir_path(__FILE__).'../views/html/agreements.php';
        }
    }

    public function process_payment($order_id): array
    {
        $this->crc = $this->createCRC($order_id);
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return ['result' => 'failure'];
        }

        if (!$this->channelId) {
            $rawChannelId = $this->request->get('tpay-channel');
            $trimmedChannelId = is_scalar($rawChannelId) ? trim((string) $rawChannelId) : '';
            $allowedGenerics = tpayOption('global_generic_payments') ?? [];
            $allowedGenerics = is_array($allowedGenerics) ? array_map('intval', $allowedGenerics) : [];

            if (1 !== preg_match('/^[1-9]\d*$/D', $trimmedChannelId)
                || (!empty($allowedGenerics) && !in_array((int) $trimmedChannelId, $allowedGenerics, true))
            ) {
                $this->gateway_helper->tpay_logger('Nieudana próba płatności- nieprawidłowy kanał generyczny');
                wc_add_notice(__('Select a bank', 'tpay'), 'error');

                return ['result' => 'failure'];
            }

            $this->channelId = (int) $trimmedChannelId;
            $this->id = "tpaygeneric-{$this->channelId}";
        }

        $this->set_payment_data($order, $this->channelId);
        $result = $this->process_transaction($order);

        if (is_array($result) && 'success' == ($result['result'] ?? null)) {
            if ($errors_list = $this->gateway_helper->tpay_has_errors($result)) {
                $this->gateway_helper->tpay_logger(
                    'Nieudana próba płatności- zwrócone następujące błędy: '.implode(' ', $errors_list)
                );
                wc_add_notice(implode(' ', $errors_list), 'error');

                return ['result' => 'failure'];
            }

            $order->set_transaction_id($result['transactionId']);
            $redirect = $result['transactionPaymentUrl'] ?: $this->get_return_url($order);
            $order->update_meta_data('crc', $this->crc);
            $order->set_payment_method($this->id);

            $order->save();

            return [
                'result' => 'success',
                'redirect' => $redirect,
            ];
        }
        wc_add_notice(__('Payment error', 'tpay'), 'error');

        return ['result' => 'failure'];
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

        $this->payment_data['pay'] = [
            'channelId' => (int) $channelId,
            'method' => 'pay_by_link',
        ];
    }
}
