<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\cookieless_stats\PageContext;
use Drupal\cookieless_stats\Range;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Routing\RouteMatch;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests a term page served by core's taxonomy_term view, up to the reports.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class TermPageTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'cookieless_stats', 'node', 'taxonomy', 'views', 'user', 'system', 'field', 'text', 'filter',
  ];

  /**
   * The term id reaches Top pages and Landing pages with the term as label.
   */
  public function testTermPageReports(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('cookieless_stats', [
      'cookieless_stats_hit', 'cookieless_stats_visit', 'cookieless_stats_download',
      'cookieless_stats_node', 'cookieless_stats_rejected', 'cookieless_stats_daily',
    ]);
    $this->installConfig(['cookieless_stats', 'system']);
    // Term names show only to users who may view the term.
    $this->setUpCurrentUser([], ['access content']);
    $this->config('system.date')->set('timezone.default', 'UTC')->save();
    $file = $this->root . '/core/modules/taxonomy/config/optional/views.view.taxonomy_term.yml';
    View::create(Yaml::decode(file_get_contents($file)))->save();
    $this->container->get('router.builder')->rebuild();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'Food']);
    $term->save();
    $id = $term->id();

    $request = Request::create("/taxonomy/term/$id");
    $request->attributes->add($this->container->get('router.no_access_checks')->matchRequest($request));
    $route_match = RouteMatch::createFromRequest($request);
    $this->assertSame('taxonomy_term', $route_match->getRouteObject()->getDefault('view_id'));
    $page = new PageContext($route_match, $this->container->get('path.matcher'), $this->container->get('private_key'), $this->container->get('module_handler'));
    $ctx = $page->build();
    $this->assertSame(['t' => 'term', 'k' => (string) $id, 'b' => 'tags'], array_slice($ctx, 0, 3));

    $json = $page->encode($ctx);
    $beacon = Request::create('http://example.com/_c/e', 'POST', [], [], [], [
      'HTTP_USER_AGENT' => TrackerTest::UA,
      'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9',
      'HTTP_SEC_FETCH_SITE' => 'same-origin',
      'REMOTE_ADDR' => '203.0.113.5',
    ], json_encode(['p' => "/taxonomy/term/$id", 'r' => '', 'c' => $json, 's' => $page->sign($json)]));
    $this->assertTrue($this->container->get('cookieless_stats.tracker')->record($beacon));

    $report = $this->container->get('cookieless_stats.report');
    $today = Range::dayOf($this->container->get('datetime.time')->getRequestTime(), 'UTC');
    $range = new Range($today, $today);
    $labels = $this->container->get('cookieless_stats.labels');
    foreach (['top' => $report->top($range, 'page'), 'landings' => $report->landings($range)] as $name => $rows) {
      $this->assertSame(["term:$id"], array_column($rows, 'dkey'), $name);
      $this->assertSame('Food', $labels->annotate('page', $rows)[0]['label'], $name);
    }
  }

}
