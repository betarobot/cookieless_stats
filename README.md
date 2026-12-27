# Cookieless Stats

## Contents

- Introduction
- Requirements
- Installation
- Configuration
- How it works
- What is stored
- Suggested privacy-policy wording
- Views usage
- Extending
- Known limitations
- Uninstall

## Introduction

Cookieless Stats gives an approximate picture of site traffic without cookies,
localStorage or sessionStorage, device fingerprinting, stored IP addresses or
any external service. It runs on plain PHP and a SQL database, with no
third-party libraries, no CDN and no build step.

It provides:

- Pageviews, approximate daily unique visitors and approximate visits.
- Page-kind awareness: nodes (with bundle), Views pages (view and display),
  taxonomy terms (also when a view such as core's "Taxonomy term" serves
  them) and other routes. Other page kinds, such as view arguments, can be
  added by a custom module; see "Extending" below.
- Landing and exit pages, referrer hosts, device and browser classes, and a
  weekday by hour heatmap.
- Download counts: clicks on links to tracked file types (for example
  `.pdf` or `.zip`), per file, on this site or elsewhere.
- Bot filtering: crawlers, scripts and headless browsers are not counted.
  The dashboard shows how many requests were filtered per page next to the
  human pageviews, and the status report sums them by reason for the last 7
  days.
- A dashboard at `/admin/reports/cookieless-stats` with charts, drill-down
  reports and a "Stats" tab on each node.
- Multi-domain support: isolates and filters traffic per domain (with automatic
  Domain Access integration when installed).
- Per-node counters exposed to Views.

Charts are server-rendered inline SVG. Every chart has a "Show data table"
toggle with the same numbers.

## Requirements

- Drupal `^10.3 || ^11`, PHP 8.3 or later.
- Core Node module.

## Installation

Install as any Drupal module, for example
`composer require drupal/cookieless_stats`
and enable it at `/admin/modules` or with `drush en cookieless_stats`.

If the legacy Statistics module left a `node_counter` table behind, its
total views and last-viewed times are imported once on install.

## Configuration

Settings are at `/admin/config/system/cookieless-stats`
(permission "Administer cookieless stats"):

- Excluded roles (default: administrator).
- Excluded paths, one per line, `*` is a wildcard (default: `/admin/*`,
  `/user/*`, `/batch*`).
- Global Privacy Control and Do Not Track (default: reduce). For visitors
  who send either signal:
  - Reduce: the page view or download is counted without a visitor
    identifier. It adds to page views per page and per hour, but not to
    visitors, visits, landing and exit pages, referrers, devices or
    browsers. Only the per-IP flood limit applies.
  - Exclude: nothing is recorded; the beacon is not sent.
  - Ignore: counted like any other visitor.
- Count a page view only after the visitor engages (default: off). When on,
  the page view waits for a scroll, click, tap or key press, or for the page
  to be visible for 2 seconds. This filters bots that load pages without
  acting on them, but visitors who leave sooner without interacting are not
  counted, so numbers drop: they become engaged pageviews.
- Bot patterns: case-insensitive tokens matched against the user agent. The
  defaults cover search crawlers, AI fetchers, link previewers, uptime
  monitors and common HTTP libraries. Module updates append new default
  tokens a site does not have yet and keep the site's own edits.
- Download file extensions (default: `7z csv doc docx epub gz odp ods odt pdf
  ppt pptx rar tgz xls xlsx zip`). Clicks on links to these files are counted as
  downloads. Empty turns download counting off.
- Visit timeout in minutes (default: 30).
- Raw retention in days (default: 2, minimum 1).
- Aggregate retention in days (default: 0, keep forever).
- Flood limit and window (default: 120 hits per 600 seconds per visitor hash,
  and five times that per client IP, to stop forged user agents).

Permissions:

- "View cookieless stats": dashboard, drill-down reports, node Stats tab.
- "Administer cookieless stats": settings form and "Purge all data"
  (`/admin/config/system/cookieless-stats/purge`).

The dashboard range is chosen with `?range=7d|30d|90d|12m` or `?from=&to=`
(Y-m-d). The default is 30 days, with a comparison to the previous period.

### Reverse proxy / CDN

