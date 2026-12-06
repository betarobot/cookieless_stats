<?php

namespace Drupal\cookieless_stats\Controller;

use Drupal\cookieless_stats\ErrorRecorder;
use Drupal\cookieless_stats\Tracker;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives tracking beacons.
 */
class HitController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Constructs a HitController.
   */
  public function __construct(
    protected Tracker $tracker,
    protected ErrorRecorder $errors,
  ) {}

  /**
   * Records a hit. Always answers 204 with an empty body.
   */
  public function collect(Request $request): Response {
    try {
      $this->tracker->record($request);
    }
    catch (\Throwable $e) {
      $this->errors->record($e);
    }
    return new Response('', 204);
  }

}
