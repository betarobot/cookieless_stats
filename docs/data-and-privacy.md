# Data and privacy

No cookies are set and nothing is stored in the browser. No IP address, full
user agent, full referrer URL or query string is ever stored.

To count visitors, the server combines the IP address, user agent, language and
site host with a secret that changes daily. The result identifies a browser for
one day only. No screen, font, timezone or other device traits are read. While
the day lasts, the secret is kept in the site's database, so treat the raw
tables and their backups as personal data.


## What is stored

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
> with a secret into a short code, which lets us tell visits apart during one
> day. The secret is replaced every day. After that, the code can no longer be
> recreated from those details or linked to a visit on another day. We keep the
> pages you view, the files you download, the website you came from (host name
> only), and a rough device and browser type. Detailed records are deleted
> after 2 days; only daily totals remain. To prevent abuse, a scrambled form of
> your IP address is also kept for a short time, normally 10 minutes, and then
> deleted.
> No data is shared with other parties. If your browser sends a Global Privacy
> Control or Do Not Track signal, we count only the page you viewed or the file
> you downloaded: no visitor code is made, and the website you came from and
> your device and browser type are not kept. The short-lived scrambled IP address
> is still used to prevent abuse.

The last paragraph describes the default "Reduce" mode. In "Exclude" mode no view
or download is recorded; requests that reach the server, such as `/dl/` links,
only add to a daily total of excluded requests, and the same abuse check
applies.

Deletion runs on cron, so make sure cron runs regularly. Adjust the text to match
your retention and flood settings and consult your own legal advice.
