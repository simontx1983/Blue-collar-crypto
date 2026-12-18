# Current state

**Snapshot: 2026-12-18, about 05:15 UTC.** Update this page whenever a workstream starts, finishes or changes hands, and change the date when you do.

**Feature pause (owner, 2026-12-17):** until 14 February 2027 only fixes, safety work and one alert feature, "Tell me when my validator changes".

## Start here

1. Read [README](README.md), [HANDOFF](HANDOFF.md) and [CONVENTIONS](CONVENTIONS.md), then this page.
2. One review per change; a second only for sign-in, wallets, money, private member data or security ([DECISIONS.md](DECISIONS.md) R18).
3. Production and staging are recorded below as of the snapshot. Ask the ops role to confirm them before you rely on them.
4. One pass per page: scan the whole page, list every fix, then one PR.
5. Delete your own finished worktrees with `scripts/agent/retire-worktree.py` (a dry run, then `--apply`).

## Who coordinates

The team that wrote this snapshot has finished. Its coordinator, "main agent 3", retired with it. No workstream has a coordinator now. New sessions coordinate fresh from these docs; whoever takes a workstream records it here ([HANDOFF.md](HANDOFF.md) "Roles").

## Where `main` is

Source tips. The API contract is at v1.306.

| Repo | main tip | Production (18 December) |
|---|---|---|
| umbrella | `b92fcf9f` | not deployed |
| bcc-core | `f86bed91` | `f86bed91` |
| bcc-search | `97d8dca9` | `55d1f73e`. Main adds only the deploy workflow's retry, so the plugin code is the same |
| bcc-trust | `ee91aff0` | `8d920f3b` |
| bcc-frontend | `d61f571b` | `d61f571b`. Every merge to `main` goes live on Vercel |

## Production and staging

