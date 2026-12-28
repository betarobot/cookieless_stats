<?php

namespace Drupal\cookieless_stats\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\cookieless_stats\ChartBuilder;
use Drupal\cookieless_stats\DomainResolver;
use Drupal\cookieless_stats\LabelResolver;
use Drupal\cookieless_stats\Range;
use Drupal\cookieless_stats\Report;
use Drupal\cookieless_stats\Rollup;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Dashboard, drill-down and node Stats tab.
 */
class DashboardController extends ControllerBase {

  use AutowireTrait;

  /**
   * Dimensions that can be drilled into.
   */
  public const DIMENSIONS = ['page', 'bundle', 'path', 'referrer', 'download', 'device', 'browser'];

  /**
   * Most items of a listing page that are looked up for its breakdown.
   */
  public const LISTING_LIMIT = 500;

  /**
   * Range and domain parameters of the current request, kept on links.
   */
  protected array $rangeQuery = [];

  /**
   * Active canonical host filter, or NULL for all domains.
   */
  protected ?string $activeHost = NULL;

  /**
   * Active range preset key ('7d', '30d', '90d', '12m'), or NULL if custom.
   */
  protected ?string $activePreset = '30d';

  /**
   * Whether the requested dates were in the wrong order and got swapped.
   */
  protected bool $datesSwapped = FALSE;

  /**
   * Constructs a DashboardController.
   */
  public function __construct(
    protected Report $report,
    protected ChartBuilder $chart,
    protected Rollup $rollup,
    protected LabelResolver $labels,
    protected TimeInterface $time,
    ConfigFactoryInterface $configFactory,
    protected Connection $database,
    protected DomainResolver $domains,
  ) {
    $this->configFactory = $configFactory;
  }

  /**
   * Site-wide dashboard.
   */
  public function overview(Request $request): array {
    $range = $this->prepare($request);
    $host = $this->activeHost;
    $totals = $this->report->totals($range, 'total', '', $host);

    $sections = [$this->trafficSection($range)];
    $top_urls = $this->report->top($range, 'path', 10, 'pageviews', NULL, NULL, $host);
    $landing_urls = $this->report->landings($range, NULL, NULL, 'path', $host);
    $exit_urls = $this->report->exits($range, NULL, 'path', $host);
    $path_pages = $this->report->pagesForPaths($range, array_merge(
      array_column($top_urls, 'dkey'),
      array_column($landing_urls, 'dkey'),
      array_column($exit_urls, 'dkey'),
    ), $host);

    $sections[] = $this->tableSection($this->t('Top URLs'), 'path', $top_urls, 'pageviews', $path_pages);
    $breakdown = $this->tableSection($this->t('Breakdown'), 'bundle', $this->report->top($range, 'bundle', 20, 'pageviews', NULL, NULL, $host), 'pageviews');
    $breakdown['help'] = $this->t('Traffic by content type, view, vocabulary, module, and custom page types.');
    $sections[] = $breakdown;
    if ($host === NULL) {
      $domain_rows = array_values(array_filter(
        $this->report->domains($range),
        fn(array $row) => $row['dkey'] !== '',
      ));
      if (count($domain_rows) > 1) {
        $sections[] = $this->domainsSection($domain_rows);
      }
    }
    $sections[] = $this->tableSection($this->t('Landing URLs'), 'path', $landing_urls, 'entries', $path_pages);
    $sections[] = $this->tableSection($this->t('Exit URLs'), 'path', $exit_urls, 'exits', $path_pages);
    $sections[] = $this->tableSection($this->t('Top referrers'), 'referrer', $this->report->top($range, 'referrer', 10, 'visits', NULL, NULL, $host), 'visits');
    $sections[] = $this->downloadSection($this->report->top($range, 'download', 20, 'pageviews', NULL, NULL, $host));
    $devices = $this->labels->annotate('device', $this->report->top($range, 'device', 10, 'visits', NULL, NULL, $host));
    foreach ($devices as &$row) {
      $row['url'] = $this->detailUrl('device', $row['dkey']);
    }
    unset($row);
    $sections[] = [
      'title' => $this->t('Devices'),
      'content' => $this->chart->hbar($devices, 'label', 'visits', (string) $this->t('Devices')),
    ];
    $browsers = $this->labels->annotate('browser', $this->report->top($range, 'browser', 10, 'visits', NULL, NULL, $host));
    foreach ($browsers as &$row) {
      $row['url'] = $this->detailUrl('browser', $row['dkey']);
    }
    unset($row);
    $sections[] = [
      'title' => $this->t('Browsers'),
      'content' => $this->chart->hbar($browsers, 'label', 'visits', (string) $this->t('Browsers')),
    ];
    $sections[] = $this->filteredSection($range);
    $sections[] = [
      'title' => $this->t('Pageviews by weekday and hour'),
      'content' => $this->chart->heatmap($this->report->heatmap($range, $host), (string) $this->t('Pageviews by weekday and hour')),
    ];

    return $this->build($range, $this->report->kpis($range, 'total', '', $totals, $host), $totals, $sections, 'cookieless_stats.dashboard', []);
  }

