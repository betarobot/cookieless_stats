<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Routing\RouteMatchInterface;

/**
 * Describes the rendered page and signs that description.
 */
class PageContext {

  /**
   * Pattern of a valid page type machine name.
   *
   * Matches core's node, view, term and route, or a custom type added via
   * hook_cookieless_stats_page_context_alter().
   */
  public const TYPE_PATTERN = '/^[a-z][a-z0-9_]{0,15}$/';

  /**
   * Longest accepted page key, in bytes.
   */
  public const MAX_KEY = 128;

  /**
   * Constructs a PageContext.
   */
  public function __construct(
    protected RouteMatchInterface $currentRouteMatch,
    protected PathMatcherInterface $pathMatcher,
    protected PrivateKey $privateKey,
    protected ModuleHandlerInterface $moduleHandler,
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
    $ctx = ['t' => 'route', 'k' => $route_name, 'b' => self::routeModule($route_name), 'f' => 0];

    // A view may serve the term route; the term says more than the view.
    if ($route_name === 'entity.taxonomy_term.canonical') {
      $ctx = $this->entityContext('term', 'taxonomy_term');
    }
    elseif (!empty($defaults['view_id']) && !empty($defaults['display_id'])) {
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

    // Other modules may describe pages core does not know, such as the
    // arguments of a view page. A context the endpoint would refuse is ignored.
    $altered = $ctx;
    $this->moduleHandler->alter('cookieless_stats_page_context', $altered, $this->currentRouteMatch);
    if (is_array($altered) && $this->isValid($altered + ['f' => 0])) {
      $ctx = $altered;
    }

    $ctx = [
      't' => (string) $ctx['t'],
      'k' => (string) $ctx['k'],
      'b' => (string) $ctx['b'],
      'f' => $this->pathMatcher->isFrontPage() ? 1 : 0,
    ];
    return $ctx;
  }

  /**
   * Extracts the module machine name from a route name, or '' when none fits.
   *
   * Entity routes follow entity.<entity_type>.<rel>, so the second segment
   * identifies the providing module; other routes use the first segment.
   */
  public static function routeModule(string $route_name): string {
    if ($route_name === '' || !str_contains($route_name, '.')) {
      return '';
    }
    $parts = explode('.', $route_name, 3);
    $module = ($parts[0] === 'entity' && isset($parts[1])) ? $parts[1] : $parts[0];
    return preg_match('/^[a-z][a-z0-9_]{0,63}$/', $module) ? $module : '';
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
    if (!is_array($data) || !$this->isValid($data)) {
      return NULL;
    }
    return [
      't' => $data['t'],
      'k' => $data['k'],
      'b' => $data['b'],
      'f' => $data['f'],
    ];
  }

  /**
   * Checks that a context has a valid type, key, bundle and front flag.
   */
  protected function isValid(array $data): bool {
    return isset($data['t'], $data['k'], $data['b'], $data['f'])
      && is_string($data['t']) && preg_match(self::TYPE_PATTERN, $data['t'])
      && is_string($data['k']) && strlen($data['k']) <= self::MAX_KEY
      && is_string($data['b']) && strlen($data['b']) <= 64
      && in_array($data['f'], [0, 1], TRUE);
  }

}
