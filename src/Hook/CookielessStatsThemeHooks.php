<?php

declare(strict_types=1);

namespace Drupal\cookieless_stats\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Theme hook implementations for Cookieless Stats.
 */
class CookielessStatsThemeHooks {

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'cookieless_stats_dashboard' => [
        'variables' => [
          'context' => [],
          'picker' => [],
          'kpis' => [],
          'kpi_help' => '',
          'empty' => FALSE,
          'sections' => [],
        ],
      ],
      'cookieless_stats_line' => [
        'variables' => [
          'title' => '',
          'aria_label' => '',
          'view_box' => '0 0 640 220',
          'plot_left' => 40,
          'plot_right' => 624,
          'label_y' => 214,
          'ticks' => [],
          'x_labels' => [],
          'series' => [],
          'table' => [],
        ],
      ],
      'cookieless_stats_hbar' => [
        'variables' => [
          'title' => '',
          'aria_label' => '',
          'svg_role' => 'img',
          'view_box' => '0 0 640 32',
          'bars' => [],
          'table' => [],
        ],
      ],
      'cookieless_stats_heatmap' => [
        'variables' => [
          'title' => '',
          'aria_label' => '',
          'view_box' => '0 0 640 142',
          'cells' => [],
          'day_labels' => [],
          'hour_labels' => [],
          'table' => [],
        ],
      ],
    ];
  }

}
