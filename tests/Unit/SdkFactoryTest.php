<?php

namespace Tpay\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tpay\Helpers\SdkFactory;
use Tpay\OpenApi\Http\Transport;
use Tpay\OpenApi\Utilities\TpayException;

/**
 * tpay-openapi-php 3.0:
 *  - the plugin always passes the cURL client of the SDK (requests must not depend on the Guzzle of the shop),
 *  - the root CA of the notification signature can be replaced only by the wp-config.php constant TPAY_JWS_ROOT_CA_FILE.
 */
class SdkFactoryTest extends TestCase
{
    public const PEM = "-----BEGIN CERTIFICATE-----\nMIIBtestonly\n-----END CERTIFICATE-----\n";

    /** @var array<string> */
    private $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        unset($_GET['TPAY_JWS_ROOT_CA_FILE'], $_POST['TPAY_JWS_ROOT_CA_FILE'], $_REQUEST['TPAY_JWS_ROOT_CA_FILE'], $GLOBALS['tpay_test_options']);
        putenv('TPAY_JWS_ROOT_CA_FILE');
    }

    public function testSdkCurlClientIsUsedEvenWhenTheShopHasGuzzle()
    {
        $report = $this->runFactory(['guzzle']);

        // precondition: left alone, the SDK would pick the Guzzle of the shop
        $this->assertSame('GuzzleHttp\Client', $report['sdk_default_client']);

        $this->assertSame('Tpay\OpenApi\Http\CurlClient', $report['transport_client']);
        $this->assertSame('Tpay\OpenApi\Http\CurlClient', $report['api_client']);
        $this->assertSame('Tpay\OpenApi\Http\CurlClient', $report['provider_client']);
    }

    public function testDownloadedTpayCaIsUsedByDefault()
    {
        $report = $this->runFactory([]);

        $this->assertArrayHasKey('provider_root_ca', $report);
        $this->assertNull($report['provider_root_ca'], 'null = the Tpay CA downloaded from Tpay');
        $this->assertSame('Tpay\OpenApi\Http\CurlClient', $report['provider_client']);
    }

    public function testRootCaFromWpConfigConstant()
    {
        $file = $this->tempFile(self::PEM);
        $report = $this->runFactory(['root-ca='.$file]);

        $this->assertSame(self::PEM, $report['provider_root_ca']);
    }

    public function testEmptyConstantMeansDownloadedTpayCa()
    {
        $report = $this->runFactory(['root-ca=']);

        $this->assertArrayHasKey('provider_root_ca', $report);
        $this->assertNull($report['provider_root_ca']);
    }

    /** @dataProvider unusableRootCaFiles */
    public function testUnusableRootCaFileRejectsNotificationsInsteadOfFallingBack(string $kind)
    {
        $paths = [
            'missing' => sys_get_temp_dir().'/tpay-test-missing-'.uniqid().'.pem',
            'not-pem' => $this->tempFile('not a certificate'),
            'url' => 'https://secure.tpay.com/x509/tpay-jws-root.pem',
            'wrapper' => 'file://'.$this->tempFile(self::PEM),
            'directory' => sys_get_temp_dir(),
            'too-large' => $this->tempFile(self::PEM.str_repeat('A', SdkFactory::ROOT_CA_MAX_SIZE)),
        ];
        $report = $this->runFactory(['root-ca='.$paths[$kind]]);

        $this->assertArrayNotHasKey('provider_root_ca', $report);
        $this->assertSame(0, strpos($report['provider_error'], 'TPAY_JWS_ROOT_CA_FILE '), $report['provider_error']);
    }

    public function unusableRootCaFiles(): array
    {
        return [['missing'], ['not-pem'], ['url'], ['wrapper'], ['directory'], ['too-large']];
    }

    public function testRootCaCannotBeSetFromRequestDatabaseOrEnvironment()
    {
        $this->requireSdk3();
        $this->assertFalse(defined('TPAY_JWS_ROOT_CA_FILE'));

        $file = $this->tempFile(self::PEM);
        $_GET['TPAY_JWS_ROOT_CA_FILE'] = $_POST['TPAY_JWS_ROOT_CA_FILE'] = $_REQUEST['TPAY_JWS_ROOT_CA_FILE'] = $file;
        putenv('TPAY_JWS_ROOT_CA_FILE='.$file);
        $GLOBALS['tpay_test_options']['tpay_settings_option_name'] = [
            'TPAY_JWS_ROOT_CA_FILE' => $file,
            'global_jws_root_ca_file' => $file,
        ];

        $this->assertNull(SdkFactory::rootCa());

        // the factory reads nothing but the constant: no options, filters, superglobals or environment variables
        $source = file_get_contents(__DIR__.'/../../includes/Helpers/SdkFactory.php');
        $this->assertSame(
            0,
            preg_match('/get_option|tpayOption|apply_filters|getenv|\$_(GET|POST|REQUEST|SERVER|COOKIE|ENV)\b|\$GLOBALS/', $source)
        );
    }

    public function testReadRootCaFileReturnsThePem()
    {
        $this->requireSdk3();
        $file = $this->tempFile(self::PEM.self::PEM);

        $this->assertSame(self::PEM.self::PEM, SdkFactory::readRootCaFile($file));

        $this->expectException(TpayException::class);
        SdkFactory::readRootCaFile(['not', 'a', 'path']);
    }

    public function testSdkObjectsAreBuiltOnlyByTheFactory()
    {
        $root = realpath(__DIR__.'/../..');
        $files = [$root.'/tpay.php', $root.'/tpay-functions.php'];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/includes', FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ('php' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }

        $offenders = [];
        foreach ($files as $file) {
            if ('SdkFactory.php' === basename($file)) {
                continue;
            }
            if (preg_match('/new\s+\\\\?(Tpay\\\\OpenApi\\\\[A-Za-z\\\\]+\\\\)?(TpayApi|CacheCertificateProvider|Transport|[A-Za-z]+Api)\s*\(|\bTransport::curl\s*\(/', file_get_contents($file))) {
                $offenders[] = substr($file, strlen($root) + 1);
            }
        }

        $this->assertSame([], $offenders, 'tpay-openapi-php API / certificate provider objects must be built by Tpay\Helpers\SdkFactory');
    }

    private function requireSdk3()
    {
        if (!class_exists(Transport::class)) {
            $this->markTestSkipped('tpay-openapi-php 3.x is not available (TPAY_SDK_SRC / TPAY_VENDOR_DIR)');
        }
    }

    private function runFactory(array $arguments): array
    {
        $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../Fixtures/sdk_factory_runner.php');
        foreach ($arguments as $argument) {
            $cmd .= ' '.escapeshellarg($argument);
        }
        $output = shell_exec($cmd.' 2>&1');
        $report = json_decode((string) $output, true);
        $this->assertTrue(is_array($report), 'Runner output: '.$output);
        if (empty($report['sdk3'])) {
            $this->markTestSkipped('tpay-openapi-php 3.x is not available (TPAY_SDK_SRC / TPAY_VENDOR_DIR)');
        }

        return $report;
    }

    private function tempFile(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'tpay-test-ca-');
        file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }
}
