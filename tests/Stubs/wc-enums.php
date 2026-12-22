<?php

namespace Automattic\WooCommerce\Enums;

if (!class_exists(OrderInternalStatus::class)) {
    final class OrderInternalStatus
    {
        public const PROCESSING = 'wc-processing';
    }
}
