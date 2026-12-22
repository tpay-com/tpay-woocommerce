<?php

namespace Tpay\Helpers;

use DateInterval;
use DateTime;
use Throwable;
use Tpay\TpayGateways;
use Tpay\TpaySettings;
use WC_Order;

defined('ABSPATH') || exit();

class CancelService
{
    public function process()
    {
        $orders = $this->getCancellableOrders();
        $logger = wc_get_logger();

        foreach ($orders as $order) {
            try {
                $this->cancelTransaction($order);
            } catch (Throwable $e) {
                $logger->warning('Failed to cancel order '.$order->get_id().': '.$e->getMessage(), ['exception' => $e, 'source' => 'tpay']);
            }
        }
    }

    private function getCancellableOrders(): array
    {
        $period = (int) tpayOption('global_generic_auto_cancel_days');
        if ($period <= 0) {
            $period = TpaySettings::CANCEL_DEFAULT_PERIOD;
        }

        $date = new DateTime();
        $date->sub(new DateInterval('P'.$period.'D'));
        $toDate = $date->format('Y-m-d H:i:s');
        $date->sub(new DateInterval('P1D'));
        $fromDate = $date->format('Y-m-d 00:00:00');

        $args = [
            'limit' => -1,
            'type' => 'shop_order',
            'status' => ['pending', 'wc-pending'],
            'date_created' => $fromDate.'...'.$toDate,
        ];

        return wc_get_orders($args);
    }

    private function cancelTransaction(WC_Order $order): void
    {
        $tpayMethods = array_keys(TpayGateways::gateways_list());
        $method = (string) $order->get_payment_method();
        $isTpayOrder = in_array($method, $tpayMethods, true) || 0 === strpos($method, 'tpaygeneric-');
        if (!$isTpayOrder) {
            return;
        }
        $order->update_status('cancelled', __('Cancelled automatically due to lack of payment', 'tpay'));
    }
}
