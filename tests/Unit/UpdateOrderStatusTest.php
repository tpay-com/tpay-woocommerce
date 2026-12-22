<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use stdClass;
use Tpay\Ipn\UpdateOrderStatus;
use Tpay\OpenApi\Model\Objects\NotificationBody\BasicPayment;
use Tpay\OpenApi\Utilities\Logger;
use Tpay\OpenApi\Utilities\TpayException;
use WC_Order;

/**
 * Rejected notifications must throw (=> HTTP 400 from gateway_ipn) and leave the order untouched.
 */
class UpdateOrderStatusTest extends TestCase
{
    /** Marker for notification(): the field is not sent at all (as when Tpay omits tr_currency). */
    private const NOT_SENT = '__not_sent__';

    /** @dataProvider rejectedProvider */
    public function testRejectedNotificationLeavesOrderUnchanged(array $fields, string $expectedMessage)
    {
        $this->requireSdk();
        $order = new WC_Order('100.00', 'PLN');
        $logger = new LoggerSpy();

        try {
            $this->handler($order, $logger)->handle($this->notification($fields));
            $this->fail('Notification should have been rejected');
        } catch (TpayException $e) {
            $this->assertStringContainsStringCompat($expectedMessage, $e->getMessage());
        }

        $this->assertSame([], $order->calls, 'Order must not be changed by a rejected notification');
        $this->assertCount(1, $logger->logs);
        $this->assertStringContainsStringCompat('Odrzucono powiadomienie Tpay', $logger->logs[0]);
        $this->assertStringNotContainsStringCompat(str_repeat('a', 32), $logger->logs[0]);
    }

    public static function rejectedProvider(): array
    {
        return [
            'tr_paid 1 grosz less' => [['tr_paid' => 99.99], 'Payment not accepted: amount_mismatch'],
            'tr_paid 1 grosz more' => [['tr_paid' => 100.01], 'Payment not accepted: amount_mismatch'],
            'underpayment 1.00' => [['tr_paid' => 1.0], 'Payment not accepted: amount_mismatch'],
            'surcharge' => [['tr_paid' => 1.0, 'tr_error' => 'surcharge'], 'Payment not accepted: tr_error'],
            'surcharge with equal tr_paid' => [['tr_error' => 'surcharge'], 'Payment not accepted: tr_error'],
            'overpay' => [['tr_paid' => 120.0, 'tr_error' => 'overpay'], 'Payment not accepted: tr_error'],
            'different currency' => [['tr_currency' => 'EUR'], 'Order currency mismatch'],
            'numeric currency code' => [['tr_currency' => '985'], 'Order currency mismatch'],
            'tr_amount differs' => [['tr_amount' => 1.0, 'tr_paid' => 1.0], 'Order amount mismatch'],
            'tr_status PAID' => [['tr_status' => 'PAID'], 'Unknown notification status'],
        ];
    }

    /**
     * tr_currency is optional in Tpay notifications (https://docs-api.tpay.com/en/webhooks/): missing / empty = PLN,
     * so a PLN order is completed.
     *
     * @dataProvider missingCurrencyProvider
     */
    public function testMissingCurrencyIsPlnForPlnOrder($trCurrency)
    {
        $this->requireSdk();
        $order = new WC_Order('100.00', 'PLN');
        $logger = new LoggerSpy();

        $this->handler($order, $logger)->handle($this->notification(['tr_currency' => $trCurrency]));

        $this->assertSame(['payment_complete', 'update_meta_data', 'update_meta_data', 'update_status'], $order->calledMethods());
        foreach ($logger->logs as $log) {
            $this->assertStringNotContainsStringCompat('Odrzucono powiadomienie Tpay', $log);
        }
    }

    /**
     * Missing / empty tr_currency = PLN, so an order in another currency is rejected and left unchanged.
     *
     * @dataProvider missingCurrencyProvider
     */
    public function testMissingCurrencyIsRejectedForOtherOrderCurrency($trCurrency)
    {
        $this->requireSdk();

        foreach (['TRUE', 'CHARGEBACK'] as $status) {
            $order = new WC_Order('100.00', 'EUR');
            $logger = new LoggerSpy();

            try {
                $this->handler($order, $logger)->handle(
                    $this->notification(['tr_currency' => $trCurrency, 'tr_status' => $status])
                );
                $this->fail('Notification should have been rejected ('.$status.')');
            } catch (TpayException $e) {
                $this->assertStringContainsStringCompat('Order currency mismatch', $e->getMessage());
            }

            $this->assertSame([], $order->calls, 'Order must not be changed by a rejected notification');
            $this->assertCount(1, $logger->logs);
            $this->assertStringContainsStringCompat('currency_mismatch', $logger->logs[0]);
        }
    }

