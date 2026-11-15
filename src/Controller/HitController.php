<?php

namespace Drupal\cookieless_stats\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\State\StateInterface;
use Drupal\cookieless_stats\Tracker;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives tracking beacons.
 */
class HitController implements ContainerInjectionInterface {

  /**
   * Minimum seconds between two stored errors.
   */
  const ERROR_LOG_INTERVAL = 3600;

  /**
   * Constructs a HitController.
   */
  public function __construct(
    protected Tracker $tracker,
    protected StateInterface $state,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('cookieless_stats.tracker'),
      $container->get('state'),
      $container->get('datetime.time'),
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
      try {
        $now = $this->time->getRequestTime();
        $last = $this->state->get('cookieless_stats.last_error');
        $last_time = is_array($last) ? (int) ($last['time'] ?? 0) : 0;
        if ($now - $last_time >= self::ERROR_LOG_INTERVAL) {
          // The logger is deliberately not used: core adds the client IP to
          // the log context. The error is shown on the status report instead.
          $this->state->set('cookieless_stats.last_error', [
            'time' => $now,
            'class' => $e::class,
            'message' => mb_substr($e->getMessage(), 0, 200),
          ]);
        }
      }
      catch (\Throwable) {
        // Reporting must never turn into an error response.
      }
    }
    return new Response('', 204);
  }

}
