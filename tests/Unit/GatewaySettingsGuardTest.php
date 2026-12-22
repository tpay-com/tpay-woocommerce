<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tpay\Helpers\GatewaySettingsGuard;
use Tpay\TpayGateways;

/**
 * Gateway settings written through REST: `********` / empty secret = no change, same validation as the settings form.
 */
class GatewaySettingsGuardTest extends TestCase
{
    private const STORED = [
        'enabled' => 'yes',
        'title' => 'Tpay',
        'use_global' => 'no',
        'security_code' => 'stored-code',
        'api_key' => '01024-client',
        'api_key_password' => 'stored-secret',
        'merchant_id' => '1010',
        'sf_rsa' => 'QUJDRA==',
    ];

    protected function tearDown(): void
    {
        unset($GLOBALS['tpay_test_options']);
    }

    public function testRestReadModifyWriteKeepsSecrets()
    {
        // what GET /wc/v3/payment_gateways/tpaypbl returns (secrets masked), sent back with a changed title
        $submitted = array_merge(self::STORED, [
            'title' => 'New title',
            'security_code' => TpayGateways::SECRET_MASK,
            'api_key_password' => TpayGateways::SECRET_MASK,
        ]);

        $saved = GatewaySettingsGuard::filterOptionUpdate($submitted, 'woocommerce_tpaypbl_settings', self::STORED);

        $this->assertSame('stored-code', $saved['security_code']);
        $this->assertSame('stored-secret', $saved['api_key_password']);
        $this->assertSame('New title', $saved['title']);
    }

    public function testEmptyOrWhitespaceSecretMeansNoChange()
    {
        $saved = GatewaySettingsGuard::filterOptionUpdate(
            array_merge(self::STORED, ['security_code' => '', 'api_key_password' => "  \n"]),
            'woocommerce_tpaysf_settings',
            self::STORED
        );

        $this->assertSame('stored-code', $saved['security_code']);
        $this->assertSame('stored-secret', $saved['api_key_password']);
    }

    public function testNewSecretIsSavedWithoutWhitespace()
    {
        $saved = GatewaySettingsGuard::filterOptionUpdate(
            array_merge(self::STORED, ['security_code' => ' new-code ', 'api_key_password' => 'new-secret']),
            'woocommerce_tpayblik_settings',
            self::STORED
        );

        $this->assertSame('new-code', $saved['security_code']);
        $this->assertSame('new-secret', $saved['api_key_password']);
    }

    public function testMaskIsNeverStoredAsSecret()
    {
        $saved = GatewaySettingsGuard::filterOptionUpdate(
            ['security_code' => TpayGateways::SECRET_MASK, 'api_key_password' => ['array']],
            'woocommerce_tpaycc_settings',
            false // option does not exist yet
        );

        $this->assertSame('', $saved['security_code']);
        $this->assertSame('', $saved['api_key_password']);
    }

    public function testInvalidMerchantIdAndRsaKeyKeepPreviousValues()
    {
        $saved = GatewaySettingsGuard::filterOptionUpdate(
            array_merge(self::STORED, ['merchant_id' => '10x10', 'sf_rsa' => 'QUJD" onmouseover="alert(1)']),
            'woocommerce_tpaysf_settings',
            self::STORED
        );

        $this->assertSame('1010', $saved['merchant_id']);
        $this->assertSame('QUJDRA==', $saved['sf_rsa']);
    }

    public function testValidMerchantIdAndRsaKeyAreNormalized()
    {
        $saved = GatewaySettingsGuard::filterOptionUpdate(
            array_merge(self::STORED, ['merchant_id' => ' 002020 ', 'sf_rsa' => " TkVX\n"]),
            'woocommerce_tpaysf_settings',
            self::STORED
        );

        $this->assertSame('2020', $saved['merchant_id']);
        $this->assertSame('TkVX', $saved['sf_rsa']);

        $saved = GatewaySettingsGuard::filterOptionUpdate(['merchant_id' => ''], 'woocommerce_tpaypbl_settings', self::STORED);
        $this->assertSame('', $saved['merchant_id'], 'an empty Merchant ID may be saved (= notifications of aliases rejected)');
    }

