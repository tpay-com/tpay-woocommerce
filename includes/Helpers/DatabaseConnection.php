<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

use InvalidArgumentException;
use mysqli_result;
use stdClass;

class DatabaseConnection
{
    public static function delete(string $table, array $where, ?array $whereFormat = null)
    {
        global $wpdb;

        return $wpdb->delete(self::applyPrefix($table), $where, $whereFormat);
    }

    /**
     * Query should be in format acceptable by sprintf / $wpdb->prepare function.
     * Supports `%i` table identifier on WordPress < 6.2 as well as >= 6.2.
     *
     * @return null|array|object
     */
    public static function query(string $query, ...$args)
    {
        global $wpdb;

        return $wpdb->get_results(self::prepareQuery($query, $args), ARRAY_A);
    }

    /** @return null|array|object|stdClass */
    public static function queryOne(string $query, ...$args)
    {
        global $wpdb;

        return $wpdb->get_row(self::prepareQuery($query, $args), ARRAY_A);
    }

    public static function queryVar(string $query, ...$args): ?string
    {
        global $wpdb;

        $result = $wpdb->get_var(self::prepareQuery($query, $args));

        return null !== $result ? (string) $result : null;
    }

    /** @return null|bool|int|mysqli_result */
    public static function insert(string $table, array $data)
    {
        global $wpdb;

        return $wpdb->insert(self::applyPrefix($table), $data);
    }

    public static function update(string $table, array $data, array $where)
    {
        global $wpdb;

        return $wpdb->update(self::applyPrefix($table), $data, $where);
    }

    private static function prepareQuery(string $query, array $args): string
    {
        global $wpdb;

        if (false !== strpos($query, '%i') && isset($args[0])) {
            $rawTable = (string) array_shift($args);
            if (1 !== preg_match('/^[A-Za-z0-9_]+$/D', $rawTable)) {
                throw new InvalidArgumentException('Invalid database table identifier');
            }

            $prefixed = self::applyPrefix($rawTable);
            $quotedTable = '`'.str_replace('`', '``', $prefixed).'`';
            $pos = strpos($query, '%i');
            if (false !== $pos) {
                $query = substr_replace($query, $quotedTable, $pos, 2);
            }
        } elseif (isset($args[0]) && is_string($args[0])) {
            $args[0] = self::applyPrefix($args[0]);
        }

        if (empty($args)) {
            return $query;
        }

        return (string) $wpdb->prepare($query, ...$args);
    }

    private static function applyPrefix(string $table): string
    {
        global $wpdb;

        return sprintf('%s%s', $wpdb->prefix, $table);
    }
}
