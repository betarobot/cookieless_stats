<?php

namespace Drupal\cookieless_stats;

/**
 * An inclusive range of days, each stored as an integer YYYYMMDD.
 */
final class Range {

  /**
   * Presets selectable with the "range" query parameter, in days.
   */
  public const PRESETS = ['7d' => 7, '30d' => 30, '90d' => 90, '12m' => 365];

  /**
   * Default number of days when the query is missing or invalid.
   */
  public const DEFAULT_DAYS = 30;

  /**
   * Longest accepted custom range, in days.
   */
  public const MAX_DAYS = 731;

  /**
   * Constructs a range.
   *
   * @param int $from
   *   First day, YYYYMMDD.
   * @param int $to
   *   Last day, YYYYMMDD (inclusive).
   */
  public function __construct(public int $from, public int $to) {
  }

  /**
   * Returns the day of a timestamp in the given timezone as YYYYMMDD.
   */
  public static function dayOf(int $ts, string $tz): int {
    $date = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone($tz));
    return (int) $date->format('Ymd');
  }

  /**
   * Adds calendar days (negative to subtract) to a YYYYMMDD day.
   */
  public static function addDays(int $day, int $days): int {
    return self::toInt(self::toDate($day)->modify(sprintf('%+d days', $days)));
  }

  /**
   * Builds a range from request query parameters.
   *
   * Accepts "range" (7d, 30d, 90d, 12m) or "from" and "to" (Y-m-d). Anything
   * invalid falls back to the last 30 days ending today.
   */
  public static function fromQuery(array $query, int $now, string $tz): Range {
    $today = self::dayOf($now, $tz);

    $preset = $query['range'] ?? NULL;
    if (is_string($preset) && isset(self::PRESETS[$preset])) {
      return self::ending($today, self::PRESETS[$preset]);
    }

    $from = self::parseDate($query['from'] ?? NULL);
    $to = self::parseDate($query['to'] ?? NULL);
    if ($from !== NULL && $to !== NULL) {
      if ($from > $to) {
        [$from, $to] = [$to, $from];
      }
      $range = new Range(self::toInt($from), self::toInt($to));
      if ($range->length() <= self::MAX_DAYS) {
        return $range;
      }
    }

    return self::ending($today, self::DEFAULT_DAYS);
  }

  /**
   * Returns the preset key active for the given query parameters, or NULL.
   *
   * Returns NULL when a valid custom from/to date range is active, and '30d'
   * when the query falls back to the default 30-day range.
   */
  public static function activePreset(array $query): ?string {
    $preset = $query['range'] ?? NULL;
    if (is_string($preset) && isset(self::PRESETS[$preset])) {
      return $preset;
    }
    $from = self::parseDate($query['from'] ?? NULL);
    $to = self::parseDate($query['to'] ?? NULL);
    if ($from !== NULL && $to !== NULL) {
      if ($from > $to) {
        [$from, $to] = [$to, $from];
      }
      if ((new Range(self::toInt($from), self::toInt($to)))->length() <= self::MAX_DAYS) {
        return NULL;
      }
    }
    return '30d';
  }

  /**
   * Whether fromQuery() swaps the custom dates of these query parameters.
   */
  public static function isReversed(array $query): bool {
    $from = self::parseDate($query['from'] ?? NULL);
    $to = self::parseDate($query['to'] ?? NULL);
    return self::activePreset($query) === NULL && $from > $to;
  }

  /**
   * Returns the range of the same length immediately before this one.
   */
  public function previous(): Range {
    $length = $this->length();
    $start = self::toDate($this->from);
    return new Range(
      self::toInt($start->modify('-' . $length . ' days')),
      self::toInt($start->modify('-1 day')),
    );
  }

  /**
   * Returns the number of days in the range.
   */
  public function length(): int {
    return (int) self::toDate($this->from)->diff(self::toDate($this->to))->days + 1;
  }

  /**
   * Returns every day in the range, ascending, as YYYYMMDD integers.
   *
   * @return int[]
   *   The days.
   */
  public function days(): array {
    $days = [];
    $date = self::toDate($this->from);
    for ($i = $this->length(); $i > 0; $i--) {
      $days[] = self::toInt($date);
      $date = $date->modify('+1 day');
    }
    return $days;
  }

  /**
   * Builds a range of the given length ending on a day.
   */
  protected static function ending(int $last, int $length): Range {
    $first = self::toDate($last)->modify('-' . ($length - 1) . ' days');
    return new Range(self::toInt($first), $last);
  }

  /**
   * Parses a strict Y-m-d string, or returns NULL.
   */
  protected static function parseDate(mixed $value): ?\DateTimeImmutable {
    if (!is_string($value)) {
      return NULL;
    }
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
    $errors = \DateTimeImmutable::getLastErrors();
    if ($date === FALSE || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
      return NULL;
    }
    return $date;
  }

  /**
   * Converts a YYYYMMDD integer to a calendar date at midnight UTC.
   *
   * Calendar arithmetic is done in UTC so DST never skips or repeats a day.
   */
  protected static function toDate(int $day): \DateTimeImmutable {
    return new \DateTimeImmutable(sprintf('%08d', $day) . 'T000000', new \DateTimeZone('UTC'));
  }

  /**
   * Converts a date to a YYYYMMDD integer.
   */
  protected static function toInt(\DateTimeImmutable $date): int {
    return (int) $date->format('Ymd');
  }

}
