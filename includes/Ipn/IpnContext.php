<?php

namespace Tpay\Ipn;

use Tpay\Helpers\Cache;
use Tpay\Helpers\GatewayHelper;
use Tpay\Helpers\MerchantId;
use Tpay\Helpers\SdkFactory;
use Tpay\OpenApi\Model\Objects\NotificationBody\BasicPayment;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasRegister;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasUnregister;
use Tpay\OpenApi\Utilities\TpayException;
use Tpay\OpenApi\Webhook\JWSVerifiedPaymentNotification;

defined('ABSPATH') || exit();

class IpnContext
{
    public function handle($config): void
    {
        $gatewayHelper = new GatewayHelper();
        $certificateProvider = SdkFactory::certificateProvider(new Cache());

        // Merchant ID compared with the signed `id` of JWS notifications (null = not configured).
        $merchantId = isset($config['merchant_id']) ? MerchantId::normalize($config['merchant_id']) : null;

        $webhook = new JWSVerifiedPaymentNotification(
            $certificateProvider,
            (string) $config['security_code'],
            $gatewayHelper->is_prod(),
            null,
            $merchantId
        );

        $notification = $webhook->getNotification();

        $strategy = $this->resolveStrategy($notification);

        $strategy->handle($notification);
    }

    public static function resolveStrategy($notification): IpnInterface
    {
        if ($notification instanceof BasicPayment) {
            return new UpdateOrderStatus();
        }

        if (
            $notification instanceof BlikAliasRegister
            || $notification instanceof BlikAliasUnregister
        ) {
            return new UpdateBlikAlias();
        }

        throw new TpayException('Unsupported notification type: '.get_class($notification));
    }
}
