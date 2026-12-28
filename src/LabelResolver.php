<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Route;

/**
 * Turns aggregate dimension keys into plain-text labels and links.
 *
 * Entities are loaded in bulk, once per type, for a whole list of rows. Keys
 * core does not know, such as page types added by another module, are shown
 * as stored unless a hook_cookieless_stats_labels_alter() implementation
 * names them.
 */
class LabelResolver {

  use StringTranslationTrait;

  /**
   * Constructs a LabelResolver.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected ModuleHandlerInterface $moduleHandler,
    protected RouteProviderInterface $routeProvider,
    protected PathValidatorInterface $pathValidator,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected ModuleExtensionList $moduleList,
  ) {}

  /**
   * Routes whose pages are reached by an error, never by a link.
   */
  public const UNLINKED_ROUTES = ['system.401', 'system.403', 'system.404', 'system.4xx'];

  /**
   * Adds "label", "kind", "subtitle" and "url" (Url or NULL) to rows.
   *
   * @param string $dim
   *   The dimension of the rows: page, bundle, path, referrer or other.
   * @param array[] $rows
   *   Rows as returned by Report::top().
   * @param string[] $path_pages
   *   Optional map of normalized URL path => recorded page key (from
   *   Report::pagesForPaths()), used when annotating the path dimension so
   *   URLs carry their resolved page title and kind (including custom signals,
   *   error pages and deleted entities).
   *
   * @return array[]
   *   The rows, with labels. Labels, kinds and subtitles are plain text;
   *   escape on output.
   */
  public function annotate(string $dim, array $rows, array $path_pages = []): array {
    $labels = $this->resolve($dim, array_column($rows, 'dkey'), $path_pages);
    foreach ($rows as &$row) {
      $row['label'] = $labels[$row['dkey']]['label'];
      $row['kind'] = $labels[$row['dkey']]['kind'];
      $row['subtitle'] = $labels[$row['dkey']]['subtitle'] ?? '';
      $row['url'] = $labels[$row['dkey']]['url'];
    }
    return $rows;
  }

  /**
   * Returns the label of one dimension key.
   */
  public function label(string $dim, string $dkey): string {
    return $this->resolve($dim, [$dkey])[$dkey]['label'];
  }

