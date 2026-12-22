<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

/**
 * Per-order mutex based on MySQL / MariaDB named locks (GET_LOCK). The lock is held by the database
 * connection, so it is released by release() or automatically when the PHP request ends (also on fatal errors).
 */
class OrderLock
{
    /** Scope shared by everything that changes the payment of an order (notifications, BLIK level 0 actions). */
    public const ORDER_SCOPE = 'order';

    /** @var array<string, bool> */
    private $held = [];

    /**
     * @param string $scope   e.g. self::ORDER_SCOPE
     * @param int    $timeout seconds to wait for the lock (0 = do not wait)
     *
     * @return bool true when the lock was acquired, false on timeout or database error (fail-closed)
     */
    public function acquire(string $scope, int $orderId, int $timeout = 0): bool
    {
        global $wpdb;

        $name = $this->name($scope, $orderId);
        $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, max(0, $timeout)));

        if ('1' === (string) $result) {
            $this->held[$name] = true;

            return true;
        }

        return false;
    }

    public function release(string $scope, int $orderId): void
    {
        global $wpdb;

        $name = $this->name($scope, $orderId);

        if (empty($this->held[$name])) {
            return;
        }

        unset($this->held[$name]);
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    /** Lock names are server-wide (max 64 chars): bind them to this database and table prefix. */
    private function name(string $scope, int $orderId): string
    {
        global $wpdb;

        $site = substr(md5((defined('DB_NAME') ? DB_NAME : '').'|'.$wpdb->prefix), 0, 16);

        return substr('tpay_'.$scope.'_'.$site.'_'.$orderId, 0, 64);
    }
}
