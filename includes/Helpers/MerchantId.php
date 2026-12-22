<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

/**
 * Tpay Merchant ID (seller id) configured in the plugin settings; compared with the signed `id` of JWS notifications.
 */
class MerchantId
{
    public const OPTION_KEY = 'merchant_id';

    /**
     * Normalizes a configured value to a positive integer, or null when empty / invalid.
     * Accepted: positive int, or a string of digits (surrounding whitespace and leading zeros are ignored).
     */
    public static function normalize($value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (1 !== preg_match('/^\d{1,18}$/', $value)) {
            return null;
        }

        $value = ltrim($value, '0');

        if ('' === $value || strlen($value) > 18) {
            return null;
        }

        return (int) $value;
    }

    /** Value to store in the settings: the normalized id as a string, or '' when empty / invalid. */
    public static function sanitize($value): string
    {
        $normalized = self::normalize($value);

        return null === $normalized ? '' : (string) $normalized;
    }

    /** True when a non-empty value was given that is not a valid merchant id. */
    public static function isInvalidInput($value): bool
    {
        if (null === $value || (is_string($value) && '' === trim($value))) {
            return false;
        }

        return null === self::normalize($value);
    }
}