    public function testOnlyTpayGatewayOptionsAreTouched()
    {
        $value = ['security_code' => TpayGateways::SECRET_MASK, 'merchant_id' => 'x'];

        foreach (['woocommerce_bacs_settings', 'woocommerce_tpaypbl_settings_backup', 'blogname'] as $option) {
            $this->assertSame($value, GatewaySettingsGuard::filterOptionUpdate($value, $option, self::STORED), $option);
        }

        $this->assertSame('no-array', GatewaySettingsGuard::filterOptionUpdate('no-array', 'woocommerce_tpaypbl_settings', self::STORED));

        foreach (['tpaypbl', 'tpayblik', 'tpaycc', 'tpaysf', 'pekaoinstallments', 'tpaygeneric-84'] as $id) {
            $this->assertTrue(GatewaySettingsGuard::isTpayGatewayOption("woocommerce_{$id}_settings"), $id);
        }

        $this->assertFalse(GatewaySettingsGuard::isTpayGatewayOption('woocommerce_tpaygeneric-x_settings'));
    }

    /** CL-26-008: the global settings get the same protection (REST /wc-admin/options, Blueprint import, WP-CLI). */
    public function testGlobalSettingsKeepSecretsAndMerchantId()
    {
        $stored = [
            'global_security_code' => 'stored-code',
            'global_api_key' => '01024-client',
            'global_api_key_password' => 'stored-secret',
            'global_merchant_id' => '1010',
        ];
        $submitted = [
            'global_security_code' => TpayGateways::SECRET_MASK,
            'global_api_key' => '01024-client',
            'global_api_key_password' => '',
            'global_merchant_id' => '10x10',
        ];

        $saved = GatewaySettingsGuard::filterOptionUpdate($submitted, 'tpay_settings_option_name', $stored);

        $this->assertSame($stored, $saved);

        $saved = GatewaySettingsGuard::filterOptionUpdate(
            ['global_security_code' => ' new-code ', 'global_merchant_id' => ' 2020 ', 'security_code' => TpayGateways::SECRET_MASK],
            'tpay_settings_option_name',
            $stored
        );
        $this->assertSame(['global_security_code' => 'new-code', 'global_merchant_id' => '2020', 'security_code' => TpayGateways::SECRET_MASK], $saved);
    }

    /**
     * Option names are compared by the database without regard to case and trailing spaces: the same row is written,
     * so the same protection applies.
     */
    public function testOptionNameIsComparedAsInDatabase()
    {
        $masked = ['security_code' => TpayGateways::SECRET_MASK, 'global_security_code' => TpayGateways::SECRET_MASK];

        $saved = GatewaySettingsGuard::filterOptionUpdate($masked, 'WooCommerce_TpayPbl_Settings ', self::STORED);
        $this->assertSame('stored-code', $saved['security_code']);

        $saved = GatewaySettingsGuard::filterOptionUpdate($masked, 'TPAY_SETTINGS_OPTION_NAME', ['global_security_code' => 'stored-code']);
        $this->assertSame('stored-code', $saved['global_security_code']);

        $this->assertSame(['global_security_code', 'global_api_key_password'], GatewaySettingsGuard::secretFieldsOfOption('Tpay_Settings_Option_Name'));
        $this->assertSame(['security_code', 'api_key_password'], GatewaySettingsGuard::secretFieldsOfOption('woocommerce_tpaygeneric-84_settings'));
        $this->assertSame([], GatewaySettingsGuard::secretFieldsOfOption('woocommerce_bacs_settings'));
        $this->assertSame([], GatewaySettingsGuard::secretFieldsOfOption(' tpay_settings_option_name'), 'a leading space is a different option');
    }

    /** CL-26-008 (A): GET /wc-admin/options?options=... returns the masked secrets, also for other-case option names. */
    public function testWcAdminOptionsResponseMasksSecrets()
    {
        $this->storeSecrets();
        $response = new GuardRestResponseStub([
            'tpay_settings_option_name' => $GLOBALS['tpay_test_options']['tpay_settings_option_name'],
            'WOOCOMMERCE_TPAYSF_SETTINGS' => $GLOBALS['tpay_test_options']['woocommerce_tpaysf_settings'],
            'woocommerce_tpaygeneric-84_settings' => $GLOBALS['tpay_test_options']['woocommerce_tpaygeneric-84_settings'],
            'TPAY_settings_option_name' => $GLOBALS['tpay_test_options']['tpay_settings_option_name'],
            'blogname' => 'Shop',
        ]);

        foreach (['/wc-admin/options', '/WC-ADMIN/Options', '/wc-admin/options/'] as $route) {
            $data = TpayGateways::mask_rest_option_secrets(clone $response, null, new GuardRestRequestStub($route))->get_data();

            $this->assertSame(TpayGateways::SECRET_MASK, $data['tpay_settings_option_name']['global_api_key_password'], $route);
            $this->assertSame(TpayGateways::SECRET_MASK, $data['tpay_settings_option_name']['global_security_code'], $route);
            $this->assertSame('01024-client', $data['tpay_settings_option_name']['global_api_key'], $route);
            $this->assertSame(TpayGateways::SECRET_MASK, $data['WOOCOMMERCE_TPAYSF_SETTINGS']['api_key_password'], $route);
            $this->assertSame('QUJDRA==', $data['WOOCOMMERCE_TPAYSF_SETTINGS']['sf_rsa'], $route);
            $this->assertSame('Shop', $data['blogname'], $route);
            $this->assertNoStoredSecret($data, $route);
        }
    }

