<?php

namespace Tpay\Ipn;

defined('ABSPATH') || exit();

/**
 * Decides whether a Tpay BasicPayment notification may mark the order as paid.
 *
 * The amount must equal the order total (integer grosze), tr_error must be 'none', the currency PLN.
 */
class PaymentVerifier
{
    public const RESULT_PAID = 'paid';
    public const RESULT_AMOUNT_MISMATCH = 'amount_mismatch';
    public const RESULT_TR_ERROR = 'tr_error';
    public const RESULT_INVALID = 'invalid';
    public const TR_ERROR_NONE = 'none';

    /** Currency of every Tpay transaction created by the plugin (no currency is sent, the gateways require PLN). */
    public const TRANSACTION_CURRENCY = 'PLN';

    /**
     * @param mixed $trError   value of tr_error from the notification
     * @param mixed $trPaid    value of tr_paid (amount actually paid) from the notification
     * @param mixed $amountDue amount due for the order (the amount the plugin sent to Tpay, WC_Order::get_total())
     */
    public function verify($trError, $trPaid, $amountDue): string
    {
        if (self::TR_ERROR_NONE !== $trError) {
            return self::RESULT_TR_ERROR;
        }

        $paid = self::toMinorUnits($trPaid, false);
        $due = self::toMinorUnits($amountDue, true);

        if (null === $paid || null === $due || $due <= 0) {
            return self::RESULT_INVALID;
        }

        if (!self::amountsEqual($trPaid, $amountDue)) {
            return self::RESULT_AMOUNT_MISMATCH;
        }

        return self::RESULT_PAID;
    }

    /** The notification currency must equal the order currency (PLN); a missing or empty tr_currency means PLN. */
    public static function currencyMatches($trCurrency, $orderCurrency): bool
    {
        if (null === $trCurrency) {
            $trCurrency = self::TRANSACTION_CURRENCY;
        }

        if (!is_string($trCurrency) || !is_string($orderCurrency)) {
            return false;
        }

        $trCurrency = strtoupper(trim($trCurrency));
        $orderCurrency = strtoupper(trim($orderCurrency));

        if ('' === $trCurrency) {
            $trCurrency = self::TRANSACTION_CURRENCY;
        }

        return $trCurrency === $orderCurrency
            && self::TRANSACTION_CURRENCY === $orderCurrency;
    }

    /**
     * Exact comparison of two amounts (e.g. tr_paid / tr_amount vs order total). A value with a non-zero
     * fraction below one grosz is never considered equal.
     */
    public static function amountsEqual($a, $b): bool
    {
        $aFloor = self::toMinorUnits($a, false);
        $bFloor = self::toMinorUnits($b, false);

        return null !== $aFloor
            && null !== $bFloor
            && $aFloor === self::toMinorUnits($a, true)
            && $bFloor === self::toMinorUnits($b, true)
            && $aFloor === $bFloor;
    }

    /**
     * Converts a non-negative decimal amount (int, float or numeric string, '.' as decimal separator)
     * to integer minor units (1/100). Returns null for anything that is not a plain non-negative amount.
     *
     * Floats (the SDK casts tr_paid / tr_amount to float) are first rendered with 6 decimals, which removes
     * binary representation noise (e.g. 0.29 => "0.290000") without ever adding a whole grosz.
     *
     * @param bool $roundUp true: any non-zero fraction below 1/100 rounds up; false: it is truncated
     */
    public static function toMinorUnits($value, bool $roundUp): ?int
    {
        if (is_int($value)) {
            $string = (string) $value;
        } elseif (is_float($value)) {
            if (is_nan($value) || is_infinite($value)) {
                return null;
            }
            $string = sprintf('%.6F', $value);
        } elseif (is_string($value)) {
            $string = trim($value);
        } else {
            return null;
        }

        // Max 13 integer digits keeps the result well within a 64-bit integer.
        if (1 !== preg_match('/^(\d{1,13})(?:\.(\d+))?$/', $string, $matches)) {
            return null;
        }

        $fraction = isset($matches[2]) ? $matches[2] : '';
        $minor = ((int) $matches[1]) * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        $rest = (string) substr($fraction, 2);
        if ($roundUp && '' !== trim($rest, '0')) {
            $minor++;
        }

        return $minor;
    }
}
