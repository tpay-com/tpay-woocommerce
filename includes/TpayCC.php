<?php

namespace Tpay;

defined('ABSPATH') || exit();

use WC_Order;

class TpayCC extends TpayGateways
{
    public const CHANNEL_ID = 53;

    public function __construct()
    {
        parent::__construct(TPAYCC_ID, TPAYCC);
        $this->has_terms_checkbox = true;
        $this->icon = $this->gateway_helper->get_groups_image_url(TPAYCC);
    }

    public function payment_fields()
    {
        if ($this->description) {
            echo wpautop(wp_kses_post($this->description));
        }

        if ($this->has_terms_checkbox) {
            $agreements = $this->gateway_helper->agreements_field();
        }

        include plugin_dir_path(__FILE__).'../views/html/agreements.php';
    }

    public function process_payment($order_id)
    {
        $this->crc = $this->createCRC($order_id);
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return ['result' => 'failure'];
        }
        $this->set_payment_data($order, self::CHANNEL_ID);
        $result = $this->process_transaction($order);

        if (is_array($result) && 'success' == ($result['result'] ?? null)) {
            if ($errors_list = $this->gateway_helper->tpay_has_errors($result)) {
                $this->gateway_helper->tpay_logger('Nieudana próba płatności kartą na stronie Tpay- zwrócone następujące błędy: '.implode(' ', $errors_list));
                wc_add_notice(implode(' ', $errors_list), 'error');

                return ['result' => 'failure'];
            }

            $redirect = $result['transactionPaymentUrl'] ?: $this->get_return_url($order);
            $order->set_transaction_id($result['transactionId']);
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
}
