<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests labels of keys core does not resolve, and the labels alter hook.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class LabelResolverTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'cookieless_stats', 'cookieless_stats_test', 'views', 'user', 'system',
  ];

  /**
   * Tests view arguments, unknown types and labels from other modules.
   */
  public function testLabels(): void {
    View::create([
      'id' => 'related',
      'label' => 'Related',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => ['id' => 'default', 'display_plugin' => 'default', 'display_title' => 'Default', 'display_options' => []],
        'page_1' => ['id' => 'page_1', 'display_plugin' => 'page', 'display_title' => 'Page', 'display_options' => []],
      ],
    ])->save();
    $labels = $this->container->get('cookieless_stats.labels');

    // Arguments stored by a custom module are shown as given.
    $this->assertSame('Related: Page', $labels->label('page', 'view:related:page_1'));
    $this->assertSame('Related: Page: 7, news', $labels->label('page', 'view:related:page_1:7/news'));
    // Types and bundles core does not know keep their key.
    $this->assertSame('forum:12', $labels->label('page', 'forum:12'));
    $this->assertSame('forum:general', $labels->label('bundle', 'forum:general'));

    $this->container->get('state')->set('cookieless_stats_test.labels', [
      'forum:12' => 'General forum',
      'view:related:page_1:7/news' => 'Related to Food',
    ]);
    $rows = $labels->annotate('page', [['dkey' => 'forum:12'], ['dkey' => 'view:related:page_1:7/news'], ['dkey' => 'route:user.login']]);
    $this->assertSame(['General forum', 'Related to Food', 'user.login'], array_column($rows, 'label'));
  }

}
