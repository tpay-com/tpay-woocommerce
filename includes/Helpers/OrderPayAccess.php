<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

use WC_Order;

/**
 * Order data on the "order-pay" page requires the order key of an unpaid order of the current user (or a guest order).
 */
class OrderPayAccess
{
    /** @param mixed $orderKey value of $_GET['key'] */
    public static function canExpose(WC_Order $order, $orderKey, int $currentUserId): bool
    {
        if (!is_string($orderKey) || '' === $orderKey || !hash_equals((string) $order->get_order_key(), $orderKey)) {
            return false;
        }

        if (!$order->needs_payment()) {
            return false;
        }

        $customerId = (int) $order->get_customer_id();

        return 0 === $customerId || $customerId === $currentUserId;
    }
}
