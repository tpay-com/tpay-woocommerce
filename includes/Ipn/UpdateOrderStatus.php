<?php

namespace Tpay\Ipn;

use Tpay\Helpers;
use Tpay\OpenApi\Model\Objects\NotificationBody\BasicPayment;
use Tpay\OpenApi\Utilities\SensitiveDataMasker;
use Tpay\OpenApi\Utilities\TpayException;
use Tpay\Repository\OrderRepository;
use Tpay\TpayGateways;
use WC_Order;

defined('ABSPATH') || exit();

class UpdateOrderStatus implements IpnInterface
{
    /** Seconds a notification waits for another one being processed for the same order. */
    public const LOCK_TIMEOUT = 10;

    /** One lock per order for notifications and the BLIK level 0 actions of the payer (new code, bank transfer). */
    public const LOCK_SCOPE = Helpers\OrderLock::ORDER_SCOPE;

    /** tr_id of the notification that completed the order. */
    public const PAID_TR_ID_META = '_tpay_paid_tr_id';

    /** tr_crc of the notification that completed the order. */
    public const PAID_CRC_META = '_tpay_paid_crc';

    /** tr_id of the last ignored CHARGEBACK notification (an order note is added once per tr_id). */
    public const IGNORED_CHARGEBACK_TR_ID_META = '_tpay_ignored_chargeback_tr_id';

    /** tr_id of the last ignored TRUE notification (an order note is added once per tr_id). */
    public const IGNORED_TR_ID_META = '_tpay_ignored_tr_id';

    private $gateway_helper;
    private $card_helper;
    private $orderRepository;
    private $paymentVerifier;
    private $orderLock;

    /**
     * Optional dependencies, used by unit tests only.
     *
     * @param null|Helpers\GatewayHelper $gatewayHelper
     * @param null|Helpers\CardHelper    $cardHelper
     * @param null|OrderRepository       $orderRepository
     * @param null|Helpers\OrderLock     $orderLock
     */
    public function __construct($gatewayHelper = null, $cardHelper = null, $orderRepository = null, ?PaymentVerifier $paymentVerifier = null, $orderLock = null)
    {
        $this->gateway_helper = $gatewayHelper ?: new Helpers\GatewayHelper();
        $this->card_helper = $cardHelper ?: new Helpers\CardHelper();
        $this->orderRepository = $orderRepository ?: new OrderRepository();
        $this->paymentVerifier = $paymentVerifier ?: new PaymentVerifier();
        $this->orderLock = $orderLock ?: new Helpers\OrderLock();
    }

    public function handle($notification): void
    {
        if (!$notification instanceof BasicPayment) {
            throw new TpayException('Invalid notification object for payment strategy');
        }

        if ($notification->isTestNotification()) {
            $maskedPayload = SensitiveDataMasker::maskData($notification->getNotificationAssociative());
            $this->gateway_helper->tpay_logger(
                'Odebrano testowe powiadomienie: '.TpayGateways::sanitize_log_message((string) json_encode($maskedPayload))
            );

            return;
        }

        $crc = $notification->tr_crc->getValue();
        $status = $notification->tr_status->getValue();

        $order = $this->orderRepository->orderByCrc($crc);

        if (!$order) {
            throw new TpayException('Order not found');
        }

        // All checks below only read the order: a rejected notification never changes it.
        // The exception is turned into "HTTP 400 False - <message>" by TpayGateways::gateway_ipn().

        // The notification currency must equal the order currency; a missing / empty tr_currency means PLN.
        if (!PaymentVerifier::currencyMatches($this->fieldValue($notification, 'tr_currency'), $order->get_currency())) {
            $this->logRejection($order, $notification, 'currency_mismatch');

            throw new TpayException('Order currency mismatch');
        }

        // tr_amount is the transaction amount (the amount the order was registered with in Tpay).
        if (!PaymentVerifier::amountsEqual($order->get_total(), $this->fieldValue($notification, 'tr_amount'))) {
            $this->logRejection($order, $notification, 'tr_amount_mismatch');

            throw new TpayException('Order amount mismatch');
        }

        if (1 === $notification->test_mode->getValue()) {
            $order->add_order_note(
                'Odebrano potwierdzenie płatności Tpay w trybie testowym - środki nie zostały pobrane od klienta'
            );
            $this->gateway_helper->tpay_logger(
                'Odebrano powiadomienie trybu testowego dla zamówienia: '.$order->get_id().', transakcja: '.$order->get_transaction_id()
            );

            // TpayGateways::gateway_ipn() answers "200 TRUE"
            return;
        }

        if ('TRUE' === $status) {
            // Paid only when tr_error = 'none' and tr_paid equals the order total (integer grosze).
            $result = $this->paymentVerifier->verify(
                $this->fieldValue($notification, 'tr_error'),
                $this->fieldValue($notification, 'tr_paid'),
                $order->get_total()
            );

            if (PaymentVerifier::RESULT_PAID !== $result) {
                $this->logRejection($order, $notification, $result);

                throw new TpayException('Payment not accepted: '.$result);
            }
        } elseif ('CHARGEBACK' !== $status) {
            $this->logRejection($order, $notification, 'unknown_status');

            throw new TpayException('Unknown notification status: '.$status);
        }

        // One notification per order at a time; the order is read again under the lock.
        $orderId = (int) $order->get_id();

        if (!$this->orderLock->acquire(self::LOCK_SCOPE, $orderId, self::LOCK_TIMEOUT)) {
            $this->logRejection($order, $notification, 'locked');

            throw new TpayException('Notification for this order is already being processed');
        }

        try {
            $order = $this->orderRepository->reload($order);

            if (!$order) {
                throw new TpayException('Order not found');
            }

            if ('TRUE' === $status) {
                if (self::isSettled($order)) {
                    $this->ignoreSettledOrder($order, $notification);

                    return;
                }

                $this->completeOrder($order, $notification);

                return;
            }

            // CHARGEBACK: only of the transaction that paid the order (not of a second, duplicate payment)
            if (!self::isPayingTransaction($order, $crc)) {
                $this->ignoreChargeback($order, $notification);

                return;
            }

            if (!$order->has_status('refunded')) {
                $order->update_status('refunded');
            }
        } finally {
            $this->orderLock->release(self::LOCK_SCOPE, $orderId);
        }
    }

