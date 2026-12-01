# Impact map (`bcc-impact.php`)

An on-request lookup for coding agents: what calls a REST route, what a
frontend client function calls, which WordPress hooks cross plugin
boundaries, and every link it could not resolve. It reads the source trees
each time it runs. It has no index, cache, hook or background process, and
it writes nothing.

```sh
php scripts/impact/bcc-impact.php summary
php scripts/impact/bcc-impact.php route "GET /bcc/v1/hashtags/trending"
php scripts/impact/bcc-impact.php client getTrendingHashtags
php scripts/impact/bcc-impact.php hooks            # cross-plugin only; --all for every hook
php scripts/impact/bcc-impact.php hook bcc_user_suspension_changed
php scripts/impact/bcc-impact.php unresolved --kind client-unmatched
```

Add `--json` for machine-readable output. Paths are relative to the root and
printed as `file:line`. Quote a route as one argument (`"GET /bcc/v1/x"`): in
Git Bash, a separate argument that starts with `/` is rewritten to a Windows
path before PHP sees it.

**Inputs.** By default these come from the umbrella layout:
`app/public/wp-content/plugins/bcc-{core,search,trust}`, `bcc-frontend/` and
`docs/api-contract-v1.md`. You can override them with `--root`,
`--plugins-dir`, `--frontend` and `--contract`. A worktree under
`.claude/worktrees/` has no plugin or frontend trees, so point `--root` at a
checkout that has them.

**Exit codes.**
- 0: answered.
- 1: the route, client function or hook you asked for was not found.
- 2: a usage error, a missing input tree, a plugin tree with no PHP files,
  or a parse that found nothing.

The tool never answers over nothing. PHP notices go to stderr, never into
the output or `--json`.

## What it reads

- **Routes:** every `register_rest_route()` in the three plugins, through
  `scripts/lib/rest-routes.php`, the same parser `contract-parity-guard.php`
  uses. For each route it reports the handler `callback` and the
  `permission_callback` as written, the class around the call, and the
  contract §4 heading joined on METHOD + path, normalised as the guard does.
  `tests/`, `vendor/`, `node_modules/` and dot-directories are skipped.
  A call with no third argument is read as every method, as the guard reads
  it. WordPress itself registers no handler for such a call, and gives a
  config without `methods` the default GET; the map lists that second case
  as `route-unresolved`.
- **Client functions:** the exported functions in
  `bcc-frontend/src/lib/api/*.ts`, excluding `*.test.ts`, that call a fetch
  helper (`TS_FETCH_HELPERS` in `ts-clients.php`; update it when a new helper
  appears). It reads a call through a same-module wrapper too. The path
  evaluator follows:
  - string and template literals, and `+`;
  - `a ? b : c` (both branches are kept, so one call can reach several
    routes);
  - `||`, `??` and `&&`;
  - `const` bindings, parameters and module-level constants;
  - calls to functions in the same module.

  The query string is dropped, and `/wp-json/<ns>/` is honoured, so a bare
  `fetch()` takes its namespace from the URL. Anything it cannot follow
  becomes a `{placeholder}` segment. A path with more than 32 alternatives
  is cut to 32 and reported as `client-truncated`. The HTTP method comes
  from `method:` in the options, including options objects chosen by a
  ternary. With no `method:`, it is GET.
- **Hooks:** a token walk over `do_action`, `apply_filters`, their
  `*_ref_array` forms, `add_action` and `add_filter`. A hook name is a string
  literal, or a constant expression (class constants joined to literals)
  that resolves exactly. A hook is cross-plugin when one plugin fires it and
  a different plugin listens to it.

## Matching a frontend path to a route

WordPress serves the **first route, in registration order,** whose regex
matches the path and that has a handler for the method. There is no "most
specific route" rule. For example, bcc-trust registers
`users/mention-search` before `users/(?P<handle>…)` precisely because the
handle regex also accepts `mention-search`.

The tool matches segment by segment. A frontend literal segment must
satisfy the route segment, which means passing its regex when the route
segment is a parameter. A placeholder fits any route segment. Then:

1. **Method.** Routes without a handler for the call's method drop out, as
   in WordPress.
