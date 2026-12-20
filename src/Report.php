<?php

namespace Drupal\cookieless_stats;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;

/**
 * Read-side queries over the daily aggregates.
 *
 * Stored daily rows are used for rolled-up days. Today and any past day still
 * pending rollup are computed in memory from the raw rows. Nothing is written.
 */
class Report {

  /**
   * The metric columns.
   */
  public const METRICS = ['pageviews', 'visitors', 'visits', 'entries', 'exits'];

  /**
   * Ranges longer than this many days are bucketed by week.
   */
  public const WEEKLY_THRESHOLD = 120;

  /**
   * Most keys put into one IN condition.
   */
  public const KEY_CHUNK = 1000;

  /**
   * Rejection reasons that mark a bot. Privacy is a person opting out.
   */
  public const BOT_REASONS = ['ua', 'headless', 'headers', 'flood'];

  /**
   * Live days (today and pending), resolved lazily once per instance.
   *
   * @var int[]|null
   */
  protected ?array $liveDays = NULL;

  /**
   * Computed rows of live days, keyed by day then dim.
   *
   * @var array[]
   */
  protected array $liveRows = [];

  /**
   * Constructs a Report.
   */
  public function __construct(
    protected Connection $database,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected Aggregator $aggregator,
    protected Rollup $rollup,
  ) {}

  /**
   * Returns the summed metrics of a dimension key over a range.
   */
  public function totals(Range $r, string $dim = 'total', string $dkey = ''): array {
    $totals = array_fill_keys(self::METRICS, 0);
    foreach ($this->dayRows($r, $dim, $dkey) as $row) {
      foreach (self::METRICS as $metric) {
        $totals[$metric] += $row[$metric];
      }
    }
    return $totals;
  }

  /**
   * Returns the KPI values and their change against the previous period.
   *
   * @param \Drupal\cookieless_stats\Range $r
   *   The range.
   * @param string $dim
   *   The dimension.
   * @param string $dkey
   *   The dimension key.
   * @param array|null $totals
   *   The already computed totals() of the same range, dimension and key, to
   *   avoid computing them twice.
   *
   * @return array[]
   *   For visitors, visits, pageviews and pages_per_visit: value and change,
   *   where change is a percentage or NULL when the previous value is 0.
   */
  public function kpis(Range $r, string $dim = 'total', string $dkey = '', ?array $totals = NULL): array {
    $current = $this->kpiValues($totals ?? $this->totals($r, $dim, $dkey));
    $previous = $this->kpiValues($this->totals($r->previous(), $dim, $dkey));
    $kpis = [];
    foreach ($current as $key => $value) {
      $before = $previous[$key];
      $kpis[$key] = [
        'value' => $value,
        'change' => $before > 0 ? round(($value - $before) / $before * 100, 1) : NULL,
      ];
    }
    return $kpis;
  }

  /**
   * Returns visitors and pageviews per day, or per week for long ranges.
   *
   * @return array
   *   Keys labels (string[]), visitors (int[]) and pageviews (int[]).
   */
  public function series(Range $r, string $dim = 'total', string $dkey = ''): array {
    $weekly = $r->length() > self::WEEKLY_THRESHOLD;
    $buckets = [];
    foreach ($r->days() as $day) {
      $buckets[$this->label($day, $weekly)] = ['visitors' => 0, 'pageviews' => 0];
    }
    foreach ($this->dayRows($r, $dim, $dkey) as $row) {
      $label = $this->label($row['day'], $weekly);
      $buckets[$label]['visitors'] += $row['visitors'];
      $buckets[$label]['pageviews'] += $row['pageviews'];
    }
    return [
      'labels' => array_map('strval', array_keys($buckets)),
      'visitors' => array_column($buckets, 'visitors'),
      'pageviews' => array_column($buckets, 'pageviews'),
    ];
  }

