<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Ipn\PaymentVerifier;

class PaymentVerifierTest extends TestCase
{
    /** @dataProvider verifyProvider */
    public function testVerify($trError, $trPaid, $amountDue, string $expected)
    {
        $this->assertSame($expected, (new PaymentVerifier())->verify($trError, $trPaid, $amountDue));
    }

    public static function verifyProvider(): array
    {
        return [
            // exact amount -> paid
            'equal, string total' => ['none', 100.0, '100.00', PaymentVerifier::RESULT_PAID],
            'equal, float total' => ['none', 500.0, 500.0, PaymentVerifier::RESULT_PAID],
            'equal, int paid' => ['none', 100, '100.00', PaymentVerifier::RESULT_PAID],
            'float noise 0.1+0.2' => ['none', 0.1 + 0.2, '0.30', PaymentVerifier::RESULT_PAID],
            'float noise 0.29' => ['none', 0.29, '0.29', PaymentVerifier::RESULT_PAID],
            'float noise 19.99' => ['none', 19.99, '19.99', PaymentVerifier::RESULT_PAID],
            'large amount' => ['none', 8000.0, '8000.00', PaymentVerifier::RESULT_PAID],
            'total with 1 decimal' => ['none', 99.9, '99.9', PaymentVerifier::RESULT_PAID],
            // any difference -> rejected
            'underpayment 1.00 of 100.00' => ['none', 1.0, '100.00', PaymentVerifier::RESULT_AMOUNT_MISMATCH],
            'one grosz less' => ['none', 99.99, '100.00', PaymentVerifier::RESULT_AMOUNT_MISMATCH],
            'one grosz more' => ['none', 100.01, '100.00', PaymentVerifier::RESULT_AMOUNT_MISMATCH],
            'overpayment 150.00 of 100.00' => ['none', 150.0, '100.00', PaymentVerifier::RESULT_AMOUNT_MISMATCH],
            'sub-grosz less (99.995)' => ['none', 99.995, '100.00', PaymentVerifier::RESULT_AMOUNT_MISMATCH],
            'sub-grosz more (100.001)' => ['none', 100.001, '100.00', PaymentVerifier::RESULT_AMOUNT_MISMATCH],
            'order total with sub-grosz part' => ['none', 100.0, '100.001', PaymentVerifier::RESULT_AMOUNT_MISMATCH],
            'zero paid' => ['none', 0.0, '100.00', PaymentVerifier::RESULT_AMOUNT_MISMATCH],
            // tr_error other than 'none' -> rejected, whatever the amount
            'surcharge (card scenario)' => ['surcharge', 1.0, '500.00', PaymentVerifier::RESULT_TR_ERROR],
            'surcharge with equal tr_paid' => ['surcharge', 100.0, '100.00', PaymentVerifier::RESULT_TR_ERROR],
            'overpay' => ['overpay', 120.0, '100.00', PaymentVerifier::RESULT_TR_ERROR],
            'overpay with equal tr_paid' => ['overpay', 100.0, '100.00', PaymentVerifier::RESULT_TR_ERROR],
            'missing tr_error' => [null, 100.0, '100.00', PaymentVerifier::RESULT_TR_ERROR],
            'unknown tr_error' => ['other', 100.0, '100.00', PaymentVerifier::RESULT_TR_ERROR],
            'tr_error uppercase' => ['NONE', 100.0, '100.00', PaymentVerifier::RESULT_TR_ERROR],
            // malformed data -> rejected
            'missing tr_paid' => ['none', null, '100.00', PaymentVerifier::RESULT_INVALID],
            'negative tr_paid' => ['none', -100.0, '100.00', PaymentVerifier::RESULT_INVALID],
            'NAN tr_paid' => ['none', NAN, '100.00', PaymentVerifier::RESULT_INVALID],
            'INF tr_paid' => ['none', INF, '100.00', PaymentVerifier::RESULT_INVALID],
            'string with comma' => ['none', '100,00', '100.00', PaymentVerifier::RESULT_INVALID],
            'bool tr_paid' => ['none', true, '100.00', PaymentVerifier::RESULT_INVALID],
            'zero order total' => ['none', 0.0, '0.00', PaymentVerifier::RESULT_INVALID],
            'invalid order total' => ['none', 100.0, 'abc', PaymentVerifier::RESULT_INVALID],
        ];
    }

    /** @dataProvider currencyProvider */
    public function testCurrencyMatches($trCurrency, $orderCurrency, bool $expected)
    {
        $this->assertSame($expected, PaymentVerifier::currencyMatches($trCurrency, $orderCurrency));
    }

    public static function currencyProvider(): array
    {
        return [
            ['PLN', 'PLN', true],
            [' pln ', 'PLN', true],
            // tr_currency is optional in Tpay notifications: missing / empty = PLN
            'missing = PLN, PLN order' => [null, 'PLN', true],
            'empty = PLN, PLN order' => ['', 'PLN', true],
            'blank = PLN, PLN order' => ['   ', 'PLN', true],
            'missing = PLN, lowercase PLN order' => [null, 'pln', true],
            'missing, EUR order' => [null, 'EUR', false],
            'empty, EUR order' => ['', 'EUR', false],
            'blank, USD order' => ['   ', 'USD', false],
            'missing, no order currency' => [null, null, false],
            'missing, empty order currency' => [null, '', false],
            // present tr_currency must equal the order currency (PLN)
            ['EUR', 'PLN', false],
            ['EUR', 'EUR', false],
            ['PLN', 'EUR', false],
            ['985', 'PLN', false],
            [985, 'PLN', false],
            [false, 'PLN', false],
            [[], 'PLN', false],
            ['PLN', null, false],
        ];
    }

    /** @dataProvider minorUnitsProvider */
    public function testToMinorUnits($value, bool $roundUp, ?int $expected)
    {
        $this->assertSame($expected, PaymentVerifier::toMinorUnits($value, $roundUp));
    }

    public static function minorUnitsProvider(): array
    {
        return [
            ['100.00', false, 10000],
            ['100', false, 10000],
            ['100.5', false, 10050],
            [' 1.00 ', false, 100],
            [0.29, false, 29],
            [0.29, true, 29],
            [1.005, false, 100],
            [1.005, true, 101],
            ['1.0000001', true, 101],
            ['1.0000001', false, 100],
            ['1.990000', true, 199],
            [7, false, 700],
            ['-1.00', false, null],
            ['1e3', false, null],
            ['', false, null],
            ['.50', false, null],
            ['12345678901234', false, null],
            [[], false, null],
        ];
    }

    public function testAmountsEqual()
    {
        $this->assertTrue(PaymentVerifier::amountsEqual('100.00', 100.0));
        $this->assertTrue(PaymentVerifier::amountsEqual(19.99, '19.99'));
        $this->assertTrue(PaymentVerifier::amountsEqual(0.1 + 0.2, '0.30'));
        $this->assertFalse(PaymentVerifier::amountsEqual('100.00', 99.99));
        $this->assertFalse(PaymentVerifier::amountsEqual('100.00', 100.01));
        $this->assertFalse(PaymentVerifier::amountsEqual('100.00', 99.995));
        $this->assertFalse(PaymentVerifier::amountsEqual('100.00', 100.004));
        $this->assertFalse(PaymentVerifier::amountsEqual('100.00', null));
    }
}
