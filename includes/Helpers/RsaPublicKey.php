<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

/**
 * Card form RSA public key. The card form decodes the stored value with atob() and passes the result to JSEncrypt,
 * so the value is stored as Base64 of the key, as given by the Merchant Panel. A pasted PEM key (with the
 * BEGIN / END lines) or a bare Base64 DER key is converted to that form.
 */
class RsaPublicKey
{
    public const MAX_LENGTH = 8192;
    private const PEM_PATTERN = '#^-----BEGIN ((?:RSA )?PUBLIC KEY)-----([A-Za-z0-9+/=\s]+)-----END \1-----$#';

    public static function isValid($value): bool
    {
        return null !== self::normalize($value);
    }

    public static function sanitize($value): string
    {
        return self::normalize($value) ?? '';
    }

    /** Value to store ('' for an empty value), null when the value is not a public key in a supported form. */
    private static function normalize($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ('' === $value) {
            return '';
        }

        if (strlen($value) > self::MAX_LENGTH) {
            return null;
        }

        // PEM pasted as is: atob() would fail on "-" and spaces
        if (1 === preg_match(self::PEM_PATTERN, $value, $matches)) {
            $body = (string) preg_replace('/\s+/', '', $matches[2]);

            return self::isDer($body) ? self::encode($matches[1], $body) : null;
        }

        if (1 !== preg_match('#^[A-Za-z0-9+/=\s]+$#', $value)) {
            return null;
        }

        $base64 = (string) preg_replace('/\s+/', '', $value);
        $decoded = base64_decode($base64, true);

        if (false === $decoded || '' === $decoded) {
            return null;
        }

        // Base64 of a PEM key (Merchant Panel) or of a Base64 DER key: atob() gives what JSEncrypt reads
        if (0 === strpos(ltrim($decoded), '-----BEGIN ') || 1 === preg_match('#^[A-Za-z0-9+/=\s]+$#', $decoded)) {
            return $base64;
        }

        // bare Base64 DER key (PEM without the BEGIN / END lines)
        if (self::isDer($base64)) {
            return self::encode('PUBLIC KEY', $base64);
        }

        return null;
    }

    /** Base64 text of an ASN.1 DER structure (a SEQUENCE, as every public key). */
    private static function isDer(string $base64): bool
    {
        $der = base64_decode($base64, true);

        return false !== $der && strlen($der) > 2 && "\x30" === $der[0];
    }

    private static function encode(string $label, string $body): string
    {
        return base64_encode("-----BEGIN {$label}-----\n".chunk_split($body, 64, "\n")."-----END {$label}-----");
    }
}