  /**
   * Returns the top keys of a dimension over a range.
   *
   * @param \Drupal\cookieless_stats\Range $r
   *   The range.
   * @param string $dim
   *   The dimension.
   * @param int $limit
   *   Maximum number of rows.
   * @param string $metric
   *   The metric to sort by.
   * @param string|null $prefix
   *   A dkey prefix to match, or NULL.
   * @param string[]|null $keys
   *   When given, only these exact keys are included.
   *
   * @return array[]
   *   Rows with dkey and every metric, sorted descending by the metric.
   */
  public function top(Range $r, string $dim, int $limit = 10, string $metric = 'pageviews', ?string $prefix = NULL, ?array $keys = NULL): array {
    if (!in_array($metric, self::METRICS, TRUE)) {
      $metric = 'pageviews';
    }
    $live = $this->liveDays($r);
    $sums = [];
    $key_lookup = NULL;
    if ($keys !== NULL) {
      if (!$keys) {
        return [];
      }
      $keys = array_values(array_unique($keys));
      $key_lookup = array_flip($keys);
    }
    // A long key list is queried in chunks so the number of placeholders
    // stays below database limits. The chunks hold distinct keys, so their
    // grouped sums never overlap.
    foreach ($keys === NULL ? [NULL] : array_chunk($keys, self::KEY_CHUNK) as $chunk) {
      $query = $this->storedQuery($r, $dim, $prefix, $live);
      if ($chunk !== NULL) {
        $query->condition('d.dkey', $chunk, 'IN');
      }
      $query->addField('d', 'dkey');
      foreach (self::METRICS as $name) {
        $query->addExpression('SUM(d.' . $name . ')', $name);
      }
      $query->groupBy('d.dkey');
      foreach ($query->execute() as $row) {
        $sums[(string) $row->dkey] = $this->cast(['day' => 0] + (array) $row);
      }
    }
    foreach ($live as $day) {
      foreach ($this->liveRows($day)[$dim] ?? [] as $row) {
        $dkey = (string) $row['dkey'];
        if ($prefix !== NULL && $prefix !== '' && !str_starts_with($dkey, $prefix)) {
          continue;
        }
        if ($key_lookup !== NULL && !isset($key_lookup[$dkey])) {
          continue;
        }
        $sums[$dkey] ??= ['day' => 0, 'dkey' => $dkey] + array_fill_keys(self::METRICS, 0);
        foreach (self::METRICS as $name) {
          $sums[$dkey][$name] += (int) $row[$name];
        }
      }
    }
    foreach ($sums as &$sum) {
      unset($sum['day']);
    }
    unset($sum);
    $rows = array_values($sums);
    if (in_array($metric, ['entries', 'exits'], TRUE)) {
      // A landing or exit list only holds pages that were one.
      $rows = array_values(array_filter($rows, fn(array $row) => $row[$metric] > 0));
    }
    usort($rows, fn(array $a, array $b) => [$b[$metric], $a['dkey']] <=> [$a[$metric], $b['dkey']]);
    return array_slice($rows, 0, max(0, $limit));
  }

  /**
   * Returns filtered bot requests per page.
   *
   * @param \Drupal\cookieless_stats\Range $r
   *   The range.
   * @param string[]|null $pages
   *   When given, only these page keys.
   * @param int $limit
   *   The most pages to return; 0 for all.
   *
   * @return int[]
   *   Counts keyed by page key, highest first, then by key. Requests on the
   *   download route have no page and are left out.
   */
  public function filtered(Range $r, ?array $pages = NULL, int $limit = 0): array {
    if ($pages === []) {
      return [];
    }
    $counts = [];
    foreach ($pages === NULL ? [NULL] : array_chunk(array_values(array_unique($pages)), self::KEY_CHUNK) as $chunk) {
      $query = $this->database->select('cookieless_stats_rejected', 'r')
        ->condition('r.day', [$r->from, $r->to], 'BETWEEN')
        ->condition('r.reason', self::BOT_REASONS, 'IN')
        ->condition('r.page', '', '<>');
      if ($chunk !== NULL) {
        $query->condition('r.page', $chunk, 'IN');
      }
      $query->addField('r', 'page');
      $query->addExpression('SUM([r].[count])', 'total');
      $query->groupBy('r.page');
      foreach ($query->execute() as $row) {
        $counts[(string) $row->page] = (int) $row->total;
      }
    }
    uksort($counts, fn(string $a, string $b) => [$counts[$b], $a] <=> [$counts[$a], $b]);
    return $limit > 0 ? array_slice($counts, 0, $limit, TRUE) : $counts;
  }

  /**
   * Returns filtered bot requests of one page, broken down by reason.
   *
   * @return int[]
   *   Counts keyed by reason, highest first, then by reason name.
   */
  public function filteredByReason(Range $r, string $page): array {
    $query = $this->database->select('cookieless_stats_rejected', 'r')
      ->condition('r.day', [$r->from, $r->to], 'BETWEEN')
      ->condition('r.reason', self::BOT_REASONS, 'IN')
      ->condition('r.page', $page);
    $query->addField('r', 'reason');
    $query->addExpression('SUM([r].[count])', 'total');
    $query->groupBy('r.reason');
    $counts = [];
    foreach ($query->execute() as $row) {
      $counts[(string) $row->reason] = (int) $row->total;
    }
    uksort($counts, fn(string $a, string $b) => [$counts[$b], $a] <=> [$counts[$a], $b]);
    return $counts;
  }

  /**
   * Returns the top landing pages.
   */
  public function landings(Range $r, ?string $prefix = NULL, ?array $keys = NULL): array {
    return $this->top($r, 'page', 10, 'entries', $prefix, $keys);
  }

  /**
   * Returns the top exit pages.
   */
  public function exits(Range $r, ?string $prefix = NULL): array {
    return $this->top($r, 'page', 10, 'exits', $prefix);
  }

  /**
   * Returns pageviews as a 7 by 24 grid: weekday (Monday = 0) by hour.
   *
   * @return int[][]
   *   The grid.
   */
  public function heatmap(Range $r): array {
    $grid = array_fill(0, 7, array_fill(0, 24, 0));
    foreach ($this->dayRows($r, 'hour') as $row) {
      $hour = (int) $row['dkey'];
      if ($hour < 0 || $hour > 23) {
        continue;
      }
      $grid[$this->weekday($row['day'])][$hour] += $row['pageviews'];
    }
    return $grid;
  }

