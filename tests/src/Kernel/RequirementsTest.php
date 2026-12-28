<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\cookieless_stats\Range;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the status report requirements.
 */
#[Group('cookieless_stats')]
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
  }

  /**
   * Returns the module's status report entries, collected through the hook.
   */
  protected function requirements(): array {
    return $this->container->get('module_handler')->invoke('cookieless_stats', 'runtime_requirements') ?? [];
  }

  /**
   * The status report shows the module's runtime requirements.
   */
  public function testStatusReportIncludesRequirements(): void {
    $this->config('system.performance')->set('js.preprocess', FALSE)->save();
    // Collect the module's implementations the way the status report does:
    // through the registered hook list, not by calling functions directly.
    $requirements = [];
    $collect = function (callable $hook, string $module) use (&$requirements): void {
      if ($module === 'cookieless_stats') {
        $requirements += $hook();
      }
    };
    $this->container->get('module_handler')->invokeAllWith('runtime_requirements', $collect);
    $this->assertArrayHasKey('cookieless_stats_js_aggregation', $requirements);
  }

  /**
   * Turned-off JavaScript aggregation is reported.
   */
  public function testJsAggregationWarning(): void {
    $this->config('system.performance')->set('js.preprocess', FALSE)->save();
    $requirements = $this->requirements();
    $this->assertArrayHasKey('cookieless_stats_js_aggregation', $requirements);
    $this->assertSame(RequirementSeverity::Warning, $requirements['cookieless_stats_js_aggregation']['severity']);

    $this->config('system.performance')->set('js.preprocess', TRUE)->save();
    $this->assertArrayNotHasKey('cookieless_stats_js_aggregation', $this->requirements());
  }

  /**
   * Recent hits from private addresses are reported for a day.
   */
  public function testClientIpWarning(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->assertArrayNotHasKey('cookieless_stats_client_ip', $this->requirements());
    $this->container->get('state')->set('cookieless_stats.private_ip_seen', $now);
    $requirements = $this->requirements();
    $this->assertArrayHasKey('cookieless_stats_client_ip', $requirements);
    $this->assertSame(RequirementSeverity::Warning, $requirements['cookieless_stats_client_ip']['severity']);
    $this->container->get('state')->set('cookieless_stats.private_ip_seen', $now - 86401);
    $this->assertArrayNotHasKey('cookieless_stats_client_ip', $this->requirements());
  }

  /**
   * The last 7 days of rejections are summarized by reason.
   */
  public function testFilteredSummary(): void {
    $this->installSchema('cookieless_stats', ['cookieless_stats_rejected']);
    $this->assertSame('Nothing filtered.', (string) $this->requirements()['cookieless_stats_filtered']['description']);

    $tz = (string) $this->config('system.date')->get('timezone.default') ?: 'UTC';
    $today = Range::dayOf($this->container->get('datetime.time')->getRequestTime(), $tz);
    $db = $this->container->get('database');
    $rows = [
      [$today, 'node:1', 'ua', 2],
      [$today, 'node:2', 'ua', 1],
      [$today, '', 'flood', 1],
      [Range::addDays($today, -8), 'node:1', 'ua', 50],
    ];
    foreach ($rows as [$day, $page, $reason, $count]) {
      $db->insert('cookieless_stats_rejected')
        ->fields(['day' => $day, 'page' => $page, 'reason' => $reason, 'count' => $count])
        ->execute();
    }
    $requirement = $this->requirements()['cookieless_stats_filtered'];
    $this->assertSame(RequirementSeverity::Info, $requirement['severity']);
    $description = (string) $requirement['description'];
    $this->assertStringContainsString('3 bot user agents', $description);
    $this->assertStringContainsString('1 over the flood limit', $description);
    $this->assertStringNotContainsString('50', $description);
    $this->assertStringNotContainsString('headless', $description);
  }

  /**
   * Without the table (before update 10003) there is no summary.
   */
  public function testFilteredSummaryWithoutTable(): void {
    $this->assertArrayNotHasKey('cookieless_stats_filtered', $this->requirements());
  }

  /**
   * Most of today's traffic missing browser headers points at a proxy.
   */
  public function testHeaderStripWarning(): void {
    $this->installSchema('cookieless_stats', ['cookieless_stats_rejected', 'cookieless_stats_hit']);
    $tz = (string) $this->config('system.date')->get('timezone.default') ?: 'UTC';
    $now = $this->container->get('datetime.time')->getRequestTime();
    $today = Range::dayOf($now, $tz);
    $db = $this->container->get('database');
    $db->insert('cookieless_stats_rejected')
      ->fields(['day' => $today, 'page' => 'node:1', 'reason' => 'headers', 'count' => 25])
      ->execute();
    $requirements = $this->requirements();
    $this->assertArrayHasKey('cookieless_stats_headers', $requirements);
    $this->assertSame(RequirementSeverity::Warning, $requirements['cookieless_stats_headers']['severity']);

    for ($i = 0; $i < 30; $i++) {
      $db->insert('cookieless_stats_hit')
        ->fields(['ts' => $now, 'day' => $today, 'hour' => 1, 'visitor' => str_repeat('a', 32), 'path' => '/'])
        ->execute();
    }
    $this->assertArrayNotHasKey('cookieless_stats_headers', $this->requirements());
  }

  /**
   * A handful of header rejections is normal bot traffic, not a proxy.
   */
  public function testHeaderStripWarningNeedsVolume(): void {
    $this->installSchema('cookieless_stats', ['cookieless_stats_rejected', 'cookieless_stats_hit']);
    $tz = (string) $this->config('system.date')->get('timezone.default') ?: 'UTC';
    $today = Range::dayOf($this->container->get('datetime.time')->getRequestTime(), $tz);
    $this->container->get('database')->insert('cookieless_stats_rejected')
      ->fields(['day' => $today, 'page' => 'node:1', 'reason' => 'headers', 'count' => 19])
      ->execute();
    $this->assertArrayNotHasKey('cookieless_stats_headers', $this->requirements());
  }

}
