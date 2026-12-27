<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;

/**
 * Decides whether a pageview continues a visit or starts a new one.
 */
class VisitResolver {

  /**
   * Number of recent paths kept per visit.
   */
  public const RECENT_PATHS = 5;

  /**
   * Maximum encoded length of the recent_paths column.
   */
  public const MAX_RECENT_PATHS_LENGTH = 1400;

  /**
   * Constructs a VisitResolver.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(protected Connection $database, protected ConfigFactoryInterface $configFactory) {
  }

  /**
   * Creates or updates the visit for a hit.
   *
   * @param string $visitor
   *   The visitor hash.
   * @param int $day
   *   The day, as YYYYMMDD in the site timezone.
   * @param int $now
   *   The hit timestamp.
   * @param string $path
   *   The normalized path of the hit.
   * @param string $refPath
   *   The internal referrer path, or '' if none or external.
   * @param string $refHost
   *   The external referrer host, '' for direct, '(internal)' if internal.
   * @param array $ctx
   *   The decoded page context with keys t, k, b and f.
   * @param string $device
   *   The device class.
   * @param string $browser
   *   The browser family.
   * @param string $host
   *   The resolved canonical host key for the request.
   *
   * @return array
   *   An array with 'vid' (int) and 'is_entry' (bool).
   */
  public function resolve(string $visitor, int $day, int $now, string $path, string $refPath, string $refHost, array $ctx, string $device, string $browser, string $host = ''): array {
    $timeout = (int) $this->configFactory->get('cookieless_stats.settings')->get('visit_timeout');
    $candidates = $this->database->select('cookieless_stats_visit', 'v')
      ->fields('v', ['vid', 'last_path', 'last_ref', 'recent_paths'])
      ->condition('visitor', $visitor)
      ->condition('day', $day)
      ->condition('host', $host)
      ->condition('last_seen', $now - $timeout * 60, '>=')
      ->orderBy('last_seen', 'DESC')
      ->orderBy('vid', 'DESC')
      ->execute()
      ->fetchAll();

    $match = $this->findContinuation($candidates, $path, $refPath);
    if ($match === NULL) {
      $vid = $this->startVisit($visitor, $day, $now, $path, $refPath, $refHost, $ctx, $device, $browser, $host);
      return ['vid' => $vid, 'is_entry' => TRUE];
    }

    $recent = json_decode($match->recent_paths, TRUE);
    $recent = is_array($recent) ? $recent : [];
    $recent[] = $path;
    $recent = array_slice($recent, -self::RECENT_PATHS);
    $this->database->update('cookieless_stats_visit')
      ->expression('pageviews', 'pageviews + 1')
      ->fields([
        'last_seen' => $now,
        'last_path' => $path,
        'last_ref' => $refPath,
        'recent_paths' => $this->encodePaths($recent),
      ])
      ->condition('vid', $match->vid)
      ->execute();
    return ['vid' => (int) $match->vid, 'is_entry' => FALSE];
  }

  /**
   * Finds the candidate visit a hit continues, if any.
   *
   * Candidates must be ordered most recently active first.
   */
  protected function findContinuation(array $candidates, string $path, string $refPath): ?object {
    // A reload continues its visit; this is checked before the internal
    // referrer rules so that a reload is never mistaken for a new visit.
    foreach ($candidates as $candidate) {
      if ($candidate->last_path === $path && ($refPath === '' || $refPath === $candidate->last_ref)) {
        return $candidate;
      }
    }
    if ($refPath !== '') {
      foreach ($candidates as $candidate) {
        $recent = json_decode($candidate->recent_paths, TRUE);
        if (is_array($recent) && in_array($refPath, $recent, TRUE)) {
          return $candidate;
        }
      }
      // An internal referrer means the visitor came from this site: continue
      // the most recently active visit even when the referrer page was not
      // tracked or has left the recent paths.
      if ($candidates) {
        return $candidates[0];
      }
    }
    return NULL;
  }

  /**
   * Inserts a new visit row and returns its id.
   */
  protected function startVisit(string $visitor, int $day, int $now, string $path, string $refPath, string $refHost, array $ctx, string $device, string $browser, string $host = ''): int {
    return (int) $this->database->insert('cookieless_stats_visit')
      ->fields([
        'day' => $day,
        'host' => $host,
        'visitor' => $visitor,
        'started' => $now,
        'last_seen' => $now,
        'last_path' => $path,
        'last_ref' => $refPath,
        'recent_paths' => $this->encodePaths([$path]),
        'entry_path' => $path,
        'entry_type' => (string) ($ctx['t'] ?? ''),
        'entry_key' => (string) ($ctx['k'] ?? ''),
        'referrer_host' => $refHost,
        'device' => $device,
        'browser' => $browser,
        'pageviews' => 1,
      ])
      ->execute();
  }

  /**
   * Encodes a list of paths compactly for storage, within column limits.
   */
  protected function encodePaths(array $paths): string {
    $paths = array_values($paths);
    $encoded = json_encode($paths, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    while (count($paths) > 1 && mb_strlen($encoded) > self::MAX_RECENT_PATHS_LENGTH) {
      array_shift($paths);
      $encoded = json_encode($paths, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    return $encoded;
  }

}
