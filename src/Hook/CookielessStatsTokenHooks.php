<?php

declare(strict_types=1);

namespace Drupal\cookieless_stats\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Utility\Token;
use Drupal\node\NodeInterface;

/**
 * Node tokens with view counts, in place of the Statistics module's.
 */
class CookielessStatsTokenHooks {

  use StringTranslationTrait;

  /**
   * Count tokens and the column each reads.
   */
  public const COUNTS = [
    'cookieless-views' => 'total_views',
    'cookieless-views-7d' => 'views_7d',
    'cookieless-views-30d' => 'views_30d',
    'cookieless-visitors-30d' => 'visitors_30d',
  ];

  public function __construct(
    protected readonly Connection $database,
    protected readonly Token $token,
  ) {}

  /**
   * Implements hook_token_info().
   */
  #[Hook('token_info')]
  public function tokenInfo(): array {
    $node = [
      'cookieless-views' => [
        'name' => $this->t('Views'),
        'description' => $this->t('Total views counted by Cookieless Stats.'),
      ],
      'cookieless-views-7d' => [
        'name' => $this->t('Views (7 days)'),
        'description' => $this->t('Views in the last 7 days, recomputed on cron.'),
      ],
      'cookieless-views-30d' => [
        'name' => $this->t('Views (30 days)'),
        'description' => $this->t('Views in the last 30 days, recomputed on cron.'),
      ],
      'cookieless-visitors-30d' => [
        'name' => $this->t('Visitors (30 days)'),
        'description' => $this->t('Approximate visitors in the last 30 days, recomputed on cron.'),
      ],
      'cookieless-last-viewed' => [
        'name' => $this->t('Last viewed'),
        'description' => $this->t('The date the node was last viewed.'),
        'type' => 'date',
      ],
    ];
    return ['tokens' => ['node' => $node]];
  }

  /**
   * Implements hook_tokens().
   */
  #[Hook('tokens')]
  public function tokens(string $type, array $tokens, array $data, array $options, BubbleableMetadata $bubbleable_metadata): array {
    $node = $data['node'] ?? NULL;
    if ($type !== 'node' || !$node instanceof NodeInterface || $node->isNew()) {
      return [];
    }
    $last_viewed = $this->token->findWithPrefix($tokens, 'cookieless-last-viewed');
    $wanted = array_intersect_key($tokens, self::COUNTS + ['cookieless-last-viewed' => TRUE]);
    if (!$wanted && !$last_viewed) {
      return [];
    }

    // Cron clears this tag once it has recomputed the counts.
    $bubbleable_metadata->addCacheTags(['cookieless_stats:node:' . $node->id()]);
    $row = $this->database
      ->select('cookieless_stats_node', 'n')
      ->fields('n', ['total_views', 'views_7d', 'views_30d', 'visitors_30d', 'last_viewed'])
      ->condition('nid', $node->id())
      ->execute()
      ->fetchAssoc() ?: [];

    $timestamp = (int) ($row['last_viewed'] ?? 0);

    $replacements = [];
    foreach ($wanted as $name => $original) {
      if ($name === 'cookieless-last-viewed') {
        // A node never viewed has no date.
        $replacements[$original] = $timestamp ? $this->token->replace('[date:medium]', ['date' => $timestamp], $options, $bubbleable_metadata) : '';
      }
      else {
        $replacements[$original] = (string) (int) ($row[self::COUNTS[$name]] ?? 0);
      }
    }
    if ($last_viewed) {
      $replacements += $timestamp
        ? $this->token->generate('date', $last_viewed, ['date' => $timestamp], $options, $bubbleable_metadata)
        : array_fill_keys(array_values($last_viewed), '');
    }
    return $replacements;
  }

}