    public static function missingCurrencyProvider(): array
    {
        return [
            'field not sent' => [self::NOT_SENT],
            'null' => [null],
            'empty' => [''],
        ];
    }

    /** A present tr_currency must still equal the order currency, also for an order in another currency. */
    public function testPresentCurrencyMustMatchOrderCurrency()
    {
        $this->requireSdk();

        foreach ([['PLN', 'EUR'], ['EUR', 'EUR'], ['EUR', 'PLN']] as $case) {
            [$trCurrency, $orderCurrency] = $case;
            $order = new WC_Order('100.00', $orderCurrency);

            try {
                $this->handler($order, new LoggerSpy())->handle($this->notification(['tr_currency' => $trCurrency]));
                $this->fail(sprintf('Notification %s for %s order should have been rejected', $trCurrency, $orderCurrency));
            } catch (TpayException $e) {
                $this->assertStringContainsStringCompat('Order currency mismatch', $e->getMessage());
            }

            $this->assertSame([], $order->calls);
        }
    }

    public function testChargebackWithoutCurrencyRefundsPaidPlnOrder()
    {
        $this->requireSdk();
        $order = $this->paidOrder('completed');

        $this->handler($order, new LoggerSpy())->handle(
            $this->notification(['tr_status' => 'CHARGEBACK', 'tr_currency' => self::NOT_SENT])
        );

        $this->assertSame([['update_status', ['refunded', '']]], $order->calls);
    }

    public function testCorrectNotificationIsNotRejectedByValidation()
    {
        $this->requireSdk();
        $order = new WC_Order('100.00', 'PLN');
        $handler = $this->getMockBuilder(UpdateOrderStatus::class)
            ->setConstructorArgs([new LoggerSpy(), new stdClass(), new OrderRepositoryStub($order), null, new OrderLockStub()])
            ->setMethods(['completeOrder'])
            ->getMock();
        $handler->expects($this->once())->method('completeOrder')->with($order);

        $handler->handle($this->notification([]));
    }

    /** A repeated TRUE for an already paid order does not change it (no payment_complete(), update_status(), notes). */
    public function testRetriedTrueForPaidOrderIsIdempotent()
    {
        $this->requireSdk();
        $order = $this->paidOrder('completed');
        $order->meta[UpdateOrderStatus::PAID_TR_ID_META] = 'TR-ABC-123';

        $this->handler($order, new LoggerSpy(), $lock = new OrderLockStub())->handle($this->notification([]));

        $this->assertSame([], $order->calls);
        $this->assertSame('completed', $order->status);
        $this->assertSame([['acquire', 123, UpdateOrderStatus::LOCK_TIMEOUT], ['release', 123]], $lock->calls);
    }

    /** TRUE after a refund / chargeback does not change the status. */
    public function testReplayedTrueDoesNotRollBackRefundedOrder()
    {
        $this->requireSdk();
        $order = $this->paidOrder('refunded');
        $order->meta[UpdateOrderStatus::PAID_TR_ID_META] = 'TR-ABC-123';

        $this->handler($order, new LoggerSpy())->handle($this->notification([]));

        $this->assertSame([], $order->calls);
        $this->assertSame('refunded', $order->status);
    }

    /** Paid earlier, cancelled by staff later: the old confirmation must not reopen it. */
    public function testReplayedTrueDoesNotReopenCancelledPaidOrder()
    {
        $this->requireSdk();
        $order = $this->paidOrder('cancelled');
        $order->meta[UpdateOrderStatus::PAID_TR_ID_META] = 'TR-ABC-123';

        $this->handler($order, new LoggerSpy())->handle($this->notification([]));

        $this->assertSame([], $order->calls);
        $this->assertSame('cancelled', $order->status);
    }

