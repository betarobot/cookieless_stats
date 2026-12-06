<?php

namespace Drupal\Tests\cookieless_stats\Functional;

use Drupal\cookieless_stats\Tracker;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\PublicStream;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests the server-side download route.
 *
 * The test client replaces the User-Agent header, so bot filtering is
 * covered by TrackerTest instead.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class DownloadRouteTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'page_cache'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $directory = 'public://apps/test';
    \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    foreach (['app.dmg', 'Local App 1.2.dmg', 'APP2.DMG', 'readme.txt'] as $name) {
      file_put_contents("$directory/$name", 'x');
    }
  }

  /**
   * Requests a path without following redirects.
   */
  protected function fetch(string $path): ResponseInterface {
    return $this->getHttpClient()->get($this->buildUrl($path), [
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
      'headers' => ['Accept-Language' => 'en'],
    ]);
  }

  /**
   * Returns the stored download keys.
   */
  protected function files(): array {
    return \Drupal::database()->select('cookieless_stats_download', 'd')->fields('d', ['file'])->orderBy('did')->execute()->fetchCol();
  }

  /**
   * Returns the key a public file is stored under.
   */
  protected function key(string $file): string {
    return Tracker::normalizePath('/' . PublicStream::basePath() . '/' . $file);
  }

  /**
   * A tracked file redirects to the public file and records one download.
   */
  public function testRedirectAndRecord(): void {
    $response = $this->fetch('/dl/apps/test/app.dmg');
    $this->assertSame(302, $response->getStatusCode());
    $this->assertStringEndsWith('/apps/test/app.dmg', $response->getHeaderLine('Location'));
    $this->assertStringNotContainsString('public', $response->getHeaderLine('Cache-Control'));
    $this->assertStringContainsString('no-', $response->getHeaderLine('Cache-Control'));
    $this->assertSame([$this->key('apps/test/app.dmg')], $this->files());
  }

  /**
   * The page cache never serves the redirect without recording.
   */
  public function testRepeatRequestsRecordedDespitePageCache(): void {
    $this->assertSame(302, $this->fetch('/dl/apps/test/app.dmg')->getStatusCode());
    $this->assertSame(302, $this->fetch('/dl/apps/test/app.dmg')->getStatusCode());
    $this->assertCount(2, $this->files());
  }

  /**
   * Encoded names and uppercase extensions work.
   */
  public function testEncodedNameAndUppercaseExtension(): void {
    $response = $this->fetch('/dl/apps/test/Local App 1.2.dmg');
    $this->assertSame(302, $response->getStatusCode());
    $this->assertStringEndsWith('/apps/test/Local%20App%201.2.dmg', $response->getHeaderLine('Location'));
    $this->assertSame(302, $this->fetch('/dl/apps/test/APP2.DMG')->getStatusCode());
    $this->assertSame([$this->key('apps/test/Local App 1.2.dmg'), $this->key('apps/test/APP2.DMG')], $this->files());
  }

  /**
   * Missing and untracked files are not found.
   *
   * Traversal is covered by DownloadControllerTest: the test client
   * re-encodes percent signs, so encoded paths cannot be sent from here.
   */
  public function testRejected(): void {
    foreach ([
      '/dl/apps/test/missing.dmg',
      '/dl/apps/test/readme.txt',
      '/dl/',
    ] as $path) {
      $status = $this->fetch($path)->getStatusCode();
      $this->assertNotSame(302, $status, $path);
      $this->assertGreaterThanOrEqual(400, $status, $path);
    }
    $this->assertSame([], $this->files());
  }

  /**
   * The redirect module's route normalizer leaves the route alone.
   */
  public function testRedirectModuleNormalizerSkipped(): void {
    if (!\Drupal::service('extension.list.module')->exists('redirect')) {
      $this->markTestSkipped('The redirect module is not available.');
    }
    \Drupal::service('module_installer')->install(['redirect']);
    $this->rebuildContainer();
    $response = $this->fetch('/dl/apps/test/app.dmg');
    $this->assertSame(302, $response->getStatusCode());
    $this->assertStringEndsWith('/apps/test/app.dmg', $response->getHeaderLine('Location'));
    $this->assertCount(1, $this->files());
  }

  /**
   * Users with an excluded role are redirected but not counted.
   */
  public function testAdminRedirectWithoutRecord(): void {
    $this->drupalCreateRole([], 'administrator', 'Administrator');
    $account = $this->drupalCreateUser();
    $account->addRole('administrator');
    $account->save();
    $this->drupalLogin($account);
    $this->drupalGet('/dl/apps/test/app.dmg');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSame([], $this->files());
  }

}
