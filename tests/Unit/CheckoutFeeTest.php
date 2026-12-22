<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * tpay_add_checkout_fee_for_gateway() runs on every calculation of the cart totals. Without a configured fee
 * (the default) it adds no fee and raises no PHP warning.
 */
class CheckoutFeeTest extends TestCase
{
    /** @dataProvider noFeeSettings */
    public function testNoFeeAndNoWarningWhenTheFeeIsNotEnabled(string $setting)
    {
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../Fixtures/checkout_fee_runner.php').' '.escapeshellarg($setting);
        $output = (string) shell_exec($command.' 2>&1');
        $report = json_decode($output, true);

        $this->assertTrue(is_array($report), 'Runner output: '.$output);
        $this->assertSame([], $report['errors']);
        $this->assertSame([], $report['fees']);
    }

    public function noFeeSettings(): array
    {
        return ['disabled' => ['disabled'], 'not configured' => ['-']];
    }
}
