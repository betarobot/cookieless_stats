<?php

declare(strict_types=1);

namespace Drupal\cookieless_stats\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\cookieless_stats\PageAttachments;
use Drupal\cookieless_stats\Rollup;
use Drupal\cookieless_stats\SaltManager;
use Drupal\node\NodeInterface;

/**
 * General hook implementations for Cookieless Stats.
 */
class CookielessStatsHooks {

  use StringTranslationTrait;

  public function __construct(
    protected readonly Connection $database,
    protected readonly EntityTypeBundleInfoInterface $bundleInfo,
    protected readonly PageAttachments $pageAttachments,
    protected readonly SaltManager $salt,
    protected readonly Rollup $rollup,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.cookieless_stats') {
      return NULL;
    }
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Cookieless Stats gives an approximate picture of site traffic without cookies, client-side storage, stored IP addresses or external services. It records page views, approximate daily visitors and visits, landing and exit pages, referrer hosts, and device and browser classes. Requests from bots, headless browsers and clients without normal browser headers are filtered out and counted separately.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Viewing reports') . '</dt>';
    $output .= '<dd>' . $this->t('Users with the "View cookieless stats" permission can open the <a href=":dashboard">dashboard</a>, drill into a page, bundle or view, and see a Stats tab on each node.', [':dashboard' => Url::fromRoute('cookieless_stats.dashboard')->toString()]) . '</dd>';
    $output .= '<dt>' . $this->t('Configuring tracking') . '</dt>';
    $output .= '<dd>' . $this->t('Excluded roles and paths, bot patterns, retention and other options are on the <a href=":settings">settings page</a>, which also summarises what is stored.', [':settings' => Url::fromRoute('cookieless_stats.settings')->toString()]) . '</dd>';
    $output .= '<dt>' . $this->t('Popular content lists') . '</dt>';
    $output .= '<dd>' . $this->t('In Views, node fields, sorts and filters from the "Cookieless stats" group provide total views, 7 and 30 day views and visitors.') . '</dd>';
    $output .= '</dl>';
    return $output;
  }

  /**
   * Implements hook_page_attachments().
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $this->pageAttachments->attach($attachments);
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->salt->rotateIfNeeded();
    $this->rollup->run();
    $this->rollup->refreshNodeCounters();
    $this->rollup->prune();
  }

  /**
   * Implements hook_entity_extra_field_info().
   */
  #[Hook('entity_extra_field_info')]
  public function entityExtraFieldInfo(): array {
    $extra = [];
    foreach (array_keys($this->bundleInfo->getBundleInfo('node')) as $bundle) {
      $extra['node'][$bundle]['display']['cookieless_stats_views'] = [
        'label' => $this->t('View count'),
        'description' => $this->t('Number of views counted by Cookieless Stats.'),
        'weight' => 100,
        'visible' => FALSE,
      ];
    }
    return $extra;
  }

  /**
   * Implements hook_ENTITY_TYPE_view() for node entities.
   */
  #[Hook('node_view')]
  public function nodeView(array &$build, NodeInterface $node, EntityViewDisplayInterface $display, string $view_mode): void {
    if (!$display->getComponent('cookieless_stats_views') || $node->isNew()) {
      return;
    }
    $count = (int) $this->database
      ->select('cookieless_stats_node', 'n')
      ->fields('n', ['total_views'])
      ->condition('nid', $node->id())
      ->execute()
      ->fetchField();
    $build['cookieless_stats_views'] = [
      '#markup' => $this->formatPlural($count, '1 view', '@count views'),
      '#prefix' => '<div class="cookieless-stats-views">',
      '#suffix' => '</div>',
      '#cache' => ['tags' => ['cookieless_stats:node:' . $node->id()]],
    ];
  }

  /**
   * Implements hook_ENTITY_TYPE_predelete() for node entities.
   */
  #[Hook('node_predelete')]
  public function nodePredelete(NodeInterface $node): void {
    $this->database
      ->delete('cookieless_stats_node')
      ->condition('nid', $node->id())
      ->execute();
  }

}
