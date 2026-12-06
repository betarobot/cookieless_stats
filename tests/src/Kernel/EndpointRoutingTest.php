<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that endpoint and download paths reach the router and cached pages.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class EndpointRoutingTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'user', 'system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['cookieless_stats']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Returns the checksum of the settings cache tag.
   */
  protected function checksum(): int {
    return (int) $this->container->get('cache_tags.invalidator.checksum')->getCurrentChecksum(['config:cookieless_stats.settings']);
  }

  /**
   * A changed endpoint saved outside the form rebuilds the router.
   */
  public function testConfigSaveRebuildsRouter(): void {
    $this->config('cookieless_stats.settings')->set('endpoint_path', '/_px')->save();
    $this->assertTrue($this->container->get('router.builder')->rebuildIfNeeded());
    $this->assertSame('/_px', Url::fromRoute('cookieless_stats.hit')->toString());
  }

  /**
   * Saving other settings does not rebuild the router.
   */
  public function testOtherSettingNoRebuild(): void {
    $this->config('cookieless_stats.settings')->set('visit_timeout', 45)->save();
    $this->assertFalse($this->container->get('router.builder')->rebuildIfNeeded());
  }

  /**
   * A rebuild that moves the endpoint invalidates pages carrying the old one.
   */
  public function testRebuildWithNewPathInvalidatesPages(): void {
    // Config saved directly in the database, no save event: only the
    // rebuild sees the new path.
    $config = $this->config('cookieless_stats.settings');
    $raw = $config->getRawData();
    $raw['endpoint_path'] = '/_px';
    $this->container->get('config.storage')->write('cookieless_stats.settings', $raw);
    $this->container->get('config.factory')->reset('cookieless_stats.settings');

    $before = $this->checksum();
    $this->container->get('router.builder')->rebuild();
    $this->assertGreaterThan($before, $this->checksum());

    $after = $this->checksum();
    $this->container->get('router.builder')->rebuild();
    $this->assertSame($after, $this->checksum());
  }

  /**
   * Only /dl/ paths ending in a tracked extension become downloads.
   */
  public function testDownloadPathProcessor(): void {
    $processor = $this->container->get('cookieless_stats.download_path_processor');
    $cases = [
      '/dl/apps/x/app.dmg' => ['/dl', 'apps/x/app.dmg'],
      '/dl/APP.DMG' => ['/dl', 'APP.DMG'],
      '/dl/manual' => ['/dl/manual', NULL],
      '/dl/notes.txt' => ['/dl/notes.txt', NULL],
      '/dlx/app.dmg' => ['/dlx/app.dmg', NULL],
    ];
    foreach ($cases as $path => [$expected_path, $expected_file]) {
      $request = Request::create($path);
      $this->assertSame($expected_path, $processor->processInbound($path, $request), $path);
      $this->assertSame($expected_file, $request->query->get('file'), $path);
    }
  }

}
