<?php

namespace Drupal\cookieless_stats;

/**
 * Coarse user agent classification. Nothing here is stored.
 */
final class UserAgent {

  /**
   * Checks whether a user agent looks like a bot.
   *
   * @param string $ua
   *   The user agent. An empty one counts as a bot.
   * @param string[] $patterns
   *   Case-insensitive substrings that mark a bot.
   */
  public static function isBot(string $ua, array $patterns): bool {
    if (trim($ua) === '') {
      return TRUE;
    }
    foreach ($patterns as $pattern) {
      $pattern = trim((string) $pattern);
      if ($pattern !== '' && stripos($ua, $pattern) !== FALSE) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the device class: mobile, tablet or desktop.
   */
  public static function device(string $ua): string {
    if (preg_match('/iPad|Tablet/i', $ua)) {
      return 'tablet';
    }
    // Android phones say "Mobile"; Android tablets do not.
    if (stripos($ua, 'Android') !== FALSE) {
      return stripos($ua, 'Mobile') !== FALSE ? 'mobile' : 'tablet';
    }
    if (preg_match('/iPhone|iPod|Mobile|Windows Phone/i', $ua)) {
      return 'mobile';
    }
    return 'desktop';
  }

  /**
   * Returns the browser family.
   *
   * Order matters: Edge, Opera and Samsung also say "Chrome", and Chrome also
   * says "Safari".
   */
  public static function browser(string $ua): string {
    return match (TRUE) {
      (bool) preg_match('/Edg(e|A|iOS)?\//', $ua) => 'Edge',
      (bool) preg_match('/OPR\/|Opera/', $ua) => 'Opera',
      stripos($ua, 'SamsungBrowser') !== FALSE => 'Samsung',
      (bool) preg_match('/Firefox\/|FxiOS\//', $ua) => 'Firefox',
      (bool) preg_match('/Chrome\/|CriOS\//', $ua) => 'Chrome',
      stripos($ua, 'Safari/') !== FALSE => 'Safari',
      default => 'Other',
    };
  }

}
