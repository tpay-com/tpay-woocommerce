<?php

namespace Tpay\Helpers;

use Automattic\WooCommerce\Caches\OrderCache;
use Throwable;
use wpdb;

defined('ABSPATH') || exit();

/**
 * One-time removal of the unused `md5_checksum` order meta (posts storage and HPOS), in batches from `admin_init`.
 * Only orders that also have the Tpay `crc` meta are affected.
 */
class LegacyOrderMetaCleanup
{
    public const META_KEY = 'md5_checksum';
    public const CRC_META_KEY = 'crc';
    public const DONE_OPTION = 'tpay_md5_checksum_meta_removed';
    public const BATCH_SIZE = 500;
    public const MAX_BATCHES = 20;

    /** Callback of `admin_init`. */
    public static function maybe_run(): void
    {
        if ((function_exists('wp_doing_ajax') && wp_doing_ajax()) || !current_user_can('manage_woocommerce')) {
            return;
        }

        if ('yes' === get_option(self::DONE_OPTION)) {
            return;
        }

        global $wpdb;

        try {
            if (self::run($wpdb)) {
                update_option(self::DONE_OPTION, 'yes', true);
            }
        } catch (Throwable $e) {
            // never break the admin panel; the routine is retried on the next admin request
        }
    }

    /**
     * Removes up to MAX_BATCHES x BATCH_SIZE rows per storage.
     *
     * @param wpdb $wpdb
     *
     * @return bool true when no `md5_checksum` meta of a Tpay order is left
     */
    public static function run($wpdb, int $maxBatches = self::MAX_BATCHES, int $batchSize = self::BATCH_SIZE): bool
    {
        $done = self::cleanStore(
            $wpdb,
            $wpdb->prepare(
                "SELECT DISTINCT pm.meta_id AS id, pm.post_id AS owner FROM {$wpdb->postmeta} pm"
                ." INNER JOIN {$wpdb->postmeta} c ON c.post_id = pm.post_id AND c.meta_key = %s"
                ." INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type IN ('shop_order', 'shop_subscription')"
                .' WHERE pm.meta_key = %s LIMIT %d',
                self::CRC_META_KEY,
                self::META_KEY,
                $batchSize
            ),
            "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN (%s)",
            'post',
            $maxBatches,
            $batchSize
        );

        $hposMeta = $wpdb->prefix.'wc_orders_meta';

        if ($hposMeta === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($hposMeta)))) {
            $done = self::cleanStore(
                $wpdb,
                $wpdb->prepare(
                    "SELECT DISTINCT m.id AS id, m.order_id AS owner FROM {$hposMeta} m"
                    ." INNER JOIN {$hposMeta} c ON c.order_id = m.order_id AND c.meta_key = %s"
                    .' WHERE m.meta_key = %s LIMIT %d',
                    self::CRC_META_KEY,
                    self::META_KEY,
                    $batchSize
                ),
                "DELETE FROM {$hposMeta} WHERE id IN (%s)",
                'hpos',
                $maxBatches,
                $batchSize
            ) && $done;
        }

        return $done;
    }

    /**
     * @param wpdb   $wpdb
     * @param string $select prepared query returning `id` (meta row) and `owner` (order id)
     * @param string $delete query with one `%s` for the list of ids
     */
    private static function cleanStore($wpdb, string $select, string $delete, string $store, int $maxBatches, int $batchSize): bool
    {
        for ($i = 0; $i < $maxBatches; $i++) {
            $rows = $wpdb->get_results($select, 'ARRAY_A');

            if (!is_array($rows) || [] === $rows) {
                return is_array($rows);
            }

            $ids = array_map('intval', array_column($rows, 'id'));
            $wpdb->query(sprintf($delete, implode(',', $ids)));

            foreach (array_unique(array_map('intval', array_column($rows, 'owner'))) as $orderId) {
                self::flushCache($orderId, $store);
            }

            if (count($rows) < $batchSize) {
                return true;
            }
        }

        return false;
    }

    private static function flushCache(int $orderId, string $store): void
    {
        if ('post' === $store && function_exists('wp_cache_delete')) {
            wp_cache_delete($orderId, 'post_meta');
        }

        if (function_exists('wc_get_container') && class_exists(OrderCache::class)) {
            try {
                wc_get_container()->get(OrderCache::class)->remove($orderId);
            } catch (Throwable $e) {
                // order cache not available
            }
        }
    }
}
