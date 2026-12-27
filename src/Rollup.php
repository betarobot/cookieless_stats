<?php

namespace Drupal\cookieless_stats;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Lock\LockBackendInterface;

/**
 * Rolls raw rows up into daily aggregates, keeps counters fresh and prunes.
 */
class Rollup {

  /**
   * The most days filtered-request counts are kept.
   */
  public const REJECTED_RETENTION_DAYS = 90;

  /**
   * Lock name preventing concurrent daily rollups.
   */
  public const LOCK_NAME = 'cookieless_stats.rollup';

  /**
   * Constructs a Rollup.
   */
  public function __construct(
    protected Connection $database,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected Aggregator $aggregator,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected ?LockBackendInterface $lock = NULL,
  ) {}

  /**
   * Returns today as YYYYMMDD in the site timezone.
   */
  protected function today(): int {
    $tz = (string) $this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC';
    return Range::dayOf($this->time->getRequestTime(), $tz);
  }

  /**
   * Returns past days with raw hits or downloads but no daily total.
   *
   * Oldest first.
   *
   * @return int[]
   *   The days.
   */
  public function pendingDays(): array {
    $days = [];
    foreach (['cookieless_stats_hit', 'cookieless_stats_download'] as $table) {
      $rolled = $this->database->select('cookieless_stats_daily', 'd')
        ->fields('d', ['day'])
        ->condition('d.dim', 'total');
      $query = $this->database->select($table, 'h')
        ->fields('h', ['day'])
        ->distinct()
        ->condition('h.day', $this->today(), '<')
        ->condition('h.day', $rolled, 'NOT IN');
      foreach ($query->execute()->fetchCol() as $day) {
        $days[(int) $day] = (int) $day;
      }
    }
    ksort($days);
    return array_values($days);
  }

  /**
   * Rolls pending days, oldest first, within a day and time budget.
   *
   * At least one day is rolled when any is pending.
   *
   * @return int
   *   The number of days rolled.
   */
  public function run(int $budgetSeconds = 5, int $maxDays = 31): int {
    $pending = $this->pendingDays();
    if (!$pending) {
      return 0;
    }
    if ($this->lock && !$this->lock->acquire(self::LOCK_NAME, max(30.0, (float) $budgetSeconds + 10.0))) {
      return 0;
    }
    try {
      $start = microtime(TRUE);
      $rolled = 0;
      foreach ($pending as $day) {
        if ($rolled >= $maxDays || ($rolled > 0 && microtime(TRUE) - $start >= $budgetSeconds)) {
          break;
        }
        $this->rollupDay($day);
        $rolled++;
      }
      return $rolled;
    }
    finally {
      $this->lock?->release(self::LOCK_NAME);
    }
  }

  /**
   * Replaces the daily rows of a day with freshly computed ones.
   */
  public function rollupDay(int $day): void {
    $rows = $this->aggregator->computeDay($day);
    $transaction = $this->database->startTransaction();
    $this->database->delete('cookieless_stats_daily')->condition('day', $day)->execute();
    foreach (array_chunk($rows, 500) as $chunk) {
      $savepoint = $this->database->startTransaction();
      try {
        $insert = $this->database->insert('cookieless_stats_daily')
          ->fields(['day', 'host', 'dim', 'dkey', 'pageviews', 'visitors', 'visits', 'entries', 'exits']);
        foreach ($chunk as $row) {
          $insert->values(['day' => $day] + $row);
        }
        $insert->execute();
        if (method_exists($savepoint, 'commitOrRelease')) {
          $savepoint->commitOrRelease();
        }
        unset($savepoint);
      }
      catch (IntegrityConstraintViolationException) {
        // Roll back the chunk savepoint first so PostgreSQL does not abort the
        // outer transaction when two distinct PHP keys collide under a DB
        // collation, then merge the chunk row by row.
        $savepoint->rollBack();
        foreach ($chunk as $row) {
          $key = [
            'day' => $day,
            'host' => $row['host'],
            'dim' => $row['dim'],
            'dkey' => $row['dkey'],
          ];
          $this->database->merge('cookieless_stats_daily')
            ->keys($key)
            ->insertFields($key + [
              'pageviews' => $row['pageviews'],
              'visitors' => $row['visitors'],
              'visits' => $row['visits'],
              'entries' => $row['entries'],
              'exits' => $row['exits'],
            ])
            ->expression('pageviews', 'pageviews + :pv', [':pv' => $row['pageviews']])
            ->expression('visitors', 'visitors + :vis', [':vis' => $row['visitors']])
            ->expression('visits', 'visits + :v', [':v' => $row['visits']])
            ->expression('entries', 'entries + :en', [':en' => $row['entries']])
            ->expression('exits', 'exits + :ex', [':ex' => $row['exits']])
            ->execute();
        }
      }
    }
    if (method_exists($transaction, 'commitOrRelease')) {
      $transaction->commitOrRelease();
    }
    unset($transaction);
  }

