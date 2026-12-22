<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Ipn\UpdateBlikAlias;

class UpdateBlikAliasTest extends TestCase
{
    /** @dataProvider provider */
    public function testUserIdFromAlias($alias, ?int $expected)
    {
        $this->assertSame($expected, UpdateBlikAlias::userIdFromAlias($alias));
    }

    public static function provider(): array
    {
        return [
            ['ABCDEF1234_15', 15],
            ['x_1', 1],
            ['ABCDEF1234', null],
            ['ABCDEF1234_', null],
            ['_15', null],
            ['ABC_0', null],
            ['ABC_015', null],
            ['ABC_15abc', null],
            ['ABC_1_5', null],
            ['ABC_-1', null],
            [null, null],
            [15, null],
        ];
    }
}
