<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests Views data and the "View count" extra field.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class ViewsDataTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'cookieless_stats', 'node', 'user', 'system', 'field', 'text', 'filter', 'views',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('cookieless_stats', ['cookieless_stats_node']);
    $this->installConfig(['cookieless_stats', 'system', 'node', 'field', 'filter']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    // Counters: nid => [total, 7d].
    foreach ([1 => [3, 10], 2 => [9, 50], 3 => [1, 30]] as $nid => [$total, $week]) {
      Node::create(['nid' => $nid, 'type' => 'page', 'title' => "Node $nid"])->save();
      $this->container->get('database')->insert('cookieless_stats_node')
        ->fields([
          'nid' => $nid,
          'total_views' => $total,
          'views_7d' => $week,
          'views_30d' => $week,
          'visitors_30d' => 1,
          'last_viewed' => 1700000000 + $nid,
        ])
        ->execute();
    }
  }

  /**
   * Builds and executes a programmatic view on node_field_data.
   */
  protected function runView(array $sorts = [], array $filters = []): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('view');
    $view = $storage->create([
      'id' => 'cs_test',
      'label' => 'CS test',
      'base_table' => 'node_field_data',
      'base_field' => 'nid',
      'display' => [
        'default' => [
          'display_plugin' => 'default',
          'id' => 'default',
          'display_options' => [
            'access' => ['type' => 'none'],
            'cache' => ['type' => 'none'],
            'query' => ['type' => 'views_query'],
            'pager' => ['type' => 'none'],
            'style' => ['type' => 'default'],
            'row' => ['type' => 'fields'],
            'fields' => [
              'nid' => [
                'id' => 'nid',
                'table' => 'node_field_data',
                'field' => 'nid',
                'plugin_id' => 'field',
                'entity_type' => 'node',
                'entity_field' => 'nid',
              ],
            ],
            'sorts' => $sorts,
            'filters' => $filters,
          ],
        ],
      ],
    ]);
    $executable = Views::executableFactory()->get($view);
    $executable->execute('default');
    return array_map(fn($row) => (int) $row->_entity->id(), $executable->result);
  }

  /**
   * Sorting by views_7d DESC returns nodes in counter order.
   */
  public function testSort(): void {
    $result = $this->runView([
      'views_7d' => [
        'id' => 'views_7d',
        'table' => 'cookieless_stats_node',
        'field' => 'views_7d',
        'order' => 'DESC',
      ],
    ]);
    $this->assertSame([2, 3, 1], $result);
  }

  /**
   * Filtering on total_views > 5 returns only the matching node.
   */
  public function testFilter(): void {
    $result = $this->runView([], [
      'total_views' => [
        'id' => 'total_views',
        'table' => 'cookieless_stats_node',
        'field' => 'total_views',
        'operator' => '>',
        'value' => ['value' => '5'],
      ],
    ]);
    $this->assertSame([2], $result);
  }

  /**
   * The extra field renders "3 views" when enabled on the display.
   */
  public function testExtraField(): void {
    $node = Node::load(1);
    $builder = $this->container->get('entity_type.manager')->getViewBuilder('node');
    $build = $builder->build($builder->view($node, 'default'));
    $this->assertArrayNotHasKey('cookieless_stats_views', $build, 'Hidden by default.');

    EntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'page',
      'mode' => 'default',
      'status' => TRUE,
    ])->setComponent('cookieless_stats_views', ['weight' => 5])->save();
    $build = $builder->build($builder->view($node, 'default'));
    $this->assertArrayHasKey('cookieless_stats_views', $build);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('3 views', $html);
    $this->assertContains('cookieless_stats:node:1', $build['cookieless_stats_views']['#cache']['tags']);
  }

}