Visitors are told apart partly by their IP address. Behind a reverse proxy,
load balancer or CDN, Drupal only sees the proxy's address unless you
configure `$settings['reverse_proxy']`, `$settings['reverse_proxy_addresses']`
and the matching header settings in `settings.php`. Without this, every
visitor collapses into one (or a few), and the visitor counts and the flood
limits will be wrong.

## How it works

1. On non-admin pages the module attaches a small script and a signed page
   context (page kind, key, bundle, front page flag) to `drupalSettings`. The
   context is signed with an HMAC using the site's private key. Because the
   tracking is done by a script, it works with the anonymous page cache and
   Dynamic Page Cache.
2. The script sends one beacon per page load to `POST /_c/e` (the endpoint
   path is a setting) with the path, the referrer and the signed context. The
   path avoids words such as stats or track that ad blocker lists match; keep
   JavaScript aggregation on so the script URL does not name the module
   either. A prerendered page sends its beacon only once it is shown. The
   script stores nothing on the client and does not read screen size,
   timezone or other device traits.
3. The endpoint always answers `204` with an empty body. It silently drops a
   hit when the payload is malformed or over 4 KB, the signature is wrong, the
   request looks automated, the user has an excluded role, the path is
   excluded, or the flood limit is exceeded. A request looks automated when
   its user agent matches a bot pattern, its `Sec-CH-UA` client hint names a
   headless browser, it has no `Accept-Language` header (every browser sends
   one), or, for a beacon, its `Sec-Fetch-Site` header is present and is not
   `same-origin`.
4. Otherwise it computes a visitor hash, assigns the hit to a visit and writes
   one hit row.
5. When a visitor clicks (or middle-clicks) a link whose path ends in a
   tracked extension, the script sends a download beacon to the same endpoint
   with the link's URL, without query string or fragment. It passes the same
   checks and shares the flood limits; the server checks the extension again
   and writes one download row.
6. Downloads can also be counted on the server, without the script: link to
   `/dl/<path below the public files directory>`, for example
   `/dl/reports/2026.pdf` for `public://reports/2026.pdf`. The module
   records the download and redirects to the file; a HEAD request is
   redirected without counting. Only existing files with a tracked extension
   are served, other paths under `/dl/` are left to the rest of the site. The
   script does not send a beacon for these links, so each click counts once.

Visitor hash:

```
substr(hash_hmac('sha256',
  ip . "\n" . user_agent . "\n" . accept_language . "\n" . canonical_host,
  daily_salt), 0, 32)
```

The salt is 32 random bytes kept in State and replaced on the first hit of each
day (site timezone) or by cron. The previous salt is overwritten, so a visitor
cannot be recognized on another day. Because the hash includes
`Accept-Language`, two people with the same IP and browser can often be told
apart.

Visit threading: for a hit by visitor V, candidates are V's visits from today
that were active within the visit timeout.

- If the referrer is on this site and its path is among a candidate's last
  five paths, the hit continues that candidate (most recently active first).
  This copes with back/forward and several tabs.
- A reload (same path as the candidate's last path, with the same or an empty
  referrer) continues that candidate.
- Anything else, including external or empty referrers, starts a new visit.
  The first hit of a visit is its entry.

Cron computes daily aggregates for each finished day, then deletes raw rows
older than the raw retention, refreshes the per-node counters and applies the
aggregate retention. If cron runs irregularly, the dashboard rolls up finished
days before rendering. Today is always read live from the raw tables. Raw rows
of a day are never deleted before that day is aggregated.

## What is stored

No cookies are set and nothing is stored in the browser. No IP address, full
user agent, full referrer URL or query string is ever stored.

Raw hits, table `cookieless_stats_hit` (kept for the raw retention period):

- `hid`: row id.
- `ts`: hit time, Unix timestamp.
- `day`: day as YYYYMMDD in the site timezone.
- `hour`: hour of day, 0 to 23.
- `host`: normalized domain key of the request (without leading `www.`).
- `visitor`: 32-character hash described above, valid for one day only.
- `vid`: id of the visit the hit belongs to.
- `path`: normalized path, without query string, at most 255 characters.
- `type`, `pkey`, `bundle`: page kind (`node`, `view`, `term`, `route`, or
  one a custom module adds), its key (for example a node id or
  `view:display`) and its bundle or vocabulary. Keys a custom module stores,
  such as `view:display:first/second` for view arguments, are kept as they
  are; without the module they are labeled with their raw values.