    /** A stored secret is masked wherever it appears, also under an option name the plugin does not recognise. */
    public function testStoredSecretIsMaskedUnderAnyKey()
    {
        $this->storeSecrets();
        $response = new GuardRestResponseStub(['tpày_settings_option_name' => ['global_api_key_password' => 'global-secret', 'other' => 'x']]);

        $data = TpayGateways::mask_rest_option_secrets($response, null, new GuardRestRequestStub('/wc-admin/options'))->get_data();

        $this->assertSame(['global_api_key_password' => TpayGateways::SECRET_MASK, 'other' => 'x'], $data['tpày_settings_option_name']);
    }

    /** CL-26-008 (B): the Blueprint export (WooCommerce < 11.2) contains the gateway settings as a stdClass. */
    public function testBlueprintExportMasksGatewaySecrets()
    {
        $this->storeSecrets();
        $options = (object) [
            'woocommerce_tpaysf_settings' => $GLOBALS['tpay_test_options']['woocommerce_tpaysf_settings'],
            'woocommerce_bacs_settings' => ['enabled' => 'yes'],
        ];
        $response = new GuardRestResponseStub(['data' => ['steps' => [['step' => 'setSiteOptions', 'options' => $options]]], 'type' => 'json']);

        $data = TpayGateways::mask_rest_option_secrets($response, null, new GuardRestRequestStub('/wc-admin/blueprint/export'))->get_data();
        $exported = $data['data']['steps'][0]['options'];

        $this->assertSame(TpayGateways::SECRET_MASK, $exported->woocommerce_tpaysf_settings['security_code']);
        $this->assertSame(TpayGateways::SECRET_MASK, $exported->woocommerce_tpaysf_settings['api_key_password']);
        $this->assertSame(['enabled' => 'yes'], $exported->woocommerce_bacs_settings);
        $this->assertNoStoredSecret($data, 'blueprint');
    }

    public function testOtherRoutesAreNotChanged()
    {
        $this->storeSecrets();

        foreach (['/wc-admin/onboarding/tasks', '/wc/v3/settings/general', '/wp/v2/settings', '/wc-admin/options-x'] as $route) {
            $response = new GuardRestResponseStub(['tpay_settings_option_name' => ['global_api_key_password' => 'global-secret']]);
            $data = TpayGateways::mask_rest_option_secrets($response, null, new GuardRestRequestStub($route))->get_data();
            $this->assertSame('global-secret', $data['tpay_settings_option_name']['global_api_key_password'], $route);
        }
    }

    public function testRestV2ResponseShowsStoredValuesAndMasksSecrets()
    {
        // PUT with an invalid Merchant ID: WooCommerce builds the response from the submitted values
        $GLOBALS['tpay_test_options']['woocommerce_tpaypbl_settings'] = self::STORED;
        $gateway = (new ReflectionClass(GuardTestGateway::class))->newInstanceWithoutConstructor();
        $response = new GuardRestResponseStub(['settings' => [
            'merchant_id' => ['id' => 'merchant_id', 'value' => '10x10'],
            'security_code' => ['id' => 'security_code', 'value' => TpayGateways::SECRET_MASK],
            'title' => ['id' => 'title', 'value' => 'New title'],
        ]]);

        $data = TpayGateways::mask_rest_secrets($response, $gateway)->get_data();

        $this->assertSame('1010', $data['settings']['merchant_id']['value']);
        $this->assertSame(TpayGateways::SECRET_MASK, $data['settings']['security_code']['value']);
        $this->assertSame('New title', $data['settings']['title']['value']);
    }

