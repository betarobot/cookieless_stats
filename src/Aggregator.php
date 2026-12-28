<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\Database\Connection;

/**
 * Computes the daily aggregates of the raw hit and visit rows of one day.
 */
class Aggregator {

  /**
   * Most keys stored per day for the unbounded dimensions.
   *
   * The rest is summed into one row with the key (other), so forged paths or
   * referrers cannot grow the daily table without bound.
   */
  public const DIM_LIMIT = 1000;

  /**
   * The unbounded dimensions and the metric that ranks their keys.
   */
  public const CAPPED_DIMS = [
    'path' => 'pageviews',
    'page_path' => 'pageviews',
    'referrer' => 'visits',
    'download' => 'pageviews',
  ];

  /**
   * Constructs an Aggregator.
   */
  public function __construct(protected Connection $database) {
  }

  /**
   * Computes every dimension of a day.
   *
   * @return array[]
   *   Rows with the keys dim, dkey, pageviews, visitors, visits, entries and
   *   exits.
   */
  public function computeDay(int $day): array {
    // The exit of a visit is its latest hit: highest ts, then highest hid.
    $exit_hids = [];
    $result = $this->database->select('cookieless_stats_hit', 'h')
      ->fields('h', ['hid', 'vid'])
      ->condition('h.day', $day)
      ->orderBy('h.ts')
      ->orderBy('h.hid')
      ->execute();
    foreach ($result as $hit) {
      // Reduced hits (vid 0) belong to no visit.
      if ((int) $hit->vid !== 0) {
        $exit_hids[(int) $hit->vid] = (int) $hit->hid;
      }
    }

    $groups = [];
    $result = $this->database->select('cookieless_stats_hit', 'h')
      ->fields('h', ['hid', 'vid', 'host', 'visitor', 'path', 'type', 'pkey', 'bundle', 'hour', 'is_entry'])
      ->condition('h.day', $day)
      ->execute();
    foreach ($result as $hit) {
      $host = rtrim((string) $hit->host);
      $path = rtrim((string) $hit->path);
      if ($path === '') {
        $path = '/';
      }
      $exit = ($exit_hids[(int) $hit->vid] ?? NULL) === (int) $hit->hid;
      $this->add($groups[$host], 'total', '', $hit, $exit);
      $this->add($groups[$host], 'path', $path, $hit, $exit);
      $this->add($groups[$host], 'page', $hit->type . ':' . $hit->pkey, $hit, $exit);
      // Record which URL path hit each page so routes (such as 404/403 or
      // custom routes), views and aliased pages can be broken down by path.
      $this->add($groups[$host], 'page_path', rtrim(mb_substr($hit->type . ':' . $hit->pkey . '|' . $path, 0, 255)), $hit, $exit);
      // Any page type with a bundle, including types other modules add.
      // Route hits recorded before route bundles existed derive the module
      // from the route name.
      $bundle = (string) $hit->bundle;
      if ($bundle === '' && $hit->type === 'route') {
        $bundle = PageContext::routeModule((string) $hit->pkey);
      }
      if ($bundle !== '') {
        $this->add($groups[$host], 'bundle', $hit->type . ':' . $bundle, $hit, $exit);
      }
      $groups[$host]['hour'][(string) $hit->hour]['pageviews'] = ($groups[$host]['hour'][(string) $hit->hour]['pageviews'] ?? 0) + 1;
    }

    $rows = [];
    foreach ($groups as $host => $dims) {
      foreach ($dims as $dim => $keys) {
        foreach ($keys as $dkey => $group) {
          $rows[] = [
            'host' => (string) $host,
            'dim' => $dim,
            'dkey' => (string) $dkey,
            'pageviews' => $group['pageviews'],
            'visitors' => isset($group['visitors']) ? count($group['visitors']) : 0,
            'visits' => isset($group['visits']) ? count($group['visits']) : 0,
            'entries' => $group['entries'] ?? 0,
            'exits' => $group['exits'] ?? 0,
          ];
        }
      }
    }
    $downloads = $this->computeDownloads($day);
    $download_hosts = [];
    foreach ($downloads as $dl) {
      $download_hosts[$dl['host']] = TRUE;
    }
    foreach (array_keys($download_hosts) as $host) {
      if (!isset($groups[$host]['total'])) {
        // A day with downloads but no page hits still needs its total row:
        // it marks the day as rolled up.
        $rows[] = [
          'host' => (string) $host,
          'dim' => 'total',
          'dkey' => '',
          'pageviews' => 0,
          'visitors' => 0,
          'visits' => 0,
          'entries' => 0,
          'exits' => 0,
        ];
      }
    }
    return $this->capRows(array_merge($rows, $this->computeVisitDims($day), $downloads));
  }

