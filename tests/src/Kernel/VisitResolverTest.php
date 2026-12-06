<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests visit threading.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class VisitResolverTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'user', 'system'];

  /**
   * The visitor used by default.
   */
  const VISITOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

  /**
   * Base timestamp.
   */
  const T0 = 1773140400;

  /**
   * Day used by default.
   */
  const DAY = 20260310;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('cookieless_stats', ['cookieless_stats_visit']);
    $this->installConfig(['cookieless_stats']);
  }

  /**
   * Resolves a hit with sensible defaults.
   */
  protected function hit(int $offset, string $path, string $refPath = '', string $refHost = '', string $visitor = self::VISITOR, int $day = self::DAY): array {
    $ctx = ['t' => 'node', 'k' => '7', 'b' => 'article', 'f' => 0];
    return $this->container->get('cookieless_stats.visit_resolver')
      ->resolve($visitor, $day, self::T0 + $offset, $path, $refPath, $refHost, $ctx, 'desktop', 'Firefox');
  }

  /**
   * Loads a visit row.
   */
  protected function visit(int $vid): object {
    return $this->container->get('database')
      ->select('cookieless_stats_visit', 'v')
      ->fields('v')
      ->condition('vid', $vid)
      ->execute()
      ->fetchObject();
  }

  /**
   * A direct hit starts a new visit and stores entry data.
   */
  public function testDirectHitStartsVisit(): void {
    $r = $this->hit(0, '/a', '', '');
    $this->assertTrue($r['is_entry']);
    $v = $this->visit($r['vid']);
    $this->assertSame(1, (int) $v->pageviews);
    $this->assertSame('/a', $v->entry_path);
    $this->assertSame('/a', $v->last_path);
    $this->assertSame('node', $v->entry_type);
    $this->assertSame('7', $v->entry_key);
    $this->assertSame(self::T0, (int) $v->started);
    $this->assertSame(self::T0, (int) $v->last_seen);
    $this->assertSame('["/a"]', $v->recent_paths);
    $this->assertSame('', $v->last_ref);
    $this->assertSame('desktop', $v->device);
    $this->assertSame('Firefox', $v->browser);
  }

  /**
   * An internal referrer matching the last path continues the visit.
   */
  public function testInternalRefContinues(): void {
    $a = $this->hit(0, '/a', '', 'example.org');
    $b = $this->hit(10, '/b', '/a', '(internal)');
    $this->assertFalse($b['is_entry']);
    $this->assertSame($a['vid'], $b['vid']);
    $v = $this->visit($a['vid']);
    $this->assertSame(2, (int) $v->pageviews);
    $this->assertSame('/b', $v->last_path);
    $this->assertSame('/a', $v->last_ref);
    $this->assertSame(self::T0 + 10, (int) $v->last_seen);
    $this->assertSame('["/a","/b"]', $v->recent_paths);
    $this->assertSame('example.org', $v->referrer_host);
  }

  /**
   * Back navigation continues the visit whose older path matches.
   */
  public function testBackNavigationContinuesOlderVisit(): void {
    $a = $this->hit(0, '/a', '', 'x.org');
    $this->hit(5, '/a2', '/a', '(internal)');
    // Visit B is a separate visit started by an external hit.
    $b = $this->hit(20, '/b', '', 'y.org');
    $this->assertNotSame($a['vid'], $b['vid']);
    $this->hit(30, '/b2', '/b', '(internal)');
    $this->hit(40, '/b3', '/b2', '(internal)');
    // Ref /b matches only visit B's older recent path.
    $r = $this->hit(50, '/b9', '/b', '(internal)');
    $this->assertSame($b['vid'], $r['vid']);
  }

  /**
   * When the referrer matches several visits, the most recent wins.
   */
  public function testMostRecentWins(): void {
    $a = $this->hit(0, '/a', '', 'x.org');
    $this->hit(10, '/shared', '/a', '(internal)');
    $b = $this->hit(20, '/b', '', 'y.org');
    $this->hit(30, '/shared', '/b', '(internal)');
    $this->assertNotSame($a['vid'], $b['vid']);
    $r = $this->hit(40, '/next', '/shared', '(internal)');
    $this->assertSame($b['vid'], $r['vid']);
  }

  /**
   * An internal referrer matching no recent path continues the active visit.
   *
   * The referrer page may not have been tracked (excluded path, blocked
   * beacon) or may have dropped out of the recent paths.
   */
  public function testInternalRefNoMatchContinuesMostRecentVisit(): void {
    $a = $this->hit(0, '/a', '', '');
    $r = $this->hit(10, '/b', '/unknown', '(internal)');
    $this->assertFalse($r['is_entry']);
    $this->assertSame($a['vid'], $r['vid']);
    $this->assertSame(2, (int) $this->visit($a['vid'])->pageviews);
  }

  /**
   * A long visit continues after its first pages left the recent paths.
   */
  public function testLongVisitContinuesAfterRecentPathsRollOver(): void {
    $first = $this->hit(0, '/p1', '', '');
    for ($i = 2; $i <= 7; $i++) {
      $this->hit($i * 10, "/p$i", '/p' . ($i - 1), '(internal)');
    }
    $r = $this->hit(90, '/p9', '/p1', '(internal)');
    $this->assertFalse($r['is_entry']);
    $this->assertSame($first['vid'], $r['vid']);
    $this->assertSame(8, (int) $this->visit($first['vid'])->pageviews);
  }

  /**
   * An external referrer starts a new visit even with an active candidate.
   */
  public function testExternalRefStartsVisit(): void {
    $a = $this->hit(0, '/a', '', '');
    $r = $this->hit(10, '/b', '', 'news.example');
    $this->assertTrue($r['is_entry']);
    $this->assertNotSame($a['vid'], $r['vid']);
    $this->assertSame('news.example', $this->visit($r['vid'])->referrer_host);
  }

  /**
   * A candidate older than the timeout is not continued.
   */
  public function testTimeout(): void {
    $a = $this->hit(0, '/a', '', '');
    $r = $this->hit(30 * 60 + 1, '/b', '/a', '(internal)');
    $this->assertTrue($r['is_entry']);
    $this->assertNotSame($a['vid'], $r['vid']);
    // Exactly at the timeout it still continues.
    $c = $this->hit(30 * 60 + 1 + 30 * 60, '/c', '/b', '(internal)');
    $this->assertSame($r['vid'], $c['vid']);
  }

  /**
   * A reload with an empty referrer continues the visit.
   */
  public function testReloadContinues(): void {
    $a = $this->hit(0, '/a', '', '');
    $r = $this->hit(10, '/a', '', '');
    $this->assertFalse($r['is_entry']);
    $this->assertSame($a['vid'], $r['vid']);
    $this->assertSame(2, (int) $this->visit($a['vid'])->pageviews);
  }

  /**
   * A reload with the same referrer continues, beating the no-match rule.
   */
  public function testReloadWithSameReferrerContinues(): void {
    $a = $this->hit(0, '/a', '', 'x.org');
    $b = $this->hit(10, '/b', '/a', '(internal)');
    $this->assertSame($a['vid'], $b['vid']);
    // A second visit from an external link; its reload keeps the external
    // referrer, so it arrives without an internal referrer path.
    $c = $this->hit(20, '/c', '', 'y.org');
    $this->assertTrue($c['is_entry']);
    $d = $this->hit(30, '/c', '', 'y.org');
    $this->assertFalse($d['is_entry']);
    $this->assertSame($c['vid'], $d['vid']);
  }

  /**
   * Same path with a different, unknown internal referrer continues the visit.
   */
  public function testSamePathUnknownRefContinuesVisit(): void {
    $a = $this->hit(0, '/a', '', '');
    $r = $this->hit(10, '/a', '/unknown', '(internal)');
    $this->assertFalse($r['is_entry']);
    $this->assertSame($a['vid'], $r['vid']);
  }

  /**
   * Recent paths keep the last five, newest last.
   */
  public function testRecentPathsCapped(): void {
    $r = $this->hit(0, '/p1', '', '');
    for ($i = 2; $i <= 6; $i++) {
      $r = $this->hit($i * 10, "/p$i", '/p' . ($i - 1), '(internal)');
    }
    $v = $this->visit($r['vid']);
    $this->assertSame(6, (int) $v->pageviews);
    $this->assertSame('["/p2","/p3","/p4","/p5","/p6"]', $v->recent_paths);
  }

  /**
   * A different day never continues yesterday's visit (RF 5).
   */
  public function testDifferentDayNeverContinues(): void {
    $a = $this->hit(0, '/a', '', '', self::VISITOR, 20260310);
    $r = $this->hit(10, '/b', '/a', '(internal)', self::VISITOR, 20260311);
    $this->assertTrue($r['is_entry']);
    $this->assertNotSame($a['vid'], $r['vid']);
  }

  /**
   * Visits of other visitors are never continued.
   */
  public function testOtherVisitorIsolated(): void {
    $a = $this->hit(0, '/a', '', '');
    $r = $this->hit(10, '/b', '/a', '(internal)', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
    $this->assertTrue($r['is_entry']);
    $this->assertNotSame($a['vid'], $r['vid']);
  }

}
