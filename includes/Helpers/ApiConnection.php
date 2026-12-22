<?php

namespace Tpay\Helpers;

use Throwable;
use Tpay\OpenApi\Api\TpayApi;

defined('ABSPATH') || exit();

/**
 * Connections to the Tpay API, one per set of credentials (global or of a gateway with "Use global values" off).
 * The OAuth token is cached by tpay-openapi-php per set of credentials.
 */
class ApiConnection
{
    /** Remembered authorization failure (per set of credentials), so a wrong configuration does not hit the API on every request. */
    public const AUTH_FAILED_KEY = 'tpay_auth_failed_';

    public const AUTH_FAILED_TTL = 60;

    /** Transient of the token cache of plugin versions up to 1.16.x (one entry for all credentials, suffixed with the environment). */
    public const LEGACY_TOKEN_KEY = 'tpay_token';

    public const LEGACY_TOKEN_REMOVED_OPTION = 'tpay_token_transient_removed';

    /** @var array<string, false|TpayApi> connections of the current request */
    private static $connections = [];

    /**
     * @param string      $clientId
     * @param string      $clientSecret
     * @param null|string $clientName
     *
     * @throws Throwable when the authorization fails now; the failure is remembered for AUTH_FAILED_TTL seconds
     *
     * @return false|TpayApi false when the authorization of the same credentials failed within the last AUTH_FAILED_TTL seconds
     */
    public static function connect(Cache $cache, $clientId, $clientSecret, bool $productionMode, $clientName = null)
    {
        $id = hash('sha256', json_encode([(string) $clientId, (string) $clientSecret, $productionMode]));

        if (array_key_exists($id, self::$connections)) {
            return self::$connections[$id];
        }

        $failedKey = self::AUTH_FAILED_KEY.substr($id, 0, 32);

        if (null !== $cache->get($failedKey)) {
            return self::$connections[$id] = false;
        }

        try {
            $api = SdkFactory::api($cache, $clientId, $clientSecret, $productionMode, $clientName);
            // the token comes from the cache of the SDK; a new one is requested (and cached by the SDK) only when there is none
            $api->authorization();
        } catch (Throwable $exception) {
            self::$connections[$id] = false;
            $cache->set($failedKey, 1, self::AUTH_FAILED_TTL);

            throw $exception;
        }

        return self::$connections[$id] = $api;
    }

    /** Forgets the connections of the current request (the token stays in the SDK cache). */
    public static function reset(): void
    {
        self::$connections = [];
    }

    /** Callback of `admin_init`: one-time removal of the token cache of older plugin versions. */
    public static function remove_legacy_token_cache(): void
    {
        if ((function_exists('wp_doing_ajax') && wp_doing_ajax()) || !current_user_can('manage_woocommerce')) {
            return;
        }

        if ('yes' === get_option(self::LEGACY_TOKEN_REMOVED_OPTION)) {
            return;
        }

        $environments = array_unique(['', 'prod', 'sandbox', (string) tpayOption('global_tpay_environment')]);

        foreach ($environments as $environment) {
            delete_transient(self::LEGACY_TOKEN_KEY.':'.$environment);
        }

        update_option(self::LEGACY_TOKEN_REMOVED_OPTION, 'yes', true);
    }
}