  /**
   * Computes the download dimension: one row per host and file.
   *
   * The pageviews column holds the number of downloads and visitors the
   * number of distinct visitors who downloaded the file.
   */
  protected function computeDownloads(int $day): array {
    $groups = [];
    $result = $this->database->select('cookieless_stats_download', 'd')
      ->fields('d', ['host', 'visitor', 'file'])
      ->condition('d.day', $day)
      ->execute();
    foreach ($result as $download) {
      $host = rtrim((string) $download->host);
      $file = rtrim((string) $download->file);
      if ($file === '') {
        continue;
      }
      $groups[$host][$file]['count'] = ($groups[$host][$file]['count'] ?? 0) + 1;
      $groups[$host][$file]['visitors'] ??= [];
      if ($download->visitor !== '') {
        $groups[$host][$file]['visitors'][$download->visitor] = TRUE;
      }
    }
    $rows = [];
    foreach ($groups as $host => $files) {
      foreach ($files as $file => $group) {
        $rows[] = [
          'host' => (string) $host,
          'dim' => 'download',
          'dkey' => (string) $file,
          'pageviews' => $group['count'],
          'visitors' => count($group['visitors']),
          'visits' => 0,
          'entries' => 0,
          'exits' => 0,
        ];
      }
    }
    return $rows;
  }

  /**
   * Keeps the top keys of the capped dimensions per host and sums the rest.
   *
   * The summed visitors of (other) add up per-key distinct counts, so they can
   * exceed the true number of distinct visitors in the remainder.
   *
   * @param array[] $rows
   *   Rows of all dimensions.
   *
   * @return array[]
   *   The rows with the capped dimensions reduced.
   */
  protected function capRows(array $rows): array {
    $by_bucket = [];
    foreach ($rows as $i => $row) {
      if (isset(self::CAPPED_DIMS[$row['dim']])) {
        $by_bucket[$row['host'] . "\0" . $row['dim']][$i] = $row;
      }
    }
    foreach ($by_bucket as $bucket => $dim_rows) {
      if (count($dim_rows) <= self::DIM_LIMIT) {
        continue;
      }
      [$host, $dim] = explode("\0", $bucket, 2);
      $metric = self::CAPPED_DIMS[$dim];
      uasort($dim_rows, fn(array $a, array $b) => [$b[$metric], $a['dkey']] <=> [$a[$metric], $b['dkey']]);
      $other = [
        'host' => $host,
        'dim' => $dim,
        'dkey' => '(other)',
        'pageviews' => 0,
        'visitors' => 0,
        'visits' => 0,
        'entries' => 0,
        'exits' => 0,
      ];
      $position = 0;
      foreach ($dim_rows as $i => $row) {
        if ($position++ < self::DIM_LIMIT) {
          continue;
        }
        unset($rows[$i]);
        foreach (['pageviews', 'visitors', 'visits', 'entries', 'exits'] as $column) {
          $other[$column] += $row[$column];
        }
      }
      $rows[] = $other;
    }
    return array_values($rows);
  }

  /**
   * Adds a hit to a dimension group.
   *
   * A reduced hit (no visitor hash) adds a page view only.
   */
  protected function add(?array &$groups, string $dim, string $dkey, object $hit, bool $exit): void {
    // Strip trailing whitespace so keys never collide under MySQL PAD SPACE
    // collations.
    $dkey = rtrim($dkey);
    $groups ??= [];
    $group = &$groups[$dim][$dkey];
    $group['pageviews'] = ($group['pageviews'] ?? 0) + 1;
    if ($hit->visitor !== '') {
      $group['visitors'][$hit->visitor] = TRUE;
      $group['visits'][$hit->vid] = TRUE;
    }
    $group['entries'] = ($group['entries'] ?? 0) + (int) $hit->is_entry;
    $group['exits'] = ($group['exits'] ?? 0) + ($exit ? 1 : 0);
  }

  /**
   * Computes the referrer, device and browser dimensions from visit rows.
   */
  protected function computeVisitDims(int $day): array {
    $groups = [];
    $result = $this->database->select('cookieless_stats_visit', 'v')
      ->fields('v', ['host', 'visitor', 'referrer_host', 'device', 'browser', 'pageviews'])
      ->condition('v.day', $day)
      ->execute();
    foreach ($result as $visit) {
      $host = rtrim((string) $visit->host);
      $ref_host = rtrim((string) $visit->referrer_host);
      $referrer = $ref_host === '' ? '(direct)' : $ref_host;
      $keys = [
        'device' => rtrim((string) $visit->device),
        'browser' => rtrim((string) $visit->browser),
      ];
      if ($referrer !== '(internal)') {
        $keys['referrer'] = $referrer;
      }
      foreach ($keys as $dim => $dkey) {
        $groups[$host][$dim][$dkey] ??= ['visits' => 0, 'visitors' => [], 'pageviews' => 0];
        // By reference: a copy would duplicate the visitor list every visit.
        $group = &$groups[$host][$dim][$dkey];
        $group['visits']++;
        $group['visitors'][$visit->visitor] = TRUE;
        $group['pageviews'] += (int) $visit->pageviews;
        unset($group);
      }
    }

    $rows = [];
    foreach ($groups as $host => $dims) {
      foreach ($dims as $dim => $keys) {
        foreach ($keys as $dkey => $group) {
          $rows[] = [
            'host' => (string) $host,
            'dim' => $dim,
            'dkey' => (string) $dkey,
            'pageviews' => $group['pageviews'],
            'visitors' => count($group['visitors']),
            'visits' => $group['visits'],
            'entries' => $group['visits'],
            'exits' => 0,
          ];
        }
      }
    }
    return $rows;
  }

}