    /**
     * Completes a not yet paid order. Never called for paid / refunded orders (see isSettled()).
     * The "200 TRUE" response is sent by TpayGateways::gateway_ipn().
     */
    public function completeOrder(WC_Order $order, BasicPayment $notification): void
    {
        $crc = (string) $notification->tr_crc->getValue();

        // payment_complete() does nothing (and still returns true) for other statuses: check them first
        $validStatuses = apply_filters(
            'woocommerce_valid_order_statuses_for_payment_complete',
            ['on-hold', 'pending', 'failed', 'cancelled'],
            $order
        );

        if (!$order->has_status($validStatuses)) {
            $this->logRejection($order, $notification, 'status_not_payable');

            throw new TpayException('Order cannot be completed in its current status');
        }

        $transactionId = $this->restorePaidTransaction($order, $crc);

        // false only when the order could not be saved
        if (!$order->payment_complete($transactionId)) {
            $this->logRejection($order, $notification, 'payment_complete_failed');

            throw new TpayException('Order could not be completed');
        }

        $order->update_meta_data(self::PAID_TR_ID_META, (string) $this->fieldValue($notification, 'tr_id'));
        $order->update_meta_data(self::PAID_CRC_META, $crc);
        $order->update_status(
            $this->getOrderStatus($order),
            sprintf(
                '%s : %s. ',
                __('CRC number in Tpay', 'tpay'),
                $crc
            )
        );

        $this->gateway_helper->tpay_logger(
            'Odebrano powiadomienie dla zamówienia: '.$order->get_id().', transakcja: '.$order->get_transaction_id()
        );

        $cardToken = $notification->card_token->getValue();
        if (null !== $cardToken) {
            $this->gateway_helper->tpay_logger(
                'Powiadomienie do: '.$order->get_transaction_id().' zawiera stokenizowaną kartę.'
            );
            $this->saveUserCard($crc, $cardToken);
        }
    }

    /** Paid now or in the past (date_paid is kept after refunds / cancellations) or refunded. */
    public static function isSettled(WC_Order $order): bool
    {
        return $order->is_paid() || null !== $order->get_date_paid() || $order->has_status('refunded');
    }

    /**
     * True when the notification CRC belongs to the transaction that paid the order. Orders paid before the paid CRC
     * was recorded: the current CRC of the order.
     */
    public static function isPayingTransaction(WC_Order $order, string $crc): bool
    {
        $paidCrc = (string) $order->get_meta(self::PAID_CRC_META);

        if ('' === $paidCrc) {
            $paidCrc = (string) $order->get_meta('crc') ?: (string) $order->get_meta('_crc');
        }

        return '' !== $crc && $crc === $paidCrc;
    }

    public function saveUserCard(string $crc, string $token)
    {
        if ($order = $this->orderRepository->orderByCrc($crc)) {
            $this->gateway_helper->tpay_logger('Zapisanie tokenu karty');
            $this->card_helper->update_card_token(
                $order->get_customer_id(),
                $crc,
                $token,
                $order->get_id()
            );
        }
    }

