<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Builds render arrays for server-side SVG charts.
 *
 * All geometry is computed here; the Twig templates only print values.
 */
class ChartBuilder {

  use StringTranslationTrait;

  public const WIDTH = 640;
  public const LINE_WIDTH = 880;
  public const LINE_HEIGHT = 170;
  public const HBAR_WIDTH = 420;
  public const PLOT_LEFT = 40;
  public const PLOT_RIGHT = 864;
  public const PLOT_TOP = 12;
  public const PLOT_BOTTOM = 142;
  public const MAX_X_LABELS = 10;

  /**
   * Builds a line chart with a data table fallback.
   *
   * @param string[] $labels
   *   X axis labels, one per point.
   * @param array<string, int[]> $series
   *   Values keyed by series name; at most two series are styled.
   * @param string $title
   *   Chart title, also the start of the aria-label.
   */
  public function line(array $labels, array $series, string $title): array {
    $labels = array_values($labels);
    $count = count($labels);
    $max = 0;
    $peak_label = '';
    foreach ($series as $values) {
      foreach (array_values($values) as $i => $value) {
        if ($value > $max) {
          $max = $value;
          $peak_label = (string) ($labels[$i] ?? '');
        }
      }
    }
    $step = $this->niceStep($max);
    $top = $step * max(1, (int) ceil($max / $step));
    $height = self::PLOT_BOTTOM - self::PLOT_TOP;

    $ticks = [];
    for ($v = 0; $v <= $top; $v += $step) {
      $ticks[] = [
        'y' => $this->num(self::PLOT_BOTTOM - $v / $top * $height),
        'label' => (string) $v,
      ];
    }

    $built = [];
    $index = 0;
    foreach ($series as $name => $values) {
      $index++;
      $points = [];
      $marks = [];
      foreach (array_values($values) as $i => $value) {
        $x = $this->num($this->x($i, $count));
        $y = $this->num(self::PLOT_BOTTOM - $value / $top * $height);
        $points[] = "$x,$y";
        $label = (string) ($labels[$i] ?? '');
        $marks[] = [
          'cx' => $x,
          'cy' => $y,
          'label' => $label,
          'value' => $value,
          'text' => "$label: $name $value",
        ];
      }
      $built[] = [
        'class' => 'cls-series-' . min($index, 2),
        'name' => (string) $name,
        'points' => implode(' ', $points),
        'marks' => $marks,
      ];
    }

    $x_labels = [];
    $every = max(1, (int) ceil($count / self::MAX_X_LABELS));
    foreach ($labels as $i => $label) {
      if ($i % $every === 0) {
        $x_labels[] = ['x' => $this->num($this->x($i, $count)), 'text' => $label];
      }
    }

    $days = $this->formatPlural($count, '1 day', '@count days');
    $aria = $max > 0
      ? $this->t('@title, @days, peak @max on @label', [
        '@title' => $title,
        '@days' => $days,
        '@max' => $this->num($max),
        '@label' => $peak_label,
      ])
      : $this->t('@title, @days, no data', [
        '@title' => $title,
        '@days' => $days,
      ]);

    $header = [$this->t('Date')];
    $rows = [];
    foreach ($labels as $i => $label) {
      $rows[$i] = [$label];
    }
    foreach ($series as $name => $values) {
      $header[] = $name;
      foreach ($labels as $i => $label) {
        $rows[$i][] = array_values($values)[$i] ?? 0;
      }
    }

    return [
      '#theme' => 'cookieless_stats_line',
      '#attached' => ['library' => ['cookieless_stats/dashboard']],
      '#title' => $title,
      '#aria_label' => $aria,
      '#view_box' => '0 0 ' . self::LINE_WIDTH . ' ' . self::LINE_HEIGHT,
      '#plot_left' => self::PLOT_LEFT,
      '#plot_right' => self::PLOT_RIGHT,
      '#label_y' => self::LINE_HEIGHT - 6,
      '#ticks' => $ticks,
      '#x_labels' => $x_labels,
      '#series' => $built,
      '#table' => [
        '#type' => 'table',
        '#attributes' => ['aria-label' => $title],
        '#header' => $header,
        '#rows' => array_values($rows),
      ],
    ];
  }

  /**
   * Builds a horizontal bar chart.
   *
   * @param array[] $rows
   *   Rows, as returned by Report::top().
   * @param string $labelKey
   *   Row key holding the label.
   * @param string $valueKey
   *   Row key holding the numeric value.
   * @param string $title
   *   Chart title.
   */
  public function hbar(array $rows, string $labelKey, string $valueKey, string $title): array {
    $rows = array_values($rows);
    $max = 0;
    foreach ($rows as $row) {
      $max = max($max, (float) ($row[$valueKey] ?? 0));
    }
    $row_height = 28;
    $bar_left = 90;
    $bar_width = 270;
    $bars = [];
    $table_rows = [];
    foreach ($rows as $i => $row) {
      $label = (string) ($row[$labelKey] ?? '');
      $value = (float) ($row[$valueKey] ?? 0);
      $width = $max > 0 ? $value / $max * $bar_width : 0;
      $url_obj = ($row['url'] ?? NULL) instanceof Url ? $row['url'] : NULL;
      $url_str = $url_obj ? $url_obj->toString(TRUE)->getGeneratedUrl() : (is_string($row['url'] ?? NULL) ? $row['url'] : '');
      $bars[] = [
        'y' => $i * $row_height + 6,
        'text_y' => $i * $row_height + 19,
        'bar_x' => $bar_left,
        'width' => $this->num($width),
        'value_x' => $this->num($bar_left + $width + 6),
        'label' => $label,
        'short' => mb_strlen($label) > 14 ? mb_substr($label, 0, 13) . '…' : $label,
        'value' => $this->num($value),
        'text' => $label . ': ' . $this->num($value),
        'url' => $url_str,
      ];
      $label_cell = $url_obj
        ? ['data' => ['#type' => 'link', '#title' => $label, '#url' => $url_obj]]
        : $label;
      $table_rows[] = [$label_cell, $this->num($value)];
    }
    $aria = $rows
      ? $this->t('@title, @count items, highest @max', [
        '@title' => $title,
        '@count' => count($rows),
        '@max' => $this->num($max),
      ])
      : $title;
    return [
      '#theme' => 'cookieless_stats_hbar',
      '#attached' => ['library' => ['cookieless_stats/dashboard']],
      '#title' => $title,
      '#aria_label' => $aria,
      '#view_box' => '0 0 ' . self::HBAR_WIDTH . ' ' . max(1, count($rows) * $row_height),
      '#bars' => $bars,
      '#table' => [
        '#type' => 'table',
        '#attributes' => ['aria-label' => $title],
        '#header' => [$this->t('Label'), $this->t('Value')],
        '#rows' => $table_rows,
      ],
    ];
  }