- **Production** has run core `f86bed91`, search `55d1f73e` and trust `8d920f3b` since 18 December, 02:01 UTC. This is the photo-cleaning release: uploaded photos lose their embedded metadata and location, and are stored upright.
- **On staging, not on production:** trust `ee91aff0` (trust#1044, sign-up email follow-ups). It waits for the next release.
- **Staging photos** may show broken; see the local notes.
- **Staging notes and capacity findings:** local, private files under `.claude/handoffs/readiness-assessment-2026-12-17/` (not in the repo).
- **Staging sends no mail.** A must-use block file stops it, and staging's SMTP plugin is switched off.
- **Staging frontend:** the frontend's staging target is the existing Vercel custom environment `staging`. No automatic Git branch mapping is confirmed; verify the pinned deployment SHA and hostname mapping before testing.
- Security findings and each release's gates stay private with the maintainers; ask the owner or the ops role. The release procedure is in [DEPLOYMENT.md](DEPLOYMENT.md).

## In flight

- **Photo-delete repair** (in review). When a photo post, a comment photo, an account, a page image or a blog cover is deleted, its picture files are removed at delete time (the owner's choice). It adds `wp bcc-core clean-orphans`: a dry-run count by default, `--apply` to delete. The core PR merges first, then trust; find them with `gh pr list` in bcc-core and bcc-trust. Its production release needs the owner's yes.

## Decided on 18 December (owner)

- Project and creator card backs show REPUTATION and OWNER rows. Done: FE#656.
- Chains are shown by their proper names. Done: FE#656, #657.
- Card flip fixes. Done: FE#652, #654, #655.
- The "Confirm your email" card in Settings. Done: FE#653.
- The test projects were removed from production.
- Faster trust CI (splitting the jobs) was declined. Don't propose it again unless the owner raises it.
- Releases start when the owner is ready. Ops does all its checks, then asks him "ready to click?" before each dispatch (core, then trust). The backup stays a full one (about 5 minutes). His Approve click and the timing windows are unchanged. The rule is in [DEPLOYMENT.md](DEPLOYMENT.md) "Release checklist".

## Waiting on the owner

Each needs the owner's own yes.

- His Figma drawing of the Explore, Communities, NFT and phone bottom-bar layout, and of the member card backs. All of that work is on hold until then.
- The photo-delete repair's production release.
- `wp bcc-core clean-orphans` and `wp bcc-core clean-images`: the count, a staging rehearsal and the production `--apply`, each separately, through ops.
- Leftover link rows from the removed test pages. Removing them needs SQL.
- The Polkadot key steps (local `.claude/handoffs/release-2026-12-18/POLKADOT-KEY-STEPS.md`).
- FE#486 (post view counts).
- The rest of the readiness assessment list (local `.claude/handoffs/readiness-assessment-2026-12-17/`).
- A read-only `.htaccess` check by ops.
- Rotating all keys once, right before go-live.

## For the new team

- **Site speed and server calls.** The owner is giving this to a new agent. Notes: local, private `.claude/handoffs/readiness-assessment-2026-12-17/CAPACITY.md` and `R36-NOTES.md` (not in the repo).
- **More project facts** (website, chain, category, start date, and a form for the owner) need backend work.
- **Halls:** the server should send a chain label in Hall and group payloads.
- **NFT card backs:** the server doesn't send the Holders and Supply figures.
- **Group card fronts** show "—" for Posts (7d) and Active.
- **Small frontend follow-ups:**
  - Confirm-email card: a test for a wrong code then a right one; a fence while a send is in flight; a sentence for one unmapped error (it needs the owner's wording); reuse of the session-lost notice; the stale session address.
  - A test that Bitcoin isn't in the community chain catalog.
  - The Hall tile's fallback uppercases names.
  - Firefox shows a one-frame flash when a card flip reverses.
- **Older list:**
  - Solana pages owned by a program should not be claimable.
  - The "Access denied" wording.
  - Outdated comments (see "Known doc drift" below).
  - A member who mistyped their email and has no wallet can't correct it.
  - Dependency warnings on bcc-frontend.
  - Drop the frontend's description decodes, now that the plain-text release (trust#1041) is live.
  - Creator pages are built to show floor price and volume, against "Never about price" ([DECISIONS.md](DECISIONS.md) P1). None are live.

## Dated checks

- **18 December, about 08:41 UTC:** check the live NEAR staking page from FE#640 (live since 17 December): how many NEAR commissions show, its figures, the undated rules and a few ranks against the network. It was the "SEO Validators" session's check; if that session has closed, any session can do it.
- **19 December, after 20:30 UTC:** compare staging validator statuses with the baseline kept by the team (trust#1024). Staging's data changed on 18 December, so read the local notes first and compare with care.
- **20 December, after 20:30 UTC:** the day-3 check (local `.claude/handoffs/release-2026-12-17/DAY-3-CHECK.md`). It needs the owner's yes for server access.
- **12 January 2027:** after the Cronos upgrade, re-check the words on `/staking/cronos-pos`.

The day-1 uptime check after the 17 December release is done and healthy: most active Cosmos-type validators show uptime again.

## Shipped 2026-12-17 → 12-18 (merged to `main`)

Feature work. All of it is live except trust#1044 (staging only) and search#62 (deploy workflow only).

| Area | What | PRs |
|---|---|---|
| GitHub sign-in | Sign in and sign up with GitHub; a notice email when a sign-in method is added, and its outcome logged | trust#1036, #1043; core#222; FE#644; umbrella#570 |
| Photos | Uploaded photos, avatars and covers are stored upright, without embedded metadata or location; `wp bcc-core clean-images` for pictures stored before (not run anywhere yet); phone photos are shrunk in the browser | core#223, #225, #226; trust#1040; FE#646 |
| Email confirmation | The API says whether a member's email is confirmed; the welcome mail goes only to a new sign-up; the "Confirm your email" card; a code box after an X sign-up | trust#1042, #1044; FE#648, #653; umbrella#573 |
| Plain text | Member-typed text leaves the API, and the mail greeting, as typed | trust#1041, #1043; umbrella#572, #574 |
| Validators | Explore lists validators active on their network first; a stopped network has no self-stake for the floor or sort, and its claim is refused | trust#1035, #1038; umbrella#569, #571 |
| Cards | Readable on a phone; a blank validator back says so; flip fixes; project and creator backs gain REPUTATION and OWNER rows; every Hall chain has its proper name | FE#643, #652, #654–#657 |
| Website | Solana and NEAR staking pages; one pass over the validator page; site tidy (one corner rule, buttons, chips, rows, dark state boxes); onboarding starts with two cards | FE#640, #645–#647, #649–#651 |
| Deploys | A deploy whose connection never opens tries again on a fresh runner; the runbook says how to read such a run | core#224; search#62; trust#1039; umbrella#575 |

## Shipped 2026-12-15 → 12-17 (merged to `main`)

Source changes only; feature work, not hardening.

| Area | What | PRs |
|---|---|---|
| Validator figures | Each chain's own signing window; Solana sends none; the site dropped the old uptime figure | trust#1013, #1018; FE#605; umbrella#552, #557 |
| Validator figures | Honest status and rank: "Locked out", delisted validators stop reading active, no rank for inactive ones, every due validator gets read | trust#1017, #1022, #1024–#1026, #1028; FE#616, #622, #625; umbrella#556, #560 |
| NEAR and Solana | NEAR commissions and a new public RPC server; Solana published names and logos, with a staff take-down | trust#1020, #1030, #1031, #1034; umbrella#564 |
| Stopped networks | Stargaze and Kujira show no current figures and are left out of search; their Halls send no validator count | trust#1032; FE#600, #636; umbrella#565 |
| Validator pages | Chain name on every card, page facts and an indexable flag, active validators lead Explore, page titles follow the validator's name | trust#1011, #1019, #1029, #1033; umbrella#549, #558, #563 |
| Validator pages (website) | Blocks signed or produced, in words true for each chain; operators write a description for their pages; the claim box names the operator and the private group; stopped-network pages say so and ask search engines to skip them; the post search rule and the search-switch words | FE#639, #628, #611, #637, #618 |
| Operators | Fleet rows and summary; staff can hide a profile, and a suspension hides it | trust#1016, #1027; FE#590, #612; umbrella#555, #562 |
| Validator teams | Invite bell and email, read-only roster and "my teams", the member's own side | trust#1007; FE#581, #583, #588; umbrella#546 |
| Providers | Cosmos validator-list diagnostics and NEAR snapshot reuse | trust#997 |
| Search engines | Server-rendered Explore and floor posts, old addresses forward, titles and descriptions, empty and opted-out pages kept out | trust#1021; FE#584, #595–#599, #601, #604, #610, #615; umbrella#559 |
| Education | Guides section, staking pages (Cosmos Hub, Osmosis, Akash, Cronos POS, Polkadot, Injective), unstaking times, choosing a validator, introductions on validator pages | FE#608, #614, #619, #621, #626, #629–#631 |
| Look and feel | One site frame, a member profile and front page pass, theme panels, buttons, form fields, phone widths | FE#577, #579, #585, #589, #594, #603, #606, #607, #609, #617, #620, #623, #624, #627, #634, #635, #641, #642 |
| Cards and reviews | Score and tier from the start; no Vouch on unowned pages; removing a review erases its text | trust#1012; FE#586, #587, #591, #613; umbrella#551 |
| Feed | Reposts and quotes (read side), `can_repost` and `can_quote`, blog counting | trust#1006, #1015; core#218, #220; umbrella#544, #554 |
| Halls and search | Join and leave refusals say why; member and group search cache and accents; Hall descriptions and POL | trust#977, #984, #1023; FE#565; search#59–#61; umbrella#509, #515, #547 |
| Accounts and notices | GitHub and X linking returns to our own page; settings lists; digest opt-in; no repeat dispute emails; staff bell when an owner claim ends | trust#983, #985, #1003, #1014; FE#578, #580, #582, #592; umbrella#516, #553 |
| Health and tooling | Send-failure and read-model health checks, cron registry, the safe worktree tool, one review by default | core#217, #219, #221; trust#1005, #1008; umbrella#566, #567 |

## Open pull requests

State at the snapshot; check `gh pr list -R simontx1983/<repo>` and each PR's comments for the live state.

| PRs | What | State |
|---|---|---|
| trust#1004, umbrella#542 | Remove nine routes no client calls | approved |
| trust#1009 | Chunk the wallet link lookup instead of truncating it | approved |
| trust#981, umbrella#512, FE#569 | Sitemap: announcements section and `updated_at` | approved; contract, then backend; frontend after the release |
| trust#979, umbrella#510, #511 | Plain group join: ban reason code and documented refusals | approved |
| FE#593 | Vouch, review and finding confirms use the app's own dialog | needs review |
| FE#486 | Post view counts and author stats | approved; waits for the owner's launch date |
| trust#992, #993, #995; FE#395, #576; umbrella#534 | Validator teams: delegated tools and management screens | drafts; #995 has conflicts |
| trust#913, #914; FE#440; umbrella#435, #437 | Signup age eligibility | drafts |
| FE#438, #439; umbrella#433, #436 | Copyright links and privacy disclosures | drafts |
| FE#441 | Sentry 11 upgrade with telemetry privacy kept | draft |
| FE#326, #330, #354 | Reposts, My Groups tab, wallet sign-up email | drafts; each waits on a backend |
| FE#304 | Dependency update (Dependabot) | needs review |
| umbrella#518, #519 | Agent hooks (output logger, session state) | changes requested |
| umbrella#520, #521 | Agent scripts (`wait-ci.sh`, `show-at-main.sh`) | needs review |
| umbrella#491 | Directory navigation staging trial record | draft |

## Not started

**Website**
- Make the card front pick its chain the way the tab and card back do; today it can leave "Blocks produced" off.
- When the first claim is verified, check on the live site that staff can hide and show an operator's description.
- Add tests for the own-profile vouches line, a blank roster load, the handle's full stop and the touch-screen move buttons.
- Change the findings that still read "On file <date>".
- Replace "group" in the community pages outside the profile.
- `/for-validators`: "After you claim" lists only announcements, and the wallet step names only Cosmos and Polkadot. Check both against what works today, one pass.
- Drop UNCLAIMED from the top strip of a stopped, unclaimed validator page.
- Message button on list cards of stopped validators (needs a flag on list cards).
- Name the sign-in bot check provider in the Privacy Policy. Changing it moves the policy's date, so it needs the owner's yes.
- Validator-team slices C and D; button cleanup PRs 2 to 5 (check first what the site tidy, FE#647 and #650, already did).

**Backend**
- Make "Locked out" clear for a validator removed from its chain.
- Give operators who linked a wallet before their page existed a page.
- Order the dispute-notice migration after the schema step: it can run before its column exists and logs one error line before it succeeds on the next run.

**Ideas and checks**
- IndexNow; vote accounts on Solana pages (a question for the owner).
- NFT collection pages in Explore, without prices: after 14 February 2027.
- Many old local worktrees remain. Five of the frontend builder's could not be removed because a program still held them; retry after the old windows close. Removing any worktree that is not yours needs the owner's yes.

## Earlier (to 2026-12-14)

This includes the Cosmos validator-list diagnostics and NEAR snapshot reuse (trust#997), the PeepSo self-test target (core#217) and the sponsored-placement wording on the homepage and Who We Are page (FE#575). For the rest, see the merged PRs in each repo (`gh pr list --state merged`) and the contract changelog.

## Known doc drift

Fix these opportunistically in small, separate PRs. The PR that added this page fixed only the items in the last list.

**API contract** (`docs/api-contract-v1.md`):
- The safety-net `_meta` contents still differ; see [ARCHITECTURE.md](ARCHITECTURE.md) §5.
- §1.3 names `X-Request-Id` as canonical and `X-BCC-Request-Id` as an inbound compatibility alias. bcc-core now prefers `X-Request-Id` when a request carries both (core#207), but §1.3 does not yet say what happens when both headers arrive.
- §4.20 (attestations) and §4.32 (announcements) still carry "planned / not shipped" banners, but the code exists.

**Glossary** (`docs/glossary.md`):
- The Rank row cites the retired `RankService::LEVEL_TO_RANK` and a test path that no longer exists.
- Disputes are described as "panel of 5".
- A claim is described as "a wallet signature"; since v1.258 the claim request takes no signature.

**Other umbrella docs:**
- The docs-staleness guard reports about 30 stale symbol citations (renamed or removed classes and methods) across `api-contract-v1.md`, `trust-attestation-layer.md`, `TODO.md`, `domain-seams.md`, `cron-registry.md`, `database-schema.md` and `v2-roadmap.md`. Check each surrounding sentence, not just the symbol. A sweep is queued.
- `domain-seams.md`: stale line counts, and a link to the deleted `DisputeParticipationService.php`.
- `cron-registry.md`: stale line references.
- `database-schema.md`:
  - its header says the drift guard is "being added", but it has been armed since 2026-07-23;
  - its scanner-tables note conflicts with `bcc-trust:docs/scanner-schema-drop-runbook.md`.
- `proposal-cohort-overlap-dampener.md`, `proposal-fan-in-coordination.md`, `proposal-reciprocity-attestation-dampener.md`: they say "unmerged", but they merged on 2026-10-13 at multiplier 1.00.
- `v2-roadmap.md` (as of 2026-07-19) and `TODO.md` (2026-08-06) are stale; see [ROADMAP.md](ROADMAP.md).
- `rollback-procedure.md` and `testnet-deploy-checklist.md`: "production frozen pre-launch" is historical.
- `environment.md`:
  - it says CI runs trust and search on PHP 8.2 (CI pins 8.3);
  - its staging REST cache claim conflicts with `testnet-deploy-checklist.md` and with the staging cache probe.
- `dev-setup.md`: its local PHP version conflicts with `environment.md`.
- `deploy-runbook.md`: omits the deploy variable that bcc-search's production deploy requires.
- `domain-cutover-runbook.md`: its historical frontend `staging` branch reference is stale; no current staging branch is known or confirmed.
- Release order: no public doc stated core → search → trust as a rule before [DEPLOYMENT.md](DEPLOYMENT.md), and `environment.md` gives a different *activation* order.
- `validator-baseline-recovery.md` exists twice: a short version in the umbrella, and a long one in bcc-trust's `docs/` that the code cites. Neither links the other.
- `.claude/AGENTS.md`: its worked examples use paths that don't exist.
- `AGENTS.md` ("Checks to run before pushing") still says never run `composer dump-autoload`, without the two exceptions [CONVENTIONS.md](CONVENTIONS.md) §7 names.
- [CONVENTIONS.md](CONVENTIONS.md) §7 says the umbrella guards exit 2 when the plugin trees are missing; `scripts/dead-file-scan.php` exits 1 on its setup checks.

**Code comments:**
- `bcc-core:src/DB/DB.php`: the docblock still mentions the removed table-name filter.
- `bcc-trust:bcc-trust.php`: the schema-version docblock says `md5_file()`, but the hash is now normalised.
- `bcc-frontend:next.config.ts`: a Sentry comment says the app "runs on Local-by-Flywheel".
- `bcc-frontend:.github/workflows/ci.yml`: cites `knip.json`, but the file is `knip.jsonc`.

**bcc-frontend docs:**
- `README.md` lists only "Credentials + Wallet" auth providers; there are also Google and X.
- It places OG images under `app/api/`, but they are colocated `opengraph-image.tsx` files.

**Repo hygiene:**
- `bcc-core` has no README and no tracked agent instructions.
- Several open PR titles carry obsolete hold labels (FE#354, FE#330), and some merged PR titles still say "[HELD]".
- `bcc-trust` `tests/golden/cards.json` predates `score_state` and `handle_is_machine_made`. `scripts/verify-golden.sh` needs a live WordPress and is not in CI, and the CI staleness guard only checks that pinned fields are still emitted, so an added field is invisible to it. Re-capture both fields from a local seeded site.
- Some frontend surfaces shipped before their backend field: the card cover photo (FE#411) and the Hall Validators stat (FE#423/#425). [UNKNOWN] Confirm they degrade gracefully while the field is absent.

**Fixed by the PR that added `docs/ai/`:**
- Root `CLAUDE.md`:
  - it omitted the `code-cleanup`, `peepso-write-guard` and `ux-review` skills and the `sentry` MCP server;
  - it presented `/security-review` as a project skill (it is a built-in command);
  - it pointed at the untracked `bcc-trust/CLAUDE.md` as the only home of §1–§9.
- `README.md`: its "tracks only" list.
- `docs/dev-setup.md` §6: the "intentionally no architecture map" note.
- `.gitignore`: its comment said "four bcc-* plugins".
