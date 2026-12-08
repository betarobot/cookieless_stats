<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Routing\RouteMatchInterface;

/**
 * Describes the rendered page and signs that description.
 */
class PageContext {

  /**
   * Allowed page types.
   */
  const TYPES = ['node', 'view', 'term', 'route'];

  /**
   * Longest accepted page key, in bytes.
   */
  const MAX_KEY = 128;

  /**
   * Constructs a PageContext.
   */
  public function __construct(
    protected RouteMatchInterface $currentRouteMatch,
    protected PathMatcherInterface $pathMatcher,
    protected PrivateKey $privateKey,
  ) {}

  /**
   * Builds the context of the current page.
   *
   * @return array
   *   Keys: t (type), k (key), b (bundle), f (front page flag).
   */
  public function build(): array {
    $route_name = (string) $this->currentRouteMatch->getRouteName();
    $route = $this->currentRouteMatch->getRouteObject();
    $defaults = $route ? $route->getDefaults() : [];
    $ctx = ['t' => 'route', 'k' => $route_name, 'b' => '', 'f' => 0];

    // A view may serve the term route; the term says more than the view.
    if ($route_name === 'entity.taxonomy_term.canonical') {
      $ctx = $this->entityContext('term', 'taxonomy_term');
    }
    elseif (!empty($defaults['view_id']) && !empty($defaults['display_id'])) {
      $ctx = [
        't' => 'view',
        'k' => $this->viewKey($defaults['view_id'] . ':' . $defaults['display_id']),
        'b' => (string) $defaults['view_id'],
        'f' => 0,
      ];
    }
    elseif ($route_name === 'entity.node.canonical') {
      $ctx = $this->entityContext('node', 'node');
    }

    $ctx['f'] = $this->pathMatcher->isFrontPage() ? 1 : 0;
    return $ctx;
  }

  /**
   * Appends the arguments of a view page to its key.
   *
   * @param string $key
   *   The view and display, as "view:display".
   *
   * @return string
   *   "view:display:first/second", or the given key when the view page has no
   *   arguments or the result would be too long to be accepted.
   */
  protected function viewKey(string $key): string {
    $map = $this->currentRouteMatch->getRouteObject()->getOption('_view_argument_map') ?: [];
    $args = [];
    foreach ($map as $attribute => $parameter) {
      $parameter ??= $attribute;
      // The raw value is the one in the URL; the other may be an entity.
      $arg = $this->currentRouteMatch->getRawParameter($parameter) ?? $this->currentRouteMatch->getParameter($parameter);
      if (is_scalar($arg) && (string) $arg !== '') {
        $args[] = (string) $arg;
      }
    }
    $full = $key . ':' . implode('/', $args);
    return $args && strlen($full) <= self::MAX_KEY ? $full : $key;
  }

  /**
   * Builds the context for an entity canonical route.
   */
  protected function entityContext(string $type, string $parameter): array {
    $entity = $this->currentRouteMatch->getParameter($parameter);
    if (is_object($entity)) {
      return [
        't' => $type,
        'k' => (string) $entity->id(),
        'b' => (string) $entity->bundle(),
        'f' => 0,
      ];
    }
    return ['t' => $type, 'k' => (string) $entity, 'b' => '', 'f' => 0];
  }

  /**
   * Encodes a context as JSON with a fixed key order.
   */
  public function encode(array $ctx): string {
    return json_encode([
      't' => (string) ($ctx['t'] ?? ''),
      'k' => (string) ($ctx['k'] ?? ''),
      'b' => (string) ($ctx['b'] ?? ''),
      'f' => (int) ($ctx['f'] ?? 0),
    ]);
  }

  /**
   * Signs an encoded context.
   */
  public function sign(string $json): string {
    return hash_hmac('sha256', $json, $this->privateKey->get() . 'cookieless_stats');
  }

  /**
   * Verifies the signature of an encoded context.
   */
  public function verify(string $json, string $sig): bool {
    return hash_equals($this->sign($json), $sig);
  }

  /**
   * Decodes and validates an encoded context.
   *
   * @return array|null
   *   The context, or NULL when it is malformed.
   */
  public function decode(string $json): ?array {
    $data = json_decode($json, TRUE);
    if (!is_array($data)
      || !isset($data['t'], $data['k'], $data['b'], $data['f'])
      || !is_string($data['t']) || !in_array($data['t'], self::TYPES, TRUE)
      || !is_string($data['k']) || strlen($data['k']) > self::MAX_KEY
      || !is_string($data['b']) || strlen($data['b']) > 64
      || !in_array($data['f'], [0, 1], TRUE)) {
      return NULL;
    }
    return [
      't' => $data['t'],
      'k' => $data['k'],
      'b' => $data['b'],
      'f' => $data['f'],
    ];
  }

}
