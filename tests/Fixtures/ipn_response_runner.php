<?php

// Runs TpayGateways::gateway_ipn() in a separate PHP process (it ends with exit()) and prints a JSON report
// {status, headers, body, logs}. Response headers are captured by namespaced overrides of header() & co.
// Usage: php ipn_response_runner.php <METHOD> <exception message thrown by IpnContext::handle()>

namespace Tpay {
    $GLOBALS['tpay_test_response'] = ['status' => 200, 'headers' => []];

    function header($header, $replace = true, $code = 0)
    {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
            $GLOBALS['tpay_test_response']['status'] = (int) $m[1];

            return;
        }
        $GLOBALS['tpay_test_response']['headers'][] = $header;
    }

    function headers_sent()
    {
        return false;
    }

    function http_response_code($code = null)
    {
        if (null !== $code) {
            $GLOBALS['tpay_test_response']['status'] = (int) $code;
        }

        return $GLOBALS['tpay_test_response']['status'];
    }
}

namespace Tpay\Ipn {
    class IpnContext
    {
        public function handle($config): void
        {
            throw new \Exception((string) getenv('TPAY_TEST_EXCEPTION'));
        }
    }
}

namespace {
    if (!class_exists('WC_Payment_Gateway')) {
        abstract class WC_Payment_Gateway {}
    }

    require __DIR__.'/../bootstrap.php';

    class TpayTestIpnGateway extends Tpay\TpayGateways
    {
        protected function get_config(): array
        {
            return [];
        }
    }

    class TpayTestLogger
    {
        public $logs = [];

        public function tpay_logger($log)
        {
            $this->logs[] = $log;
        }
    }

    $_SERVER['REQUEST_METHOD'] = $argv[1] ?? 'POST';
    putenv('TPAY_TEST_EXCEPTION='.($argv[2] ?? ''));

    $gateway = (new ReflectionClass(TpayTestIpnGateway::class))->newInstanceWithoutConstructor();
    $gateway->gateway_helper = new TpayTestLogger();

    ob_start();
    register_shutdown_function(static function () use ($gateway) {
        $body = ob_get_clean();
        fwrite(STDOUT, json_encode([
            'status' => $GLOBALS['tpay_test_response']['status'],
            'headers' => $GLOBALS['tpay_test_response']['headers'],
            'body' => $body,
            'logs' => $gateway->gateway_helper->logs,
        ]));
    });

    $gateway->gateway_ipn();
}
