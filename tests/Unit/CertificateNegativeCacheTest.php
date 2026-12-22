<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Helpers\Cache;
use Tpay\OpenApi\Utilities\CacheCertificateProvider;
use Tpay\OpenApi\Utilities\TpayException;

require_once __DIR__.'/../Stubs/transients.php';

/**
 * Failed certificate downloads are cached by tpay-openapi-php; the plugin cache reports a missing entry as null.
 */
class CertificateNegativeCacheTest extends TestCase
{
    private const ROOT_CA_URL = 'https://secure.tpay.com/x509/tpay-jws-root.pem';
    private const SIGNING_CERTIFICATE_URL = 'https://secure.tpay.com/x509/notifications-jws.pem';

    protected function tearDown(): void
    {
        unset($GLOBALS['tpay_test_transients']);
    }

    public function testMissingEntryIsNull()
    {
        $cache = new Cache();

        $this->assertNull($cache->get('nothing-here'));

        $cache->set('k', 'v', 60);
        $this->assertSame('v', $cache->get('k'));

        $cache->delete('k');
        $this->assertNull($cache->get('k'));
    }

    public function testFailedDownloadIsNotRepeated()
    {
        $this->requireNegativeCache();

        // tpay-openapi-php 3.x: the second argument is the environment (true = production). The Tpay CA is downloaded
        // from the fixed Tpay address first; while that fails, the signing certificate is not requested at all.
        $provider = new CountingCertificateProvider(new Cache());
        $errors = $this->provideTwentyTimes($provider);

        $this->assertCount(20, $errors);
        $this->assertSame(
            [self::ROOT_CA_URL],
            $provider->downloads,
            'one download of the Tpay CA (never of the signing certificate), then the negative cache answers'
        );
        $this->assertSame(0, strpos($errors[0], 'Unable to download certificate'), 'the first request really tries to download');
        $this->assertSame(0, strpos($errors[1], 'Certificate download failed recently'));
    }

    public function testFailedSigningCertificateDownloadIsNotRepeated()
    {
        $this->requireNegativeCache();
        if (!function_exists('openssl_csr_sign')) {
            $this->markTestSkipped('ext-openssl is needed to generate the test CA');
        }

        // the Tpay CA is served (by the test, nothing leaves the machine), the signing certificate is not
        $provider = new CountingCertificateProvider(new Cache(), [self::ROOT_CA_URL => self::generateCa()]);
        $errors = $this->provideTwentyTimes($provider);

        $this->assertCount(20, $errors);
        $this->assertSame(
            [self::ROOT_CA_URL, self::SIGNING_CERTIFICATE_URL],
            $provider->downloads,
            'the Tpay CA is downloaded once and cached, the signing certificate once, then the negative cache answers'
        );
        $this->assertSame(0, strpos($errors[0], 'Unable to download certificate'), 'the first request really tries to download');
        $this->assertSame(0, strpos($errors[1], 'Certificate download failed recently'));
    }

    private function requireNegativeCache()
    {
        if (!class_exists(CacheCertificateProvider::class)) {
            $this->markTestSkipped('tpay-openapi-php is not available (composer install or TPAY_SDK_SRC / TPAY_VENDOR_DIR)');
        }
    }

    /** @return array<string> messages of the rejections */
    private function provideTwentyTimes(CacheCertificateProvider $provider)
    {
        $errors = [];
        for ($i = 0; $i < 20; $i++) {
            try {
                $provider->provide(self::SIGNING_CERTIFICATE_URL, true);
            } catch (TpayException $e) {
                $errors[] = $e->getMessage();
            }
        }

        return $errors;
    }

    /** @return string PEM of a self-signed CA made for this test */
    private static function generateCa()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'Tpay plugin test CA'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        openssl_x509_export($certificate, $pem);

        return $pem;
    }
}

class CountingCertificateProvider extends CacheCertificateProvider
{
    public $downloads = [];

    /** @var array<string, string> */
    private $served;

    /** @param array<string, string> $served url => content; every other download fails */
    public function __construct(Cache $cache, array $served = [])
    {
        parent::__construct($cache);
        $this->served = $served;
    }

    protected function getFile($url)
    {
        $this->downloads[] = $url;
        if (isset($this->served[$url])) {
            return $this->served[$url];
        }

        throw new TpayException('Unable to download certificate');
    }
}
