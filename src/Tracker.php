<?php

namespace Drupal\cookieless_stats;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\path_alias\AliasManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Validates a beacon request and records the hit or download.
 */
class Tracker {

  /**
   * Largest accepted request body, in bytes.
   */
  public const MAX_BODY = 4096;

  /**
   * The per-IP flood limit as a multiple of the per-visitor limit.
   */
  public const IP_FLOOD_FACTOR = 5;

  /**
   * Minimum seconds between two writes of the private address flag.
   */
  public const PRIVATE_IP_FLAG_INTERVAL = 3600;

  /**
   * Constructs a Tracker.
   */
  public function __construct(
    protected Connection $database,
    protected ConfigFactoryInterface $configFactory,
    protected VisitorHasher $hasher,
    protected PageContext $pageContext,
    protected VisitResolver $visitResolver,
    protected FloodInterface $flood,
    protected AccountInterface $currentUser,
    protected TimeInterface $time,
    protected PathMatcherInterface $pathMatcher,
    protected StateInterface $state,
    protected ?AliasManagerInterface $aliasManager = NULL,
    protected ?DomainResolver $domains = NULL,
  ) {}

  /**
   * Records the hit or download described by a beacon request.
   *
   * A download beacon carries e = 'd' and the clicked URL in d. It passes the
   * same checks and flood limits as a page hit.
   *
   * @return bool
   *   TRUE when a row was written.
   */
  public function record(Request $request): bool {
    // Reject a declared oversized body before reading it.
    if ((int) $request->headers->get('Content-Length', '0') > self::MAX_BODY) {
      return FALSE;
    }
    $body = $request->getContent();
    if (!is_string($body) || strlen($body) > self::MAX_BODY) {
      return FALSE;
    }
    $data = json_decode($body, TRUE, 16);
    if (!is_array($data)) {
      return FALSE;
    }
    $p = $data['p'] ?? NULL;
    $ctx_json = $data['c'] ?? NULL;
    $sig = $data['s'] ?? NULL;
    $r = $data['r'] ?? '';
    if (!is_string($p) || !str_starts_with($p, '/') || !is_string($ctx_json) || !is_string($sig) || !is_string($r)) {
      return FALSE;
    }
    if (!$this->pageContext->verify($ctx_json, $sig)) {
      return FALSE;
    }
    $ctx = $this->pageContext->decode($ctx_json);
    if ($ctx === NULL) {
      return FALSE;
    }

    $config = $this->configFactory->get('cookieless_stats.settings');
    $host = $this->resolveHost($request);
    $file = NULL;
    if (($data['e'] ?? NULL) === 'd') {
      $file = is_string($data['d'] ?? NULL) ? $this->downloadKey($data['d'], $request->getHost(), (array) $config->get('download_extensions'), $host) : '';
      if ($file === '') {
        return FALSE;
      }
    }
    $path = self::normalizePath($p);
    if ($path === '') {
      return FALSE;
    }
    if ($this->isExcludedPath($path, (string) $config->get('excluded_paths'))) {
      return FALSE;
    }

    $visitor = $this->accept($request, $config, TRUE, $ctx['t'] . ':' . $ctx['k'], ($data['g'] ?? NULL) === 1, $host);
    if ($visitor === NULL) {
      return FALSE;
    }
    if ($file !== NULL) {
      $this->insertDownload($visitor, $file, $host);
      return TRUE;
    }

    $ua = (string) $request->headers->get('User-Agent', '');
    $now = $this->time->getRequestTime();
    $tz = $this->timezone();
    $day = Range::dayOf($now, $tz);
    $hour = (int) (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($tz))->format('G');

    if ($visitor === '') {
      // A reduced hit: no visit, referrer, device or browser.
      [$ref_host, $device, $browser] = ['', '', ''];
      $visit = ['vid' => 0, 'is_entry' => FALSE];
    }
    else {
      [$ref_host, $ref_path] = $this->parseReferrer($r, $request->getHost(), $host);
      $device = UserAgent::device($ua);
      $browser = UserAgent::browser($ua);
      $visit = $this->visitResolver->resolve($visitor, $day, $now, $path, $ref_path, $ref_host, $ctx, $device, $browser, $host);
    }

    $this->database->insert('cookieless_stats_hit')->fields([
      'ts' => $now,
      'day' => $day,
      'hour' => $hour,
      'host' => $host,
      'visitor' => $visitor,
      'vid' => $visit['vid'],
      'path' => $path,
      'type' => $ctx['t'],
      'pkey' => $ctx['k'],
      'bundle' => $ctx['b'],
      'front' => $ctx['f'],
      'referrer_host' => $ref_host,
      'device' => $device,
      'browser' => $browser,
      'is_entry' => $visit['is_entry'] ? 1 : 0,
    ])->execute();

    if ($ctx['t'] === 'node' && ctype_digit($ctx['k'])) {
      $this->database->merge('cookieless_stats_node')
        ->key('nid', (int) $ctx['k'])
        ->fields(['last_viewed' => $now])
        ->insertFields(['nid' => (int) $ctx['k'], 'total_views' => 1, 'last_viewed' => $now])
        ->expression('total_views', 'total_views + 1')
        ->execute();
    }
    return TRUE;
  }

