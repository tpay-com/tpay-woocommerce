<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

use Tpay\OpenApi\Api\TpayApi;
use Tpay\OpenApi\Http\Transport;
use Tpay\OpenApi\Utilities\CacheCertificateProvider;
use Tpay\OpenApi\Utilities\TpayException;

/**
 * Builds tpay-openapi-php objects with the cURL client of the SDK. The root CA of the notification signature
 * can be overridden only by the TPAY_JWS_ROOT_CA_FILE constant (wp-config.php).
 */
class SdkFactory
{
    /** Name of the wp-config.php constant with the path of a PEM file with the trusted root CA certificate(s). */
    public const ROOT_CA_FILE_CONSTANT = 'TPAY_JWS_ROOT_CA_FILE';

    /** Same limit as for the signing certificate in the SDK. */
    public const ROOT_CA_MAX_SIZE = 65536;

    /**
     * @param string      $clientId
     * @param string      $clientSecret
     * @param bool        $productionMode
     * @param null|string $clientName
     *
     * @return TpayApi
     */
    public static function api(Cache $cache, $clientId, $clientSecret, $productionMode, $clientName = null)
    {
        return new TpayApi($cache, $clientId, $clientSecret, $productionMode, null, $clientName, self::transport());
    }

    /**
     * @throws TpayException when TPAY_JWS_ROOT_CA_FILE is defined, but cannot be used
     *
     * @return CacheCertificateProvider
     */
    public static function certificateProvider(Cache $cache)
    {
        return new CacheCertificateProvider($cache, self::rootCa(), self::transport());
    }

    /** The cURL client of the SDK with its default timeouts, whatever HTTP client the shop has. */
    public static function transport(): Transport
    {
        return Transport::curl();
    }

    /**
     * @throws TpayException fail-closed: a configured file that cannot be used never falls back to the downloaded Tpay CA
     *
     * @return null|string PEM of the trusted root CA(s) from TPAY_JWS_ROOT_CA_FILE, null = the Tpay CA downloaded from Tpay
     */
    public static function rootCa(): ?string
    {
        if (!defined(self::ROOT_CA_FILE_CONSTANT)) {
            return null;
        }

        $path = constant(self::ROOT_CA_FILE_CONSTANT);
        if (null === $path || false === $path || '' === $path) {
            return null;
        }

        return self::readRootCaFile($path);
    }

    /** @throws TpayException */
    public static function readRootCaFile($path): string
    {
        // local file only (no URL / stream wrapper)
        if (!is_string($path) || false !== strpos($path, '://') || false !== strpos($path, "\0") || !is_file($path) || !is_readable($path)) {
            throw new TpayException(self::ROOT_CA_FILE_CONSTANT.' must be the path of a readable local PEM file');
        }

        $size = filesize($path);
        $pem = false === $size || $size > self::ROOT_CA_MAX_SIZE ? false : file_get_contents($path);
        if (!is_string($pem) || 1 !== preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem)) {
            throw new TpayException(self::ROOT_CA_FILE_CONSTANT.' does not contain a PEM certificate');
        }

        return $pem;
    }
}
