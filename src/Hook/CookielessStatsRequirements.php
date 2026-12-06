<?php

declare(strict_types=1);

namespace Drupal\cookieless_stats\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\cookieless_stats\Range;

/**
 * Status report requirements for Cookieless Stats.
 */
class CookielessStatsRequirements {

  use StringTranslationTrait;

  public function __construct(
    protected readonly Connection $database,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly StateInterface $state,
    protected readonly TimeInterface $time,
    protected readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $requirements = [];
    $warning = self::severity('Warning');
    $now = $this->time->getRequestTime();

    if (!$this->configFactory->get('system.performance')->get('js.preprocess')) {
      $requirements['cookieless_stats_js_aggregation'] = [
        'title' => $this->t('Cookieless Stats'),
        'severity' => $warning,
        'value' => $this->t('JavaScript aggregation is off.'),
        'description' => $this->t('Script URLs then contain the module name, which some ad blockers block, and visits go uncounted. Turn on aggregation under Performance.'),
      ];
    }
    $private_ip_seen = (int) $this->state->get('cookieless_stats.private_ip_seen', 0);
    if ($private_ip_seen > $now - 86400) {
      $requirements['cookieless_stats_client_ip'] = [
        'title' => $this->t('Cookieless Stats'),
        'severity' => $warning,
        'value' => $this->t('Recent hits came from a private or loopback address.'),
        'description' => $this->t("If the site is behind a proxy or load balancer, configure \$settings['reverse_proxy'] in settings.php. Otherwise all visitors share one address and are undercounted. This is expected on a local development site."),
      ];
    }
    if ($this->headersStripped()) {
      $requirements['cookieless_stats_headers'] = [
        'title' => $this->t('Cookieless Stats'),
        'severity' => $warning,
        'value' => $this->t("Most of today's traffic arrives without browser headers."),
        'description' => $this->t('More requests were rejected today for missing browser headers than were counted. A proxy, cache or CDN in front of the site may be removing the Accept-Language header, and then real visitors are not counted. Check that the header reaches PHP, or remove the rule that strips it.'),
      ];
    }
    $filtered = $this->filteredSummary();
    if ($filtered !== NULL) {
      $requirements['cookieless_stats_filtered'] = [
        'title' => $this->t('Cookieless Stats'),
        'severity' => self::severity('Info'),
        'value' => $this->t('Requests filtered in the last 7 days'),
        'description' => $filtered,
      ];
    }
    $error = $this->state->get('cookieless_stats.last_error');
    if (is_array($error) && (int) ($error['time'] ?? 0) > $now - 86400) {
      $requirements['cookieless_stats_error'] = [
        'title' => $this->t('Cookieless Stats'),
        'severity' => $warning,
        'value' => $this->t('Recording a hit failed recently.'),
        'description' => $this->t('@time: @class: @message', [
          '@time' => $this->dateFormatter->format((int) $error['time'], 'custom', 'Y-m-d H:i'),
          '@class' => (string) ($error['class'] ?? ''),
          '@message' => (string) ($error['message'] ?? ''),
        ]),
      ];
    }
    return $requirements;
  }

  /**
   * Returns a requirement severity for the running core version.
   *
   * @param string $name
   *   'Info' or 'Warning'.
   *
   * @return \Drupal\Core\Extension\Requirement\RequirementSeverity|int
   *   The enum case on Drupal 11.2 and later, the legacy constant before.
   */
  public static function severity(string $name): RequirementSeverity|int {
    if (class_exists(RequirementSeverity::class)) {
      return constant(RequirementSeverity::class . '::' . $name);
    }
    return constant('REQUIREMENT_' . strtoupper($name));
  }

  /**
   * Summarises the last 7 days of filtered requests by reason.
   *
   * @return string|null
   *   The summary, or NULL before update 10003 created the table.
   */
  protected function filteredSummary(): ?string {
    if (!$this->database->schema()->tableExists('cookieless_stats_rejected')) {
      return NULL;
    }
    $query = $this->database->select('cookieless_stats_rejected', 'r')
      ->condition('r.day', Range::addDays($this->today(), -6), '>=');
    $query->addField('r', 'reason');
    $query->addExpression('SUM([r].[count])', 'total');
    $query->groupBy('r.reason');
    $totals = $query->execute()->fetchAllKeyed();
    $labels = [
      'privacy' => fn(int $n) => $this->t('@n with a privacy signal', ['@n' => $n]),
      'ua' => fn(int $n) => $this->t('@n bot user agents', ['@n' => $n]),
      'headless' => fn(int $n) => $this->t('@n headless browsers', ['@n' => $n]),
      'headers' => fn(int $n) => $this->t('@n without normal browser headers', ['@n' => $n]),
      'flood' => fn(int $n) => $this->t('@n over the flood limit', ['@n' => $n]),
    ];
    $parts = [];
    foreach ($labels as $reason => $label) {
      $n = (int) ($totals[$reason] ?? 0);
      if ($n > 0) {
        $parts[] = (string) $label($n);
      }
    }
    return $parts ? implode(', ', $parts) . '.' : (string) $this->t('Nothing filtered.');
  }

  /**
   * Checks whether today's header rejections outnumber today's counted hits.
   *
   * At least 20 rejections are needed, so ordinary bot traffic on a quiet day
   * does not raise the warning.
   */
  protected function headersStripped(): bool {
    $schema = $this->database->schema();
    if (!$schema->tableExists('cookieless_stats_rejected') || !$schema->tableExists('cookieless_stats_hit')) {
      return FALSE;
    }
    $today = $this->today();
    $query = $this->database->select('cookieless_stats_rejected', 'r')
      ->condition('r.day', $today)
      ->condition('r.reason', 'headers');
    $query->addExpression('SUM([r].[count])', 'total');
    $rejected = (int) $query->execute()->fetchField();
    if ($rejected < 20) {
      return FALSE;
    }
    $hits = (int) $this->database->select('cookieless_stats_hit', 'h')
      ->condition('h.day', $today)
      ->countQuery()->execute()->fetchField();
    return $rejected > $hits;
  }

  /**
   * Returns today as a Ymd integer in the site time zone.
   */
  protected function today(): int {
    $tz = (string) $this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC';
    return Range::dayOf($this->time->getRequestTime(), $tz);
  }

}
