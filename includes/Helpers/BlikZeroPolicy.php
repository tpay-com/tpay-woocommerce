<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

use WC_Order;

/**
 * Rules of the BLIK level 0 "thank you" page (status polling, attempt limit). Pure logic, no I/O.
 */
class BlikZeroPolicy
{
    /** BLIK codes the payer may enter on the thank you page after the one from the checkout. */
    public const MAX_REPAY_ATTEMPTS = 3;

    /** A status read from the Tpay API is reused for this many seconds (per order). */
    public const STATUS_CACHE_TTL = 2;

    /** The Tpay API is queried only this long after the last BLIK code was sent. */
    public const STATUS_WINDOW = 300;

    public const META_REPAY_COUNT = '_tpay_blik0_repay_count';
    public const META_LAST_PAY_AT = '_tpay_blik0_last_pay_at';
    public const META_LAST_PAY_FAILED = '_tpay_blik0_last_pay_failed';
    public const STATUS_CORRECT = 'correct';
    public const STATUS_PENDING = 'pending';
    public const STATUS_ERROR = 'error';

    /** Order still waiting for a BLIK level 0 payment made on the thank you page. */
    public static function isAwaitingBlikZero(WC_Order $order): bool
    {
        return self::isUnpaid($order)
            && TPAYBLIK_ID === $order->get_payment_method()
            && 'active' === $order->get_meta('blik0');
    }

    public static function isUnpaid(WC_Order $order): bool
    {
        return $order->needs_payment() && !$order->is_paid() && null === $order->get_date_paid();
    }

    /** Status without calling the API, or null when the API has to be asked. */
    public static function statusWithoutApi(WC_Order $order, int $now): ?string
    {
        if ($order->is_paid() || null !== $order->get_date_paid()) {
            return self::STATUS_CORRECT;
        }

        if (!self::isAwaitingBlikZero($order)) {
            return self::STATUS_ERROR;
        }

        if ('yes' === $order->get_meta(self::META_LAST_PAY_FAILED)) {
            return self::STATUS_ERROR;
        }

        $lastPayAt = (int) $order->get_meta(self::META_LAST_PAY_AT);

        if ($lastPayAt <= 0 || $now - $lastPayAt > self::STATUS_WINDOW) {
            return self::STATUS_ERROR;
        }

        return null;
    }

    /**
     * Maps the Tpay transaction (GET /transactions/{id}) to the page status.
     * Every BLIK code sent so far (checkout + repay attempts) is one payment attempt; when each of them has
     * failed the payer must enter a new code (or choose the bank transfer).
     */
    public static function statusFromTransaction(array $transaction, int $repayCount): string
    {
        $status = $transaction['status'] ?? null;

        if (self::STATUS_CORRECT === $status) {
            return self::STATUS_CORRECT;
        }

        if (!in_array($status, [self::STATUS_PENDING, 'paid'], true)) {
            return self::STATUS_ERROR;
        }

        $errors = 0;
        $attempts = $transaction['payments']['attempts'] ?? [];

        foreach (is_array($attempts) ? $attempts : [] as $attempt) {
            if (is_array($attempt) && '' !== (string) ($attempt['paymentErrorCode'] ?? '')) {
                $errors++;
            }
        }

        return $errors >= 1 + max(0, $repayCount) ? self::STATUS_ERROR : self::STATUS_PENDING;
    }

    public static function repayAttemptsLeft(WC_Order $order): int
    {
        return max(0, self::MAX_REPAY_ATTEMPTS - (int) $order->get_meta(self::META_REPAY_COUNT));
    }

    /**
     * The BLIK order may be switched to a new bank transfer transaction only while it is still unpaid,
     * was placed with Tpay BLIK level 0 and the Tpay transfer gateway is enabled.
     */
    public static function canPayByTransfer(WC_Order $order, bool $transferGatewayEnabled): bool
    {
        return $transferGatewayEnabled && self::isAwaitingBlikZero($order);
    }
}
