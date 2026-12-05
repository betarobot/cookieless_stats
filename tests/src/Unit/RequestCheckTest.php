<?php

namespace Drupal\Tests\cookieless_stats\Unit;

use Drupal\cookieless_stats\RequestCheck;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the header-based bot checks.
 *
 * @group cookieless_stats
 * @covers \Drupal\cookieless_stats\RequestCheck
 */
#[Group('cookieless_stats')]
#[CoversClass(RequestCheck::class)]
class RequestCheckTest extends UnitTestCase {

  const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
  const PATTERNS = ['bot', 'crawl', 'spider'];

  /**
   * Data provider: header changes over a normal browser beacon.
   */
  public static function reasonProvider(): array {
    return [
      'browser beacon' => [[], TRUE, NULL],
      'no Sec-Fetch-Site (old Safari)' => [['Sec-Fetch-Site' => NULL], TRUE, NULL],
      'normal client hint' => [['Sec-CH-UA' => '"Chromium";v="120", "Google Chrome";v="120"'], TRUE, NULL],
      'cross-site download' => [['Sec-Fetch-Site' => 'cross-site'], FALSE, NULL],
      'bot user agent' => [
        ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'],
        TRUE,
        'ua',
      ],
      'empty user agent' => [['User-Agent' => ''], TRUE, 'ua'],
      'headless client hint' => [['Sec-CH-UA' => '"HeadlessChrome";v="120"'], TRUE, 'headless'],
      'no Accept-Language' => [['Accept-Language' => NULL], TRUE, 'headers'],
      'blank Accept-Language' => [['Accept-Language' => ' '], TRUE, 'headers'],
      'cross-site beacon' => [['Sec-Fetch-Site' => 'cross-site'], TRUE, 'headers'],
      'same-site beacon' => [['Sec-Fetch-Site' => 'same-site'], TRUE, 'headers'],
      'direct beacon' => [['Sec-Fetch-Site' => 'none'], TRUE, 'headers'],
      'bot UA wins over headers' => [['User-Agent' => 'Googlebot/2.1', 'Accept-Language' => NULL], TRUE, 'ua'],
    ];
  }

  /**
   * Tests the rejection reason for each header combination.
   *
   * @dataProvider reasonProvider
   */
  #[DataProvider('reasonProvider')]
  public function testReason(array $changes, bool $beacon, ?string $expected): void {
    $request = Request::create('http://example.com/_c/e', 'POST');
    $request->headers->set('User-Agent', self::CHROME);
    $request->headers->set('Accept-Language', 'en-US,en;q=0.9');
    $request->headers->set('Sec-Fetch-Site', 'same-origin');
    foreach ($changes as $name => $value) {
      if ($value === NULL) {
        $request->headers->remove($name);
      }
      else {
        $request->headers->set($name, $value);
      }
    }
    $this->assertSame($expected, RequestCheck::reason($request, self::PATTERNS, $beacon));
  }

}
