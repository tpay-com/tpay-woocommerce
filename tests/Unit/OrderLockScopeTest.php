<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tpay\Helpers\OrderLock;
use Tpay\Ipn\UpdateOrderStatus;
use Tpay\Tpay;

/**
 * CL-26-018: notifications and the BLIK level 0 actions of the payer (new code, switch to a bank transfer) use one
 * lock per order; the CRC of a new transaction is random.
 */
class OrderLockScopeTest extends TestCase
{
    public function testNotificationsAndBlikZeroActionsShareOneLock()
    {
        $this->assertSame(OrderLock::ORDER_SCOPE, UpdateOrderStatus::LOCK_SCOPE);

        foreach (['tpay-functions.php', 'includes/TpayBlik.php'] as $file) {
            $source = (string) file_get_contents(__DIR__.'/../../'.$file);

            $this->assertSame(0, preg_match("/->(acquire|release)\\('blik0'/", $source), $file);
            $this->assertGreaterThan(0, preg_match('/->acquire\(OrderLock::ORDER_SCOPE,/', $source), $file);
            $this->assertSame(
                preg_match_all('/->acquire\(OrderLock::ORDER_SCOPE,/', $source),
                preg_match_all('/->release\(OrderLock::ORDER_SCOPE,/', $source),
                $file.': every acquire has a release'
            );
        }
    }

    public function testCrcIsRandom()
    {
        $gateway = $this->getMockBuilder(Tpay::class)->disableOriginalConstructor()->setMethods(null)->getMock();

        $first = $gateway->createCRC(5);
        $second = $gateway->createCRC(5);

        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $first));
        $this->assertNotSame($first, $second);
        $this->assertNotSame(md5(time().'5'), $first);
    }

    /** T-022: the Client ID is not printed on the shop pages (window.tpay.merchantId was not used by any script). */
    public function testClientIdIsNotPassedToShopScripts()
    {
        $source = (string) file_get_contents(__DIR__.'/../../tpay-functions.php');

        $this->assertSame(0, preg_match("/'merchantId' => tpayOption\\('global_api_key'\\)/", $source));
    }
}
