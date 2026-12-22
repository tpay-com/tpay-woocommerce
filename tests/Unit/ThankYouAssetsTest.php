<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The thank you / BLIK level 0 page loads no styles from third-party hosts.
 */
class ThankYouAssetsTest extends TestCase
{
    /** @dataProvider stylesheetProvider */
    public function testNoExternalImport(string $file)
    {
        $path = __DIR__.'/../../'.$file;
        $this->assertFileExists($path);

        $css = (string) file_get_contents($path);

        $this->assertSame(0, preg_match('#@import\s+(url\()?\s*["\']?\s*(https?:)?//#i', $css), $file);
        $this->assertFalse(stripos($css, 'cdn.jsdelivr.net'), $file);
    }

    public static function stylesheetProvider(): array
    {
        return [
            ['_dev/scss/thank-you.scss'],
            ['views/assets/thank-you.css'],
            ['views/assets/thank-you-rtl.css'],
        ];
    }
}
