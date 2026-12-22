<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Notification endpoint (?wc-api=tpay*): plain text answer without request data.
 */
class GatewayIpnResponseTest extends TestCase
{
    public function testRejectedNotificationDoesNotReflectInputAndIsPlainText()
    {
        $payload = 'Not recognised or invalid notification type: <script>alert(document.domain)</script>';
        $response = $this->run_ipn('POST', $payload);

        $this->assertSame(400, $response['status']);
        $this->assertSame('FALSE', $response['body']);
        $this->assertHeader('Content-Type: text/plain; charset=UTF-8', $response['headers']);
        $this->assertHeader('X-Content-Type-Options: nosniff', $response['headers']);

        // the reason is kept in the server-side log only
        $this->assertCount(1, $response['logs']);
        $this->assertTrue(false !== strpos($response['logs'][0], 'invalid notification type'));
    }

    public function testLogMessageHasNoControlCharacters()
    {
        $response = $this->run_ipn('POST', "line1\r\nFAKE LOG ENTRY\x07\x1b[31m".str_repeat('A', 2000));

        $this->assertSame(1, count($response['logs']));
        $this->assertSame(0, preg_match('/[\x00-\x1F]/', $response['logs'][0]));
        $this->assertLessThan(600, strlen($response['logs'][0]));
    }

    public function testNonPostIsPlainText404()
    {
        $response = $this->run_ipn('GET', '');

        $this->assertSame(404, $response['status']);
        $this->assertHeader('Content-Type: text/plain; charset=UTF-8', $response['headers']);
        $this->assertHeader('X-Content-Type-Options: nosniff', $response['headers']);
    }

    private function run_ipn(string $method, string $exceptionMessage): array
    {
        $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../Fixtures/ipn_response_runner.php')
            .' '.escapeshellarg($method).' '.escapeshellarg($exceptionMessage).' 2>&1';
        $output = shell_exec($cmd);
        $json = json_decode((string) $output, true);
        $this->assertIsArrayCompat($json, 'Runner output: '.$output);

        return $json;
    }

    private function assertHeader(string $expected, array $headers)
    {
        $this->assertTrue(in_array($expected, $headers, true), $expected.' not in '.json_encode($headers));
    }

    private function assertIsArrayCompat($value, string $message)
    {
        $this->assertTrue(is_array($value), $message);
    }
}
