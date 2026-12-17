# Current state

**Snapshot: 2026-12-17.** Update this page whenever a workstream starts, finishes or changes hands, and change the date when you do.

**Feature pause (owner, 2026-12-17):** until 14 February 2027 only fixes, safety work and one alert feature, "Tell me when my validator changes".

## Start here

1. Read [README](README.md), [HANDOFF](HANDOFF.md) and [CONVENTIONS](CONVENTIONS.md), then this page.
2. One review per change; a second only for sign-in, wallets, money, private member data or security ([DECISIONS.md](DECISIONS.md) R18).
3. Ask the owner or the ops role for release status and holds. This page never says what is in production.
4. One pass per page: scan the whole page, list every fix, then one PR.
5. Delete your own finished worktrees with `scripts/agent/retire-worktree.py` (a dry run, then `--apply`).

## Where `main` is

Source tips, not deployment records. The API contract is at v1.300.

| Repo | main tip |
|---|---|
| umbrella | `9d5da39f` |
| bcc-core | `dd1f34f1` |
| bcc-search | `55d1f73e` |
| bcc-trust | `932b1850` |
| bcc-frontend | `085c12ef` |

**What is deployed to production for the plugins, and what the next release contains, is deliberately not recorded in this public repo.** Security and hardening work is not listed here either. The maintainers track both privately; ask the project owner or the ops role. The general release procedure is in [DEPLOYMENT.md](DEPLOYMENT.md).

**Staging frontend:** the frontend's staging target is the existing Vercel custom environment `staging`. No automatic Git branch mapping is confirmed; verify the pinned deployment SHA and hostname mapping before testing.

## Website change still waiting

Check the PR's state first; it may have merged since this snapshot. FE#640 (Solana and NEAR staking pages) is the one website PR in bcc-frontend still held back. Read its own gate before merging. It waits until NEAR commissions show on the public NEAR pages, and for a content check on the day. Its figures are dated 16 December; read them again if it goes live after 19 December.

Also waiting on a release: trust#979 (with umbrella#510).

Check which validators were marked inactive: due about 20 December, a server read, needs the owner's yes.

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
- On the card front, the chain is picked differently from the tab and card back, so it can leave "Blocks produced" off.
- When the first claim is verified, check on the live site that staff can hide and show an operator's description.
- The phone feed tab is 20px wide; give it a 24px tap area.
- Add tests for the own-profile vouches line, a blank roster load, the handle's full stop and the touch-screen move buttons.
- Findings still read "On file <date>".
- Community pages outside the profile still say "group" in places.
- Cream panels remain on Members, Mentors, Messages, the dispute window and the admin lists.
- `/for-validators`: "After you claim" lists only announcements, and the wallet step names only Cosmos and Polkadot. Check both against what works today, one pass.
- A stopped, unclaimed validator page still says UNCLAIMED in its top strip.
- Message button on list cards of stopped validators (needs a flag on list cards).
- The Privacy Policy does not name the sign-in bot check provider. Changing it moves the policy's date, so it needs the owner's yes.
- Validator-team slices C and D; button cleanup PRs 2 to 5.
- `wallet-signup-two-step.test.tsx` sometimes fails: it checks focus right after the text appears. Wait for the focus instead.

**Backend**
- A stopped network offers no claim, but `ClaimService::claim()` does not refuse one (the operator key is still required).
- "Locked out" never clears for a validator removed from its chain.
- Pages for operators who linked a wallet before their page existed.
- A dispute-notice migration can run before its column exists and logs one error line before it succeeds on the next run; order it after the schema step.

**Ideas and checks**
- IndexNow; GitHub sign-in, part B; vote accounts on Solana pages (a question for the owner).
- Check how the Cronos POS vote that closed on 17 December ended. If it passed, the Cronos staking page changes after the upgrade planned for 12 January 2027.
- On 19 December after 20:30 UTC, compare staging validator statuses with the baseline kept by the team.
- Many old local worktrees remain. Removing any that is not yours needs the owner's yes.

## Recently shipped (2026-12-14, merged to `main`)

Source changes only; plugin deployment records remain private.

| Area | Highlights |
|---|---|
| Validator provider reliability | [VERIFIED] Cosmos validator-list diagnostics and NEAR enrichment snapshot reuse are merged (trust#997, Trust `99bfdffb`). Cosmos retains the complete-list outcome and bounded diagnostic together, including cached failures; optional enrichment cannot overwrite that diagnostic. NEAR shares a process-local validator snapshot across individual enrichment instances while every full-list call remains fresh. Existing fail-closed behavior, provider receipts and breaker accounting remain. Codex root (OpenAI) coordinated and independently reviewed; Codex peepso_docs_refresh (OpenAI) implemented Cosmos diagnostics and companion documentation, and Codex health_check_review (OpenAI) implemented NEAR request reuse. Touching tests, static checks, current-head independent/security reviews and source PR CI passed. The owner deferred Akash changes; endpoint, scheduler and Akash configuration/data/migration changes remain outside this workstream. Production deployment requires separate owner approval. |
| PeepSo integration | The AJAX self-test targets the configured WordPress base, including a subdirectory, through the canonical `HeadlessOrigin` helper (core#217). It preserves authentication and timeout, verifies TLS and disables redirects. Focused tests, static checks, current-head independent/security reviews and PR CI passed. The owner explicitly transferred this bounded workstream's merge coordination to Codex health_check_review (OpenAI); Codex root (OpenAI) implemented core and the original docs, and Codex peepso_docs_refresh (OpenAI) refreshed the docs. |

## Recently shipped (2026-12-12, merged to `main`)

Feature work only; hardening work and plugin deployment records are tracked privately.

| Area | Highlights |
|---|---|
| Marketing and transparency | The homepage and Who We Are page clarify that clearly labeled sponsored placements may add exposure while Trust Scores, tiers, badges, verification and organic ranking stay independent of payment (FE#575). Targeting/tracking details remain a pre-launch design and disclosure task (P22) |

## Earlier (to 2026-12-10)

See the merged PRs in each repo (`gh pr list --state merged`) and the contract changelog.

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
