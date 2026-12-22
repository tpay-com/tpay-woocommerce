<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Helpers\OrderPayAccess;
use WC_Order;

/**
 * The order-pay page shows the order total only with the order key of an unpaid order of the current user.
 */
class OrderPayAccessTest extends TestCase
{
    public function testGuestOrderWithValidKey()
    {
        $this->assertTrue(OrderPayAccess::canExpose($this->order(), 'wc_order_testkey', 0));
    }

    /** @dataProvider deniedProvider */
    public function testDenied(WC_Order $order, $key, int $userId)
    {
        $this->assertFalse(OrderPayAccess::canExpose($order, $key, $userId));
    }

    public static function deniedProvider(): array
    {
        $paid = new WC_Order();
        $paid->status = 'processing';
        $owned = new WC_Order();
        $owned->customerId = 7;

        return [
            'no key' => [new WC_Order(), '', 0],
            'null key' => [new WC_Order(), null, 0],
            'array key' => [new WC_Order(), ['wc_order_testkey'], 0],
            'wrong key' => [new WC_Order(), 'wc_order_wrong', 0],
            'paid order' => [$paid, 'wc_order_testkey', 0],
            'other customer' => [$owned, 'wc_order_testkey', 8],
            'customer order, guest request' => [$owned, 'wc_order_testkey', 0],
        ];
    }

    public function testOwnerWithKey()
    {
        $order = $this->order();
        $order->customerId = 7;

        $this->assertTrue(OrderPayAccess::canExpose($order, 'wc_order_testkey', 7));
    }

    private function order(): WC_Order
    {
        return new WC_Order('4321.09', 'PLN');
    }
}
