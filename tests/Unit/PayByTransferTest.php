<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Repository\OrderRepository;
use Tpay\Tpay;
use WC_Order;

/**
 * CL-26-018: Tpay::payByTransfer() keeps the transaction id and payment method of the replaced BLIK transaction,
 * so a late BLIK notification completes the order with the transaction that was paid.
 */
class PayByTransferTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['tpay_test_options']);
    }

    public function testReplacedTransactionIsRecordedUnderItsCrc()
    {
        $api = new PayByTransferApiStub();
        $gateway = $this->gateway($api);
        $order = new PayByTransferOrder();
        $order->meta['crc'] = 'crc-blik';

        $result = $gateway->payByTransfer($order);

        $this->assertSame('correct', $result['status']);
        $this->assertSame(
            ['crc-blik' => ['transaction_id' => 'TA-BLIK', 'payment_method' => 'tpayblik', 'payment_method_title' => 'BLIK']],
            $order->meta[OrderRepository::PREVIOUS_TRANSACTIONS_META]
        );
        $this->assertSame('crc-new', $order->meta['crc']);
        $this->assertSame('TA-TRANSFER', $order->transactionId);
        $this->assertSame([['TA-BLIK']], $api->cancelled);
    }

    public function testEarlierReplacedTransactionsAreKept()
    {
        $gateway = $this->gateway(new PayByTransferApiStub());
        $order = new PayByTransferOrder();
        $order->meta['crc'] = 'crc-blik';
        $order->meta[OrderRepository::PREVIOUS_TRANSACTIONS_META] = ['crc-old' => ['transaction_id' => 'TA-OLD']];

        $gateway->payByTransfer($order);

        $this->assertSame(['crc-old', 'crc-blik'], array_keys($order->meta[OrderRepository::PREVIOUS_TRANSACTIONS_META]));
    }

    private function gateway(PayByTransferApiStub $api): Tpay
    {
        $gateway = $this->getMockBuilder(Tpay::class)
            ->disableOriginalConstructor()
            ->setMethods(['createCRC', 'tpay_api', 'gateway_data'])
            ->getMock();
        $gateway->method('createCRC')->willReturn('crc-new');
        $gateway->method('tpay_api')->willReturn($api);
        $gateway->method('gateway_data')->willReturn('Tpay');
        $gateway->gateway_helper = new class () {
            public function payer_data($order, $taxIdField = null): array
            {
                return ['email' => 'payer@example.com', 'name' => 'Payer'];
            }

            public function tpay_logger($message) {}
        };

        return $gateway;
    }
}

class PayByTransferOrder extends WC_Order
{
    public $transactionId = 'TA-BLIK';

    public function __construct()
    {
        parent::__construct('100.00', 'PLN');
        $this->paymentMethod = 'tpayblik';
        $this->meta['blik0'] = 'active';
    }

    public function get_transaction_id()
    {
        return $this->transactionId;
    }

    public function set_transaction_id($id)
    {
        $this->transactionId = $id;
    }

    public function get_payment_method_title()
    {
        return 'BLIK';
    }

    public function set_payment_method($method)
    {
        $this->paymentMethod = $method;
    }

    public function add_meta_data($key, $value)
    {
        $this->calls[] = ['add_meta_data', [$key, $value]];
    }
}

class PayByTransferApiStub
{
    public $cancelled = [];

    public function transactions()
    {
        return $this;
    }

    public function createTransaction(array $data): array
    {
        return ['transactionId' => 'TA-TRANSFER', 'transactionPaymentUrl' => 'https://secure.sandbox.tpay.com/?title=TR-X'];
    }

    public function cancelTransaction($transactionId)
    {
        $this->cancelled[] = [$transactionId];
    }
}
