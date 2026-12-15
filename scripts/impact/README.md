# Impact map (`bcc-impact.php`)

For a feature name or UI URL, start with `php scripts/impact/bcc-find.php
feature "validator claim"`. The [code finder guide](../../docs/ai/CODE_MAP.md)
covers aliases, file/symbol locations, source revisions and catalog checks.
It composes with this impact map rather than replacing its relationship and
test lookup.

An on-request lookup for coding agents. It answers:
- what calls a REST route;
- what a frontend client function calls;
- which WordPress hooks cross plugin boundaries;
- which tests a change may touch, in every repo, in tiers, with the
  reasons and the commands to run them (`tests`);
- every link it could not resolve.

It reads the source trees
each time it runs. It has no index, cache, hook or background process, and
it writes nothing.

```sh
php scripts/impact/bcc-impact.php summary
php scripts/impact/bcc-impact.php route "GET /bcc/v1/hashtags/trending"
php scripts/impact/bcc-impact.php client getTrendingHashtags
php scripts/impact/bcc-impact.php hooks            # cross-plugin only; --all for every hook
php scripts/impact/bcc-impact.php hook bcc_user_suspension_changed
php scripts/impact/bcc-impact.php unresolved --kind client-unmatched
php scripts/impact/bcc-impact.php tests bcc-core:src/Repositories/PeepSoHashtagRepository.php
php scripts/impact/bcc-impact.php tests "PeepSoHashtagRepository::getTrendingPubliclyVisible" "GET /bcc/v1/me/collection-stances/panel"
php scripts/impact/bcc-impact.php tests --files-from changed.txt   # one target per line
# The usual call: the branch's own diff, narrowed to the code it changes
git -C app/public/wp-content/plugins/bcc-trust diff origin/main | php scripts/impact/bcc-impact.php tests --diff bcc-trust:-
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

## Candidate tests for a change (`tests`)

`tests <target>...` lists the tests a change may touch. They are grouped by
repo and by tier, each with the reasons it matched (file:line evidence),
and with the commands to run them from that repo's root. It **suggests and
never skips**: CI still runs every suite in full. Like the rest of the map,
it reads the trees each time and writes nothing.

**Targets.**
- **A file**, written `repo:path`, e.g.
  `bcc-trust:app/Domain/Core/REST/HashtagsEndpoint.php`. It expands to what
  it declares:
  - PHP classes, methods and functions;
  - the routes it registers;
  - the hooks it fires or listens to;
  - its exported TS functions, and, for an API module, its client functions.

  A test file target is a candidate itself. A file of any other type is
  still searched for by name.
- **A file with its changed lines**, `repo:path:12-40,55`. Only the code
  lines count: blank lines, comments, lone brackets and type-only imports
  do not. Imports and trait `use` lines are code. The file narrows to the
  declarations those lines fall in:
  - a line in a method reaches that method, plus the routes it handles or
    registers, and the hooks it fires, listens to, or is the callback of.
    It also reaches the methods of its class that call it (`$this->m()`,
    `self::m()`, `static::m()`, `[self::class, 'm']`, `[$this, 'm']`),
    transitively: tests call the public entry point, not the private
    helper;
  - a changed `use` import reaches the methods that use the imported
    class. A changed TS import reaches the exports that use its names. A
    trait `use` line reaches its class;
  - a line in a constant's declaration (one line or a multi-line value)
    reaches that constant: the methods of its class that read it
    (`self::NAME`, and their callers), and every `Class::NAME` reference;
  - any other line in a class but outside its methods (a property, the
    class signature) reaches the whole class;
  - a line in a TS export reaches that export. If every changed export is a
    type, nothing is reached: no test runs types, and tsc checks them;
  - a line outside every declaration (top-level PHP, a TS helper that is not
    exported) reaches the whole file, and a note says so.

  `-` in place of the lines means no changed line is code.
- **A diff:** `--diff <repo>:<file>` reads a unified diff of one repo
  (`git diff`, `gh pr diff`; `-` for stdin) as its changed files, each with
  its changed lines. Repeat it for several repos. This is the narrowest
  input, and the one to use for a branch. A deleted line counts at the
  nearest code lines before and after it in its hunk, so a statement
  deleted before a blank line or a `}` still reaches its method. A deleted
  method, function, class constant or export is still reached (written
  `~name@line` after the lines), and its neighbours are not. The tests that
  call or import it are run-now: they are the ones certain to break. A
  deleted type export (`~!Name@line`) is named and reaches no test, since
  no test runs types. Import lines that were only
  moved (a reorder) are not a change. A deleted file (written
  `~*@0,…`) is still reached. For PHP, the classes and top-level functions
  on its `-` lines are reached. For TS, the module is reached by its path,
  so the importers and `vi.mock`s that no longer resolve still match.
- **A symbol:** `Class::method`, a class, a function, or a TS export.
- **A route:** `"METHOD /path"`.
- **A hook name.**
- **A list:** `--files-from <file>` reads one target per line; `#` starts a
  comment.