  /**
   * Drill-down of a page, bundle, path, referrer, download, device or browser.
   */
  public function detail(Request $request, string $dim, string $dkey = ''): array {
    if (!in_array($dim, self::DIMENSIONS, TRUE)) {
      throw new NotFoundHttpException();
    }
    $key_param = FALSE;
    if ($dkey === '') {
      $dkey = (string) $request->query->get('key', '');
      $key_param = TRUE;
    }
    if ($dkey === '') {
      throw new NotFoundHttpException();
    }
    $range = $this->prepare($request);
    $params = $key_param ? ['dim' => $dim] : ['dim' => $dim, 'dkey' => $dkey];
    $extra_query = $key_param ? ['key' => $dkey] : [];
    $build = $this->detailBuild($range, $dim, $dkey, 'cookieless_stats.detail', $params, $extra_query);
    $build['#title'] = $this->t('Stats: @label', ['@label' => $this->labels->label($dim, $dkey)]);
    return $build;
  }

  /**
   * Stats tab of a node.
   */
  public function node(Request $request, NodeInterface $node): array {
    $range = $this->prepare($request);
    $build = $this->detailBuild($range, 'page', 'node:' . $node->id(), 'cookieless_stats.node', ['node' => $node->id()]);
    $build['#title'] = $this->t('Stats: @label', ['@label' => $node->label()]);
    return $build;
  }

  /**
   * Resolves the range, domain filter and rolls up pending days before reading.
   */
  protected function prepare(Request $request): Range {
    $this->rollup->run(5);
    $query = $request->query->all();
    $this->datesSwapped = Range::isReversed($query);
    if ($this->datesSwapped) {
      [$query['from'], $query['to']] = [$query['to'], $query['from']];
    }
    $domain = DomainResolver::normalizeHost((string) $request->query->get('domain', ''));
    $this->activeHost = $domain !== '' ? $domain : NULL;
    $this->activePreset = Range::activePreset($query);
    $this->rangeQuery = array_intersect_key($query, array_flip(['range', 'from', 'to']));
    if ($this->activeHost !== NULL) {
      $this->rangeQuery['domain'] = $this->activeHost;
    }
    $tz = (string) $this->config('system.date')->get('timezone.default') ?: 'UTC';
    return Range::fromQuery($query, $this->time->getRequestTime(), $tz);
  }

  /**
   * Builds a filtered report.
   */
  protected function detailBuild(Range $range, string $dim, string $dkey, string $route, array $params, array $extra_query = []): array {
    $host = $this->activeHost;
    $totals = $this->report->totals($range, $dim, $dkey, $host);
    $sections = [$this->trafficSection($range, $dim, $dkey)];

    if (in_array($dim, ['page', 'bundle', 'path'], TRUE)) {
      $sections[] = [
        'title' => $this->t('Landings and exits'),
        'content' => [
          '#type' => 'table',
          '#header' => [$this->t('Landings'), $this->t('Exits')],
          '#rows' => [[$totals['entries'], $totals['exits']]],
        ],
      ];
    }

    // Page keys of views, modules and custom page types match by prefix;
    // node and term pages carry no bundle in their key and are looked up from
    // the bundle's entities.
    $keys = NULL;
    $prefix = NULL;
    $path_page = NULL;
    if ($dim === 'bundle') {
      [$btype, $bkey] = explode(':', $dkey, 2) + [1 => ''];
      if ($btype === 'view' && $bkey !== '') {
        $prefix = $dkey . ':';
      }
      elseif ($btype === 'route' && $bkey !== '') {
        $prefix = 'route:' . $bkey . '.';
      }
      elseif (in_array($btype, ['node', 'term'], TRUE)) {
        $keys = $this->bundlePageKeys($range, $dkey);
      }
      elseif ($btype !== '') {
        $prefix = $btype . ':';
      }
    }
    elseif ($dim === 'page') {
      $path_rows = $this->pagePaths($range, $dkey);
      if ($path_rows) {
        $section = $this->tableSection($this->t('Paths'), 'path', $path_rows, 'pageviews', array_fill_keys(array_column($path_rows, 'dkey'), $dkey));
        $section['help'] = $this->t('URL paths that reached this page.');
        $sections[] = $section;
      }
      // A category or a view listing: break it down by the items it lists.
      $items = $this->listingPageKeys($dkey);
      if ($items !== NULL) {
        $section = $this->tableSection($this->t('Listed items'), 'page', $this->report->top($range, 'page', 20, 'pageviews', NULL, $items, $host), 'pageviews');
        $section['help'] = $this->t('Pages of the items this page lists, such as the posts in a category.');
        $sections[] = $section;
      }
    }
    elseif ($dim === 'path' && $dkey !== '(other)') {
      $path_page = $this->report->pagesForPaths($range, [$dkey], $host)[$dkey] ?? NULL;
      if ($path_page !== NULL) {
        $items = $this->listingPageKeys($path_page);
        if ($items !== NULL) {
          $section = $this->tableSection($this->t('Listed items'), 'page', $this->report->top($range, 'page', 20, 'pageviews', NULL, $items, $host), 'pageviews');
          $section['help'] = $this->t('Pages of the items this page lists, such as the posts in a category.');
          $sections[] = $section;
        }
      }
    }
    if ($prefix !== NULL) {
      $bundle_urls = $this->report->pathsForPagePrefix($range, $prefix, 20, $host);
      if ($bundle_urls) {
        $bundle_url_pages = $this->report->pagesForPaths($range, array_column($bundle_urls, 'dkey'), $host);
        $sections[] = $this->tableSection($this->t('Top URLs'), 'path', $bundle_urls, 'pageviews', $bundle_url_pages);
      }
    }
    if ($prefix !== NULL || $keys !== NULL) {
      $sections[] = $this->tableSection($this->t('Top pages'), 'page', $this->report->top($range, 'page', 10, 'pageviews', $prefix, $keys, $host), 'pageviews');
      $sections[] = $this->tableSection($this->t('Landing pages'), 'page', $this->report->landings($range, $prefix, $keys, 'page', $host), 'entries');
    }
    // A vocabulary also rolls up the content tagged with any of its terms.
    if ($dim === 'bundle' && str_starts_with($dkey, 'term:')) {
      $vid = substr($dkey, 5);
      $tagged = $vid !== '' ? $this->vocabularyTaggedPageKeys($vid) : NULL;
      if ($tagged !== NULL) {
        $section = $this->tableSection($this->t('Tagged content'), 'page', $this->report->top($range, 'page', 20, 'pageviews', NULL, $tagged, $host), 'pageviews');
        $section['help'] = $this->t('Pages of the content tagged with any term of this vocabulary.');
        $sections[] = $section;
      }
    }
    $filtered = $dim === 'page' ? ($this->report->filtered($range, [$dkey], 0, $host)[$dkey] ?? 0) : NULL;
    if ($filtered) {
      $sections[] = $this->filteredReasonsSection($this->report->filteredByReason($range, $dkey, $host));
    }
    return $this->build(
      $range,
      $this->report->kpis($range, $dim, $dkey, $totals, $host),
      $totals,
      $sections,
      $route,
      $params,
      $filtered,
      $this->detailContext($dim, $dkey, $path_page),
      $extra_query,
      $dim === 'download',
    );
  }