    /** A different transaction confirmed for a settled order: one note for staff (double payment), once per tr_id. */
    public function testOtherTransactionForSettledOrderAddsOneNote()
    {
        $this->requireSdk();
        $order = $this->paidOrder('refunded');
        $order->meta[UpdateOrderStatus::PAID_TR_ID_META] = 'TR-OTHER';

        $this->handler($order, new LoggerSpy())->handle($this->notification([]));
        $this->assertSame(['update_meta_data', 'add_order_note', 'save'], $order->calledMethods());
        $this->assertNotContains('update_status', $order->calledMethods());

        $order->calls = [];
        $this->handler($order, new LoggerSpy())->handle($this->notification([]));
        $this->assertSame([], $order->calls, 'The note is added only once per tr_id');
        $this->assertSame('refunded', $order->status);
    }

    /** The decision is taken on a fresh read made under the lock. */
    public function testOrderPaidByParallelNotificationIsNotCompletedAgain()
    {
        $this->requireSdk();
        $stale = new WC_Order('100.00', 'PLN');
        $fresh = $this->paidOrder('processing');
        $fresh->meta[UpdateOrderStatus::PAID_TR_ID_META] = 'TR-ABC-123';

        $handler = new UpdateOrderStatus(new LoggerSpy(), new stdClass(), new OrderRepositoryStub($stale, $fresh), null, new OrderLockStub());
        $handler->handle($this->notification([]));

        $this->assertSame([], $stale->calls);
        $this->assertSame([], $fresh->calls);
    }

    /** When the order lock cannot be obtained the notification is rejected (Tpay retries), order untouched. */
    public function testNotificationIsRejectedWhenOrderIsLocked()
    {
        $this->requireSdk();
        $order = new WC_Order('100.00', 'PLN');
        $lock = new OrderLockStub(false);

        try {
            $this->handler($order, new LoggerSpy(), $lock)->handle($this->notification([]));
            $this->fail('Notification should have been rejected');
        } catch (TpayException $e) {
            $this->assertStringContainsStringCompat('already being processed', $e->getMessage());
        }

        $this->assertSame([], $order->calls);
        $this->assertSame('pending', $order->status);
    }

    public function testPendingOrderIsCompletedOnceAndLockIsReleased()
    {
        $this->requireSdk();
        $order = new WC_Order('100.00', 'PLN');
        $lock = new OrderLockStub();

        $this->handler($order, new LoggerSpy(), $lock)->handle($this->notification([]));

        $this->assertSame(['payment_complete', 'update_meta_data', 'update_meta_data', 'update_status'], $order->calledMethods());
        $this->assertSame('TR-ABC-123', $order->meta[UpdateOrderStatus::PAID_TR_ID_META]);
        $this->assertSame('crc-1', $order->meta[UpdateOrderStatus::PAID_CRC_META]);
        $this->assertSame(['payment_complete', ['TR-TEST']], $order->calls[0]);
        $this->assertSame([['acquire', 123, UpdateOrderStatus::LOCK_TIMEOUT], ['release', 123]], $lock->calls);
    }

    /** A never paid order cancelled automatically (unpaid timeout) still accepts a late payment. */
    public function testLatePaymentCompletesNeverPaidCancelledOrder()
    {
        $this->requireSdk();
        $order = new WC_Order('100.00', 'PLN');
        $order->status = 'cancelled';

        $this->handler($order, new LoggerSpy())->handle($this->notification([]));

        $this->assertSame(['payment_complete', 'update_meta_data', 'update_meta_data', 'update_status'], $order->calledMethods());
    }

    /**
     * payment_complete() changes nothing for a status outside "woocommerce_valid_order_statuses_for_payment_complete"
     * but still returns true: the status is checked before, and update_status() does not force it.
     */
    public function testStatusIsNotForcedWhenPaymentCompleteRefuses()
    {
        $this->requireSdk();
        $order = new WC_Order('100.00', 'PLN');
        $order->status = 'checkout-draft';
        $lock = new OrderLockStub();

        try {
            $this->handler($order, new LoggerSpy(), $lock)->handle($this->notification([]));
            $this->fail('Notification should have been rejected');
        } catch (TpayException $e) {
            $this->assertStringContainsStringCompat('cannot be completed', $e->getMessage());
        }

        $this->assertSame([], $order->calledMethods());
        $this->assertSame('checkout-draft', $order->status);
        $this->assertSame(['release', 123], end($lock->calls), 'Lock is released also on errors');
    }

