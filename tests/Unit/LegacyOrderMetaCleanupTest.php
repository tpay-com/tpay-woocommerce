<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tpay\Helpers\LegacyOrderMetaCleanup;

/**
 * One-time removal of the `md5_checksum` order meta (posts storage and HPOS).
 */
class LegacyOrderMetaCleanupTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['tpay_test_options'], $GLOBALS['wpdb'], $GLOBALS['tpay_test_user_can']);
    }

    public function testGatewaysDoNotStoreTheChecksumMeta()
    {
        $offenders = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../includes'));

        foreach ($files as $file) {
            if ('php' !== $file->getExtension() || 'LegacyOrderMetaCleanup.php' === $file->getFilename()) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if (false !== strpos($code, 'md5_checksum') || 1 === preg_match('/security_code\s*\)/', $code) && false !== strpos($code, 'md5(')) {
                $offenders[] = $file->getFilename();
            }
        }

        foreach (['tpay.php', 'tpay-functions.php'] as $name) {
            if (false !== strpos((string) file_get_contents(__DIR__.'/../../'.$name), "'md5_checksum'")) {
                $offenders[] = $name;
            }
        }

        $this->assertSame([], $offenders);
    }

    public function testRemovesMetaFromPostsAndHposInBatches()
    {
        $wpdb = new FakeWpdb(['postmeta' => [11, 12, 13], 'hpos' => [21, 22]]);

        $this->assertTrue(LegacyOrderMetaCleanup::run($wpdb, 20, 2));

        $this->assertSame([], $wpdb->rows['postmeta']);
        $this->assertSame([], $wpdb->rows['hpos']);
        $this->assertSame(
            [
                'DELETE FROM wp_postmeta WHERE meta_id IN (11,12)',
                'DELETE FROM wp_postmeta WHERE meta_id IN (13)',
                'DELETE FROM wp_wc_orders_meta WHERE id IN (21,22)',
            ],
            $wpdb->deletes
        );

        // only rows of orders that also carry the Tpay `crc` meta, only the md5_checksum key
        foreach ($wpdb->selects as $sql) {
            $this->assertNotFalse(strpos($sql, "meta_key = 'crc'"), $sql);
            $this->assertNotFalse(strpos($sql, "meta_key = 'md5_checksum'"), $sql);
        }
    }

    public function testStopsAfterMaxBatchesAndReportsNotDone()
    {
        $wpdb = new FakeWpdb(['postmeta' => [1, 2, 3, 4, 5], 'hpos' => null]);

        $this->assertFalse(LegacyOrderMetaCleanup::run($wpdb, 2, 2));
        $this->assertSame([5], $wpdb->rows['postmeta']);
        $this->assertTrue(LegacyOrderMetaCleanup::run($wpdb, 2, 2));
        $this->assertSame([], $wpdb->rows['postmeta']);
    }

    public function testDatabaseErrorIsNotReportedAsDone()
    {
        $wpdb = new FakeWpdb(['postmeta' => [1], 'hpos' => null]);
        $wpdb->failSelect = true;

        $this->assertFalse(LegacyOrderMetaCleanup::run($wpdb));
    }

    /** T-008: not run for a user without the manage_woocommerce capability (e.g. admin-ajax.php of a customer). */
    public function testMaybeRunRequiresCapability()
    {
        $GLOBALS['wpdb'] = $wpdb = new FakeWpdb(['postmeta' => [7], 'hpos' => [8]]);
        $GLOBALS['tpay_test_user_can'] = false;

        LegacyOrderMetaCleanup::maybe_run();

        $this->assertFalse(get_option(LegacyOrderMetaCleanup::DONE_OPTION));
        $this->assertCount(0, $wpdb->deletes);
    }

    public function testMaybeRunRunsOnceAndRemembersCompletion()
    {
        $GLOBALS['wpdb'] = $wpdb = new FakeWpdb(['postmeta' => [7], 'hpos' => [8]]);

        LegacyOrderMetaCleanup::maybe_run();

        $this->assertSame('yes', get_option(LegacyOrderMetaCleanup::DONE_OPTION));
        $this->assertCount(2, $wpdb->deletes);

        $wpdb->rows['postmeta'] = [9];
        LegacyOrderMetaCleanup::maybe_run();

        $this->assertCount(2, $wpdb->deletes, 'not repeated after completion');
    }
}

/**
 * wpdb stand-in: `rows` = meta ids matching the cleanup query per storage (null = HPOS tables absent).
 */
class FakeWpdb
{
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    public $rows;
    public $selects = [];
    public $deletes = [];
    public $failSelect = false;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function prepare($query, ...$args)
    {
        $query = str_replace(['%s', '%d'], ["'%s'", '%d'], $query);

        return vsprintf($query, $args);
    }

    public function esc_like($text)
    {
        return addcslashes($text, '_%\\');
    }

    public function get_var($query)
    {
        return null === $this->rows['hpos'] ? null : 'wp_wc_orders_meta';
    }

    public function get_results($query, $output)
    {
        if ($this->failSelect) {
            return;
        }

        $this->selects[] = $query;
        $store = false !== strpos($query, 'wc_orders_meta') ? 'hpos' : 'postmeta';
        preg_match('/LIMIT (\d+)/', $query, $m);

        return array_map(static function ($id) {
            return ['id' => (string) $id, 'owner' => (string) (100 + $id)];
        }, array_slice($this->rows[$store], 0, (int) $m[1]));
    }

    public function query($query)
    {
        $this->deletes[] = $query;
        $store = false !== strpos($query, 'wc_orders_meta') ? 'hpos' : 'postmeta';
        preg_match('/IN \(([\d,]+)\)/', $query, $m);
        $this->rows[$store] = array_values(array_diff($this->rows[$store], array_map('intval', explode(',', $m[1]))));

        return true;
    }
}