- `front`: whether the page is the front page.
- `referrer_host`: host of an external referrer, empty if none.
- `device`: `mobile`, `tablet` or `desktop`.
- `browser`: Chrome, Firefox, Safari, Edge, Opera, Samsung or Other.
- `is_entry`: whether the hit started a visit.

Raw visits, table `cookieless_stats_visit` (kept for the raw retention period):

- `vid`, `day`, `host`, `visitor` (same daily hash), `started`, `last_seen`,
  `pageviews`.
- `last_path`, `last_ref` (internal referrer path of the last hit) and
  `recent_paths` (the last five paths, JSON), used only for threading.
- `entry_path`, `entry_type`, `entry_key`: the landing page.
- `referrer_host`, `device`, `browser`.

Raw downloads, table `cookieless_stats_download` (kept for the raw retention
period): `did`, `ts`, `day`, `host`, `visitor` (same daily hash) and `file`:
the path of a file on this site, or host and path of a file elsewhere, without
query string, at most 255 characters.

Daily aggregates, table `cookieless_stats_daily` (kept for the aggregate
retention period, by default forever): `day`, `host`, `dim`, `dkey`,
`pageviews`, `visitors`, `visits`, `entries`, `exits`. Dimensions are `total`,
`path`, `page`, `page_path`, `bundle`, `referrer`, `device`, `browser`, `hour`
and `download` (per file: `pageviews` holds the downloads and `visitors` the
distinct visitors who downloaded it). Aggregates contain no visitor hashes. Per
day and domain, only the top 1000 `path` and `page_path` keys (by pageviews),
`referrer` keys (by visits) and `download` keys (by downloads) are kept; the
rest is summed into one row with the key `(other)`.

Filtered requests, table `cookieless_stats_rejected` (kept for the aggregate
retention period, but never more than 90 days): `day`, `host`, `page`,
`reason`, `count`. `page` is the page key
from the signed page context (as the `page` dimension), empty for the download
route. `reason` is `privacy` (a privacy signal), `ua` (bot user agent),
`headless` (headless browser client hint), `headers` (missing
`Accept-Language`, or a beacon from another site) or `flood`. The dashboard's
"Filtered" figures sum all reasons except `privacy`, which is a person opting
out, not a bot. Excluded roles and paths are not counted. Counting is capped
per client address at the per-IP flood limit within the flood window, so a
flood of rejected requests does not become a flood of writes. If more requests
are rejected for missing browser headers than are counted on a day (at least
20), the status report warns that a proxy or CDN may be stripping
`Accept-Language`.

Per-node counters, table `cookieless_stats_node`: `nid`, `total_views`,
`views_7d`, `views_30d`, `visitors_30d`, `last_viewed`.

Other: the current daily salt in State (`cookieless_stats.salt`), and Flood API
entries keyed by the visitor hash and by a salted hash of the client IP (never
the raw IP), which Drupal's flood cleanup removes after the flood window. If
recording a hit fails, the time, exception class and a short message are kept
in State (`cookieless_stats.last_error`) and shown on the status report for 24
hours; nothing is written to the log, because core adds the client IP to log
entries.

Defaults: raw rows are kept 2 days (minimum 1), aggregates forever. Salt
rotation: daily. Logged-in users are recognized only through the session
cookie Drupal already sets for them, which the module reads server-side to
apply role exclusion; it sets and stores no cookie of its own.

## Suggested privacy-policy wording

> We measure visits to this website with software that runs on our own
> server. It sets no cookies and stores nothing on your device. It does not
> store your IP address. Your IP address, browser and language are combined
> with a secret that changes every day into a short code that cannot be traced
> back to you or linked to a visit on another day. We keep the pages you view,
> the files you download, the website you came from (host name only), and a
> rough device and browser type. Detailed records are deleted after 2 days;
> only daily totals remain.
> No data is shared with other parties. If your browser sends a Global Privacy
> Control or Do Not Track signal, we count only the page you viewed or the file
> you downloaded: no code is made from your IP address and browser, and the
> website you came from and your device and browser type are not kept.

