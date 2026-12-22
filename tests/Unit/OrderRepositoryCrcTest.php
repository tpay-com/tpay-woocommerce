<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Repository\OrderRepository;
use WC_Order;

/**
 * OrderRepository::orderByCrc(): an order with the CRC in the current meta key (`crc`) is found first; an order of an
 * older plugin version (`_crc`) is found through WooCommerce as well, before the direct database queries.
 */
class OrderRepositoryCrcTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['tpay_test_orders'], $GLOBALS['tpay_test_order_queries'], $GLOBALS['wpdb']);
    }

    public function testOrderWithCurrentCrcMetaIsFoundFirst()
    {
        $current = new WC_Order();
        $GLOBALS['tpay_test_orders'] = ['crc' => ['abc' => [$current]], '_crc' => ['abc' => [new WC_Order()]]];

        $this->assertSame($current, (new OrderRepository())->orderByCrc('abc'));
        $this->assertSame([['meta_key' => 'crc', 'meta_value' => 'abc', 'limit' => 2]], $GLOBALS['tpay_test_order_queries']);
    }

    public function testOrderWithLegacyCrcMetaIsFoundThroughWooCommerce()
    {
        $legacy = new WC_Order();
        $GLOBALS['tpay_test_orders'] = ['_crc' => ['abc' => [$legacy]]];
        unset($GLOBALS['wpdb']); // the direct database queries are not reached

        $this->assertSame($legacy, (new OrderRepository())->orderByCrc('abc'));
        $this->assertSame(
            [['meta_key' => 'crc', 'meta_value' => 'abc', 'limit' => 2], ['meta_key' => '_crc', 'meta_value' => 'abc', 'limit' => 2]],
            $GLOBALS['tpay_test_order_queries']
        );
    }

    /** A CRC shared by two orders matches none of them. */
    public function testCrcOfManyOrdersFindsNoOrder()
    {
        $GLOBALS['tpay_test_orders'] = ['crc' => ['abc' => [new WC_Order(), new WC_Order()]]];

        $this->assertNull((new OrderRepository())->orderByCrc('abc'));
    }

    /** B3: an empty CRC never matches an order (no query at all). */
    public function testEmptyCrcFindsNoOrder()
    {
        $GLOBALS['tpay_test_orders'] = ['crc' => ['' => [new WC_Order()]]];

        foreach (['', '  '] as $crc) {
            $this->assertNull((new OrderRepository())->orderByCrc($crc));
        }

        $this->assertArrayNotHasKey('tpay_test_order_queries', $GLOBALS);
    }

    /** B3: the HPOS meta table is queried only when it exists (no database error on shops without HPOS tables). */
    public function testHposMetaTableIsQueriedOnlyWhenItExists()
    {
        foreach ([false, true] as $exists) {
            $GLOBALS['wpdb'] = $wpdb = new CrcFakeWpdb($exists);
            $GLOBALS['tpay_test_orders'] = [];

            $this->assertNull((new OrderRepository())->orderByCrc('abc'));

            $hposQueries = array_filter($wpdb->queries, static function ($sql) {
                return false !== strpos($sql, 'FROM wp_wc_orders_meta');
            });
            $this->assertCount($exists ? 1 : 0, $hposQueries, $exists ? 'table exists' : 'no table');
        }
    }
}

class CrcFakeWpdb
{
    public $prefix = 'wp_';
    public $postmeta = 'wp_postmeta';
    public $queries = [];
    private $hposTableExists;

    public function __construct(bool $hposTableExists)
    {
        $this->hposTableExists = $hposTableExists;
    }

    public function prepare($query, ...$args)
    {
        return vsprintf(str_replace('%s', "'%s'", $query), $args);
    }

    public function esc_like($text)
    {
        return addcslashes($text, '_%\\');
    }

    public function get_col($sql)
    {
        $this->queries[] = $sql;

        return [];
    }

    public function get_var($sql)
    {
        $this->queries[] = $sql;

        if (0 === strpos($sql, 'SHOW TABLES LIKE')) {
            return $this->hposTableExists ? 'wp_wc_orders_meta' : null;
        }
    }
}
