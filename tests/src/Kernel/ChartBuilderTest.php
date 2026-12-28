<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\cookieless_stats\ChartBuilder;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the server-side SVG chart builder.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class ChartBuilderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cookieless_stats', 'system'];

  /**
   * Renders a render array to a markup string.
   */
  protected function html(array $build): string {
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Returns the chart service.
   */
  protected function chart() {
    return $this->container->get('cookieless_stats.chart');
  }

  /**
   * An all-zero series renders without NAN/INF and with a usable max tick.
   */
  public function testLineAllZero(): void {
    $labels = ['2026-11-01', '2026-11-02', '2026-11-03'];
    $html = $this->html($this->chart()->line($labels, ['Visitors' => [0, 0, 0], 'Pageviews' => [0, 0, 0]], 'Visitors and pageviews'));
    $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])NAN(?![a-z-])/i', $html);
    $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])INF(?![a-z-])/i', $html);
    $this->assertStringContainsString('viewBox="0 0 880 170"', $html);
    $this->assertStringContainsString('>1</text>', $html);
  }

  /**
   * Single-point and empty series do not divide by zero.
   */
  public function testLineDegenerate(): void {
    $html = $this->html($this->chart()->line(['2026-11-01'], ['Visitors' => [5]], 'One'));
    $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])NAN(?![a-z-])/i', $html);
    $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])INF(?![a-z-])/i', $html);
    $html = $this->html($this->chart()->line([], ['Visitors' => []], 'None'));
    $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])NAN(?![a-z-])/i', $html);
    $this->assertStringContainsString('role="group"', $html);
  }

  /**
   * The highest value sits on the top of the plot area.
   */
  public function testLineTopPoint(): void {
    $build = $this->chart()->line(['a', 'b', 'c'], ['Visitors' => [0, 50, 100]], 'T');
    $this->assertEquals((string) ChartBuilder::PLOT_TOP, (string) end($build['#series'][0]['marks'])['cy']);
    $this->assertEquals((string) ChartBuilder::PLOT_BOTTOM, (string) $build['#series'][0]['marks'][0]['cy']);
  }

  /**
   * Axis ticks use nice numbers.
   */
  public function testLineTicks(): void {
    $build = $this->chart()->line(['a', 'b'], ['Visitors' => [10, 87]], 'T');
    $this->assertSame(['0', '20', '40', '60', '80', '100'], array_column($build['#ticks'], 'label'));
  }

  /**
   * Markup carries role, titles, data attributes and the data table.
   */
  public function testLineMarkup(): void {
    $labels = ['2026-11-01', '2026-11-02', '2026-11-03'];
    $html = $this->html($this->chart()->line($labels, ['Visitors' => [1, 120, 3], 'Pageviews' => [2, 4, 6]], 'Visitors and pageviews'));
    $this->assertStringContainsString('role="group"', $html);
    $this->assertStringContainsString('aria-label="Visitors and pageviews, 3 days, peak 120 on 2026-11-02"', $html);
    $this->assertSame(6, substr_count($html, '<title>'));
    $this->assertSame(6, substr_count($html, 'data-value='));
    $this->assertSame(6, substr_count($html, 'tabindex="0"'));
    $this->assertStringContainsString('<details', $html);
    $this->assertStringContainsString('Show data table', $html);
    $this->assertSame(1, substr_count($html, '<table'));
    preg_match('#<tbody>(.*?)</tbody>#s', $html, $m);
    $this->assertSame(3, substr_count($m[1], '<tr'));
  }

  /**
   * Every focusable mark is an image with a name inside a labeled group.
   *
   * An SVG with the img role would hide its marks from screen readers.
   */
  public function testMarksAreExposed(): void {
    $grid = array_fill(0, 7, array_fill(0, 24, 1));
    $devices = [['label' => 'Desktop', 'visits' => 3]];
    $charts = [
      'line' => [2, 'aria-label="a: Visitors 4"', $this->chart()->line(['a', 'b'], ['Visitors' => [4, 5]], 'Traffic')],
      'hbar' => [1, 'aria-label="Desktop: 3"', $this->chart()->hbar($devices, 'label', 'visits', 'Devices')],
      'heatmap' => [168, 'aria-label="Mon 00:00: 1"', $this->chart()->heatmap($grid, 'Hours')],
    ];
    foreach ($charts as $name => [$count, $label, $build]) {
      $html = $this->html($build);
      $this->assertMatchesRegularExpression('/<svg [^>]*role="group"/', $html, $name);
      $this->assertSame($count, substr_count($html, 'role="img"'), $name);
      $this->assertStringContainsString($label, $html, $name);
      // Axis text repeats what the marks say.
      $this->assertDoesNotMatchRegularExpression('/<text (?![^>]*aria-hidden="true")/', $html, $name);
      $this->assertMatchesRegularExpression('/<table[^>]* aria-label="(Traffic|Devices|Hours)"/', $html, $name);
    }
  }

  /**
   * Titles are escaped exactly once in the aria-label.
   */
  public function testAriaLabelEscapedOnce(): void {
    $html = $this->html($this->chart()->line(['a'], ['Visitors' => [1]], 'Visits & views'));
    $this->assertStringContainsString('aria-label="Visits &amp; views, 1 day, peak 1 on a"', $html);
    $this->assertStringNotContainsString('&amp;amp;', $html);
    $build = $this->chart()->line(['a'], ['Visitors' => [1]], 'T');
    $this->assertSame(['cookieless_stats/dashboard'], $build['#attached']['library']);
  }

  /**
   * X labels are thinned to about eight.
   */
  public function testLineThinsLabels(): void {
    $labels = array_map(fn($i) => "d$i", range(1, 90));
    $build = $this->chart()->line($labels, ['Visitors' => range(1, 90)], 'T');
    // The last label is always kept, so one more than the maximum can show.
    $this->assertLessThanOrEqual(ChartBuilder::MAX_X_LABELS + 1, count($build['#x_labels']));
    $this->assertLessThan(90, count($build['#x_labels']));
  }

  /**
   * Empty bar chart shows a message.
   */
  public function testHbarEmpty(): void {
    $html = $this->html($this->chart()->hbar([], 'dkey', 'pageviews', 'Top pages'));
    $this->assertStringContainsString('No data', $html);
    $build = $this->chart()->hbar([], 'dkey', 'pageviews', 'Top pages');
    $this->assertSame(['cookieless_stats/dashboard'], $build['#attached']['library']);
    $this->assertStringNotContainsString('<svg', $html);
  }

  /**
   * Bars render with marks, escaped labels and no NaN on zero values.
   */
  public function testHbarRows(): void {
    $rows = [
      ['dkey' => '/<b>x</b>', 'pageviews' => 10],
      ['dkey' => '/y', 'pageviews' => 0],
    ];
    $html = $this->html($this->chart()->hbar($rows, 'dkey', 'pageviews', 'Top pages'));
    $this->assertStringContainsString('role="group"', $html);
    $this->assertSame(2, substr_count($html, '<title>'));
    $this->assertStringNotContainsString('<b>', $html);
    $this->assertStringContainsString('<details', $html);
    $this->assertSame(1, substr_count($html, '<table'));
    preg_match('#<tbody>(.*?)</tbody>#s', $html, $m);
    $this->assertSame(2, substr_count($m[1], '<tr'));
    $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])NAN(?![a-z-])/i', $html);
    $html = $this->html($this->chart()->hbar([['dkey' => '/', 'pageviews' => 0]], 'dkey', 'pageviews', 'Zero'));
    $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])NAN(?![a-z-])/i', $html);

    $linked = $this->html($this->chart()->hbar([
      ['dkey' => 'desktop', 'pageviews' => 5, 'url' => '/admin/reports/cookieless-stats/device/desktop'],
    ], 'dkey', 'pageviews', 'Devices'));
    $this->assertStringContainsString('role="group"', $linked);
    $this->assertStringContainsString('class="cls-bar-link"', $linked);
    $this->assertStringNotContainsString('tabindex="0"', $linked);
  }

  /**
   * An all-zero heatmap has 168 cells and no NaN.
   */
  public function testHeatmapAllZero(): void {
    $grid = array_fill(0, 7, array_fill(0, 24, 0));
    $html = $this->html($this->chart()->heatmap($grid, 'Busiest hours'));
    $this->assertSame(168, substr_count($html, 'data-value='));
    $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])NAN(?![a-z-])/i', $html);
    $this->assertStringContainsString('role="group"', $html);
    $this->assertStringNotContainsString('cls-heat-1', $html);
    $this->assertStringContainsString('<details', $html);
    $this->assertSame(1, substr_count($html, '<table'));
    preg_match('#<tbody>(.*?)</tbody>#s', $html, $m);
    $this->assertSame(7, substr_count($m[1], '<tr'));
    $this->assertSame(25, preg_match_all('/<th[ >]/', $html));
    $build = $this->chart()->heatmap($grid, 'Busiest hours');
    $this->assertSame(['cookieless_stats/dashboard'], $build['#attached']['library']);
  }

  /**
   * Non-zero cells get quantile levels 1..5.
   */
  public function testHeatmapLevels(): void {
    $grid = array_fill(0, 7, array_fill(0, 24, 0));
    $n = 1;
    for ($d = 0; $d < 5; $d++) {
      for ($h = 0; $h < 10; $h++) {
        $grid[$d][$h] = $n++;
      }
    }
    $build = $this->chart()->heatmap($grid, 'H');
    $levels = array_unique(array_column($build['#cells'], 'level'));
    sort($levels);
    $this->assertSame([0, 1, 2, 3, 4, 5], $levels);
    $this->assertCount(168, $build['#cells']);
  }

}
