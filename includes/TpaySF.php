<?php

namespace Tpay;

use Throwable;
use Tpay\Api\Dtos\Group;
use WC_Admin_Settings;
use WC_Data_Exception;
use WC_Order;

defined('ABSPATH') || exit();

class TpaySF extends TpayGateways
{
    public $card_helper;
    protected static $hookRegistered = false;

    public function __construct()
    {
        parent::__construct(TPAYSF_ID, TPAYSF);
        $this->card_helper = new Helpers\CardHelper();
        $this->has_terms_checkbox = true;
        $this->icon = $this->gateway_helper->get_groups_image_url(TPAYSF);
        $this->setSubscriptionsSupport();
        try {
            $channels = $this->channels();
        } catch (Throwable $e) {
            $this->gateway_helper->tpay_logger('Błąd podczas pobierania kanałów płatności: '.$e->getMessage());
            $channels = [];
        }

        $has_sf = false;

        foreach ($channels as $channel) {
            $groupIds = array_map(function (Group $group) {
                return $group->id;
            }, $channel->groups);

            if (in_array(TPAYSF, $groupIds)) {
                $has_sf = true;
            }
        }

        if (!$has_sf || 'PLN' != get_woocommerce_currency()) {
            add_filter('woocommerce_available_payment_gateways', [$this, 'unset_gateway']);
        }
    }

    public function init_form_fields()
    {
        parent::tpay_init_form_fields(false, false, true);
    }

