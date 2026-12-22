<?php

namespace Tpay\Helpers;

use Tpay\TpayGateways;

defined('ABSPATH') || exit();

/**
 * Settings of the Tpay gateways and the global Tpay settings on every write path (`pre_update_option`): an empty or
 * masked (`********`) secret means "no change"; the Merchant ID and the RSA key are validated as on the settings form.
 */
class GatewaySettingsGuard
{
    public const GATEWAY_IDS = ['tpaypbl', 'tpayblik', 'tpaycc', 'tpaysf', 'pekaoinstallments'];
    public const RSA_FIELD = 'sf_rsa';

    /** Global Tpay settings (TpaySettings), its fields are prefixed with `global_`. */
    public const GLOBAL_OPTION = 'tpay_settings_option_name';

    public const GLOBAL_PREFIX = 'global_';

    /**
     * Option name as the database compares it: `wp_options.option_name` uses a case-insensitive collation that
     * ignores trailing spaces, so `TPAY_SETTINGS_OPTION_NAME ` reads and writes the same row.
     */
    public static function normalizeOptionName($option): string
    {
        return is_string($option) ? strtolower(rtrim($option, ' ')) : '';
    }

    /** True for the settings option of a Tpay gateway, including the generic ones (`tpaygeneric-<channel id>`). */
    public static function isTpayGatewayOption($option): bool
    {
        if (1 !== preg_match('/^woocommerce_(.+)_settings$/', self::normalizeOptionName($option), $matches)) {
            return false;
        }

        return in_array($matches[1], self::GATEWAY_IDS, true) || 1 === preg_match('/^tpaygeneric-\d+$/', $matches[1]);
    }

    public static function isGlobalOption($option): bool
    {
        return self::GLOBAL_OPTION === self::normalizeOptionName($option);
    }

    /**
     * Keys of the secrets stored in the given option (none for options of other plugins).
     *
     * @return string[]
     */
    public static function secretFieldsOfOption($option): array
    {
        if (self::isGlobalOption($option)) {
            return array_map(static function ($field) {
                return self::GLOBAL_PREFIX.$field;
            }, TpayGateways::SECRET_FIELDS);
        }

        return self::isTpayGatewayOption($option) ? TpayGateways::SECRET_FIELDS : [];
    }

    /**
     * Callback of the `pre_update_option` filter.
     *
     * @param mixed  $value    new value
     * @param string $option   option name
     * @param mixed  $oldValue value stored in the database
     */
    public static function filterOptionUpdate($value, $option, $oldValue)
    {
        if (!is_array($value)) {
            return $value;
        }

        if (self::isGlobalOption($option)) {
            return self::protectGlobal($value, is_array($oldValue) ? $oldValue : []);
        }

        if (!self::isTpayGatewayOption($option)) {
            return $value;
        }

        return self::protect($value, is_array($oldValue) ? $oldValue : []);
    }

    /** Global settings: same rules for `global_security_code`, `global_api_key_password` and `global_merchant_id`. */
    public static function protectGlobal(array $new, array $old): array
    {
        $new = self::protectSecrets($new, $old, self::GLOBAL_PREFIX);
        $key = self::GLOBAL_PREFIX.MerchantId::OPTION_KEY;

        if (array_key_exists($key, $new)) {
            $value = $new[$key];
            $new[$key] = MerchantId::isInvalidInput($value)
                ? MerchantId::sanitize($old[$key] ?? '')
                : MerchantId::sanitize($value);
        }

        return $new;
    }

    public static function protect(array $new, array $old): array
    {
        $new = self::protectSecrets($new, $old, '');

        if (array_key_exists(MerchantId::OPTION_KEY, $new)) {
            $value = $new[MerchantId::OPTION_KEY];
            $new[MerchantId::OPTION_KEY] = MerchantId::isInvalidInput($value)
                ? MerchantId::sanitize($old[MerchantId::OPTION_KEY] ?? '')
                : MerchantId::sanitize($value);
        }

        if (array_key_exists(self::RSA_FIELD, $new)) {
            $value = $new[self::RSA_FIELD];
            $new[self::RSA_FIELD] = RsaPublicKey::isValid($value)
                ? RsaPublicKey::sanitize($value)
                : RsaPublicKey::sanitize($old[self::RSA_FIELD] ?? '');
        }

        return $new;
    }

    private static function protectSecrets(array $new, array $old, string $prefix): array
    {
        foreach (TpayGateways::SECRET_FIELDS as $field) {
            $field = $prefix.$field;

            if (!array_key_exists($field, $new)) {
                continue;
            }

            $value = is_scalar($new[$field]) ? preg_replace('/\s+/', '', (string) $new[$field]) : '';

            if ('' === $value || TpayGateways::SECRET_MASK === $value) {
                $previous = $old[$field] ?? '';
                $new[$field] = is_scalar($previous) ? (string) $previous : '';
            } else {
                $new[$field] = $value;
            }
        }

        return $new;
    }
}