Adjust it to match your retention settings and consult your own legal advice.

## Views usage

The table `cookieless_stats_node` is joined to `node_field_data`. In a node
View, add fields, sorts or filters from the "Cookieless stats" group:

- Total views, Views (7 days), Views (30 days), Visitors (30 days).
- Last viewed (date).

For example, a "Popular content" block: show nodes, sort by "Views (7 days)"
descending. `total_views` and `last_viewed` are updated on each hit; the
7-day, 30-day and visitor columns are recomputed on cron.

There is also a "View count" extra field for node displays, hidden by default;
enable it under Manage display. The Statistics module's API and field names are
not emulated.

Node tokens replace the Statistics module's `[node:total-count]` and
`[node:last-view]`:

- `[node:cookieless-views]`: total views.
- `[node:cookieless-views-7d]`, `[node:cookieless-views-30d]`,
  `[node:cookieless-visitors-30d]`: recomputed on cron.
- `[node:cookieless-last-viewed]`: a date token, so
  `[node:cookieless-last-viewed:short]` or `:custom:Y-m-d` work too. Empty for
  a node never viewed.

Tokens work wherever tokens are replaced, such as Pathauto, Metatag or a
Views rewrite. In a Twig template, use the extra field
(`{{ content.cookieless_stats_views }}`) or, with Twig Tweak,
`{{ drupal_token('node:cookieless-views', {node: node}) }}`. Rendered counts
are cached with the node and refreshed when cron recomputes them.

## Extending

Core handles nodes, taxonomy terms, Views pages and other routes. Handling
for one site, such as view arguments or a custom route counted per item, goes
in a small custom module so that it survives updates of this module. Three
alter hooks, documented in `cookieless_stats.api.php`, are the whole API:

- `hook_cookieless_stats_page_context_alter(array &$context, $route_match)`
  changes the type, key and bundle recorded for the page being rendered.
  Types are lowercase letters, digits and underscores, at most 16
  characters; keys at most 128 bytes. A context outside these limits is
  ignored.
- `hook_cookieless_stats_labels_alter(array &$labels, string $dim)` names
  keys on the dashboard and links them. It is called once per list, so
  entities can be loaded in bulk.
- `hook_cookieless_stats_domain_alter(string &$host, $request)` overrides the
  canonical domain key recorded for a request (for example, collapsing a
  regional subdomain onto its primary domain).

## Known limitations

- Client-side downloads are counted from link clicks on tracked pages;
  downloads started another way (a copied or shared link to the raw file,
  "Save link as", a script, an app's own updater) are not counted unless
  linked through `/dl/<file>`. In `exclude` privacy-signal mode, clicks by
  visitors sending GPC or DNT are not counted (in the default `reduce` mode,
  the download is counted without a visitor identifier). A click is counted
  even if the download is canceled.
- Unique visitors are approximate. Same IP, same browser and same language
  within 30 minutes with no referrer merge. A visit crossing midnight splits.
  Visitors over a range are visitor-days, not true unique people.
- Stats can be inflated by anyone who sends fake beacons, like any
  client-side analytics. Bot filtering uses headers, which a determined bot
  can copy from a real browser; it stops crawlers, scripts and default
  headless browsers, not targeted fakes.
- Browsers driven by WebDriver (Puppeteer, Playwright, Selenium) are skipped
  in the browser, so they never reach the server and do not appear in the
  filtered counts.
- Concurrent hits can occasionally create duplicate visits.
- The daily rollup runs in PHP memory. It is comfortable up to roughly
  20-30k hits per day with a 128 MB memory_limit.
- Drill-down pages show no referrers, because the referrer is recorded per
  visit, not per page.
- Node and term titles in reports are shown to anyone with "View cookieless
  stats", whatever their node access.
- The node view-count extra field updates on cron.

## Uninstall

Uninstalling drops all module tables and deletes the salt and error State keys
and the module's Flood entries. Use "Purge all data" first if you only want to
clear the statistics while keeping the module.
