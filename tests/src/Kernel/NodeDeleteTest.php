<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that deleting a node removes its counter row.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class NodeDeleteTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'user', 'system', 'field', 'text'];

  /**
   * Tests the counter row is deleted with the node.
   */
  public function testCounterDeleted(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('cookieless_stats', ['cookieless_stats_node']);
    $this->installSchema('node', ['node_access']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $keep = Node::create(['type' => 'page', 'title' => 'Keep']);
    $keep->save();
    $gone = Node::create(['type' => 'page', 'title' => 'Gone']);
    $gone->save();
    $db = $this->container->get('database');
    foreach ([$keep, $gone] as $node) {
      $db->insert('cookieless_stats_node')->fields(['nid' => $node->id(), 'total_views' => 3])->execute();
    }

    $gone->delete();

    $nids = $db->select('cookieless_stats_node', 'n')->fields('n', ['nid'])->execute()->fetchCol();
    $this->assertEquals([$keep->id()], $nids);
  }

}