2. **Placeholders (a heuristic).** Where the frontend has a placeholder, a
   parameter route beats a literal one. The frontend builds that value, so
   it is taken not to be the literal: `feed/${id}` is `feed/(?P<id>…)`, not
   `feed/hot`. The routes set aside are shown as `outranked`.
3. **Registration order.** Routes left that have the same segment at every
   placeholder position all match the same request, so registration order
   decides. WordPress keys routes by their exact path string, and a later
   registration of the same string merges into the first one's place,
   whatever its method. So a route's place is the first line that registers
   its exact path. When all of them are registered in one file, and no
   other file registers any of their paths (for any method), the route
   whose path is registered first wins (a file is taken to register top to
   bottom). The output says so and names every site, adding "its path is
   first registered at :N" when that line is earlier than the site.
   When they are registered in different files, or another file registers
   one of their paths for another method (which can take that path's slot
   first), the order depends on plugin load order. The call is then
   reported as **`client-order-dependent`**, with every registration site.
4. **Ambiguity.** Routes left that differ at a placeholder position depend
   on the value, so the call is **ambiguous**. Examples are
   `sitemap/${section}` against three literal routes, or two parameter
   routes with different regexes.

Nothing is guessed beyond step 2. Parameters match by position, so
renaming a route parameter does not break the match. The contract join
still uses names, as the guard does.

The `route` command answers a concrete path (`route "GET /bcc/v1/widgets/42"`)
the same way. When several routes match, it names the one registered first,
or says they register in different files.

## Unresolved kinds

Run `summary` for counts and `unresolved [--kind K]` for the lists. Kinds
marked (info) are expected and are not defects by themselves.

| kind | meaning |
|---|---|
| `client-no-path` | a call whose path has no literal segment, a fetch outside any function, or a fetching function that nothing exported calls |
| `client-unmatched` | a frontend path that no registered route matches |
| `client-method-mismatch` | the path matches a route, but not with the method the call sends |
| `client-method-unknown` | the call's method is not a readable literal |
| `client-ambiguous` | several routes match, depending on the value of a placeholder |
| `client-order-dependent` | several routes match the same request, and they (or another registration of one of their paths, for any method) are in different files, so WordPress's choice depends on load order |
| `client-truncated` | the path has more than 32 alternatives; only the first 32 were matched |
| `client-external` (info) | a `fetch()` to a URL outside `/wp-json/` (e.g. Giphy) |
| `route-unresolved` | a `register_rest_route()` whose namespace, path or methods could not be read |
| `route-no-client` (info) | a route with no caller in `src/lib/api`: called from elsewhere (see Limits), server-to-server, admin, cron, or simply unused |
| `route-undocumented` (info) | a route with no contract §4 heading; `contract-parity-guard.php` enforces this, with its allowlist |
| `contract-unregistered` (info) | a contract heading with no registration; the guard enforces this |
| `hook-dynamic` | a hook call whose name is built at run time |
| `hook-external` (info) | a hook that is listened to but never fired by a bcc plugin (WordPress, PeepSo); a dynamic fire site that could produce the name is named |

## Limits

- **Frontend callers are looked for in `src/lib/api/*.ts` only.** The
  output labels them "(src/lib/api only)", and a count of 0 does not mean
  unused. On frontend `main`, these known callers are outside that scope:
  - `src/lib/auth.ts`: `auth/session`, `auth/oauth` and `auth/wallet-login`,
    through bare `fetch()`;
  - `src/app/api/internal/cron/indexer-tick/route.ts`: `internal/indexer/tick`;
  - `src/hooks/useGroupFeed.ts` and `src/hooks/useGroupMembers.ts`, through
    `bccFetchAsClient`.
- Same-file registration order assumes the file registers its routes top
  to bottom. A file that registers from several methods, called in another
  order, would break that assumption. Order across files is never assumed.
- It does not follow imported functions, member expressions (`params.id`),
  or a `let` that is reassigned. These become placeholders, so they can
  widen a match but never invent a literal.
- A hook fired through `wp_schedule_event()` or cron is not a `do_action`
  call site, so its listener shows as `hook-external`.

Tests: `scripts/tests/impact-map.test.sh` runs the tool against the
synthetic layout in `scripts/tests/fixtures/impact/`. It includes renamed,
removed, reordered, split-across-files and newly ambiguous routes. CI runs
it.
