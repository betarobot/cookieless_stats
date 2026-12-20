<?php

namespace Drupal\cookieless_stats;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;

/**
 * Keeps the last recording error for the status report, at most hourly.
 *
 * The logger is deliberately not used: core adds the client IP to the log
 * context.
 */
class ErrorRecorder {

  /**
   * Minimum seconds between two stored errors.
   */
  public const INTERVAL = 3600;

  /**
   * Constructs an ErrorRecorder.
   */
  public function __construct(
    protected StateInterface $state,
    protected TimeInterface $time,
  ) {}

  /**
   * Stores the error unless one was stored within the last hour.
   *
   * Never throws: reporting must not turn into an error response.
   */
  public function record(\Throwable $e): void {
    try {
      $now = $this->time->getRequestTime();
      $last = $this->state->get('cookieless_stats.last_error');
      $last_time = is_array($last) ? (int) ($last['time'] ?? 0) : 0;
      if ($now - $last_time >= self::INTERVAL) {
        $this->state->set('cookieless_stats.last_error', [
          'time' => $now,
          'class' => $e::class,
          'message' => mb_substr($e->getMessage(), 0, 200),
        ]);
      }
    }
    catch (\Throwable) {
      // Swallowed on purpose.
    }
  }

}
