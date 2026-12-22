<?php

namespace Tpay\Helpers;

use WC_Order;

defined('ABSPATH') || exit();

class GatewayHelper
{
    public const PRODUCTION_PREFIX = 'https://secure.tpay.com';
    public const SANDBOX_PREFIX = 'https://secure.sandbox.tpay.com';
    public const IMAGE_URL_PATTERN = '%s/tpay/web/groups/%u/normal-white-bg.png';
    public const CONDITION_PL = 'https://secure.tpay.com/regulamin.pdf';
    public const CONDITION_EN = 'https://tpay.com/user/assets/files_for_download/payment-terms-and-conditions.pdf';
    public const PRIVACY_PL = 'https://tpay.com/user/assets/files_for_download/klauzula-informacyjna-platnik.pdf';
    public const PRIVACY_EN = 'https://tpay.com/user/assets/files_for_download/information-clause-payer.pdf';

    public $card_helper;

    public function __construct()
    {
        $this->card_helper = new CardHelper();
    }

    public function tpay_logger($log)
    {
        $context = ['source' => 'tpay'];
        $logger = wc_get_logger();
        $logger->debug($log."\r\n-----------\r\n", $context);
    }

    /** @return string */
    public function get_condition_url()
    {
        return 'pl_PL' === get_locale() ? self::CONDITION_PL : self::CONDITION_EN;
    }

    /** @return string */
    public function get_privacy_policy_url()
    {
        return 'pl_PL' === get_locale() ? self::PRIVACY_PL : self::PRIVACY_EN;
    }

    /** @return string */
    public function agreements_field()
    {
        return sprintf(
            <<<'EOD'
<div>
    <div class="tpay-accept-conditions">
        <p>%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>
        <p>%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>
    </div>

    <div class="powered-by-tpay">
        <p>%s</p>
        <img src="%s" alt="tpay"/>
    </div>
</div>
EOD
            ,
            __('By paying,', 'tpay'),
            esc_url($this->get_condition_url()),
            __('you accept the terms and conditions.', 'tpay'),
            __('The administrator of the personal data is Krajowy Integrator Płatności S.A., headquartered in Poznań.', 'tpay'),
            esc_url($this->get_privacy_policy_url()),
            __('Read the full text.', 'tpay'),
            __('Powered by', 'tpay'),
            esc_url(plugin_dir_url(__FILE__).'../../views/img/tpay-small.svg')
        );
    }

    public function user_blik_status(): array
    {
        $userId = (int) get_current_user_id();
        if ($userId <= 0) {
            return [false, false];
        }

        $savedAlias = get_user_meta($userId, 'tpay_alias_blik', true);
        if (is_string($savedAlias) && '' !== trim($savedAlias)) {
            return [trim($savedAlias), true];
        }

        return [generate_random_string().'_'.$userId, false];
    }

    public function payer_data($order, $taxIdField = null): array
    {
        if (!$order->has_billing_address() && $order->get_parent_id()) {
            $parentOrder = wc_get_order($order->get_parent_id());
            if ($parentOrder instanceof WC_Order) {
                $order = $parentOrder;
            }
        }

        $paymentData = [
            'email' => (string) $order->get_billing_email(),
            'name' => trim($order->get_billing_first_name().' '.$order->get_billing_last_name()),
            'ip' => (string) $order->get_customer_ip_address(),
            'userAgent' => substr((string) $order->get_customer_user_agent(), 0, 255),
        ];

        $addressParts = array_filter([
            $order->get_billing_address_1(),
            $order->get_billing_address_2(),
        ]);

        if (!empty($addressParts)) {
            $paymentData['address'] = implode(', ', $addressParts);
        }

        $paymentData += array_filter([
            'code' => $order->get_billing_postcode(),
            'city' => $order->get_billing_city(),
            'country' => $order->get_billing_country(),
            'phone' => $order->get_billing_phone(),
        ]);

        if ($taxIdField) {
            $taxId = $order->get_meta($taxIdField);

            if (!$taxId && function_exists('wpdesk_get_order_meta')) {
                $taxId = wpdesk_get_order_meta($order, '_'.$taxIdField, true);
            }

            if ($taxId) {
                $paymentData['taxId'] = $taxId;
            }
        }

        return array_filter($paymentData);
    }

    public function tpay_has_errors($response)
    {
        if (is_array($response) && isset($response['payments']['errors']) && is_array($response['payments']['errors']) && !empty($response['payments']['errors'])) {
            $errors_list = [];
            foreach ($response['payments']['errors'] as $error) {
                if (is_array($error) && isset($error['errorMessage'])) {
                    $errors_list[] = $error['errorMessage'];
                }
            }

            return !empty($errors_list) ? $errors_list : false;
        }

        return false;
    }

    /** @return bool */
    public function is_prod()
    {
        return 'sandbox' != tpayOption('global_tpay_environment');
    }

    /** @return string */
    public function get_groups_image_url($group_id)
    {
        return sprintf(self::IMAGE_URL_PATTERN, $this->get_base_url(), $group_id);
    }

    /** @return string */
    private function get_base_url()
    {
        if ($this->is_prod()) {
            return self::PRODUCTION_PREFIX;
        }

        return self::SANDBOX_PREFIX;
    }
}
