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
    $this->container->get('router.builder')->rebuild();
    $labels = $this->container->get('cookieless_stats.labels');

    // Arguments stored by a custom module are shown as given.
    // A view without a title is named by its label.
    $this->assertSame('Related', $labels->label('page', 'view:related:page_1'));
    $this->assertSame('Related: 7, news', $labels->label('page', 'view:related:page_1:7/news'));
    // Types and bundles core does not know keep their key.
    $this->assertSame('forum:12', $labels->label('page', 'forum:12'));
    $this->assertSame('forum:general', $labels->label('bundle', 'forum:general'));

    $this->container->get('state')->set('cookieless_stats_test.labels', [
      'forum:12' => 'General forum',
      'view:related:page_1:7/news' => 'Related to Food',
    ]);
    $rows = $labels->annotate('page', [['dkey' => 'forum:12'], ['dkey' => 'view:related:page_1:7/news'], ['dkey' => 'route:user.login']]);
    $this->assertSame(['General forum', 'Related to Food', 'Log in'], array_column($rows, 'label'));
    $this->assertSame('/user/login', $rows[2]['url']->toString());
    // A route is of the kind of the module its name starts with; an unknown
    // type has none.
    $this->assertSame(['', 'View', 'User'], array_column($rows, 'kind'));
  }

  /**
   * Tests titles and links of view pages, routes and the front page.
   */
  public function testTitlesAndLinks(): void {
    View::create([
      'id' => 'stories',
      'label' => 'Stories',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => ['id' => 'default', 'display_plugin' => 'default', 'display_title' => 'Default', 'display_options' => ['title' => 'Latest stories']],
        'page_1' => ['id' => 'page_1', 'display_plugin' => 'page', 'display_title' => 'Page', 'display_options' => ['path' => 'stories']],
        'page_3' => ['id' => 'page_3', 'display_plugin' => 'page', 'display_title' => 'Archive', 'display_options' => ['path' => 'stories/archive']],
        'page_2' => ['id' => 'page_2', 'display_plugin' => 'page', 'display_title' => 'By tag', 'display_options' => ['path' => 'stories/%', 'title' => 'Stories in {{ arguments.tid }}', 'defaults' => ['title' => FALSE]]],
      ],
    ])->save();
    $this->container->get('router.builder')->rebuild();
    $labels = $this->container->get('cookieless_stats.labels');

    $rows = $labels->annotate('page', [
      ['dkey' => 'view:stories:page_1'],
      ['dkey' => 'view:stories:page_2:7'],
      ['dkey' => 'view:stories:page_3'],
      ['dkey' => 'route:system.404'],
      ['dkey' => 'route:gone.route'],
    ]);
    // The display title is used, named by its display when an earlier page
    // display has the same title. One with placeholders gives way to the view
    // label, followed by the stored arguments.
    $this->assertSame(['Latest stories', 'Stories: 7', 'Latest stories: Archive', 'Page not found', 'gone.route'], array_column($rows, 'label'));
    $this->assertSame('/stories', $rows[0]['url']->toString());
    $this->assertSame('/stories/7', $rows[1]['url']->toString());
    $this->assertSame('/stories/archive', $rows[2]['url']->toString());
    $this->assertSame(['View', 'View', 'View', 'System', ''], array_column($rows, 'kind'));
    // Error pages and missing routes are not linked.
    $this->assertNull($rows[3]['url']);
    $this->assertNull($rows[4]['url']);

    // A view served as the front page is named for it.
    $this->config('system.site')->set('page.front', '/stories')->save();
    $rows = $labels->annotate('page', [['dkey' => 'view:stories:page_1']]);
    $this->assertSame('Front page', $rows[0]['label']);
    $this->assertSame('View', $rows[0]['kind']);
    $this->assertSame('/', $rows[0]['url']->toString());
  }

}
