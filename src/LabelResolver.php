<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Turns aggregate dimension keys into plain-text labels and links.
 *
 * Entities are loaded in bulk, once per type, for a whole list of rows.
 */
class LabelResolver {

  use StringTranslationTrait;

  /**
   * Constructs a LabelResolver.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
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
      return $out;
    }

    // Group the ids of each kind so every kind is loaded with one query.
    $ids = [];
    $parsed = [];
    foreach ($dkeys as $dkey) {
      [$type, $key] = explode(':', $dkey, 2) + [1 => ''];
      $parsed[$dkey] = [$type, $key];
      if ($dim === 'bundle') {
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

    $front = $this->frontKey();
    foreach ($parsed as $dkey => [$type, $key]) {
      $out[$dkey] = $dim === 'bundle'
        ? $this->bundleLabel($type, $key, $entities)
        : $this->pageLabel($type, $key, $entities);
      if ($dim === 'page' && $dkey === $front) {
        $out[$dkey]['label'] .= ' ' . $this->t('(front)');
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
          $label .= ': ' . implode(', ', $this->argumentLabels($view, $display_id, explode('/', $args)));
        }
        return ['label' => $label, 'url' => NULL];

      default:
        return ['label' => $key, 'url' => NULL];
    }
  }

  /**
   * Names the arguments of a view page that refer to content or terms.
   *
   * @param \Drupal\Core\Entity\EntityInterface $view
   *   The view.
   * @param string $display_id
   *   The display.
   * @param string[] $args
   *   The argument values, in order.
   *
   * @return string[]
   *   The entity label of each argument, or the value itself when it is not
   *   the id of an existing node or term.
   */
  protected function argumentLabels(EntityInterface $view, string $display_id, array $args): array {
    $displays = $view->get('display');
    // A display without its own arguments uses those of the default display.
    $handlers = array_values($displays[$display_id]['display_options']['arguments']
      ?? $displays['default']['display_options']['arguments']
      ?? []);
    foreach ($args as $position => $arg) {
      $entity_type = $this->argumentEntityType($handlers[$position] ?? []);
      if ($entity_type && ctype_digit($arg) && $this->entityTypeManager->hasDefinition($entity_type)) {
        $entity = $this->entityTypeManager->getStorage($entity_type)->load($arg);
        $args[$position] = $entity ? (string) $entity->label() : $arg;
      }
    }
    return $args;
  }

  /**
   * Returns the entity type whose ids a view argument takes, if known.
   */
  protected function argumentEntityType(array $handler): ?string {
    $field = (string) ($handler['field'] ?? '');
    if ($field === 'nid') {
      return 'node';
    }
    if ($field === 'tid' || str_starts_with($field, 'term_node_tid')) {
      return 'taxonomy_term';
    }
    // An entity reference field, such as node__field_tags.field_tags_target_id.
    $table = explode('__', (string) ($handler['table'] ?? ''), 2);
    if (count($table) === 2 && str_ends_with($field, '_target_id') && $this->entityTypeManager->hasDefinition('field_storage_config')) {
      $storage = $this->entityTypeManager->getStorage('field_storage_config')->load($table[0] . '.' . $table[1]);
      $target = $storage?->getSetting('target_type');
      return in_array($target, ['node', 'taxonomy_term'], TRUE) ? $target : NULL;
    }
    return NULL;
  }

  /**
   * Resolves a bundle key such as node:article, term:tags or view:blog.
   */
  protected function bundleLabel(string $type, string $key, array $entities): array {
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
