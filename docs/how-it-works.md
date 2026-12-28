# How it works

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

The first rule that matches decides, with the most recently active visit first:

1. A reload (same path as the candidate's last path, with an empty referrer or
   the same internal one) continues that candidate.
2. If the referrer is on this site and its path is among a candidate's last
   five paths, the hit continues that candidate. This copes with back/forward
   and several tabs.
3. Any other referrer on this site continues the most recently active
   candidate, for example when the previous page was not tracked.
4. Otherwise, with an external or empty referrer or without a candidate, a new
   visit starts. The first hit of a visit is its entry.

Cron computes daily aggregates for each finished day, then deletes raw rows
older than the raw retention, refreshes the per-node counters and applies the
aggregate retention. If cron runs irregularly, the dashboard rolls up finished
days before rendering. Today is always read live from the raw tables. Raw rows
of a day are never deleted before that day is aggregated.
