# Conventions

These rules apply to every agent and every human. Every rule has a reason, and usually a past incident behind it.

Where a rule is enforced mechanically, the enforcing script is named. The script is the authority: if this page and the script disagree, trust the script, fix this page, and say so in your PR.

## 0. The first rule: §11, reuse before you write

Before writing or modifying code anywhere, do the **cross-codebase duplicate scan** defined in the root [`CLAUDE.md`](../../CLAUDE.md) §11.
- **Search:** the current repo, `bcc-global-library/`, [`docs/pattern-registry.md`](../pattern-registry.md), and any referenced repo.
- **Prefer:** REUSE or EXTEND. Parallel implementations are a guardrail violation.
- **Report:** produce the CROSS-CODEBASE SCAN REPORT in the shape given in [`docs/prompts/duplicate-scan.md`](../prompts/duplicate-scan.md). It must include at least one real search and concrete file paths.
- **Claude Code:** the `/duplicate-scan` skill does this.
- **Without the skill:** do it by hand with `rg`, and put the report in your PR description.

## 1. Backend rules §1–§9 (all bcc-* plugins)

These were previously written only in the gitignored `bcc-trust/CLAUDE.md`, so a fresh clone could not see them. This section is now the tracked copy. Local agent files may add to these rules but never relax them.

1. **Repository-only DB access.** All `$wpdb` lives in `app/Domain/*/Repositories/` or `app/Infrastructure/`. Each documented exception is commented in place (for example `TransactionManager`).
2. **No `SELECT *`.** Use explicit column lists, usually `private const COLUMNS`.
3. **No queries in templates.** Templates receive data from controllers or services.
4. **Bounded queries.** Every `SELECT` has a `LIMIT`, a unique-key filter, a bounded `IN ()`, or is an aggregate.
5. **Cache invalidation by generation counters.** Write paths increment a generation counter, and read paths key their cache by it.
6. **PHPStan level 8, with no `@var` or `assert()` overrides.** Fix the types; don't suppress them.
7. **No named parameters in cross-plugin calls.** Pass arguments positionally, to keep compiled autoloads stable under composer dump.
8. **No user-facing UI in PHP.** PHP returns arrays, DTOs or JSON over REST. No shortcodes, no block types, no `templates/`, and no echoed HTML in services or controllers.
   - Exception: wp-admin pages and admin notices (paths under `*/Admin/`, `admin_notices` subscribers, methods named `*Notice`).
   - The admin split is locked; see [ARCHITECTURE.md](ARCHITECTURE.md) §3.9.
   - Enforced by `bcc-trust:scripts/arch-guardrails.sh`, rules 6–9.
9. **Load-bearing contract, verified rather than assumed.** Every `/wp-json/bcc/v1/` and `/wp-json/bcc-trust/v1/` response conforms to the contract (§1.4–§1.5), and `Envelope` wraps it automatically.
   - A PR touching `app/Domain/*/REST/` or a view-model builder **must** run `bash scripts/arch-guardrails.sh --with-contract`, which calls `scripts/api-contract-check.sh` against the live local site.
   - Claude Code can also use the `api-contract-guard` skill mid-flow. It wraps the same check plus a manual diff against the contract doc and `bcc-frontend/src/lib/api/types.ts`. The skill is in addition to the script, not instead of it.
   - **A contract break is P0.**

**Additional backend rules:**
- **Fail closed** on any read that decides access, visibility, moderation, a list's completeness, or suspension ([DATABASE.md](DATABASE.md) "Fail-closed reads"). Use `ProbesReads` and `GuardsReadFailures`; never `?: []` on such a read.
- **PeepSo writes** go only through `bcc-core:src/PeepSo/*Writer.php`. Any `PeepSoGroupWriter::join` must come after a BCC server-side gate (the `peepso-write-guard` skill checks this).
- **One implementation per primitive.** Crypto, address parsing, trust score (`TrustScoreService`), feed ranking (`FeedRankingService`) and notification dispatch each have exactly one home. Look it up in [`pattern-registry.md`](../pattern-registry.md).
- **Degradation metrics.** A new degradation subsystem or event registers in the bcc-core map **and** in both `pattern-registry.md` and `GOLDEN_PATHS.md`. `scripts/subsystem-count-guard.php` regex-scans those docs for `name (N events)` and `name / N events`, and fails on drift. `record()` takes literal arguments.
- **New tables** need a `| wp_bcc_… | ~rows | Purpose | Owning code | Status |` row in [`docs/database-schema.md`](../database-schema.md), otherwise `scripts/schema-drift-guard.php` fails.
- **New cron hooks** register in the expected-hooks filter and in [`docs/cron-registry.md`](../cron-registry.md).
- **Docs cite symbols, not line numbers.** Line numbers rot.
- **Before sizing a refactor,** grep and count the real call sites.

## 2. Frontend rules (`bcc-frontend`)

The canonical sources, both tracked in that repo, are:
- `bcc-frontend:CLAUDE.md`, the working rules;
- `bcc-frontend:docs/frontend-doctrine.md`, the reasons behind them. §5 is the visual canon and wins any conflict.

