# Cookieless Stats

Privacy-friendly web analytics inside Drupal: an approximate picture of site
traffic without cookies, browser storage, stored IP addresses or external
services. It runs on plain PHP and the site's own SQL database.

- Pageviews, approximate daily visitors and visits, landing and exit pages,
  referrer hosts, devices, browsers and a weekday by hour heatmap.
- Breakdowns by content type, View, vocabulary and module, with drill-downs and
  a "Stats" tab on each node.
- Download counts, bot filtering, and separate figures per domain, with support
  for Domain Access.
- Node view counts for Views, tokens and node displays.
- Accessible server-rendered charts, each with a "Show data table" toggle.

For a full description, visit the
[project page](https://www.drupal.org/project/cookieless_stats). To report a bug
or suggest a feature, use the
[issue queue](https://www.drupal.org/project/issues/cookieless_stats).


## Table of contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Privacy summary](#privacy-summary)
- [Troubleshooting](#troubleshooting)
- [Known limitations](#known-limitations)
- [Uninstall](#uninstall)
- [Maintainers](#maintainers)

More documentation: [how it works](docs/how-it-works.md),
[data and privacy](docs/data-and-privacy.md), [extending](docs/extending.md).


## Requirements

- Drupal `^11.3 || ^12`
- PHP 8.3 or later
- Core Node module


## Installation

Install as you would normally install a contributed Drupal module. See
[Installing Modules](https://www.drupal.org/docs/extending-drupal/installing-modules).

```bash
composer require drupal/cookieless_stats
drush en cookieless_stats
```

If the legacy Statistics module left a `node_counter` table behind, its total
views and last-viewed times are imported once on install.


## Configuration

Settings are at Administration > Configuration > System > Cookieless stats
(`/admin/config/system/cookieless-stats`). Reports are at Administration >
Reports > Cookieless stats (`/admin/reports/cookieless-stats`), where
`?range=7d|30d|90d|12m` or `?from=&to=` (Y-m-d) sets the period. The default is
the last 30 days, and totals are compared with the period of the same length
before it.

| Setting | Default | Notes |
|---|---|---|
| Excluded roles | administrator | Not tracked. |
| Excluded paths | `/admin/*`, `/user/*`, `/batch*` | One per line, `*` is a wildcard. |
| Global Privacy Control and Do Not Track | Reduce | Reduce counts the view or download without a visitor identifier, visit, referrer, device or browser. Exclude records no view or download, only a daily total of excluded requests that reach the server. Ignore counts like any other visitor. |
| Count only after the visitor engages | Off | Waits for a scroll, click, tap or key press, or 2 seconds of visibility. Filters more bots, but numbers drop. |
| Bot patterns | Crawlers, AI fetchers, link previewers, monitors, HTTP libraries | Matched against the user agent, ignoring case. Updates add new defaults and keep your edits. |
| Download file extensions | `7z csv doc docx epub gz odp ods odt pdf ppt pptx rar tgz xls xlsx zip` | Empty turns download counting off. |
| Endpoint path | `/_c/e` | Avoid words that ad blockers match. |
| Visit timeout | 30 minutes | Inactivity after which a new visit starts. |
| Raw data retention | 2 days | At least 1. |
| Daily totals retention | 0 | Days; 0 keeps them forever. |
| Flood limit and window | 120 hits per 600 seconds | Per visitor, and five times that per IP address. |

### Permissions

- "View cookieless stats": dashboard, drill-down reports and the node Stats tab.
  Give it to trusted roles only; see [Known limitations](#known-limitations).
- "Administer cookieless stats": settings and "Purge all data"
  (`/admin/config/system/cookieless-stats/purge`).

### Views, tokens and displays

- Views of content offer total views, views in the last 7 and 30 days, visitors
  in the last 30 days and last viewed, in the "Cookieless stats" group. Sort by
  "Views (7 days)" for a popular content block. The figures come from the table
  `cookieless_stats_node`.
- Tokens: `[node:cookieless-views]`, `[node:cookieless-views-7d]`,
  `[node:cookieless-views-30d]`, `[node:cookieless-visitors-30d]` and
  `[node:cookieless-last-viewed]`. The last is a date token, so `:short` or
  `:custom:Y-m-d` can follow; it is empty for a node never viewed. They
  replace the Statistics module's `[node:total-count]` and `[node:last-view]`.
- Under Manage display, enable the "View count" field, hidden by default. In
  Twig, print `{{ content.cookieless_stats_views }}`, or with Twig Tweak
  `{{ drupal_token('node:cookieless-views', {node: node}) }}`.

Total views and last viewed change with each hit, the other figures on cron.
Rendered counts are cached with the node until cron recomputes them. The
Statistics module's API and field names are not emulated.

### Server-side downloads

Link to `/dl/<path below the public files directory>`, for example
`/dl/reports/2026.pdf`, to count a download without JavaScript. The file must
exist and its extension must be in "Download file extensions"; otherwise the
link is not handled and normally ends in "Page not found".


## Privacy summary

No cookies are set and nothing is stored in the browser. IP addresses, full user
agents, full referrer URLs and query strings are never stored. To count
visitors, the server combines the IP address, user agent, language and site host
with a secret that changes daily. The result identifies a browser for one day
only. No screen, font, timezone or other device traits are read. Cron deletes raw
rows after 2 days by default; daily totals remain. See
[data and privacy](docs/data-and-privacy.md) for every stored field and a
suggested text for your privacy policy.


## Troubleshooting

- **All visitors count as one or a few:** behind a proxy or CDN, set
  `$settings['reverse_proxy']`, `$settings['reverse_proxy_addresses']` and the
  matching header settings in `settings.php`.
- **Fewer visits than expected:** turn on JavaScript aggregation, or ad blockers
  may block the script by its name. Check the "Filtered" figures too.
- **Nothing is counted behind a CDN:** requests without `Accept-Language` are
  treated as bots. Make sure the header reaches PHP; the status report warns
  when most requests lack it.
- **Counts in tokens or node displays do not change, or raw rows are not
  deleted:** check that cron runs.
- **A View sorted by views does not change:** set its caching to "Time-based".
  With the default tag-based caching, the order updates only when content is
  saved.
- **Your own visits are missing:** the administrator role is excluded.


## Known limitations

- Titles of content a user may not view show as their key, such as `node:42`. A
  role without "View published content" sees keys only.
- URL paths are shown to everyone with "View cookieless stats", and an alias can
  hint at a hidden title. Give the permission to trusted roles only.
- Visitors are approximate. People who share an IP address, browser and language
  can merge into one. Over a range, visitors are visitor-days, not people. A
  visit that crosses midnight splits, and concurrent hits can duplicate a visit.
- Anyone can send fake beacons. Bot filtering stops crawlers, scripts and
  default headless browsers, not targeted fakes. Browsers driven by WebDriver
  send nothing, so they are missing from the filtered counts.
- Downloads are counted from clicks on tracked pages, even if canceled. Copied
  links and "Save link as" are not counted unless they use `/dl/`. In Exclude
  mode, clicks by visitors sending a privacy signal are not counted.
- The daily rollup runs in PHP memory. It is comfortable up to about 20-30k hits
  per day with a 128 MB `memory_limit`.
- Drill-down pages show no referrers, which are recorded per visit.


## Uninstall

Uninstalling drops all module tables, the daily secret and the module's flood
entries. To clear the statistics but keep the module, use "Purge all data" on
the settings page.


## Maintainers

- Andrey Pshenichny
