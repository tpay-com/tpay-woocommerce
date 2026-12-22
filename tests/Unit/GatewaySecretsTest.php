<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use Tpay\TpayGateways;

/**
 * Tpay secrets are not rendered on the gateway settings page nor in the REST API.
 */
class GatewaySecretsTest extends TestCase
{
    public function testSecretFieldIsRenderedEmptyWithPlaceholder()
    {
        $gateway = $this->gateway(['api_key_password' => 'local-secret-xyz', 'security_code' => 'local-code']);

        foreach (['api_key_password' => 'local-secret-xyz', 'security_code' => 'local-code'] as $field => $secret) {
            $html = $gateway->generate_password_html($field, ['type' => 'password']);

            $this->assertFalse(strpos($html, $secret), $html);
            $this->assertTrue(false !== strpos($html, 'value=""'), $html);
            $this->assertTrue(false !== strpos($html, 'placeholder="'.TpayGateways::SECRET_MASK.'"'), $html);
            $this->assertTrue(false !== strpos($html, 'type="password"'), $html);
        }

        // the stored value itself is not lost by rendering
        $this->assertSame('local-secret-xyz', $gateway->get_option('api_key_password'));
    }

    public function testEmptySubmissionKeepsStoredSecret()
    {
        $gateway = $this->gateway(['api_key_password' => 'local-secret-xyz']);

        $this->assertSame('local-secret-xyz', $gateway->validate_password_field('api_key_password', ''));
        $this->assertSame('local-secret-xyz', $gateway->validate_password_field('api_key_password', TpayGateways::SECRET_MASK));
        $this->assertSame('new-secret', $gateway->validate_password_field('api_key_password', ' new-secret '));
    }

    public function testRestResponseMasksSecrets()
    {
        $gateway = $this->gateway([]);
        $response = new RestResponseStub(['settings' => [
            'api_key_password' => ['value' => 'local-secret-xyz'],
            'security_code' => ['value' => 'local-code'],
            'api_key' => ['value' => '01024-client'],
        ]]);

        $data = TpayGateways::mask_rest_secrets($response, $gateway)->get_data();

        $this->assertSame(TpayGateways::SECRET_MASK, $data['settings']['api_key_password']['value']);
        $this->assertSame(TpayGateways::SECRET_MASK, $data['settings']['security_code']['value']);
        $this->assertSame('01024-client', $data['settings']['api_key']['value'], 'Client ID is not a secret');
    }

    public function testRestResponseOfOtherGatewaysIsUntouched()
    {
        $response = new RestResponseStub(['settings' => ['api_key_password' => ['value' => 'x']]]);

        $data = TpayGateways::mask_rest_secrets($response, new stdClass())->get_data();

        $this->assertSame('x', $data['settings']['api_key_password']['value']);
    }

    public function testMaskOfEmptySecretIsEmpty()
    {
        $this->assertSame('', TpayGateways::mask_secret(''));
        $this->assertSame('', TpayGateways::mask_secret(false));
        $this->assertSame(TpayGateways::SECRET_MASK, TpayGateways::mask_secret('abc'));
    }

    private function gateway(array $settings): TpayGateways
    {
        $gateway = (new ReflectionClass(TestGateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = $settings;

        return $gateway;
    }
}

class TestGateway extends TpayGateways {}

class RestResponseStub
{
    private $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function get_data()
    {
        return $this->data;
    }

    public function set_data($data)
    {
        $this->data = $data;
    }
}
