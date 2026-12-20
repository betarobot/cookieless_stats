<?php

namespace Drupal\Tests\cookieless_stats\Functional;

use Drupal\cookieless_stats\Range;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\block\Traits\BlockCreationTrait;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the dashboard, the drill-down and the node Stats tab.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class DashboardTest extends BrowserTestBase {

  use BlockCreationTrait;
  use EntityReferenceFieldCreationTrait;

  /**
   * A desktop Chrome user agent.
   */
  const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'views', 'block', 'taxonomy'];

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
    $request = Request::create('http://example.com/_c/e', 'POST', [], [], [], [
      'HTTP_USER_AGENT' => self::UA,
      'REMOTE_ADDR' => $ip,
      'HTTP_ACCEPT_LANGUAGE' => 'en',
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
      $request = Request::create('http://example.com/_c/e', 'POST', [], [], [], [
        'HTTP_USER_AGENT' => self::UA,
        'REMOTE_ADDR' => $ip,
        'HTTP_ACCEPT_LANGUAGE' => 'en',
        'CONTENT_TYPE' => 'application/json',
      ], json_encode([
        'e' => 'd',
        'd' => 'http://example.com/files/App.zip',
        'p' => '/',
        'c' => $encoded,
        's' => $page->sign($encoded),
      ]));
      $this->assertTrue(\Drupal::service('cookieless_stats.tracker')->record($request));
    }
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats']));
    $this->drupalGet('/admin/reports/cookieless-stats');
    $this->assertSession()->pageTextContains('Downloads');
    $row = $this->assertSession()->elementExists('xpath', '//table[.//th[text()="File"]]//tr[td[1][a[text()="/files/app.zip"]]]');
    $cells = $row->findAll('css', 'td');
    $this->assertSame('3', trim($cells[1]->getText()));
    $this->assertSame('2', trim($cells[2]->getText()));
    $this->assertSession()->elementTextEquals('xpath', '//table[.//th[text()="File"]]//span[@class="cls-kind"]', 'ZIP');

    // Clicking the download opens its drill-down via the ?key= query param.
    $this->clickLink('/files/app.zip');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Stats: /files/app.zip');
    $this->assertSession()->pageTextContains('Local file download');
    $this->assertSession()->elementTextEquals('xpath', '//div[@class="cls-kpi"][div[@class="cls-kpi__label"][text()="Downloads"]]/div[@class="cls-kpi__value"]', '3');
    $this->assertSession()->pageTextNotContains('Landings and exits');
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
    // A view page without a title of its own is named by the view, and opens
    // its own stats.
    $this->assertSession()->elementExists('xpath', '//a[text()="Blog"][contains(@href, "/admin/reports/cookieless-stats/page/view")]');
    $this->assertSession()->linkByHrefExists('/blog-test');
    $this->assertSession()->pageTextContains('node ' . $gone->id() . ' (deleted)');
    // Each page row carries its kind: the content type, or which View.
    $this->assertSession()->elementTextEquals('xpath', '(//td[a[contains(text(), "Great")]]/span[@class="cls-kind"])[1]', 'Article');
    $this->assertSession()->elementTextEquals('xpath', '(//td[a[text()="Blog"]]/span[@class="cls-kind"])[1]', 'View: Blog');
    // Referrers, devices and browsers link to their drill-downs.
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Top referrers"]]//a[text()="Direct"][contains(@href, "/admin/reports/cookieless-stats/referrer/")]');
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Devices"]]//a[contains(@href, "/admin/reports/cookieless-stats/device/desktop")]');
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Browsers"]]//a[contains(@href, "/admin/reports/cookieless-stats/browser/Chrome")]');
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
      $this->assertSession()->elementExists('xpath', '//a[text()="Blog"][contains(@href, "/admin/reports/cookieless-stats/page/view")]');
    }
    $this->drupalGet('/admin/reports/cookieless-stats/bundle/view:blog', ['query' => ['range' => 'garbage']]);
    $this->assertSession()->statusCodeEquals(200);

    // The node tab shows the node's own pageview count and context bar.
    $this->drupalGet('/node/' . $node->id() . '/stats');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('xpath', '(//div[@class="cls-kpi"])[3]/div[@class="cls-kpi__value"]', '2');
    $this->assertSession()->pageTextContains('Content: Article');
    $this->assertSession()->pageTextContains('Paths');
    $this->assertSession()->linkExists('/node/1');
    $this->placeBlock('local_tasks_block');
    $this->drupalGet('/node/' . $node->id());
    $this->assertSession()->linkByHrefExists('/node/' . $node->id() . '/stats');

    // View detail page describes the display, links to the view bundle, and
    // lists the URL paths that reached it.
    $this->drupalGet('/admin/reports/cookieless-stats/page/view:blog:page_1');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('View: Blog');
    $this->assertSession()->pageTextContains('blog:page_1');
    $this->assertSession()->linkExists('← Overview');
    $this->assertSession()->linkExists('/blog-test');

    // Device and browser drill-downs load cleanly.
    $this->drupalGet('/admin/reports/cookieless-stats/device/desktop');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Stats: Desktop');
    $this->drupalGet('/admin/reports/cookieless-stats/browser/Chrome');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Stats: Chrome');
    $this->drupalGet('/admin/reports/cookieless-stats/referrer/(direct)');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Stats: Direct');
  }

  /**
   * System routes such as 404 break down into the URL paths that hit them.
   */
  public function testRoutePathBreakdown(): void {
    $this->hit(['t' => 'route', 'k' => 'system.404', 'b' => ''], '/missing-one');
    $this->hit(['t' => 'route', 'k' => 'system.404', 'b' => ''], '/missing-one', '203.0.113.6');
    $this->hit(['t' => 'route', 'k' => 'system.404', 'b' => ''], '/missing-two');
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats']));

    $this->drupalGet('/admin/reports/cookieless-stats');
    $this->assertSession()->elementTextEquals('xpath', '(//td[a[text()="Page not found"]]/span[@class="cls-kind"])[1]', 'System: 404');

    $this->drupalGet('/admin/reports/cookieless-stats/page/route:system.404');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Route: system.404');
    $this->assertSession()->pageTextContains('Paths');
    $this->assertSession()->linkExists('/missing-one');
    $this->assertSession()->linkExists('/missing-two');

    // Clicking a path opens its path drill-down.
    $this->clickLink('/missing-one');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Stats: /missing-one');
    $this->assertSession()->elementTextEquals('xpath', '(//div[@class="cls-kpi"])[3]/div[@class="cls-kpi__value"]', '2');
  }

  /**
   * Category and view pages break down into the items they list.
   */
  public function testListingBreakdown(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->createEntityReferenceField('node', 'article', 'field_tags', 'Tags', 'taxonomy_term', 'default', ['target_bundles' => ['tags']], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $news = Term::create(['vid' => 'tags', 'name' => 'News']);
    $news->save();
    $tagged = $this->drupalCreateNode(['type' => 'article', 'title' => 'Tagged Post', 'field_tags' => [$news->id()]]);
    $untagged = $this->drupalCreateNode(['type' => 'article', 'title' => 'Untagged Post']);
    $this->createView();

    $this->hit(['t' => 'term', 'k' => (string) $news->id(), 'b' => 'tags'], '/taxonomy/term/1');
    $this->hit(['t' => 'node', 'k' => (string) $tagged->id(), 'b' => 'article'], '/node/1');
    $this->hit(['t' => 'node', 'k' => (string) $untagged->id(), 'b' => 'article'], '/node/2');
    $this->hit(['t' => 'view', 'k' => 'blog:page_1', 'b' => 'blog'], '/blog-test');
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats', 'access content']));

    // The dashboard row opens the category's stats, keeping the range.
    $this->drupalGet('/admin/reports/cookieless-stats', ['query' => ['range' => '7d']]);
    $this->assertSession()->elementExists('xpath', '//a[text()="News"][contains(@href, "/admin/reports/cookieless-stats/page/term") and contains(@href, "range=7d")]');

    // A category lists the content tagged with it.
    $this->drupalGet('/admin/reports/cookieless-stats/page/term:' . $news->id());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Listed items');
    $this->assertSession()->linkExists('Tagged Post');
    $this->assertSession()->linkNotExists('Untagged Post');

    // A view page lists the results of the view.
    $this->drupalGet('/admin/reports/cookieless-stats/page/view:blog:page_1');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkExists('Tagged Post');
    $this->assertSession()->linkExists('Untagged Post');

    // A vocabulary lists its term pages and rolls up the tagged content.
    $other = Term::create(['vid' => 'tags', 'name' => 'Sports']);
    $other->save();
    $sport = $this->drupalCreateNode(['type' => 'article', 'title' => 'Sport Post', 'field_tags' => [$other->id()]]);
    $this->hit(['t' => 'term', 'k' => (string) $other->id(), 'b' => 'tags'], '/taxonomy/term/2');
    $this->hit(['t' => 'node', 'k' => (string) $sport->id(), 'b' => 'article'], '/node/3');
    $this->drupalGet('/admin/reports/cookieless-stats/bundle/term:tags');
    $this->assertSession()->statusCodeEquals(200);
    $terms = $this->assertSession()->elementExists('xpath', '//section[h2[text()="Top pages"]]');
    $this->assertNotNull($terms->findLink('News'));
    $this->assertNotNull($terms->findLink('Sports'));
    $rollup = $this->assertSession()->elementExists('xpath', '//section[h2[text()="Tagged content"]]');
    $this->assertNotNull($rollup->findLink('Tagged Post'));
    $this->assertNotNull($rollup->findLink('Sport Post'));
    $this->assertNull($rollup->findLink('Untagged Post'));

    // A node is not a listing.
    $this->drupalGet('/admin/reports/cookieless-stats/page/node:' . $tagged->id());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('Listed items');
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

  /**
   * Filtered bot requests show per page next to human views.
   */
  public function testFilteredColumnAndSection(): void {
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Crawled Post']);
    $quiet = $this->drupalCreateNode(['type' => 'article', 'title' => 'Bots Only']);
    $this->hit(['t' => 'node', 'k' => (string) $node->id(), 'b' => 'article'], '/node/1');
    $tz = (string) $this->config('system.date')->get('timezone.default') ?: 'UTC';
    $today = Range::dayOf(\Drupal::time()->getRequestTime(), $tz);
    $db = \Drupal::database();
    $rejected = [
      ['node:' . $node->id(), 'ua', 5],
      ['node:' . $quiet->id(), 'headers', 8],
      ['node:' . $node->id(), 'privacy', 40],
    ];
    foreach ($rejected as [$page, $reason, $count]) {
      $db->insert('cookieless_stats_rejected')
        ->fields(['day' => $today, 'page' => $page, 'reason' => $reason, 'count' => $count])
        ->execute();
    }

    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats', 'access content']));
    $this->drupalGet('/admin/reports/cookieless-stats');
    $top = '//section[h2[text()="Top pages"]]//table';
    $this->assertSession()->elementExists('xpath', $top . '//th[text()="Filtered"]');
    $row = $this->assertSession()->elementExists('xpath', $top . '//tr[td[1][contains(., "Crawled Post")]]');
    $this->assertSame('5', trim($row->findAll('css', 'td')[3]->getText()));

    $most = '//section[h2[text()="Most filtered pages"]]//table';
    $rows = $this->getSession()->getPage()->findAll('xpath', $most . '//tbody/tr');
    $this->assertCount(2, $rows);
    $this->assertStringContainsString('Bots Only', $rows[0]->getText());
    $cells = $rows[0]->findAll('css', 'td');
    $this->assertSame('8', trim($cells[1]->getText()));
    $this->assertSame('0', trim($cells[2]->getText()));
    $cells = $rows[1]->findAll('css', 'td');
    $this->assertSame('5', trim($cells[1]->getText()));
    $this->assertSame('1', trim($cells[2]->getText()));

    $this->drupalGet('/node/' . $node->id() . '/stats');
    $this->assertSession()->elementTextEquals('xpath', '//div[@class="cls-kpi"][div[@class="cls-kpi__label"][text()="Filtered"]]/div[@class="cls-kpi__value"]', '5');
    $this->assertSession()->pageTextContains('Filtered requests by reason');
    $this->assertSession()->pageTextContains('Bot user agent');
  }

}
