<?php

namespace Tpay;

use Throwable;
use Tpay\Helpers\BlikZeroPolicy;
use Tpay\Helpers\OrderLock;
use Tpay\Repository\OrderRepository;
use WC_Order;

defined('ABSPATH') || exit();

class TpayBlik extends TpayGateways
{
    public const CHANNEL_ID = 64;

    private $blik0_enabled;
    private $user_blik_alias;
    private $user_has_saved_blik_alias;

    public function __construct()
    {
        parent::__construct(TPAYBLIK_ID, TPAYBLIK);
        $this->has_terms_checkbox = true;
        $this->icon = apply_filters('woocommerce_tpay_icon', plugin_dir_url(__FILE__).'../views/img/blik.png');
        $this->blik0_enabled = $this->blik0_is_active();
    }

    public function init_form_fields()
    {
        parent::tpay_init_form_fields(false, true);
    }

    public function isBlikZeroEnabled(): bool
    {
        return $this->blik0_enabled;
    }

    public function payment_fields()
    {
        $this->init_blik_user_info();

        if ($this->description) {
            echo wpautop(wp_kses_post($this->description));
        }

        $agreements = '';
        $alias = false;

        if ($this->has_terms_checkbox) {
            $agreements = $this->gateway_helper->agreements_field();
        }

        if ($this->user_has_saved_blik_alias) {
            $alias = true;
        }

        if ($this->blik0_enabled) {
            include plugin_dir_path(__FILE__).'../views/html/blik0.php';
        } else {
            include plugin_dir_path(__FILE__).'../views/html/agreements.php';
        }
    }

