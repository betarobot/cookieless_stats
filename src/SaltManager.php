<?php

namespace Drupal\cookieless_stats;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;

/**
 * Keeps the daily salt used for visitor hashes.
 *
 * Only the salt of the current day (site timezone) is ever stored. A new day
 * overwrites it, so older hashes can no longer be reproduced.
 */
class SaltManager {

  /**
   * State key holding the date and the salt.
   */
  public const STATE_KEY = 'cookieless_stats.salt';

  /**
   * Constructs a SaltManager.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected StateInterface $state,
    protected TimeInterface $time,
    protected ConfigFactoryInterface $configFactory,
  ) {
  }

  /**
   * Returns today's salt as raw bytes, rotating it first if needed.
   */
  public function current(): string {
    $this->rotateIfNeeded();
    $stored = $this->state->get(self::STATE_KEY);
    return base64_decode($stored['salt'], TRUE);
  }

  /**
   * Replaces the stored salt when it is not from today.
   *
   * @return bool
   *   TRUE if a new salt was generated.
   */
  public function rotateIfNeeded(): bool {
    $today = $this->today();
    $stored = $this->state->get(self::STATE_KEY);
    if (is_array($stored)
      && ($stored['date'] ?? NULL) === $today
      && is_string($stored['salt'] ?? NULL)
      && strlen((string) base64_decode($stored['salt'], TRUE)) === 32) {
      return FALSE;
    }
    $this->state->set(self::STATE_KEY, [
      'date' => $today,
      'salt' => base64_encode(random_bytes(32)),
    ]);
    return TRUE;
  }

  /**
   * Returns today's date in the site timezone as Y-m-d.
   */
  protected function today(): string {
    $tz = (string) $this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC';
    $day = (string) Range::dayOf($this->time->getRequestTime(), $tz);
    return substr($day, 0, 4) . '-' . substr($day, 4, 2) . '-' . substr($day, 6, 2);
  }

}
