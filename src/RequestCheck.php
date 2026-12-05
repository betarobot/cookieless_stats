<?php

namespace Drupal\cookieless_stats;

use Symfony\Component\HttpFoundation\Request;

/**
 * Header-based checks that tell bots from browsers. Nothing here is stored.
 */
final class RequestCheck {

  /**
   * Returns why a request looks automated, or NULL when it looks human.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The beacon or download request.
   * @param string[] $botPatterns
   *   Case-insensitive user agent substrings that mark a bot.
   * @param bool $beacon
   *   TRUE for a beacon, which a page on this site always sends itself. A
   *   download link may be followed from anywhere, so it skips the
   *   Sec-Fetch-Site check.
   *
   * @return string|null
   *   'ua' for a bot user agent, 'headless' for a headless browser, 'headers'
   *   for headers no browser would send, or NULL.
   */
  public static function reason(Request $request, array $botPatterns, bool $beacon): ?string {
    if (UserAgent::isBot((string) $request->headers->get('User-Agent', ''), $botPatterns)) {
      return 'ua';
    }
    if (stripos((string) $request->headers->get('Sec-CH-UA', ''), 'headless') !== FALSE) {
      return 'headless';
    }
    // Every browser sends Accept-Language; most HTTP libraries do not.
    if (trim((string) $request->headers->get('Accept-Language', '')) === '') {
      return 'headers';
    }
    // Browsers too old to send Sec-Fetch-Site are let through.
    $site = $request->headers->get('Sec-Fetch-Site');
    if ($beacon && $site !== NULL && $site !== 'same-origin') {
      return 'headers';
    }
    return NULL;
  }

}
