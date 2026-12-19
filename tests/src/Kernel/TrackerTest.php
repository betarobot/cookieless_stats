<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\cookieless_stats\Tracker;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Flood\MemoryBackend;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests recording of beacon hits.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class TrackerTest extends KernelTestBase {

  /**
   * A desktop Chrome user agent.
   */
  const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

  /**
   * Timestamp 2026-03-10 23:30:00 UTC, which is 01:30 on 03-11 in Riga.
   */
  const NOW = 1773185400;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'user', 'system'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('datetime.time', TestTime::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('cookieless_stats', [
      'cookieless_stats_hit', 'cookieless_stats_visit', 'cookieless_stats_download', 'cookieless_stats_node',
      'cookieless_stats_rejected',
    ]);
    $this->installConfig(['cookieless_stats', 'system']);
    $this->config('system.date')->set('timezone.default', 'Europe/Riga')->save();
    $this->container->get('datetime.time')->now = self::NOW;
  }

  /**
   * Builds a beacon request.
   */
  protected function request(array $overrides = [], string $ua = self::UA, ?string $raw = NULL, string $ip = '203.0.113.5', array $server = []): Request {
    $page = $this->container->get('cookieless_stats.page_context');
    $ctx = $page->encode(['t' => 'node', 'k' => '7', 'b' => 'article', 'f' => 0]);
    $payload = $overrides + ['p' => '/Blog/Post/', 'r' => '', 'c' => $ctx, 's' => $page->sign($ctx)];
    return Request::create('http://example.com/_c/e', 'POST', [], [], [], $server + [
      'HTTP_USER_AGENT' => $ua,
      'REMOTE_ADDR' => $ip,
      'CONTENT_TYPE' => 'application/json',
      'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9',
      'HTTP_SEC_FETCH_SITE' => 'same-origin',
    ], $raw ?? json_encode($payload));
  }

  /**
   * Records a request.
   */
  protected function record(Request $request): bool {
    return $this->container->get('cookieless_stats.tracker')->record($request);
  }

  /**
   * Counts rows of a table.
   */
  protected function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

  /**
   * A valid hit writes a hit and a visit row.
   */
  public function testValidHit(): void {
    $this->assertTrue($this->record($this->request()));
    $this->assertSame(1, $this->rows('cookieless_stats_visit'));
    $hits = $this->container->get('database')->select('cookieless_stats_hit', 'h')->fields('h')->execute()->fetchAll();
    $this->assertCount(1, $hits);
    $hit = $hits[0];
    $this->assertSame('/blog/post', $hit->path);
    $this->assertSame('node', $hit->type);
    $this->assertSame('7', $hit->pkey);
    $this->assertSame('article', $hit->bundle);
    $this->assertSame('desktop', $hit->device);
    $this->assertSame('Chrome', $hit->browser);
    $this->assertSame(20260311, (int) $hit->day);
    $this->assertSame(1, (int) $hit->hour);
    $this->assertSame(1, (int) $hit->is_entry);
    $this->assertSame('', $hit->referrer_host);
    $this->assertSame(32, strlen($hit->visitor));
  }

  /**
   * Node hits increment the node counter.
   */
  public function testNodeCounter(): void {
    $this->record($this->request());
    $counter = fn() => $this->container->get('database')->select('cookieless_stats_node', 'n')
      ->fields('n', ['total_views', 'last_viewed'])->condition('nid', 7)->execute()->fetchObject();
    $this->assertSame(1, (int) $counter()->total_views);
    $this->container->get('datetime.time')->now = self::NOW + 60;
    $this->record($this->request());
    $this->assertSame(2, (int) $counter()->total_views);
    $this->assertSame(self::NOW + 60, (int) $counter()->last_viewed);
  }

  /**
   * Bad signatures write nothing.
   */
  public function testBadSignature(): void {
    $this->assertFalse($this->record($this->request(['s' => str_repeat('0', 64)])));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
    $this->assertSame(0, $this->rows('cookieless_stats_visit'));
  }

  /**
   * Oversized bodies write nothing.
   */
  public function testOversizedBody(): void {
    $this->assertFalse($this->record($this->request(['r' => str_repeat('a', 5000)])));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * Malformed payloads write nothing.
   */
  public function testMalformedPayload(): void {
    $this->assertFalse($this->record($this->request([], self::UA, 'not json')));
    $this->assertFalse($this->record($this->request(['p' => 123])));
    $this->assertFalse($this->record($this->request(['p' => 'http://x'])));
    $this->assertFalse($this->record($this->request(['p' => "/bad\xff"])));
    $this->assertFalse($this->record($this->request(['p' => '/bad%ff'])));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
    $this->assertSame(0, $this->rows('cookieless_stats_visit'));
  }

  /**
   * Bots are not recorded.
   */
  public function testBot(): void {
    $this->assertFalse($this->record($this->request([], 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * Excluded paths are not recorded.
   */
  public function testExcludedPath(): void {
    $this->assertFalse($this->record($this->request(['p' => '/admin/content'])));
    $this->assertFalse($this->record($this->request(['p' => '/User/1'])));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * Users with an excluded role are not recorded.
   */
  public function testExcludedRole(): void {
    $account = $this->createMock('Drupal\Core\Session\AccountInterface');
    $account->method('getRoles')->willReturn(['authenticated', 'administrator']);
    $this->container->set('current_user', $account);
    $this->assertFalse($this->record($this->request()));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * A visitor is limited to the flood limit within the window.
   */
  public function testFlood(): void {
    for ($i = 0; $i < 120; $i++) {
      $this->assertTrue($this->record($this->request()), "Hit $i");
    }
    $this->assertFalse($this->record($this->request()));
    $this->assertSame(120, $this->rows('cookieless_stats_hit'));
    $this->assertTrue($this->record($this->request([], self::UA, NULL, '203.0.113.99')));
  }

  /**
   * Many different visitors behind one IP are limited by the IP flood check.
   */
  public function testIpFlood(): void {
    $this->config('cookieless_stats.settings')->set('flood_limit', 2)->save();
    // Each user agent is a different visitor hash; the IP limit is 5 x 2.
    for ($i = 0; $i < 10; $i++) {
      $this->assertTrue($this->record($this->request([], self::UA . " v$i")), "Hit $i");
    }
    $this->assertFalse($this->record($this->request([], self::UA . ' v10')));
    $this->assertSame(10, $this->rows('cookieless_stats_hit'));
    $this->assertTrue($this->record($this->request([], self::UA, NULL, '203.0.113.99')));
  }

  /**
   * The raw IP address is never used as a flood identifier.
   */
  public function testIpFloodStoresNoRawIp(): void {
    $flood = new class($this->container->get('request_stack')) extends MemoryBackend {

      /**
       * Registered events.
       *
       * @var string[][]
       */
      public array $seen = [];

      /**
       * {@inheritdoc}
       */
      public function register($name, $window = 3600, $identifier = NULL) {
        $this->seen[] = [$name, (string) $identifier];
        parent::register($name, $window, $identifier);
      }

    };
    $this->container->set('flood', $flood);
    $this->record($this->request([], self::UA, NULL, '203.0.113.5'));
    $events = array_column($flood->seen, 0);
    $this->assertContains('cookieless_stats.hit_ip', $events);
    foreach ($flood->seen as [, $identifier]) {
      $this->assertStringNotContainsString('203.0.113.5', $identifier);
    }
  }

  /**
   * In reduce mode a privacy signal records a hit without a visitor.
   */
  public function testPrivacySignalReduce(): void {
    $this->assertSame('reduce', $this->config('cookieless_stats.settings')->get('privacy_signals'));
    $gpc = $this->request(['r' => 'https://www.google.com/']);
    $gpc->headers->set('Sec-GPC', '1');
    $dnt = $this->request();
    $dnt->headers->set('DNT', '1');
    // Reported by the beacon when the browser did not send a header.
    $client = $this->request(['g' => 1]);
    foreach ([$gpc, $dnt, $client] as $request) {
      $this->assertTrue($this->record($request));
    }
    $hits = $this->container->get('database')->select('cookieless_stats_hit', 'h')->fields('h')->execute()->fetchAll();
    $this->assertCount(3, $hits);
    foreach ($hits as $hit) {
      $this->assertSame('', $hit->visitor);
      $this->assertSame(0, (int) $hit->vid);
      $this->assertSame(0, (int) $hit->is_entry);
      $this->assertSame('', $hit->referrer_host);
      $this->assertSame('', $hit->device);
      $this->assertSame('', $hit->browser);
      $this->assertSame('/blog/post', $hit->path);
      $this->assertSame('7', $hit->pkey);
    }
    $this->assertSame(0, $this->rows('cookieless_stats_visit'));
    $this->assertSame(0, $this->rows('cookieless_stats_rejected'));
    $total = $this->container->get('database')->select('cookieless_stats_node', 'n')
      ->fields('n', ['total_views'])->condition('nid', 7)->execute()->fetchField();
    $this->assertSame(3, (int) $total);
  }

  /**
   * Reduced hits skip the per-visitor flood limit but not the per-IP one.
   */
  public function testPrivacySignalReduceFlood(): void {
    $this->config('cookieless_stats.settings')->set('flood_limit', 1)->save();
    for ($i = 0; $i < Tracker::IP_FLOOD_FACTOR; $i++) {
      $this->assertTrue($this->record($this->request(['g' => 1])), "Reduced hit $i");
    }
    $this->assertFalse($this->record($this->request(['g' => 1])));
  }

  /**
   * In exclude mode a privacy signal records nothing; ignore records all.
   */
  public function testPrivacySignalExcludeAndIgnore(): void {
    $this->config('cookieless_stats.settings')->set('privacy_signals', 'exclude')->save();
    foreach (['Sec-GPC', 'DNT'] as $header) {
      $request = $this->request();
      $request->headers->set($header, '1');
      $this->assertFalse($this->record($request), $header);
    }
    $this->assertFalse($this->record($this->request(['g' => 1])));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
    $rejected = $this->container->get('database')->select('cookieless_stats_rejected', 'r')
      ->fields('r', ['count'])->condition('reason', 'privacy')->execute()->fetchField();
    $this->assertSame(3, (int) $rejected);

    $this->config('cookieless_stats.settings')->set('privacy_signals', 'ignore')->save();
    $request = $this->request();
    $request->headers->set('DNT', '1');
    $this->assertTrue($this->record($request));
    $visitor = $this->container->get('database')->select('cookieless_stats_hit', 'h')
      ->fields('h', ['visitor'])->execute()->fetchField();
    $this->assertSame(32, strlen($visitor));
    $this->assertSame(1, $this->rows('cookieless_stats_visit'));
  }

  /**
   * A declared Content-Length above the limit is rejected before reading.
   */
  public function testContentLengthRejected(): void {
    $request = $this->request();
    $request->headers->set('Content-Length', '4097');
    $this->assertFalse($this->record($request));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * External and internal referrers are reduced to a host.
   */
  public function testReferrers(): void {
    $this->record($this->request(['r' => 'https://www.Google.com/search?q=secret']));
    $this->record($this->request(['r' => 'http://www.example.com/Other/?q=1'], self::UA, NULL, '203.0.113.6'));
    $hosts = $this->container->get('database')->select('cookieless_stats_hit', 'h')
      ->fields('h', ['referrer_host'])->orderBy('hid')->execute()->fetchCol();
    $this->assertSame(['google.com', '(internal)'], $hosts);
    $dump = json_encode($this->container->get('database')->select('cookieless_stats_hit', 'h')->fields('h')->execute()->fetchAll())
      . json_encode($this->container->get('database')->select('cookieless_stats_visit', 'v')->fields('v')->execute()->fetchAll());
    $this->assertStringNotContainsString('secret', $dump);
    $this->assertStringNotContainsString('q=1', $dump);
  }

  /**
   * Tests path normalisation.
   */
  #[DataProvider('pathProvider')]
  public function testNormalizePath(string $input, string $expected): void {
    $this->assertSame($expected, Tracker::normalizePath($input));
  }

  /**
   * Data provider for testNormalizePath().
   */
  public static function pathProvider(): array {
    return [
      'trailing slash and case' => ['/Blog/', '/blog'],
      'root' => ['/', '/'],
      'query and fragment' => ['/a?x=1#y', '/a'],
      'double slashes' => ['//a//b', '/a/b'],
      'unicode' => ['/žurnāls', '/žurnāls'],
      'percent encoded' => ['/%C5%BEurn%C4%81ls', '/žurnāls'],
      'encoded space' => ['/a%20b', '/a b'],
      'invalid utf8' => ['/%FF', ''],
      'long' => ['/' . str_repeat('a', 299), '/' . str_repeat('a', 254)],
    ];
  }

  /**
   * Builds a download beacon request.
   */
  protected function download(string $url, array $overrides = [], string $ua = self::UA): Request {
    return $this->request($overrides + ['e' => 'd', 'd' => $url, 'p' => '/apps/localhostly'], $ua);
  }

  /**
   * Returns the stored download rows.
   */
  protected function downloads(): array {
    return $this->container->get('database')->select('cookieless_stats_download', 'd')->fields('d')->orderBy('did')->execute()->fetchAll();
  }

  /**
   * A download beacon writes one download row and no hit or visit.
   */
  public function testDownload(): void {
    $this->assertTrue($this->record($this->download('https://www.example.com/sites/default/files/apps/localhostly/Localhostly-1.2.zip')));
    $this->assertTrue($this->record($this->download('https://github.com/acme/tool/releases/download/v1/tool.zip')));
    $rows = $this->downloads();
    $this->assertCount(2, $rows);
    $this->assertSame('/sites/default/files/apps/localhostly/localhostly-1.2.zip', $rows[0]->file);
    $this->assertSame('github.com/acme/tool/releases/download/v1/tool.zip', $rows[1]->file);
    $this->assertSame(20260311, (int) $rows[0]->day);
    $this->assertSame(32, strlen($rows[0]->visitor));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
    $this->assertSame(0, $this->rows('cookieless_stats_visit'));
  }

  /**
   * Download beacons are dropped like hits, and for untracked files.
   */
  public function testDownloadRejected(): void {
    $url = 'http://example.com/files/app.zip';
    // Untracked extension, no extension, not http(s), missing URL.
    $this->assertFalse($this->record($this->download('http://example.com/files/notes.txt')));
    $this->assertFalse($this->record($this->download('http://example.com/files/app')));
    $this->assertFalse($this->record($this->download('ftp://example.com/app.zip')));
    $this->assertFalse($this->record($this->request(['e' => 'd'])));
    // Same checks as a page hit.
    $this->assertFalse($this->record($this->download($url, ['s' => 'bad'])));
    $this->assertFalse($this->record($this->download($url, [], 'Googlebot/2.1')));
    $this->assertFalse($this->record($this->download($url, ['p' => '/admin/content'])));
    // Download counting off.
    $this->config('cookieless_stats.settings')->set('download_extensions', [])->save();
    $this->assertFalse($this->record($this->download($url)));
    $this->assertSame([], $this->downloads());
  }

  /**
   * Download beacons share the flood limit of page hits.
   */
  public function testDownloadFlood(): void {
    $this->config('cookieless_stats.settings')->set('flood_limit', 2)->save();
    $this->assertTrue($this->record($this->request()));
    $this->assertTrue($this->record($this->download('http://example.com/a.zip')));
    $this->assertFalse($this->record($this->download('http://example.com/a.zip')));
  }

  /**
   * Download URLs become keys: path here, host and path elsewhere.
   */
  #[DataProvider('downloadKeyProvider')]
  public function testDownloadKey(string $url, string $expected): void {
    $this->assertSame($expected, Tracker::downloadKey($url, 'www.example.com', ['zip', 'zip']));
  }

  /**
   * Data for testDownloadKey().
   */
  public static function downloadKeyProvider(): array {
    return [
      'own site' => ['https://example.com/files/App.ZIP?v=2#x', '/files/app.zip'],
      'own site, www' => ['http://www.example.com/a%20b.zip', '/a b.zip'],
      'other host' => ['https://CDN.Example.org/x/app.zip', 'cdn.example.org/x/app.zip'],
      'untracked' => ['https://example.com/a.pdf', ''],
      'extension only in query' => ['https://example.com/get?f=a.zip', ''],
      'no host' => ['/files/app.zip', ''],
      'javascript' => ['javascript:alert(1)//a.zip', ''],
    ];
  }

  /**
   * Builds a download route request.
   */
  protected function routeRequest(string $ua = self::UA): Request {
    return Request::create('http://example.com/dl/apps/x/app.zip', 'GET', [], [], [], [
      'HTTP_USER_AGENT' => $ua,
      'REMOTE_ADDR' => '203.0.113.5',
      'HTTP_ACCEPT_LANGUAGE' => 'en',
    ]);
  }

  /**
   * A server-side download passes the same checks as a beacon.
   */
  public function testRecordDownload(): void {
    $this->config('cookieless_stats.settings')->set('flood_limit', 1)->save();
    $tracker = $this->container->get('cookieless_stats.tracker');
    $this->assertTrue($tracker->recordDownload($this->routeRequest(), '/files/apps/x/app.zip'));
    $rows = $this->downloads();
    $this->assertCount(1, $rows);
    $this->assertSame('/files/apps/x/app.zip', $rows[0]->file);
    $this->assertSame(20260311, (int) $rows[0]->day);
    $this->assertSame(32, strlen($rows[0]->visitor));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
    $this->assertSame(0, $this->rows('cookieless_stats_visit'));

    $this->assertFalse($tracker->recordDownload($this->routeRequest('Googlebot/2.1'), '/files/apps/x/app.zip'));
    // A privacy signal is counted without a visitor, outside the
    // per-visitor flood limit.
    $gpc = $this->routeRequest();
    $gpc->headers->set('Sec-GPC', '1');
    $this->assertTrue($tracker->recordDownload($gpc, '/files/apps/x/app.zip'));
    $this->assertSame('', $this->downloads()[1]->visitor);
    // The flood limit of 1 is used up by the first download.
    $this->assertFalse($tracker->recordDownload($this->routeRequest(), '/files/apps/x/app.zip'));
    $this->assertCount(2, $this->downloads());
    $this->config('cookieless_stats.settings')->set('privacy_signals', 'exclude')->save();
    $this->assertFalse($tracker->recordDownload($gpc, '/files/apps/x/app.zip'));
  }

  /**
   * Hits from private or loopback addresses are flagged with a timestamp.
   */
  public function testPrivateClientIpFlagged(): void {
    $state = $this->container->get('state');
    foreach (['10.0.0.1', '127.0.0.1', '::1'] as $ip) {
      $state->delete('cookieless_stats.private_ip_seen');
      $this->assertTrue($this->record($this->request([], self::UA . " $ip", NULL, $ip)), $ip);
      $this->assertSame(self::NOW, $state->get('cookieless_stats.private_ip_seen'), $ip);
    }
  }

  /**
   * Hits from public addresses leave the flag unset.
   */
  public function testPublicClientIpNotFlagged(): void {
    $this->assertTrue($this->record($this->request()));
    $this->assertNull($this->container->get('state')->get('cookieless_stats.private_ip_seen'));
  }

  /**
   * The flag is rewritten at most once an hour.
   */
  public function testPrivateIpFlagThrottled(): void {
    $state = $this->container->get('state');
    $state->set('cookieless_stats.private_ip_seen', self::NOW - 600);
    $this->record($this->request([], self::UA, NULL, '10.0.0.1'));
    $this->assertSame(self::NOW - 600, $state->get('cookieless_stats.private_ip_seen'));
    $state->set('cookieless_stats.private_ip_seen', self::NOW - 3600);
    $this->record($this->request([], self::UA, NULL, '10.0.0.1'));
    $this->assertSame(self::NOW, $state->get('cookieless_stats.private_ip_seen'));
  }

  /**
   * A beacon without Accept-Language is treated as a bot.
   */
  public function testMissingAcceptLanguage(): void {
    $this->assertFalse($this->record($this->request([], self::UA, NULL, '203.0.113.5', ['HTTP_ACCEPT_LANGUAGE' => ''])));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * A beacon sent from another site is rejected.
   */
  public function testCrossSiteBeacon(): void {
    $this->assertFalse($this->record($this->request([], self::UA, NULL, '203.0.113.5', ['HTTP_SEC_FETCH_SITE' => 'cross-site'])));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * A headless browser is caught by its client hint despite a normal UA.
   */
  public function testHeadlessClientHint(): void {
    $this->assertFalse($this->record($this->request([], self::UA, NULL, '203.0.113.5', ['HTTP_SEC_CH_UA' => '"HeadlessChrome";v="120"'])));
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * A download link followed from another site still counts.
   */
  public function testRecordDownloadAllowsCrossSite(): void {
    $tracker = $this->container->get('cookieless_stats.tracker');
    $request = $this->routeRequest();
    $request->headers->set('Sec-Fetch-Site', 'cross-site');
    $this->assertTrue($tracker->recordDownload($request, '/files/apps/x/app.zip'));
    $this->assertCount(1, $this->downloads());
    $request = $this->routeRequest();
    $request->headers->remove('Accept-Language');
    $this->assertFalse($tracker->recordDownload($request, '/files/apps/x/app.zip'));
    $this->assertCount(1, $this->downloads());
  }

  /**
   * Returns today's rejection counts keyed by "page/reason".
   */
  protected function rejected(): array {
    $counts = [];
    foreach ($this->container->get('database')->select('cookieless_stats_rejected', 'r')->fields('r')->execute() as $row) {
      $this->assertSame(20260311, (int) $row->day);
      $counts[$row->page . '/' . $row->reason] = (int) $row->count;
    }
    ksort($counts);
    return $counts;
  }

  /**
   * Rejections are counted per signed page and reason.
   */
  public function testRejectionsCountedPerPage(): void {
    $this->config('cookieless_stats.settings')->set('privacy_signals', 'exclude')->save();
    $bot = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
    $this->record($this->request([], $bot));
    $this->record($this->request([], $bot, NULL, '203.0.113.6'));
    $this->record($this->request([], self::UA, NULL, '203.0.113.5', ['HTTP_ACCEPT_LANGUAGE' => '']));
    $this->record($this->request([], self::UA, NULL, '203.0.113.5', ['HTTP_SEC_GPC' => '1']));
    $this->assertSame(['node:7/headers' => 1, 'node:7/privacy' => 1, 'node:7/ua' => 2], $this->rejected());
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * The page comes from the signed context, never from the forgeable path.
   */
  public function testRejectionUsesSignedPageNotPath(): void {
    for ($i = 1; $i <= 5; $i++) {
      $this->record($this->request(['p' => '/forged/' . $i], 'Googlebot/2.1'));
    }
    $this->assertSame(['node:7/ua' => 5], $this->rejected());
  }

  /**
   * A hit over the flood limit is counted as a flood rejection.
   */
  public function testFloodRejectionCounted(): void {
    $this->config('cookieless_stats.settings')->set('flood_limit', 2)->save();
    $this->assertTrue($this->record($this->request()));
    $this->assertTrue($this->record($this->request()));
    $this->assertFalse($this->record($this->request()));
    $this->assertSame(['node:7/flood' => 1], $this->rejected());
  }

  /**
   * Excluded roles and paths are configuration, not traffic: not counted.
   */
  public function testExcludedRoleAndPathNotCounted(): void {
    $account = $this->createMock('Drupal\Core\Session\AccountInterface');
    $account->method('getRoles')->willReturn(['authenticated', 'administrator']);
    $this->container->set('current_user', $account);
    $this->assertFalse($this->record($this->request(['p' => '/admin/content'], 'Googlebot/2.1')));
    $this->assertFalse($this->record($this->request()));
    $this->assertSame([], $this->rejected());
  }

  /**
   * Rejections on the download route have no page.
   */
  public function testDownloadRouteRejectionUnattributed(): void {
    $this->assertFalse($this->container->get('cookieless_stats.tracker')->recordDownload($this->routeRequest('Googlebot/2.1'), '/files/apps/x/app.zip'));
    $this->assertSame(['/ua' => 1], $this->rejected());
  }

  /**
   * Rejection writes per client address are capped within the flood window.
   */
  public function testRejectionCountingBounded(): void {
    // The cap is the per-IP flood limit: 1 x IP_FLOOD_FACTOR = 5.
    $this->config('cookieless_stats.settings')->set('flood_limit', 1)->save();
    for ($i = 0; $i < 12; $i++) {
      $this->assertFalse($this->record($this->request([], 'Googlebot/2.1')));
    }
    $this->assertSame(['node:7/ua' => Tracker::IP_FLOOD_FACTOR], $this->rejected());
    // Another address is counted on its own.
    $this->record($this->request([], 'Googlebot/2.1', NULL, '203.0.113.77'));
    $this->assertSame(['node:7/ua' => Tracker::IP_FLOOD_FACTOR + 1], $this->rejected());
  }

}