  /**
   * Returns label, kind, url, parent bundle key and detail text for one key.
   *
   * @param string $dim
   *   The dimension.
   * @param string $dkey
   *   The dimension key.
   * @param string|null $page_key
   *   For the path dimension, an optional recorded page key from
   *   Report::pagesForPaths().
   *
   * @return array
   *   Keys: label (string), kind (string), subtitle (string), url (Url|null),
   *   bundle (string|null), detail (string), page (string|null),
   *   page_label (string).
   */
  public function describe(string $dim, string $dkey, ?string $page_key = NULL): array {
    $path_pages = ($dim === 'path' && $page_key !== NULL) ? [$dkey => $page_key] : [];
    $resolved = $this->resolve($dim, [$dkey], $path_pages)[$dkey];
    $bundle = NULL;
    $detail = '';
    $page = NULL;
    $page_label = '';
    if ($dim === 'page') {
      [$type, $key] = explode(':', $dkey, 2) + [1 => ''];
      if ($type === 'node' && ctype_digit($key) && $this->entityTypeManager->hasDefinition('node')) {
        $entity = $this->entityTypeManager->getStorage('node')->load($key);
        if ($entity) {
          $bundle = 'node:' . $entity->bundle();
        }
        $detail = $dkey;
      }
      elseif ($type === 'term' && ctype_digit($key) && $this->entityTypeManager->hasDefinition('taxonomy_term')) {
        $entity = $this->entityTypeManager->getStorage('taxonomy_term')->load($key);
        if ($entity) {
          $bundle = 'term:' . $entity->bundle();
        }
        $detail = $dkey;
      }
      elseif ($type === 'view') {
        [$view_id, $display_id, $args] = explode(':', $key, 3) + [1 => '', 2 => ''];
        $view = $this->entityTypeManager->hasDefinition('view')
          ? $this->entityTypeManager->getStorage('view')->load($view_id)
          : NULL;
        if ($view) {
          $bundle = 'view:' . $view_id;
          $displays = $view->get('display');
          $display_title = $displays[$display_id]['display_title'] ?? $display_id;
          $detail = $args !== ''
            ? (string) $this->t('Display: @title (@id, args: @args)', [
              '@title' => $display_title,
              '@id' => "$view_id:$display_id",
              '@args' => $args,
            ])
            : (string) $this->t('Display: @title (@id)', [
              '@title' => $display_title,
              '@id' => "$view_id:$display_id",
            ]);
        }
        else {
          $detail = $dkey;
        }
      }
      elseif ($type === 'route') {
        $module = PageContext::routeModule($key);
        if ($module !== '') {
          $bundle = 'route:' . $module;
        }
        $detail = (string) $this->t('Route: @route', ['@route' => $key]);
      }
      else {
        $detail = $dkey;
      }
    }
    elseif ($dim === 'bundle') {
      $detail = $dkey;
    }
    elseif ($dim === 'referrer') {
      if ($dkey === '(direct)') {
        $detail = (string) $this->t('Visits with no external referrer header.');
      }
      elseif ($dkey === '(other)') {
        $detail = (string) $this->t('Referrers beyond the daily top @limit limit.', ['@limit' => Aggregator::DIM_LIMIT]);
      }
    }
    elseif ($dim === 'path') {
      if ($dkey === '(other)') {
        $detail = (string) $this->t('Paths beyond the daily top @limit limit.', ['@limit' => Aggregator::DIM_LIMIT]);
      }
      else {
        $resolved_page = $page_key ?? $this->pageKeyForPath($dkey);
        if ($resolved_page !== NULL) {
          $page_info = $this->describe('page', $resolved_page);
          $page = $resolved_page;
          $page_label = $page_info['label'];
          $bundle = $page_info['bundle'];
          if ($resolved['kind'] === '') {
            $resolved['kind'] = $page_info['kind'];
          }
          $detail = $page_info['detail'];
        }
      }
    }
    elseif ($dim === 'download') {
      if ($dkey === '(other)') {
        $detail = (string) $this->t('Downloads beyond the daily top @limit limit.', ['@limit' => Aggregator::DIM_LIMIT]);
      }
      else {
        $detail = str_starts_with($dkey, '/')
          ? (string) $this->t('Local file download')
          : (string) $this->t('External file download');
      }
    }
    return $resolved + [
      'subtitle' => '',
      'bundle' => $bundle,
      'detail' => $detail,
      'page' => $page,
      'page_label' => $page_label,
    ];
  }