    public function testChargebackForRefundedOrderIsIdempotent()
    {
        $this->requireSdk();
        $order = $this->paidOrder('refunded');

        $this->handler($order, new LoggerSpy())->handle($this->notification(['tr_status' => 'CHARGEBACK']));

        $this->assertSame([], $order->calls);
    }

    public function testChargebackRefundsPaidOrder()
    {
        $this->requireSdk();
        $order = $this->paidOrder('completed');

        $this->handler($order, new LoggerSpy())->handle($this->notification(['tr_status' => 'CHARGEBACK']));

        $this->assertSame([['update_status', ['refunded', '']]], $order->calls);
    }

    /** The statuses valid for payment complete come from the WooCommerce filter. */
    public function testValidStatusesForPaymentCompleteFilterIsApplied()
    {
        $this->requireSdk();
        $GLOBALS['tpay_test_filters']['woocommerce_valid_order_statuses_for_payment_complete'] = static function ($statuses) {
            return array_values(array_diff($statuses, ['cancelled']));
        };
        $order = new WC_Order('100.00', 'PLN');
        $order->status = 'cancelled';

        try {
            $this->handler($order, new LoggerSpy())->handle($this->notification([]));
            $this->fail('Notification should have been rejected');
        } catch (TpayException $e) {
            $this->assertStringContainsStringCompat('cannot be completed', $e->getMessage());
        } finally {
            unset($GLOBALS['tpay_test_filters']);
        }

        $this->assertSame([], $order->calls);
    }

    /**
     * CL-26-018: BLIK level 0 replaced by a bank transfer (Tpay::payByTransfer()), then the BLIK payment is confirmed:
     * the order is completed with the BLIK transaction id and payment method, not with the unpaid transfer.
     */
    public function testLateNotificationOfReplacedBlikTransactionRestoresItsTransaction()
    {
        $this->requireSdk();
        $order = new WC_Order('100.00', 'PLN');
        $order->meta['crc'] = 'crc-transfer';
        $order->meta['_tpay_previous_transactions'] = [
            'crc-1' => ['transaction_id' => 'TA-BLIK', 'payment_method' => 'tpayblik', 'payment_method_title' => 'BLIK'],
        ];

        $this->handler($order, new LoggerSpy())->handle($this->notification(['tr_crc' => 'crc-1']));

        $this->assertSame(
            ['set_payment_method', 'set_payment_method_title', 'payment_complete', 'update_meta_data', 'update_meta_data', 'update_status'],
            $order->calledMethods()
        );
        $this->assertSame(['tpayblik'], $order->calls[0][1]);
        $this->assertSame(['payment_complete', ['TA-BLIK']], $order->calls[2]);
        $this->assertSame('crc-1', $order->meta[UpdateOrderStatus::PAID_CRC_META]);
        $this->assertSame('crc-transfer', $order->meta['crc'], 'the transfer CRC stays: its notification still finds the order');
    }

    /** A notification of the current transaction keeps the current transaction id. */
    public function testNotificationOfCurrentTransactionKeepsTransactionId()
    {
        $this->requireSdk();
        $order = new WC_Order('100.00', 'PLN');
        $order->meta['crc'] = 'crc-1';
        $order->meta['_tpay_previous_transactions'] = ['crc-0' => ['transaction_id' => 'TA-BLIK', 'payment_method' => 'tpayblik']];

        $this->handler($order, new LoggerSpy())->handle($this->notification(['tr_crc' => 'crc-1']));

        $this->assertSame(['payment_complete', ['TR-TEST']], $order->calls[0]);
        $this->assertNotContains('set_payment_method', $order->calledMethods());
    }

    /**
     * B4: CHARGEBACK of a transaction that did not pay the order (refund of a duplicate payment) does not mark the
     * order refunded; one note per tr_id.
     */
    public function testChargebackOfDuplicatePaymentDoesNotRefundOrder()
    {
        $this->requireSdk();
        $order = $this->paidOrder('processing');
        $order->meta[UpdateOrderStatus::PAID_CRC_META] = 'crc-transfer';

        $this->handler($order, new LoggerSpy())->handle($this->notification(['tr_status' => 'CHARGEBACK', 'tr_crc' => 'crc-1']));

        $this->assertSame(['update_meta_data', 'add_order_note', 'save'], $order->calledMethods());
        $this->assertSame('processing', $order->status);

        $order->calls = [];
        $this->handler($order, new LoggerSpy())->handle($this->notification(['tr_status' => 'CHARGEBACK', 'tr_crc' => 'crc-1']));
        $this->assertSame([], $order->calls, 'The note is added only once per tr_id');
    }