  /**
   * Builds a 7x24 heatmap (Monday = row 0).
   *
   * @param int[][] $grid
   *   Counts as returned by Report::heatmap().
   * @param string $title
   *   Chart title.
   */
  public function heatmap(array $grid, string $title): array {
    $days = [
      $this->t('Mon'), $this->t('Tue'), $this->t('Wed'), $this->t('Thu'),
      $this->t('Fri'), $this->t('Sat'), $this->t('Sun'),
    ];
    $positive = [];
    foreach ($grid as $row) {
      foreach ($row as $value) {
        if ($value > 0) {
          $positive[] = $value;
        }
      }
    }
    sort($positive);
    $thresholds = [];
    $n = count($positive);
    for ($k = 1; $k <= 4; $k++) {
      $thresholds[] = $n ? $positive[(int) floor($k / 5 * $n)] : 0;
    }

    $left = 36;
    $top = 16;
    $cell_w = 25;
    $cell_h = 18;
    $cells = [];
    $peak = 0;
    $peak_text = '';
    for ($d = 0; $d < 7; $d++) {
      for ($h = 0; $h < 24; $h++) {
        $value = (int) ($grid[$d][$h] ?? 0);
        $level = 0;
        if ($value > 0) {
          $level = 1;
          foreach ($thresholds as $t) {
            if ($t <= $value) {
              $level++;
            }
          }
        }
        $label = $days[$d] . sprintf(' %02d:00', $h);
        if ($value > $peak) {
          $peak = $value;
          $peak_text = $label;
        }
        $cells[] = [
          'x' => $left + $h * $cell_w,
          'y' => $top + $d * $cell_h,
          'w' => $cell_w - 2,
          'h' => $cell_h - 2,
          'level' => $level,
          'label' => $label,
          'value' => $value,
          'text' => "$label: $value",
        ];
      }
    }
    $table_header = [$this->t('Day')];
    for ($h = 0; $h < 24; $h++) {
      $table_header[] = sprintf('%02d', $h);
    }
    $table_rows = [];
    foreach ($days as $d => $name) {
      $table_rows[] = array_merge([(string) $name], array_map('intval', array_slice($grid[$d] ?? array_fill(0, 24, 0), 0, 24)));
    }
    $day_labels = [];
    foreach ($days as $d => $name) {
      $day_labels[] = ['y' => $top + $d * $cell_h + 13, 'text' => $name];
    }
    $hour_labels = [];
    for ($h = 0; $h < 24; $h += 3) {
      $hour_labels[] = ['x' => $left + $h * $cell_w, 'text' => sprintf('%02d', $h)];
    }
    $aria = $peak > 0
      ? $this->t('@title, busiest @slot with @peak', [
        '@title' => $title,
        '@slot' => $peak_text,
        '@peak' => $peak,
      ])
      : $this->t('@title, no data', ['@title' => $title]);
    return [
      '#theme' => 'cookieless_stats_heatmap',
      '#attached' => ['library' => ['cookieless_stats/dashboard']],
      '#title' => $title,
      '#aria_label' => $aria,
      '#view_box' => '0 0 ' . self::WIDTH . ' ' . ($top + 7 * $cell_h),
      '#cells' => $cells,
      '#day_labels' => $day_labels,
      '#hour_labels' => $hour_labels,
      '#table' => [
        '#type' => 'table',
        '#attributes' => ['aria-label' => $title],
        '#header' => $table_header,
        '#rows' => $table_rows,
      ],
    ];
  }

  /**
   * X position of point $i out of $count.
   */
  protected function x(int $i, int $count): float {
    if ($count <= 1) {
      return (self::PLOT_LEFT + self::PLOT_RIGHT) / 2;
    }
    return self::PLOT_LEFT + $i * (self::PLOT_RIGHT - self::PLOT_LEFT) / ($count - 1);
  }

  /**
   * Smallest 1/2/5 x 10^n step giving at most five intervals up to $max.
   */
  protected function niceStep(int|float $max): int {
    $max = max(1, $max);
    $magnitude = 1;
    while (TRUE) {
      foreach ([1, 2, 5] as $m) {
        $step = $m * $magnitude;
        if (ceil($max / $step) <= 5) {
          return $step;
        }
      }
      $magnitude *= 10;
    }
  }

  /**
   * Formats a number as a plain decimal rounded to one place.
   */
  protected function num(int|float $value): string {
    $text = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    return ($text === '' || $text === '-0') ? '0' : $text;
  }

}