  /**
   * Resolves keys to labels and URLs.
   *
   * @param string $dim
   *   The dimension.
   * @param string[] $dkeys
   *   The keys.
   * @param string[] $path_pages
   *   Optional map of URL path => page key for the path dimension.
   *
   * @return array[]
   *   For each key: label (string), kind (string), subtitle (string) and
   *   url (Url or NULL).
   */
  protected function resolve(string $dim, array $dkeys, array $path_pages = []): array {
    $dkeys = array_values(array_unique(array_map('strval', $dkeys)));
    $out = [];
    if ($dim === 'path') {
      $pages_by_path = [];
      foreach ($dkeys as $dkey) {
        if ($dkey === '(other)') {
          continue;
        }
        $page_key = $path_pages[$dkey] ?? $this->pageKeyForPath($dkey);
        if ($page_key !== NULL && $page_key !== '') {
          $pages_by_path[$dkey] = $page_key;
        }
      }
      $page_labels = $pages_by_path ? $this->resolve('page', array_values($pages_by_path)) : [];
      foreach ($dkeys as $dkey) {
        $base = $this->otherLabel('path', $dkey);
        $page_key = $pages_by_path[$dkey] ?? NULL;
        if ($page_key !== NULL && isset($page_labels[$page_key])) {
          $pl = $page_labels[$page_key];
          $base['kind'] = $pl['kind'];
          $base['subtitle'] = ($pl['label'] !== '' && $pl['label'] !== $dkey) ? $pl['label'] : '';
        }
        $out[$dkey] = $base + ['subtitle' => ''];
      }
      return $this->alter($out, $dim);
    }
    if (!in_array($dim, ['page', 'bundle'], TRUE)) {
      foreach ($dkeys as $dkey) {
        $out[$dkey] = $this->otherLabel($dim, $dkey) + ['subtitle' => ''];
      }
      return $this->alter($out, $dim);
    }

    // Group the ids of each kind so every kind is loaded with one query.
    $ids = [];
    $parsed = [];
    foreach ($dkeys as $dkey) {
      [$type, $key] = explode(':', $dkey, 2) + [1 => ''];
      $parsed[$dkey] = [$type, $key];
      if ($dim === 'bundle' && in_array($type, ['node', 'term', 'view'], TRUE)) {
        $ids[$type === 'view' ? 'view' : $type . '_bundle'][] = $key;
      }
      elseif ($type === 'view') {
        $ids['view'][] = explode(':', $key, 2)[0];
      }
      elseif (in_array($type, ['node', 'term'], TRUE) && ctype_digit($key)) {
        $ids[$type][] = $key;
      }
    }
    $entities = [];
    $storage_ids = [
      'node' => 'node',
      'term' => 'taxonomy_term',
      'view' => 'view',
      'node_bundle' => 'node_type',
      'term_bundle' => 'taxonomy_vocabulary',
    ];
    foreach ($ids as $kind => $kind_ids) {
      $entity_type = $storage_ids[$kind];
      if ($this->entityTypeManager->hasDefinition($entity_type)) {
        $entities[$kind] = $this->entityTypeManager->getStorage($entity_type)
          ->loadMultiple(array_unique($kind_ids));
      }
    }

    foreach ($parsed as $dkey => [$type, $key]) {
      $out[$dkey] = ($dim === 'bundle'
        ? $this->bundleLabel($type, $key, $entities)
        : $this->pageLabel($type, $key, $entities)) + ['kind' => '', 'subtitle' => ''];
    }

    // A front page served by a view or a route has no title of its own worth
    // showing; an entity keeps its title and is marked after the alter hook.
    $front = $dim === 'page' ? $this->frontKey() : NULL;
    $front_is_entity = $front !== NULL && preg_match('/^(node|term):/', $front);
    if ($front !== NULL && !$front_is_entity && isset($out[$front])) {
      $out[$front]['label'] = (string) $this->t('Front page');
      $out[$front]['url'] = Url::fromRoute('<front>');
    }

    $out = $this->alter($out, $dim);

    if ($front_is_entity && isset($out[$front])) {
      $out[$front]['label'] .= ' ' . $this->t('(front)');
    }
    return $out;
  }

  /**
   * Lets other modules name keys, keeping every key, label and kind a string.
   */
  protected function alter(array $out, string $dim): array {
    $altered = $out;
    $this->moduleHandler->alter('cookieless_stats_labels', $altered, $dim);
    foreach ($out as $dkey => $default) {
      $label = $altered[$dkey]['label'] ?? NULL;
      if (is_scalar($label) || $label instanceof \Stringable) {
        $kind = $altered[$dkey]['kind'] ?? '';
        $subtitle = $altered[$dkey]['subtitle'] ?? ($default['subtitle'] ?? '');
        $out[$dkey] = [
          'label' => (string) $label,
          'kind' => is_scalar($kind) || $kind instanceof \Stringable ? (string) $kind : '',
          'subtitle' => is_scalar($subtitle) || $subtitle instanceof \Stringable ? (string) $subtitle : '',
          'url' => $altered[$dkey]['url'] ?? NULL,
        ];
      }
    }
    return $out;
  }

