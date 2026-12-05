<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the status report requirements.
 *
 * @group cookieless_stats
 */
#[RunTestsInSeparateProcesses]
class RequirementsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'user', 'system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'cookieless_stats']);
    $this->container->get('module_handler')->loadInclude('cookieless_stats', 'install');
  }

  /**
   * Turned-off JavaScript aggregation is reported.
   */
  public function testJsAggregationWarning(): void {
    $this->config('system.performance')->set('js.preprocess', FALSE)->save();
    $requirements = cookieless_stats_requirements('runtime');
    $this->assertArrayHasKey('cookieless_stats_js_aggregation', $requirements);
    $this->assertSame(self::warning(), $requirements['cookieless_stats_js_aggregation']['severity']);

    $this->config('system.performance')->set('js.preprocess', TRUE)->save();
    $this->assertArrayNotHasKey('cookieless_stats_js_aggregation', cookieless_stats_requirements('runtime'));
  }

  /**
   * Recent hits from private addresses are reported for a day.
   */
  public function testClientIpWarning(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->assertArrayNotHasKey('cookieless_stats_client_ip', cookieless_stats_requirements('runtime'));
    $this->container->get('state')->set('cookieless_stats.private_ip_seen', $now);
    $requirements = cookieless_stats_requirements('runtime');
    $this->assertArrayHasKey('cookieless_stats_client_ip', $requirements);
    $this->assertSame(self::warning(), $requirements['cookieless_stats_client_ip']['severity']);
    $this->container->get('state')->set('cookieless_stats.private_ip_seen', $now - 86401);
    $this->assertArrayNotHasKey('cookieless_stats_client_ip', cookieless_stats_requirements('runtime'));
  }

  /**
   * Returns the warning severity for the running core version.
   */
  protected static function warning(): mixed {
    return class_exists(RequirementSeverity::class)
      ? RequirementSeverity::Warning
      : REQUIREMENT_WARNING;
  }

}
