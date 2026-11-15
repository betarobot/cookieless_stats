<?php

namespace Drupal\Tests\cookieless_stats\Unit;

use Drupal\cookieless_stats\UserAgent;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests user agent classification.
 *
 * @group cookieless_stats
 * @covers \Drupal\cookieless_stats\UserAgent
 */
#[Group('cookieless_stats')]
#[CoversClass(UserAgent::class)]
class UserAgentTest extends UnitTestCase {

  const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
  const IPAD = 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
  const ANDROID_PHONE = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
  const ANDROID_TABLET = 'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
  const EDGE = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 Edg/120.0.0.0';
  const OPERA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 OPR/106.0.0.0';
  const SAMSUNG = 'Mozilla/5.0 (Linux; Android 14; SAMSUNG SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/23.0 Chrome/115.0.0.0 Mobile Safari/537.36';
  const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0';
  const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
  const SAFARI_MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';

  /**
   * Data provider.
   */
  public static function uaProvider(): array {
    return [
      'iPhone Safari' => [self::IPHONE, 'mobile', 'Safari'],
      'iPad' => [self::IPAD, 'tablet', 'Safari'],
      'Android phone Chrome' => [self::ANDROID_PHONE, 'mobile', 'Chrome'],
      'Android tablet' => [self::ANDROID_TABLET, 'tablet', 'Chrome'],
      'Windows Edge' => [self::EDGE, 'desktop', 'Edge'],
      'Opera' => [self::OPERA, 'desktop', 'Opera'],
      'Samsung' => [self::SAMSUNG, 'mobile', 'Samsung'],
      'Firefox desktop' => [self::FIREFOX, 'desktop', 'Firefox'],
      'Chrome desktop' => [self::CHROME, 'desktop', 'Chrome'],
      'Safari Mac' => [self::SAFARI_MAC, 'desktop', 'Safari'],
      'Unknown' => ['SomethingElse/1.0', 'desktop', 'Other'],
      'Empty' => ['', 'desktop', 'Other'],
    ];
  }

  /**
   * Tests device and browser.
   *
   * @dataProvider uaProvider
   */
  #[DataProvider('uaProvider')]
  public function testDeviceAndBrowser(string $ua, string $device, string $browser): void {
    $this->assertSame($device, UserAgent::device($ua));
    $this->assertSame($browser, UserAgent::browser($ua));
  }

  /**
   * Data provider.
   */
  public static function botProvider(): array {
    return [
      'Googlebot' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', TRUE],
      'curl' => ['curl/8.4.0', TRUE],
      'HeadlessChrome' => [
        'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 HeadlessChrome/120.0.0.0 Safari/537.36',
        TRUE,
      ],
      'Lighthouse' => ['Mozilla/5.0 Chrome-Lighthouse', TRUE],
      'Empty' => ['', TRUE],
      'Uppercase token' => ['SOMEBOT/1.0', TRUE],
      'Chrome' => [self::CHROME, FALSE],
      'iPhone' => [self::IPHONE, FALSE],
    ];
  }

  /**
   * Tests is bot.
   *
   * @dataProvider botProvider
   */
  #[DataProvider('botProvider')]
  public function testIsBot(string $ua, bool $expected): void {
    $patterns = ['bot', 'crawl', 'headless', 'lighthouse', 'curl'];
    $this->assertSame($expected, UserAgent::isBot($ua, $patterns));
  }

  /**
   * Empty and blank patterns must not flag every visitor as a bot.
   */
  public function testBlankPatternsAreIgnored(): void {
    $this->assertFalse(UserAgent::isBot(self::CHROME, ['', '  ']));
    $this->assertFalse(UserAgent::isBot(self::CHROME, []));
  }

}
