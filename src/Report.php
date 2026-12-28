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
   * Summed stored rows per range, dimension, prefix and host.
   *
   * @var array[]
   */
  protected array $storedSums = [];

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
  public function totals(Range $r, string $dim = 'total', string $dkey = '', ?string $host = NULL): array {
    $totals = array_fill_keys(self::METRICS, 0);
    foreach ($this->dayRows($r, $dim, $dkey, $host) as $row) {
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
   * @param string|null $host
   *   Optional canonical host filter; NULL for all domains.
   *
   * @return array[]
   *   For visitors, visits, pageviews and pages_per_visit: value and change,
   *   where change is a percentage or NULL when the previous value is 0.
   */
  public function kpis(Range $r, string $dim = 'total', string $dkey = '', ?array $totals = NULL, ?string $host = NULL): array {
    $current = $this->kpiValues($totals ?? $this->totals($r, $dim, $dkey, $host));
    $previous = $this->kpiValues($this->totals($r->previous(), $dim, $dkey, $host));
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
  public function series(Range $r, string $dim = 'total', string $dkey = '', ?string $host = NULL): array {
    $weekly = $r->length() > self::WEEKLY_THRESHOLD;
    $buckets = [];
    foreach ($r->days() as $day) {
      $buckets[$this->label($day, $weekly)] = ['visitors' => 0, 'pageviews' => 0];
    }
    foreach ($this->dayRows($r, $dim, $dkey, $host) as $row) {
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
   * @param string|null $host
   *   Optional canonical host filter; NULL for all domains.
   *
   * @return array[]
   *   Rows with dkey and every metric, sorted descending by the metric.
   */
  public function top(Range $r, string $dim, int $limit = 10, string $metric = 'pageviews', ?string $prefix = NULL, ?array $keys = NULL, ?string $host = NULL): array {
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
    if ($keys === NULL) {
      // Lists that differ only in sorting or length share these rows.
      $id = serialize([$r->from, $r->to, $dim, (string) $prefix, $host]);
      $sums = $this->storedSums[$id] ??= $this->storedSums($r, $dim, $prefix, $live, $host);
    }
    else {
      foreach (array_chunk($keys, self::KEY_CHUNK) as $chunk) {
        $sums += $this->storedSums($r, $dim, $prefix, $live, $host, $chunk);
      }
    }
    foreach ($live as $day) {
      foreach ($this->liveRows($day)[$dim] ?? [] as $row) {
        if ($host !== NULL && ($row['host'] ?? '') !== $host) {
          continue;
        }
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
   * Returns traffic totals per recorded domain over a range.
   *
   * @return array[]
   *   Rows with dkey (normalized host) and every metric, highest pageviews
   *   first.
   */
  public function domains(Range $r): array {
    $live = $this->liveDays($r);
    $sums = [];
    $query = $this->storedQuery($r, 'total', NULL, $live);
    $query->addField('d', 'host');
    foreach (self::METRICS as $name) {
      $query->addExpression('SUM(d.' . $name . ')', $name);
    }
    $query->groupBy('d.host');
    foreach ($query->execute() as $row) {
      $h = (string) $row->host;
      $sums[$h] = ['dkey' => $h];
      foreach (self::METRICS as $name) {
        $sums[$h][$name] = (int) $row->$name;
      }
    }
    foreach ($live as $day) {
      foreach ($this->liveRows($day)['total'] ?? [] as $row) {
        $h = (string) ($row['host'] ?? '');
        $sums[$h] ??= ['dkey' => $h] + array_fill_keys(self::METRICS, 0);
        foreach (self::METRICS as $name) {
          $sums[$h][$name] += (int) $row[$name];
        }
      }
    }
    $rows = array_values($sums);
    usort($rows, fn(array $a, array $b) => [$b['pageviews'], $a['dkey']] <=> [$a['pageviews'], $b['dkey']]);
    return $rows;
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
   * @param string|null $host
   *   Optional canonical host filter; NULL for all domains.
   *
   * @return int[]
   *   Counts keyed by page key, highest first, then by key. Requests on the
   *   download route have no page and are left out.
   */
  public function filtered(Range $r, ?array $pages = NULL, int $limit = 0, ?string $host = NULL): array {
    if ($pages === []) {
      return [];
    }
    $counts = [];
    foreach ($pages === NULL ? [NULL] : array_chunk(array_values(array_unique($pages)), self::KEY_CHUNK) as $chunk) {
      $query = $this->database->select('cookieless_stats_rejected', 'r')
        ->condition('r.day', [$r->from, $r->to], 'BETWEEN')
        ->condition('r.reason', self::BOT_REASONS, 'IN')
        ->condition('r.page', '', '<>');
      if ($host !== NULL) {
        $query->condition('r.host', $host);
      }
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
  public function filteredByReason(Range $r, string $page, ?string $host = NULL): array {
    $query = $this->database->select('cookieless_stats_rejected', 'r')
      ->condition('r.day', [$r->from, $r->to], 'BETWEEN')
      ->condition('r.reason', self::BOT_REASONS, 'IN')
      ->condition('r.page', $page);
    if ($host !== NULL) {
      $query->condition('r.host', $host);
    }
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
   * Returns the top landing pages or URLs.
   */
  public function landings(Range $r, ?string $prefix = NULL, ?array $keys = NULL, string $dim = 'page', ?string $host = NULL): array {
    return $this->top($r, $dim, 10, 'entries', $prefix, $keys, $host);
  }

  /**
   * Returns the top exit pages or URLs.
   */
  public function exits(Range $r, ?string $prefix = NULL, string $dim = 'page', ?string $host = NULL): array {
    return $this->top($r, $dim, 10, 'exits', $prefix, NULL, $host);
  }

  /**
   * Returns the primary recorded page key for each given URL path.
   *
   * Reads stored and live page_path rows (keyed as "<page_key>|<path>") and
   * picks the page key with the most pageviews for each requested path.
   *
   * @param \Drupal\cookieless_stats\Range $r
   *   The range.
   * @param string[] $paths
   *   Normalized URL paths to resolve.
   * @param string|null $host
   *   Optional canonical host filter; NULL for all domains.
   *
   * @return string[]
   *   Page keys keyed by path; paths with no page_path row are omitted.
   */
  public function pagesForPaths(Range $r, array $paths, ?string $host = NULL): array {
    $paths = array_values(array_unique(array_filter(
      array_map('strval', $paths),
      fn(string $p) => $p !== '' && $p !== '(other)',
    )));
    if (!$paths) {
      return [];
    }
    $wanted = array_flip($paths);
    $live = $this->liveDays($r);
    $counts = [];

    // The path is the end of the key, which no index covers: picking the
    // wanted rows here is faster than a pattern match per path and row.
    $query = $this->storedQuery($r, 'page_path', NULL, $live, $host);
    $query->addField('d', 'dkey');
    $query->addExpression('SUM(d.pageviews)', 'pageviews');
    $query->groupBy('d.dkey');
    foreach ($query->execute() as $row) {
      $parts = explode('|', (string) $row->dkey, 2);
      if (count($parts) === 2 && isset($wanted[$parts[1]])) {
        $counts[$parts[1]][$parts[0]] = ($counts[$parts[1]][$parts[0]] ?? 0) + (int) $row->pageviews;
      }
    }

    foreach ($live as $day) {
      foreach ($this->liveRows($day)['page_path'] ?? [] as $row) {
        if ($host !== NULL && ($row['host'] ?? '') !== $host) {
          continue;
        }
        $parts = explode('|', (string) $row['dkey'], 2);
        if (count($parts) === 2 && isset($wanted[$parts[1]])) {
          $counts[$parts[1]][$parts[0]] = ($counts[$parts[1]][$parts[0]] ?? 0) + (int) $row['pageviews'];
        }
      }
    }

    $result = [];
    foreach ($counts as $path => $pages) {
      uksort($pages, fn(string $a, string $b) => [$pages[$b], $a] <=> [$pages[$a], $b]);
      $result[$path] = (string) array_key_first($pages);
    }
    return $result;
  }

  /**
   * Returns the top URL paths whose page key starts with a given prefix.
   *
   * Aggregates page_path rows across all matching page keys (for example, all
   * displays of a view or all routes of a module) by URL path.
   *
   * @param \Drupal\cookieless_stats\Range $r
   *   The range.
   * @param string $prefix
   *   Page key prefix, such as "view:blog:" or "route:user.".
   * @param int $limit
   *   Maximum number of paths to return.
   * @param string|null $host
   *   Optional canonical host filter; NULL for all domains.
   *
   * @return array[]
   *   Rows shaped like top(), with dkey set to the URL path.
   */
  public function pathsForPagePrefix(Range $r, string $prefix, int $limit = 20, ?string $host = NULL): array {
    if ($prefix === '') {
      return [];
    }
    $rows = $this->top($r, 'page_path', Aggregator::DIM_LIMIT, 'pageviews', $prefix, NULL, $host);
    $by_path = [];
    foreach ($rows as $row) {
      $parts = explode('|', (string) $row['dkey'], 2);
      if (count($parts) !== 2 || $parts[1] === '') {
        continue;
      }
      $path = $parts[1];
      $by_path[$path] ??= ['dkey' => $path] + array_fill_keys(self::METRICS, 0);
      foreach (self::METRICS as $metric) {
        $by_path[$path][$metric] += (int) $row[$metric];
      }
    }
    $result = array_values($by_path);
    usort($result, fn(array $a, array $b) => [$b['pageviews'], $a['dkey']] <=> [$a['pageviews'], $b['dkey']]);
    return array_slice($result, 0, max(0, $limit));
  }

  /**
   * Returns pageviews as a 7 by 24 grid: weekday (Monday = 0) by hour.
   *
   * @return int[][]
   *   The grid.
   */
  public function heatmap(Range $r, ?string $host = NULL): array {
    $grid = array_fill(0, 7, array_fill(0, 24, 0));
    foreach ($this->dayRows($r, 'hour', NULL, $host) as $row) {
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
   * @param string|null $host
   *   Optional canonical host filter; NULL for all domains.
   *
   * @return array[]
   *   Rows with day, dkey and every metric as integers.
   */
  protected function dayRows(Range $r, string $dim, ?string $dkey = NULL, ?string $host = NULL): array {
    $live = $this->liveDays($r);
    $query = $this->storedQuery($r, $dim, NULL, $live, $host)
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
        if ($host !== NULL && ($row['host'] ?? '') !== $host) {
          continue;
        }
        if ($dkey === NULL || (string) $row['dkey'] === $dkey) {
          $rows[] = $this->cast(['day' => $day] + $row);
        }
      }
    }
    return $rows;
  }

  /**
   * Returns the stored metrics summed per key.
   *
   * @param \Drupal\cookieless_stats\Range $r
   *   The range.
   * @param string $dim
   *   The dimension.
   * @param string|null $prefix
   *   A dkey prefix to match, or NULL.
   * @param int[] $live
   *   Days to exclude because they are computed in memory.
   * @param string|null $host
   *   Optional canonical host filter; NULL for all domains.
   * @param string[]|null $keys
   *   When given, only these exact keys.
   *
   * @return array[]
   *   Rows as returned by cast(), keyed by dkey.
   */
  protected function storedSums(Range $r, string $dim, ?string $prefix, array $live, ?string $host, ?array $keys = NULL): array {
    $query = $this->storedQuery($r, $dim, $prefix, $live, $host);
    if ($keys !== NULL) {
      $query->condition('d.dkey', $keys, 'IN');
    }
    $query->addField('d', 'dkey');
    foreach (self::METRICS as $name) {
      $query->addExpression('SUM(d.' . $name . ')', $name);
    }
    $query->groupBy('d.dkey');
    $sums = [];
    foreach ($query->execute() as $row) {
      $sums[(string) $row->dkey] = $this->cast(['day' => 0] + (array) $row);
    }
    return $sums;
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
   * @param string|null $host
   *   Optional canonical host filter; NULL for all domains.
   */
  protected function storedQuery(Range $r, string $dim, ?string $prefix, array $live, ?string $host = NULL): SelectInterface {
    $query = $this->database->select('cookieless_stats_daily', 'd')
      ->condition('d.dim', $dim)
      ->condition('d.day', $r->from, '>=')
      ->condition('d.day', $r->to, '<=');
    if ($host !== NULL) {
      $query->condition('d.host', $host);
    }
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
