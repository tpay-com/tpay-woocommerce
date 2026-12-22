<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Helpers\RsaPublicKey;

/**
 * Card form RSA key validation.
 */
class RsaPublicKeyTest extends TestCase
{
    private const PANEL_KEY = 'LS0tLS1CRUdJTiBQVUJMSUMgS0VZLS0tLS0NCk1JR2ZNQTBHQ1NxR1NJYjNEUUVCQVFVQUE0R05BRENCaVFLQmdRQzFabkRwRGRqT1plR1NZNTNZQVhJazhlVjINCiswS2JvVzRBKzRsazZCWnEvNVp5VlRNTVAwS29zaGxBRy81U1NlOGRBTThMOWowLzY0b2M2QkNXWTRmY0I2WjINCnlOTlgvbEJDVTJ0TlZQQnF5bG5DNS96M2xjd2sxZFBoQU1QdENvQU0ydUFOZmpkcGhFdHdYQ0JadjA1TnZCaFkNCjBSTmFaYXQxNm96ZXJCYXF1d0lEQVFBQg0KLS0tLS1FTkQgUFVCTElDIEtFWS0tLS0t';
    private const BODY = "MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC1ZnDpDdjOZeGSY53YAXIk8eV2\n"
        ."+0KboW4A+4lk6BZq/5ZyVTMMP0KoshlAG/5SSe8dAM8L9j0/64oc6BCWY4fcB6Z2\n"
        ."yNNX/lBCU2tNVPBqylnC5/z3lcwk1dPhAMPtCoAM2uANfjdphEtwXCBZv05NvBhY\n"
        ."0RNaZat16ozerBaquwIDAQAB\n";

    /** @dataProvider validProvider */
    public function testValid(string $value)
    {
        $this->assertTrue(RsaPublicKey::isValid($value));
        $this->assertSame(trim($value), RsaPublicKey::sanitize($value));
    }

    public static function validProvider(): array
    {
        return [
            'empty' => [''],
            'base64' => ['LS0tLS1CRUdJTiBQVUJMSUMgS0VZLS0tLS0KTUlJQklqQU5CZ2txaGtpRzl3MEJBUUVGQUFPQ0FROEFNSUlCQ2dLQ0FRRUE9'],
        ];
    }

    /** Base64 split into lines: stored without the whitespace. */
    public function testBase64WithNewlinesIsJoined()
    {
        $this->assertTrue(RsaPublicKey::isValid("TUlJQklq\r\nQU5CZ2tx\n"));
        $this->assertSame('TUlJQklqQU5CZ2tx', RsaPublicKey::sanitize("TUlJQklq\r\nQU5CZ2tx\n"));
    }

    /** Key from the Merchant Panel (sandbox): Base64 of the PEM key, kept as is. */
    public function testMerchantPanelKeyIsKept()
    {
        $this->assertSame(self::PANEL_KEY, RsaPublicKey::sanitize(self::PANEL_KEY));
        $this->assertSame(self::PANEL_KEY, RsaPublicKey::sanitize('  '.self::PANEL_KEY."\n"));
    }

    /**
     * B2: a PEM key pasted with its BEGIN / END lines (or as bare Base64 DER) is stored as Base64 of the PEM key,
     * so atob() in the card form gives the PEM key again.
     *
     * @dataProvider pemProvider
     */
    public function testPemKeyIsConvertedToBase64(string $value)
    {
        $this->assertTrue(RsaPublicKey::isValid($value));
        $stored = RsaPublicKey::sanitize($value);

        $this->assertSame(1, preg_match('#^[A-Za-z0-9+/=]+$#', $stored), 'atob() accepts only Base64');
        $this->assertSame(self::pem(), base64_decode($stored, true));
        $this->assertSame($stored, RsaPublicKey::sanitize($stored), 'sanitize() is idempotent');
    }

    public static function pemProvider(): array
    {
        $body = str_replace("\n", '', self::BODY);

        return [
            'pem' => [self::pem()],
            'pem with CRLF and indentation' => ['  '.str_replace("\n", "\r\n", self::pem())."\r\n"],
            'pem in one line' => ['-----BEGIN PUBLIC KEY-----'.$body.'-----END PUBLIC KEY-----'],
            'bare Base64 DER' => [$body],
        ];
    }

    /** @dataProvider invalidProvider */
    public function testInvalid($value)
    {
        $this->assertFalse(RsaPublicKey::isValid($value));
        $this->assertSame('', RsaPublicKey::sanitize($value));
    }

    public static function invalidProvider(): array
    {
        return [
            'attribute injection' => ['QUJD" onmouseover="alert(document.domain)" x="'],
            'single quote' => ["QUJD' onfocus='x"],
            'tag' => ['QUJD><script>alert(1)</script>'],
            'ampersand entity' => ['QUJD&quot;'],
            'too long' => [str_repeat('A', RsaPublicKey::MAX_LENGTH + 1)],
            'pem with a broken body' => ["-----BEGIN PUBLIC KEY-----\nQUJD-RA==\n-----END PUBLIC KEY-----"],
            'pem of another type' => ["-----BEGIN CERTIFICATE-----\nMIIBIjANBgkq\n-----END CERTIFICATE-----"],
            'pem without the end line' => ["-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkq"],
            'base64 of binary that is not a key' => [base64_encode("\x01\x02\x03\x04")],
            'array' => [['QUJD']],
            'null' => [null],
        ];
    }

    public function testTemplateEscapesThePublicKey()
    {
        $template = (string) file_get_contents(__DIR__.'/../../views/html/sf.php');

        $this->assertSame(1, preg_match('/data-pubkey="<\?php echo esc_attr\(\$sf_rsa\) \?>"/', $template));
        $this->assertSame(0, preg_match('/echo \$sf_rsa/', $template));
    }

    private static function pem(): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".self::BODY.'-----END PUBLIC KEY-----';
    }
}