    /**
     * @param WC_Order $order
     *
     * @throws WC_Data_Exception
     *
     * @return bool
     */
    public function scheduled_subscription_payment($chargeAmount, $order)
    {
        if (!$order instanceof WC_Order) {
            return false;
        }

        $user_id = (int) $order->get_user_id();

        if ($user_id > 0) {
            $sourceOrderIds = $this->resolveSubscriptionSourceOrderIds($order);
            $use_card = $this->card_helper->get_subscription_card($user_id, $sourceOrderIds);

            if (!is_array($use_card) || empty($use_card['token'])) {
                $order->update_status('failed');
                $order->add_order_note(__('Nieudana płatność kartą - brak zapisanego tokenu karty', 'tpay'));
                $this->gateway_helper->tpay_logger('Nieudane odnowienie subskrypcji w zamówieniu '.$order->get_id().' - brak zapisanej ważnej karty użytkownika '.$user_id);

                return false;
            }

            $merchant_email = get_option('admin_email');

            if (tpayOption('global_merchant_email')) {
                $merchant_email = tpayOption('global_merchant_email');
            }

            $payer_data = $this->gateway_helper->payer_data($order, tpayOption('global_tax_id_meta_field_name'));
            $payment_data = [
                'description' => __('Order', 'tpay').' #'.$order->get_id(),
                'amount' => $chargeAmount,
                'pay' => [
                    'channelId' => TpayCC::CHANNEL_ID,
                ],
                'payer' => $payer_data,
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

            $paydata = [
                'channelId' => TpayCC::CHANNEL_ID,
                'method' => 'sale',
                'cardPaymentData' => [
                    'token' => $use_card['token'],
                ],
            ];

            $crc = $this->createCRC($order->get_id());
            $payment_data['hiddenDescription'] = $crc;

            $api = $this->tpay_api();
            if (!$api) {
                $order->update_status('failed');
                $order->add_order_note(__('Nieudana płatność kartą', 'tpay'));
                $this->gateway_helper->tpay_logger('Nieudana próba utworzenia transakcji kartą dla zamówienia '.$order->get_id().' - brak połączenia z API Tpay');

                return false;
            }

            $payment_data = apply_filters('tpay_transport_before_transaction', $payment_data, $order);
            try {
                $transaction = $api->transactions()->createTransactionWithInstantRedirection($payment_data);
                apply_filters('tpay_transport_after_transaction', $transaction, $order);
            } catch (Throwable $e) {
                $order->update_status('failed');
                $order->add_order_note(__('Nieudana płatność kartą', 'tpay'));
                $this->gateway_helper->tpay_logger('Nieudana próba utworzenia transakcji kartą dla zamówienia '.$order->get_id().': '.self::sanitize_log_message($e->getMessage()));

                return false;
            }
            $paydata = apply_filters('tpay_transport_before_pay', $paydata, $order);
            try {
                $result = $api->transactions()->createInstantPaymentByTransactionId($paydata, $transaction['transactionId'] ?? null);
            } catch (Throwable $e) {
                // e.g. TpayException('Invalid path segment parameter') for a missing / malformed transaction id
                $this->gateway_helper->tpay_logger('Nieudana próba płatności kartą (subskrypcja) dla zamówienia '.$order->get_id().': '.self::sanitize_log_message($e->getMessage()));
                $result = ['result' => 'error'];
            }

            if (is_array($result) && 'success' == ($result['result'] ?? null)) {
                $order->set_transaction_id($result['transactionId']);
                $order->update_meta_data('crc', $payment_data['hiddenDescription']);
                $order->set_payment_method($this->id);
                $order->save();

                $this->gateway_helper->tpay_logger(
                    'Subskrypcja do zamówienia '.$order->get_id().' osiągnęła status: '.($result['status'] ?? '')
                );

                // wait for order confirmation by webhook
                return true;
            }

            $order->update_status('failed');
            $order->add_order_note(__('Nieudana płatność kartą'));
            $this->gateway_helper->tpay_logger('Nieudane odnowienie subskrypcji w zamówieniu '.$order->get_id());
            $maskedResult = OpenApi\Utilities\SensitiveDataMasker::maskData($result);
            $this->gateway_helper->tpay_logger('Błąd komunikacji z API: '.self::sanitize_log_message((string) json_encode($maskedResult)));
        } else {
            $order->update_status('failed');
            $order->add_order_note(__('Nieudana płatność kartą'));
            $this->gateway_helper->tpay_logger('Brak user id w nowym zamówieniu');
        }

        return false;
    }

    public function payment_fields()
    {
        if ($this->description) {
            echo wpautop(wp_kses_post($this->description));
        }

        if ($this->has_terms_checkbox) {
            $agreements = $this->gateway_helper->agreements_field();
        }

        $cards = $this->userCards();
        include plugin_dir_path(__FILE__).'../views/html/sf.php';
    }

    /**
     * Only a Base64 / PEM public key may be saved; an invalid value keeps the previous key.
     *
     * @param string $key
     */
    public function validate_sf_rsa_field($key, $value): string
    {
        $value = is_string($value) ? wp_unslash($value) : '';

        if (!Helpers\RsaPublicKey::isValid($value)) {
            WC_Admin_Settings::add_error(__('Tpay: invalid RSA key format (only the Base64 key from the Merchant Panel is allowed). The previous value has been kept.', 'tpay'));

            return Helpers\RsaPublicKey::sanitize($this->get_option($key));
        }

        return Helpers\RsaPublicKey::sanitize($value);
    }

    public static function get_form_sf(): array
    {
        return [
            'sf_rsa' => [
                'title' => __('RSA key', 'tpay'),
                'type' => 'text',
                'class' => 'sf-rsa-global',
                'description' => __('You find in Merchant\'s Panel: Credit card payments -> API', 'tpay'),
                'label' => __('RSA key', 'tpay'),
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
        $this->set_payment_data($order, TpayCC::CHANNEL_ID);

        if (!$this->additional_payment_data($order_id)) {
            return ['result' => 'failure'];
        }

        $result = $this->process_transaction($order);

        if (is_array($result) && 'success' == ($result['result'] ?? null)) {
            if ($errors_list = $this->gateway_helper->tpay_has_errors($result)) {
                $this->gateway_helper->tpay_logger('Nieudana próba płatności kartą na stronie sklepu- zwrócone następujące błędy: '.implode(' ', $errors_list));
                wc_add_notice(implode(' ', $errors_list), 'error');

                return [
                    'result' => 'failure',
                ];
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

        return [
            'result' => 'failure',
        ];
    }

    public function process_transaction(WC_Order $order)
    {
        $this->payment_data = apply_filters('tpay_transport_before_transaction', $this->payment_data, $order);
        $api = $this->tpay_api();
        if (!$api) {
            return [
                'result' => 'error',
                'message' => __('Unable to create transaction', 'tpay'),
            ];
        }

        try {
            $transaction = $api->transactions()->createTransactionWithInstantRedirection($this->payment_data);
        } catch (Throwable $e) {
            $this->gateway_helper->tpay_logger('Nieudana próba utworzenia transakcji kartą dla zamówienia '.$order->get_id().': '.self::sanitize_log_message($e->getMessage()));

            return [
                'result' => 'error',
                'message' => __('Unable to create transaction', 'tpay'),
            ];
        }

        if (!is_array($transaction) || empty($transaction['transactionId'])) {
            return [
                'result' => 'error',
                'message' => __('Unable to create transaction', 'tpay'),
            ];
        }

        $order->set_transaction_id($transaction['transactionId']);
        $order->update_meta_data('crc', $this->crc);

        $this->additional_payment_data = apply_filters('tpay_transport_before_pay', $this->additional_payment_data, $order);
        try {
            $result = $api->transactions()->createInstantPaymentByTransactionId($this->additional_payment_data, $transaction['transactionId']);
        } catch (Throwable $e) {
            // e.g. TpayException('Invalid path segment parameter') for a missing / malformed transaction id
            $this->gateway_helper->tpay_logger('Nieudana próba płatności kartą dla zamówienia '.$order->get_id().': '.self::sanitize_log_message($e->getMessage()));

            return ['result' => 'error'];
        }

        if (is_array($result) && 'success' == ($result['result'] ?? null)) {
            return $result;
        }

        $maskedResult = OpenApi\Utilities\SensitiveDataMasker::maskData($result);
        $this->gateway_helper->tpay_logger('Nieudana próba płatności kartą dla zamówienia '.$order->get_id().', odpowiedź: '.self::sanitize_log_message((string) json_encode($maskedResult)));

        return [
            'result' => 'error',
            'message' => __('Unable to create transaction', 'tpay'),
        ];
    }

    /**
     * Collects initial / parent order IDs associated with a WooCommerce Subscriptions renewal order.
     *
     * @return int[]
     */
    private function resolveSubscriptionSourceOrderIds(WC_Order $renewalOrder): array
    {
        $sourceIds = [];

        if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
            $subscriptions = wcs_get_subscriptions_for_renewal_order($renewalOrder);
            if (is_array($subscriptions)) {
                foreach ($subscriptions as $subscription) {
                    if (is_object($subscription)) {
                        if (method_exists($subscription, 'get_parent_id') && (int) $subscription->get_parent_id() > 0) {
                            $sourceIds[] = (int) $subscription->get_parent_id();
                        }
                        if (method_exists($subscription, 'get_id') && (int) $subscription->get_id() > 0) {
                            $sourceIds[] = (int) $subscription->get_id();
                        }
                    }
                }
            }
        }

        $renewalSubId = (int) $renewalOrder->get_meta('_subscription_renewal');
        if ($renewalSubId > 0) {
            $sourceIds[] = $renewalSubId;
            if (function_exists('wc_get_order')) {
                $subObj = wc_get_order($renewalSubId);
                if (is_object($subObj) && method_exists($subObj, 'get_parent_id') && (int) $subObj->get_parent_id() > 0) {
                    $sourceIds[] = (int) $subObj->get_parent_id();
                }
            }
        }

        if ((int) $renewalOrder->get_parent_id() > 0) {
            $sourceIds[] = (int) $renewalOrder->get_parent_id();
        }

        return array_values(array_unique($sourceIds));
    }

    private function setSubscriptionsSupport()
    {
        $subscriptionsSupport = [
            'subscriptions',
            'subscription_cancellation',
            'subscription_suspension',
            'subscription_reactivation',
            'subscription_amount_changes',
            'subscription_date_changes',
            'subscription_payment_method_change',
            'subscription_payment_method_change_customer',
            'subscription_payment_method_change_admin',
            'multiple_subscriptions',
        ];

        if (class_exists('WC_Subscriptions', false)) {
            $this->supports = array_merge($this->supports, $subscriptionsSupport);
            if (!self::$hookRegistered) {
                add_action(
                    'woocommerce_scheduled_subscription_payment_'.$this->id,
                    [$this, 'scheduled_subscription_payment'],
                    10,
                    2
                );
                self::$hookRegistered = true;
            }
        }
    }

    private function userCards($user_id = null)
    {
        $user_id = null === $user_id ? (int) get_current_user_id() : (int) $user_id;
        $result = [];

        foreach (Helpers\CardHelper::get_user_cards($user_id) as $card) {
            $result[$card['id']] = [
                'vendor' => $card['vendor'],
                'short_code' => $card['short_code'],
                'token' => $card['token'],
            ];
        }

        return $result;
    }

    private function additional_payment_data($order_id)
    {
        $this->additional_payment_data['channelId'] = $this->payment_data['pay']['channelId'];
        $this->additional_payment_data['method'] = $this->payment_data['pay']['method'];

        $order = wc_get_order($order_id);
        $userId = $order instanceof WC_Order ? (int) $order->get_user_id() : 0;

        $rawCardId = $this->request->get('saved-card');
        $rawCardIdStr = is_scalar($rawCardId) ? trim((string) $rawCardId) : '';
        $hasSavedCardSelection = '' !== $rawCardIdStr && 'another-card' !== $rawCardIdStr;

        if ($hasSavedCardSelection) {
            if (1 !== preg_match('/^[1-9]\d*$/D', $rawCardIdStr)) {
                $this->gateway_helper->tpay_logger('Nieudana próba płatności zapisaną kartą- nieprawidłowy identyfikator karty');
                wc_add_notice(__('Enter the correct card details', 'tpay'), 'error');

                return false;
            }

            $card = $this->card_helper->get_card_by_id((int) $rawCardIdStr);
            if (!is_array($card) || empty($card['token'])) {
                $this->gateway_helper->tpay_logger('Nieudana próba płatności zapisaną kartą- karta nie należy do użytkownika lub brak tokenu');
                wc_add_notice(__('Enter the correct card details', 'tpay'), 'error');

                return false;
            }

            $this->additional_payment_data['cardPaymentData'] = ['token' => $card['token']];
        } elseif ($carddata = $this->request->get('carddata')) {
            $carddata = is_string($carddata) ? trim($carddata) : '';
            if ('' === $carddata || 'false' === strtolower($carddata)) {
                $this->gateway_helper->tpay_logger('Nieudana próba płatności kartą na stronie sklepu- błąd szyfrowania karty');
                wc_add_notice(__('Enter the correct card details', 'tpay'), 'error');

                return false;
            }

            $this->additional_payment_data['cardPaymentData'] = ['card' => $carddata];

            if ($this->request->get('save-card')) {
                $save_card = [
                    'card_vendor' => $this->request->get('card_vendor'),
                    'card_short_code' => $this->request->get('card_short_code'),
                    'crc' => $this->crc,
                ];

                if ($this->card_helper->save_card($save_card, $userId)) {
                    $this->additional_payment_data['cardPaymentData']['save'] = true;
                }
            }
        } else {
            $this->gateway_helper->tpay_logger('Nieudana próba płatności kartą na stronie sklepu- niepoprawne dane karty');
            wc_add_notice(__('Enter the correct card details', 'tpay'), 'error');

            return false;
        }

        if (class_exists('WC_Subscriptions_Order', false) && function_exists('wcs_order_contains_subscription') && wcs_order_contains_subscription($order_id)) {
            if (!$hasSavedCardSelection && (!$this->request->get('save-card') || $userId <= 0)) {
                $this->gateway_helper->tpay_logger('Nieudana próba uruchomienia subskrypcji- użytkownik nie zaznaczył chęci zapisania karty.');
                wc_add_notice(__('In order to purchase a subscription service, you must agree to save the card', 'tpay'), 'error');

                return false;
            }
        }

        return true;
    }
}