    /** Idempotent answer for an already settled order: no status change, one warning note per tr_id. */
    private function ignoreSettledOrder(WC_Order $order, BasicPayment $notification): void
    {
        $trId = (string) $this->fieldValue($notification, 'tr_id');

        $this->gateway_helper->tpay_logger(sprintf(
            'Powiadomienie TRUE dla już rozliczonego zamówienia %s (status %s, tr_id=%s) - zamówienie NIE zostało zmienione.',
            $order->get_id(),
            $order->get_status(),
            var_export($trId, true)
        ));

        if ($trId === (string) $order->get_meta(self::PAID_TR_ID_META) || $trId === (string) $order->get_meta(self::IGNORED_TR_ID_META)) {
            return;
        }

        $order->update_meta_data(self::IGNORED_TR_ID_META, $trId);
        $order->add_order_note(sprintf(
            // translators: 1: Tpay transaction title, 2: order status
            __('Tpay: payment confirmation %1$s received for an order that is already paid or refunded (status: %2$s). The order status was not changed - please verify the payment manually.', 'tpay'),
            $trId,
            $order->get_status()
        ));
        $order->save();
    }

    /**
     * Notification of an earlier transaction of the order (BLIK level 0 replaced by a bank transfer, see
     * Tpay::payByTransfer()): the order is completed with the transaction id and payment method of that transaction.
     *
     * @return string transaction id for payment_complete()
     */
    private function restorePaidTransaction(WC_Order $order, string $crc): string
    {
        $previous = $order->get_meta(OrderRepository::PREVIOUS_TRANSACTIONS_META);

        if ($crc === (string) $order->get_meta('crc') || !is_array($previous) || !isset($previous[$crc]) || !is_array($previous[$crc])) {
            return (string) $order->get_transaction_id();
        }

        $paid = $previous[$crc];

        if (!empty($paid['payment_method']) && is_string($paid['payment_method'])) {
            $order->set_payment_method($paid['payment_method']);
            $order->set_payment_method_title((string) ($paid['payment_method_title'] ?? ''));
        }

        $this->gateway_helper->tpay_logger(sprintf(
            'Powiadomienie dla wcześniejszej transakcji zamówienia %s (crc %s): zamówienie opłacone transakcją %s.',
            $order->get_id(),
            $crc,
            var_export($paid['transaction_id'] ?? null, true)
        ));

        return isset($paid['transaction_id']) && is_scalar($paid['transaction_id']) && '' !== (string) $paid['transaction_id']
            ? (string) $paid['transaction_id']
            : (string) $order->get_transaction_id();
    }

    /** CHARGEBACK of a transaction that did not pay the order: no status change, one note per tr_id. */
    private function ignoreChargeback(WC_Order $order, BasicPayment $notification): void
    {
        $trId = (string) $this->fieldValue($notification, 'tr_id');

        $this->gateway_helper->tpay_logger(sprintf(
            'Powiadomienie CHARGEBACK transakcji, która nie opłaciła zamówienia %s (tr_id=%s) - status NIE został zmieniony.',
            $order->get_id(),
            var_export($trId, true)
        ));

        if ($trId === (string) $order->get_meta(self::IGNORED_CHARGEBACK_TR_ID_META)) {
            return;
        }

        $order->update_meta_data(self::IGNORED_CHARGEBACK_TR_ID_META, $trId);
        $order->add_order_note(sprintf(
            // translators: %s: Tpay transaction title
            __('Tpay: refund (chargeback) %s received for a transaction that did not pay this order (e.g. a duplicate payment). The order status was not changed.', 'tpay'),
            $trId
        ));
        $order->save();
    }

    private function getOrderStatus(WC_Order $order): string
    {
        $checkedStatus = 'global_default_virtual_product_on_hold_status';

        if ($order->needs_processing()) {
            $checkedStatus = 'global_default_on_hold_status';
        }

        $configured = tpayOption($checkedStatus);

        return is_string($configured) && '' !== trim($configured) ? trim($configured) : 'processing';
    }

    /** Logs a rejected notification (no secrets: md5sum, card token etc. are not logged). */
    private function logRejection(WC_Order $order, BasicPayment $notification, string $reason): void
    {
        $this->gateway_helper->tpay_logger(
            sprintf(
                'Odrzucono powiadomienie Tpay (%s), zamówienie NIE zostało zmienione: order=%s, kwota=%s %s, tr_status=%s, tr_amount=%s, tr_paid=%s, tr_error=%s, tr_currency=%s, tr_id=%s',
                $reason,
                $order->get_id(),
                $order->get_total(),
                $order->get_currency(),
                var_export($this->fieldValue($notification, 'tr_status'), true),
                var_export($this->fieldValue($notification, 'tr_amount'), true),
                var_export($this->fieldValue($notification, 'tr_paid'), true),
                var_export($this->fieldValue($notification, 'tr_error'), true),
                var_export($this->fieldValue($notification, 'tr_currency'), true),
                var_export($this->fieldValue($notification, 'tr_id'), true)
            )
        );
    }

    private function fieldValue(BasicPayment $notification, string $field)
    {
        if (!isset($notification->{$field}) || !is_object($notification->{$field})) {
            return;
        }

        return $notification->{$field}->getValue();
    }
}
