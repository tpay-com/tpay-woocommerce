<?php

// Symbols PHPStan cannot find in a development install. Scanned only, never loaded or shipped.

namespace Tpay\Vendor\Psr\Log {
    // vendor_prefixed/ (php-scoper) exists only in the release build, where tpay-openapi-php uses these names too
    interface LoggerInterface extends \Psr\Log\LoggerInterface {}

    class LogLevel extends \Psr\Log\LogLevel {}
}

namespace Tpay\Vendor\Composer {
    class InstalledVersions extends \Composer\InstalledVersions {}
}

namespace Automattic\WooCommerce\Enums {
    // WooCommerce 11.3 (src/Enums/OrderInternalStatus.php), missing in php-stubs/woocommerce-stubs
    final class OrderInternalStatus
    {
        public const PENDING = 'wc-pending';
        public const PROCESSING = 'wc-processing';
        public const ON_HOLD = 'wc-on-hold';
        public const COMPLETED = 'wc-completed';
        public const CANCELLED = 'wc-cancelled';
        public const REFUNDED = 'wc-refunded';
        public const FAILED = 'wc-failed';
    }
}
