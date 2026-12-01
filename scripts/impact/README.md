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
- 2: a usage error, a missing input tree, or a parse that found nothing.

The tool never answers over nothing.

## What it reads

- **Routes:** every `register_rest_route()` in the three plugins, through
  `scripts/lib/rest-routes.php`, the same parser `contract-parity-guard.php`
  uses. For each route it reports the handler `callback` and the
  `permission_callback` as written, the class around the call, and the
  contract §4 heading joined on METHOD + path, normalised as the guard does.
  `tests/`, `vendor/`, `node_modules/` and dot-directories are skipped.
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

  The query string is dropped, and `/wp-json/<ns>/` is honoured. Anything it
  cannot follow becomes a `{placeholder}` segment. The HTTP method comes
  from `method:` in the options, including options objects chosen by a
  ternary. With no `method:`, it is GET.
- **Hooks:** a token walk over `do_action`, `apply_filters`, their
  `*_ref_array` forms, `add_action` and `add_filter`. A hook name is a string
  literal, or a constant expression (class constants joined to literals)
  that resolves exactly. A hook is cross-plugin when one plugin fires it and
  a different plugin listens to it.

## Matching a frontend path to a route

The match is segment by segment, and the HTTP method is filtered first, as
WordPress does. A frontend literal segment must satisfy the route segment,
which means passing its regex when the route segment is a parameter. A
placeholder fits any route segment. When several routes fit:

- where the frontend has a literal, a literal route segment beats a
  parameter. So `cards/search` never resolves to `cards/(?P<id>…)`.
- where the frontend has a placeholder, a parameter beats a literal. So
  `feed/${id}` resolves to `feed/(?P<id>…)`, not to `feed/hot`.

The routes that lose are shown as `outranked`. When routes tie, the call is
reported as **ambiguous**. It is never guessed. Parameters match by
position, so renaming a route parameter does not break the match. The
contract join still uses names, as the guard does.

## Unresolved kinds

Run `summary` for counts and `unresolved [--kind K]` for the lists. Kinds
marked (info) are expected and are not defects by themselves.

| kind | meaning |
|---|---|
| `client-no-path` | a call whose path has no literal segment, a fetch outside any function, or a fetching function that nothing exported calls |
| `client-unmatched` | a frontend path that no registered route matches |
| `client-method-mismatch` | the path matches a route, but not with the method the call sends |
| `client-method-unknown` | the call's method is not a readable literal |
| `client-ambiguous` | the path matches several routes equally well |
| `client-external` (info) | a `fetch()` to a URL outside `/wp-json/` (e.g. Giphy) |
| `route-unresolved` | a `register_rest_route()` whose namespace, path or methods could not be read |
| `route-no-client` (info) | a route with no frontend caller: server-to-server, admin, cron, or simply unused |
| `route-undocumented` (info) | a route with no contract §4 heading; `contract-parity-guard.php` enforces this, with its allowlist |
| `contract-unregistered` (info) | a contract heading with no registration; the guard enforces this |
| `hook-dynamic` | a hook call whose name is built at run time |
| `hook-external` (info) | a hook that is listened to but never fired by a bcc plugin (WordPress, PeepSo); a dynamic fire site that could produce the name is named |

## Limits

- Only `src/lib/api/*.ts` is scanned for client functions. A component that
  calls a fetch helper directly is not seen.
- It does not follow imported functions, member expressions (`params.id`),
  or a `let` that is reassigned. These become placeholders, so they can
  widen a match but never invent a literal.
- A hook fired through `wp_schedule_event()` or cron is not a `do_action`
  call site, so its listener shows as `hook-external`.

Tests: `scripts/tests/impact-map.test.sh` runs the tool against the
synthetic layout in `scripts/tests/fixtures/impact/`, including renamed,
removed and newly ambiguous routes. CI runs it.
