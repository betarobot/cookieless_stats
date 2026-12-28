<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\Component\Datetime\TimeInterface;

/**
 * A time service whose timestamp can be set by the test.
 */
class TestTime implements TimeInterface {

  /**
   * The current timestamp.
   */
  public int $now = 0;

  /**
   * {@inheritdoc}
   */
  public function getRequestTime(): int {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime(): float {
    return (float) $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    return (float) $this->now;
  }

}