    public function testRestV4ResponseMasksSecrets()
    {
        $response = new GuardRestResponseStub([
            'id' => 'tpaysf',
            'values' => [
                'security_code' => 'stored-code',
                'api_key_password' => 'stored-secret',
                'api_key' => '01024-client',
                'title' => 'Tpay',
            ],
            'groups' => ['settings' => ['fields' => [
                ['id' => 'security_code', 'type' => 'text', 'value' => 'stored-code'],
                ['id' => 'api_key', 'type' => 'text', 'value' => '01024-client'],
            ]]],
        ]);

        $data = TpayGateways::mask_rest_v4_secrets($response, null, new GuardRestRequestStub('/wc/v4/settings/payment-gateways/tpaysf'))->get_data();

        $this->assertSame(TpayGateways::SECRET_MASK, $data['values']['security_code']);
        $this->assertSame(TpayGateways::SECRET_MASK, $data['values']['api_key_password']);
        $this->assertSame('01024-client', $data['values']['api_key']);
        $this->assertSame(TpayGateways::SECRET_MASK, $data['groups']['settings']['fields'][0]['value']);
        $this->assertSame('01024-client', $data['groups']['settings']['fields'][1]['value']);
        $this->assertFalse(strpos(json_encode($data), 'stored-'), 'no secret anywhere in the response');

        $generic = new GuardRestResponseStub(['values' => ['security_code' => 'x']]);
        $this->assertSame(TpayGateways::SECRET_MASK, TpayGateways::mask_rest_v4_secrets($generic, null, new GuardRestRequestStub('/wc/v4/settings/payment-gateways/tpaygeneric-84'))->get_data()['values']['security_code']);

        // WordPress matches routes case-insensitively
        foreach (['/wc/v4/SETTINGS/payment-gateways/tpaysf', '/WC/V4/settings/payment-gateways/TPAYSF/'] as $route) {
            $upper = new GuardRestResponseStub(['values' => ['security_code' => 'x']]);
            $this->assertSame(TpayGateways::SECRET_MASK, TpayGateways::mask_rest_v4_secrets($upper, null, new GuardRestRequestStub($route))->get_data()['values']['security_code'], $route);
        }

        foreach (['/wc/v4/settings/payment-gateways/bacs', '/wc/v3/payment_gateways/tpaysf', '/wp/v2/posts'] as $route) {
            $other = new GuardRestResponseStub(['values' => ['security_code' => 'x']]);
            $this->assertSame('x', TpayGateways::mask_rest_v4_secrets($other, null, new GuardRestRequestStub($route))->get_data()['values']['security_code'], $route);
        }
    }

    public function testFiltersAreRegistered()
    {
        $plugin = (string) file_get_contents(__DIR__.'/../../tpay.php');

        $this->assertNotFalse(strpos($plugin, "\nuse Tpay\\Helpers\\GatewaySettingsGuard;\n"));
        $this->assertNotFalse(strpos($plugin, "add_filter('pre_update_option', [GatewaySettingsGuard::class, 'filterOptionUpdate'], 10, 3)"));
        $this->assertNotFalse(strpos($plugin, "\nuse Tpay\\TpayGateways;\n"));
        $this->assertNotFalse(strpos($plugin, "add_filter('rest_post_dispatch', [TpayGateways::class, 'mask_rest_v4_secrets'], 10, 3)"));
        $this->assertNotFalse(strpos($plugin, "add_filter('rest_post_dispatch', [TpayGateways::class, 'mask_rest_option_secrets'], 10, 3)"));
    }

    private function storeSecrets(): void
    {
        $GLOBALS['tpay_test_options'] = [
            'tpay_settings_option_name' => [
                'global_security_code' => 'global-code',
                'global_api_key' => '01024-client',
                'global_api_key_password' => 'global-secret',
                'global_generic_payments' => ['84'],
            ],
            'woocommerce_tpaysf_settings' => array_merge(self::STORED, ['security_code' => 'sf-code', 'api_key_password' => 'sf-secret']),
            'woocommerce_tpaygeneric-84_settings' => array_merge(self::STORED, ['security_code' => 'generic-code', 'api_key_password' => 'generic-secret']),
        ];
    }

    private function assertNoStoredSecret($data, string $message): void
    {
        $json = json_encode($data);

        foreach (['global-code', 'global-secret', 'sf-code', 'sf-secret', 'generic-code', 'generic-secret'] as $secret) {
            $this->assertFalse(strpos($json, $secret), $message.': '.$secret);
        }
    }
}

class GuardTestGateway extends TpayGateways {}

class GuardRestResponseStub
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

class GuardRestRequestStub
{
    private $route;

    public function __construct(string $route)
    {
        $this->route = $route;
    }

    public function get_route()
    {
        return $this->route;
    }
}
