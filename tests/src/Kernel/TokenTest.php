<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\Core\Render\BubbleableMetadata;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the node view count tokens.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class TokenTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'user', 'system', 'field', 'text'];

  /**
   * Tests counts, the last viewed date and cache tags.
   */
  public function testTokens(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('cookieless_stats', ['cookieless_stats_node']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $viewed = Node::create(['type' => 'page', 'title' => 'Viewed']);
    $viewed->save();
    $unseen = Node::create(['type' => 'page', 'title' => 'Unseen']);
    $unseen->save();
    $this->container->get('database')->insert('cookieless_stats_node')->fields([
      'nid' => $viewed->id(),
      'total_views' => 42,
      'views_7d' => 7,
      'views_30d' => 30,
      'visitors_30d' => 12,
      'last_viewed' => 1765000000,
    ])->execute();
    $token = $this->container->get('token');
    $text = '[node:cookieless-views] [node:cookieless-views-7d] [node:cookieless-views-30d] [node:cookieless-visitors-30d] [node:cookieless-last-viewed:custom:Y-m-d]';

    $metadata = new BubbleableMetadata();
    $date = $this->container->get('date.formatter')->format(1765000000, 'custom', 'Y-m-d');
    $this->assertSame("42 7 30 12 $date", $token->replace($text, ['node' => $viewed], [], $metadata));
    $this->assertContains('cookieless_stats:node:' . $viewed->id(), $metadata->getCacheTags());

    $this->assertSame('0 0 0 0 ', $token->replace($text, ['node' => $unseen]));
    $this->assertSame('', $token->replace('[node:cookieless-last-viewed]', ['node' => $unseen]));
    $this->assertNotSame('', $token->replace('[node:cookieless-last-viewed]', ['node' => $viewed]));
  }

}