  /**
   * Returns the top URL paths recorded for one page key.
   */
  protected function pagePaths(Range $range, string $dkey): array {
    $prefix = $dkey . '|';
    $rows = $this->report->top($range, 'page_path', 20, 'pageviews', $prefix, NULL, $this->activeHost);
    $len = strlen($prefix);
    foreach ($rows as &$row) {
      $row['dkey'] = substr($row['dkey'], $len);
    }
    unset($row);
    return array_values(array_filter($rows, fn(array $row) => $row['dkey'] !== ''));
  }

  /**
   * Builds the context bar shown at the top of a detail page.
   */
  protected function detailContext(string $dim, string $dkey, ?string $path_page = NULL): array {
    $info = $this->labels->describe($dim, $dkey, $path_page);
    $items = [
      'back' => [
        '#type' => 'link',
        '#title' => $this->t('← Overview'),
        '#url' => Url::fromRoute('cookieless_stats.dashboard', [], ['query' => $this->rangeQuery]),
        '#attributes' => ['class' => ['cls-context__back']],
      ],
    ];
    if ($info['kind'] !== '') {
      $items['kind'] = [
        '#type' => 'inline_template',
        '#template' => '<span class="cls-kind">{{ kind }}</span>',
        '#context' => ['kind' => $info['kind']],
      ];
    }
    if (!empty($info['page']) && $info['page_label'] !== '') {
      $items['page'] = [
        '#type' => 'link',
        '#title' => $info['page_label'],
        '#url' => $this->detailUrl('page', $info['page']),
        '#attributes' => ['class' => ['cls-context__link']],
      ];
    }
    if ($info['detail'] !== '') {
      $items['detail'] = [
        '#type' => 'inline_template',
        '#template' => '<span class="cls-context__detail">{{ detail }}</span>',
        '#context' => ['detail' => $info['detail']],
      ];
    }
    if ($info['bundle'] !== NULL) {
      $items['bundle'] = [
        '#type' => 'link',
        '#title' => $this->labels->label('bundle', $info['bundle']),
        '#url' => $this->detailUrl('bundle', $info['bundle']),
        '#attributes' => ['class' => ['cls-context__link']],
      ];
    }
    if ($info['url'] instanceof Url) {
      $items['open'] = [
        '#type' => 'link',
        '#title' => $this->t('Open ↗'),
        '#url' => $info['url'],
        '#attributes' => [
          'class' => ['cls-context__link'],
          'aria-label' => $this->t('Open @label', ['@label' => $info['label']]),
        ],
      ];
    }
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['cls-context']],
      'items' => $items,
    ];
  }

  /**
   * Builds the filtered requests breakdown by reason for a page.
   */
  protected function filteredReasonsSection(array $reasons): array {
    $max = max(array_merge([0], array_values($reasons)));
    $labels = [
      'ua' => $this->t('Bot user agent'),
      'headless' => $this->t('Headless browser'),
      'headers' => $this->t('Missing browser headers'),
      'flood' => $this->t('Flood limit'),
    ];
    $table_rows = [];
    foreach ($reasons as $reason => $count) {
      $table_rows[] = [
        $labels[$reason] ?? $reason,
        $count,
        $this->barCell($count, $max),
      ];
    }
    return [
      'title' => $this->t('Filtered requests by reason'),
      'content' => [
        '#type' => 'table',
        '#header' => [$this->t('Reason'), $this->filteredHeader(), $this->barHeader()],
        '#rows' => $table_rows,
        '#empty' => $this->t('Nothing filtered'),
      ],
    ];
  }

  /**
   * Returns the page keys of active entities in a node or term bundle.
   *
   * Intersects recorded page keys in the range with the bundle's entities so
   * large sites never load hundreds of thousands of unviewed entity IDs.
   *
   * @return string[]|null
   *   The keys, or NULL when the bundle key is of another kind.
   */
  protected function bundlePageKeys(Range $range, string $dkey): ?array {
    [$type, $bundle] = explode(':', $dkey, 2) + [1 => ''];
    $map = [
      'node' => ['node', 'type', 'nid'],
      'term' => ['taxonomy_term', 'vid', 'tid'],
    ];
    if ($bundle === '' || !isset($map[$type]) || !$this->entityTypeManager()->hasDefinition($map[$type][0])) {
      return NULL;
    }
    [$entity_type, $bundle_field, $id_field] = $map[$type];
    $candidates = $this->recordedEntityIds($range, $type);
    if (!$candidates) {
      return [];
    }
    $storage = $this->entityTypeManager()->getStorage($entity_type);
    $matched = [];
    foreach (array_chunk($candidates, Report::KEY_CHUNK) as $chunk) {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition($bundle_field, $bundle)
        ->condition($id_field, $chunk, 'IN')
        ->execute();
      foreach ($ids as $id) {
        $matched[(int) $id] = $type . ':' . (int) $id;
      }
    }
    return array_values($matched);
  }

  /**
   * Returns distinct numeric entity IDs recorded for a page type in a range.
   *
   * @return int[]
   *   Candidate entity IDs from stored daily rows and raw hits.
   */
  protected function recordedEntityIds(Range $range, string $type): array {
    $ids = [];
    $prefix = $type . ':';
    $prefix_len = strlen($prefix);

    $daily = $this->database->select('cookieless_stats_daily', 'd')
      ->fields('d', ['dkey'])
      ->distinct()
      ->condition('d.dim', 'page')
      ->condition('d.day', [$range->from, $range->to], 'BETWEEN')
      ->condition('d.dkey', $this->database->escapeLike($prefix) . '%', 'LIKE');
    if ($this->activeHost !== NULL) {
      $daily->condition('d.host', $this->activeHost);
    }
    foreach ($daily->execute()->fetchCol() as $dkey) {
      $raw_id = substr((string) $dkey, $prefix_len);
      if (ctype_digit($raw_id)) {
        $ids[(int) $raw_id] = (int) $raw_id;
      }
    }

    $hits = $this->database->select('cookieless_stats_hit', 'h')
      ->fields('h', ['pkey'])
      ->distinct()
      ->condition('h.day', [$range->from, $range->to], 'BETWEEN')
      ->condition('h.type', $type);
    if ($this->activeHost !== NULL) {
      $hits->condition('h.host', $this->activeHost);
    }
    foreach ($hits->execute()->fetchCol() as $pkey) {
      $raw_id = (string) $pkey;
      if (ctype_digit($raw_id)) {
        $ids[(int) $raw_id] = (int) $raw_id;
      }
    }

    return array_values($ids);
  }

  /**
   * Returns the page keys of the items a category or view page lists.
   *
   * A term page lists the content tagged with the term. A view page is run
   * with its stored arguments, up to LISTING_LIMIT results.
   *
   * @return string[]|null
   *   The keys, or NULL when the page is not a listing.
   */
  protected function listingPageKeys(string $dkey): ?array {
    [$type, $key] = explode(':', $dkey, 2) + [1 => ''];
    if ($type === 'term' && ctype_digit($key)) {
      return $this->taggedPageKeys([(int) $key]);
    }
    if ($type !== 'view' || !$this->entityTypeManager()->hasDefinition('view')) {
      return NULL;
    }
    [$view_id, $display_id, $args] = explode(':', $key, 3) + [1 => '', 2 => ''];
    $config = $this->entityTypeManager()->getStorage('view')->load($view_id);
    if (!$config) {
      return NULL;
    }
    $view = $config->getExecutable();
    try {
      if (!$view->setDisplay($display_id) || !$view->access($display_id)) {
        return NULL;
      }
      $view->setArguments($args === '' ? [] : explode('/', $args));
      $view->setItemsPerPage(self::LISTING_LIMIT);
      $view->setOffset(0);
      $view->execute();
      $keys = [];
      foreach ($view->result as $row) {
        $entity = $row->_entity;
        $prefix = match ($entity instanceof EntityInterface ? $entity->getEntityTypeId() : NULL) {
          'node' => 'node:',
          'taxonomy_term' => 'term:',
          default => NULL,
        };
        if ($prefix !== NULL) {
          $keys[] = $prefix . $entity->id();
        }
      }
      return $keys;
    }
    catch (\Exception) {
      // A broken view must not break the report.
      return NULL;
    }
    finally {
      $view->destroy();
    }
  }

  /**
   * Returns the page keys of the content tagged with any of the given terms.
   *
   * Read from core's taxonomy index, which holds published content only.
   *
   * @param int[] $tids
   *   The term ids.
   *
   * @return string[]|null
   *   Up to LISTING_LIMIT keys, most recently tagged first, or NULL without
   *   the taxonomy index.
   */
  protected function taggedPageKeys(array $tids): ?array {
    if (!$tids || !$this->database->schema()->tableExists('taxonomy_index')) {
      return $tids ? NULL : [];
    }
    $latest = [];
    foreach (array_chunk(array_values(array_unique($tids)), Report::KEY_CHUNK) as $chunk) {
      $query = $this->database->select('taxonomy_index', 'ti')
        ->condition('ti.tid', $chunk, 'IN')
        ->groupBy('ti.nid')
        ->range(0, self::LISTING_LIMIT);
      $query->addField('ti', 'nid');
      $query->addExpression('MAX(ti.created)', 'latest');
      $query->orderBy('latest', 'DESC');
      foreach ($query->execute() as $row) {
        $nid = (int) $row->nid;
        $ts = (int) $row->latest;
        if (!isset($latest[$nid]) || $ts > $latest[$nid]) {
          $latest[$nid] = $ts;
        }
      }
    }
    arsort($latest);
    $nids = array_slice(array_keys($latest), 0, self::LISTING_LIMIT);
    return array_map(fn($nid) => 'node:' . $nid, $nids);
  }

  /**
   * Returns the page keys of content tagged with any term of a vocabulary.
   *
   * @return string[]|null
   *   Up to LISTING_LIMIT keys, most recently tagged first, or NULL when the
   *   vocabulary has no terms or the taxonomy index is unavailable.
   */
  protected function vocabularyTaggedPageKeys(string $vid): ?array {
    $schema = $this->database->schema();
    if (!$schema->tableExists('taxonomy_index') || !$schema->tableExists('taxonomy_term_field_data')) {
      return NULL;
    }
    $has_terms = (bool) $this->database->select('taxonomy_term_field_data', 'td')
      ->fields('td', ['tid'])
      ->condition('td.vid', $vid)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if (!$has_terms) {
      return NULL;
    }
    $query = $this->database->select('taxonomy_index', 'ti');
    $query->innerJoin('taxonomy_term_field_data', 'td', 'td.tid = ti.tid');
    $query->condition('td.vid', $vid)
      ->groupBy('ti.nid')
      ->range(0, self::LISTING_LIMIT);
    $query->addField('ti', 'nid');
    $query->addExpression('MAX(ti.created)', 'latest');
    $query->orderBy('latest', 'DESC');
    $nids = $query->execute()->fetchCol();
    return array_map(fn($nid) => 'node:' . (int) $nid, $nids);
  }

  /**
   * Builds the line chart section.
   */
  protected function trafficSection(Range $range, string $dim = 'total', string $dkey = ''): array {
    $series = $this->report->series($range, $dim, $dkey, $this->activeHost);
    $visitors = (string) $this->t('Visitors');
    $second = $dim === 'download' ? (string) $this->t('Downloads') : (string) $this->t('Pageviews');
    $chart_title = $dim === 'download'
      ? (string) $this->t('Visitors and downloads')
      : (string) $this->t('Visitors and pageviews');
    return [
      'title' => $this->t('Traffic'),
      'content' => $this->chart->line(
        $series['labels'],
        [$visitors => $series['visitors'], $second => $series['pageviews']],
        $chart_title,
      ),
    ];
  }

  /**
   * Builds a titled table of top rows with normalized columns and inline bars.
   *
   * Every traffic table shares the same structure: item + primary metric +
   * visits + visitors + inline bar.
   *
   * @param string $title
   *   The section title.
   * @param string $dim
   *   The dimension of the rows, for label resolution.
   * @param array[] $rows
   *   Rows as returned by Report::top().
   * @param string $metric
   *   The metric that is shown as the bar (pageviews, visits, entries, exits).
   * @param string[] $path_pages
   *   Optional map of path => page key for resolving path titles and kinds.
   */
  protected function tableSection($title, string $dim, array $rows, string $metric, array $path_pages = []): array {
    $rows = $this->labels->annotate($dim, $rows, $path_pages);
    $max = max(array_merge([0], array_column($rows, $metric)));
    $primary = in_array($metric, ['entries', 'exits'], TRUE) ? $metric : 'pageviews';
    $table_rows = [];
    foreach ($rows as $row) {
      $table_rows[] = [
        $this->labelCell($row, $dim),
        $row[$primary],
        $row['visits'],
        $row['visitors'],
        $this->barCell($row[$metric], $max),
      ];
    }
    $first = match ($dim) {
      'path' => $this->t('URL'),
      'referrer' => $this->t('Referrer'),
      default => $this->t('Name'),
    };
    $header = [
      $first,
      $primary === 'pageviews' ? $this->viewsHeader() : $this->metricTitle($primary),
      $this->t('Visits'),
      $this->t('Visitors'),
      $this->barHeader(),
    ];
    return [
      'title' => $title,
      'content' => [
        '#type' => 'table',
        '#header' => $header,
        '#rows' => $table_rows,
        '#empty' => $this->t('No data'),
      ],
    ];
  }

  /**
   * Builds the table of domains on multi-domain sites.
   */
  protected function domainsSection(array $rows): array {
    $max = max(array_merge([0], array_column($rows, 'pageviews')));
    $range_only = array_diff_key($this->rangeQuery, ['domain' => TRUE]);
    $table_rows = [];
    foreach ($rows as $row) {
      $host = $row['dkey'];
      $label = $this->domains->label($host);
      $cell = [
        'link' => [
          '#type' => 'link',
          '#title' => $label,
          '#url' => Url::fromRoute('cookieless_stats.dashboard', [], ['query' => $range_only + ['domain' => $host]]),
        ],
      ];
      if ($label !== $host) {
        $cell['sub'] = [
          '#type' => 'inline_template',
          '#template' => '<span class="cls-sub">{{ host }}</span>',
          '#context' => ['host' => $host],
        ];
      }
      $table_rows[] = [
        ['data' => $cell],
        $row['pageviews'],
        $row['visits'],
        $row['visitors'],
        $this->barCell($row['pageviews'], $max),
      ];
    }
    return [
      'title' => $this->t('Domains'),
      'content' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Domain'),
          $this->viewsHeader(),
          $this->t('Visits'),
          $this->t('Visitors'),
          $this->barHeader(),
        ],
        '#rows' => $table_rows,
        '#empty' => $this->t('No data'),
      ],
    ];
  }

  /**
   * Builds the table of pages with the most filtered bot requests.
   */
  protected function filteredSection(Range $range): array {
    $host = $this->activeHost;
    $filtered = $this->report->filtered($range, NULL, 10, $host);
    $views = array_column($this->report->top($range, 'page', count($filtered), 'pageviews', NULL, array_keys($filtered), $host), 'pageviews', 'dkey');
    $rows = [];
    foreach ($filtered as $dkey => $count) {
      $rows[] = ['dkey' => (string) $dkey, 'filtered' => $count, 'pageviews' => (int) ($views[$dkey] ?? 0)];
    }
    $rows = $this->labels->annotate('page', $rows);
    $max = max(array_merge([0], array_values($filtered)));
    $table_rows = [];
    foreach ($rows as $row) {
      $table_rows[] = [
        $this->labelCell($row, 'page'),
        $row['filtered'],
        $row['pageviews'],
        $this->barCell($row['filtered'], $max),
      ];
    }
    return [
      'title' => $this->t('Most filtered pages'),
      'help' => $this->t('Requests rejected as bots: bot user agents, headless browsers, missing browser headers and the flood limit. Views count people only.'),
      'content' => [
        '#type' => 'table',
        '#header' => [$this->t('Name'), $this->filteredHeader(), $this->viewsHeader(), $this->barHeader()],
        '#rows' => $table_rows,
        '#empty' => $this->t('Nothing filtered'),
      ],
    ];
  }

  /**
   * Returns the header cell of the filtered column.
   */
  protected function filteredHeader(): array {
    return ['data' => $this->t('Filtered'), 'title' => $this->t('Requests rejected as bots')];
  }

  /**
   * Builds the downloads table: clicks on links to tracked file types.
   *
   * @param array[] $rows
   *   Rows of the download dimension, where pageviews holds the downloads.
   */
  protected function downloadSection(array $rows): array {
    $rows = $this->labels->annotate('download', $rows);
    $max = max(array_merge([0], array_column($rows, 'pageviews')));
    $table_rows = [];
    foreach ($rows as $row) {
      $table_rows[] = [
        $this->labelCell($row, 'download'),
        $row['pageviews'],
        $row['visitors'],
        $this->barCell($row['pageviews'], $max),
      ];
    }
    return [
      'title' => $this->t('Downloads'),
      'help' => $this->t('Clicks on links to tracked file types. Downloads started another way, such as app updates or a copied link, are not counted.'),
      'content' => [
        '#type' => 'table',
        '#header' => [$this->t('File'), $this->t('Downloads'), $this->t('Visitors'), $this->barHeader()],
        '#rows' => $table_rows,
        '#empty' => $this->t('No downloads'),
      ],
    ];
  }

  /**
   * Returns the short pageviews column header, with the full name on hover.
   */
  protected function viewsHeader(): array {
    return ['data' => $this->t('Views'), 'title' => $this->t('Pageviews')];
  }

  /**
   * Returns the column title of a metric.
   */
  protected function metricTitle(string $metric) {
    return match ($metric) {
      'entries' => $this->t('Landings'),
      'exits' => $this->t('Exits'),
      'visits' => $this->t('Visits'),
      default => $this->t('Pageviews'),
    };
  }

  /**
   * Builds the label cell of a row.
   *
   * Every drillable dimension opens its own stats, with a second link to the
   * page or file itself when it has a URL, and its kind beside the name.
   */
  protected function labelCell(array $row, string $dim): array|string {
    if (in_array($dim, self::DIMENSIONS, TRUE)) {
      $data = [
        'stats' => ['#type' => 'link', '#title' => $row['label'], '#url' => $this->detailUrl($dim, $row['dkey'])],
      ];
      if ($row['url'] instanceof Url) {
        $data['open'] = [
          '#type' => 'link',
          '#title' => '↗',
          '#url' => $row['url'],
          '#prefix' => ' ',
          '#attributes' => [
            'class' => ['cls-open'],
            'title' => $this->t('Open the page'),
            'aria-label' => $this->t('Open @label', ['@label' => $row['label']]),
          ],
        ];
      }
      if (($row['kind'] ?? '') !== '') {
        $data['kind'] = [
          '#type' => 'inline_template',
          '#template' => ' <span class="cls-kind">{{ kind }}</span>',
          '#context' => ['kind' => $row['kind']],
        ];
      }
      if (($row['subtitle'] ?? '') !== '') {
        $data['subtitle'] = [
          '#type' => 'inline_template',
          '#template' => '<span class="cls-sub">{{ subtitle }}</span>',
          '#context' => ['subtitle' => $row['subtitle']],
        ];
      }
      return ['data' => $data];
    }
    if ($row['url'] instanceof Url) {
      return ['data' => ['#type' => 'link', '#title' => $row['label'], '#url' => $row['url']]];
    }
    return $row['label'];
  }

  /**
   * Builds a drill-down link that keeps the selected date range.
   *
   * Keys starting with a slash (paths and local downloads) are passed in the
   * query string so web servers never collapse leading slashes or reject
   * encoded slashes in path segments.
   */
  protected function detailUrl(string $dim, string $dkey): Url {
    if (str_starts_with($dkey, '/')) {
      return Url::fromRoute('cookieless_stats.detail', ['dim' => $dim], ['query' => ['key' => $dkey] + $this->rangeQuery]);
    }
    return Url::fromRoute('cookieless_stats.detail', ['dim' => $dim, 'dkey' => $dkey], ['query' => $this->rangeQuery]);
  }

  /**
   * Returns the header of the bar column, for screen readers only.
   */
  protected function barHeader(): array {
    return [
      'class' => ['cls-bar-cell'],
      'data' => [
        '#type' => 'inline_template',
        '#template' => '<span class="visually-hidden">{{ label }}</span>',
        '#context' => ['label' => $this->t('Compared with the highest')],
      ],
    ];
  }

  /**
   * Builds an inline bar cell.
   */
  protected function barCell(int $value, int $max): array {
    return [
      'class' => ['cls-bar-cell'],
      'data' => [
        '#type' => 'inline_template',
        '#template' => '<span class="cls-inline-bar" style="width: {{ pct }}%" aria-hidden="true"></span><span class="visually-hidden">{{ pct }}%</span>',
        '#context' => ['pct' => $max > 0 ? (int) round($value / $max * 100) : 0],
      ],
    ];
  }

  /**
   * Assembles the page.
   */
  protected function build(Range $range, array $kpis, array $totals, array $sections, string $route, array $params, ?int $filtered = NULL, array $context = [], array $extra_query = [], bool $download = FALSE): array {
    $tiles = [];
    $labels = $download
      ? [
        'visitors' => $this->t('Visitors'),
        'pageviews' => $this->t('Downloads'),
      ]
      : [
        'visitors' => $this->t('Visitors'),
        'visits' => $this->t('Visits'),
        'pageviews' => $this->t('Pageviews'),
        'pages_per_visit' => $this->t('Pages/visit'),
      ];
    foreach ($labels as $key => $label) {
      $change = $kpis[$key]['change'];
      $tiles[] = [
        'label' => $label,
        'value' => $kpis[$key]['value'],
        'change' => $change === NULL ? $this->t('n/a') : sprintf('%+.1f%%', $change),
        'change_class' => $change === NULL || $change == 0 ? '' : ($change > 0 ? 'is-up' : 'is-down'),
        'description' => $key === 'visitors' ? $this->t('Sum of daily unique visitors (visitor-days).') : '',
      ];
    }
    if ($filtered !== NULL) {
      $tiles[] = [
        'label' => $this->t('Filtered'),
        'value' => $filtered,
        'change' => '',
        'change_class' => '',
        'description' => $this->t('Requests rejected as bots, not counted in the figures above.'),
      ];
    }
    // Name each table after its section. Charts name their own data table.
    foreach ($sections as &$section) {
      if (($section['content']['#type'] ?? '') === 'table') {
        $section['content']['#attributes']['aria-label'] = $section['title'];
      }
    }
    unset($section);
    return [
      '#theme' => 'cookieless_stats_dashboard',
      '#context' => $context,
      '#picker' => $this->picker($range, $route, $params, $extra_query),
      '#kpis' => $tiles,
      '#kpi_help' => $this->t('Visitors = sum of daily unique visitors (visitor-days); the same person on two days counts twice.'),
      '#empty' => $totals['pageviews'] === 0,
      '#sections' => $sections,
      '#attached' => ['library' => ['cookieless_stats/dashboard']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Builds the range picker, custom date form, and multi-domain switcher.
   */
  protected function picker(Range $range, string $route, array $params, array $extra_query = []): array {
    $domain_query = $this->activeHost !== NULL ? ['domain' => $this->activeHost] : [];
    $links = [];
    foreach (array_keys(Range::PRESETS) as $preset) {
      $is_active = $this->activePreset === $preset;
      $links[] = [
        '#type' => 'link',
        '#title' => $preset,
        '#url' => Url::fromRoute($route, $params, ['query' => $extra_query + $domain_query + ['range' => $preset]]),
        '#attributes' => $is_active ? ['class' => ['is-active'], 'aria-current' => 'true'] : [],
      ];
    }
    $picker = [
      '#type' => 'container',
      '#attributes' => ['class' => ['cls-picker']],
      'presets' => [
        '#theme' => 'item_list',
        '#items' => $links,
        '#attributes' => ['role' => 'list'],
      ],
      'custom' => [
        '#type' => 'inline_template',
        '#template' => '<form method="get" action="{{ action }}">{% for name, value in extra %}<input type="hidden" name="{{ name }}" value="{{ value }}">{% endfor %}<label for="cls-range-from">{{ from_label }} <input id="cls-range-from" type="date" name="from" value="{{ from }}" required></label> <label for="cls-range-to">{{ to_label }} <input id="cls-range-to" type="date" name="to" value="{{ to }}" required></label> <input type="submit" class="button button--small" value="{{ apply }}"></form>',
        '#context' => [
          'action' => Url::fromRoute($route, $params)->toString(TRUE)->getGeneratedUrl(),
          'extra' => $extra_query + $domain_query,
          'from_label' => $this->t('From'),
          'to_label' => $this->t('To'),
          'apply' => $this->t('Apply'),
          'from' => $this->isoDate($range->from),
          'to' => $this->isoDate($range->to),
        ],
      ],
    ];
    if ($this->datesSwapped) {
      $picker['note'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The start date was after the end date, so the two were swapped.'),
        '#attributes' => ['class' => ['cls-note'], 'role' => 'status'],
      ];
    }
    $domains = $this->domainSwitcher($range, $route, $params, $extra_query);
    if ($domains) {
      $picker['domains'] = $domains;
    }
    return $picker;
  }

  /**
   * Builds the domain switcher when multiple domains exist or one is active.
   */
  protected function domainSwitcher(Range $range, string $route, array $params, array $extra_query): array {
    $options = $this->domains->configuredDomains();
    foreach ($this->report->domains($range) as $row) {
      if ($row['dkey'] !== '' && !isset($options[$row['dkey']])) {
        $options[$row['dkey']] = $this->domains->label($row['dkey']);
      }
    }
    if ($this->activeHost !== NULL && !isset($options[$this->activeHost])) {
      $options[$this->activeHost] = $this->domains->label($this->activeHost);
    }
    if (count($options) < 2 && $this->activeHost === NULL) {
      return [];
    }
    $range_only = array_diff_key($this->rangeQuery, ['domain' => TRUE]);
    $items = [
      [
        '#type' => 'link',
        '#title' => $this->t('All domains'),
        '#url' => Url::fromRoute($route, $params, ['query' => $extra_query + $range_only]),
        '#attributes' => $this->activeHost === NULL ? ['class' => ['is-active'], 'aria-current' => 'true'] : [],
      ],
    ];
    foreach ($options as $host => $label) {
      $attrs = $this->activeHost === $host ? ['class' => ['is-active'], 'aria-current' => 'true'] : [];
      if ($label !== $host) {
        $attrs['title'] = $host;
      }
      $items[] = [
        '#type' => 'link',
        '#title' => $label,
        '#url' => Url::fromRoute($route, $params, ['query' => $extra_query + $range_only + ['domain' => $host]]),
        '#attributes' => $attrs,
      ];
    }
    return [
      '#theme' => 'item_list',
      '#items' => $items,
      '#attributes' => ['class' => ['cls-domains'], 'role' => 'list'],
    ];
  }

  /**
   * Formats a YYYYMMDD day as Y-m-d.
   */
  protected function isoDate(int $day): string {
    $text = sprintf('%08d', $day);
    return substr($text, 0, 4) . '-' . substr($text, 4, 2) . '-' . substr($text, 6, 2);
  }

}
