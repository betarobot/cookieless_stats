<?php

namespace Drupal\Tests\cookieless_stats\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings form and the purge confirm form.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class SettingsFormTest extends BrowserTestBase {

  const SETTINGS = '/admin/config/system/cookieless-stats';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'page_cache'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Non-admins cannot reach either form.
   */
  public function testAccessDenied(): void {
    $this->drupalLogin($this->drupalCreateUser(['view cookieless stats']));
    $this->drupalGet(self::SETTINGS);
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet(self::SETTINGS . '/purge');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Out-of-range values are rejected.
   */
  public function testValidation(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer cookieless stats']));
    $this->drupalGet(self::SETTINGS);
    $this->submitForm(['raw_retention_days' => 0], 'Save configuration');
    $this->assertSession()->pageTextNotContains('The configuration options have been saved.');
    $this->assertSession()->elementExists('css', '.messages--error, [role="alert"]');
    $this->assertSame(2, $this->config('cookieless_stats.settings')->get('raw_retention_days'));
  }

  /**
   * Download extensions must be letters and digits.
   */
  public function testDownloadExtensionValidation(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer cookieless stats']));
    $this->drupalGet(self::SETTINGS);
    $this->submitForm(['download_extensions' => 'dmg tar.gz'], 'Save configuration');
    $this->assertSession()->pageTextContains('"tar.gz" is not a file extension.');
    $this->assertContains('zip', $this->config('cookieless_stats.settings')->get('download_extensions'));
    $this->assertNotContains('dmg', $this->config('cookieless_stats.settings')->get('download_extensions'));
  }

  /**
   * The daily totals retention must be 0 or longer than the raw retention.
   */
  public function testRetentionOrdering(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer cookieless stats']));
    foreach ([3, 5] as $aggregate) {
      $this->drupalGet(self::SETTINGS);
      $this->submitForm(['raw_retention_days' => 5, 'aggregate_retention_days' => $aggregate], 'Save configuration');
      $this->assertSession()->pageTextContains('Daily totals retention must be 0 or longer than the raw data retention.');
      $this->assertSame(0, $this->config('cookieless_stats.settings')->get('aggregate_retention_days'));
    }
    foreach ([0, 6] as $aggregate) {
      $this->drupalGet(self::SETTINGS);
      $this->submitForm(['raw_retention_days' => 5, 'aggregate_retention_days' => $aggregate], 'Save configuration');
      $this->assertSession()->pageTextContains('The configuration options have been saved.');
      $this->assertSame($aggregate, $this->config('cookieless_stats.settings')->get('aggregate_retention_days'));
    }
  }

  /**
   * Valid values are saved and normalized.
   */
  public function testSave(): void {
    $this->drupalCreateRole(['access content'], 'editor', 'Editor');
    $this->drupalCreateRole(['access content'], 'administrator', 'Administrator');
    $this->config('cookieless_stats.settings')->set('excluded_roles', ['administrator'])->save();
    $this->drupalLogin($this->drupalCreateUser(['administer cookieless stats']));
    $this->drupalGet(self::SETTINGS);
    $this->assertSession()->pageTextContains('What is stored');
    $this->assertSession()->linkExists('Purge all data');
    $this->submitForm([
      'excluded_roles[editor]' => TRUE,
      'excluded_roles[administrator]' => FALSE,
      'excluded_paths' => "/foo/*\n/bar",
      'privacy_signals' => 'exclude',
      'bot_patterns' => " Bot \n\n  crawl\n",
      'download_extensions' => ' .DMG, zip  pdf zip',
      'visit_timeout' => 45,
      'raw_retention_days' => 7,
      'aggregate_retention_days' => 365,
      'flood_limit' => 50,
      'flood_window' => 300,
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $config = $this->config('cookieless_stats.settings');
    $this->assertSame(['editor'], $config->get('excluded_roles'));
    $this->assertSame("/foo/*\n/bar", $config->get('excluded_paths'));
    $this->assertSame('exclude', $config->get('privacy_signals'));
    $this->assertSame(['Bot', 'crawl'], $config->get('bot_patterns'));
    $this->assertSame(['dmg', 'zip', 'pdf'], $config->get('download_extensions'));
    $this->assertSame(45, $config->get('visit_timeout'));
    $this->assertSame(7, $config->get('raw_retention_days'));
    $this->assertSame(365, $config->get('aggregate_retention_days'));
    $this->assertSame(50, $config->get('flood_limit'));
    $this->assertSame(300, $config->get('flood_window'));
  }

  /**
   * The endpoint path must be a safe, unused path.
   */
  public function testEndpointPathValidation(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer cookieless stats']));
    foreach (['cs', '/has space', '/node/add', '/admin/x', '/x/', '/Upper'] as $bad) {
      $this->drupalGet(self::SETTINGS);
      $this->submitForm(['endpoint_path' => $bad], 'Save configuration');
      $this->assertSession()->pageTextNotContains('The configuration options have been saved.');
      $this->assertSame('/_c/e', $this->config('cookieless_stats.settings')->get('endpoint_path'), $bad);
    }
    $this->drupalGet(self::SETTINGS);
    $this->submitForm(['endpoint_path' => '/_px'], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSame('/_px', $this->config('cookieless_stats.settings')->get('endpoint_path'));
  }

  /**
   * A changed endpoint reaches newly rendered pages and accepts hits.
   */
  public function testEndpointChangeUpdatesPageSettings(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    $node = $this->drupalCreateNode(['type' => 'page', 'title' => 'Hello']);
    // Warm the page cache with the old endpoint.
    $this->drupalGet($node->toUrl());
    $this->drupalLogin($this->drupalCreateUser(['administer cookieless stats']));
    $this->drupalGet(self::SETTINGS);
    $this->submitForm(['endpoint_path' => '/_px'], 'Save configuration');
    $this->drupalLogout();
    $this->drupalGet($node->toUrl());
    $settings = $this->getDrupalSettings()['cookielessStats'];
    $this->assertStringEndsWith('/_px', $settings['endpoint']);
    $response = $this->getHttpClient()->post($this->buildUrl('/_px'), [
      'body' => json_encode([
        'p' => $node->toUrl()->toString(),
        'r' => '',
        'c' => $settings['ctx'],
        's' => $settings['sig'],
      ]),
      'headers' => ['Content-Type' => 'application/json', 'Accept-Language' => 'en'],
      'http_errors' => FALSE,
    ]);
    $this->assertSame(204, $response->getStatusCode());
    $this->assertSame(1, (int) \Drupal::database()->select('cookieless_stats_hit')->countQuery()->execute()->fetchField());
  }

  /**
   * Purging empties the tables and deletes state.
   */
  public function testPurge(): void {
    $db = \Drupal::database();
    $db->insert('cookieless_stats_hit')->fields(['ts' => 1, 'day' => 20261115])->execute();
    $db->insert('cookieless_stats_visit')->fields(['day' => 20261115])->execute();
    $db->insert('cookieless_stats_download')->fields(['day' => 20261115, 'file' => '/a.dmg'])->execute();
    $db->insert('cookieless_stats_rejected')
      ->fields([
        'day' => 20261115,
        'page' => 'route:x',
        'reason' => 'ua',
        'count' => 1,
      ])
      ->execute();
    $db->insert('cookieless_stats_daily')->fields(['day' => 20261115, 'dim' => 'page', 'dkey' => 'x'])->execute();
    $db->insert('cookieless_stats_node')->fields(['nid' => 5])->execute();
    \Drupal::service('cookieless_stats.salt')->current();
    \Drupal::state()->set('cookieless_stats.last_error', 'boom');

    $this->drupalLogin($this->drupalCreateUser(['administer cookieless stats']));
    $this->drupalGet(self::SETTINGS . '/purge');
    $this->assertSession()->pageTextContains('Purge all statistics data?');
    $this->submitForm([], 'Purge all data');

    $this->assertSession()->addressEquals(self::SETTINGS);
    $this->assertSession()->pageTextContains('All statistics data has been purged.');
    foreach (['hit', 'visit', 'download', 'rejected', 'daily', 'node'] as $table) {
      $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM {cookieless_stats_$table}")->fetchField(), $table);
    }
    $this->assertNull(\Drupal::state()->get('cookieless_stats.salt'));
    $this->assertNull(\Drupal::state()->get('cookieless_stats.last_error'));
  }

  /**
   * The engagement gate is off by default and reaches page settings.
   */
  public function testRequireEngagement(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    $node = $this->drupalCreateNode(['type' => 'page', 'title' => 'Hello']);
    $this->drupalGet($node->toUrl());
    $this->assertFalse($this->getDrupalSettings()['cookielessStats']['eng']);

    $this->drupalLogin($this->drupalCreateUser(['administer cookieless stats']));
    $this->drupalGet(self::SETTINGS);
    $this->assertSession()->checkboxNotChecked('require_engagement');
    $this->submitForm(['require_engagement' => TRUE], 'Save configuration');
    $this->assertTrue($this->config('cookieless_stats.settings')->get('require_engagement'));
    $this->drupalLogout();
    $this->drupalGet($node->toUrl());
    $this->assertTrue($this->getDrupalSettings()['cookielessStats']['eng']);
  }

}
