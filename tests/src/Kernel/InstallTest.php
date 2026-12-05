<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the module's schema and default configuration.
 *
 * @group cookieless_stats
 */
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
    $this->assertSame(['day', 'dim', 'dkey'], $specs['cookieless_stats_daily']['primary key']);
    $this->assertSame(['nid'], $specs['cookieless_stats_node']['primary key']);
    $this->assertSame(['dim', 'day'], $specs['cookieless_stats_daily']['indexes']['dim_day']);
    $this->assertTrue($schema->indexExists('cookieless_stats_daily', 'dim_day'));

    $config = $this->config('cookieless_stats.settings');
    $this->assertSame(2, $config->get('raw_retention_days'));
    $this->assertSame(['administrator'], $config->get('excluded_roles'));
    $this->assertNotEmpty($config->get('bot_patterns'));
    $this->assertContains('dmg', $config->get('download_extensions'));
  }

  /**
   * The status report warns about a recent error only.
   */
  public function testRequirementsWarnOnRecentError(): void {
    $this->installConfig(['system']);
    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
    $time = $this->container->get('datetime.time')->getRequestTime();
    $this->assertSame([], cookieless_stats_requirements('runtime'));

    $state = $this->container->get('state');
    $state->set('cookieless_stats.last_error', [
      'time' => $time - 100,
      'class' => 'RuntimeException',
      'message' => 'boom',
    ]);
    $requirements = cookieless_stats_requirements('runtime');
    $this->assertArrayHasKey('cookieless_stats_error', $requirements);
    $description = (string) $requirements['cookieless_stats_error']['description'];
    $this->assertStringContainsString('RuntimeException', $description);
    $this->assertStringContainsString('boom', $description);
    $this->assertSame([], cookieless_stats_requirements('install'));

    $state->set('cookieless_stats.last_error', [
      'time' => $time - 90000,
      'class' => 'RuntimeException',
      'message' => 'old',
    ]);
    $this->assertSame([], cookieless_stats_requirements('runtime'));
  }

}
