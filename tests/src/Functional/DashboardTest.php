<?php

namespace Drupal\Tests\cookieless_stats\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\block\Traits\BlockCreationTrait;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the dashboard, the drill-down and the node Stats tab.
 *
 * @group cookieless_stats
 */
#[RunTestsInSeparateProcesses]
class DashboardTest extends BrowserTestBase {

  use BlockCreationTrait;

  /**
   * A desktop Chrome user agent.
   */
  const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'views', 'block'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Records a hit through the tracker service, as the beacon would.
   */
  protected function hit(array $ctx, string $path, string $ip = '203.0.113.5'): void {
    $page = \Drupal::service('cookieless_stats.page_context');
    $encoded = $page->encode($ctx + ['f' => 0]);
    $request = Request::create('http://example.com/cookieless-stats/hit', 'POST', [], [], [], [
      'HTTP_USER_AGENT' => self::UA,
      'REMOTE_ADDR' => $ip,
      'CONTENT_TYPE' => 'application/json',
    ], json_encode(['p' => $path, 'r' => '', 'c' => $encoded, 's' => $page->sign($encoded)]));
    $this->assertTrue(\Drupal::service('cookieless_stats.tracker')->record($request));
  }

  /**
   * Creates a minimal page view.
   */
  protected function createView(): void {
    View::create([
      'id' => 'blog',
      'label' => 'Blog',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'position' => 0,
          'display_title' => 'Default',
          'display_options' => [
            'access' => ['type' => 'none'],
            'pager' => ['type' => 'some', 'options' => ['items_per_page' => 5]],
            'style' => ['type' => 'default'],
            'row' => ['type' => 'entity:node'],
          ],
        ],
        'page_1' => [
          'id' => 'page_1',
          'display_plugin' => 'page',
          'position' => 1,
          'display_title' => 'Blog page',
          'display_options' => ['path' => 'blog-test'],
        ],
      ],
    ])->save();
    \Drupal::service('router.builder')->rebuild();
  }

  /**
   * Returns the three report paths for a node.
   */
  protected function paths(string|int $nid): array {
    return [
      '/admin/reports/cookieless-stats',
      '/admin/reports/cookieless-stats/bundle/node:page',
      '/node/' . $nid . '/stats',
    ];
  }

  /**
   * Users without the permission get 403 everywhere.
   */
  public function testAccessDenied(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    $node = $this->drupalCreateNode(['type' => 'page']);
    $this->drupalLogin($this->drupalCreateUser(['access content']));
    foreach ($this->paths($node->id()) as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }
  }

  /**
   * An empty database renders empty states on every page.
   */
  public function testEmptyState(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    $node = $this->drupalCreateNode(['type' => 'page']);
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats', 'access content']));
    foreach ($this->paths($node->id()) as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->pageTextContains('No data');
      $this->assertSession()->elementTextContains('css', '.cls-kpi__value', '0');
    }
    $this->drupalGet('/admin/reports/cookieless-stats/nonsense/x');
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Downloads are listed per file on the overview.
   */
  public function testDownloads(): void {
    $page = \Drupal::service('cookieless_stats.page_context');
    $encoded = $page->encode(['t' => 'route', 'k' => 'x', 'b' => '', 'f' => 1]);
    foreach (['203.0.113.5', '203.0.113.6', '203.0.113.6'] as $ip) {
      $request = Request::create('http://example.com/cookieless-stats/hit', 'POST', [], [], [], [
        'HTTP_USER_AGENT' => self::UA,
        'REMOTE_ADDR' => $ip,
        'CONTENT_TYPE' => 'application/json',
      ], json_encode(['e' => 'd', 'd' => 'http://example.com/files/App.dmg', 'p' => '/', 'c' => $encoded, 's' => $page->sign($encoded)]));
      $this->assertTrue(\Drupal::service('cookieless_stats.tracker')->record($request));
    }
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats']));
    $this->drupalGet('/admin/reports/cookieless-stats');
    $this->assertSession()->pageTextContains('Downloads');
    $row = $this->assertSession()->elementExists('xpath', '//table[.//th[text()="File"]]//tr[td[1][text()="/files/app.dmg"]]');
    $cells = $row->findAll('css', 'td');
    $this->assertSame('3', trim($cells[1]->getText()));
    $this->assertSame('2', trim($cells[2]->getText()));
  }

  /**
   * Recorded hits show with resolved labels, in drill-downs and on the tab.
   */
  public function testLabelsAndDrillDown(): void {
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'My <b>Great</b> Post']);
    $gone = $this->drupalCreateNode(['type' => 'article', 'title' => 'Doomed']);
    $this->createView();

    $this->hit(['t' => 'node', 'k' => (string) $node->id(), 'b' => 'article'], '/node/1');
    $this->hit(['t' => 'node', 'k' => (string) $node->id(), 'b' => 'article'], '/node/1', '203.0.113.6');
    $this->hit(['t' => 'node', 'k' => (string) $gone->id(), 'b' => 'article'], '/node/2');
    $this->hit(['t' => 'view', 'k' => 'blog:page_1', 'b' => 'blog'], '/blog-test');
    $gone->delete();

    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats', 'access content']));
    $this->drupalGet('/blog-test');
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalGet('/admin/reports/cookieless-stats');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('No data');
    // The title is escaped, never rendered as markup.
    $this->assertSession()->responseContains('My &lt;b&gt;Great&lt;/b&gt; Post');
    $this->assertSession()->responseNotContains('<b>Great</b>');
    $this->assertSession()->pageTextContains('Blog: Blog page');
    $this->assertSession()->pageTextContains('node ' . $gone->id() . ' (deleted)');
    $this->assertSession()->pageTextContains('Visitors');
    $this->assertSame(1, substr_count($this->getSession()->getPage()->getText(), 'visitor-days'));
    $this->assertSession()->elementsCount('css', '.cls-legend li', 2);
    $this->assertSession()->elementExists('css', 'td.cls-bar-cell span.cls-inline-bar[aria-hidden="true"]');
    $this->assertSession()->linkExists('Content: Article');
    $this->assertSession()->linkExists('View: Blog');

    // Drill-down on the view bundle, with the dkey colon plain and encoded.
    foreach (['/admin/reports/cookieless-stats/bundle/view:blog', '/admin/reports/cookieless-stats/bundle/view%3Ablog'] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->pageTextContains('Blog: Blog page');
    }
    $this->drupalGet('/admin/reports/cookieless-stats/bundle/view:blog', ['query' => ['range' => 'garbage']]);
    $this->assertSession()->statusCodeEquals(200);

    // The node tab shows the node's own pageview count.
    $this->drupalGet('/node/' . $node->id() . '/stats');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('xpath', '(//div[@class="cls-kpi"])[3]/div[@class="cls-kpi__value"]', '2');
    $this->placeBlock('local_tasks_block');
    $this->drupalGet('/node/' . $node->id());
    $this->assertSession()->linkByHrefExists('/node/' . $node->id() . '/stats');
  }

  /**
   * Node bundle drill-downs list the bundle's own pages only.
   */
  public function testNodeBundleDrillDown(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $this->drupalCreateContentType(['type' => 'page']);
    $one = $this->drupalCreateNode(['type' => 'article', 'title' => 'First Article']);
    $two = $this->drupalCreateNode(['type' => 'article', 'title' => 'Second Article']);
    $other = $this->drupalCreateNode(['type' => 'page', 'title' => 'Plain Page']);
    $this->hit(['t' => 'node', 'k' => (string) $one->id(), 'b' => 'article'], '/node/1');
    $this->hit(['t' => 'node', 'k' => (string) $two->id(), 'b' => 'article'], '/node/2');
    $this->hit(['t' => 'node', 'k' => (string) $other->id(), 'b' => 'page'], '/node/3');
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats', 'access content']));
    $this->drupalGet('/admin/reports/cookieless-stats/bundle/node:article');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('First Article');
    $this->assertSession()->pageTextContains('Second Article');
    $this->assertSession()->pageTextNotContains('Plain Page');
  }

  /**
   * An invalid range falls back to 30 days.
   */
  public function testInvalidRange(): void {
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats']));
    $this->drupalGet('/admin/reports/cookieless-stats', ['query' => ['range' => 'garbage']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet('/admin/reports/cookieless-stats', ['query' => ['from' => 'x', 'to' => '2026-01-01']]);
    $this->assertSession()->statusCodeEquals(200);
  }

}