    /** CHARGEBACK of the paying transaction (recorded paid CRC, or the current CRC for older orders) refunds the order. */
    public function testChargebackOfPayingTransactionRefundsOrder()
    {
        $this->requireSdk();
        $order = $this->paidOrder('processing');
        $order->meta['crc'] = 'crc-transfer';
        $order->meta[UpdateOrderStatus::PAID_CRC_META] = 'crc-1';

        $this->handler($order, new LoggerSpy())->handle($this->notification(['tr_status' => 'CHARGEBACK', 'tr_crc' => 'crc-1']));

        $this->assertSame([['update_status', ['refunded', '']]], $order->calls);

        $legacy = $this->paidOrder('processing');
        unset($legacy->meta['crc']);
        $legacy->meta['_crc'] = 'crc-1';
        $this->handler($legacy, new LoggerSpy())->handle($this->notification(['tr_status' => 'CHARGEBACK', 'tr_crc' => 'crc-1']));
        $this->assertSame([['update_status', ['refunded', '']]], $legacy->calls);
    }

    private function paidOrder(string $status): WC_Order
    {
        $order = new WC_Order('100.00', 'PLN');
        $order->status = $status;
        $order->datePaid = '2026-01-01';
        $order->meta['crc'] = 'crc-1';

        return $order;
    }

    private function handler(WC_Order $order, LoggerSpy $logger, ?OrderLockStub $lock = null): UpdateOrderStatus
    {
        return new UpdateOrderStatus($logger, new stdClass(), new OrderRepositoryStub($order), null, $lock ?: new OrderLockStub());
    }

    private function notification(array $overrides): BasicPayment
    {
        $values = array_merge([
            'id' => 1010,
            'tr_id' => 'TR-ABC-123',
            'tr_crc' => 'crc-1',
            'tr_amount' => 100.0,
            'tr_paid' => 100.0,
            'tr_status' => 'TRUE',
            'tr_error' => 'none',
            'tr_currency' => 'PLN',
            'md5sum' => str_repeat('a', 32),
            'test_mode' => 0,
        ], $overrides);

        $notification = new BasicPayment();
        foreach ($values as $name => $value) {
            if (self::NOT_SENT === $value) {
                continue;
            }
            if (null === $value) {
                $notification->{$name} = null;
                continue;
            }
            $notification->{$name}->setValue($value);
        }

        return $notification;
    }

    private function requireSdk()
    {
        if (!class_exists(BasicPayment::class) || !interface_exists('Psr\Log\LoggerInterface')) {
            $this->markTestSkipped('tpay-openapi-php / psr/log not available (composer install or TPAY_SDK_SRC / PSR_LOG_SRC)');
        }
        Logger::disableLogging();
    }

    private function assertStringContainsStringCompat(string $needle, string $haystack)
    {
        $this->assertTrue(false !== strpos($haystack, $needle), sprintf('"%s" not found in "%s"', $needle, $haystack));
    }

    private function assertStringNotContainsStringCompat(string $needle, string $haystack)
    {
        $this->assertTrue(false === strpos($haystack, $needle), sprintf('"%s" found in "%s"', $needle, $haystack));
    }
}

class LoggerSpy
{
    public $logs = [];

    public function tpay_logger($log)
    {
        $this->logs[] = $log;
    }
}

class OrderRepositoryStub
{
    private $order;
    private $fresh;

    /** @param null|WC_Order $fresh order returned by reload() (state written by a parallel request) */
    public function __construct(WC_Order $order, ?WC_Order $fresh = null)
    {
        $this->order = $order;
        $this->fresh = $fresh;
    }

    public function orderByCrc(string $crc)
    {
        return $this->order;
    }

    public function reload(WC_Order $order)
    {
        return $this->fresh ?: $order;
    }
}

class OrderLockStub
{
    public $calls = [];
    private $result;

    public function __construct(bool $result = true)
    {
        $this->result = $result;
    }

    public function acquire(string $scope, int $orderId, int $timeout = 0): bool
    {
        $this->calls[] = ['acquire', $orderId, $timeout];

        return $this->result;
    }

    public function release(string $scope, int $orderId): void
    {
        $this->calls[] = ['release', $orderId];
    }
}