  /**
   * Records a download served by the download route.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The download request.
   * @param string $key
   *   The stored file key, as Tracker::downloadKey() builds it.
   *
   * @return bool
   *   TRUE when a row was written.
   */
  public function recordDownload(Request $request, string $key): bool {
    $host = $this->resolveHost($request);
    $visitor = $this->accept($request, $this->configFactory->get('cookieless_stats.settings'), FALSE, '', FALSE, $host);
    if ($visitor === NULL) {
      return FALSE;
    }
    $this->insertDownload($visitor, $key, $host);
    return TRUE;
  }

  /**
   * Resolves the canonical host key for the request.
   */
  protected function resolveHost(Request $request): string {
    return $this->domains
      ? $this->domains->resolve($request)
      : DomainResolver::normalizeHost($request->getHost());
  }

  /**
   * Applies the checks every recorded request passes.
   *
   * Privacy signals, bots (see RequestCheck), excluded roles and both flood
   * limits. A beacon must also come from a page on this site. A request
   * that passes is registered with the flood control.
   *
   * A request with a privacy signal is rejected in exclude mode. In reduce
   * mode it is accepted without a visitor hash and only the per-IP flood
   * limit applies.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The module settings.
   * @param bool $beacon
   *   Whether the request is a beacon.
   * @param string $page
   *   The page key, for the rejected count.
   * @param bool $client_signal
   *   Whether the beacon reported a privacy signal the browser exposes to
   *   scripts, in case it did not send the header.
   * @param string $host
   *   The resolved canonical host key for the request.
   *
   * @return string|null
   *   The visitor hash, '' for a reduced request, or NULL when the request
   *   must not be recorded.
   */
  protected function accept(Request $request, ImmutableConfig $config, bool $beacon, string $page, bool $client_signal = FALSE, string $host = ''): ?string {
    $mode = (string) $config->get('privacy_signals');
    $signal = $client_signal || $request->headers->get('Sec-GPC') === '1' || $request->headers->get('DNT') === '1';
    $reduced = $signal && $mode === 'reduce';
    if ($signal && $mode === 'exclude') {
      $this->reject($request, $config, $page, 'privacy', $host);
      return NULL;
    }
    $reason = RequestCheck::reason($request, (array) $config->get('bot_patterns'), $beacon);
    if ($reason !== NULL) {
      $this->reject($request, $config, $page, $reason, $host);
      return NULL;
    }
    if (array_intersect($this->currentUser->getRoles(), (array) $config->get('excluded_roles'))) {
      return NULL;
    }
    $this->flagPrivateClientIp($request);
    $visitor = $reduced ? '' : $this->hasher->hash($request, $host);
    $limit = (int) $config->get('flood_limit');
    $window = (int) $config->get('flood_window');
    if (!$reduced && !$this->flood->isAllowed('cookieless_stats.hit', $limit, $window, $visitor)) {
      $this->reject($request, $config, $page, 'flood', $host);
      return NULL;
    }
    // Many visitor hashes behind one IP (forged user agents) are limited by a
    // second check. The identifier is a salted hash, never the raw IP.
    $ip = $this->hasher->hashIp($request);
    if (!$this->flood->isAllowed('cookieless_stats.hit_ip', $limit * self::IP_FLOOD_FACTOR, $window, $ip)) {
      $this->reject($request, $config, $page, 'flood', $host);
      return NULL;
    }
    if (!$reduced) {
      $this->flood->register('cookieless_stats.hit', $window, $visitor);
    }
    $this->flood->register('cookieless_stats.hit_ip', $window, $ip);
    return $visitor;
  }

