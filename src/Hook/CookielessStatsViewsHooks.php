<?php

declare(strict_types=1);

namespace Drupal\cookieless_stats\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Views hook implementations for Cookieless Stats.
 */
class CookielessStatsViewsHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_views_data().
   */
  #[Hook('views_data')]
  public function viewsData(): array {
    $data = [];
    $data['cookieless_stats_node']['table']['group'] = $this->t('Cookieless stats');
    $data['cookieless_stats_node']['table']['join']['node_field_data'] = [
      'left_field' => 'nid',
      'field' => 'nid',
    ];

    $numeric = [
      'total_views' => [$this->t('Total views'), $this->t('Total number of views of the node.')],
      'views_7d' => [$this->t('Views (7 days)'), $this->t('Number of views in the last 7 days.')],
      'views_30d' => [$this->t('Views (30 days)'), $this->t('Number of views in the last 30 days.')],
      'visitors_30d' => [
        $this->t('Visitors (30 days)'),
        $this->t('Estimated daily-unique visitors summed over the last 30 days.'),
      ],
    ];
    foreach ($numeric as $column => [$title, $help]) {
      $data['cookieless_stats_node'][$column] = [
        'title' => $title,
        'help' => $help,
        'field' => ['id' => 'numeric'],
        'sort' => ['id' => 'standard'],
        'filter' => ['id' => 'numeric'],
        'argument' => ['id' => 'numeric'],
      ];
    }

    $data['cookieless_stats_node']['last_viewed'] = [
      'title' => $this->t('Last viewed'),
      'help' => $this->t('Time of the most recent view of the node.'),
      'field' => ['id' => 'date'],
      'sort' => ['id' => 'date'],
      'filter' => ['id' => 'date'],
    ];

    return $data;
  }

}
