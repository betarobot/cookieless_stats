<?php

namespace Drupal\cookieless_stats_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\State\StateInterface;

/**
 * Implements the Cookieless Stats hooks from values set in state.
 */
class CookielessStatsTestHooks {

  /**
   * Constructs a CookielessStatsTestHooks.
   */
  public function __construct(protected StateInterface $state) {}

  /**
   * Implements hook_cookieless_stats_page_context_alter().
   */
  #[Hook('cookieless_stats_page_context_alter')]
  public function pageContextAlter(array &$context, RouteMatchInterface $route_match): void {
    $override = $this->state->get('cookieless_stats_test.context');
    if (is_array($override)) {
      $context = $override + $context;
    }
  }

  /**
   * Implements hook_cookieless_stats_labels_alter().
   */
  #[Hook('cookieless_stats_labels_alter')]
  public function labelsAlter(array &$labels, string $dim): void {
    foreach ($this->state->get('cookieless_stats_test.labels', []) as $dkey => $label) {
      if (isset($labels[$dkey])) {
        $labels[$dkey]['label'] = $label;
      }
    }
  }

}
