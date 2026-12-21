<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\cookieless_stats\DomainResolver;
use Drupal\cookieless_stats\Range;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests multi-domain tracking, rollup, Domain Access negotiation and reports.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class MultiDomainTest extends KernelTestBase {

  /**
   * A desktop Chrome user agent.
   */
  const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

  /**
   * Seed timestamp: 2026-03-10 12:00:00 UTC.
   */
  const T0 = 1773144000;

  /**
   * Seed day.
   */
  const DAY = 20260310;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'user', 'system'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('datetime.time', TestTime::class);
  }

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
    $this->installConfig(['cookieless_stats', 'system']);
    $this->config('system.date')->set('timezone.default', 'UTC')->save();
    $this->container->get('datetime.time')->now = self::T0;
  }

  /**
   * Records a hit on a specific domain host.
   */
  protected function hit(string $host, string $path, array $ctx, string $ip = '203.0.113.5', string $ref = ''): void {
    $page = $this->container->get('cookieless_stats.page_context');
    $c = $page->encode($ctx + ['f' => 0]);
    $request = Request::create('https://' . $host . '/_c/e', 'POST', [], [], [], [
      'HTTP_USER_AGENT' => self::UA,
      'REMOTE_ADDR' => $ip,
      'HTTP_ACCEPT_LANGUAGE' => 'en',
      'CONTENT_TYPE' => 'application/json',
    ], json_encode(['p' => $path, 'r' => $ref, 'c' => $c, 's' => $page->sign($c)]));
    $this->assertTrue($this->container->get('cookieless_stats.tracker')->record($request));
  }

  /**
   * Tests hostname normalization and optional Domain Access negotiation.
   */
  public function testDomainResolver(): void {
    $this->assertSame('calligaris.it', DomainResolver::normalizeHost('WWW.Calligaris.IT:443'));
    $this->assertSame('shop.calligaris.com', DomainResolver::normalizeHost('shop.calligaris.com'));

    // With a Domain Access negotiator stub, aliases map to canonical host.
    $negotiator = new class {
      public function getActiveDomain(bool $reset = FALSE): object {
        return new class {
          public function getHostname(): string {
            return 'www.calligaris.it';
          }
        };
      }
    };
    $resolver = new DomainResolver(
      $this->container->get('entity_type.manager'),
      $this->container->get('module_handler'),
      $negotiator,
    );
    $request = Request::create('https://m.calligaris.it/_c/e', 'POST');
    $this->assertSame('calligaris.it', $resolver->resolve($request));
  }

  /**
   * Hits on multiple domains stay isolated per domain and roll up cleanly.
   */
  public function testPerDomainIsolationAndRollup(): void {
    $ctx_sofa = ['t' => 'node', 'k' => '10', 'b' => 'product'];
    $ctx_table = ['t' => 'node', 'k' => '20', 'b' => 'product'];

    // Same visitor visits both domains: each domain gets its own visit.
    $this->hit('www.calligaris.it', '/sofas', $ctx_sofa, '203.0.113.1');
    $this->hit('calligaris.it', '/sofas', $ctx_sofa, '203.0.113.2');
    $this->hit('calligaris.com', '/tables', $ctx_table, '203.0.113.1', 'https://calligaris.it/sofas');

    $report = $this->container->get('cookieless_stats.report');
    $range = new Range(self::DAY, self::DAY);

    // Check live (pre-rollup) per-domain and combined reports.
    $this->assertPerDomainNumbers($report, $range);

    // Roll up to daily table and verify stored rows produce identical results.
    $this->container->get('datetime.time')->now = self::T0 + 86400;
    $this->assertSame(1, $this->container->get('cookieless_stats.rollup')->run());
    $fresh_report = new \Drupal\cookieless_stats\Report(
      $this->container->get('database'),
      $this->container->get('config.factory'),
      $this->container->get('datetime.time'),
      $this->container->get('cookieless_stats.aggregator'),
      $this->container->get('cookieless_stats.rollup'),
    );
    $this->assertPerDomainNumbers($fresh_report, $range);
  }

  /**
   * Asserts expected per-domain and all-domain metrics.
   */
  protected function assertPerDomainNumbers(\Drupal\cookieless_stats\Report $report, Range $range): void {
    $domains = $report->domains($range);
    $this->assertSame(['calligaris.it', 'calligaris.com'], array_column($domains, 'dkey'));
    $this->assertSame(2, $domains[0]['pageviews']);
    $this->assertSame(1, $domains[1]['pageviews']);

    // All domains combined.
    $this->assertSame(3, $report->totals($range)['pageviews']);
    $this->assertSame(['/sofas', '/tables'], array_column($report->top($range, 'path'), 'dkey'));

    // Filtered to calligaris.it.
    $this->assertSame(2, $report->totals($range, 'total', '', 'calligaris.it')['pageviews']);
    $this->assertSame(['/sofas'], array_column($report->top($range, 'path', 10, 'pageviews', NULL, NULL, 'calligaris.it'), 'dkey'));

    // Filtered to calligaris.com (with calligaris.it as external referrer).
    $this->assertSame(1, $report->totals($range, 'total', '', 'calligaris.com')['pageviews']);
    $this->assertSame(['/tables'], array_column($report->top($range, 'path', 10, 'pageviews', NULL, NULL, 'calligaris.com'), 'dkey'));
    $refs = $report->top($range, 'referrer', 10, 'visits', NULL, NULL, 'calligaris.com');
    $this->assertSame(['calligaris.it'], array_column($refs, 'dkey'));
  }

}
