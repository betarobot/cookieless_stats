<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\cookieless_stats\Controller\DownloadController;
use Drupal\cookieless_stats\Tracker;
use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests that the download controller always redirects a valid file.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class DownloadControllerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'node', 'user', 'system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['cookieless_stats', 'system']);
    $directory = 'public://apps/test';
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents("$directory/app.dmg", 'x');
  }

  /**
   * Builds the controller around a tracker mock.
   */
  protected function controller(Tracker $tracker): DownloadController {
    $this->container->set('cookieless_stats.tracker', $tracker);
    return DownloadController::create($this->container);
  }

  /**
   * A failing tracker still redirects and stores the error.
   */
  public function testRecordingFailureStillRedirects(): void {
    $tracker = $this->createMock(Tracker::class);
    $tracker->expects($this->once())->method('recordDownload')->willThrowException(new \RuntimeException('db down'));
    $response = $this->controller($tracker)->download(Request::create('/dl', 'GET', ['file' => 'apps/test/app.dmg']));
    $this->assertSame(302, $response->getStatusCode());
    $this->assertSame('db down', $this->container->get('state')->get('cookieless_stats.last_error')['message']);
  }

  /**
   * A HEAD request redirects without recording.
   */
  public function testHeadNotRecorded(): void {
    $tracker = $this->createMock(Tracker::class);
    $tracker->expects($this->never())->method('recordDownload');
    $response = $this->controller($tracker)->download(Request::create('/dl', 'HEAD', ['file' => 'apps/test/app.dmg']));
    $this->assertSame(302, $response->getStatusCode());
  }

  /**
   * Paths that leave the directory or are malformed are not found.
   */
  public function testRejectedPaths(): void {
    file_put_contents('public://apps/test/readme.txt', 'x');
    $tracker = $this->createMock(Tracker::class);
    $tracker->expects($this->never())->method('recordDownload');
    $controller = $this->controller($tracker);
    foreach ([
      'apps/../../index.php',
      'apps/test/../test/app.dmg',
      './apps/test/app.dmg',
      "apps/test/app.dmg\0.txt",
      'apps\\test\\app.dmg',
      '/apps/test/app.dmg',
      'apps//test/app.dmg',
      'apps/test/readme.txt',
      'apps/test/missing.dmg',
      '',
    ] as $file) {
      try {
        $controller->download(Request::create('/dl', 'GET', ['file' => $file]));
        $this->fail("Not rejected: $file");
      }
      catch (NotFoundHttpException) {
        $this->addToAssertionCount(1);
      }
    }
    try {
      $controller->download(Request::create('/dl', 'GET', ['file' => ['apps/test/app.dmg']]));
      $this->fail('Not rejected: array');
    }
    catch (NotFoundHttpException) {
      $this->addToAssertionCount(1);
    }
  }

}
