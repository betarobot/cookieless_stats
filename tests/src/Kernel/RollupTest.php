<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\cookieless_stats\Aggregator;
use Drupal\cookieless_stats\Rollup;
use Drupal\cookieless_stats\Tracker;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests aggregation, node counters, pruning and the rollup budget.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class RollupTest extends KernelTestBase {

  /**
   * A desktop Chrome user agent.
   */
  const DESKTOP = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

  /**
   * A mobile Safari user agent.
   */
  const MOBILE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

  /**
   * Seed day start: 2026-03-10 12:00:00 UTC (14:00 in Riga).
   */
  const T0 = 1773144000;

  /**
   * The seeded day.
   */
  const DAY = 20260310;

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
      'cookieless_stats_hit',
      'cookieless_stats_visit',
      'cookieless_stats_download',
      'cookieless_stats_daily',
      'cookieless_stats_node',
      'cookieless_stats_rejected',
    ]);
    $this->installConfig(['cookieless_stats', 'system']);
    $this->config('system.date')->set('timezone.default', 'Europe/Riga')->save();
    $this->setNow(self::T0);
  }

  /**
   * Sets the mock time.
   */
  protected function setNow(int $ts): void {
    $this->container->get('datetime.time')->now = $ts;
  }

  /**
   * Records one hit.
   */
  protected function hit(int $ts, string $ip, string $ua, string $path, array $ctx, string $ref = '', array $server = []): void {
    $this->setNow($ts);
    $page = $this->container->get('cookieless_stats.page_context');
    $c = $page->encode($ctx);
    $request = Request::create('http://example.com/_c/e', 'POST', [], [], [], $server + [
      'HTTP_USER_AGENT' => $ua,
      'REMOTE_ADDR' => $ip,
      'HTTP_ACCEPT_LANGUAGE' => 'en',
      'CONTENT_TYPE' => 'application/json',
    ], json_encode(['p' => $path, 'r' => $ref, 'c' => $c, 's' => $page->sign($c)]));
    $this->assertTrue($this->container->get('cookieless_stats.tracker')->record($request), $path);
  }

  /**
   * Seeds the seeded day: 2 visitors, 3 visits, 5 hits.
   *
   * Visitor A (desktop): visit 1 google.com -> /blog -> /a1; visit 2 direct
   * /contact. Visitor B (mobile): visit 3 bing.com -> /tags/x -> /a1.
   */
  protected function seed(): void {
    $a = '203.0.113.1';
    $b = '203.0.113.2';
    $node = ['t' => 'node', 'k' => '12', 'b' => 'article', 'f' => 0];
    $this->hit(self::T0, $a, self::DESKTOP, '/blog', ['t' => 'view', 'k' => 'blog:page_1', 'b' => 'blog', 'f' => 0], 'https://www.google.com/search?q=x');
    $this->hit(self::T0 + 60, $a, self::DESKTOP, '/a1', $node, 'http://example.com/blog');
    $route = ['t' => 'route', 'k' => 'contact.form', 'b' => '', 'f' => 0];
    $this->hit(self::T0 + 3600, $a, self::DESKTOP, '/contact', $route);
    $this->hit(self::T0 + 600, $b, self::MOBILE, '/tags/x', ['t' => 'term', 'k' => '4', 'b' => 'tags', 'f' => 0], 'https://bing.com/');
    $this->hit(self::T0 + 660, $b, self::MOBILE, '/a1', $node, 'http://example.com/tags/x');
  }

  /**
   * Moves the clock to the day after the seeded day.
   */
  protected function tomorrow(int $days = 1): void {
    $this->setNow(self::T0 + $days * 86400);
  }

  /**
   * Returns daily rows keyed by "dim:dkey" for a day.
   */
  protected function daily(int $day = self::DAY): array {
    $rows = [];
    $result = $this->container->get('database')->select('cookieless_stats_daily', 'd')
      ->fields('d')->condition('day', $day)->orderBy('dim')->orderBy('dkey')->execute();
    foreach ($result as $row) {
      $rows[$row->dim . ':' . $row->dkey] = [
        (int) $row->pageviews,
        (int) $row->visitors,
        (int) $row->visits,
        (int) $row->entries,
        (int) $row->exits,
      ];
    }
    return $rows;
  }

  /**
   * Counts rows of a table.
   */
  protected function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

  /**
   * Path and referrer dimensions are capped, the rest summed in (other).
   */
  public function testDimensionCap(): void {
    $db = $this->container->get('database');
    $cap = Aggregator::DIM_LIMIT;
    $extra = 6;
    $hit = $db->insert('cookieless_stats_hit')->fields([
      'ts', 'day', 'hour', 'visitor', 'vid', 'path', 'type', 'pkey', 'is_entry',
    ]);
    $visit = $db->insert('cookieless_stats_visit')->fields([
      'day', 'visitor', 'referrer_host', 'device', 'browser', 'pageviews',
    ]);
    for ($i = 0; $i < $cap + $extra; $i++) {
      $hit->values([self::T0, self::DAY, 12, str_repeat('a', 32), $i + 1, sprintf('/p%04d', $i), 'route', 'r', 1]);
      $visit->values([self::DAY, str_repeat('a', 32), sprintf('h%04d.example', $i), 'desktop', 'Chrome', 1]);
    }
    // A late-sorting path and host that are nevertheless the busiest.
    for ($j = 0; $j < 3; $j++) {
      $hit->values([self::T0, self::DAY, 12, str_repeat('b', 32), 5000 + $j, '/zzz-heavy', 'route', 'r', 1]);
      $visit->values([self::DAY, str_repeat('b', 32), 'zzz-heavy.example', 'desktop', 'Chrome', 1]);
    }
    $hit->execute();
    $visit->execute();

    $rows = [];
    foreach ($this->container->get('cookieless_stats.aggregator')->computeDay(self::DAY) as $row) {
      $rows[$row['dim']][$row['dkey']] = $row;
    }
    foreach (['path' => '/zzz-heavy', 'referrer' => 'zzz-heavy.example'] as $dim => $heavy) {
      $this->assertCount($cap + 1, $rows[$dim], $dim);
      $this->assertArrayHasKey($heavy, $rows[$dim]);
      $this->assertArrayHasKey('(other)', $rows[$dim]);
    }
    // The cap keeps 999 of the 1006 uniform keys plus the heavy one.
    $this->assertSame($extra + 1, $rows['path']['(other)']['pageviews']);
    $this->assertSame($extra + 1, $rows['referrer']['(other)']['visits']);
    // Totals stay exact.
    $this->assertSame($cap + $extra + 3, $rows['total']['']['pageviews']);
    // Other dimensions are not capped.
    $this->assertArrayNotHasKey('(other)', $rows['device']);
  }

  /**
   * Tests exact computeDay numbers.
   */
  public function testComputeDay(): void {
    $this->seed();
    $this->assertSame(3, $this->rows('cookieless_stats_visit'));
    $rows = [];
    foreach ($this->container->get('cookieless_stats.aggregator')->computeDay(self::DAY) as $row) {
      $rows[$row['dim'] . ':' . $row['dkey']] = [
        $row['pageviews'],
        $row['visitors'],
        $row['visits'],
        $row['entries'],
        $row['exits'],
      ];
    }
    // Order: pageviews, visitors, visits, entries, exits.
    $this->assertSame([5, 2, 3, 3, 3], $rows['total:']);
    $this->assertSame([1, 1, 1, 1, 0], $rows['page:view:blog:page_1']);
    $this->assertSame([2, 2, 2, 0, 2], $rows['page:node:12']);
    $this->assertSame([1, 1, 1, 1, 1], $rows['page:route:contact.form']);
    $this->assertSame([2, 2, 2, 0, 2], $rows['bundle:node:article']);
    $this->assertSame([1, 1, 1, 1, 0], $rows['bundle:view:blog']);
    $this->assertSame([1, 1, 1, 1, 0], $rows['bundle:term:tags']);
    $this->assertSame([1, 1, 1, 1, 1], $rows['bundle:route:contact']);
    $this->assertArrayNotHasKey('bundle:route:', $rows);
    $this->assertSame([2, 2, 2, 0, 2], $rows['path:/a1']);
    $this->assertSame([2, 1, 1, 1, 0], $rows['referrer:google.com']);
    $this->assertSame([2, 1, 1, 1, 0], $rows['referrer:bing.com']);
    $this->assertSame([1, 1, 1, 1, 0], $rows['referrer:(direct)']);
    $this->assertArrayNotHasKey('referrer:(internal)', $rows);
    $this->assertSame(2, $rows['device:desktop'][2]);
    $this->assertSame(1, $rows['device:mobile'][2]);
    $this->assertSame(2, $rows['browser:Chrome'][2]);
    $this->assertSame(1, $rows['browser:Safari'][2]);
    $this->assertSame([4, 0, 0, 0, 0], $rows['hour:14']);
    $this->assertSame([1, 0, 0, 0, 0], $rows['hour:15']);

    $exits = 0;
    foreach ($rows as $key => $values) {
      if (str_starts_with($key, 'path:')) {
        $exits += $values[4];
      }
    }
    $this->assertSame($rows['total:'][2], $exits, 'Exit count equals visit count.');
  }

  /**
   * Visit totals are exact, and their cost does not explode with visitors.
   */
  public function testVisitTotalsScale(): void {
    $visits = 10000;
    $database = $this->container->get('database');
    // One day where every visit is a new visitor, one with a single visitor.
    foreach ([self::DAY => $visits, self::DAY + 1 => 1] as $day => $visitors) {
      foreach (array_chunk(range(0, $visits - 1), 500) as $chunk) {
        $insert = $database->insert('cookieless_stats_visit')
          ->fields(['day', 'visitor', 'device', 'browser', 'pageviews']);
        foreach ($chunk as $i) {
          $insert->values([$day, md5((string) ($i % $visitors)), $i % 4 ? 'desktop' : 'mobile', 'Chrome', 2]);
        }
        $insert->execute();
      }
    }

    $aggregator = $this->container->get('cookieless_stats.aggregator');
    $cost = [];
    foreach ([self::DAY, self::DAY + 1] as $day) {
      $runs = [];
      for ($i = 0; $i < 3; $i++) {
        // CPU time, so other processes on the machine do not matter.
        $before = getrusage();
        $rows[$day] = $aggregator->computeDay($day);
        $after = getrusage();
        $runs[] = ($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) * 1000000 + $after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec'];
      }
      $cost[$day] = min($runs);
    }

    $many = array_column($rows[self::DAY], NULL, 'dkey');
    foreach (['Chrome' => 10000, 'desktop' => 7500, 'mobile' => 2500] as $dkey => $count) {
      $this->assertSame($count * 2, $many[$dkey]['pageviews']);
      $this->assertSame($count, $many[$dkey]['visitors']);
      $this->assertSame($count, $many[$dkey]['visits']);
    }
    $this->assertSame(1, array_column($rows[self::DAY + 1], NULL, 'dkey')['Chrome']['visitors']);
    $this->assertLessThan(8 * $cost[self::DAY + 1], $cost[self::DAY], 'Distinct visitors cost about as much as one visitor.');
  }

  /**
   * Reduced hits add page views only.
   */
  public function testReducedHits(): void {
    $this->seed();
    $node = ['t' => 'node', 'k' => '12', 'b' => 'article', 'f' => 0];
    $gpc = ['HTTP_SEC_GPC' => '1'];
    $this->hit(self::T0 + 120, '203.0.113.9', self::MOBILE, '/a1', $node, 'https://duckduckgo.com/', $gpc);
    $this->hit(self::T0 + 180, '203.0.113.9', self::MOBILE, '/a1', $node, '', $gpc);
    $this->assertSame(3, $this->rows('cookieless_stats_visit'));
    $rows = [];
    foreach ($this->container->get('cookieless_stats.aggregator')->computeDay(self::DAY) as $row) {
      $rows[$row['dim'] . ':' . $row['dkey']] = [
        $row['pageviews'],
        $row['visitors'],
        $row['visits'],
        $row['entries'],
        $row['exits'],
      ];
    }
    // Order: pageviews, visitors, visits, entries, exits.
    $this->assertSame([7, 2, 3, 3, 3], $rows['total:']);
    $this->assertSame([4, 2, 2, 0, 2], $rows['page:node:12']);
    $this->assertSame([4, 2, 2, 0, 2], $rows['path:/a1']);
    $this->assertSame([6, 0, 0, 0, 0], $rows['hour:14']);
    $this->assertArrayNotHasKey('referrer:duckduckgo.com', $rows);
    $this->assertSame(1, $rows['device:mobile'][2]);
  }

  /**
   * Reduced hits and downloads add no visitor to node or download counts.
   */
  public function testReducedNodeAndDownloadVisitors(): void {
    $node = ['t' => 'node', 'k' => '12', 'b' => 'article', 'f' => 0];
    $this->hit(self::T0, '203.0.113.1', self::DESKTOP, '/a1', $node);
    $this->hit(self::T0 + 60, '203.0.113.2', self::DESKTOP, '/a1', $node, '', ['HTTP_DNT' => '1']);
    $this->container->get('cookieless_stats.rollup')->refreshNodeCounters();
    $row = $this->container->get('database')->select('cookieless_stats_node', 'n')
      ->fields('n')->condition('nid', 12)->execute()->fetchObject();
    $this->assertSame(2, (int) $row->views_30d);
    $this->assertSame(1, (int) $row->visitors_30d);

    $this->container->get('cookieless_stats.tracker')->recordDownload(
      Request::create('http://example.com/dl/x.zip', 'GET', [], [], [], [
        'HTTP_USER_AGENT' => self::DESKTOP,
        'REMOTE_ADDR' => '203.0.113.2',
        'HTTP_ACCEPT_LANGUAGE' => 'en',
        'HTTP_SEC_GPC' => '1',
      ]),
      '/x.zip',
    );
    $downloads = array_values(array_filter(
      $this->container->get('cookieless_stats.aggregator')->computeDay(self::DAY),
      fn(array $row) => $row['dim'] === 'download',
    ));
    $this->assertSame([1, 0], [$downloads[0]['pageviews'], $downloads[0]['visitors']]);
  }

  /**
   * Hits sharing a timestamp: the highest hid is the exit.
   */
  public function testExitTieBreak(): void {
    $ip = '203.0.113.1';
    $this->hit(self::T0, $ip, self::DESKTOP, '/one', ['t' => 'route', 'k' => 'r.one', 'b' => '', 'f' => 0]);
    $this->hit(self::T0, $ip, self::DESKTOP, '/one', ['t' => 'route', 'k' => 'r.two', 'b' => '', 'f' => 0]);
    $rows = [];
    foreach ($this->container->get('cookieless_stats.aggregator')->computeDay(self::DAY) as $row) {
      $rows[$row['dim'] . ':' . $row['dkey']] = $row['exits'];
    }
    $this->assertSame(0, $rows['page:route:r.one']);
    $this->assertSame(1, $rows['page:route:r.two']);
  }

  /**
   * Only past days without a daily total are pending; today is never rolled.
   */
  public function testPendingDays(): void {
    $this->seed();
    $this->assertSame([], $this->container->get('cookieless_stats.rollup')->pendingDays());
    $this->tomorrow();
    $this->assertSame([self::DAY], $this->container->get('cookieless_stats.rollup')->pendingDays());
    $this->container->get('cookieless_stats.rollup')->run();
    $this->assertSame([], $this->container->get('cookieless_stats.rollup')->pendingDays());
  }

  /**
   * Tests that running twice yields identical daily rows.
   *
   * Pins RF 5.
   */
  public function testRunIsIdempotent(): void {
    $this->seed();
    $this->tomorrow();
    $rollup = $this->container->get('cookieless_stats.rollup');
    $this->assertSame(1, $rollup->run());
    $first = $this->daily();
    $this->assertNotEmpty($first);
    $this->assertSame(0, $rollup->run());
    $rollup->rollupDay(self::DAY);
    $this->assertSame($first, $this->daily());
  }

  /**
   * Raw rows are kept until retention passes, and only if rolled up.
   */
  public function testPrune(): void {
    $this->config('cookieless_stats.settings')->set('raw_retention_days', 2)->save();
    $this->seed();
    $rollup = $this->container->get('cookieless_stats.rollup');

    // Not rolled up: never pruned, however old.
    $this->tomorrow(10);
    $rollup->prune();
    $this->assertSame(5, $this->rows('cookieless_stats_hit'));
    $this->assertSame(3, $this->rows('cookieless_stats_visit'));

    // Rolled up, but within retention: kept.
    $this->tomorrow();
    $rollup->run();
    $rollup->prune();
    $this->assertSame(5, $this->rows('cookieless_stats_hit'));

    // Retention passed: raw rows go, daily stays.
    $this->tomorrow(2);
    $rollup->prune();
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
    $this->assertSame(0, $this->rows('cookieless_stats_visit'));
    $this->assertNotEmpty($this->daily());
    $this->assertSame([], $rollup->pendingDays());
  }

  /**
   * Daily rows older than the aggregate retention are deleted.
   */
  public function testAggregateRetention(): void {
    $this->seed();
    $this->tomorrow();
    $rollup = $this->container->get('cookieless_stats.rollup');
    $rollup->run();
    $this->tomorrow(5);
    $rollup->prune();
    $this->assertNotEmpty($this->daily(), 'Kept forever by default.');
    $this->config('cookieless_stats.settings')->set('aggregate_retention_days', 3)->save();
    $rollup->prune();
    $this->assertSame([], $this->daily());
  }

  /**
   * A tiny budget still rolls one day; maxDays caps the count.
   */
  public function testBudget(): void {
    $node = ['t' => 'node', 'k' => '12', 'b' => 'article', 'f' => 0];
    foreach ([0, 1, 2] as $i) {
      $this->hit(self::T0 + $i * 86400, '203.0.113.1', self::DESKTOP, '/a1', $node);
    }
    $this->setNow(self::T0 + 5 * 86400);
    $rollup = $this->container->get('cookieless_stats.rollup');
    $this->assertCount(3, $rollup->pendingDays());
    $this->assertSame(1, $rollup->run(0, 1));
    $this->assertSame([20260311, 20260312], $rollup->pendingDays());
    $this->assertSame(1, $rollup->run(0, 31));
    $this->assertSame(1, $rollup->run(0, 31));
    $this->assertSame(0, $rollup->run(0, 31));
    $this->assertSame([], $rollup->pendingDays());
  }

  /**
   * Node windows: 7 days include today and exclude the eighth day back.
   */
  public function testRefreshNodeCounters(): void {
    $node = ['t' => 'node', 'k' => '12', 'b' => 'article', 'f' => 0];
    // Today is T0 + 10 days (2026-03-20).
    $today = self::T0 + 10 * 86400;
    $day = 86400;
    $this->hit($today - 30 * $day, '203.0.113.1', self::DESKTOP, '/a1', $node);
    $this->hit($today - 29 * $day, '203.0.113.1', self::DESKTOP, '/a1', $node);
    $this->hit($today - 7 * $day, '203.0.113.1', self::DESKTOP, '/a1', $node);
    $this->hit($today - 6 * $day, '203.0.113.1', self::DESKTOP, '/a1', $node);
    $this->hit($today - 6 * $day, '203.0.113.2', self::DESKTOP, '/a1', $node);
    $this->hit($today - $day, '203.0.113.2', self::DESKTOP, '/a1', $node);
    $this->hit($today, '203.0.113.3', self::DESKTOP, '/a1', $node);
    $this->setNow($today);
    $rollup = $this->container->get('cookieless_stats.rollup');
    $rollup->run();

    $cache = $this->container->get('cache.default');
    $cache->set('node12', 1, -1, ['cookieless_stats:node:12']);
    $rollup->refreshNodeCounters();
    $row = $this->container->get('database')->select('cookieless_stats_node', 'n')
      ->fields('n')->condition('nid', 12)->execute()->fetchObject();
    // 7 days are today and the six before it: day -7 is excluded.
    $this->assertSame(4, (int) $row->views_7d);
    // 30 days are today and the 29 before it: day -30 is excluded.
    $this->assertSame(6, (int) $row->views_30d);
    $this->assertSame(6, (int) $row->visitors_30d);
    $this->assertSame(7, (int) $row->total_views);
    $this->assertFalse($cache->get('node12'), 'Changed counters invalidate the node tag.');

    $cache->set('node12', 1, -1, ['cookieless_stats:node:12']);
    $rollup->refreshNodeCounters();
    $this->assertNotFalse($cache->get('node12'), 'Unchanged counters leave the tag alone.');
  }

  /**
   * Records one download.
   */
  protected function download(int $ts, string $ip, string $url): void {
    $this->setNow($ts);
    $page = $this->container->get('cookieless_stats.page_context');
    $c = $page->encode(['t' => 'node', 'k' => '12', 'b' => 'article', 'f' => 0]);
    $request = Request::create('http://example.com/_c/e', 'POST', [], [], [], [
      'HTTP_USER_AGENT' => self::DESKTOP,
      'REMOTE_ADDR' => $ip,
      'HTTP_ACCEPT_LANGUAGE' => 'en',
      'CONTENT_TYPE' => 'application/json',
    ], json_encode(['e' => 'd', 'd' => $url, 'p' => '/a1', 'r' => '', 'c' => $c, 's' => $page->sign($c)]));
    $this->assertTrue($this->container->get('cookieless_stats.tracker')->record($request), $url);
  }

  /**
   * Downloads are aggregated per file without touching page metrics.
   */
  public function testDownloadDimension(): void {
    $this->seed();
    $this->download(self::T0 + 100, '203.0.113.1', 'http://example.com/app.zip');
    $this->download(self::T0 + 200, '203.0.113.1', 'http://example.com/app.zip');
    $this->download(self::T0 + 300, '203.0.113.2', 'http://example.com/app.zip');
    $this->download(self::T0 + 400, '203.0.113.2', 'https://cdn.example.org/app.zip');
    $this->tomorrow();
    $this->container->get('cookieless_stats.rollup')->run();
    $rows = $this->daily();
    $this->assertSame([3, 2, 0, 0, 0], $rows['download:/app.zip']);
    $this->assertSame([1, 1, 0, 0, 0], $rows['download:cdn.example.org/app.zip']);
    $this->assertSame([5, 2, 3, 3, 3], $rows['total:']);
  }

  /**
   * A day with downloads only is rolled up once and then pruned.
   */
  public function testDownloadOnlyDay(): void {
    $this->config('cookieless_stats.settings')->set('raw_retention_days', 1)->save();
    $this->download(self::T0, '203.0.113.1', 'http://example.com/app.zip');
    $rollup = $this->container->get('cookieless_stats.rollup');
    $this->tomorrow();
    $this->assertSame([self::DAY], $rollup->pendingDays());
    $this->assertSame(1, $rollup->run());
    $this->assertSame([], $rollup->pendingDays());
    $rows = $this->daily();
    $this->assertSame([0, 0, 0, 0, 0], $rows['total:']);
    $this->assertSame([1, 1, 0, 0, 0], $rows['download:/app.zip']);
    $rollup->prune();
    $this->assertSame(0, $this->rows('cookieless_stats_download'));
  }

  /**
   * Rejection counts follow the daily aggregate retention.
   */
  public function testPruneRejected(): void {
    $db = $this->container->get('database');
    foreach ([20251209, 20251210, 20260207, 20260208] as $day) {
      $db->insert('cookieless_stats_rejected')
        ->fields(['day' => $day, 'page' => 'node:1', 'reason' => 'ua', 'count' => 1])
        ->execute();
    }
    $rollup = $this->container->get('cookieless_stats.rollup');
    $this->config('cookieless_stats.settings')->set('aggregate_retention_days', 0)->save();
    $rollup->prune();
    // Kept forever setting still caps rejections at 90 days: 2025-12-10 stays.
    $days = $db->select('cookieless_stats_rejected', 'r')->fields('r', ['day'])->orderBy('day')->execute()->fetchCol();
    $this->assertSame(['20251210', '20260207', '20260208'], array_map('strval', $days));
    // Today is 2026-03-10; 30 days back is 2026-02-08.
    $this->config('cookieless_stats.settings')->set('aggregate_retention_days', 30)->save();
    $rollup->prune();
    $days = $db->select('cookieless_stats_rejected', 'r')->fields('r', ['day'])->execute()->fetchCol();
    $this->assertSame(['20260208'], array_map('strval', $days));
  }

  /**
   * Trailing spaces in normalized or legacy raw paths never collide on rollup.
   */
  public function testTrailingSpacePathsMerge(): void {
    $this->assertSame('/news/item', Tracker::normalizePath('/news/item%20'));
    $this->assertSame('/news/item', Tracker::normalizePath('/news/item%20/'));

    $db = $this->container->get('database');
    foreach (['/news/item', '/news/item '] as $i => $path) {
      $db->insert('cookieless_stats_hit')->fields([
        'ts' => self::T0 + $i,
        'day' => self::DAY,
        'hour' => 12,
        'host' => 'example.org',
        'visitor' => str_repeat((string) ($i + 1), 32),
        'vid' => $i + 1,
        'path' => $path,
        'type' => 'node',
        'pkey' => '99',
        'bundle' => 'article',
        'is_entry' => 1,
      ])->execute();
    }
    $this->tomorrow();
    $this->assertSame(1, $this->container->get('cookieless_stats.rollup')->run());
    $rows = $this->daily();
    $this->assertSame([2, 2, 2, 2, 2], $rows['path:/news/item']);
    $this->assertSame([2, 2, 2, 2, 2], $rows['page_path:node:99|/news/item']);
  }

  /**
   * Concurrent rollup attempts yield cleanly when the rollup lock is held.
   */
  public function testRollupSkipsWhenLocked(): void {
    $this->seed();
    $this->tomorrow();
    $lock = $this->createMock('Drupal\Core\Lock\LockBackendInterface');
    $lock->expects($this->once())->method('acquire')->with(Rollup::LOCK_NAME)->willReturn(FALSE);
    $lock->expects($this->never())->method('release');
    $rollup = new Rollup(
      $this->container->get('database'),
      $this->container->get('config.factory'),
      $this->container->get('datetime.time'),
      $this->container->get('cookieless_stats.aggregator'),
      $this->container->get('cache_tags.invalidator'),
      $lock,
    );
    $this->assertSame(0, $rollup->run());
    $this->assertSame([self::DAY], $rollup->pendingDays());
  }

}