**The four sources.** Each reason is labelled with its source.
1. **`map`: relationships.**
   - **PHP references** to the reached classes, methods and functions, in
     every plugin, tests included: `use` imports, static calls and `::class`,
     and `new`. An instance call `->m()` in a file that references the class
     is **`map-approximate`**, because the receiver's type is unknown.
   - **References in source files** are followed one level. The method
     holding the reference is reached as a caller (with the methods of its
     class that call it), so its tests are worth running. A reference
     inside a route handler reaches that route; one inside a method that
     fires a hook reaches the hook. The handler file's name is then searched
     as text too, which is how a test that reads the endpoint's source is
     found. A calling function is reached the same way. Callers of those
     callers are not followed; the ones that have any are listed as
     `php-caller-not-followed`, and so is top-level code that calls the
     change (what runs it is unknown).
   - **Traits:** `C::m()` or `self::m()` in a class that uses a trait
     declaring `m` counts as a call of the trait's method.
   - **Routes** reach their handler methods and their frontend client
     functions.
   - **Hooks** reach the other side: listener callbacks for a fired hook,
     fire sites for a listened one.
   - **TS importers** of the reached modules are followed up to
     **3 hops**, with the hop count in the reason. At hop 1 from a client
     function or export, a named import has to name it. A test importing a
     hop-3 module is still a candidate, at hop 4. An `import type` is not
     followed: tsc checks it, and no test runs it.
   - **Test files** that import or reference any of the above are
     candidates.
2. **`mention-path`, `mention-text`, `mention-comment`: text in test
   files.** These are the class names, distinctive method names, file
   basenames, route paths and hook names reached above. A mention in a
   quoted path means the test reads that file: a **source scan**. Every
   line of the test is read, and the strongest mention wins (a source scan,
   then code, then a comment), so a docblock naming the file above the
   scan does not hide it. A test that names the change only in a comment
   is shown apart, with no command. Names that are too short or too generic are not searched, and
   are listed. PHP names are searched in PHP tests and TS names in frontend
   tests; route paths in both. A TS module's name is searched only within
   2 hops of the change. A PHP file's name is searched only when the file
   is a target, registers a reached route, or fires or listens to a
   reached hook.
3. **`mock`: path-based mocks.** A frontend test whose
   `vi.mock("<path>")` (`@/` alias or relative) names a reached module.
4. **`fixture`: copied contract fixtures.** Every `*.contract.json`, in any
   repo, whose `contract` field names a reached route. Every copy is
   listed, with the tests in its own repo that load it, by import or by
   name. A fixture whose contract matches no registered route is
   unresolved.

A PHP file under `tests/` that is not a `*Test.php` (a stub or a fake) is not
a test. Its strongest match goes to the tests that load it: by `require` or
`include`, by a quoted path to it, or by using a class it declares. The
name alone, in prose, is not enough. A suite's phpunit `bootstrap=` file
loads for every test in that suite, so a match there is listed as
`suite-bootstrap` rather than naming every test.

