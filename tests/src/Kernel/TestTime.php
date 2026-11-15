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
  public function getRequestTime() {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime() {
    return (float) $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime() {
    return (float) $this->now;
  }

}
