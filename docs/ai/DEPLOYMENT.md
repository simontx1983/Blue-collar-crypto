# Deployment, environments and CI

The canonical procedures are:
- [`docs/deploy-runbook.md`](../deploy-runbook.md) for plugin deploys;
- [`docs/rollback-procedure.md`](../rollback-procedure.md) for snapshot, rollback and recovery;
- [`docs/ci-topology.md`](../ci-topology.md) for what CI runs where;
- [`docs/hosting.md`](../hosting.md) and [`docs/environment.md`](../environment.md) for hosts and configuration.

This page connects them and records what was verified on 2026-11-25. Where those docs have drifted, the list is in [CURRENT_STATE.md](CURRENT_STATE.md).

> **Approval rule.** Nothing reaches production without the project owner's explicit approval *for that action at that time*. This covers a plugin deploy, a production data operation (backfill, cleanup, migration apply) and a production configuration change. Only the designated ops role executes them. An approval given for one action does not carry over to the next.
>
> **Frontend merges.** Merging to `bcc-frontend` `main` *is* a production deploy (Vercel).
> - **A normal frontend PR** needs one independent review plus the coordinator's agreement (a second reviewer for sign-in, wallets, money, private member data or security: [HANDOFF.md](HANDOFF.md) "Review format"), and must be safe against the backend currently in production ([CONVENTIONS.md](CONVENTIONS.md) §6).
> - **A high-risk frontend PR also needs the owner's explicit approval before it merges**, because merging deploys. High-risk means it touches authentication, authorisation, wallet verification, anything financial, sensitive member data or privacy, security controls, or other high-risk production behaviour.
> - **Other gates** in [HANDOFF.md](HANDOFF.md), such as new analytics events or product decisions, apply as well.

## Environments

| Environment | Frontend | WordPress / REST | How code arrives |
|---|---|---|---|
| Local | `next dev` on `localhost:3000` | Local by Flywheel site (nginx, MySQL 8.0, Mailpit) | your working tree |
| Staging | `app.stage.bluecollarcrypto.io` on Vercel [no staging branch is known or confirmed] | `stage.bluecollarcrypto.io` (Hostinger, LiteSpeed). **Not split**: one host | plugins deploy automatically when CI on `main` is green |
| Production | `bluecollarcrypto.io` on Vercel | `cms.bluecollarcrypto.io` (Hostinger, LiteSpeed, MariaDB 11.8) | plugins: manual dispatch. Frontend: every merge to `main` |

**Hosting.** Production and staging WordPress moved to a new Hostinger plan on 2026-12-09, with the same layout in one account. The rules that came out of the move are in [`hosting.md`](../hosting.md) ("The server account"): never use hPanel's Git deployments, keep the CDN off for `cms.` and `stage.`, how WP-Cron runs, why PeepSo's own background jobs stay off, and where each site's BCC logs are. The deploy secrets are environment secrets ([`deploy-runbook.md`](../deploy-runbook.md), "Secrets").

**Runtime.** Production and staging run PHP 8.5 (since the 2026-12-09 move; 8.3 before). bcc-trust's CI runs PHP 8.5 too; bcc-core's and bcc-search's still pin 8.3, so those two are not yet tested by their own CI on the version the servers run. The umbrella guards run on PHP 8.2. After any upgrade on the servers (a plugin, WordPress or PHP), run the checks in [`deploy-runbook.md`](../deploy-runbook.md#after-an-upgrade-on-the-servers); the PHP error log can't show deprecations while `WP_DEBUG` is off.

**Environment identity.** `BCC_ENV` uses a closed set of values ([`environment.md`](../environment.md)). `/bcc/v1/internal/identity` and the scheduled `site-url-guard` workflow catch a database restored into the wrong environment.

**Frontend API host.**
- `NEXT_PUBLIC_BCC_API_URL` is `cms.` for production and `stage.` for previews.
- `src/lib/env.ts` rejects the apex or staging as a production API base.
- Indexing is on only for production on the canonical host.

## CI

What each repo runs [VERIFIED, workflow files, 2026-11-25]:

