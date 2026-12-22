<?php

namespace Tpay\Api;

defined('ABSPATH') || exit();

use Throwable;
use Tpay\Helpers\ApiConnection;
use Tpay\Helpers\Cache;
use Tpay\Helpers\GatewayHelper;
use Tpay\OpenApi\Api\TpayApi;

class Client
{
    /** @var null|string */
    protected $apiKey;

    /** @var null|string */
    protected $apiKeyPassword;

    /** @var null|string */
    protected $securityCode;

    /** @var GatewayHelper */
    protected $gatewayHelper;

    /** @var Cache */
    protected $cache;

    /** @var null|array<string, mixed> */
    protected $customConfig;

    /**
     * @param null|array<string, mixed> $customConfig Optional per-gateway credentials (`use_global = 'no'`)
     * @param null|Cache                $cache        Optional scoped cache instance
     */
    public function __construct(?array $customConfig = null, ?Cache $cache = null)
    {
        $this->gatewayHelper = new GatewayHelper();
        $this->customConfig = $customConfig;
        $this->cache = $cache ?: new Cache();
    }

    public function getScopeId(): string
    {
        if (is_array($this->customConfig)) {
            $apiKey = (string) ($this->customConfig['api_key'] ?? '');
            $isProd = isset($this->customConfig['is_prod'])
                ? (bool) $this->customConfig['is_prod']
                : ('sandbox' != tpayOption('global_tpay_environment'));

            return substr(hash('sha256', $apiKey.'|'.($isProd ? 'prod' : 'sandbox')), 0, 16);
        }

        return 'global';
    }

    /** @return false|TpayApi false when the Tpay API is unavailable (missing or wrong credentials) */
    public function connect()
    {
        if (is_array($this->customConfig)) {
            $this->apiKey = (string) ($this->customConfig['api_key'] ?? '');
            $this->apiKeyPassword = (string) ($this->customConfig['api_key_password'] ?? '');
            $this->securityCode = (string) ($this->customConfig['security_code'] ?? '');
            $isProd = isset($this->customConfig['is_prod'])
                ? (bool) $this->customConfig['is_prod']
                : ('sandbox' != tpayOption('global_tpay_environment'));
        } else {
            $this->apiKey = tpayOption('global_api_key');
            $this->apiKeyPassword = tpayOption('global_api_key_password');
            $this->securityCode = tpayOption('global_security_code');
            $isProd = 'sandbox' != tpayOption('global_tpay_environment');
        }

        try {
            return ApiConnection::connect($this->cache, $this->apiKey, $this->apiKeyPassword, $isProd, buildInfo());
        } catch (Throwable $exception) {
            $this->gatewayHelper->tpay_logger('Bramka Tpay nie została uruchomiona - brak danych lub dane niepoprawne');
            if (is_admin() && function_exists('add_settings_error') && false !== strpos($exception->getMessage(), 'Authorization error')) {
                add_settings_error(
                    'general',
                    'settings_updated',
                    'Tpay: Authorization error, wrong credentials.'
                );
            }

            return false;
        }
    }
}
