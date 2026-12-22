<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

class RequestHelper
{
    public function get(?string $field = null, ?int $filter = null)
    {
        if (!$field) {
            $result = [];

            foreach ($_POST as $key => $val) {
                $unslashed = function_exists('wp_unslash') ? wp_unslash($val) : $val;
                if (!is_scalar($unslashed)) {
                    continue;
                }
                $cleaned = str_replace("\0", '', (string) $unslashed);
                $result[$key] = filter_var($cleaned, $filter ?: FILTER_DEFAULT);
            }

            return $result;
        }

        if (!isset($_POST[$field])) {
            return null;
        }

        $raw = function_exists('wp_unslash') ? wp_unslash($_POST[$field]) : $_POST[$field];
        if (!is_scalar($raw)) {
            return null;
        }

        $cleaned = str_replace("\0", '', (string) $raw);

        return filter_var($cleaned, $filter ?: FILTER_DEFAULT);
    }
}
