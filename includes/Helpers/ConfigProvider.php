<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

use Tpay\TpayGateways;

class ConfigProvider
{
    public function get_config(TpayGateways $gateway): array
    {
        $globalMerchantId = MerchantId::normalize(
            $gateway->tpay_get_option(['tpay_settings_option_name', 'global_'.MerchantId::OPTION_KEY])
        );

        if ('yes' === $gateway->get_option('use_global') || !$gateway->get_option('use_global')) {
            $result['security_code'] = wp_specialchars_decode($gateway->tpay_get_option(['tpay_settings_option_name', 'global_security_code']));
            $result['api_key'] = $gateway->tpay_get_option(['tpay_settings_option_name', 'global_api_key']);
            $result['api_key_password'] = $gateway->tpay_get_option(['tpay_settings_option_name', 'global_api_key_password']);
            $result['merchant_id'] = $globalMerchantId;
        } else {
            $result['security_code'] = wp_specialchars_decode($gateway->get_option('security_code'));
            $result['api_key'] = $gateway->get_option('api_key');
            $result['api_key_password'] = $gateway->get_option('api_key_password');
            // Gateway-specific value wins, the global one is the fallback.
            $result['merchant_id'] = MerchantId::normalize($gateway->get_option(MerchantId::OPTION_KEY)) ?? $globalMerchantId;
        }

        return $result;
    }
}
