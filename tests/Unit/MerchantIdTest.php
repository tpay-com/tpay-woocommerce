<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Helpers\MerchantId;

class MerchantIdTest extends TestCase
{
    /** @dataProvider provider */
    public function testNormalizeSanitize($input, ?int $normalized, bool $invalidInput)
    {
        $this->assertSame($normalized, MerchantId::normalize($input));
        $this->assertSame(null === $normalized ? '' : (string) $normalized, MerchantId::sanitize($input));
        $this->assertSame($invalidInput, MerchantId::isInvalidInput($input));
    }

    public static function provider(): array
    {
        return [
            ['1010', 1010, false],
            [' 1010 ', 1010, false],
            [1010, 1010, false],
            ['01024', 1024, false],
            ['', null, false],
            ['   ', null, false],
            [null, null, false],
            [false, null, true],
            ['0', null, true],
            ['000', null, true],
            [0, null, true],
            [-5, null, true],
            ['-5', null, true],
            ['10.5', null, true],
            ['1e3', null, true],
            ['abc', null, true],
            ['1010-abcdef', null, true],
            ['<script>', null, true],
            [10.0, null, true],
            ['1234567890123456789', null, true],
        ];
    }
}
