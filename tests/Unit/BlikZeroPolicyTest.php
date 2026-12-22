<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Helpers\BlikZeroPolicy;
use WC_Order;

/**
 * BLIK level 0 thank you page: status polling, attempt limit, switching to a bank transfer.
 */
class BlikZeroPolicyTest extends TestCase
{
    public function testStatusFromTransaction()
    {
        $this->assertSame('correct', BlikZeroPolicy::statusFromTransaction(['status' => 'correct'], 0));
        $this->assertSame('pending', BlikZeroPolicy::statusFromTransaction($this->tx('pending', 0), 0));
        $this->assertSame('pending', BlikZeroPolicy::statusFromTransaction($this->tx('paid', 0), 0));
        // the checkout code failed
        $this->assertSame('error', BlikZeroPolicy::statusFromTransaction($this->tx('pending', 1), 0));
        // a new code was sent after the failed one: still waiting for it
        $this->assertSame('pending', BlikZeroPolicy::statusFromTransaction($this->tx('pending', 1), 1));
        $this->assertSame('error', BlikZeroPolicy::statusFromTransaction($this->tx('pending', 2), 1));
        $this->assertSame('error', BlikZeroPolicy::statusFromTransaction(['status' => 'error'], 0));
        $this->assertSame('error', BlikZeroPolicy::statusFromTransaction([], 0));
        $this->assertSame('pending', BlikZeroPolicy::statusFromTransaction(['status' => 'pending', 'payments' => 'x'], 0));
    }

    public function testStatusWithoutApiCall()
    {
        $now = 1000000;
        $paid = $this->blikOrder();
        $paid->status = 'processing';
        $this->assertSame('correct', BlikZeroPolicy::statusWithoutApi($paid, $now));

        $refunded = $this->blikOrder();
        $refunded->status = 'refunded';
        $refunded->datePaid = 'yesterday';
        $this->assertSame('correct', BlikZeroPolicy::statusWithoutApi($refunded, $now));

        $other = $this->blikOrder();
        $other->paymentMethod = 'tpaypbl';
        $this->assertSame('error', BlikZeroPolicy::statusWithoutApi($other, $now));

        $failedCode = $this->blikOrder($now);
        $failedCode->meta[BlikZeroPolicy::META_LAST_PAY_FAILED] = 'yes';
        $this->assertSame('error', BlikZeroPolicy::statusWithoutApi($failedCode, $now));

        $expired = $this->blikOrder($now - BlikZeroPolicy::STATUS_WINDOW - 1);
        $this->assertSame('error', BlikZeroPolicy::statusWithoutApi($expired, $now), 'API is not polled forever');

        $this->assertNull(BlikZeroPolicy::statusWithoutApi($this->blikOrder($now - 10), $now), 'API has to be asked');
    }

    public function testRepayAttemptsAreLimitedServerSide()
    {
        $order = $this->blikOrder();
        $this->assertSame(BlikZeroPolicy::MAX_REPAY_ATTEMPTS, BlikZeroPolicy::repayAttemptsLeft($order));

        $order->meta[BlikZeroPolicy::META_REPAY_COUNT] = BlikZeroPolicy::MAX_REPAY_ATTEMPTS;
        $this->assertSame(0, BlikZeroPolicy::repayAttemptsLeft($order));

        $order->meta[BlikZeroPolicy::META_REPAY_COUNT] = 999999;
        $this->assertSame(0, BlikZeroPolicy::repayAttemptsLeft($order));
    }

    /** @dataProvider payByTransferProvider */
    public function testCanPayByTransfer(callable $prepare, bool $transferEnabled, bool $expected)
    {
        $order = $this->blikOrder();
        $prepare($order);

        $this->assertSame($expected, BlikZeroPolicy::canPayByTransfer($order, $transferEnabled));
    }

    public static function payByTransferProvider(): array
    {
        $noop = static function () {};

        return [
            'unpaid BLIK0 order' => [$noop, true, true],
            'transfer gateway disabled' => [$noop, false, false],
            'processing' => [static function (WC_Order $o) { $o->status = 'processing'; }, true, false],
            'completed' => [static function (WC_Order $o) { $o->status = 'completed'; }, true, false],
            'refunded' => [static function (WC_Order $o) {
                $o->status = 'refunded';
                $o->datePaid = 'x';
            }, true, false],
            'cancelled' => [static function (WC_Order $o) { $o->status = 'cancelled'; }, true, false],
            'paid earlier, now on-hold' => [static function (WC_Order $o) {
                $o->status = 'on-hold';
                $o->datePaid = 'x';
            }, true, false],
            'not BLIK' => [static function (WC_Order $o) { $o->paymentMethod = 'tpaypbl'; }, true, false],
            'BLIK without level 0' => [static function (WC_Order $o) { $o->meta['blik0'] = ''; }, true, false],
        ];
    }

    /** No sleeping / client-side counters in the request handlers. */
    public function testNoServerSideWaitingInBlikHandlers()
    {
        $root = __DIR__.'/../../';

        foreach (['includes/TpayBlik.php', 'tpay-functions.php'] as $file) {
            $source = (string) file_get_contents($root.$file);
            $this->assertSame(0, preg_match('/\b(u?sleep|time_nanosleep)\s*\(/', $source), $file);
            $this->assertFalse(strpos($source, 'transactionCounter'), $file);
        }
    }

    private function blikOrder(?int $lastPayAt = null): WC_Order
    {
        $order = new WC_Order();
        $order->paymentMethod = 'tpayblik';
        $order->meta['blik0'] = 'active';

        if (null !== $lastPayAt) {
            $order->meta[BlikZeroPolicy::META_LAST_PAY_AT] = $lastPayAt;
        }

        return $order;
    }

    private function tx(string $status, int $errors): array
    {
        $attempts = [['paymentErrorCode' => '']];

        for ($i = 0; $i < $errors; $i++) {
            $attempts[] = ['paymentErrorCode' => 'BLIK_ERR'];
        }

        return ['status' => $status, 'payments' => ['attempts' => $attempts]];
    }
}
