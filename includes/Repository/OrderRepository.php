<?php

declare(strict_types=1);

namespace Tpay\Repository;

use Automattic\WooCommerce\Caches\OrderCache;
use Throwable;
use Tpay\Helpers\GatewayHelper;
use WC_Order;

defined('ABSPATH') || exit();

class OrderRepository
{
    /** CRCs replaced by Tpay::payByTransfer(): notifications of the earlier transaction still find the order. */
    public const PREVIOUS_CRC_META = '_tpay_previous_crc';

    /** CRC replaced by Tpay::payByTransfer() => transaction id and payment method of that transaction. */
    public const PREVIOUS_TRANSACTIONS_META = '_tpay_previous_transactions';

    private $gatewayHelper;

    public function __construct()
    {
        $this->gatewayHelper = new GatewayHelper();
    }

    public function orderByCrc(string $crc): ?WC_Order
    {
        // an empty CRC would match orders without the meta value
        if ('' === trim($crc)) {
            return null;
        }

        $order = wc_get_orders(['meta_key' => 'crc', 'meta_value' => $crc, 'limit' => 2]);

        // wc_get_orders() returns an array (never null): no order with the current meta key = an empty array
        if ([] === $order) {
            $order = wc_get_orders(['meta_key' => '_crc', 'meta_value' => $crc, 'limit' => 2]);
        }

        if (is_array($order) && count($order) > 1) {
            $this->gatewayHelper->tpay_logger('Pobrano zbyt wiele zamówień. Liczba zamówień: '.count($order));

            return null;
        }

        if (is_array($order) && isset($order[0]) && $order[0] instanceof WC_Order) {
            return $order[0];
        }

        global $wpdb;

        $sql = $wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_value = %s AND meta_key IN ('_crc', 'crc') LIMIT 2", $crc);
        $orderIds = $wpdb->get_col($sql);

        if (is_array($orderIds) && count($orderIds) > 1) {
            $this->gatewayHelper->tpay_logger('Pobrano zbyt wiele zamówień w postmeta. Liczba zamówień: '.count($orderIds));

            return null;
        }

        if (is_array($orderIds) && 1 === count($orderIds) && $orderIds[0]) {
            $found = wc_get_order((int) $orderIds[0]);
            if ($found instanceof WC_Order) {
                return $found;
            }
        }

        // orders table (HPOS) when it is not the authoritative store; the table exists only when HPOS was enabled
        $table = $this->hposMetaTable();

        if (null !== $table) {
            $sql = $wpdb->prepare("SELECT DISTINCT order_id FROM {$table} WHERE meta_key IN ('_crc', 'crc') AND meta_value = %s LIMIT 2", $crc);
            $orderIds = $wpdb->get_col($sql);

            if (is_array($orderIds) && count($orderIds) > 1) {
                $this->gatewayHelper->tpay_logger('Pobrano zbyt wiele zamówień w wc_orders_meta. Liczba zamówień: '.count($orderIds));

                return null;
            }

            if (is_array($orderIds) && 1 === count($orderIds) && $orderIds[0]) {
                $found = wc_get_order((int) $orderIds[0]);
                if ($found instanceof WC_Order) {
                    return $found;
                }
            }
        }

        $order = wc_get_orders(['meta_key' => self::PREVIOUS_CRC_META, 'meta_value' => $crc, 'limit' => 2]);

        if (is_array($order) && count($order) > 1) {
            $this->gatewayHelper->tpay_logger('Pobrano zbyt wiele zamówień po poprzednim CRC. Liczba zamówień: '.count($order));

            return null;
        }

        if (is_array($order) && 1 === count($order) && $order[0] instanceof WC_Order) {
            return $order[0];
        }

        return null;
    }

    /** Fresh copy of the order from the database (not from the runtime / object caches). */
    public function reload(WC_Order $order): ?WC_Order
    {
        $orderId = (int) $order->get_id();

        if (function_exists('clean_post_cache')) {
            clean_post_cache($orderId);
        }

        if (function_exists('wc_get_container') && class_exists(OrderCache::class)) {
            try {
                wc_get_container()->get(OrderCache::class)->remove($orderId);
            } catch (Throwable $e) {
                // order cache not available (older WooCommerce / HPOS cache disabled)
            }
        }

        $fresh = wc_get_order($orderId);

        return $fresh instanceof WC_Order ? $fresh : null;
    }

    /** Meta table of the HPOS orders table, null when it does not exist. */
    private function hposMetaTable(): ?string
    {
        global $wpdb;

        $table = $wpdb->prefix.'wc_orders_meta';

        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

        return $table === $found ? $table : null;
    }
}
