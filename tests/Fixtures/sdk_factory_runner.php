<?php

// Runs Tpay\Helpers\SdkFactory in a separate PHP process and prints a JSON report. A separate process is needed,
// because the scenarios define a constant (TPAY_JWS_ROOT_CA_FILE) and a class (GuzzleHttp\Client) for good.
// Usage: php sdk_factory_runner.php [guzzle] [root-ca=<value of the constant>]

namespace {
    require __DIR__.'/../bootstrap.php';
    require_once __DIR__.'/../Stubs/transients.php';

    $report = ['sdk3' => class_exists('Tpay\OpenApi\Http\Transport')];
    if (!$report['sdk3']) {
        echo json_encode($report);

        exit(0);
    }

    foreach (array_slice($argv, 1) as $argument) {
        if ('guzzle' === $argument) {
            // what a shop with Guzzle 7 (another plugin) looks like to the SDK
            eval(<<<'EOD'
namespace GuzzleHttp; class Client implements \Psr\Http\Client\ClientInterface {
                public function __construct(array $config = []) {}
                public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface {
                    throw new \RuntimeException("Guzzle must not be used by the plugin");
                }
            }
EOD
            );
        } elseif (0 === strpos($argument, 'root-ca=')) {
            define('TPAY_JWS_ROOT_CA_FILE', substr($argument, strlen('root-ca=')));
        }
    }

    $read = static function ($object, $property) {
        $reflection = new ReflectionProperty(get_class($object), $property);
        $reflection->setAccessible(true);

        return $reflection->getValue($object);
    };

    $report['sdk_default_client'] = get_class((new Tpay\OpenApi\Http\Transport())->getClient());
    $report['transport_client'] = get_class(Tpay\Helpers\SdkFactory::transport()->getClient());

    $api = Tpay\Helpers\SdkFactory::api(new Tpay\Helpers\Cache(), 'client-id', 'client-secret', false, 'test-client');
    $report['api_client'] = get_class($read($api, 'transport')->getClient());

    try {
        $provider = Tpay\Helpers\SdkFactory::certificateProvider(new Tpay\Helpers\Cache());
        $report['provider_client'] = get_class($read($provider, 'transport')->getClient());
        $report['provider_root_ca'] = $read($provider, 'rootCa');
    } catch (Tpay\OpenApi\Utilities\TpayException $exception) {
        $report['provider_error'] = $exception->getMessage();
    }

    echo json_encode($report);
}
