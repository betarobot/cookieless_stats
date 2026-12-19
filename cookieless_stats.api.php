<?php

/**
 * @file
 * Hooks provided by the Cookieless Stats module.
 *
 * Core handles nodes, taxonomy terms, Views pages and other routes. Site
 * specific handling belongs in a small custom module implementing these
 * hooks, so that it survives updates of this module.
 */

use Drupal\Core\Routing\RouteMatchInterface;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the description of the page being rendered.
 *
 * The context is signed into the page and stored with every page view of it.
 * A context that the endpoint would refuse is ignored and the original kept.
 *
 * @param array $context
 *   Keys:
 *   - t: page type: lowercase letters, digits and underscores, starting with
 *     a letter, at most 16 characters. Core uses node, term, view and route.
 *   - k: page key, at most 128 bytes, such as a node id or "view:display".
 *   - b: bundle, vocabulary or view id, at most 64 bytes; empty for none.
 *     Pages with a bundle are also counted per "type:bundle".
 *   The front page flag is set by core afterwards.
 * @param \Drupal\Core\Routing\RouteMatchInterface $route_match
 *   The current route match.
 */
function hook_cookieless_stats_page_context_alter(array &$context, RouteMatchInterface $route_match) {
  // Count each forum by its id rather than as one route.
  if ($route_match->getRouteName() === 'forum.page') {
    $forum = $route_match->getRawParameter('taxonomy_term');
    $context = ['t' => 'forum', 'k' => (string) $forum, 'b' => ''];
  }
}

/**
 * Alters the labels of dimension keys shown on the dashboard.
 *
 * Called once per list of rows, so implementations can load entities in bulk.
 *
 * @param array $labels
 *   Keyed by dimension key, such as "node:5" or "view:frontpage:page_1" for
 *   the page dimension. Each value has:
 *   - label: plain text label; escaped on output.
 *   - kind: plain text name of the sort of page, such as a content type,
 *     a vocabulary, "View" or "System"; '' when unknown. Shown beside the
 *     label on page rows.
 *   - url: a \Drupal\Core\Url to link to, or NULL.
 *   Keys core does not know are labelled with the key itself.
 * @param string $dim
 *   The dimension: page, bundle, path, referrer, download, device or browser.
 */
function hook_cookieless_stats_labels_alter(array &$labels, string $dim) {
  if ($dim !== 'page') {
    return;
  }
  foreach ($labels as $dkey => &$label) {
    if (str_starts_with($dkey, 'forum:')) {
      $label['label'] = t('Forum @id', ['@id' => substr($dkey, 6)]);
    }
  }
}

/**
 * @} End of "addtogroup hooks".
 */
