<?php

namespace Drupal\Tests\cookieless_stats\Functional;

use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the hit endpoint over HTTP.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class HitEndpointTest extends BrowserTestBase {

  /**
   * A desktop Chrome user agent.
   */
  const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'dblog'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Posts a raw body to the endpoint.
   */
  protected function post(string $body, array $headers = []) {
    return $this->getHttpClient()->post($this->buildUrl(Url::fromRoute('cookieless_stats.hit')), [
      'body' => $body,
      'headers' => $headers + [
        'Content-Type' => 'application/json',
        'Accept-Language' => 'en',
        'User-Agent' => self::UA,
      ],
      'http_errors' => FALSE,
    ]);
  }

  /**
   * Counts rows of a table.
   */
  protected function rows(string $table): int {
    return (int) \Drupal::database()->select($table)->countQuery()->execute()->fetchField();
  }

  /**
   * Builds a signed payload from a fetched node page's drupalSettings.
   */
  protected function payload(): string {
    $this->drupalCreateContentType(['type' => 'page']);
    $node = $this->drupalCreateNode(['type' => 'page', 'title' => 'Hello']);
    $this->drupalGet($node->toUrl());
    $settings = $this->getDrupalSettings();
    $this->assertNotEmpty($settings['cookielessStats']['sig'] ?? NULL);
    return json_encode([
      'p' => $node->toUrl()->toString(),
      'r' => '',
      'c' => $settings['cookielessStats']['ctx'],
      's' => $settings['cookielessStats']['sig'],
    ]);
  }

  /**
   * The endpoint uses a neutral default path; the old path is gone.
   */
  public function testDefaultEndpointPath(): void {
    $this->assertStringEndsWith('/_c/e', Url::fromRoute('cookieless_stats.hit')->toString());
    $payload = $this->payload();
    $response = $this->getHttpClient()->post($this->buildUrl('/cookieless-stats/hit'), [
      'body' => $payload,
      'headers' => ['Content-Type' => 'application/json', 'Accept-Language' => 'en', 'User-Agent' => self::UA],
      'http_errors' => FALSE,
    ]);
    $this->assertSame(404, $response->getStatusCode());
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

  /**
   * Anonymous valid hits are recorded; garbage is silently ignored.
   */
  public function testAnonymousHit(): void {
    $payload = $this->payload();
    $response = $this->post($payload);
    $this->assertSame(204, $response->getStatusCode());
    $this->assertSame('', (string) $response->getBody());
    $this->assertFalse($response->hasHeader('Set-Cookie'));
    $this->assertSame(1, $this->rows('cookieless_stats_hit'));
    $this->assertSame(1, $this->rows('cookieless_stats_node'));

    $before = $this->rows('watchdog');
    foreach (['garbage', '{"p":1}', str_repeat('x', 5000), '{"p":"/x","c":"{}","s":"bad"}'] as $body) {
      $response = $this->post($body);
      $this->assertSame(204, $response->getStatusCode());
      $this->assertSame('', (string) $response->getBody());
      $this->assertFalse($response->hasHeader('Set-Cookie'));
    }
    $this->assertSame(1, $this->rows('cookieless_stats_hit'));
    $this->assertSame($before, $this->rows('watchdog'));
  }

  /**
   * Only POST is allowed.
   */
  public function testGetNotAllowed(): void {
    $response = $this->getHttpClient()->get($this->buildUrl(Url::fromRoute('cookieless_stats.hit')), ['http_errors' => FALSE]);
    $this->assertSame(405, $response->getStatusCode());
  }

  /**
   * Administrators are not recorded.
   */
  public function testAdministratorExcluded(): void {
    $payload = $this->payload();
    $this->drupalCreateRole([], 'administrator');
    $admin = $this->drupalCreateUser();
    $admin->addRole('administrator');
    $admin->save();
    $this->drupalLogin($admin);

    $session = $this->getSession();
    $cookie = $session->getDriver()->getClient()->getCookieJar()->all();
    $header = [];
    foreach ($cookie as $c) {
      $header[] = $c->getName() . '=' . $c->getValue();
    }
    $response = $this->post($payload, ['Cookie' => implode('; ', $header)]);
    $this->assertSame(204, $response->getStatusCode());
    $this->assertSame(0, $this->rows('cookieless_stats_hit'));
  }

}