  /**
   * Resolves a page key.
   */
  protected function pageLabel(string $type, string $key, array $entities): array {
    switch ($type) {
      case 'node':
      case 'term':
        $entity = $entities[$type][$key] ?? NULL;
        if (!$entity) {
          return [
            'label' => (string) $this->t('@type @key (deleted)', ['@type' => $type, '@key' => $key]),
            'kind' => $type === 'node' ? (string) $this->t('Content') : (string) $this->t('Taxonomy'),
            'url' => NULL,
          ];
        }
        // Without access the row keeps its key, so the numbers stay complete.
        if (!$entity->access('view label')) {
          return [
            'label' => "$type:$key",
            'kind' => $this->bundleName($entity->getEntityTypeId(), $entity->bundle()),
            'url' => NULL,
          ];
        }
        return [
          'label' => (string) $entity->label(),
          'kind' => $this->bundleName($entity->getEntityTypeId(), $entity->bundle()),
          'url' => $entity->toUrl(),
        ];

      case 'view':
        [$view_id, $display_id, $args] = explode(':', $key, 3) + [1 => '', 2 => ''];
        $view = $entities['view'][$view_id] ?? NULL;
        if (!$view) {
          return [
            'label' => (string) $this->t('view @key (deleted)', ['@key' => $key]),
            'kind' => (string) $this->t('View'),
            'url' => NULL,
          ];
        }
        $displays = $view->get('display');
        $arg_list = $args === '' ? [] : explode('/', $args);
        $view_name = (string) $view->label();
        $label = $this->viewLabel($view_name, $displays, $display_id);
        if ($arg_list) {
          $label .= ': ' . implode(', ', $arg_list);
        }
        return [
          'label' => $label,
          'kind' => (string) $this->t('View: @view', ['@view' => $view_name]),
          'url' => $this->routeUrl("view.$view_id.$display_id", $arg_list),
        ];

      case 'route':
        $route = $this->route($key);
        return [
          'label' => $route ? $this->routeTitle($route, $key) : $key,
          'kind' => $this->routeKind($key),
          'url' => $route ? $this->routeUrl($key) : NULL,
        ];

      default:
        return ['label' => "$type:$key", 'url' => NULL];
    }
  }

  /**
   * Returns the human name of an entity bundle, or '' when it is unknown.
   */
  protected function bundleName(string $entity_type, string $bundle): string {
    $info = $this->bundleInfo->getBundleInfo($entity_type);
    return isset($info[$bundle]['label']) ? (string) $info[$bundle]['label'] : '';
  }

  /**
   * Names the sort of page a route serves.
   *
   * System routes, such as the error pages, are "System". Others are named
   * by the module their name starts with, as core and contrib routes are.
   */
  protected function routeKind(string $name): string {
    if (in_array($name, self::UNLINKED_ROUTES, TRUE)) {
      return (string) $this->t('System: @code', ['@code' => substr($name, 7)]);
    }
    $module = PageContext::routeModule($name);
    if ($module === 'system') {
      return (string) $this->t('System');
    }
    if ($module !== '' && $this->moduleHandler->moduleExists($module)) {
      return $this->moduleList->getName($module);
    }
    return '';
  }

