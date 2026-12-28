# Extending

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

Titles of nodes and terms the current user may not view reach the labels hook as
their key, such as `node:42`. An implementation that adds entity titles must
check access itself.
