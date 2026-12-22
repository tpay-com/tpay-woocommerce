<?php

namespace Tpay;

use Throwable;
use Tpay\Repository\OrderRepository;
use WC_Order;

defined('ABSPATH') || exit();

class Tpay extends TpayGateways
{
    private $unset_banks = [];

    /** @var bool */
    private $hide_bank_selection;

    public function __construct()
    {
        parent::__construct(TPAYPBL_ID);
        $this->has_terms_checkbox = true;
        $this->hide_bank_selection = 'yes' === $this->tpay_get_option(['woocommerce_tpaypbl_settings', 'hide_bank_selection']);
    }

    public function init_form_fields()
    {
        parent::tpay_init_form_fields(true);
    }

    public function isBankSelectionHidden(): bool
    {
        return $this->hide_bank_selection;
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

        if ($this->hide_bank_selection) {
            include plugin_dir_path(__FILE__).'../views/html/agreements.php';

            return;
        }

        include plugin_dir_path(__FILE__).'../views/html/pbl.php';
    }

    public static function get_form_custom_order(): array
    {
        return [
            'custom_order' => [
                'title' => __('Custom order', 'tpay'),
                'type' => 'text',
                'description' => __('Custom order of displayed banks. Separate the values with a comma', 'tpay'),
                'placeholder' => __('Custom order of displayed banks. Separate the values with a comma', 'tpay'),
                'desc_tip' => true,
            ],
            'hide_bank_selection' => [
                'title' => __('Hide bank selection', 'tpay'),
                'type' => 'checkbox',
                'description' => __('Redirection to the Tpay Transaction Panel, without the option of selecting a bank on the order page', 'tpay'),
                'label' => __('Hide', 'tpay'),
                'desc_tip' => true,
            ],
        ];
    }

    public function process_payment($order_id)
    {
        $this->crc = $this->createCRC($order_id);
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return ['result' => 'failure'];
        }
        $channelId = null; // hidden bank selection: the customer chooses the bank on the Tpay page

        if (!$this->hide_bank_selection) {
            $rawChannelId = $this->request->get('tpay-channel-id');
            $trimmedChannelId = is_scalar($rawChannelId) ? trim((string) $rawChannelId) : '';

            if (1 !== preg_match('/^[1-9]\d*$/D', $trimmedChannelId) || !$this->isAllowedPblChannel((int) $trimmedChannelId, (float) $order->get_total())) {
                $this->gateway_helper->tpay_logger('Nieudana próba płatności PBL- nieprawidłowy lub niedostępny kanał płatności');
                wc_add_notice(__('Select a bank', 'tpay'), 'error');

                return ['result' => 'failure'];
            }

            $channelId = (int) $trimmedChannelId;
        }

        $this->set_payment_data($order, $channelId);
        $result = $this->process_transaction($order);

        if (is_array($result) && 'success' == ($result['result'] ?? null)) {
            if ($errors_list = $this->gateway_helper->tpay_has_errors($result)) {
                $this->gateway_helper->tpay_logger('Nieudana próba płatności- zwrócone następujące błędy: '.implode(' ', $errors_list));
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

        if (!$this->hide_bank_selection) {
            $this->payment_data['pay'] = [
                'channelId' => (int) $channelId,
                'method' => 'pay_by_link',
            ];
        }
    }

    public function payByTransfer(WC_Order $order)
    {
        // a paid / refunded order keeps its transaction id and CRC (see also tpay_pay_by_transfer())
        if (!Helpers\BlikZeroPolicy::isUnpaid($order)) {
            return ['status' => 'error', 'http' => 409];
        }

        $payer_data = $this->gateway_helper->payer_data($order, tpayOption('global_tax_id_meta_field_name'));
        $merchant_email = get_option('admin_email');

        if (tpayOption('global_merchant_email')) {
            $merchant_email = tpayOption('global_merchant_email');
        }

        $crc = $this->createCRC($order->get_id());

        $payment_data = [
            'description' => __('Order', 'tpay').' #'.$order->get_id(),
            'hiddenDescription' => $crc,
            'amount' => $order->get_total(),
            'payer' => $payer_data,
            'lang' => tpay_lang(),
            'callbacks' => [
                'payerUrls' => [
                    'success' => $order->get_checkout_order_received_url(),
                    'error' => wc_get_checkout_url(),
                ],
                'notification' => [
                    'url' => add_query_arg('wc-api', $this->gateway_data('api'), home_url('/')),
                    'email' => $merchant_email,
                ],
            ],
        ];

        $previousTransactionId = $order->get_transaction_id();
        $payment_data = apply_filters('tpay_transport_before_transaction', $payment_data, $order);
        $api = $this->tpay_api();
        if (!$api) {
            return ['status' => 'error'];
        }
        $transaction = $api->transactions()->createTransaction($payment_data);
        apply_filters('tpay_transport_after_transaction', $transaction, $order);

        if (!isset($transaction['transactionPaymentUrl'])) {
            return ['status' => 'error'];
        }

        $previousCrc = (string) $order->get_meta('crc');

        if ('' !== $previousCrc && $previousCrc !== $crc) {
            // a late notification of the previous (BLIK) transaction must still find this order
            $order->add_meta_data(OrderRepository::PREVIOUS_CRC_META, $previousCrc);

            // ... and complete it with the transaction it paid, not with the new transfer (UpdateOrderStatus)
            $previous = $order->get_meta(OrderRepository::PREVIOUS_TRANSACTIONS_META);
            $previous = is_array($previous) ? $previous : [];
            $previous[$previousCrc] = [
                'transaction_id' => (string) $previousTransactionId,
                'payment_method' => (string) $order->get_payment_method(),
                'payment_method_title' => (string) $order->get_payment_method_title(),
            ];
            $order->update_meta_data(OrderRepository::PREVIOUS_TRANSACTIONS_META, $previous);
        }

        $order->set_transaction_id($transaction['transactionId']);
        $order->update_meta_data('crc', $crc);
        $order->update_meta_data('blik0', '');
        $order->set_payment_method(TPAYPBL_ID);
        $order->set_payment_method_title(__('Online payment by Tpay', 'tpay'));

        $order->save();

        if ($previousTransactionId) {
            try {
                $this->cancelTransaction($previousTransactionId);
            } catch (Throwable $e) {
                // The new transaction is already created and saved - a failed cancel of the previous one
                // (e.g. TpayException for a malformed id) must not break the payment.
                $this->gateway_helper->tpay_logger('Nie udało się anulować poprzedniej transakcji: '.$e->getMessage());
            }
        }

        return [
            'status' => 'correct',
            'payment_url' => $transaction['transactionPaymentUrl'],
        ];
    }

    public function checkTransactionStatus($transactionId)
    {
        $api = $this->tpay_api();
        if (!$api) {
            throw new OpenApi\Utilities\TpayException('Tpay API unavailable');
        }

        return $api->transactions()->getTransactionById($transactionId);
    }

    private function cancelTransaction($transactionId)
    {
        $api = $this->tpay_api();
        if (!$api) {
            throw new OpenApi\Utilities\TpayException('Tpay API unavailable');
        }

        // SDK method validates and encodes the id as a single path segment (throws TpayException otherwise).
        $api->transactions()->cancelTransaction($transactionId);
    }

    private function isAllowedPblChannel(int $channelId, float $orderTotal): bool
    {
        try {
            $channels = $this->channels();
        } catch (Throwable $e) {
            $channels = [];
        }

        if (empty($channels)) {
            return $channelId > 0;
        }

        foreach ($channels as $channel) {
            if ((int) $channel->id !== $channelId) {
                continue;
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