    public static function get_form_blik0(): array
    {
        return [
            'enable_blik0' => [
                'title' => __('Enable Blik lvl 0', 'tpay'),
                'type' => 'checkbox',
                'description' => __('Allows to enter blik code on the order page', 'tpay'),
                'label' => __('Enable', 'tpay'),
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
        $this->set_payment_data($order, self::CHANNEL_ID);

        if (!$this->additional_payment_data() && $this->blik0_enabled) {
            return ['result' => 'failure'];
        }

        $result = $this->process_transaction($order);

        if (is_array($result) && 'success' == ($result['result'] ?? null)) {
            if ($errors_list = $this->gateway_helper->tpay_has_errors($result)) {
                wc_add_notice(implode(' ', $errors_list), 'error');

                return ['result' => 'failure'];
            }

            $redirect = $result['transactionPaymentUrl'] ?: $this->get_return_url($order);
            $order->set_transaction_id($result['transactionId']);
            $order->update_meta_data('crc', $this->crc);
            $order->set_payment_method($this->id);

            if ($this->blik0_is_active()) {
                $order->update_meta_data('blik0', 'active');
                $order->update_meta_data(BlikZeroPolicy::META_LAST_PAY_AT, time());
            }

            $order->save();

            return [
                'result' => 'success',
                'redirect' => $this->blik0_is_active() ? $this->get_return_url($order) : $redirect,
            ];
        }

        if (is_array($result) && !empty($result['message'])) {
            $message = (string) $result['message'];
            $this->gateway_helper->tpay_logger(
                'Nie udało się utworzyć transakcji dla zamówienia: '.$order->get_id().'. Tpay zwrócił błąd: '.self::sanitize_log_message($message)
            );
            $maskedResult = OpenApi\Utilities\SensitiveDataMasker::maskData($result);
            $this->gateway_helper->tpay_logger('Zrzut odpowiedzi: '.self::sanitize_log_message((string) json_encode($maskedResult)));
        } else {
            $message = __('Payment error', 'tpay');
            $this->gateway_helper->tpay_logger(
                'Nie udało się utworzyć transakcji dla zamówienia: '.$order->get_id().'. Tpay nie zwrócił komunikatu błędu'
            );
        }

        wc_add_notice($message, 'error');

        return ['result' => 'failure'];
    }

    public function process_transaction(WC_Order $order)
    {
        $this->payment_data = apply_filters('tpay_transport_before_transaction', $this->payment_data, $order);
        $api = $this->tpay_api();
        if (!$api) {
            return [
                'result' => 'error',
                'message' => __('Payment error', 'tpay'),
            ];
        }

        try {
            $transaction = $api->transactions()->createTransactionWithInstantRedirection(
                $this->payment_data
            );
        } catch (Throwable $e) {
            $this->gateway_helper->tpay_logger(
                'Nieudana próba utworzenia transakcji BLIK dla zamówienia '.$order->get_id().': '.self::sanitize_log_message($e->getMessage())
            );

            return [
                'result' => 'error',
                'message' => __('Payment error', 'tpay'),
            ];
        }

        if ($this->blik0_is_active()) {
            if (!is_array($transaction) || empty($transaction['transactionId'])) {
                $errMessage = is_array($transaction) && !empty($transaction['message'])
                    ? (string) $transaction['message']
                    : __('Payment error', 'tpay');

                return [
                    'result' => 'error',
                    'message' => $errMessage,
                ];
            }

            $this->additional_payment_data = apply_filters('tpay_transport_before_pay', $this->additional_payment_data, $order);
            try {
                $payResult = $api->transactions()->createInstantPaymentByTransactionId(
                    $this->additional_payment_data,
                    $transaction['transactionId']
                );
                // A rejected BLIK code (HTTP 4xx does not throw) must be shown on the thank you page at once.
                $order->update_meta_data(
                    BlikZeroPolicy::META_LAST_PAY_FAILED,
                    isset($payResult['result']) && 'success' === $payResult['result'] ? 'no' : 'yes'
                );
                apply_filters('tpay_transport_after_transaction', $transaction, $order);
            } catch (Throwable $e) {
                $this->gateway_helper->tpay_logger(
                    'Błąd podczas tworzenia płatności BLIK dla zamówienia '.$order->get_id().': '.self::sanitize_log_message($e->getMessage())
                );

                return [
                    'result' => 'error',
                    'message' => __('Payment error', 'tpay'),
                ];
            }

            return $transaction;
        }

        if (is_array($transaction) && isset($transaction['transactionPaymentUrl'])) {
            return $transaction;
        }

        $errMessage = is_array($transaction) && !empty($transaction['message'])
            ? (string) $transaction['message']
            : __('Payment error', 'tpay');

        $this->gateway_helper->tpay_logger(
            'Nieudane utworzenie transakcji BLIK, wiadomość Tpay: '.self::sanitize_log_message($errMessage)
        );

        return [
            'result' => 'error',
            'message' => $errMessage,
        ];
    }

    /** Single read of the transaction from the Tpay API (no waiting, no loop). */
    public function checkTransactionStatus(string $transactionId): array
    {
        $api = $this->tpay_api();
        if (!$api) {
            throw new OpenApi\Utilities\TpayException('Tpay API unavailable');
        }

        $result = $api->transactions()->getTransactionById($transactionId);

        return is_array($result) ? $result : [];
    }

    /**
     * Status for the BLIK level 0 thank you page: at most one Tpay API call per order every
     * BlikZeroPolicy::STATUS_CACHE_TTL seconds.
     *
     * @return array{status: string, attemptsLeft: int}
     */
    public function blikZeroStatus(WC_Order $order): array
    {
        $status = BlikZeroPolicy::statusWithoutApi($order, time());

        if (null === $status) {
            $cacheKey = 'tpay_blik0_status_'.$order->get_id();
            $status = get_transient($cacheKey);

            if (!is_string($status) || '' === $status) {
                $status = BlikZeroPolicy::STATUS_PENDING;
                $lock = new OrderLock();

                // a parallel request is already asking the API for this order: do not ask again
                if ($lock->acquire('blik0st', (int) $order->get_id(), 0)) {
                    try {
                        $status = BlikZeroPolicy::statusFromTransaction(
                            $this->checkTransactionStatus((string) $order->get_transaction_id()),
                            (int) $order->get_meta(BlikZeroPolicy::META_REPAY_COUNT)
                        );
                    } catch (Throwable $e) {
                        // TpayException (e.g. malformed transaction id) or an unavailable API connection
                        $this->gateway_helper->tpay_logger('Nie udało się sprawdzić statusu płatności BLIK: '.$e->getMessage());
                        $status = BlikZeroPolicy::STATUS_ERROR;
                    } finally {
                        set_transient($cacheKey, $status, BlikZeroPolicy::STATUS_CACHE_TTL);
                        $lock->release('blik0st', (int) $order->get_id());
                    }
                }
            }
        }

        return ['status' => $status, 'attemptsLeft' => BlikZeroPolicy::repayAttemptsLeft($order)];
    }

    /**
     * A new BLIK code for an unpaid BLIK level 0 order (at most BlikZeroPolicy::MAX_REPAY_ATTEMPTS).
     *
     * @return array{result: string, http: int, attemptsLeft: int}
     */
    public function repayBlikZero(WC_Order $order, string $blikCode): array
    {
        $orderId = (int) $order->get_id();
        $lock = new OrderLock();

        // same lock as the notifications and the switch to a bank transfer
        if (!$lock->acquire(OrderLock::ORDER_SCOPE, $orderId, 0)) {
            return ['result' => 'busy', 'http' => 429, 'attemptsLeft' => BlikZeroPolicy::repayAttemptsLeft($order)];
        }

        try {
            $order = (new OrderRepository())->reload($order) ?: $order;

            if (!BlikZeroPolicy::isAwaitingBlikZero($order)) {
                return ['result' => 'not_allowed', 'http' => 409, 'attemptsLeft' => 0];
            }

            if (BlikZeroPolicy::repayAttemptsLeft($order) <= 0) {
                return ['result' => 'limit', 'http' => 429, 'attemptsLeft' => 0];
            }

            if (!preg_match('/^\d{6}$/', $blikCode)) {
                return ['result' => 'error', 'http' => 200, 'attemptsLeft' => BlikZeroPolicy::repayAttemptsLeft($order)];
            }

            // count the attempt before calling the API (a failing call is an attempt as well)
            $order->update_meta_data(BlikZeroPolicy::META_REPAY_COUNT, (int) $order->get_meta(BlikZeroPolicy::META_REPAY_COUNT) + 1);
            $order->update_meta_data(BlikZeroPolicy::META_LAST_PAY_AT, time());
            $order->update_meta_data(BlikZeroPolicy::META_LAST_PAY_FAILED, 'yes');
            $order->save();
            delete_transient('tpay_blik0_status_'.$orderId);

            try {
                $transaction = $this->blik((string) $order->get_transaction_id(), $blikCode);
            } catch (Throwable $e) {
                // TpayException (e.g. malformed transaction id) or an unavailable API connection
                $this->gateway_helper->tpay_logger('Nieudana inicjalizacja płatności BLIK, błąd: '.$e->getMessage());
                $transaction = [];
            }

            $accepted = isset($transaction['result']) && 'success' === $transaction['result'];

            if ($accepted) {
                $order->update_meta_data(BlikZeroPolicy::META_LAST_PAY_FAILED, 'no');
                $order->save();
            }

            return [
                'result' => $accepted ? BlikZeroPolicy::STATUS_PENDING : BlikZeroPolicy::STATUS_ERROR,
                'http' => 200,
                'attemptsLeft' => BlikZeroPolicy::repayAttemptsLeft($order),
            ];
        } finally {
            $lock->release(OrderLock::ORDER_SCOPE, $orderId);
        }
    }

    private function blik0_is_active(): bool
    {
        $settings = get_option('woocommerce_tpayblik_settings', ['enable_blik0' => 'no']);

        return is_array($settings) && 'yes' == ($settings['enable_blik0'] ?? 'no');
    }

    private function additional_payment_data()
    {
        $this->init_blik_user_info();

        if ($this->blik0_enabled) {
            $this->additional_payment_data = [
                'channelId' => $this->payment_data['pay']['channelId'],
                'method' => $this->payment_data['pay']['method'],
                'blikPaymentData' => [
                    'type' => 0,
                ],
            ];

            $blikType = $this->request->get('blik-type');
            if ('code' == $blikType || empty($blikType)) {
                $rawBlik0 = $this->request->get('blik0');
                $blik0 = is_scalar($rawBlik0) ? preg_replace('/[^0-9]/', '', (string) $rawBlik0) : '';
                if (is_string($blik0) && '' !== $blik0) {
                    if (1 !== preg_match('/^\d{6}$/D', $blik0)) {
                        $this->gateway_helper->tpay_logger(
                            'Nieudana płatność BLIK, błąd: '.__('Invalid BLIK six-digit code', 'tpay')
                        );
                        wc_add_notice(__('Invalid BLIK six-digit code', 'tpay'), 'error');

                        return false;
                    }

                    $this->additional_payment_data['blikPaymentData'] = [
                        'blikToken' => $blik0,
                        'type' => 0,
                    ];

                    if ($this->user_blik_alias && !$this->user_has_saved_blik_alias) {
                        $this->additional_payment_data['blikPaymentData']['aliases'] = [
                            'value' => $this->user_blik_alias,
                            'type' => 'UID',
                            'label' => get_bloginfo('name'),
                        ];
                    }
                } else {
                    $this->gateway_helper->tpay_logger(
                        'Nieudana płatność BLIK, błąd: '.__('Enter Blik code', 'tpay')
                    );
                    wc_add_notice(__('Enter Blik code', 'tpay'), 'error');

                    return false;
                }
            } elseif ('alias' == $blikType && $this->user_has_saved_blik_alias && is_string($this->user_blik_alias) && '' !== $this->user_blik_alias) {
                $this->additional_payment_data['blikPaymentData']['aliases'] = [
                    'value' => $this->user_blik_alias,
                    'type' => 'UID',
                    'label' => get_bloginfo('name'),
                ];
            } else {
                $this->gateway_helper->tpay_logger('Nieudana płatność BLIK, błąd: '.__('Payment error', 'tpay'));
                wc_add_notice(__('Payment error', 'tpay'), 'error');

                return false;
            }

            return true;
        }

        return false;
    }

    private function init_blik_user_info()
    {
        [$this->user_blik_alias, $this->user_has_saved_blik_alias] = $this->gateway_helper->user_blik_status();
    }

    private function blik(string $transactionId, string $blikCode): array
    {
        $api = $this->tpay_api();
        if (!$api) {
            throw new OpenApi\Utilities\TpayException('Tpay API unavailable');
        }

        $additional_payment_data = [
            'channelId' => 64,
            'method' => 'pay_by_link',
            'blikPaymentData' => [
                'type' => 0,
                'blikToken' => $blikCode,
            ],
        ];

        $additional_payment_data = apply_filters('tpay_transport_before_pay', $additional_payment_data, null);

        return $api->transactions()->createInstantPaymentByTransactionId($additional_payment_data, $transactionId);
    }
}
