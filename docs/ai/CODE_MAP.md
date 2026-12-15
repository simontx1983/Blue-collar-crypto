# Finding code by feature

Start with a feature name or a page URL, then read only the relevant code.
The finder covers the main feature areas across the umbrella, three custom
plugins and frontend. It returns navigation leads rather than a complete
dependency graph. Business rules remain in the canonical documents.

```sh
php scripts/impact/bcc-find.php features
php scripts/impact/bcc-find.php feature "validator claim"
php scripts/impact/bcc-find.php feature "join community"
php scripts/impact/bcc-find.php feature "search suggestions"
php scripts/impact/bcc-find.php feature "https://bluecollarcrypto.io/communities?page=2"
php scripts/impact/bcc-find.php file ClaimService
php scripts/impact/bcc-find.php symbol "ClaimService::claim" --repo bcc-trust
php scripts/impact/bcc-find.php check
```

On PowerShell, quote URL queries as above. On Git Bash, keep a URL or a path
query inside the quoted argument; if MSYS rewrites a leading `/`, use the
full public URL. The commands use PHP and Git already used by this project.

## A small reading sequence

1. Query a feature. Names, aliases and URLs are in
   [`scripts/impact/features.json`](../../scripts/impact/features.json).
   A feature can have several entry points: page/component, hook, client,
   endpoint, service or writer. These are starting locations, not an assertion
   that every listed file calls the next one.
2. Read the returned client or endpoint. Run the returned `impact` command
   to locate its route registration, handler, callers and **exact contract
   heading**. For example, search suggestions returns `client
   getSearchSuggestions` and `route "GET /bcc/v1/cards/search"`.
3. Read that contract section and the relevant feature/registry section.
   A document path in the output is a source pointer; do not load the entire
   API contract or registry to answer one question. The
   [feature guide](FEATURES.md), [pattern registry](../pattern-registry.md),
   [glossary](../glossary.md), [schema](../database-schema.md) and
   [cron registry](../cron-registry.md) retain their existing roles.
4. After choosing the actual change target, run
   `bcc-impact.php tests <repo:path | symbol | route | hook>` or its `--diff`
   mode. Follow its tiers and read its Unresolved list as described in the
   [impact-map guide](../../scripts/impact/README.md).

The impact map reads **checkout files**, while the finder reads committed
Git objects. Its provenance is separate. Feature output includes explicit
`--root`, `--plugins-dir` and `--frontend` options when all source checkout
heads match the selected refs and their working trees are clean. Otherwise
it prints placeholders and a warning: prepare matching clean worktrees or
read-only source snapshots, replace those paths and then run the command.
Re-check those inputs if another session changes a checkout. A fresh umbrella
worktree needs the overrides even when the finder itself can read all refs.

## Worktrees and source revisions

The finder reads **Git objects at `origin/main`**, independent of a live
checkout's branch or uncommitted files. It never fetches, writes an index,
starts a server or changes a checkout. Fetch the source repos explicitly
before a lookup that must reflect current remote main: `origin/main` is
only the locally cached ref. Revisions in output identify exactly what was
read, not the present state of production or a guarantee of remote freshness.

A fresh umbrella worktree has no sibling repos. Point the finder at a full
checkout, while running the script and catalog from the branch under review:

```sh
php scripts/impact/bcc-find.php feature "validator claim" --root "<full umbrella checkout>"
php scripts/impact/bcc-find.php symbol ClaimService --root "<full umbrella checkout>" --repo bcc-trust
```

`--plugins-dir` and `--frontend` accept different source checkouts.
`--ref HEAD` selects their committed branch heads; `--ref <name>` selects
the same ref name in every consulted repo. For a branch-specific symbol
query, narrow with `--repo` and point that repo's input at its worktree.
No command reads uncommitted edits. Missing repos or refs fail with exit 2;
a nested directory that merely belongs to the umbrella is not accepted as
a separate plugin checkout.

The report carries the finder's own commit, script hash, catalog hash,
selected source revisions and whether each checkout **head** matches its
selected ref, plus checkout cleanliness for relationship follow-ups. The default catalog comes from beside the executing script,
so a PR's new aliases can be tried against existing source refs.

## Keeping the map useful

- Add an alias or entry point in `features.json` when a feature moves.
  Keep descriptions short and link the canonical explanation.
- `check` validates all catalog file targets at the selected source
  revisions. A missing/renamed file is `target-not-found` and exits 1.
  Markdown anchors and behavior are not validated by this command.
- Catalog baseline revisions identify where its paths were last checked.
  A changed revision prints a warning to run `check`; it does not pretend
  every intervening commit invalidates every feature. After checking the
  relevant feature mappings, update the affected baselines in the same PR.
- `features` lists catalog contents without requiring sibling repos. Its
  output explicitly says source paths have not been checked.

## Coverage and limits

The catalog covers feature areas, including admin, indexing and shared
infrastructure. File and symbol searches derive locations on demand from
tracked first-party source. Plugin `app/`, `src/`, `includes/`, `migrations/`,
`assets/`, `scripts/`, `docs/` and root PHP/TS/Markdown files are included;
umbrella source/docs and frontend source/docs use the same explicit scope.
Dependencies, tests/fixtures, hidden directories, generated build trees,
lock files and private environment files are excluded. File search covers
PHP, TS/TSX, JS/MJS, CSS, Markdown and shell files; binary assets are outside
the source-location finder.

PHP symbols reuse the impact map's declaration parser. TypeScript symbols
reuse its lexer and top-level declaration detector; destructured variables,
re-exports, anonymous defaults and members inside a TS class are not indexed.
The result is a declaration lookup, not a language-server type graph.
Comments or strings mentioning a symbol are not definitions. No caller
results means nothing about whether a feature is used: use the existing
impact map and structural search for relationships.

URLs are matched against catalog templates. Pagination, fragments and
tracking parameters are ignored; `tab` and `kind` are preserved. Several
features can share a page, and every matching lead is kept rather than
silently choosing one. Legacy route aliases point to `src/lib/route-moves.ts`
as the source to verify the current redirect.

Default result output is limited to eight matches (`--limit 1..50`). Symbol
parsing stops at 400 candidate files and exits 2 with `partial: true` if the
cap is reached; narrow the name or choose `--repo`. `--json` includes the
same limits, ambiguity and provenance. Exit 0 means found/valid, exit 1
means no match or a stale catalog target, and exit 2 means input/read failure
or incomplete symbol coverage. An empty result is never proof of unused code.

Targeted regression command:

```sh
bash scripts/run-logged.sh code-finder -- php scripts/tests/code-finder.test.php
```

`scripts/tests/agent/code-finder.test.sh` launches the same acceptance test
through the existing CI discovery for agent tooling; no CI settings change
is required.
