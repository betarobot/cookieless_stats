<?php

namespace Drupal\cookieless_stats\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\cookieless_stats\ErrorRecorder;
use Drupal\cookieless_stats\Tracker;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives tracking beacons.
 */
class HitController implements ContainerInjectionInterface {

  /**
   * Constructs a HitController.
   */
  public function __construct(
    protected Tracker $tracker,
    protected ErrorRecorder $errors,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('cookieless_stats.tracker'),
      $container->get('cookieless_stats.error_recorder'),
    );
  }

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