The summary below is for orientation:
- **No business logic.**
  - Scores, tiers, ranks, permissions and labels come from the API.
  - You may branch on a server enum; you may never derive a value.
  - Permissions are read via `src/lib/permissions.ts`.
- **No raw `fetch()` outside the API clients** (`src/lib/api/client.ts`, `bcc-trust-client.ts`, plus the documented exceptions). [DISCREPANCY] The doctrine's allowlist omits a few same-origin NextAuth calls in `src/lib/auth/`.
- **Hooks** live one per capability in `src/hooks/`.
  - They return the React Query shape `{data, isLoading, error, …}`.
  - The `queryKey` covers every input, and `enabled` gates queries whose inputs aren't ready.
  - Server state is never mirrored into `useState`.
- **No `as any`.** ESLint errors on `no-explicit-any`. TypeScript is strict, plus `exactOptionalPropertyTypes` and `noUncheckedIndexedAccess`.
- **Server/client boundaries** (each rule traces to a past Vercel build failure):
  - `useSearchParams()` needs `<Suspense>`;
  - never import `next-auth/react` in a server file;
  - `SessionProvider` lives only in `providers.tsx`;
  - server components import shared helpers only from **hook-free, JSX-free** modules.
- **Never cache authed or personalised responses.** Only anonymous server reads get `revalidate`.
- **Colour.**
  - Every colour is a token defined in `src/app/globals.css`. No raw hex, no `rgb()`/`hsl()` literals, no named Tailwind palette classes such as `text-red-500` or `bg-white`.
  - App code uses the *aesthetic* names: `--safety`, `--weld`, `--verified`, `--blueprint` and their Tailwind aliases such as `text-safety`. The *brand-namespace* spellings (`--bcc-safety` and the rest) are reserved for the brand layer and for `src/components/cards/`.
  - Text colour must match its surface family: theme surfaces vs the fixed cream/ink "paper" surfaces. Mixing them is the most repeated bug.
  - Enforced by the umbrella `.claude/hooks/color-token-check.sh` (Claude only) and by source-scan tests in `src/app/` (everyone). See `frontend-doctrine.md` §5.4.
- **Motion.** Every animation respects `usePrefersReducedMotion()` and falls back to a static state, not a shorter animation.
- **Tap targets.**
  - About 44px for primary controls (`HIT_AREA_44`); 36px only for dense chips.
  - Enforced by `src/app/f317-tap-targets.test.ts` and similar tests.
