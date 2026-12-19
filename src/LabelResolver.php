<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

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
  ) {}

  /**
   * Adds "label" and "url" (Url or NULL) to rows that have a dkey.
   *
   * @param string $dim
   *   The dimension of the rows: page, bundle, path, referrer or other.
   * @param array[] $rows
   *   Rows as returned by Report::top().
   *
   * @return array[]
   *   The rows, with labels. Labels are plain text; escape on output.
   */
  public function annotate(string $dim, array $rows): array {
    $labels = $this->resolve($dim, array_column($rows, 'dkey'));
    foreach ($rows as &$row) {
      $row['label'] = $labels[$row['dkey']]['label'];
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
   * Resolves keys to labels and URLs.
   *
   * @param string $dim
   *   The dimension.
   * @param string[] $dkeys
   *   The keys.
   *
   * @return array[]
   *   For each key: label (string) and url (Url or NULL).
   */
  protected function resolve(string $dim, array $dkeys): array {
    $dkeys = array_values(array_unique(array_map('strval', $dkeys)));
    $out = [];
    if (!in_array($dim, ['page', 'bundle'], TRUE)) {
      foreach ($dkeys as $dkey) {
        $out[$dkey] = ['label' => $dkey, 'url' => NULL];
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
      $entity_type = $storage_ids[$kind] ?? NULL;
      if ($entity_type && $this->entityTypeManager->hasDefinition($entity_type)) {
        $entities[$kind] = $this->entityTypeManager->getStorage($entity_type)
          ->loadMultiple(array_unique($kind_ids));
      }
    }

    foreach ($parsed as $dkey => [$type, $key]) {
      $out[$dkey] = $dim === 'bundle'
        ? $this->bundleLabel($type, $key, $entities)
        : $this->pageLabel($type, $key, $entities);
    }
    $out = $this->alter($out, $dim);

    $front = $this->frontKey();
    if ($dim === 'page' && $front !== NULL && isset($out[$front])) {
      $out[$front]['label'] .= ' ' . $this->t('(front)');
    }
    return $out;
  }

  /**
   * Lets other modules name keys, keeping every key and its label a string.
   */
  protected function alter(array $out, string $dim): array {
    $altered = $out;
    $this->moduleHandler->alter('cookieless_stats_labels', $altered, $dim);
    foreach ($out as $dkey => $default) {
      $label = $altered[$dkey]['label'] ?? NULL;
      if (is_scalar($label) || $label instanceof \Stringable) {
        $out[$dkey] = ['label' => (string) $label, 'url' => $altered[$dkey]['url'] ?? NULL];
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
          return ['label' => "$type $key (deleted)", 'url' => NULL];
        }
        return ['label' => (string) $entity->label(), 'url' => $entity->toUrl()];

      case 'view':
        [$view_id, $display_id, $args] = explode(':', $key, 3) + [1 => '', 2 => ''];
        $view = $entities['view'][$view_id] ?? NULL;
        if (!$view) {
          return ['label' => "view $key (deleted)", 'url' => NULL];
        }
        $display = $view->get('display')[$display_id]['display_title'] ?? $display_id;
        $label = $view->label() . ': ' . $display;
        if ($args !== '') {
          $label .= ': ' . implode(', ', explode('/', $args));
        }
        return ['label' => $label, 'url' => NULL];

      case 'route':
        return ['label' => $key, 'url' => NULL];

      default:
        return ['label' => "$type:$key", 'url' => NULL];
    }
  }

  /**
   * Resolves a bundle key such as node:article, term:tags or view:blog.
   */
  protected function bundleLabel(string $type, string $key, array $entities): array {
    if (!in_array($type, ['node', 'term', 'view'], TRUE)) {
      return ['label' => "$type:$key", 'url' => NULL];
    }
    $kind = $type === 'view' ? 'view' : $type . '_bundle';
    $entity = $entities[$kind][$key] ?? NULL;
    if (!$entity) {
      return ['label' => "$type $key (deleted)", 'url' => NULL];
    }
    $prefix = match ($type) {
      'node' => (string) $this->t('Content'),
      'term' => (string) $this->t('Vocabulary'),
      default => (string) $this->t('View'),
    };
    return ['label' => $prefix . ': ' . $entity->label(), 'url' => NULL];
  }

  /**
   * Returns the page key of the configured front page, if it is an entity.
   */
  protected function frontKey(): ?string {
    $front = (string) $this->configFactory->get('system.site')->get('page.front');
    if (preg_match('#^/node/(\d+)$#', $front, $m)) {
      return 'node:' . $m[1];
    }
    if (preg_match('#^/taxonomy/term/(\d+)$#', $front, $m)) {
      return 'term:' . $m[1];
    }
    return NULL;
  }

}
