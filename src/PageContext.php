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

    if (!empty($defaults['view_id']) && !empty($defaults['display_id'])) {
      $ctx = [
        't' => 'view',
        'k' => $defaults['view_id'] . ':' . $defaults['display_id'],
        'b' => (string) $defaults['view_id'],
        'f' => 0,
      ];
    }
    elseif ($route_name === 'entity.node.canonical') {
      $ctx = $this->entityContext('node', 'node');
    }
    elseif ($route_name === 'entity.taxonomy_term.canonical') {
      $ctx = $this->entityContext('term', 'taxonomy_term');
    }

    $ctx['f'] = $this->pathMatcher->isFrontPage() ? 1 : 0;
    return $ctx;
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
      || !is_string($data['k']) || strlen($data['k']) > 128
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