  /**
   * Resolves a key of a non-page, non-bundle dimension.
   */
  protected function otherLabel(string $dim, string $dkey): array {
    switch ($dim) {
      case 'referrer':
        if ($dkey === '(direct)') {
          return ['label' => (string) $this->t('Direct'), 'kind' => (string) $this->t('No referrer'), 'url' => NULL];
        }
        if ($dkey === '(other)') {
          return ['label' => (string) $this->t('Other referrers'), 'kind' => (string) $this->t('Capped'), 'url' => NULL];
        }
        return ['label' => $dkey, 'kind' => '', 'url' => NULL];

      case 'path':
        if ($dkey === '(other)') {
          return ['label' => (string) $this->t('Other URLs'), 'kind' => (string) $this->t('Capped'), 'url' => NULL];
        }
        return ['label' => $dkey, 'kind' => '', 'url' => $this->pathUrl($dkey)];

      case 'download':
        if ($dkey === '(other)') {
          return ['label' => (string) $this->t('Other downloads'), 'kind' => (string) $this->t('Capped'), 'url' => NULL];
        }
        $ext = strtoupper((string) pathinfo($dkey, PATHINFO_EXTENSION));
        if (str_starts_with($dkey, '/')) {
          return ['label' => $dkey, 'kind' => $ext, 'url' => $this->pathUrl($dkey)];
        }
        $kind = $ext !== ''
          ? (string) $this->t('External · @ext', ['@ext' => $ext])
          : (string) $this->t('External');
        return ['label' => $dkey, 'kind' => $kind, 'url' => NULL];

      case 'device':
        $label = match ($dkey) {
          'desktop' => (string) $this->t('Desktop'),
          'mobile' => (string) $this->t('Mobile'),
          'tablet' => (string) $this->t('Tablet'),
          'other' => (string) $this->t('Other'),
          default => ucfirst($dkey),
        };
        return ['label' => $label, 'kind' => (string) $this->t('Device'), 'url' => NULL];

      case 'browser':
        return ['label' => $dkey, 'kind' => (string) $this->t('Browser'), 'url' => NULL];

      default:
        return ['label' => $dkey, 'kind' => '', 'url' => NULL];
    }
  }