  /**
   * Derives the KPI values from totals.
   */
  protected function kpiValues(array $totals): array {
    return [
      'visitors' => $totals['visitors'],
      'visits' => $totals['visits'],
      'pageviews' => $totals['pageviews'],
      'pages_per_visit' => $totals['visits'] > 0 ? round($totals['pageviews'] / $totals['visits'], 2) : 0,
    ];
  }

  /**
   * Returns the bucket label of a day: itself, or the Monday of its week.
   */
  protected function label(int $day, bool $weekly): string {
    $date = \DateTimeImmutable::createFromFormat('!Ymd', (string) $day, new \DateTimeZone('UTC'));
    if ($weekly) {
      $date = $date->modify('-' . ((int) $date->format('N') - 1) . ' days');
    }
    return $date->format('Y-m-d');
  }

  /**
   * Returns the weekday of a YYYYMMDD day, Monday = 0.
   *
   * The day is already a local date, so UTC calendar arithmetic is exact.
   */
  protected function weekday(int $day): int {
    $date = \DateTimeImmutable::createFromFormat('!Ymd', (string) $day, new \DateTimeZone('UTC'));
    return (int) $date->format('N') - 1;
  }

  /**
   * Returns the days of a range that are computed in memory.
   *
   * The live days (today and pending past days) are resolved once per
   * instance, as the service lives for a single request.
   *
   * @return int[]
   *   Today, if in range, and pending past days in range.
   */
  protected function liveDays(Range $r): array {
    if ($this->liveDays === NULL) {
      $tz = (string) $this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC';
      $live = [Range::dayOf($this->time->getRequestTime(), $tz)];
      foreach ($this->rollup->pendingDays() as $day) {
        $live[] = $day;
      }
      $this->liveDays = array_values(array_unique($live));
    }
    return array_values(array_filter(
      $this->liveDays,
      fn(int $day) => $day >= $r->from && $day <= $r->to,
    ));
  }

  /**
   * Returns the computed rows of a live day, computing each day only once.
   *
   * @return array[]
   *   Rows keyed by dim, each a list of computeDay() rows.
   */
  protected function liveRows(int $day): array {
    if (!isset($this->liveRows[$day])) {
      $this->liveRows[$day] = [];
      foreach ($this->aggregator->computeDay($day) as $row) {
        $this->liveRows[$day][$row['dim']][] = $row;
      }
    }
    return $this->liveRows[$day];
  }

  /**
   * Returns per-day rows of a dimension, stored and in-memory combined.
   *
   * Live days are excluded from the stored query and replaced by computed
   * rows, so nothing is counted twice.
   *
   * @param \Drupal\cookieless_stats\Range $r
   *   The range.
   * @param string $dim
   *   The dimension.
   * @param string|null $dkey
   *   An exact dkey, or NULL for any.
   *
   * @return array[]
   *   Rows with day, dkey and every metric as integers.
   */
  protected function dayRows(Range $r, string $dim, ?string $dkey = NULL): array {
    $live = $this->liveDays($r);
    $query = $this->storedQuery($r, $dim, NULL, $live)
      ->fields('d', ['day', 'dkey', ...self::METRICS]);
    if ($dkey !== NULL) {
      $query->condition('d.dkey', $dkey);
    }
    $rows = [];
    foreach ($query->execute() as $row) {
      $rows[] = $this->cast((array) $row);
    }
    foreach ($live as $day) {
      foreach ($this->liveRows($day)[$dim] ?? [] as $row) {
        if ($dkey === NULL || (string) $row['dkey'] === $dkey) {
          $rows[] = $this->cast(['day' => $day] + $row);
        }
      }
    }
    return $rows;
  }

  /**
   * Builds the stored-rows query for a dimension over a range.
   *
   * @param \Drupal\cookieless_stats\Range $r
   *   The range.
   * @param string $dim
   *   The dimension.
   * @param string|null $prefix
   *   A dkey prefix to match, or NULL.
   * @param int[] $live
   *   Days to exclude because they are computed in memory.
   */
  protected function storedQuery(Range $r, string $dim, ?string $prefix, array $live): SelectInterface {
    $query = $this->database->select('cookieless_stats_daily', 'd')
      ->condition('d.dim', $dim)
      ->condition('d.day', $r->from, '>=')
      ->condition('d.day', $r->to, '<=');
    if ($prefix !== NULL && $prefix !== '') {
      $query->condition('d.dkey', $this->database->escapeLike($prefix) . '%', 'LIKE');
    }
    if ($live) {
      $query->condition('d.day', $live, 'NOT IN');
    }
    return $query;
  }

  /**
   * Casts the numeric columns of a row to integers.
   */
  protected function cast(array $row): array {
    $out = ['day' => (int) $row['day'], 'dkey' => (string) $row['dkey']];
    foreach (self::METRICS as $metric) {
      $out[$metric] = (int) $row[$metric];
    }
    return $out;
  }

}