| Repo | Required check (branch protection) | Also runs (not required) |
|---|---|---|
| umbrella | "Cross-repo guards: contract · subsystem · cadence · dead-file". It checks out all four sibling repos at their default-branch tip and runs the five guards plus their regression tests | scheduled `site-url-guard` (daily) and `staging-cache-probe` (weekly) |
| bcc-core | "PHP — PHPStan L8 · PHPUnit", plus a classmap guard (the committed `vendor/` is the deploy artifact) | on pull requests "Plugins that use bcc-core" (`dependents.yml`): bcc-trust's PHPStan, unit, MySQL and MariaDB tests and bcc-search's PHPStan and unit tests, run against this pull request |
| bcc-search | "PHP — syntax · PHPStan L8 · PHPUnit" (checks out bcc-core) | deploy health-base guard |
| bcc-trust | "PHP — PHPStan L8 · PHPUnit · guardrails" (green only when its two halves are: "PHP unit tests", and "PHP static checks and controls" with class map parity, PHPStan, arch-guardrails, endpoint-exposure guard, mutation controls, golden-staleness and the intent-guard harness) and "PHP integration (MySQL)" (green only when "PHP integration tests (MySQL)" is) | MariaDB 11.8 integration, DB mutation controls. On `main` only: "Same inputs as the pull request" and "Main is tested" |
| bcc-frontend | "Frontend — tsc · lint · vitest" (plus knip for dead files) | the Vercel build status (not required, but read it: `next build` runs only there) |

**How the repos interact:**
- On every push to `main`, each sibling repo notifies the umbrella, which re-runs its cross-repo guards.
- **A staging deploy fires only when the whole CI workflow succeeds**, including the jobs that aren't required for merge.
- **bcc-trust's `main` doesn't repeat a run on the same inputs.** When the merged pull request's own run tested the same code with the same bcc-core, machine image, PHP and composer, `main` skips the test jobs, and the staging deploy follows sooner. Any doubt means the full run; a comparison without an answer is red, and nothing is deployed. Details: [ci-topology.md](../ci-topology.md).
- Sibling checkouts in CI use the **current default-branch tip**, not a pinned SHA. So a trust PR that needs an unmerged core change fails until core merges. Re-running a job reuses the original merge ref; update the branch instead.

## Plugins: staging to production

### Staging (automatic) [VERIFIED]

Merging to a plugin's `main` triggers CI. On success, the `Deploy` workflow rsyncs that commit to staging.
- There is no build step: the committed `vendor/` ships.
- Dev files are excluded: tests, composer files, PHPStan and PHPUnit config, `.git*`.
- A post-deploy health probe must see HTTP 200 on one public route per plugin.
- A final guard fails the job if dev files remain on the target.

### Production (manual) [VERIFIED]

`Deploy` is run with `workflow_dispatch`, `environment=production`, from `main`, with an `expected_sha` input.
- **A production dispatch of `Deploy` waits for the owner** (since 2026-12-01). Each plugin's `production` environment has the owner as its required reviewer, and only protected branches (`main`) may use it.
  - The dispatch waits at "Review deployments" until the owner approves it on the run page or in the GitHub mobile app.
  - All agents share the owner's GitHub account, so **agents never approve a pending deployment, by any route**: API, CLI, script or browser.
  - **Environment rules** (reviewers, branch policies, wait timers) are changed only by the owner, in the GitHub UI.
  - **Environment secrets and variables** are set only by ops, with the owner's explicit approval for that action (gate 5). Ops uses `gh secret set NAME --env <env> < file`, never `gh api`, so no value appears on a command line or in a log.
  - The Bash/PowerShell hook blocks approvals and environment writes through `gh api` (REST and GraphQL), `curl`, `wget` and `Invoke-RestMethod`/`Invoke-WebRequest`. That includes calls made through `cmd`, `powershell`/`pwsh`, `bash -c`, `eval`, `Invoke-Expression`, `gh alias` and command substitutions.
  - GraphQL queries it can't read are blocked too: a pipe, a redirect, an unreadable file, a command substitution, or an unquoted heredoc that the shell fills in.
  - The hook requires literal Actions item IDs for `gh api` writes except DELETE. Use `gh run rerun` and `gh run cancel` with variable run IDs. The hook checks commands passed through runners with grouped short options.
  - The rule still binds where the hook can't see.
  - When a deploy is waiting, post the run URL to the owner and wait. An agent may cancel its own mistaken dispatch with `gh run cancel <id>`.
  - `prevent_self_review` is deliberately off: with one shared account it would make every deploy unapprovable.
  - Staging is unchanged and still deploys automatically after green CI on `main`.
