<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the module's schema and default configuration.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class InstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'user', 'system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('cookieless_stats', [
      'cookieless_stats_hit',
      'cookieless_stats_visit',
      'cookieless_stats_download',
      'cookieless_stats_daily',
      'cookieless_stats_node',
      'cookieless_stats_rejected',
    ]);
    $this->installConfig(['cookieless_stats']);
  }

  /**
   * Tables, primary key and default config exist.
   */
  public function testSchemaAndConfig(): void {
    $schema = $this->container->get('database')->schema();
    foreach (['hit', 'visit', 'download', 'daily', 'node'] as $name) {
      $this->assertTrue($schema->tableExists('cookieless_stats_' . $name), $name);
    }
    $this->assertTrue($schema->fieldExists('cookieless_stats_visit', 'last_ref'));

    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
    $specs = cookieless_stats_schema();
    $this->assertSame(['day', 'host', 'dim', 'dkey'], $specs['cookieless_stats_daily']['primary key']);
    $this->assertSame(['nid'], $specs['cookieless_stats_node']['primary key']);
    $this->assertSame(['dim', 'day'], $specs['cookieless_stats_daily']['indexes']['dim_day']);
    $this->assertSame(['host', 'dim', 'day'], $specs['cookieless_stats_daily']['indexes']['host_dim_day']);
    $this->assertTrue($schema->indexExists('cookieless_stats_daily', 'dim_day'));
    $this->assertTrue($schema->indexExists('cookieless_stats_daily', 'host_dim_day'));

    $config = $this->config('cookieless_stats.settings');
    $this->assertSame(2, $config->get('raw_retention_days'));
    $this->assertSame(['administrator'], $config->get('excluded_roles'));
    $this->assertNotEmpty($config->get('bot_patterns'));
    $this->assertContains('zip', $config->get('download_extensions'));
  }

  /**
   * The status report warns about a recent error only.
   */
  public function testRequirementsWarnOnRecentError(): void {
    $this->installConfig(['system']);
    $time = $this->container->get('datetime.time')->getRequestTime();
    $this->assertSame(['cookieless_stats_filtered'], array_keys($this->requirements()));

    $state = $this->container->get('state');
    $state->set('cookieless_stats.last_error', [
      'time' => $time - 100,
      'class' => 'RuntimeException',
      'message' => 'boom',
    ]);
    $requirements = $this->requirements();
    $this->assertArrayHasKey('cookieless_stats_error', $requirements);
    $description = (string) $requirements['cookieless_stats_error']['description'];
    $this->assertStringContainsString('RuntimeException', $description);
    $this->assertStringContainsString('boom', $description);

    $state->set('cookieless_stats.last_error', [
      'time' => $time - 90000,
      'class' => 'RuntimeException',
      'message' => 'old',
    ]);
    $this->assertSame(['cookieless_stats_filtered'], array_keys($this->requirements()));
  }

  /**
   * Returns the module's status report entries, collected through the hook.
   */
  protected function requirements(): array {
    return $this->container->get('module_handler')->invoke('cookieless_stats', 'runtime_requirements') ?? [];
  }

  /**
   * Hooks run from the attribute classes only.
   */
  public function testNoLegacyHooks(): void {
    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
    $this->assertFalse(function_exists('cookieless_stats_requirements'));
    $this->assertFalse(function_exists('cookieless_stats_cron'));
  }

  /**
   * Update 10003 creates the rejection table once.
   */
  public function testUpdate10003(): void {
    $schema = $this->container->get('database')->schema();
    $this->assertTrue($schema->tableExists('cookieless_stats_rejected'));
    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
    $this->assertSame(['day', 'host', 'page', 'reason'], cookieless_stats_schema()['cookieless_stats_rejected']['primary key']);
    cookieless_stats_update_10003();
    $schema->dropTable('cookieless_stats_rejected');
    cookieless_stats_update_10003();
    $this->assertTrue($schema->tableExists('cookieless_stats_rejected'));
  }

  /**
   * Update 10004 appends only the missing new bot tokens.
   */
  public function testUpdateAppendsMissingPatternsOnly(): void {
    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
    $config = $this->config('cookieless_stats.settings');
    $config->set('bot_patterns', ['bot', 'MyCustomAgent', 'GoogleOther'])->save();
    cookieless_stats_update_10004();
    $patterns = $this->config('cookieless_stats.settings')->get('bot_patterns');
    $this->assertSame(['bot', 'MyCustomAgent', 'GoogleOther'], array_slice($patterns, 0, 3));
    $this->assertNotContains('googleother', $patterns);
    foreach (_cookieless_stats_bot_patterns_10004() as $token) {
      $this->assertCount(1, array_filter($patterns, fn($p) => strcasecmp($p, $token) === 0), $token);
    }
    cookieless_stats_update_10004();
    $this->assertSame($patterns, $this->config('cookieless_stats.settings')->get('bot_patterns'));
  }

  /**
   * The install default holds every token the update adds.
   */
  public function testDefaultHoldsUpdateTokens(): void {
    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
    $defaults = $this->config('cookieless_stats.settings')->get('bot_patterns');
    foreach (_cookieless_stats_bot_patterns_10004() as $token) {
      $this->assertContains($token, $defaults);
    }
  }

  /**
   * Update 10005 adds the engagement gate switched off.
   */
  public function testUpdate10005(): void {
    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
    $this->assertFalse($this->config('cookieless_stats.settings')->get('require_engagement'));
    $this->config('cookieless_stats.settings')->clear('require_engagement')->save();
    cookieless_stats_update_10005();
    $this->assertFalse($this->config('cookieless_stats.settings')->get('require_engagement'));
    $this->config('cookieless_stats.settings')->set('require_engagement', TRUE)->save();
    cookieless_stats_update_10005();
    $this->assertTrue($this->config('cookieless_stats.settings')->get('require_engagement'));
  }

  /**
   * Update 10007 maps the privacy checkbox to the three-way setting.
   */
  public function testUpdate10007(): void {
    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
    $storage = $this->container->get('config.storage');
    foreach ([[TRUE, 'reduce'], [FALSE, 'ignore'], [NULL, 'reduce']] as [$old, $new]) {
      // Write the old shape to storage directly: it no longer has a schema.
      $data = $storage->read('cookieless_stats.settings');
      unset($data['privacy_signals']);
      if ($old !== NULL) {
        $data['honor_gpc_dnt'] = $old;
      }
      $storage->write('cookieless_stats.settings', $data);
      $this->container->get('config.factory')->reset('cookieless_stats.settings');
      cookieless_stats_update_10007();
      $config = $this->config('cookieless_stats.settings');
      $this->assertSame($new, $config->get('privacy_signals'), var_export($old, TRUE));
      $this->assertNull($config->get('honor_gpc_dnt'));
    }
    $this->config('cookieless_stats.settings')->set('privacy_signals', 'exclude')->save();
    cookieless_stats_update_10007();
    $this->assertSame('exclude', $this->config('cookieless_stats.settings')->get('privacy_signals'));
  }

  /**
   * Update 10008 adds the host column idempotently across all stats tables.
   */
  public function testUpdate10008(): void {
    $schema = $this->container->get('database')->schema();
    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
    // Idempotent when already installed with the new schema.
    cookieless_stats_update_10008();
    $tables = [
      'cookieless_stats_hit',
      'cookieless_stats_visit',
      'cookieless_stats_download',
      'cookieless_stats_rejected',
      'cookieless_stats_daily',
    ];
    foreach ($tables as $table) {
      $this->assertTrue($schema->fieldExists($table, 'host'), $table);
    }
    $this->assertTrue($schema->indexExists('cookieless_stats_daily', 'host_dim_day'));
  }

}