  /**
   * Builds a local URL from a normalized path, or NULL when invalid.
   */
  protected function pathUrl(string $path): ?Url {
    if (!str_starts_with($path, '/')) {
      return NULL;
    }
    try {
      $url = Url::fromUserInput($path);
      $url->toString(TRUE);
      return $url;
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /**
   * Names a view display by its title, or by the view when it has none.
   *
   * The display name is added when an earlier page display of the same view
   * already has that label, so a tag page does not read as the main page.
   */
  protected function viewLabel(string $view_label, array $displays, string $display_id): string {
    $label = $this->viewTitle($displays, $display_id) ?: $view_label;
    foreach ($displays as $id => $display) {
      if ($id === $display_id) {
        break;
      }
      if (($display['display_plugin'] ?? '') === 'page' && ($this->viewTitle($displays, (string) $id) ?: $view_label) === $label) {
        return $label . ': ' . ($displays[$display_id]['display_title'] ?? $display_id);
      }
    }
    return $label;
  }

  /**
   * Returns the title a view display sets, or '' when it has none.
   *
   * A title with placeholders for arguments is not used: the arguments are
   * stored apart and shown after the label.
   */
  protected function viewTitle(array $displays, string $display_id): string {
    $title = $displays[$display_id]['display_options']['title']
      ?? $displays['default']['display_options']['title']
      ?? '';
    $title = is_string($title) ? trim($title) : '';
    if ($title === '' || preg_match('/%\d|\{\{|\[\w+:/', $title)) {
      return '';
    }
    return $title;
  }

  /**
   * Loads a route by name, or returns NULL when it no longer exists.
   */
  protected function route(string $name): ?Route {
    try {
      return $this->routeProvider->getRouteByName($name);
    }
    catch (RouteNotFoundException) {
      return NULL;
    }
  }

  /**
   * Returns the static title of a route, or its name when it has none.
   */
  protected function routeTitle(Route $route, string $name): string {
    $title = $route->getDefault('_title');
    // Routes declared with the #[Route] attribute carry translated markup.
    if ($title instanceof \Stringable) {
      return (string) $title !== '' ? (string) $title : $name;
    }
    if (!is_string($title) || $title === '') {
      return $name;
    }
    $arguments = $route->getDefault('_title_arguments');
    $context = $route->getDefault('_title_context');
    // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
    return (string) new TranslatableMarkup($title, is_array($arguments) ? $arguments : [], is_string($context) ? ['context' => $context] : []);
  }

  /**
   * Builds a link to a route, filling its path variables with $args in order.
   *
   * @return \Drupal\Core\Url|null
   *   The URL, or NULL when the route is gone, is only reached by an error,
   *   does not answer GET, or needs a value that $args does not give.
   */
  protected function routeUrl(string $name, array $args = []): ?Url {
    if (in_array($name, self::UNLINKED_ROUTES, TRUE)) {
      return NULL;
    }
    $route = $this->route($name);
    $methods = $route ? $route->getMethods() : [];
    if (!$route || ($methods && !in_array('GET', $methods, TRUE))) {
      return NULL;
    }
    try {
      $params = [];
      foreach (array_values($route->compile()->getPathVariables()) as $i => $var) {
        if (isset($args[$i])) {
          $params[$var] = $args[$i];
        }
        elseif (!$route->hasDefault($var)) {
          return NULL;
        }
      }
      $url = Url::fromRoute($name, $params);
      // Fail here rather than while the dashboard renders. Collect metadata
      // explicitly so URL generation does not leak into the render context.
      $url->toString(TRUE);
      return $url;
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /**
   * Resolves a bundle key.
   *
   * Supports keys such as node:article, term:tags, view:blog or route:user.
   */
  protected function bundleLabel(string $type, string $key, array $entities): array {
    if ($type === 'route') {
      if ($key === 'system') {
        return ['label' => (string) $this->t('System'), 'kind' => (string) $this->t('System'), 'url' => NULL];
      }
      $label = ($key !== '' && $this->moduleHandler->moduleExists($key))
        ? $this->moduleList->getName($key)
        : $key;
      return ['label' => $label, 'kind' => (string) $this->t('Module'), 'url' => NULL];
    }
    if (!in_array($type, ['node', 'term', 'view'], TRUE)) {
      return ['label' => "$type:$key", 'kind' => '', 'url' => NULL];
    }
    $kind = $type === 'view' ? 'view' : $type . '_bundle';
    $entity = $entities[$kind][$key] ?? NULL;
    $bundle_kind = match ($type) {
      'node' => (string) $this->t('Content type'),
      'term' => (string) $this->t('Vocabulary'),
      default => (string) $this->t('View'),
    };
    if (!$entity) {
      return [
        'label' => (string) $this->t('@type @key (deleted)', ['@type' => $type, '@key' => $key]),
        'kind' => $bundle_kind,
        'url' => NULL,
      ];
    }
    return ['label' => (string) $entity->label(), 'kind' => $bundle_kind, 'url' => NULL];
  }

  /**
   * Resolves a normalized URL path to its Drupal page key, if currently routed.
   */
  protected function pageKeyForPath(string $path): ?string {
    if ($path === '/') {
      return $this->frontKey();
    }
    if (!str_starts_with($path, '/')) {
      return NULL;
    }
    try {
      $url = $this->pathValidator->getUrlIfValidWithoutAccessCheck($path);
    }
    catch (\Exception) {
      return NULL;
    }
    return $url ? $this->urlToPageKey($url) : NULL;
  }

  /**
   * Returns the page key of the configured front page.
   */
  protected function frontKey(): ?string {
    $front = (string) $this->configFactory->get('system.site')->get('page.front');
    if ($front === '') {
      return NULL;
    }
    $url = $this->pathValidator->getUrlIfValidWithoutAccessCheck($front);
    return $url ? $this->urlToPageKey($url) : NULL;
  }

  /**
   * Turns a routed Url into its page key.
   *
   * Produces keys such as node:N, term:N, view:id:display or route:name.
   */
  protected function urlToPageKey(Url $url): ?string {
    if (!$url->isRouted()) {
      return NULL;
    }
    $name = $url->getRouteName();
    $params = $url->getRouteParameters();
    if ($name === 'entity.node.canonical' && isset($params['node'])) {
      return 'node:' . $params['node'];
    }
    if ($name === 'entity.taxonomy_term.canonical' && isset($params['taxonomy_term'])) {
      return 'term:' . $params['taxonomy_term'];
    }
    $route = $this->route($name);
    if ($route && $route->hasDefault('view_id') && $route->hasDefault('display_id')) {
      return 'view:' . $route->getDefault('view_id') . ':' . $route->getDefault('display_id');
    }
    return 'route:' . $name;
  }

}