  /**
   * Recomputes the windowed node counters from daily rows and today's hits.
   */
  public function refreshNodeCounters(): void {
    $today = $this->today();
    $from_7 = Range::addDays($today, -6);
    $from_30 = Range::addDays($today, -29);

    $totals = [];
    $add = function (int $nid, int $day, int $views, int $visitors) use (&$totals, $from_7): void {
      $totals[$nid] ??= ['views_7d' => 0, 'views_30d' => 0, 'visitors_30d' => 0];
      $totals[$nid]['views_30d'] += $views;
      $totals[$nid]['visitors_30d'] += $visitors;
      if ($day >= $from_7) {
        $totals[$nid]['views_7d'] += $views;
      }
    };

    $result = $this->database->select('cookieless_stats_daily', 'd')
      ->fields('d', ['day', 'dkey', 'pageviews', 'visitors'])
      ->condition('d.dim', 'page')
      ->condition('d.dkey', 'node:%', 'LIKE')
      ->condition('d.day', $from_30, '>=')
      ->condition('d.day', $today, '<')
      ->execute();
    foreach ($result as $row) {
      $nid = substr($row->dkey, 5);
      if (ctype_digit($nid)) {
        $add((int) $nid, (int) $row->day, (int) $row->pageviews, (int) $row->visitors);
      }
    }
    $query = $this->database->select('cookieless_stats_hit', 'h');
    $query->addField('h', 'pkey');
    $query->addExpression('COUNT(*)', 'pageviews');
    // Reduced hits have an empty visitor: count their views, not a visitor.
    $query->addExpression("COUNT(DISTINCT CASE WHEN h.visitor <> '' THEN h.visitor END)", 'visitors');
    $result = $query
      ->condition('h.day', $today)
      ->condition('h.type', 'node')
      ->groupBy('h.pkey')
      ->execute();
    foreach ($result as $row) {
      if (ctype_digit($row->pkey)) {
        $add((int) $row->pkey, $today, (int) $row->pageviews, (int) $row->visitors);
      }
    }

    $current = [];
    $result = $this->database->select('cookieless_stats_node', 'n')
      ->fields('n', ['nid', 'views_7d', 'views_30d', 'visitors_30d'])
      ->execute();
    foreach ($result as $row) {
      $current[(int) $row->nid] = [
        'views_7d' => (int) $row->views_7d,
        'views_30d' => (int) $row->views_30d,
        'visitors_30d' => (int) $row->visitors_30d,
      ];
    }

    $zero = ['views_7d' => 0, 'views_30d' => 0, 'visitors_30d' => 0];
    $tags = [];
    foreach ($totals + array_map(fn() => $zero, $current) as $nid => $values) {
      if (($current[$nid] ?? $zero) === $values) {
        continue;
      }
      $this->database->merge('cookieless_stats_node')
        ->key('nid', $nid)
        ->fields($values)
        ->execute();
      $tags[] = 'cookieless_stats:node:' . $nid;
    }
    if ($tags) {
      $this->cacheTagsInvalidator->invalidateTags($tags);
    }
  }

  /**
   * Deletes rolled-up raw rows past retention, and old daily rows.
   */
  public function prune(): void {
    $settings = $this->configFactory->get('cookieless_stats.settings');
    $today = $this->today();

    $retention = max(1, (int) $settings->get('raw_retention_days'));
    $cutoff = Range::addDays($today, -$retention);
    foreach (['cookieless_stats_hit', 'cookieless_stats_visit', 'cookieless_stats_download'] as $table) {
      $rolled = $this->database->select('cookieless_stats_daily', 'd')
        ->fields('d', ['day'])
        ->condition('d.dim', 'total');
      $this->database->delete($table)
        ->condition('day', $cutoff, '<=')
        ->condition('day', $rolled, 'IN')
        ->execute();
    }

    $aggregate = (int) $settings->get('aggregate_retention_days');
    if ($aggregate > 0) {
      $this->database->delete('cookieless_stats_daily')
        ->condition('day', Range::addDays($today, -$aggregate), '<')
        ->execute();
    }

    // Rejection counts are not capped per day like the daily table, so they
    // never outlive REJECTED_RETENTION_DAYS, even when aggregates are kept
    // forever.
    $rejected = $aggregate > 0 ? min($aggregate, self::REJECTED_RETENTION_DAYS) : self::REJECTED_RETENTION_DAYS;
    $this->database->delete('cookieless_stats_rejected')
      ->condition('day', Range::addDays($today, -$rejected), '<')
      ->execute();
  }

}
