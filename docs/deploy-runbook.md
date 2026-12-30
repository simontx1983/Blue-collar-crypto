# Deploy Runbook — WordPress plugins (bcc-trust / bcc-core / bcc-search)

How the BCC WordPress plugins reach the staging and production servers.
The Next.js frontend (`bcc-frontend`) is **not** covered here — Vercel
auto-deploys it from GitHub.

## TL;DR

- **Staging is automatic.** Merge to a plugin's `main` → CI passes → the
  plugin rsyncs to the staging server. No clicks.
- **Production is manual.** Actions → **Deploy** → *Run workflow* →
  `environment: production`. A deliberate button, per the staging-first
  validation cadence.
- **Git Updater is retired** (deactivated on staging; it was never on prod).
- **After any upgrade on the servers** (PeepSo or another plugin, WordPress,
  PHP), run [the post-upgrade checks](#after-an-upgrade-on-the-servers),
  staging first.

## Why this replaced Git Updater

Git Updater is **version-header-driven**: it only offers an update when a
plugin's `Version:` header (or a release tag) changes. BCC batches releases
(no per-merge version bump — see the `feedback_batch_releases` convention),
so un-bumped merges were **invisible** to it. Concretely: `bcc-search`
shipped six PRs — including four privacy/security fixes (anonymous
`user_login` leak, secret group/page exclusion, user-search privacy filter)
— while the header stayed `1.0.6`, so staging silently ran a months-old
snapshot. A **commit-driven** pipeline deploys the exact SHA that passed CI,
regardless of the version header.

## How it works

Each plugin repo has `.github/workflows/deploy.yml`:

- **`workflow_run`** trigger — after the repo's `CI` workflow completes
  **successfully** on a **push to `main`** (i.e. a merge), it deploys that
  commit to **staging**.
- **`workflow_dispatch`** trigger — manual; pick `staging` or `production`.
- The deploy step is a **plugin-scoped `rsync -az --delete --delete-delay
  --delay-updates`** of the checked-out tree (minus `.git`/`.github`, and minus
  the **dev-only files** below) into that plugin's directory on the server.
  `vendor/` is committed, so there is **no build step** — the checkout *is*
  the artifact.
- **Dev-only files are not deployed (F-36).** These root-level paths are
  *hidden* from the transfer with `--filter='H /…'`, so they are not shipped
  and `--delete` removes any copy already on the server:
  - all three plugins: `tests/`, `composer.json`, `composer.lock`,
    `phpstan.neon`, `phpstan-bootstrap.php`, `phpunit.xml.dist`,
    `phpunit-integration.xml.dist`, `.gitignore`, `.gitattributes` — exact
    names, no wildcards: a NEW dev file (e.g. a `phpstan-baseline.neon`)
    ships until it is added to the filters, the guard and the regexes below.
  - bcc-search also: `README.md`
  - bcc-trust also: `docs/`, `MIGRATED-FROM.md` — **`scripts/` IS still
    shipped** (runbooks run them with `wp eval-file`), behind a deny-all
    `scripts/.htaccess`.
  Root-anchored on purpose: `vendor/*/tests/` and `vendor/*/docs/` still ship.
  The deploy's final guard fails if any of these is still in the target.
- After the rsync: the deployed `Version:` header is grepped back over SSH, a
  **health probe** runs, and (bcc-core, bcc-trust) a **stranded-path guard**
  refuses a target that still holds `.git`/`.github`. A production dispatch
  also refuses any commit other than its `expected_sha`.
- **The environment selects the docroot** (the `SUBPATH` logic in `deploy.yml`): staging
  targets `…/stage/wp-content/plugins/<plugin>/`, production targets
  `…/wp-content/plugins/<plugin>/` — same account, different tree.

### Why plugin-scoped rsync is safe

The target is exactly the one plugin dir — `…/stage/wp-content/plugins/<plugin>/`
for staging, `…/wp-content/plugins/<plugin>/` for production. That means the
**webroot `.htaccess` is never in range** — critically, it holds the
hand-added LSCache Authorization-bypass block (see
[testnet-deploy-checklist.md](testnet-deploy-checklist.md) §1.6).
Likewise `uploads/`, `wp-config.php`, and
every other plugin are untouched. Within the one plugin dir, `--delete`
removes **every file not in the commit** — including server-only files —
**except excluded paths**: anything matching an `--exclude` (`.git`, `.github`,
at any depth) is *protected* on the server, never updated and never removed.
That is how stale `.git` trees were stranded (bcc-trust #286), and why the
stranded-path guard exists. The dev-only files above are the opposite case:
*hidden* (`H`), not excluded, so `--delete` does remove them.

## Secrets (per repo)

The same secrets exist in `bcc-trust`, `bcc-core` and `bcc-search`. The six
`DEPLOY_*` secrets are **environment secrets**, set separately on each repo's
`staging` and `production` environments. They are not repo-level secrets.
An environment secret shadows a repo-level secret of the same name, so a
leftover repo-level copy goes stale without anyone noticing. Those copies
were deleted on 2026-12-09; don't re-create them. `DISPATCH_TOKEN` is the
only repo-level secret.

| Secret | Value / meaning |
|---|---|
| `DEPLOY_SSH_KEY` | Private half of the dedicated deploy keypair. |
| `DEPLOY_HOST` | Server address for SSH. |
| `DEPLOY_PORT` | SSH port. |
| `DEPLOY_USER` | Server (account) user. |
| `DEPLOY_BASE` | **Home-relative** path to the webroot, e.g. `domains/<site>/public_html` — **no leading slash**. |
| `DEPLOY_HOST_KEY` | The server's SSH host key, one `[host]:port ssh-ed25519 …` line, written to `known_hosts` as is (no keyscan / trust-on-first-use at deploy time). Take it with `ssh-keyscan -p <port> -t ed25519 <host>`. Save it with no trailing newline, and only after its SHA256 fingerprint matches the one the hosting panel shows. |
| `DISPATCH_TOKEN` | Repo-level. Used by `notify-root.yml` to trigger the umbrella cross-repo guards on push to `main`. |

### Moving the plugins to a new server

The 2026-12-09 hosting move followed these steps. Each one needs the owner's
explicit approval, and changing the secrets also needs a security review first.

1. Add the deploy public keys to the new account's `~/.ssh/authorized_keys`
   (back up the file first).
2. Record the new server's host key and check its fingerprint against the
   hosting panel.
3. Set `DEPLOY_HOST`, `DEPLOY_USER` and `DEPLOY_HOST_KEY` in **both**
   environments of all three repos. Also set `DEPLOY_BASE` and `DEPLOY_PORT`
   if they changed. Use `gh secret set NAME --env <env> --repo <repo> < file`
   with each value in a mode-600 file, so no value appears on a command line
   or in a log.
4. Prove it on staging: dispatch `Deploy` with `environment=staging` from
   `main` in each repo. Expect "Confirm deployed version" and the health probe
   to pass. Production waits for the next approved release.
5. Check the run logs: the host, user, port and base must show as `***`.

> **`DEPLOY_BASE` gotcha:** set it as a *relative* path. Under Git Bash on
> Windows, `gh secret set --body "/home/…"` triggers MSYS path conversion and
> mangles a leading-slash value; a relative path sidesteps it and resolves
> against the SSH login home. (Set from a POSIX shell, or with
> `MSYS2_ARG_CONV_EXCL='*'`.)

The deploy key is **dedicated** (separate from any personal access key) so it
can be rotated independently. On shared hosting it grants account-level SSH,
so treat it accordingly: to rotate, generate a new keypair, replace the
public half in the server's `~/.ssh/authorized_keys`, and update
`DEPLOY_SSH_KEY` in all three repos.

## Promoting to production

1. Validate on staging first (the whole point of the cadence).
2. In the plugin's GitHub repo: **Actions → Deploy → Run workflow → Branch
   `main` → `environment: production`**, and set **`expected_sha`** to the
   approved commit's full 40-character SHA, which must be `main`'s current tip.
   A production dispatch always checks out `main`'s tip. `expected_sha` is an
   **assertion, not a selector**: the run refuses to deploy (before any SSH)
   if the checked-out tip differs, e.g. because `main` moved after approval.
   You cannot use it to deploy an older commit. For rollback, see
   [rollback-procedure.md](rollback-procedure.md) §4b.
3. The same plugin-scoped rsync targets the production plugin dir. Confirm the
   version step at the end.
4. Repeat per plugin as needed.

Production has **no** auto-deploy and **no** Git Updater — it only changes when
someone runs the production dispatch (or, historically, a manual copy).

### Reading a deploy run: tries and the result job

The runner sometimes cannot open its SSH connection to the server (the connect
waits about two minutes and ends in "Connection timed out"). So each plugin's
`deploy.yml` makes up to **three tries**, each on a fresh runner:

| Job | What it is |
|---|---|
| `deploy (try 1)` | The deploy. Starts with a one-shot **connection check** that copies nothing. |
| `deploy (try 2 …)` / `deploy (try 3 …)` | Run **only** when the check of the try before said the server was not reached, so nothing had been copied yet. Otherwise they show as skipped. |
| `deploy (result)` | **The one to read.** Green only if one try ran to its last step. |

- **Read `deploy (result)`, not the try jobs.** The try jobs are marked
  `continue-on-error`, so a try that failed can still show a green tick.
  A red or skipped result means nothing deployed. Skipped tries are normal.
- **On production, each try asks for its own Approve click.** The `production`
  environment's required reviewer applies to every try job, so if try 1 could
  not connect, try 2 appears as a new "Review deployments" prompt on the same
  run and waits again. Approving is the owner's click, as before
  ([DEPLOYMENT.md](ai/DEPLOYMENT.md)). Staging has no prompt.
- **A new try starts only when the check said the server was not reached**
  (timed out, refused, reset by peer, no route, network unreachable). The
  check writes one word, `reached`, `unreached` or `other`, before anything is
  copied, so a try that had started the copy can never be followed by another.
- **Not retried, on purpose (a person re-dispatches):**
  - **`other`** — a host-key failure, permission denied, a name that does not
    resolve, an empty error, and **`Connection closed by remote host`** (what a
    server-side connection limit often answers). Such a try fails and no
    further try starts. If that last message becomes the usual failure, add
    `closed by remote host` to the `unreached` list in the check step of all
    three `deploy.yml` files, in one change.
  - **A try whose check passed (`reached`) and whose rsync then lost the
    connection or failed.** Nothing assumes the next runner would do better,
    and a half-finished copy must be looked at first. Check the target with the
    version and health steps, then dispatch again.
- Every try repeats the commit guard, so a try refuses if `main` has moved
  since the approval (`expected_sha`).

> **Feature flags are separate from deploys.** Deploying the code does not enable
> a dark-shipped feature. For validator messaging (kill-switch
> `bcc_validator_messaging_enabled`, default OFF), enablement follows its own
> gated, staging-first procedure — see
> [validator-messaging-rollout.md](validator-messaging-rollout.md). Production
> enablement is separately approved.

### Pending: rank-vocabulary cutover (prerequisite for Rank-redesign prod work)

Production WordPress still runs the pre-v1.58 rank vocabulary (`master`);
staging and the production frontend already speak `apprentice/journeyman/
veteran`. Before **any** Rank-redesign work targets production, promote the
current `main` of `bcc-trust` (and `bcc-core` if it has un-promoted merges) via
the manual production dispatch above. Low-risk: there are no real users, and
the deploy is the standard plugin-scoped rsync.

What this deploy does **not** need to touch: production DB rows holding the
old `master` slug (`bcc_last_seen_rank` usermeta). The Rank redesign's Phase 5
cleanup migration removes that meta key entirely, and the listener that could
misread an unknown historical slug as a promotion is deleted with the old rank
stack — no interim data surgery. The cutover is a code deploy, nothing more.
This item unblocks later production phases; it does **not** gate any staging
slice.

## After an upgrade on the servers

Run these after any upgrade that does not go through the `Deploy` workflow: a
PeepSo or other third-party plugin update, a WordPress core update, or a PHP
version change. Do staging first, then production. The `Deploy` workflow's
own checks (version, health probe) cover only BCC's plugins, and they cannot
see any of the failures below (F-583, private tracker).

### 1. Member search still answers

bcc-search's member search (`GET /bcc/v1/search/users`) refuses to answer
unless it can confirm that its own privacy-filtered read ran
(`UserSearchRepository`, bcc-search #50 and #51). If a plugin or a `db.php`
drop-in rewrites SQL through WordPress's `query` filter, or adds a query after
that read, the check trips and **every** member search answers **503
`bcc_upstream_unavailable`**. That is fail-closed on purpose, which also means
an upgrade can switch member search off with no other symptom.

- Search for a member you know is visible to you, using a query you haven't
  sent in the last minute (results are cached for 45 seconds). Expect a 200
  with that member in the results.
- An empty 200 proves nothing: a query the quality gate rejects (too short, or
  no letter or digit) returns an empty list without running the read.
- A 503 means the check tripped. The BCC log ([hosting.md](hosting.md), "The
  server account") has a `[bcc-search] user search failed` line for it. Roll
  the upgrade back, or fix the cause, before the same upgrade goes to
  production.
- Search for the same member in the members directory and in the @-mention
  picker too. Both use bcc-trust's `MemberSearchCandidates`, but they fail
  safe: a read that didn't run answers "nobody matched", so there the
  symptom is a member who can't be found, not a 503.

### 2. Before adding a plugin that hooks `users_pre_query`

Decide how member search applies its privacy rule **before** such a plugin is
activated anywhere. WordPress lets a plugin answer a user query itself through
`users_pre_query`. When one does, the SQL that PeepSo's privacy predicate is
added to is never built, so member search refuses any answer that did not
come through its own read and returns 503. This trade (privacy over
availability) is deliberate, and a bcc-search test pins it (#51). BCC's own
plugins don't hook `users_pre_query`.

### 3. After a PHP version change: lint on the server's PHP

Don't use the PHP error log to look for deprecations. With `WP_DEBUG` off,
WordPress sets an error level that leaves out `E_DEPRECATED`, so a clean log
after a PHP upgrade proves nothing. Lint every non-vendor file of the three BCC
plugins on the server instead, with every error level on, and run a positive
control first so a lint that can't see deprecations doesn't pass blind.

First check that `php -v` reports the version the site runs. If it doesn't,
use the binary for that version.

```sh
cd ~/domains/<site>/public_html/wp-content/plugins
# staging: ~/domains/<site>/public_html/stage/wp-content/plugins
LINT='php -d error_reporting=-1 -d display_errors=1 -l'

# 1. Positive control. It must print a "Deprecated" line (the (integer)
#    cast is deprecated from PHP 8.5). No such line: stop, the lint is blind.
printf '<?php $x = (integer) "1";' | $LINT

# 2. How many files the lint covers. 0 means the wrong directory.
find bcc-core bcc-search bcc-trust -name '*.php' -not -path '*/vendor/*' | wc -l

# 3. The lint. Any output is a finding.
find bcc-core bcc-search bcc-trust -name '*.php' -not -path '*/vendor/*' -print0 \
  | xargs -0 -n1 $LINT 2>&1 | grep -v '^No syntax errors detected in '
```

A lint sees only what PHP reports while compiling. A deprecation raised at run
time (a deprecated function call, for example) needs a short window with every
error level logged on staging, or CI on the new version. bcc-trust's CI
runs PHP 8.5; bcc-core's and bcc-search's still pin 8.3 ([docs/ai/DEPLOYMENT.md](ai/DEPLOYMENT.md), "Runtime").

### 4. The standing rules still hold

After any change on the server, confirm the rules from the 2026-12-09 hosting
move ([hosting.md](hosting.md), "The server account"):

- **The host key is pinned.** Each plugin's `deploy.yml` writes
  `DEPLOY_HOST_KEY` into `known_hosts` and runs every SSH step with
  `StrictHostKeyChecking=yes`, with no keyscan fallback. If the server's host
  key changes, deploys fail closed. Record the new key and check its
  fingerprint against the hosting panel ("Secrets" above). Never add a
  keyscan back.
- **No hPanel Git / Deployments connection.** hPanel's Git page lists none for
  either site. A connection replaces the whole document root (F-651, private
  tracker).
- **BCC logs stay outside the web root.** New lines land in
  `~/domains/<site>/bcc-logs` (production) and `~/logs/bcc-stage` (staging).
  A `wp-content/bcc-logs` directory means the Logger fell back, so treat it as a
  fault. The log file's name carries a per-site secret: glob `bcc-*.log` and
  never print the name.

## Troubleshooting

- **Deploy didn't fire after a merge** — check the `CI` run went green; the
  `workflow_run` deploy only triggers on CI **success** for a push to `main`.
- **`rsync: mkdir … failed: No such file or directory`** — `DEPLOY_BASE` is
  wrong (often the MSYS mangling above). Verify the resolved path exists over
  SSH; re-set the secret relative.
- **Verify staging == GitHub** — blob-hash manifest: for each **shipped**
  tracked file, compare `git cat-file blob origin/main:<f> | git hash-object --stdin`
  against `ssh … git hash-object <server>/<f>`. Zero mismatches = in sync.
  (Line-ending-safe, unlike a raw byte diff.)
  - **Shipped = tracked minus what the deploy never sends** (F-36): the
    plugin's root-anchored hide list, plus `.git`/`.github` at ANY depth
    (the deploy's `--exclude='.git' --exclude='.github'` is unanchored, and
    `.github/workflows/*` IS tracked). Otherwise every one of those reads as
    a false mismatch. Run `git ls-files` **from the plugin's repo root**
    (the patterns are root-anchored), with the regex for THAT plugin:
    ```
    # bcc-core
    git ls-files | grep -vE '^(tests/|composer\.json$|composer\.lock$|phpstan\.neon$|phpstan-bootstrap\.php$|phpunit\.xml\.dist$|phpunit-integration\.xml\.dist$|\.gitignore$|\.gitattributes$)|(^|/)\.git(hub)?(/|$)'
    # bcc-search
    git ls-files | grep -vE '^(tests/|composer\.json$|composer\.lock$|phpstan\.neon$|phpstan-bootstrap\.php$|phpunit\.xml\.dist$|phpunit-integration\.xml\.dist$|\.gitignore$|\.gitattributes$|README\.md$)|(^|/)\.git(hub)?(/|$)'
    # bcc-trust
    git ls-files | grep -vE '^(tests/|composer\.json$|composer\.lock$|phpstan\.neon$|phpstan-bootstrap\.php$|phpunit\.xml\.dist$|phpunit-integration\.xml\.dist$|\.gitignore$|\.gitattributes$|docs/|MIGRATED-FROM\.md$)|(^|/)\.git(hub)?(/|$)'
    ```
    Each regex was checked to reproduce exactly the file list an rsync
    dry-run with that plugin's deploy flags transfers (2026-11-11: 101 /
    29 / 1607 files). Keep a plugin's regex in step with its `deploy.yml`
    filters — and don't use one union regex: it would hide `docs/`,
    `README.md` and `MIGRATED-FROM.md` for plugins that DO ship them.
  - **Manifest counts** (e.g. in release memos) are counts of that filtered
    list. A count taken from plain `git ls-files` is larger by exactly the
    hidden files and is not a drift signal.
  - Before a plugin's first deploy with the hide filters, the hidden files
    are still on the server; the filtered comparison simply skips them.
