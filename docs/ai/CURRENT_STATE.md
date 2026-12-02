# Current state

**Snapshot: 2026-12-02.** Update this page whenever a workstream starts, finishes or changes hands, and change the date when you do.

## Where `main` is

| Repo | main tip | Notes |
|---|---|---|
| umbrella | `a2d1478b` | contract draft `v1.NEXT`; numeric version unassigned |
| bcc-core | `8e8efdef` | |
| bcc-search | `150da448` | |
| bcc-trust | `e6cd9301` | |
| bcc-frontend | `605895c6` | Vercel production tracks `main` |

**What is deployed to production for the plugins, and what the next release contains, is deliberately not recorded in this public repo.** Security and hardening work is not listed here either. The maintainers track both privately; ask the project owner or the ops role. The general release procedure is in [DEPLOYMENT.md](DEPLOYMENT.md).

**Staging frontend branch:** no branch is currently known or confirmed; verify Vercel settings before relying on a branch mapping.

**Coordinator (all workstreams below):** the Claude Code "main agent" session, which also merges contract PRs. Codex (OpenAI) is a peer reached through the local agent mailbox.

## Active workstreams

Open PRs at the snapshot. Check `gh pr list -R simontx1983/<repo>` for the live list.

| Workstream | Open PRs | State |
|---|---|---|
| Real landing-page activity ("Floor ledger") | trust#942, umbrella#469, FE#490 | in review; merge order trust → umbrella → FE |
| Community cards carry their group's cover photo | trust#938, umbrella#466 | in re-review; the contract merges right after the code |
| Post analytics for authors (view counts, the owner-only stats panel) | FE#486 (draft) | backend merged (trust#941, umbrella#468); the frontend waits for the backend release and the owner's launch OK |
| Topic Halls 3b: archive and bring back a Hall | trust#934 (draft), umbrella#464 | waiting on its core dependency |
| Admin Halls screens | FE#469 | open |
| Shared button roles (UI audit A9, phase 1a) | FE#492 (draft) | paused until next week |
| Validator admin: public verification badge | FE#424 | open |
| Validator admin: team, permissions and invites screens | FE#395 | open; the team service merged (trust#940); its follow-ups are paused |
| Codex drafts: signup age eligibility, weekly digest opt-outs, privacy and copyright, validator-admin navigation, runtime dependencies | trust#912–#914, FE#437–#441, umbrella#433–#437 (all drafts) | drafts |
| "Show on profile" switches and Edit About (profile redesign PR4) | FE#295 | open |
| Reposts frontend | FE#326 (draft) | in progress |
| My Groups home tab | FE#330 (draft) | backend has shipped; PR title hold is stale |
| Mobile "open in wallet app", stage 0 | FE#401 | open |
| Wallet sign-up keeps a typed email | FE#354 (draft) | PR title hold is stale |
| Symbol-citation guard annotation | umbrella#463 | open |
| Dependency updates (Dependabot) | FE#303–#306, FE#445–#448, FE#451, FE#453–#460, FE#462–#467 | being worked through in the agreed order |

## Recently shipped (2026-11-26 → 12-02, merged to `main`)

Feature work only; hardening work is tracked privately.

| Area | Highlights |
|---|---|
| Detail pages and UI audit | **D2**: validator, project and creator pages on one shared detail layout (FE#435; guidance in FE#482); decoded page handles on screen (FE#477); selected-chip style and hidden zero-count stats (FE#479); a jailed validator's warning chip jumps to its Facts (FE#487); the card crest's dead edit path removed (FE#485); accent text tokens for contrast (FE#484, FE#476); the corner-radius scale written into the doctrine (FE#488) |
| Next.js boundary | A guard so a client-module export can't be called from a server component (FE#470, FE#483) |
| Posts | The `can_view_analytics` permission: author only, no admin bypass (trust#941, contract via umbrella#468) |
| Validators | Validator owner administration API and lifecycle records (trust#910, #911; umbrella#432); the validator team service (trust#940); staff directory rows carry `owner_unreadable` (trust#939, umbrella#467; core#204 registers its metric) |
| Cards | A nullable `cover_photo_url` on the Card view-model (trust#897, umbrella#415) |
| Topic Halls | Hall cards 2b (trust#908) and the Hall kind label in search (search#55) |
| Legal | Terms of Service section 2 (a social platform, not financial advice; do your own research) and the operator's trade name on the legal pages (FE#491) |
| Tooling | The subsystem-count guard also checks the map against the docs (umbrella#428) |

## Recently shipped (2026-11-04 → 11-25, merged to `main`)

Feature work only; hardening work is tracked privately.

| Area | Highlights |
|---|---|
| Halls and communities | **Site Structure A**, which merged Halls into `/communities`: FE#407…#430, trust#875/#876, core#185. **Topic Halls**, read side and admin API: trust#898, trust#904; contract v1.260–v1.261. **Closed groups**: join requests and invitations |
| Validators and wallets | Validator admin V1 (FE#383, #392); staff link and revoke with step-up (trust#856, #881); owner badge and permissions on page cards (trust#894); "claimable" answered by the server (trust#821); memo-claim building blocks (core#183, #184; trust#874) |
| SEO | Public sitemap (trust#838, FE#402); the profile robots tag reads `indexable` (FE#434) |
| Admin and moderation | Admin menus regrouped; announcement takedowns; auto-hide notice; undo last override; admin digest; an Admin navigation group driven by `can_moderate` |
| Account | Login captcha step-up; breached-password refusal; server-side logout; handle changes; resend verification |
| Infrastructure | Degradation subsystems registered; classmap guards; CI action pinning; the schema-drift guard extended; a PeepSo upkeep cron; one shared service-error status map (trust#900) |

## Known doc drift

Fix these opportunistically in small, separate PRs. The PR that added this page fixed only the items in the last list.

**API contract** (`docs/api-contract-v1.md`):
- The safety-net `_meta` contents still differ; see [ARCHITECTURE.md](ARCHITECTURE.md) §5.
- §1.3 names `X-Request-Id` as canonical and `X-BCC-Request-Id` as an inbound compatibility alias. The current implementation still reads the alias; implementation precedence, including requests carrying both headers, is pending the follow-up implementation PR.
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
- Some frontend surfaces shipped before their backend field: the card cover photo (FE#411) and the Hall Validators stat (FE#423/#425). [UNKNOWN] Confirm they degrade gracefully while the field is absent.

**Fixed by the PR that added `docs/ai/`:**
- Root `CLAUDE.md`:
  - it omitted the `code-cleanup`, `peepso-write-guard` and `ux-review` skills and the `sentry` MCP server;
  - it presented `/security-review` as a project skill (it is a built-in command);
  - it pointed at the untracked `bcc-trust/CLAUDE.md` as the only home of §1–§9.
- `README.md`: its "tracks only" list.
- `docs/dev-setup.md` §6: the "intentionally no architecture map" note.
- `.gitignore`: its comment said "four bcc-* plugins".
