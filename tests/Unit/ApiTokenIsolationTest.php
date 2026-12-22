<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Tpay\Api\Client;
use Tpay\Helpers\ApiConnection;
use Tpay\Helpers\Cache;
use Tpay\Helpers\GatewayHelper;
use Tpay\OpenApi\Api\ApiAction;
use Tpay\OpenApi\Model\Objects\Authorization\Token;
use Tpay\TpayGateways;

require_once __DIR__.'/../Stubs/transients.php';

/**
 * The OAuth token is cached by tpay-openapi-php per set of credentials. No test sends an HTTP request.
 */
class ApiTokenIsolationTest extends TestCase
{
    private const GLOBAL_CREDENTIALS = ['01-global-client', 'global-secret'];
    private const GATEWAY_CREDENTIALS = ['02-gateway-client', 'gateway-secret'];
    private const OTHER_GATEWAY_CREDENTIALS = ['03-other-client', 'other-secret'];

    protected function setUp(): void
    {
        $GLOBALS['tpay_test_transients'] = [];
        $GLOBALS['tpay_test_options'] = ['tpay_settings_option_name' => [
            'global_tpay_environment' => 'sandbox',
            'global_api_key' => self::GLOBAL_CREDENTIALS[0],
            'global_api_key_password' => self::GLOBAL_CREDENTIALS[1],
        ]];
        self::newRequest();

        foreach ([self::GLOBAL_CREDENTIALS, self::GATEWAY_CREDENTIALS, self::OTHER_GATEWAY_CREDENTIALS] as $credentials) {
            self::seedSdkToken($credentials, 'token-of-'.$credentials[0]);
        }
    }

    protected function tearDown(): void
    {
        self::newRequest();
        unset($GLOBALS['tpay_test_transients'], $GLOBALS['tpay_test_options'], $GLOBALS['tpay_test_log']);
    }

    public function testGlobalCredentialsThenGatewayWithOwnCredentials()
    {
        $this->assertSame('token-of-01-global-client', self::sentToken((new Client())->connect()));
        $this->assertSame('token-of-02-gateway-client', self::sentToken($this->gateway(self::GATEWAY_CREDENTIALS)->tpay_api()));
        $this->assertNoPluginTokenCache();

        // next request: tokens of both accounts come from the SDK cache, still each its own
        self::newRequest();
        $this->assertSame('token-of-02-gateway-client', self::sentToken($this->gateway(self::GATEWAY_CREDENTIALS)->tpay_api()));
        $this->assertSame('token-of-01-global-client', self::sentToken((new Client())->connect()));
        $this->assertNoPluginTokenCache();
    }

    public function testGatewayWithOwnCredentialsThenGlobalCredentials()
    {
        $this->assertSame('token-of-02-gateway-client', self::sentToken($this->gateway(self::GATEWAY_CREDENTIALS)->tpay_api()));
        $this->assertSame('token-of-01-global-client', self::sentToken((new Client())->connect()));
        $this->assertSame('token-of-01-global-client', self::sentToken($this->gateway(self::GLOBAL_CREDENTIALS)->tpay_api()));
        $this->assertNoPluginTokenCache();
    }

    public function testTwoGatewaysWithOwnCredentialsInOneRequest()
    {
        $first = $this->gateway(self::GATEWAY_CREDENTIALS)->tpay_api();
        $second = $this->gateway(self::OTHER_GATEWAY_CREDENTIALS)->tpay_api();

        $this->assertSame('token-of-02-gateway-client', self::sentToken($first));
        $this->assertSame('token-of-03-other-client', self::sentToken($second));
        $this->assertSame($first, $this->gateway(self::GATEWAY_CREDENTIALS)->tpay_api(), 'one connection per set of credentials');
    }

    public function testFailedAuthorizationIsRememberedOnlyForTheSameCredentials()
    {
        $failing = self::failingCache(self::GATEWAY_CREDENTIALS);

        try {
            ApiConnection::connect($failing, self::GATEWAY_CREDENTIALS[0], self::GATEWAY_CREDENTIALS[1], false);
            $this->fail('the failure of the authorization is reported');
        } catch (RuntimeException $exception) {
            $this->assertSame('authorization failed', $exception->getMessage());
        }

        $this->assertFalse(ApiConnection::connect($failing, self::GATEWAY_CREDENTIALS[0], self::GATEWAY_CREDENTIALS[1], false));
        self::newRequest();
        $this->assertFalse(ApiConnection::connect(new Cache(), self::GATEWAY_CREDENTIALS[0], self::GATEWAY_CREDENTIALS[1], false), 'remembered between requests');

        // other credentials are not affected
        $this->assertSame('token-of-01-global-client', self::sentToken((new Client())->connect()));

        $failed = array_values(array_filter(array_keys($GLOBALS['tpay_test_transients']), static function ($key) {
            return 0 === strpos($key, ApiConnection::AUTH_FAILED_KEY);
        }));
        $this->assertCount(1, $failed);
        $this->assertStringNotContainsStringCompat('gateway', $failed[0], 'the key does not reveal the credentials');
        $this->assertNoPluginTokenCache();
    }

    public function testFailedAuthorizationOfGlobalCredentialsDoesNotWriteATokenEntry()
    {
        $client = new Client();
        $property = new ReflectionProperty(Client::class, 'cache');
        $property->setAccessible(true);
        $property->setValue($client, self::failingCache(self::GLOBAL_CREDENTIALS));

        $this->assertFalse($client->connect());
        $this->assertFalse((new Client())->connect());
        $this->assertSame('token-of-02-gateway-client', self::sentToken($this->gateway(self::GATEWAY_CREDENTIALS)->tpay_api()));
        $this->assertNoPluginTokenCache();
    }