  /**
   * Counts one filtered request for today, the page and the reason.
   *
   * Counting is capped per client address at the per-IP flood limit within
   * the flood window, so a flood of rejected requests cannot turn into a
   * flood of writes. Requests over the cap are dropped without a write.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The rejected request.
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The module settings.
   * @param string $page
   *   The page key from the signed page context, or '' for the download
   *   route. Never the unsigned path, so forged paths cannot grow the table.
   * @param string $reason
   *   One of privacy, ua, headless, headers or flood.
   * @param string $host
   *   The resolved canonical host key for the request.
   */
  protected function reject(Request $request, ImmutableConfig $config, string $page, string $reason, string $host = ''): void {
    $window = (int) $config->get('flood_window');
    $ip = $this->hasher->hashIp($request);
    if (!$this->flood->isAllowed('cookieless_stats.rejected', (int) $config->get('flood_limit') * self::IP_FLOOD_FACTOR, $window, $ip)) {
      return;
    }
    $this->flood->register('cookieless_stats.rejected', $window, $ip);
    $key = [
      'day' => Range::dayOf($this->time->getRequestTime(), $this->timezone()),
      'host' => $host,
      'page' => $page,
      'reason' => $reason,
    ];
    // COUNT is a function name, reserved under MySQL's IGNORE_SPACE: quote it.
    $this->database->merge('cookieless_stats_rejected')
      ->keys($key)
      ->insertFields($key + ['count' => 1])
      ->expression('count', '[count] + 1')
      ->execute();
  }

