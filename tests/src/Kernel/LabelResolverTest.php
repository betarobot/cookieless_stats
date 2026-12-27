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
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'display_options' => [],
        ],
        'page_1' => [
          'id' => 'page_1',
          'display_plugin' => 'page',
          'display_title' => 'Page',
          'display_options' => [],
        ],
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
    $rows = $labels->annotate('page', [
      ['dkey' => 'forum:12'],
      ['dkey' => 'view:related:page_1:7/news'],
      ['dkey' => 'route:user.login'],
    ]);
    $this->assertSame(['General forum', 'Related to Food', 'Log in'], array_column($rows, 'label'));
    $this->assertSame('/user/login', $rows[2]['url']->toString());
    // A route is of the kind of the module its name starts with; a view names
    // itself; an unknown type has none.
    $this->assertSame(['', 'View: Related', 'User'], array_column($rows, 'kind'));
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
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'display_options' => ['title' => 'Latest stories'],
        ],
        'page_1' => [
          'id' => 'page_1',
          'display_plugin' => 'page',
          'display_title' => 'Page',
          'display_options' => ['path' => 'stories'],
        ],
        'page_3' => [
          'id' => 'page_3',
          'display_plugin' => 'page',
          'display_title' => 'Archive',
          'display_options' => ['path' => 'stories/archive'],
        ],
        'page_2' => [
          'id' => 'page_2',
          'display_plugin' => 'page',
          'display_title' => 'By tag',
          'display_options' => [
            'path' => 'stories/%',
            'title' => 'Stories in {{ arguments.tid }}',
            'defaults' => ['title' => FALSE],
          ],
        ],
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
    $this->assertSame(['View: Stories', 'View: Stories', 'View: Stories', 'System: 404', ''], array_column($rows, 'kind'));
    // Error pages and missing routes are not linked.
    $this->assertNull($rows[3]['url']);
    $this->assertNull($rows[4]['url']);

    // A view served as the front page is named for it, while keeping the view
    // name in its kind so the site owner knows which view serves it.
    $this->config('system.site')->set('page.front', '/stories')->save();
    $rows = $labels->annotate('page', [['dkey' => 'view:stories:page_1']]);
    $this->assertSame('Front page', $rows[0]['label']);
    $this->assertSame('View: Stories', $rows[0]['kind']);
    $this->assertSame('/', $rows[0]['url']->toString());

    // describe() gives parent bundle and display/route details.
    $view_info = $labels->describe('page', 'view:stories:page_2:7');
    $this->assertSame('view:stories', $view_info['bundle']);
    $this->assertStringContainsString('stories:page_2', $view_info['detail']);
    $this->assertStringContainsString('7', $view_info['detail']);
    $route_info = $labels->describe('page', 'route:system.404');
    $this->assertSame('System: 404', $route_info['kind']);
    $this->assertSame('Route: system.404', $route_info['detail']);
    $this->assertSame('route:system', $route_info['bundle']);

    // Bundle labels cover views, modules, system and custom types.
    $bundles = $labels->annotate('bundle', [
      ['dkey' => 'view:stories'],
      ['dkey' => 'route:user'],
      ['dkey' => 'route:system'],
      ['dkey' => 'forum:general'],
    ]);
    $this->assertSame(['Stories', 'User', 'System', 'forum:general'], array_column($bundles, 'label'));
    $this->assertSame(['View', 'Module', 'System', ''], array_column($bundles, 'kind'));

    // Paths carry their resolved page title as subtitle and page kind as badge.
    $paths = $labels->annotate('path', [
      ['dkey' => '/stories'],
      ['dkey' => '/missing'],
      ['dkey' => '(other)'],
    ], ['/stories' => 'view:stories:page_1', '/missing' => 'route:system.404']);
    $this->assertSame(['/stories', '/missing', 'Other URLs'], array_column($paths, 'label'));
    $this->assertSame(['Front page', 'Page not found', ''], array_column($paths, 'subtitle'));
    $this->assertSame(['View: Stories', 'System: 404', 'Capped'], array_column($paths, 'kind'));

    // Non-page dimensions get readable labels, kinds and URLs.
    $refs = $labels->annotate('referrer', [['dkey' => '(direct)'], ['dkey' => '(other)'], ['dkey' => 'example.org']]);
    $this->assertSame(['Direct', 'Other referrers', 'example.org'], array_column($refs, 'label'));
    $this->assertSame(['No referrer', 'Capped', ''], array_column($refs, 'kind'));

    $downloads = $labels->annotate('download', [
      ['dkey' => '/files/app.zip'],
      ['dkey' => 'dl.example.org/app.dmg'],
      ['dkey' => '(other)'],
    ]);
    $this->assertSame(['ZIP', 'External · DMG', 'Capped'], array_column($downloads, 'kind'));
    $this->assertSame('/files/app.zip', $downloads[0]['url']->toString());
    $this->assertNull($downloads[1]['url']);

    $devices = $labels->annotate('device', [['dkey' => 'desktop'], ['dkey' => 'mobile']]);
    $this->assertSame(['Desktop', 'Mobile'], array_column($devices, 'label'));
    $this->assertSame(['Device', 'Device'], array_column($devices, 'kind'));
  }

}