    public function testWrongCredentialsAreReportedInTheAdminPanel()
    {
        $GLOBALS['tpay_test_is_admin'] = true;
        $GLOBALS['tpay_test_settings_errors'] = [];
        $message = 'Authorization error. HTTP code: 401, response: {}';

        try {
            $client = new Client();
            $property = new ReflectionProperty(Client::class, 'cache');
            $property->setAccessible(true);
            $property->setValue($client, self::failingCache(self::GLOBAL_CREDENTIALS, $message));
            $this->assertFalse($client->connect());

            $gateway = $this->gateway(self::GATEWAY_CREDENTIALS);
            $property = new ReflectionProperty(TpayGateways::class, 'cache');
            $property->setAccessible(true);
            $property->setValue($gateway, self::failingCache(self::GATEWAY_CREDENTIALS, $message));
            $this->assertFalse($gateway->tpay_api());

            $expected = 'Tpay: Authorization error, wrong credentials.';
            $this->assertSame([$expected, $expected], $GLOBALS['tpay_test_settings_errors']);
        } finally {
            unset($GLOBALS['tpay_test_is_admin'], $GLOBALS['tpay_test_settings_errors']);
        }
    }

    public function testLegacyTokenTransientsAreRemovedOnce()
    {
        $GLOBALS['tpay_test_transients'] += [
            'tpay_token:sandbox' => 'old-token',
            'tpay_token:prod' => 'old-token',
            'tpay_token:' => '__invalid_auth__',
            'tpay_channels:sandbox' => 'channels',
        ];

        ApiConnection::remove_legacy_token_cache();

        $this->assertNoPluginTokenCache();
        $this->assertSame('channels', $GLOBALS['tpay_test_transients']['tpay_channels:sandbox']);
        $this->assertSame('yes', get_option(ApiConnection::LEGACY_TOKEN_REMOVED_OPTION));

        $GLOBALS['tpay_test_transients']['tpay_token:sandbox'] = 'written by another copy';
        ApiConnection::remove_legacy_token_cache();
        $this->assertArrayHasKey('tpay_token:sandbox', $GLOBALS['tpay_test_transients'], 'runs once');
    }

    private function assertNoPluginTokenCache(): void
    {
        $legacy = array_filter(array_keys($GLOBALS['tpay_test_transients']), static function ($key) {
            return 0 === strpos($key, 'tpay_token');
        });

        $this->assertSame([], array_values($legacy));
    }

    private function assertStringNotContainsStringCompat(string $needle, string $haystack, string $message): void
    {
        $this->assertFalse(strpos($haystack, $needle), $message);
    }

    private function gateway(array $credentials): TpayGateways
    {
        $gateway = (new ReflectionClass(TokenTestGateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = ['use_global' => 'no', 'api_key' => $credentials[0], 'api_key_password' => $credentials[1]];
        $gateway->gateway_helper = new GatewayHelper();
        $gateway->setUp(new Cache(), ['api_key' => $credentials[0], 'api_key_password' => $credentials[1], 'security_code' => 'code']);

        return $gateway;
    }

    /** Key under which tpay-openapi-php caches the token of the given credentials (sandbox). */
    private static function sdkCacheKey(array $credentials): string
    {
        $fields = ['client_id' => $credentials[0], 'client_secret' => $credentials[1], 'scope' => 'read'];

        return sha1(json_encode($fields).ApiAction::TPAY_API_URL_SANDBOX);
    }

    private static function seedSdkToken(array $credentials, string $accessToken): void
    {
        $token = new Token();
        $token->setObjectValues($token, [
            'issued_at' => time(),
            'scope' => 'read',
            'expires_in' => 7200,
            'token_type' => 'Bearer',
            'client_id' => $credentials[0],
            'access_token' => $accessToken,
        ]);
        (new Cache())->set(self::sdkCacheKey($credentials), $token, 7100);
    }

    private static function sentToken($api): string
    {
        self::assertNotFalse($api, 'Tpay API available');
        $transactions = $api->transactions();
        $property = new ReflectionProperty(ApiAction::class, 'token');
        $property->setAccessible(true);

        return $property->getValue($transactions)->access_token->getValue();
    }

    /** Cache whose read of the token of the given credentials fails, as an authorization error would. */
    private static function failingCache(array $credentials, string $message = 'authorization failed'): Cache
    {
        return new class (self::sdkCacheKey($credentials), $message) extends Cache {
            private $failingKey;
            private $message;

            public function __construct(string $failingKey, string $message)
            {
                $this->failingKey = $failingKey;
                $this->message = $message;
            }

            public function get($key)
            {
                if ($key === $this->failingKey) {
                    throw new RuntimeException($this->message);
                }

                return parent::get($key);
            }
        };
    }

    /** Forgets the connections kept in memory, as at the start of a new HTTP request. */
    private static function newRequest(): void
    {
        if (class_exists(ApiConnection::class)) {
            ApiConnection::reset();
        }

        // connections kept by older plugin versions
        foreach ([[Client::class, 'api'], [TpayGateways::class, 'tpayConnection']] as [$class, $name]) {
            if (property_exists($class, $name)) {
                $property = new ReflectionProperty($class, $name);
                $property->setAccessible(true);
                $property->setValue(null, null);
            }
        }
    }
}

class TokenTestGateway extends TpayGateways
{
    public function setUp(Cache $cache, array $config): void
    {
        $this->cache = $cache;
        $this->config = $config;
    }
}