  /**
   * Notes when the client address is private or loopback.
   *
   * Behind an unconfigured reverse proxy every request seems to come from the
   * proxy, so all visitors share one address. Only a timestamp is stored, for
   * the status report.
   */
  protected function flagPrivateClientIp(Request $request): void {
    $ip = (string) $request->getClientIp();
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== FALSE) {
      return;
    }
    $now = $this->time->getRequestTime();
    if ($now - (int) $this->state->get('cookieless_stats.private_ip_seen', 0) >= self::PRIVATE_IP_FLAG_INTERVAL) {
      $this->state->set('cookieless_stats.private_ip_seen', $now);
    }
  }

  /**
   * Writes one download row.
   */
  protected function insertDownload(string $visitor, string $file, string $host = ''): void {
    $now = $this->time->getRequestTime();
    $this->database->insert('cookieless_stats_download')->fields([
      'ts' => $now,
      'day' => Range::dayOf($now, $this->timezone()),
      'host' => $host,
      'visitor' => $visitor,
      'file' => $file,
    ])->execute();
  }

  /**
   * Returns the site timezone.
   */
  protected function timezone(): string {
    return (string) $this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC';
  }

  /**
   * Normalizes a path: decoded, no query or fragment, lowercase, no slash.
   *
   * @return string
   *   The path, or '' when the decoded path is not valid UTF-8.
   */
  public static function normalizePath(string $p): string {
    $p = preg_split('/[?#]/', $p, 2)[0];
    $p = rawurldecode($p);
    if (!mb_check_encoding($p, 'UTF-8')) {
      return '';
    }
    $p = preg_replace('/[\x00-\x1F\x7F]+/', '', $p);
    $p = mb_strtolower($p);
    $p = preg_replace('#/{2,}#', '/', $p);
    if ($p !== '/') {
      $p = rtrim($p, "/ \t");
    }
    if ($p === '') {
      $p = '/';
    }
    return rtrim(mb_substr($p, 0, 255));
  }

  /**
   * Turns a clicked download URL into its stored key.
   *
   * A file on this site is keyed by its path, a file elsewhere by host and
   * path. Query string and fragment are dropped.
   *
   * @param string $url
   *   The absolute URL of the clicked link.
   * @param string $site_host
   *   The host of this site.
   * @param string[] $extensions
   *   The tracked file extensions, lowercase, without a dot.
   * @param string $canonical_host
   *   Optional resolved canonical host of this site (for domain aliases).
   *
   * @return string
   *   The key, or '' when the URL is not a tracked download.
   */
  public static function downloadKey(string $url, string $site_host, array $extensions, string $canonical_host = ''): string {
    if (!$extensions || !mb_check_encoding($url, 'UTF-8')) {
      return '';
    }
    $parts = parse_url($url);
    if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], TRUE) || ($parts['host'] ?? '') === '') {
      return '';
    }
    $raw_host = (string) $parts['host'];
    if (preg_match('/[\x00-\x20\x7F]/', $raw_host)) {
      return '';
    }
    $path = self::normalizePath($parts['path'] ?? '/');
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($extension === '' || !in_array($extension, $extensions, TRUE)) {
      return '';
    }
    $host = DomainResolver::normalizeHost($raw_host);
    if ($host === '') {
      return '';
    }
    $own_host = DomainResolver::normalizeHost($site_host);
    $own_canonical = $canonical_host !== '' ? DomainResolver::normalizeHost($canonical_host) : '';
    if ($host === $own_host || ($own_canonical !== '' && $host === $own_canonical)) {
      return $path;
    }
    return rtrim(mb_substr($host . $path, 0, 255));
  }

  /**
   * Checks the path, and its system path, against the excluded paths.
   */
  protected function isExcludedPath(string $path, string $patterns): bool {
    if ($patterns === '') {
      return FALSE;
    }
    if ($this->pathMatcher->matchPath($path, $patterns)) {
      return TRUE;
    }
    return $this->aliasManager && $this->pathMatcher->matchPath($this->aliasManager->getPathByAlias($path), $patterns);
  }

  /**
   * Splits a referrer URL into host and internal path.
   *
   * @param string $referrer
   *   The raw referrer URL.
   * @param string $site_host
   *   The HTTP host of the current request.
   * @param string $canonical_host
   *   Optional resolved canonical host of this site (for domain aliases).
   *
   * @return string[]
   *   The referrer host ('' for direct, '(internal)' for the same site) and
   *   the internal referrer path ('' unless internal).
   */
  protected function parseReferrer(string $referrer, string $site_host, string $canonical_host = ''): array {
    if ($referrer === '' || !mb_check_encoding($referrer, 'UTF-8')) {
      return ['', ''];
    }
    $parts = parse_url($referrer);
    if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], TRUE)) {
      return ['', ''];
    }
    $raw_host = (string) ($parts['host'] ?? '');
    if ($raw_host === '' || preg_match('/[\x00-\x20\x7F]/', $raw_host)) {
      return ['', ''];
    }
    $host = DomainResolver::normalizeHost($raw_host);
    if ($host === '') {
      return ['', ''];
    }
    $own_host = DomainResolver::normalizeHost($site_host);
    $own_canonical = $canonical_host !== '' ? DomainResolver::normalizeHost($canonical_host) : '';
    if ($host === $own_host || ($own_canonical !== '' && $host === $own_canonical)) {
      return ['(internal)', self::normalizePath($parts['path'] ?? '/')];
    }
    return [rtrim(mb_substr($host, 0, 255)), ''];
  }

}