- The workflow refuses unless `expected_sha` equals the checked-out `main` tip. It is an assertion, not a selector: **a release is always `main`'s tip**, and you cannot deploy an older SHA.
- Consequence: **anything merged to a plugin's `main` ships with the next production dispatch**, whatever that dispatch was meant for. Merge with that in mind, and freeze plugin merges while a release is being cut.

### Release order: core → search → trust [DOC]

Nothing in CI enforces this order; the person running the release does.
- **Why:** bcc-trust and bcc-search refuse to boot without bcc-core, and new trust or search features often call new core APIs. Those answer 503 until core is live, and old core silently ignores new arguments.
- **Paired changes.** When a trust change depends on a search change (or the reverse), the PR descriptions and the contract changelog say "deploy together" or "X first". Collect these when cutting a release.
- **Mixed-tree window.** `--delay-updates` on the rsync narrows the moment when half a plugin is new, but it does not remove it.

### Release checklist

The specific gates for each release are tracked privately by the maintainers. The general shape:
1. **Agree the release cut.** Decide which `main` tips ship, collect every "deploy order" and "deploy together" note from the merged PRs, and freeze plugin merges.
2. **Staging is green.** The same SHAs are on staging, and staging checks pass. For releases touching wallets, disputes or sign-in, a human runs the relevant end-to-end smoke test on staging with test accounts.
3. **Back up.** A pre-deploy database dump is mandatory and is the rollback point. The deploy workflow takes no backup.
4. **Get the owner's approval** for this release.
5. **Dispatch** core, then search, then trust. Each dispatch passes its `expected_sha`, then waits for the owner to approve it in GitHub ("Review deployments"). Each health probe must pass before the next plugin.
   - **Start when the owner is ready** (owner, 2026-12-18): ops finishes all its checks, then asks the owner "ready to click?" before each dispatch, and dispatches only after his yes. The full backup, his Approve click and the timing windows stay as they are.
6. **Schema.** If any trust schema file's normalised hash changed, `dbDelta` runs on the first request ([DATABASE.md](DATABASE.md)). Watch for the version being stamped.
7. **Caches.** A release doesn't flush the object cache. Live and staging may share it, so a flush on one can empty both. A single object-cache group can't be purged either: the call does nothing and reports success. A release that needs old answers gone changes the key or the generation counter in the code. Page-cache tags named in the release note can be purged. If the schema installer runs on every request, a stale version is the likely cause: tell the coordinator, and flush only with the owner's yes.
8. **Read-only post-checks.** Health endpoint, probes, and the specific checks named in the release notes.
9. **Then merge held frontend PRs.** These are frontend PRs that were waiting for this backend to be live.

### Rollback [DOC, `rollback-procedure.md`]

- **Code:** revert on `main`, which redeploys staging, then dispatch production at the new tip. Any other route follows `rollback-procedure.md`, with the owner's approval.
- **Data:** restore the pre-deploy dump. The object cache then holds answers from before the restore, so it has to be emptied. Live and staging may share it: pause staging work first, and get the owner's yes for the flush together with the yes for the restore.
- **Frontend:** use Vercel "Promote" on the previous deployment, or `vercel rollback`.

## Frontend [VERIFIED]

- **Deploys** come from the Vercel Git integration, not GitHub Actions. Every merge to `main` becomes a **Production** deployment. Every PR or branch push gets a **Preview** deployment, pointed at the staging API.
- **Required checks:** CI runs tsc, lint, knip and vitest. `next build` runs only on Vercel, so the Vercel status is the only build signal. It is not a required check, so **read it before merging**.
- **Vercel Cron** calls `/api/internal/cron/indexer-tick` every minute. The route forwards to WordPress with a shared secret.
- **Order against the backend:** a frontend change that needs a new backend field must either tolerate the field being absent, or wait until the backend release is live.

## Local development

See [`docs/dev-setup.md`](../dev-setup.md): the repo model, clone, install, run, minimum configuration and first-request verification.

Points that catch people out:
- **Five repos, one tree.** The umbrella tracks only `CLAUDE.md`, `AGENTS.md`, `README.md`, `docs/`, `.claude/`, `scripts/`, `.github/`, `.mcp.json` and `bcc-global-library/`. It does this through a deny-all `.gitignore` with explicit re-allows. **A new top-level file is invisible to git until you allowlist it.**
- **Plugin checkouts.** The plugins and the frontend are separate repos inside the same tree.
- **Throwaway work goes in worktrees.** Use `.claude/worktrees/`, never `%TEMP%` (see [CONVENTIONS.md](CONVENTIONS.md) §8).
