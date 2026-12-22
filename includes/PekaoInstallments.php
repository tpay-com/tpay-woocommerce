<?php

namespace Tpay;

use Throwable;
use Tpay\Api\Dtos\Channel;
use WC_Admin_Settings;
use WC_Order;

defined('ABSPATH') || exit();

class PekaoInstallments extends TpayGateways
{
    public function __construct()
    {
        parent::__construct(TPAYPEKAOINSTALLMENTS_ID, TPAYPEKAOINSTALLMENTS);
        $this->has_terms_checkbox = true;
        $this->icon = apply_filters('woocommerce_tpay_icon', plugin_dir_url(__FILE__).'../views/img/raty_pekao.png');
    }

    public static function get_form_installments(): array
    {
        return [
            'tpay_settings_installments_merchant_id' => [
                'title' => __('Merchant ID', 'tpay'),
                'type' => 'number',
                'description' => __('When the installment simulator is enabled, the merchant ID field must be filled in', 'tpay'),
                'label' => __('Show', 'tpay'),
                'desc_tip' => true,
            ],
            'tpay_settings_installments_product' => [
                'title' => __('Installments simulator on product page', 'tpay'),
                'type' => 'checkbox',
                'description' => __('Enable installments simulator on product page', 'tpay'),
                'label' => __('Show', 'tpay'),
                'desc_tip' => true,
            ],
            'tpay_settings_installments_cart' => [
                'title' => __('Installments simulator on cart page', 'tpay'),
                'type' => 'checkbox',
                'description' => __('Enable installments simulator on cart page', 'tpay'),
                'label' => __('Show', 'tpay'),
                'desc_tip' => true,
            ],
            'tpay_settings_installments_checkout' => [
                'title' => __('Installments simulator on checkout page', 'tpay'),
                'type' => 'checkbox',
                'description' => __('Enable installments simulator on checkout page', 'tpay'),
                'label' => __('Show', 'tpay'),
                'desc_tip' => true,
            ],
        ];
    }

    public function init_form_fields()
    {
        parent::tpay_init_form_fields(false, false, false, true);
    }

    /**
     * Validates the Pekao installment simulator Merchant ID on the WooCommerce settings form.
     *
     * @param string $key
     */
    public function validate_tpay_settings_installments_merchant_id_field($key, $value): string
    {
        $value = is_string($value) ? wp_unslash($value) : $value;

        if (Helpers\MerchantId::isInvalidInput($value)) {
            WC_Admin_Settings::add_error(__('Tpay: Merchant ID must be a positive integer. The previous value has been kept.', 'tpay'));

            return Helpers\MerchantId::sanitize($this->get_option($key));
        }

        return Helpers\MerchantId::sanitize($value);
    }

    public function payment_fields()
    {
        if ($this->description) {
            echo wpautop(wp_kses_post($this->description));
        }

        $agreements = '';

        if ($this->has_terms_checkbox) {
            $agreements = $this->gateway_helper->agreements_field();
        }

        try {
            $channels = $this->channels();
        } catch (Throwable $e) {
            $this->gateway_helper->tpay_logger('Błąd pobierania kanałów płatności: '.$e->getMessage());
            $channels = [];
        }

        $cartTotal = $this->getCartTotal();

        $list = $this->filter_out_constraints(array_filter($channels, function (Channel $channel) {
            foreach ($channel->groups as $group) {
                if (TPAYPEKAOINSTALLMENTS !== $group->id) {
                    return false;
                }
            }

            return !(empty($channel->groups));
        }));

        include plugin_dir_path(__FILE__).'../views/html/pekao.php';
    }

    public function process_payment($order_id)
    {
        $this->crc = $this->createCRC($order_id);
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return ['result' => 'failure'];
        }
        $rawChannelId = $this->request->get('tpay-channel-id');
        $trimmedChannelId = is_scalar($rawChannelId) ? trim((string) $rawChannelId) : '';

        if (1 !== preg_match('/^[1-9]\d*$/D', $trimmedChannelId) || !$this->isAllowedInstallmentsChannel((int) $trimmedChannelId, (float) $order->get_total())) {
            $this->gateway_helper->tpay_logger('Nieudana próba płatności ratalnej- nieprawidłowy lub niewybrany kanał ratalny');
            wc_add_notice(__('Select a bank', 'tpay'), 'error');

            return ['result' => 'failure'];
        }

        $channelId = (int) $trimmedChannelId;
        $this->set_payment_data($order, $channelId);
        $this->payment_data['pay'] = ['channelId' => $channelId];

        $result = $this->process_transaction($order);

        if (is_array($result) && 'success' == ($result['result'] ?? null)) {
            if ($errors_list = $this->gateway_helper->tpay_has_errors($result)) {
                $this->gateway_helper->tpay_logger('Nieudana próba płatności ratalnej- zwrócone następujące błędy: '.implode(' ', $errors_list));
                wc_add_notice(implode(' ', $errors_list), 'error');

                return ['result' => 'failure'];
            }

            $redirect = $result['transactionPaymentUrl'] ?: $this->get_return_url($order);
            $order->set_transaction_id($result['transactionId']);
            $order->set_payment_method($this->id);
            $order->update_meta_data('crc', $this->crc);

            $order->save();

            return [
                'result' => 'success',
                'redirect' => $redirect,
            ];
        }

        wc_add_notice(__('Payment error', 'tpay'), 'error');

        return ['result' => 'failure'];
    }

    private function isAllowedInstallmentsChannel(int $channelId, float $orderTotal): bool
    {
        try {
            $channels = $this->channels();
        } catch (Throwable $e) {
            $channels = [];
        }

        if (empty($channels)) {
            return $channelId > 0 && TPAYPEKAOINSTALLMENTS !== $channelId;
        }

        foreach ($channels as $channel) {
            if ((int) $channel->id !== $channelId) {
                continue;
            }

            if (empty($channel->groups)) {
                return false;
            }

            foreach ($channel->groups as $group) {
                if (TPAYPEKAOINSTALLMENTS !== (int) $group->id) {
                    return false;
                }
            }

            if (is_array($channel->constraints)) {
                foreach ($channel->constraints as $constraint) {
                    if ('amount' === $constraint->field) {
                        if ('min' == $constraint->type && $orderTotal < (float) $constraint->value) {
                            return false;
                        }
                        if ('max' == $constraint->type && $orderTotal > (float) $constraint->value) {
                            return false;
                        }
                    }
                }
            }

            return true;
        }

        return false;
    }
}
