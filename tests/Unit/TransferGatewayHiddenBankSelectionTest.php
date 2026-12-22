<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tpay\Tpay;
use WC_Order;

/**
 * Bank transfer gateway with the option "hide bank selection": the customer chooses the bank on the Tpay page, so no
 * channel is sent and the payment starts without a PHP warning (warnings are turned into exceptions by PHPUnit).
 */
class TransferGatewayHiddenBankSelectionTest extends TestCase
{
    /** @var int */
    private $errorReporting;

    protected function setUp(): void
    {
        // PHP 7 reports no notices (e.g. an undefined variable) with its default settings
        $this->errorReporting = error_reporting(E_ALL);
    }

    protected function tearDown(): void
    {
        error_reporting($this->errorReporting);
        unset($GLOBALS['tpay_test_notices']);
    }

    public function testPaymentWithHiddenBankSelectionStartsWithoutChannel()
    {
        $gateway = $this->getMockBuilder(Tpay::class)
            ->disableOriginalConstructor()
            ->setMethods(['createCRC', 'set_payment_data', 'process_transaction'])
            ->getMock();
        $hideBankSelection = new ReflectionProperty(Tpay::class, 'hide_bank_selection');
        $hideBankSelection->setAccessible(true);
        $hideBankSelection->setValue($gateway, true);

        $gateway->method('createCRC')->willReturn('crc');
        $gateway->expects($this->once())->method('set_payment_data')->with($this->isInstanceOf(WC_Order::class), null);
        $gateway->expects($this->once())->method('process_transaction')->willReturn(['result' => 'error']);

        $this->assertSame(['result' => 'failure'], $gateway->process_payment(5));
        $this->assertSame([['error', 'Payment error']], $GLOBALS['tpay_test_notices']);
    }
}
