<?php

namespace Drupal\Tests\cookieless_stats\Functional;

use Drupal\cookieless_stats\Range;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\block\Traits\BlockCreationTrait;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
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
  protected function hit(array $ctx, string $path, string $ip = '203.0.113.5', string $host = 'example.com'): void {
    $page = \Drupal::service('cookieless_stats.page_context');
    $encoded = $page->encode($ctx + ['f' => 0]);
    $request = Request::create('http://' . $host . '/_c/e', 'POST', [], [], [], [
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
    // Default 30d preset is marked active with aria-current.
    $this->assertSession()->elementExists('css', '.cls-picker a.is-active[aria-current="true"][href*="range=30d"]');
    // The title is escaped in the URL subtitle, never rendered as markup.
    $this->assertSession()->responseContains('My &lt;b&gt;Great&lt;/b&gt; Post');
    $this->assertSession()->responseNotContains('<b>Great</b>');
    // Overview is URL-first: Top URLs lists paths with Visits column, opening
    // per-URL stats, with the resolved page title as subtitle and kind badge.
    $top = '//section[h2[text()="Top URLs"]]//table';
    $this->assertSession()->elementExists('xpath', $top . '//th[text()="URL"]');
    $this->assertSession()->elementExists('xpath', $top . '//th[text()="Visits"]');
    $this->assertSession()->elementExists('xpath', $top . '//a[text()="/blog-test"][contains(@href, "/admin/reports/cookieless-stats/path")]');
    $this->assertSession()->linkByHrefExists('/blog-test');
    $this->assertSession()->pageTextContains('node ' . $gone->id() . ' (deleted)');
    // Each URL row carries its kind: the content type, or which View.
    $this->assertSession()->elementTextEquals('xpath', '(//td[a[text()="/node/1"]]/span[@class="cls-kind"])[1]', 'Article');
    $this->assertSession()->elementTextEquals('xpath', '(//td[a[text()="/blog-test"]]/span[@class="cls-kind"])[1]', 'View: Blog');
    // Referrers, devices and browsers link to their drill-downs.
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Top referrers"]]//a[text()="Direct"][contains(@href, "/admin/reports/cookieless-stats/referrer/")]');
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Devices"]]//a[contains(@href, "/admin/reports/cookieless-stats/device/desktop")]');
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Browsers"]]//a[contains(@href, "/admin/reports/cookieless-stats/browser/Chrome")]');
    $this->assertSession()->pageTextContains('Visitors');
    $this->assertSame(1, substr_count($this->getSession()->getPage()->getText(), 'visitor-days'));
    $this->assertSession()->elementsCount('css', '.cls-legend li', 2);
    $this->assertSession()->elementExists('css', 'td.cls-bar-cell span.cls-inline-bar[aria-hidden="true"]');
    // Every table has a name and every column a header; bars have a text value.
    $this->assertSession()->elementNotExists('xpath', '//div[@class="cls-dashboard"]//table[not(@aria-label)]');
    $this->assertSession()->elementNotExists('xpath', '//div[@class="cls-dashboard"]//th[not(normalize-space())]');
    $this->assertSession()->elementExists('xpath', '//table[@aria-label="Top URLs"]//td[contains(@class, "cls-bar-cell")]/span[@class="visually-hidden" and text()="100%"]');
    // Unified Breakdown table shows content types and views with category
    // badges, Visits column, and inline bars.
    $breakdown = '//section[h2[text()="Breakdown"]]//table';
    $this->assertSession()->elementExists('xpath', $breakdown . '//th[text()="Visits"]');
    $this->assertSession()->elementExists('xpath', $breakdown . '//td[a[text()="Article"]]/span[@class="cls-kind" and text()="Content type"]');
    $this->assertSession()->elementExists('xpath', $breakdown . '//td[a[text()="Blog"]]/span[@class="cls-kind" and text()="View"]');
    $this->assertSession()->elementExists('xpath', $breakdown . '//td[contains(@class, "cls-bar-cell")]');

    // Drill-down on the view bundle, with the dkey colon plain and encoded.
    foreach (['/admin/reports/cookieless-stats/bundle/view:blog', '/admin/reports/cookieless-stats/bundle/view%3Ablog'] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->pageTextContains('Top URLs');
      $this->assertSession()->linkExists('/blog-test');
      $this->assertSession()->elementExists('xpath', '//a[text()="Blog"][contains(@href, "/admin/reports/cookieless-stats/page/view")]');
    }
    $this->drupalGet('/admin/reports/cookieless-stats/bundle/view:blog', ['query' => ['range' => 'garbage']]);
    $this->assertSession()->statusCodeEquals(200);

    // The node tab shows the node's own pageview count and context bar.
    $this->drupalGet('/node/' . $node->id() . '/stats');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('xpath', '(//div[@class="cls-kpi"])[3]/div[@class="cls-kpi__value"]', '2');
    $this->assertSession()->linkExists('Article');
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

    // URL detail page links to the resolved page and its parent breakdown.
    $this->drupalGet('/admin/reports/cookieless-stats/path', ['query' => ['key' => '/blog-test']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Stats: /blog-test');
    $this->assertSession()->pageTextContains('View: Blog');
    $this->assertSession()->linkExists('Blog');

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
    $this->assertSession()->elementTextEquals('xpath', '(//td[a[text()="/missing-one"]]/span[@class="cls-kind"])[1]', 'System: 404');
    // System appears in the unified Breakdown and drills down to its URLs.
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Breakdown"]]//a[text()="System"][contains(@href, "/admin/reports/cookieless-stats/bundle/route")]');
    $this->drupalGet('/admin/reports/cookieless-stats/bundle/route:system');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Top URLs');
    $this->assertSession()->linkExists('/missing-one');
    $this->assertSession()->linkExists('/missing-two');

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

    // The dashboard URL row opens the URL's stats, keeping the range, and
    // lists the items the category shows.
    $this->drupalGet('/admin/reports/cookieless-stats', ['query' => ['range' => '7d']]);
    $this->assertSession()->elementExists('xpath', '//a[text()="/taxonomy/term/1"][contains(@href, "/admin/reports/cookieless-stats/path") and contains(@href, "range=7d")]');
    $this->drupalGet('/admin/reports/cookieless-stats/path', ['query' => ['key' => '/taxonomy/term/1']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Listed items');
    $this->assertSession()->linkExists('Tagged Post');
    $this->assertSession()->linkNotExists('Untagged Post');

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

  /**
   * Custom extension signals appear in Top URLs and Breakdown with drill-down.
   */
  public function testCustomExtensionSignals(): void {
    $this->hit(['t' => 'forum', 'k' => '12', 'b' => 'forums'], '/forum/12');
    $this->hit(['t' => 'forum', 'k' => '12', 'b' => 'forums'], '/forum/12', '203.0.113.6');
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats']));

    $this->drupalGet('/admin/reports/cookieless-stats');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Top URLs"]]//a[text()="/forum/12"]');
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Breakdown"]]//a[text()="forum:forums"][contains(@href, "/admin/reports/cookieless-stats/bundle/forum")]');

    $this->drupalGet('/admin/reports/cookieless-stats/bundle/forum:forums');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Top URLs');
    $this->assertSession()->linkExists('/forum/12');
    $this->assertSession()->linkExists('forum:12');
  }

  /**
   * Multi-domain sites show a domain switcher, Domains card, and filter stats.
   */
  public function testMultiDomainDashboard(): void {
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $it = $this->drupalCreateNode(['type' => 'article', 'title' => 'Italian Sofa']);
    $us = $this->drupalCreateNode(['type' => 'article', 'title' => 'US Table']);
    $this->hit(['t' => 'node', 'k' => (string) $it->id(), 'b' => 'article'], '/sofas', '203.0.113.5', 'example.it');
    $this->hit(['t' => 'node', 'k' => (string) $it->id(), 'b' => 'article'], '/sofas', '203.0.113.6', 'example.it');
    $this->hit(['t' => 'node', 'k' => (string) $us->id(), 'b' => 'article'], '/tables', '203.0.113.7', 'example.com');

    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats', 'access content']));
    $this->drupalGet('/admin/reports/cookieless-stats');
    $this->assertSession()->statusCodeEquals(200);
    // Domain switcher and Domains card appear on multi-domain sites.
    $this->assertSession()->elementExists('css', 'ul.cls-domains');
    $this->assertSession()->linkExists('All domains');
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Domains"]]//a[text()="example.it"]');
    $this->assertSession()->elementExists('xpath', '//section[h2[text()="Domains"]]//a[text()="example.com"]');
    $this->assertSession()->elementTextEquals('xpath', '(//div[@class="cls-kpi"])[3]/div[@class="cls-kpi__value"]', '3');

    // Filtering to example.it isolates KPIs, Top URLs, and drill-down links.
    $this->drupalGet('/admin/reports/cookieless-stats', ['query' => ['domain' => 'example.it']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('xpath', '(//div[@class="cls-kpi"])[3]/div[@class="cls-kpi__value"]', '2');
    $this->assertSession()->linkExists('/sofas');
    $this->assertSession()->linkNotExists('/tables');
    $this->assertSession()->elementExists('xpath', '//a[text()="/sofas"][contains(@href, "domain=example.it")]');
    $this->assertSession()->elementNotExists('xpath', '//section[h2[text()="Domains"]]');
  }

  /**
   * Keyboard users can skip sections, and swapped dates are explained.
   */
  public function testSkipLinksAndSwappedDates(): void {
    $this->hit(['t' => 'route', 'k' => 'contact.site_page', 'b' => 'contact'], '/contact');
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats']));
    $overview = '/admin/reports/cookieless-stats';
    $early = date('Y-m-d', strtotime('-10 days'));
    $late = date('Y-m-d', strtotime('+2 days'));
    $this->drupalGet($overview, ['query' => ['from' => $early, 'to' => $late]]);
    $this->assertSession()->elementNotExists('css', '.cls-note');

    // Each section but the last links to the next one, which takes focus.
    $sections = $this->getSession()->getPage()->findAll('css', '.cls-section');
    $this->assertGreaterThan(5, count($sections));
    foreach ($sections as $i => $section) {
      $skip = $section->find('css', 'a.cls-skip.visually-hidden.focusable');
      $next = $sections[$i + 1] ?? NULL;
      if ($next === NULL) {
        $this->assertNull($skip);
        continue;
      }
      $heading = $next->find('css', 'h2[tabindex="-1"]');
      $this->assertSame('#' . $heading->getAttribute('id'), $skip->getAttribute('href'));
      $this->assertSame('Skip to ' . $heading->getText(), $skip->getText());
    }

    $this->drupalGet($overview, ['query' => ['from' => $late, 'to' => $early]]);
    $this->assertSession()->elementTextContains('css', '.cls-note[role="status"]', 'The start date was after the end date, so the two were swapped.');
    $this->assertSession()->fieldValueEquals('from', $early);
    $this->assertSession()->fieldValueEquals('to', $late);
    // Links carry the corrected dates, so the note does not follow the user.
    $this->assertSession()->responseContains('from=' . $early);
    $this->assertSession()->responseNotContains('from=' . $late);
  }

  /**
   * Titles show only to users who may view the content; numbers do not change.
   */
  public function testTitlesRespectAccess(): void {
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'News']);
    $term->save();
    $public = $this->drupalCreateNode(['type' => 'article', 'title' => 'Public Post']);
    $secret = $this->drupalCreateNode(['type' => 'article', 'title' => 'Secret Post', 'status' => 0]);
    $gone = $this->drupalCreateNode(['type' => 'article', 'title' => 'Doomed']);
    foreach ([$public, $secret, $gone] as $node) {
      $this->hit(['t' => 'node', 'k' => (string) $node->id(), 'b' => 'article'], '/node/' . $node->id());
    }
    $this->hit(['t' => 'term', 'k' => (string) $term->id(), 'b' => 'tags'], '/taxonomy/term/' . $term->id());
    $gone->delete();
    $overview = '/admin/reports/cookieless-stats';
    $secret_key = 'node:' . $secret->id();
    $secret_path = '/node/' . $secret->id();
    $pageviews = '(//div[@class="cls-kpi"])[3]/div[@class="cls-kpi__value"]';

    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats', 'access content']));
    $this->drupalGet($overview);
    $this->assertSession()->pageTextContains('Public Post');
    $this->assertSession()->pageTextNotContains('Secret Post');
    $this->assertSession()->elementTextEquals('xpath', '(//td[a[text()="' . $secret_path . '"]]/span[@class="cls-sub"])[1]', $secret_key);
    $this->assertSession()->pageTextContains('node ' . $gone->id() . ' (deleted)');
    $this->assertSession()->elementTextEquals('xpath', $pageviews, '4');

    $this->drupalGet($overview . '/bundle/node:article');
    $this->assertSession()->linkExists($secret_key);
    $this->assertSession()->linkByHrefNotExistsExact($secret_path);
    $this->assertSession()->pageTextNotContains('Secret Post');

    $this->drupalGet($overview . '/page/' . $secret_key);
    $this->assertSession()->pageTextContains('Stats: ' . $secret_key);
    $this->assertSession()->pageTextNotContains('Secret Post');

    // The context bar of a URL links to the hidden page by its key.
    $this->drupalGet($overview . '/path', ['query' => ['key' => $secret_path]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('xpath', '//a[@class="cls-context__link"][1]', $secret_key);
    $this->assertSession()->pageTextNotContains('Secret Post');

    $this->drupalGet($secret_path . '/stats');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('/node/' . $public->id() . '/stats');
    $this->assertSession()->statusCodeEquals(200);

    // A hidden node stays hidden when it is the front page.
    $this->config('system.site')->set('page.front', $secret_path)->save();
    $this->drupalGet($overview);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('Secret Post');

    // Whoever may view the unpublished node sees its title.
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats', 'access content', 'bypass node access']));
    $this->drupalGet($overview);
    $this->assertSession()->pageTextContains('Secret Post');
    $this->drupalGet($secret_path . '/stats');
    $this->assertSession()->statusCodeEquals(200);

    // Without access to published content, only keys are left.
    // Installing Node grants the permission to every logged-in user.
    Role::load(RoleInterface::AUTHENTICATED_ID)->revokePermission('access content')->save();
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats']));
    $this->drupalGet($overview);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('term:' . $term->id());
    foreach (['Public Post', 'Secret Post', 'News'] as $title) {
      $this->assertSession()->pageTextNotContains($title);
    }
    $this->assertSession()->elementTextEquals('xpath', $pageviews, '4');
  }

  /**
   * The report permission carries Drupal's security warning.
   */
  public function testPermissionIsRestricted(): void {
    $permissions = \Drupal::service('user.permissions')->getPermissions();
    $this->assertTrue($permissions['view cookieless stats']['restrict access'] ?? FALSE);
  }

}
