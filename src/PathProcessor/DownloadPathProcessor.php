<?php

namespace Drupal\cookieless_stats\PathProcessor;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Turns /dl/<file path> into /dl with the file path in the query.
 *
 * Route parameters cannot hold slashes, so this follows core's handling of
 * /system/files/<path>. Only paths ending in a tracked extension are taken,
 * so other pages under /dl/ (aliases, other modules) keep working.
 */
class DownloadPathProcessor implements InboundPathProcessorInterface {

  /**
   * Constructs a DownloadPathProcessor.
   */
  public function __construct(protected ConfigFactoryInterface $configFactory) {}

  /**
   * {@inheritdoc}
   */
  public function processInbound($path, Request $request): string {
    if (!str_starts_with($path, '/dl/') || $request->query->has('file')) {
      return $path;
    }
    $file = substr($path, 4);
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $extensions = (array) $this->configFactory->get('cookieless_stats.settings')->get('download_extensions');
    if ($extension === '' || !in_array($extension, $extensions, TRUE)) {
      return $path;
    }
    $request->query->set('file', $file);
    return '/dl';
  }

}
