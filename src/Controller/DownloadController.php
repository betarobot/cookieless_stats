<?php

namespace Drupal\cookieless_stats\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\StreamWrapper\PublicStream;
use Drupal\cookieless_stats\ErrorRecorder;
use Drupal\cookieless_stats\Tracker;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Counts a download server-side, then redirects to the public file.
 *
 * Links to /dl/<path below the public files directory> are counted even when
 * the visitor's browser runs no script or blocks the beacon.
 */
class DownloadController implements ContainerInjectionInterface {

  /**
   * Constructs a DownloadController.
   */
  public function __construct(
    protected Tracker $tracker,
    protected ErrorRecorder $errors,
    protected ConfigFactoryInterface $configFactory,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('cookieless_stats.tracker'),
      $container->get('cookieless_stats.error_recorder'),
      $container->get('config.factory'),
      $container->get('file_url_generator'),
    );
  }

  /**
   * Records a GET for a tracked public file and redirects to it.
   *
   * HEAD requests (link checkers) are redirected but not counted.
   */
  public function download(Request $request): Response {
    $file = $request->query->all()['file'] ?? NULL;
    if (!is_string($file)) {
      throw new NotFoundHttpException();
    }
    if (!$this->isTrackedFile($file)) {
      throw new NotFoundHttpException();
    }
    if ($request->isMethod('GET')) {
      try {
        $this->tracker->recordDownload($request, Tracker::normalizePath('/' . PublicStream::basePath() . '/' . $file));
      }
      catch (\Throwable $e) {
        $this->errors->record($e);
      }
    }
    $response = new RedirectResponse($this->fileUrlGenerator->generateString('public://' . $file), 302);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

  /**
   * Checks that the path names an existing public file of a tracked type.
   */
  protected function isTrackedFile(string $file): bool {
    if ($file === '' || !mb_check_encoding($file, 'UTF-8') || str_contains($file, '\\') || str_contains($file, "\0")) {
      return FALSE;
    }
    foreach (explode('/', $file) as $segment) {
      if ($segment === '' || $segment === '.' || $segment === '..') {
        return FALSE;
      }
    }
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $extensions = (array) $this->configFactory->get('cookieless_stats.settings')->get('download_extensions');
    return $extension !== '' && in_array($extension, $extensions, TRUE) && is_file('public://' . $file);
  }

}
