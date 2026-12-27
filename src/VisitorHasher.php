<?php

namespace Drupal\cookieless_stats;

use Symfony\Component\HttpFoundation\Request;

/**
 * Derives an anonymous, daily-rotating visitor identifier from a request.
 */
class VisitorHasher {

  /**
   * Constructs a VisitorHasher.
   *
   * @param \Drupal\cookieless_stats\SaltManager $salt
   *   The salt manager.
   */
  public function __construct(protected SaltManager $salt) {
  }

  /**
   * Returns a 32 character hex hash identifying the visitor for today.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param string|null $host
   *   Optional resolved canonical host key; defaults to the normalized HTTP
   *   host of the request.
   */
  public function hash(Request $request, ?string $host = NULL): string {
    $resolved_host = $host !== NULL && $host !== ''
      ? $host
      : DomainResolver::normalizeHost($request->getHost());
    $data = implode("\n", [
      (string) $request->getClientIp(),
      (string) $request->headers->get('User-Agent', ''),
      (string) $request->headers->get('Accept-Language', ''),
      $resolved_host !== '' ? $resolved_host : $request->getHost(),
    ]);
    return substr(hash_hmac('sha256', $data, $this->salt->current()), 0, 32);
  }

  /**
   * Returns a salted hash of the client IP, for flood control only.
   *
   * The raw IP address is never stored.
   */
  public function hashIp(Request $request): string {
    return hash_hmac('sha256', (string) $request->getClientIp(), $this->salt->current());
  }

}
