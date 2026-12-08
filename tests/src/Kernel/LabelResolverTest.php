<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the labels of page keys that carry view arguments.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class LabelResolverTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'cookieless_stats', 'taxonomy', 'views', 'user', 'system', 'text', 'filter',
  ];

  /**
   * Tests that term arguments are named and other arguments shown as given.
   */
  public function testViewArguments(): void {
    $this->installEntitySchema('taxonomy_term');
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'Food']);
    $term->save();
    View::create([
      'id' => 'related',
      'label' => 'Related',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'display_options' => [
            'arguments' => [
              'tid' => ['id' => 'tid', 'table' => 'taxonomy_index', 'field' => 'tid'],
              'type' => ['id' => 'type', 'table' => 'node_field_data', 'field' => 'type'],
            ],
          ],
        ],
        'page_1' => [
          'id' => 'page_1',
          'display_plugin' => 'page',
          'display_title' => 'Page',
          'display_options' => [],
        ],
      ],
    ])->save();
    $labels = $this->container->get('cookieless_stats.labels');

    $id = $term->id();
    $this->assertSame('Related: Page: Food', $labels->label('page', "view:related:page_1:$id"));
    $this->assertSame('Related: Page: Food, article', $labels->label('page', "view:related:page_1:$id/article"));
    $this->assertSame('Related: Page: 999', $labels->label('page', 'view:related:page_1:999'));
    $this->assertSame('Related: Page', $labels->label('page', 'view:related:page_1'));
  }

}
