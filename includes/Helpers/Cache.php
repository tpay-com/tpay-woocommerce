<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

class Cache extends \Tpay\OpenApi\Utilities\Cache
{
    /** @var null|string */
    private $scopeSuffix;

    public function __construct(?string $scopeSuffix = null)
    {
        $this->scopeSuffix = null !== $scopeSuffix && '' !== trim($scopeSuffix) ? trim($scopeSuffix) : null;
    }

    /** A missing entry is null (as in the SDK Cache contract), not the `false` of get_transient(). */
    public function get($key)
    {
        $value = get_transient($this->resolveKey((string) $key));

        return false === $value ? null : $value;
    }

    public function set($key, $value, $ttl = 3600)
    {
        set_transient($this->resolveKey((string) $key), $value, $ttl);
    }

    public function delete($key)
    {
        delete_transient($this->resolveKey((string) $key));
    }

    /**
     * Clears Tpay configuration, channels, bank groups, and OAuth token caches without erasing JWS certificate
     * verification/rate-limiter state (`cert_*`, `trusted_*`, `cert_known_*`, `jws_dl_fail_*`).
     */
    public function erase(): void
    {
        delete_transient('tpay_generic_gateways');
        foreach (['prod', 'sandbox', ''] as $env) {
            $suffix = ':'.$env;
            delete_transient('tpay_channels'.$suffix);
            delete_transient('tpay_getBanksList-all'.$suffix);
            delete_transient('tpay_getBanksList-online'.$suffix);
        }

        global $wpdb;
        if (isset($wpdb) && is_object($wpdb) && isset($wpdb->options) && method_exists($wpdb, 'get_col')) {
            $transients = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '_transient_%' AND option_name LIKE '%tpay%'");
            if (is_array($transients)) {
                foreach ($transients as $transient) {
                    $transientKey = str_replace(['_transient_timeout_', '_transient_'], '', (string) $transient);
                    if ('' !== $transientKey && !self::isProtectedSecurityCacheKey($transientKey)) {
                        delete_transient($transientKey);
                    }
                }
            }
        }
    }

    private function resolveKey(string $key): string
    {
        $env = (string) (tpayOption('global_tpay_environment') ?: 'prod');
        if (null !== $this->scopeSuffix) {
            return $key.':'.$env.':'.$this->scopeSuffix;
        }

        return $key.':'.$env;
    }

    private static function isProtectedSecurityCacheKey(string $key): bool
    {
        return 1 === preg_match('/^(?:cert_|trusted_|jws_dl_fail_)/', $key);
    }
}
