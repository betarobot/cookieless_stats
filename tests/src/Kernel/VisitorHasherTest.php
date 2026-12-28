<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the daily salt and the visitor hash.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class VisitorHasherTest extends KernelTestBase {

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
    $this->config('system.date')->set('timezone.default', 'Europe/Riga')->save();
    // 2026-03-10 12:00 UTC is 14:00 in Riga.
    $this->time()->now = strtotime('2026-03-10 12:00:00 UTC');
  }

  /**
   * Returns the time test double.
   */
  protected function time(): TestTime {
    return $this->container->get('datetime.time');
  }

  /**
   * Builds a request with the given client details.
   */
  protected function request(string $ip = '203.0.113.5', ?string $ua = 'Mozilla/5.0', ?string $lang = 'en-US'): Request {
    $server = ['REMOTE_ADDR' => $ip];
    if ($ua !== NULL) {
      $server['HTTP_USER_AGENT'] = $ua;
    }
    if ($lang !== NULL) {
      $server['HTTP_ACCEPT_LANGUAGE'] = $lang;
    }
    return Request::create('http://example.com/', 'GET', [], [], [], $server);
  }

  /**
   * Returns the hash of a request.
   */
  protected function hash(Request $request): string {
    return $this->container->get('cookieless_stats.visitor_hasher')->hash($request);
  }

  /**
   * The same request hashes identically; the hash is 32 hex characters.
   */
  public function testStableHash(): void {
    $first = $this->hash($this->request());
    $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
    $this->assertSame($first, $this->hash($this->request()));
    $www = Request::create('http://www.example.com/', 'GET', [], [], [], [
      'REMOTE_ADDR' => '203.0.113.5',
      'HTTP_USER_AGENT' => 'Mozilla/5.0',
      'HTTP_ACCEPT_LANGUAGE' => 'en-US',
    ]);
    $this->assertSame($first, $this->hash($www));
  }

  /**
   * Changing any single input changes the hash.
   */
  public function testEachInputMatters(): void {
    $base = $this->hash($this->request());
    $this->assertNotSame($base, $this->hash($this->request('203.0.113.6')));
    $this->assertNotSame($base, $this->hash($this->request('203.0.113.5', 'Other/1.0')));
    $this->assertNotSame($base, $this->hash($this->request('203.0.113.5', 'Mozilla/5.0', 'lv')));
  }

  /**
   * Different IPv6 addresses never share a hash (RF 2).
   */
  public function testIpv6(): void {
    $a = $this->hash($this->request('2001:db8::1'));
    $b = $this->hash($this->request('2001:db8::2'));
    $this->assertNotSame($a, $b);
    $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $a);
  }

  /**
   * Missing headers still give a valid hash (RF 2).
   */
  public function testMissingHeaders(): void {
    $request = $this->request('203.0.113.5', NULL, NULL);
    $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->hash($request));
  }

  /**
   * The salt rotates after midnight in the site timezone and is overwritten.
   */
  public function testRotationAtSiteMidnight(): void {
    $salt = $this->container->get('cookieless_stats.salt');
    $before = $this->hash($this->request());
    $raw = $salt->current();
    $this->assertSame(32, strlen($raw));
    $this->assertFalse($salt->rotateIfNeeded());

    // 21:59 UTC is 23:59 in Riga: still the same day.
    $this->time()->now = strtotime('2026-03-10 21:59:00 UTC');
    $this->assertFalse($salt->rotateIfNeeded());
    $this->assertSame($before, $this->hash($this->request()));

    // 22:00 UTC is midnight in Riga: new day.
    $this->time()->now = strtotime('2026-03-10 22:00:00 UTC');
    $this->assertTrue($salt->rotateIfNeeded());
    $this->assertFalse($salt->rotateIfNeeded());
    $this->assertNotSame($before, $this->hash($this->request()));
    $this->assertNotSame($raw, $salt->current());

    $stored = $this->container->get('state')->get('cookieless_stats.salt');
    $this->assertSame('2026-03-11', $stored['date']);
    $this->assertSame(['date', 'salt'], array_keys($stored));
  }

}
