<?php

namespace Drupal\Tests\cookieless_stats\Unit;

use Drupal\cookieless_stats\Range;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests day arithmetic and range parsing.
 */
#[Group('cookieless_stats')]
#[CoversClass(Range::class)]
class RangeTest extends UnitTestCase {

  /**
   * Fixed clock: 2026-11-15 12:00 UTC.
   */
  const NOW = 1794744000;

  /**
   * The day depends on the timezone [RF 5].
   */
  public function testDayOfUsesTimezone(): void {
    // 2025-11-15 01:00 Riga is 2025-11-14 23:00 UTC.
    $this->assertSame(20251115, Range::dayOf(1763161200, 'Europe/Riga'));
    $this->assertSame(20251114, Range::dayOf(1763161200, 'UTC'));
  }

  /**
   * Tests presets.
   */
  public function testPresets(): void {
    $range = Range::fromQuery(['range' => '7d'], self::NOW, 'UTC');
    $this->assertSame(20261109, $range->from);
    $this->assertSame(20261115, $range->to);
    $this->assertSame(7, $range->length());
    $this->assertCount(7, $range->days());

    $this->assertSame(30, Range::fromQuery(['range' => '30d'], self::NOW, 'UTC')->length());
    $this->assertSame(90, Range::fromQuery(['range' => '90d'], self::NOW, 'UTC')->length());
    $twelve = Range::fromQuery(['range' => '12m'], self::NOW, 'UTC');
    $this->assertSame(365, $twelve->length());
    $this->assertSame(20261115, $twelve->to);
  }

  /**
   * Tests explicit range.
   */
  public function testExplicitRange(): void {
    $range = Range::fromQuery(['from' => '2026-11-01', 'to' => '2026-11-10'], self::NOW, 'UTC');
    $this->assertSame(20261101, $range->from);
    $this->assertSame(20261110, $range->to);
  }

  /**
   * Tests reversed range is swapped.
   */
  public function testReversedRangeIsSwapped(): void {
    $range = Range::fromQuery(['from' => '2026-11-10', 'to' => '2026-11-01'], self::NOW, 'UTC');
    $this->assertSame(20261101, $range->from);
    $this->assertSame(20261110, $range->to);
  }

  /**
   * Only a custom range in the wrong order counts as reversed.
   */
  public function testIsReversed(): void {
    $this->assertTrue(Range::isReversed(['from' => '2026-11-10', 'to' => '2026-11-01']));
    $this->assertFalse(Range::isReversed(['from' => '2026-11-01', 'to' => '2026-11-10']));
    $this->assertFalse(Range::isReversed(['from' => '2026-11-01', 'to' => '2026-11-01']));
    $this->assertFalse(Range::isReversed(['from' => 'x', 'to' => '2026-11-01']));
    // Ignored dates are not swapped: a preset wins, too long falls back.
    $this->assertFalse(Range::isReversed(['range' => '7d', 'from' => '2026-11-10', 'to' => '2026-11-01']));
    $this->assertFalse(Range::isReversed(['from' => '2026-11-10', 'to' => '2020-11-01']));
    $this->assertFalse(Range::isReversed([]));
  }

  /**
   * Tests garbage falls back to default.
   */
  #[DataProvider('garbageProvider')]
  public function testGarbageFallsBackToDefault(array $query): void {
    $range = Range::fromQuery($query, self::NOW, 'UTC');
    $this->assertSame(30, $range->length());
    $this->assertSame(20261115, $range->to);
  }

  /**
   * Data provider.
   */
  public static function garbageProvider(): array {
    return [
      'empty' => [[]],
      'bad preset' => [['range' => 'forever']],
      'bad dates' => [['from' => 'nope', 'to' => '2026-11-01']],
      'impossible date' => [['from' => '2026-02-31', 'to' => '2026-03-01']],
      'array value' => [['range' => ['7d']]],
      'missing to' => [['from' => '2026-11-01']],
      'too long' => [['from' => '2020-01-01', 'to' => '2026-11-01']],
    ];
  }

  /**
   * Tests max span is inclusive.
   */
  public function testMaxSpanIsInclusive(): void {
    // 2024-11-14..2026-11-14 is exactly 731 days.
    $range = Range::fromQuery(['from' => '2024-11-14', 'to' => '2026-11-14'], self::NOW, 'UTC');
    $this->assertSame(731, $range->length());
    $this->assertSame(20241114, $range->from);
  }

  /**
   * Tests previous.
   */
  public function testPrevious(): void {
    $range = new Range(20261108, 20261114);
    $previous = $range->previous();
    $this->assertSame(20261101, $previous->from);
    $this->assertSame(20261107, $previous->to);
    $this->assertSame(7, $previous->length());
  }

  /**
   * Tests days across dst have no gaps or duplicates.
   */
  public function testDaysAcrossDstHaveNoGapsOrDuplicates(): void {
    // Europe/Riga leaves DST on 2026-10-25.
    $range = new Range(20261020, 20261030);
    $days = $range->days();
    $this->assertCount(11, $days);
    $this->assertSame(array_values(array_unique($days)), $days);
    $this->assertContains(20261025, $days);
    $this->assertSame(range(20261020, 20261030), $days);
  }

  /**
   * Days cross month and year boundaries correctly.
   */
  public function testDaysCrossMonthAndYear(): void {
    $this->assertSame([20261230, 20261231, 20270101], (new Range(20261230, 20270101))->days());
  }

  /**
   * Computes today in the given timezone.
   */
  public function testTodayHonorsTimezone(): void {
    // 2025-11-14 23:00 UTC is already the 15th in Riga.
    $range = Range::fromQuery(['range' => '7d'], 1763161200, 'Europe/Riga');
    $this->assertSame(20251115, $range->to);
  }

  /**
   * Active preset reflects valid presets, NULL for custom, and 30d fallback.
   */
  public function testActivePreset(): void {
    $this->assertSame('30d', Range::activePreset([]));
    $this->assertSame('7d', Range::activePreset(['range' => '7d']));
    $this->assertSame('12m', Range::activePreset(['range' => '12m']));
    $this->assertNull(Range::activePreset(['from' => '2026-11-01', 'to' => '2026-11-10']));
    $this->assertSame('30d', Range::activePreset(['range' => 'garbage']));
    $this->assertSame('30d', Range::activePreset(['from' => '2020-01-01', 'to' => '2026-11-01']));
  }

}