**Commands.** These come from each plugin's `composer.json` scripts and the
`<directory>` entries of the phpunit config each script uses:
- bcc-core and bcc-search: `composer test -- --filter <Class>`;
- bcc-trust: `composer test -- --filter <Class>` for unit tests, and
  `composer test:integration -- --filter <Class>` for integration tests,
  which need the throwaway MySQL database and the `PHPRC` php.ini in
  `docs/ai/CONVENTIONS.md` §7;
- bcc-frontend: `npm test -- <paths>`.

`--filter` matches class names as a pattern, so it can also run a test whose
name contains another's. That widens the run; it never narrows it.

**Tiers.** Each test takes the tier of its strongest reason:
- **`run-now`: the test names the change itself.** It references a
  changed class, method, constant or function (an instance call by the method's name
  counts, in a test that references the class). Or it imports or mocks a
  changed module, or names a changed hook or method in code (`has_action('x')`,
  `new ReflectionMethod(C::class, 'm')`). Or it loads a copied contract
  fixture of a changed route, or source-scans a changed file. A changed
  test file is run-now too.
- **`worth-running`: first-hop importers and callers.** It references a
  route handler or a hook listener the change reaches, imports a module
  within 2 hops, mocks a direct importer, or loads a fixture or
  source-scans a file that the change reaches.
- **`indirect`: CI covers it.** A TS import at hop 3 or 4, a mock further
  out, a text-only mention, or anything reached through an approximate
  instance call (marked `[approximate]` in the Reached list).

"Changed" means a target, or, with changed lines, a declaration those
lines fall in. The Reached list marks such items `[changed]`.

Each repo gets cumulative commands, one per suite:
1. `run-now`;
2. `run-now + worth-running`;
3. `all`.

A command a wider tier adds nothing to is left out. The tiers order the
list; they never drop a test.

**What to run.**
1. Run the `run-now` command locally first. Run-now holds the tests that
   name the change, not every test that exercises it: tests of direct
   callers are worth-running, and callers further out appear only under
   Unresolved.
2. When the change alters behaviour other code relies on (not a pure
   refactor), also run the `run-now + worth-running` command.
3. Read the Unresolved list. `target-not-found`, `php-caller-not-followed`,
   `ts-hop-cap` and `suite-bootstrap` mark where the map stopped.

The tool suggests; CI still runs every suite.

**Unresolved, listed explicitly:**
- dynamic hooks in the reached code (`hook-dynamic`);
- dynamic `import()`, `require()` or `vi.mock()` (`ts-dynamic`);
- approximate instance calls (`php-instance-call`);
- callers of the change's callers, not followed (`php-caller-not-followed`);
- modules at the hop cap with importers not followed (`ts-hop-cap`);
- modules whose importers take only types (`ts-type-only`);
- reached routes with no client (`route-no-client`);
- fixtures that are unreadable, match no route, or are loaded by no test
  (`fixture-unreadable`, `fixture-no-route`, `fixture-unloaded`);
- support files no test loads (`support-file-unloaded`);
- a suite bootstrap that matches: it loads for every test in the suite (`suite-bootstrap`);
- names not searched as text (`mention-not-searched`);
- targets not found (`target-not-found`).

**Limits.**
- PHP references are followed one level from the change, plus route
  handler, hook, trait and in-class hops. A test that reaches the change
  only through a longer call chain is missed unless it names the code; the
  callers where the chain stops are listed (`php-caller-not-followed`).
- A deleted declaration is found by its `-` line (`function name(`, a
  class `const`, a run-time `export`). A deleted declaration that doesn't
  match those shapes counts only at the code around it.
- Frontend importers stop at 3 hops; tests importing a hop-3 module are
  the last candidates (hop 4).
- A change to a widely shared module (the API client, a response helper
  every endpoint uses) reaches most of a repo's tests. The list is then
  long by design: start from run-now, as above. Without changed lines, a file target
  is all of its declarations, so run-now is broad too; give the lines or
  `--diff`.
- Narrowing works on declarations, not statements. A changed line anywhere
  in a method reaches every caller of that method.
- Text mentions are a heuristic. A test that builds a file path or a name
  at run time is not seen.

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