- **Responsive.** The primary target is 375px wide, with a floor of 360px. A component that breaks at 375px is not done.
- **Feed and card components are memoised**, and parents pass stable callbacks.
- **Browser storage** keys are viewer-scoped (`scopedKey`); a guard test fails on unclassified `bcc*` keys.
- **Errors.** Branch on `err.code`, never on `err.message`.
- **Commits in bcc-frontend use `type(scope): description` with NO `Co-Authored-By` trailer** (that repo's rule).

## 3. Contract changes

The contract is [`docs/api-contract-v1.md`](../api-contract-v1.md), in the umbrella repo.

**What changes together.** A response shape change touches three places at once:
1. the PHP builder (plugin PR);
2. the contract (umbrella PR);
3. `bcc-frontend:src/lib/api/types.ts` (frontend PR).

Nothing checks `types.ts` automatically.

**Numbering:**
- An unmerged contract PR uses the literal **`v1.NEXT`** in its changelog heading, inline markers and title.
- Real numbers (`v1.264`, …) are assigned **at merge time, in merge order**, by the ops session that merges contract PRs (see [HANDOFF.md](HANDOFF.md) "Who merges"). It also updates the Status line. Only one session numbers at a time, or numbers collide.
- The changelog is newest-first, so the new entry must sit above the current top entry.
- Two open contract PRs both insert above the same top entry, so the second conflicts as soon as the first merges. Merge `main` into it, keep both entries, then re-run CI on the new head and follow the merge-gate procedure for a changed head.

**A route PR and its contract merge back to back.**
- `scripts/contract-parity-guard.php` fails every umbrella PR while a registered route is undocumented.
- So never merge a plugin PR that adds `register_rest_route` until its contract PR is ready to merge within minutes.
- This has broken umbrella CI twice: on 2026-11-24 and 2026-11-25.

**What the guard fails on.** Every kind of drift fails. A route registered in PHP must either be documented in §4 (a `#### \`METHOD /path\`` heading) or be added to the guard's `EXEMPT_INTERNAL` allowlist with a reason. A stale allowlist entry also fails.

**Retired routes.** A route kept as a `#### METHOD /path` heading still counts as declared. Delete or reword the heading when the route goes.

**Route arguments must be literals** so the guard can resolve them.

## 4. Copy and vocabulary

- **No cadence-pressure copy:** no streaks, "days since", "you haven't…" or "you should…" ([`cadence-pressure-policy.md`](../cadence-pressure-policy.md)).
  - `scripts/cadence-pressure-guard.sh` checks operator-facing copy: the frontend's `src/app`, `src/components` and `src/lib/copy.ts`, plus four bcc-trust services that emit user-facing strings. It prints the scan root and a per-path file count on every run, and refuses (exit 1) when any scope path resolves to no file, so a run that read nothing cannot report PASS.
  - ⚠ **From a branch worktree, point it at the checkouts** — the scope paths resolve from the umbrella root, so a bare run elsewhere matched none of them and scanned the policy doc alone. Same variables as `dependency-audit.sh`:
    `BCC_FRONTEND_DIR=/path/to/worktree bash scripts/cadence-pressure-guard.sh`. Naming paths as arguments also works, but prefer the variable: a path you forget to name is simply not scanned.
  - **Run it before merging any branch that adds or changes such copy.** Umbrella CI checks the sibling repos only at their default-branch tip, so a frontend or plugin PR is not checked before it merges.
  - The scope itself is fixed (those paths, not a diff), so the guard always answers for a whole tree — the variables above choose which tree.
  - Override only inline, with `cadence-pressure-guard:allow — <reason>` on the same or the preceding line.
- **Never price.** No market data in copy or storage ([PROJECT.md](PROJECT.md)).
- **No public dates** of verification, claim or join (join date is month only).
- **Display vocabulary** is listed in [PROJECT.md](PROJECT.md). Wire names stay frozen.

## 5. Git, PRs and commits

| Rule | Why |
|---|---|
| One branch per change, off a fresh `origin/main`. Never commit to `main` directly | Isolation; reviewability |
| Commit format: `type(scope): description` | Consistent history |
| Never write a closing keyword (`fixes #N`, `closes #N`) in a **commit message**: GitHub closes the issue even when the sentence negates it. Write `Relates to #N`. Check `closingIssuesReferences` is empty before merging | Issues were closed by accident |
| Never force-push a branch once it is pushed. Add commits; update by merging `origin/main` in | A force-push voids approvals and loses review context |
| Never skip hooks (`--no-verify`, `core.hooksPath`), even on throwaway commits | Hooks are part of the guardrails |
| Never merge with `gh pr merge --admin`, and never change branch protection or rulesets | Both bypass the required checks; protection is the owner's decision |
| **Security wording in public repos:** PR titles and bodies, commits, comments, docblocks, test names and contract entries for a security fix describe the *guarantee*, not the attack, until the fix is in production. Reference the private tracker as `F-NNN (private tracker)` | These repos are public; see [SECURITY.md](SECURITY.md) |
| No production data in public artifacts: no counts, user or post ids, hosts or environment details in PRs, commits, fixtures or docblocks | The same disclosure rule applies |
| Cite an `F-NNN` tracker number only if the coordinator or tracker keeper gave it to you | A wrong number in a commit can't be fixed without a force-push |
| Quote SHAs, PR numbers and branch names only from **printed command output**, never from memory | Misremembered SHAs caused wrong merges |
| Never delete long-lived `*/dev-*` personal branches; merge their PRs without `--delete-branch` | They belong to another engineer |
| Stacked PRs: retarget the child to `main` **before** merging its base. `--delete-branch` on the base closes the child | Lost PRs |
| Always pass `--repo`/`-R` to `gh pr …` | Five repos are on disk; the wrong one gets edited |
| Merge with `gh pr merge <N> --merge --match-head-commit <reviewed-sha>`, after `php scripts/review-record-check.php <repo> <N>` passes ([HANDOFF.md](HANDOFF.md) "Review format") | Never merge a head that wasn't reviewed on the PR |
| Stage explicit paths; never `git add -A` in shared checkouts. bcc-trust tracks `vendor/`, so don't stage regenerated autoloads by accident | Accidental commits |

For Claude Code, the hook `.claude/hooks/bash-guard.mjs` (Bash and PowerShell tools) blocks the bypasses above mechanically: `--no-verify`, `commit -n`, `core.hooksPath` overrides (including `git config core.hooksPath`), `--no-gpg-sign`, force pushes (`--force`, `-f`, `--force-with-lease`, `--mirror`, `+refspec`, and their abbreviations), `gh pr merge --admin`, and `gh api` writes to branch protection or rulesets. It matches shell-parsed flags, so a commit message that only *mentions* them is allowed. It also checks the commands the shell runs on the way: command substitutions, `bash -c`, `eval`, `cmd /c`, and PowerShell `-Command` and `Invoke-Expression`. Nesting deeper than 8 levels is blocked. An agent without the hook follows the same rules by convention, and CI branch protection is the shared backstop. If the hook blocks something you believe is needed, stop and ask the owner; never work around it.

The hook requires literal Actions item IDs for `gh api` writes except DELETE. For variable run IDs, use `gh run rerun` or `gh run cancel`. The hook parses grouped short options before checking a command runner's wrapped command.

### Dependency updates

- **Dependabot today:** the umbrella, bcc-core, bcc-search and bcc-trust each have a `.github/dependabot.yml` for their GitHub Actions.
  - It runs weekly, on Monday morning: minor and patch updates as one grouped PR, a major update as its own PR. A new release waits 7 days before it is offered.
  - At most 2 Dependabot PRs are open per repo, so two open major PRs hold back the grouped minor and patch PR until one is merged or closed.
  - composer is left out of the plugin files on purpose (next bullet).
- **Plugin security updates are off.** Dependabot security updates are switched off in bcc-core, bcc-search and bcc-trust (the owner's decision, 2026-12-01); Dependabot alerts stay on.
- **Still to come:** bcc-frontend's config (npm and Actions). Its grouping is described here by the PR that adds it.
- **Composer: never merge a Dependabot PR lock-only.** The plugins commit `vendor/`, and that is what deploys, so a PR that changes only `composer.lock` changes nothing that ships. With composer out of the config and security updates off, none should appear. If one does, an agent either rebuilds `vendor/` on the branch, or closes the PR and opens a proper one. To rebuild:
  1. `composer update <package>`;
  2. `composer install --no-dev --optimize-autoloader`;
  3. commit `composer.lock` and `vendor/` together;
  4. run `php scripts/composer-classmap-guard.php` (bcc-core and bcc-trust carry it).
- **Merging a Dependabot PR (approval gate 5).** A Dependabot Actions PR edits `.github/workflows/`, which is CI configuration under [HANDOFF.md](HANDOFF.md) gate 5.
  - **Standing owner approval (2026-12-01):** agents may merge, after an independent review, Dependabot PRs that change only the version reference of an action already in use. That means no new actions, and no permission, trigger, secret or `run:` changes.
  - The reviewer of each such PR confirms in the review that the diff is version-reference-only.
  - For a **major** version, the reviewer also reads the action's release notes: a major can change behaviour, such as how credentials are handled or the runtime, behind a one-line diff.
  - **Deploy workflows are excluded (owner's decision, 2026-12-01):** a Dependabot PR that touches a deploy workflow (`deploy.yml`, which uses production secrets) is not covered by the standing approval and always needs the owner's OK, even for a version-reference-only change.
  - A Dependabot PR that touches any other workflow reading production secrets, such as the umbrella's scheduled `site-url-guard.yml`, which doesn't deploy, needs the owner's OK until he rules otherwise.
  - Anything else needs the owner's explicit OK under gate 5.
  - Other Dependabot PRs (npm, composer) are reviewed like any other PR: an independent review recorded on the PR (a second one where [HANDOFF.md](HANDOFF.md) "Review format" asks for it); ops merges. Nobody merges or closes one without the coordinator.
  - **Reviewing an npm lock-only bump:** a lock diff says nothing about behaviour. Check that the changed entry's `integrity` matches the registry (`npm view <pkg>@<version> dist.integrity`), find what uses the package (`npm ls <pkg>`), and exercise that consumer with the new version.
- **Audits:** `bash scripts/dependency-audit.sh` runs `composer audit` per plugin and `npm audit` for bcc-frontend against `origin/main`.
  - It prints counts by severity only, and each repo's line names the SHA audited and says when the fetch failed or was skipped.
  - It writes the full reports outside the repos (`~/.agent-metrics/dependency-audit/`), and always exits 0.
  - It is local on purpose: CI logs on these public repos are public, so it refuses to run in CI.
- **A real vulnerability** goes to the coordinator, who mints the tracker number. Never paste audit or alert details into a PR, issue or comment; the fix PR uses fix-level wording ([SECURITY.md](SECURITY.md)).

## 6. Review and merge

- **Who must agree:** at least one independent reviewer's APPROVE at the head SHA, plus the coordinator's agreement. Ops merges (R19).
  - **The implementer never reviews its own change.** Roles and the independence rule are in [HANDOFF.md](HANDOFF.md).
  - All agents share one GitHub account, so reviews are recorded as PR comments in the standard format ([HANDOFF.md](HANDOFF.md) "Review format").
  - Only CI checks and force-push/deletion protection are enforced by GitHub itself. Everything else here is procedural, and binding.
- **Frontend PRs** need one independent reviewer, or a second one when the change is risky ([HANDOFF.md](HANDOFF.md) "Review format"), and must be safe against the **backend currently in production**, not against `main`. A frontend merge goes live on Vercel immediately; backend merges wait for the next manual deploy.
- **High-risk frontend PRs** also need the **owner's explicit approval** before merging. High-risk means auth, authorisation, wallets, anything financial, sensitive member data, security, or other high-risk production behaviour ([HANDOFF.md](HANDOFF.md) gate 2).
- **Read the Vercel check on frontend PRs.** `next build` runs only there, and it catches server/client import errors that tsc and vitest miss.
- **Check fixtures against the real emitter.** A hand-made test fixture can pass while production breaks; grep the server builder.
- **Before merging:**
  - `php scripts/review-record-check.php <repo> <N>` passes (the required reviews are posted on the PR at its head);
  - the head equals the reviewed SHA;
  - CI is green on that head;
  - `closingIssuesReferences` is empty;
  - a code PR's body holds its §11 CROSS-CODEBASE SCAN REPORT (§0), and its Handoff section is current.
- **Merge order:**
  - a docs PR describing code in another repo merges after that code;
  - a contract PR merges right after its route PR.
- **Two green PRs that share a collaborator can break `main` together.** After merging the first, give the second a fresh run against the new `main`: close and reopen the PR. Re-running its jobs reuses the merge commit the old run built, so it tests the old `main` again. A cancelled run is not a green run.
- **Procedures:** reviewing is in [`.claude/skills/pr-review/SKILL.md`](../../.claude/skills/pr-review/SKILL.md) (including how to see which `main` a green run tested). The merge steps, including contract numbering, are in [`.claude/skills/merge-gate/SKILL.md`](../../.claude/skills/merge-gate/SKILL.md).
- **Security-sensitive PRs.** A change to sign-in, wallets, money, private member data or security gets a second review, and that second one is a security review; if in doubt, two. A REST, on-chain signal writer, cron or user-input change outside that list gets one review, and that reviewer goes through the security checks for it: input, permissions, throttling, and what the answer reveals ([SECURITY.md](SECURITY.md) "When a security review is required"). In Claude Code, `/security-review` is a built-in command, not a project skill. Fix findings or get explicit sign-off.
- **Admin and analytics PRs** (wp-admin screens, the frontend's admin and analytics pages, and the REST endpoints behind them) carry two lines in the PR body, and reviewers check both (owner, 2026-12-02):
  - `N+1: checked — <how>`: no query per row inside a loop; use a batched read, a bounded `IN ()` or cache priming;
  - `Cache: <what is cached and how it is invalidated, or why it stays live>`: heavy reads (counts, facets, dashboards) are cached under generation-counter keys that every write path bumps. Capability checks and nonces are never cached, a per-user result never sits under a shared key, and a list that must show an action's result at once stays live or uses per-user keys plus a bump on the action.
  - `scripts/bcc-query-floor-probe.php`, a temporary diagnostic, counts queries per request. It is not a CLI script: load it as a mu-plugin on the local site, and it writes one line per request to the PHP error log; with `SAVEQUERIES` on, it adds per-pattern counts.
- **Acting on findings** (as the implementer): check each finding against the code before changing anything; fix, rebut with evidence, or ask. Steps: [`.claude/skills/receiving-code-review/SKILL.md`](../../.claude/skills/receiving-code-review/SKILL.md).

## 7. Testing

| Repo | Command (from the repo root) | CI |
|---|---|---|
| bcc-core | `composer test` (phpunit); PHPStan via `vendor/bin/phpstan analyse` | PHPStan L8 + PHPUnit (required) + classmap guard |
| bcc-search | `composer test` | `php -l` + PHPStan L8 + PHPUnit (required); checks out bcc-core |
| bcc-trust | `composer test` (filter to touching tests); `composer test:integration`; **`bash scripts/phpstan-local.sh <changed path>`** for local PHPStan; `bash scripts/arch-guardrails.sh bcc-trust`; `php scripts/golden-staleness-guard.php`. All `scripts/` paths here are bcc-trust's own `scripts/`. Don't run `composer phpstan` locally: it analyses the whole tree, it is CI's command, and installing the dev tools for it rewrites the tracked `vendor/composer/autoload_*` files. `phpstan-local.sh` restores them (see `bcc-trust:docs/running-phpstan-locally.md`) | PHPStan + unit + guardrails + mutation controls (required); MySQL integration (required); MariaDB integration and DB mutation controls (not required) |
| bcc-frontend | `npm run typecheck`; `npm run lint` (this is `next lint`, **not** `npx eslint`); `npm test -- <paths>` | tsc + lint + knip (dead files) + vitest (required). `next build` runs only on Vercel |
| umbrella | `php scripts/contract-parity-guard.php`; `php scripts/subsystem-count-guard.php`; `php scripts/schema-drift-guard.php`; `php scripts/dead-file-scan.php`; `bash scripts/cadence-pressure-guard.sh`. Run them from a checkout that has the plugin trees under `app/public/wp-content/plugins/`. Without them the guards refuse to run (exit 2) | Cross-repo guards (required). It checks out the other four repos at their default-branch tip |
| umbrella (report-only) | `php scripts/docs-staleness-guard.php` — documentation drift. ⚠ NOT one of the required guards above: it never fails, by construction. Its regression harness `bash scripts/tests/docs-staleness-guard.test.sh` IS blocking, because a guard that cannot go red has to have its own correctness pinned somewhere | Runs in the same cross-repo guards job, so the citation checks see the sibling trees |

**Local test scope.** This is a standing rule from the project owner; the development PC is shared by many agents.
- **Run locally:**
  - every test that **touches** your change (grep the tests for the classes, imports and routes you changed);
    - include **indirect** callers: grep for the changed class's callers too, because a suite can reach it through another service with its own doubles, and a new collaborator call then meets a double that can't answer it;
    - in bcc-frontend, source-scan tests anywhere under `src` read other files by path, so grep for each changed file's name (`grep -rln "<FileStem>" src --include=*.test.ts --include=*.test.tsx`) and for directory-walking scans, not just the neighbouring folders;
  - PHPStan on the changed files;
  - arch-guardrails;
  - frontend `tsc` and `next lint`.
- **Leave to CI and Vercel:** full PHPUnit, both-engine integration, full vitest and `next build`.
- **Limits:**
  - at most **one heavy run at a time** (mutation runs count);
  - no new Docker database containers without approval.
- **Report:** say in the PR what ran locally and that CI covers the rest.

**The committed `vendor/` trap** (all three plugins). Each plugin commits `vendor/` because it *is* the deploy artifact, built `--no-dev`. Running PHPUnit or PHPStan locally needs `composer install` with the dev tools, and that rewrites a handful of **tracked** `vendor/composer/*` files.
- **Restore before committing:** `git checkout -- vendor && git clean -fd vendor`.
- **Never** run `composer dump-autoload` or `composer update` to "fix" anything, and never stage `vendor/` changes you didn't intend. The exceptions are a new first-party class in bcc-core or bcc-trust ([TRAPS.md](TRAPS.md) trap 36) and the Dependabot rebuild in §5 "Dependency updates".
- A clean `git status` and working dev tools are mutually exclusive in one checkout. bcc-trust's `scripts/phpstan-local.sh` installs, runs and restores for you.
- That `vendor/` noise hides real work: an uncommitted test file scrolls past unnoticed among the dirtied paths. Before reporting a head, list changes with `vendor/` filtered out (`git status --short -- . ':!vendor'`), and check untracked files separately.
- Full explanation: `bcc-trust:docs/running-phpstan-locally.md`.

**Integration tests** (bcc-trust) need a throwaway MySQL database and PHP with gmp, pdo_sqlite and pdo_mysql. Point `PHPRC` at a php.ini that loads them: `-d extension=` does not reach PHPUnit's separate-process children. Print `memory_limit` in your log. They skip without a database; CI runs them with `--fail-on-skipped`.

**`wp eval-file` harnesses** (the PHP scripts in bcc-trust's `scripts/tests/`) need a real WordPress and don't run in CI. Never point them at the shared local site: they write rows, and its plugin directories may hold another agent's branch (§8). Use a disposable WordPress stack, which needs approval (the Docker limit above). bcc-core loads nothing without the PHP `gmp` extension, and bcc-trust creates no tables until `BCC_ENCRYPTION_KEY` is defined (use a throwaway value). A run that dies midway leaves seed rows behind, so reset the database before rerunning.

**Mutation controls** (`bcc-trust:scripts/tests/MUTATION-CONTROLS.md`):
- Commit before mutating.
- For a guard with N conditions, write N scenarios, each isolating one condition.
- A surviving mutant means a **missing scenario**, not an equivalent mutant.
- `php -l` each mutant and require a real `FAILURES!` line.
- **A wiring test that stubs a collaborator can't catch that collaborator being gutted.** When a change spans a caller and a collaborator, also mutate the collaborator's *body*, and run the suite that exercises the real method. Report which suites a mutation run covered: "N/N killed" is only as strong as that list.
- **First run an unmutated baseline in the same environment, and require its `OK (` line.** A missing result line is BROKEN, never a kill: a broken environment (a restored `--no-dev` autoloader, a stray `NODE_ENV`) fails every mutant and fakes a perfect score.
  - On Windows, PHP `exec()` goes through `cmd.exe`, so quote filters with `escapeshellarg()`: a hand-quoted `|` becomes a pipe, and every mutant reads killed.
  - A mutation whose anchor matched nothing must write nothing and count as BROKEN. Rewriting only the line endings changes the file's checksum, and fakes a result.
  - Once a test harness has been wrong, put mutation controls on the harness itself (flatten the stub, make it ignore a parameter) and check that the suite catches each one.

**Source-scan tests** prove a file *says* something, not that it *does* it. A scan stays green when a guard is made inert (`if (false && …)`) or is passed the wrong argument.
- Assert returned values where you can. When a consumer reads `$x['key']`, check that the producer's `return` actually includes that key: a `?? null` default turns a missing key into a plausible value.
- When a scan is all you have, pin the condition and the arguments, not just the call, and say in its docblock that it guards against drift, not correctness.

**Never claim more than a bounded test showed.** State which conditions you exercised and which you didn't.

**Evidence before "done".**
- **Say "done", "fixed" or "passing" only with fresh evidence.** That means output from the checks you ran on the current code (the touching tests and static checks above) and, before merge, the CI result on the head. Quote the command and its result line in the PR (not local log paths: they name your home directory, and these repos are public). Never report a pass from memory.
- **A bug fix comes with a regression test that demonstrates the bug, where practical.** Write the test first, watch it fail for the bug's reason, then fix and watch it pass.
  - Reverting the production fix to show the failure again is **not** required for every fix. bcc-trust's mutation controls (above) are where that is done systematically.
  - When a failing-first test isn't practical (production-only data, timing, an external provider), say so in the PR and name what demonstrates the fix instead.
- **Check a peer's or subagent's claim before you relay it or act on it.** "Tests pass", "fixed" and "none found" need their printed output, or a re-run of the touching test.
- Debugging a failure: [`.claude/skills/systematic-debugging/SKILL.md`](../../.claude/skills/systematic-debugging/SKILL.md), root cause before fix.

**Guards that scanned nothing.** The guards used to print PASS after scanning nothing. They now fail instead:
- bcc-trust's `arch-guardrails.sh` and `phpstan-all.sh` fail when they scan nothing;
- the umbrella guards exit 2 when the plugin trees are missing.

Still check that the output names what it scanned (e.g. "Scanning bcc-trust"). CI is the authority.

bcc-trust's `arch-guardrails.sh <name>` scans the directory `<name>` next to the checkout it runs from before it falls back to its own tree. In a second bcc-trust worktree, pass that worktree's own directory name and check the `Scanning <name>` line.

## 8. Worktrees and shared checkouts

- **The live plugin directories are not reliable `main` checkouts.** `app/public/wp-content/plugins/bcc-*` and `bcc-frontend/` are what the local WordPress site runs; another agent may have a branch checked out there. Build and review from a **worktree of `origin/main`**.
- **Where worktrees go:** under the **umbrella's** `.claude/worktrees/` (gitignored there), for every repo. For example: `git -C bcc-frontend worktree add ../.claude/worktrees/fe-<topic> -b <branch> origin/main`.
  - Only the umbrella ignores `.claude/worktrees/`. A worktree created inside a plugin or frontend directory shows up there as untracked content.
  - **Never put worktrees under `%TEMP%`.** Windows' automatic temp cleanup deletes files untouched for 7 days, worktrees included.
  - Before committing in an old worktree, check `git status` for unexpected ` D` lines.
- **Delete the worktrees you opened, as the last step of every job** (R15). Once your PR is merged or closed, from the umbrella root: `python scripts/agent/retire-worktree.py "<worktree>"` (a dry run), then the same with `--apply`. Review worktrees too.
  - It unlinks every junction itself before removing, and refuses uncommitted, hidden or unpushed work, ignored notes, a branch with an open PR, a worktree that others link into, and one a program is using.
  - Commits that only the worktree's own history knows (amended or detached ones) are kept in the main checkout under `refs/retired/<worktree>/`, and the tool names them. They stay local; look at them with `git log refs/retired/<worktree>/<sha>`.
  - Give it several paths in one run when you retire more than one: it searches for links once.
  - If it refuses, fix the cause or report it. Don't work around it with `git worktree remove`, `--force` or a recursive delete.
  - Never remove a worktree another agent opened, and never delete a branch, without the owner's approval ([HANDOFF.md](HANDOFF.md) "Approval gates").
- **`node_modules` junctions** (what the tool handles for you): frontend worktrees may junction `node_modules` to a shared copy. **Never remove a worktree containing a junction before unlinking the junction itself**: recursive removal can follow it and delete the shared target. Keep Windows filesystem operations in one PowerShell session; do not pass enumerated paths to another shell for removal.
  - A plain `git worktree remove` (without `--force`) and `git clean -fd` can also follow Windows junctions. They can sit anywhere in a worktree, not only at `node_modules`. First verify the resolved absolute target is the intended worktree and reject a reparse point at the root itself (`Get-Item -LiteralPath '<worktree>' -Force -ErrorAction Stop`). In PowerShell, scan all descendants with `Get-ChildItem -LiteralPath '<worktree>' -Recurse -Force -Attributes ReparsePoint -ErrorAction Stop`. A failed scan is not an empty scan. Inspect and unlink each verified junction itself without recursion, then repeat the scan and require successful traversal with zero results before removing the worktree. Never remove a junction's target.
  - If a removal fails partway, check that each main checkout is still its own repo: `git -C "<checkout>" rev-parse --show-toplevel` must print that checkout's path. Without its `.git`, `git -C` can fall through to the umbrella repo and report that parent clean.
  - A worktree holding a real `node_modules` can fail with "Filename too long". After the complete reparse scan succeeds with zero results, use `git -c core.longpaths=true worktree remove "<worktree>"`. Never use `--force` or PowerShell `Remove-Item -Recurse` to work around an incomplete scan.
- **Tests and PHPStan need the sibling plugin.** Trust and search unit tests and PHPStan load `../bcc-core`. A stale or missing sibling breaks dozens of tests; refresh it to `origin/main`.
- **A fresh umbrella worktree has no plugin or frontend trees**, so the tree-dependent guards exit non-zero (most with 2) or report SKIPPED. Either extract read-only snapshots (`git -C <repo> archive origin/main | tar -x -C <worktree>/<path>`; those paths are gitignored, so cleaning up is a plain delete), or create junctions. Prefer PowerShell `New-Item -ItemType Junction -Path <link> -Target <target>`. From Git Bash, `mklink /J` depends on how the paths are written: forward slashes fail, and a mixed or POSIX target can print "Junction created" for a link that doesn't resolve. With either tool, read a file through the link before relying on it. When a guard must judge your branch (a route PR against the contract), point that tree at your branch, not at `main`. Unlink junctions before removing the worktree.
- **Keep the shared umbrella checkout current** (owner's standing approval, 2026-12-01). Sessions read `AGENTS.md`, `docs/ai/`, `.claude/` and `scripts/` from it, so a stale checkout runs old rules and tools. After an umbrella merge, whoever merged fast-forwards it with `git merge --ff-only origin/main`, but only when `git status --porcelain` is empty, it is on `main`, and it has no local commits; otherwise it reports the state and touches nothing. This covers only the umbrella checkout: the plugin and frontend checkouts need their own approval.
- **Check the branch before every commit** in a shared checkout.

## 9. Tooling catalogue

The umbrella repo provides these for Claude Code under `.claude/`. The underlying scripts also run by hand.

| Kind | Name | What it does |
|---|---|---|
| Skill | `duplicate-scan` | the §11 scan (wraps the `duplicate-scanner` subagent) |
| Skill | `new-repository` | scaffolds a §1–§5-compliant repository class |
| Skill | `api-contract-guard` | checks REST and view-model changes against the contract |
| Skill | `frontend-feature` | scaffolds a frontend feature the house way |
| Skill | `code-cleanup` | dead-code, duplicate and performance sweep |
| Skill | `peepso-write-guard` | checks every `PeepSoGroupWriter::join` caller is gated |
| Skill | `ux-review` | reviews UI flows against V1's UX bars |
| Skill | `pr-review` | reviewing a PR so the merge gate counts it: header, delta method, which `main` CI tested, wording check |
| Skill | `merge-gate` | ops' merge steps: gate, fresh CI, merge, staging wait, contract numbering |
| Subagents | `duplicate-scanner`, `arch-guardrails-reviewer`, `frontend-reviewer` (read-only reviewers); `backend-implementer`, `frontend-implementer` | see [`.claude/AGENTS.md`](../../.claude/AGENTS.md) for multi-agent workflows |
| Hook (PreToolUse) | `block-protected-files.sh` | refuses edits to `vendor/`, `node_modules/`, lock files, `.env*` and TS build artifacts |
| Hooks (PostToolUse) | `php-lint.sh`, `ts-check.sh`, `eslint-frontend.sh`, `color-token-check.sh` | `php -l`; `tsc`; ESLint; the colour-token rule |
| Hook (UserPromptSubmit) | `section-11-reminder.sh` | reminds about §11 on new-code prompts |
| MCP | `context7` (library docs), `playwright` (browser smoke tests; see [`v1-smoke-test-checklist.md`](../v1-smoke-test-checklist.md)), `mysql` (read-only queries against the local database; **never widen to write access casually**), `github` (auth required), `sentry` | configured in `.mcp.json` |
| Umbrella scripts | `contract-parity-guard.php`, `subsystem-count-guard.php`, `schema-drift-guard.php`, `dead-file-scan.php`, `cadence-pressure-guard.sh` | blocking CI guards |
| Umbrella script | `docs-staleness-guard.php` | **REPORT-ONLY**, never blocking: broken relative links and `#anchor`s, `repo:path` and plain-path citations that no longer resolve, `Class::method` citations missing from the file that class names, and the age of each `Snapshot:` doc. ⚠ It exits 0 whatever it finds *and* its CI step carries `continue-on-error`, so doc drift cannot block a merge; `--strict` exits 1 and is for a terminal. A bare umbrella checkout reports the two tree-dependent classes as SKIPPED rather than as findings |
| Umbrella scripts | `site-url-guard.php`, `site-url-probe.sh`, `auth-cache-isolation-probe.sh` | environment-drift and cache probes (scheduled workflows) |
| Umbrella script | `phpcs/report.sh` (+ `phpcs/bcc-security.xml`) | non-blocking PHPCS report of WordPress Coding Standards' security sniffs over the three plugins (weekly, on pushes to `main`, and on demand). CI prints counts by sniff only; local mode writes the full findings outside the repo for private triage ([README](../../scripts/phpcs/README.md)) |
| Umbrella scripts | `bcc-query-floor-probe.php`, `perf/` | a temporary boot-query diagnostic; the k6 load-test harness (local only by default) |
| Umbrella script | `impact/bcc-impact.php` | on-request impact map: which `src/lib/api` client functions call a route (and the reverse), a route's contract heading, registration, callback and `permission_callback`, cross-plugin hooks, and every link it can't resolve; `tests <target>` (or `--diff <repo>:<file>`) lists candidate tests for a change across all repos (map relationships, source scans, `vi.mock` paths, copied contract fixtures), in tiers (`run-now`, `worth-running`, `indirect`), with reasons and per-repo commands, and never skips anything. Run `run-now` locally first, plus `run-now + worth-running` when the change alters behaviour other code relies on; the Unresolved list marks where the map stopped; `--json` for agents. Run it from a checkout with the plugin and frontend trees ([README](../../scripts/impact/README.md)) |
| Umbrella script | `agent/retire-worktree.py` | checks one finished worktree and, with `--apply`, removes it safely (§8) |
| Umbrella script | `dependency-audit.sh` | local, report-only dependency audit: `composer audit` per plugin and `npm audit` for bcc-frontend against `origin/main`; counts by severity only, full reports in `~/.agent-metrics/dependency-audit/`; refuses to run in CI ([§5 Dependency updates](#dependency-updates)) |
| bcc-trust scripts | `arch-guardrails.sh`, `phpstan-local.sh`, `phpstan-all.sh`, `intent-guard.sh` (needs a live site), `verify-golden.sh` (needs a live site), `golden-staleness-guard.php`, `endpoint-exposure-guard.php`, `composer-classmap-guard.php`, `api-contract-check.sh` | in bcc-trust's own `scripts/` |

`ui-ux-pro-max` under `.claude/skills/` is a third-party, gitignored local skill, not a team skill.

## 10. Traps

The known pitfalls and their fixes are in [TRAPS.md](TRAPS.md), sorted by area. Look there first when a tool, a test or CI behaves oddly. They keep their numbers: "§10, trap 23" is trap 23 there.
