<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\cookieless_stats\Aggregator;
use Drupal\cookieless_stats\Range;
use Drupal\cookieless_stats\Rollup;
use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the read-side report queries.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class ReportTest extends KernelTestBase {

  /**
   * Now: Tuesday 2026-03-10 12:00:00 UTC (14:00 in Riga).
   */
  const T0 = 1773144000;

  /**
   * Today in the site timezone.
   */
  const TODAY = 20260310;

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
    $container->getDefinition('cookieless_stats.aggregator')->setClass(CountingAggregator::class);
    $container->getDefinition('cookieless_stats.rollup')->setClass(CountingRollup::class);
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
    $this->container->get('datetime.time')->now = self::T0;
  }

  /**
   * Returns the report service.
   */
  protected function report() {
    return $this->container->get('cookieless_stats.report');
  }

  /**
   * Seeds one daily row.
   */
  protected function daily(int $day, string $dim, string $dkey, int $pv, int $visitors, int $visits = 0, int $entries = 0, int $exits = 0): void {
    $this->container->get('database')->insert('cookieless_stats_daily')->fields([
      'day' => $day,
      'dim' => $dim,
      'dkey' => $dkey,
      'pageviews' => $pv,
      'visitors' => $visitors,
      'visits' => $visits,
      'entries' => $entries,
      'exits' => $exits,
    ])->execute();
  }

  /**
   * Seeds one raw hit.
   */
  protected function rawHit(int $day, int $hour, string $visitor, int $vid, string $path = '/a', string $type = 'node', string $pkey = '1'): void {
    $this->container->get('database')->insert('cookieless_stats_hit')->fields([
      'ts' => self::T0,
      'day' => $day,
      'hour' => $hour,
      'visitor' => $visitor,
      'vid' => $vid,
      'path' => $path,
      'type' => $type,
      'pkey' => $pkey,
      'bundle' => 'article',
      'is_entry' => 1,
    ])->execute();
  }

  /**
   * Seeds three past days and two hits today.
   */
  protected function seed(): void {
    $this->daily(20260306, 'total', '', 10, 4, 5, 5, 5);
    $this->daily(20260307, 'total', '', 5, 2, 2, 2, 2);
    $this->daily(20260309, 'total', '', 3, 1, 1, 1, 1);
    $this->rawHit(self::TODAY, 14, str_repeat('a', 32), 1);
    $this->rawHit(self::TODAY, 14, str_repeat('b', 32), 2);
  }

  /**
   * Totals sum stored days and today's raw hits.
   */
  public function testTotalsMergeStoredAndToday(): void {
    $this->seed();
    $totals = $this->report()->totals(new Range(20260306, 20260310));
    $this->assertSame(['pageviews' => 20, 'visitors' => 9, 'visits' => 10, 'entries' => 10, 'exits' => 10], $totals);
  }

  /**
   * A past day with raw hits but no daily rows yet is computed in memory.
   */
  public function testPendingDayIsMerged(): void {
    $this->seed();
    $this->rawHit(20260308, 9, str_repeat('c', 32), 3);
    $totals = $this->report()->totals(new Range(20260308, 20260308));
    $this->assertSame(1, $totals['pageviews']);
    $this->assertSame(1, $totals['visitors']);
    // Reading never writes.
    $this->assertSame(0, (int) $this->container->get('database')->select('cookieless_stats_daily')->condition('day', 20260308)->countQuery()->execute()->fetchField());
  }

  /**
   * A stored day is not counted twice when raw hits are still present.
   */
  public function testStoredDayIgnoresItsRawHits(): void {
    $this->seed();
    $this->rawHit(20260307, 9, str_repeat('c', 32), 3);
    $totals = $this->report()->totals(new Range(20260307, 20260307));
    $this->assertSame(5, $totals['pageviews']);
  }

  /**
   * Series zero-fills missing days.
   */
  public function testSeriesZeroFills(): void {
    $this->seed();
    $series = $this->report()->series(new Range(20260306, 20260310));
    $this->assertSame(['2026-03-06', '2026-03-07', '2026-03-08', '2026-03-09', '2026-03-10'], $series['labels']);
    $this->assertSame([4, 2, 0, 1, 2], $series['visitors']);
    $this->assertSame([10, 5, 0, 3, 2], $series['pageviews']);
  }

  /**
   * Ranges over 120 days are bucketed by ISO week, labeled by Monday.
   */
  public function testWeeklyBuckets(): void {
    // 2025-08-23 (Saturday) to 2026-03-10: 200 days, partial first week.
    $range = new Range(20250823, 20260310);
    $this->assertSame(200, $range->length());
    $this->daily(20250823, 'total', '', 7, 3);
    $this->daily(20250824, 'total', '', 1, 1);
    $this->daily(20250825, 'total', '', 5, 2);
    $series = $this->report()->series($range);
    $this->assertSame('2025-08-18', $series['labels'][0]);
    $this->assertSame('2026-03-09', end($series['labels']));
    foreach ($series['labels'] as $label) {
      $this->assertSame('1', (new \DateTimeImmutable($label))->format('N'), $label);
    }
    $this->assertCount(30, $series['labels']);
    $this->assertSame(8, $series['pageviews'][0]);
    $this->assertSame(4, $series['visitors'][0]);
    $this->assertSame(5, $series['pageviews'][1]);
    $this->assertCount(30, $series['visitors']);
  }

  /**
   * KPI change is NULL without a previous period, a percentage otherwise.
   */
  public function testKpis(): void {
    $this->seed();
    $range = new Range(20260306, 20260310);
    $kpis = $this->report()->kpis($range);
    $this->assertSame(9, $kpis['visitors']['value']);
    $this->assertSame(10, $kpis['visits']['value']);
    $this->assertSame(20, $kpis['pageviews']['value']);
    $this->assertSame(2.0, (float) $kpis['pages_per_visit']['value']);
    $this->assertNull($kpis['visitors']['change']);
    $this->assertNull($kpis['pages_per_visit']['change']);

    $this->daily(20260304, 'total', '', 2, 2, 2);
    $this->daily(20260305, 'total', '', 0, 0, 0);
    $this->daily(20260303, 'total', '', 0, 0, 0);
    $this->daily(20260302, 'total', '', 0, 0, 0);
    $this->daily(20260301, 'total', '', 0, 0, 0);
    $kpis = $this->report()->kpis(new Range(20260306, 20260310));
    // Previous = 03-01..03-05: 2 visitors; current 9 -> +350%.
    $this->assertSame(350.0, $kpis['visitors']['change']);
    $this->assertSame(900.0, $kpis['pageviews']['change']);
  }

  /**
   * A 2 to 3 change is +50.0.
   */
  public function testKpiChangeFiftyPercent(): void {
    $this->daily(20260307, 'total', '', 2, 2, 2);
    $this->daily(20260309, 'total', '', 3, 3, 3);
    $kpis = $this->report()->kpis(new Range(20260308, 20260309));
    $this->assertSame(50.0, $kpis['visitors']['change']);
  }

  /**
   * Top rows sum across the range, filter by prefix and sort by metric.
   */
  public function testTopPrefixAndSort(): void {
    $this->daily(20260306, 'page', 'view:blog', 5, 2, 2, 1, 0);
    $this->daily(20260307, 'page', 'view:blog', 4, 1, 1, 3, 1);
    $this->daily(20260306, 'page', 'view:news', 9, 3, 3, 2, 4);
    $this->daily(20260306, 'page', 'node:1', 50, 9, 9, 9, 9);
    $this->daily(20260306, 'page', 'view_x', 50, 9, 9, 9, 9);
    $rows = $this->report()->top(new Range(20260306, 20260307), 'page', 2, 'entries', 'view:');
    $this->assertSame(['view:blog', 'view:news'], array_column($rows, 'dkey'));
    $this->assertSame(9, $rows[0]['pageviews']);
    $this->assertSame(3, $rows[0]['visitors']);
    $this->assertSame(4, $rows[0]['entries']);
    $this->assertSame(1, $rows[0]['exits']);

    $landings = $this->report()->landings(new Range(20260306, 20260307), 'view:');
    $this->assertSame('view:blog', $landings[0]['dkey']);
    $exits = $this->report()->exits(new Range(20260306, 20260307), 'view:');
    $this->assertSame('view:news', $exits[0]['dkey']);
  }

  /**
   * An exact key list restricts stored and live rows; empty means none.
   */
  public function testTopKeysFilter(): void {
    $this->daily(20260306, 'page', 'node:5', 5, 2);
    $this->daily(20260306, 'page', 'node:50', 9, 2);
    $this->daily(20260306, 'page', 'node:6', 7, 2);
    $this->rawHit(self::TODAY, 14, str_repeat('a', 32), 1, '/a', 'node', '5');
    $this->rawHit(self::TODAY, 14, str_repeat('b', 32), 2, '/a', 'node', '7');
    $range = new Range(20260306, 20260310);
    $rows = $this->report()->top($range, 'page', 10, 'pageviews', NULL, ['node:5', 'node:6']);
    $this->assertSame(['node:6', 'node:5'], array_column($rows, 'dkey'));
    $this->assertSame(6, $rows[1]['pageviews']);
    $this->assertSame([], $this->report()->top($range, 'page', 10, 'pageviews', NULL, []));
  }

  /**
   * Landing and exit lists leave out rows whose metric is 0.
   */
  public function testLandingsAndExitsDropZeroRows(): void {
    $this->daily(20260306, 'page', 'node:1', 5, 2, 2, 3, 0);
    $this->daily(20260306, 'page', 'node:2', 9, 2, 2, 0, 4);
    $this->daily(20260306, 'page', 'node:3', 7, 2, 2, 0, 0);
    $range = new Range(20260306, 20260306);
    $this->assertSame(['node:1'], array_column($this->report()->landings($range), 'dkey'));
    $this->assertSame(['node:2'], array_column($this->report()->exits($range), 'dkey'));
    // Other metrics still list every row.
    $this->assertCount(3, $this->report()->top($range, 'page'));
  }

  /**
   * A key list far above the placeholder limit is queried in chunks.
   */
  public function testTopKeysFilterManyKeys(): void {
    $this->daily(20260306, 'page', 'node:5', 5, 2);
    $this->daily(20260306, 'page', 'node:39999', 9, 2);
    $this->daily(20260306, 'page', 'node:40500', 7, 2);
    $this->rawHit(self::TODAY, 14, str_repeat('a', 32), 1, '/a', 'node', '30000');
    $keys = [];
    for ($i = 1; $i <= 40000; $i++) {
      $keys[] = 'node:' . $i;
    }
    $rows = $this->report()->top(new Range(20260306, 20260310), 'page', 10, 'pageviews', NULL, $keys);
    $this->assertSame(['node:39999', 'node:5', 'node:30000'], array_column($rows, 'dkey'));
  }

  /**
   * LIKE wildcards in the prefix are matched literally.
   */
  public function testTopPrefixIsEscaped(): void {
    $this->daily(20260306, 'page', 'view:blog', 5, 2);
    $this->daily(20260306, 'page', 'view_blog', 5, 2);
    $rows = $this->report()->top(new Range(20260306, 20260306), 'page', 10, 'pageviews', 'view_');
    $this->assertSame(['view_blog'], array_column($rows, 'dkey'));
  }

  /**
   * Today's raw hits take part in top().
   */
  public function testTopIncludesToday(): void {
    $this->seed();
    $rows = $this->report()->top(new Range(20260310, 20260310), 'page', 10);
    $this->assertSame('node:1', $rows[0]['dkey']);
    $this->assertSame(2, $rows[0]['pageviews']);
  }

  /**
   * A Tuesday 14:00 hit lands at [1][14].
   */
  public function testHeatmap(): void {
    $this->seed();
    $this->daily(20260309, 'hour', '8', 4, 0);
    $map = $this->report()->heatmap(new Range(20260309, 20260310));
    $this->assertCount(7, $map);
    $this->assertCount(24, $map[0]);
    $this->assertSame(2, $map[1][14]);
    // 2026-03-09 is a Monday.
    $this->assertSame(4, $map[0][8]);
    $this->assertSame(6, array_sum(array_map('array_sum', $map)));
  }

  /**
   * An empty database yields zeros without errors.
   */
  public function testEmpty(): void {
    $report = $this->report();
    $range = new Range(20260101, 20260310);
    $this->assertSame(['pageviews' => 0, 'visitors' => 0, 'visits' => 0, 'entries' => 0, 'exits' => 0], $report->totals($range));
    $kpis = $report->kpis($range);
    foreach (['visitors', 'visits', 'pageviews', 'pages_per_visit'] as $key) {
      $this->assertEquals(0, $kpis[$key]['value']);
      $this->assertNull($kpis[$key]['change']);
    }
    $series = $report->series($range);
    $this->assertCount(69, $series['labels']);
    $this->assertSame(0, array_sum($series['pageviews']));
    $this->assertSame([], $report->top($range, 'page'));
    $this->assertSame(0, array_sum(array_map('array_sum', $report->heatmap($range))));
  }

  /**
   * A full dashboard render computes each live day and pendingDays once.
   */
  public function testLiveDataIsMemoized(): void {
    $this->seed();
    $this->rawHit(20260308, 9, str_repeat('c', 32), 3);
    $report = $this->report();
    $range = new Range(20260306, 20260310);
    $report->kpis($range);
    $report->series($range);
    $report->top($range, 'page');
    $report->top($range, 'path', 5, 'visitors', '/');
    $report->landings($range);
    $report->exits($range);
    $report->heatmap($range);
    $aggregator = $this->container->get('cookieless_stats.aggregator');
    $this->assertEqualsCanonicalizing([20260308 => 1, self::TODAY => 1], $aggregator->calls);
    $this->assertSame([1, 1], array_values($aggregator->calls));
    $this->assertSame(1, $this->container->get('cookieless_stats.rollup')->pendingCalls);
  }

  /**
   * Bot rejections are summed per page within the range; privacy is not.
   */
  public function testFiltered(): void {
    $db = $this->container->get('database');
    $rows = [
      [self::TODAY, 'node:1', 'ua', 3],
      [self::TODAY, 'node:1', 'flood', 1],
      [self::TODAY, 'node:1', 'privacy', 9],
      [self::TODAY, 'node:2', 'headers', 2],
      [20260101, 'node:3', 'ua', 7],
      [self::TODAY, '', 'ua', 4],
    ];
    foreach ($rows as [$day, $page, $reason, $count]) {
      $db->insert('cookieless_stats_rejected')
        ->fields(['day' => $day, 'page' => $page, 'reason' => $reason, 'count' => $count])
        ->execute();
    }
    $range = new Range(20260304, self::TODAY);
    $this->assertSame(['node:1' => 4, 'node:2' => 2], $this->report()->filtered($range));
    $this->assertSame(['node:2' => 2], $this->report()->filtered($range, ['node:2']));
    $this->assertSame(['node:1' => 4], $this->report()->filtered($range, NULL, 1));
    $this->assertSame([], $this->report()->filtered($range, []));
  }

  /**
   * URL path helpers resolve recorded page keys and aggregate prefix paths.
   */
  public function testPathHelpers(): void {
    $this->daily(20260306, 'page_path', 'route:system.404|/missing', 5, 2, 2, 2, 2);
    $this->daily(20260306, 'page_path', 'view:blog:page_1|/blog', 4, 2, 2, 2, 0);
    $this->daily(20260306, 'page_path', 'view:blog:page_2|/blog/archive', 2, 1, 1, 0, 1);
    $this->rawHit(self::TODAY, 14, str_repeat('a', 32), 1, '/blog', 'view', 'blog:page_1');
    $range = new Range(20260306, self::TODAY);

    $pages = $this->report()->pagesForPaths($range, ['/missing', '/blog', '/unseen', '(other)']);
    $this->assertSame([
      '/missing' => 'route:system.404',
      '/blog' => 'view:blog:page_1',
    ], $pages);

    $urls = $this->report()->pathsForPagePrefix($range, 'view:blog:');
    $this->assertSame(['/blog', '/blog/archive'], array_column($urls, 'dkey'));
    $this->assertSame(5, $urls[0]['pageviews']);
    $this->assertSame(2, $urls[1]['pageviews']);
  }

  /**
   * Lists that differ only in sorting share one query of the stored rows.
   */
  public function testTopSharesStoredRows(): void {
    $this->daily(20260306, 'path', '/a', 9, 3, 3, 1, 4);
    $this->daily(20260306, 'path', '/b', 5, 2, 2, 2, 0);
    $this->daily(20260307, 'path', '/c', 1, 1, 1, 0, 0);
    $this->rawHit(self::TODAY, 14, str_repeat('a', 32), 1, '/b');
    $range = new Range(20260306, self::TODAY);
    $report = $this->report();
    // Resolve today's rows first: only the stored rows are counted here.
    $report->totals($range);

    Database::startLog('report');
    $this->assertSame(['/a', '/b', '/c'], array_column($report->top($range, 'path'), 'dkey'));
    $landings = $report->landings($range, NULL, NULL, 'path');
    $this->assertSame(['/b' => 3, '/a' => 1], array_column($landings, 'entries', 'dkey'));
    $this->assertSame(['/a' => 4, '/b' => 1], array_column($report->exits($range, NULL, 'path'), 'exits', 'dkey'));
    // Today's hits are added once per list, not on top of an earlier list.
    $this->assertSame(['/a' => 9, '/b' => 6, '/c' => 1], array_column($report->top($range, 'path'), 'pageviews', 'dkey'));
    $this->assertCount(1, Database::getLog('report'));

    // Another range, prefix, domain or key list has rows of its own.
    $this->assertSame(['/c'], array_column($report->top(new Range(20260307, 20260307), 'path'), 'dkey'));
    $this->assertSame(['/a'], array_column($report->top($range, 'path', 10, 'pageviews', '/a'), 'dkey'));
    $this->assertSame([], $report->top($range, 'path', 10, 'pageviews', NULL, NULL, 'example.com'));
    $this->assertSame(['/c'], array_column($report->top($range, 'path', 10, 'pageviews', NULL, ['/c']), 'dkey'));
  }

  /**
   * URLs are matched exactly, without a pattern match on every stored row.
   */
  public function testPagesForPathsMatchesExactly(): void {
    $this->daily(20260306, 'page_path', 'node:1|/a_b', 2, 1);
    $this->daily(20260306, 'page_path', 'node:2|/axb', 9, 1);
    $this->daily(20260306, 'page_path', 'node:3|/x/a_b', 9, 1);
    $this->daily(20260306, 'page_path', 'node:4|/a|b', 1, 1);
    $range = new Range(20260306, 20260306);
    $report = $this->report();
    Database::startLog('report');
    $this->assertSame(['/a_b' => 'node:1', '/a|b' => 'node:4'], $report->pagesForPaths($range, ['/a_b', '/a|b']));
    $this->assertStringNotContainsString('LIKE', implode(' ', array_column(Database::getLog('report'), 'query')));
  }

}

/**
 * An aggregator that counts computeDay() calls per day.
 */
class CountingAggregator extends Aggregator {

  /**
   * Calls per day.
   *
   * @var int[]
   */
  public array $calls = [];

  /**
   * {@inheritdoc}
   */
  public function computeDay(int $day): array {
    $this->calls[$day] = ($this->calls[$day] ?? 0) + 1;
    return parent::computeDay($day);
  }

}

/**
 * A rollup that counts pendingDays() calls.
 */
class CountingRollup extends Rollup {

  /**
   * Number of pendingDays() calls.
   */
  public int $pendingCalls = 0;

  /**
   * {@inheritdoc}
   */
  public function pendingDays(): array {
    $this->pendingCalls++;
    return parent::pendingDays();
  }

}
