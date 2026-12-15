# Current state

**Snapshot: 2026-12-15.** Update this page whenever a workstream starts, finishes or changes hands, and change the date when you do.

## Where `main` is

Source revisions checked before this documentation update merges; these are source tips, not deployment records.

| Repo | main tip | Notes |
|---|---|---|
| umbrella | `e07227d9` | the agent continuation map is recorded (umbrella#538); Hall join/group identity source maintenance (umbrella#537), provider reliability documentation (umbrella#536), validator-team member API contract v1.277 (umbrella#533), completion decisions/owner-mail guidance (umbrella#532) and NFT/admin guidance remain |
| bcc-core | `c0b600cc` | Bounded nullable published group identity readback is merged (core#216), preserving the legacy display reader. PeepSo AJAX self-test routing is merged (core#217); validator-team owner-mail failure signal and shared page-privacy batch helper are merged (core#210, #211); shared Paper admin presentation, registered-tool navigation and Dashboard launchpad (core#209), inbound `X-Request-Id` precedence (core#207) and same-page admin returns (core#208) remain |
| bcc-search | `a9c563cc` | unchanged since the 2026-12-04 snapshot |
| bcc-trust | `99bfdffb` | Cosmos validator-list diagnostics and NEAR enrichment snapshot reuse are merged (trust#997). Validator-team owner controls/lifecycle prerequisites (trust#990), member API/read projections (trust#991) and their contract (umbrella#533) are merged. NFT Approve/Hide, preserved handlers and CW-721 probe remain (trust#988, #989) |
| bcc-frontend | `6cd6a966` | Hall join refusals use the server's reason; after the server returns a moderator-removal refusal, Join stays visible but disabled until the control remounts (FE#565). The validator page's public verification badge (FE#424), Who We Are SEO page and sitemap updates (FE#574), and sponsored-placement boundaries (FE#575) remain |

**What is deployed to production for the plugins, and what the next release contains, is deliberately not recorded in this public repo.** Security and hardening work is not listed here either. The maintainers track both privately; ask the project owner or the ops role. The general release procedure is in [DEPLOYMENT.md](DEPLOYMENT.md).

**Staging frontend:** the frontend's staging target is the existing Vercel custom environment `staging`. No automatic Git branch mapping is confirmed; verify the pinned deployment SHA and hostname mapping before testing.

**Coordination:** each PR's Handoff names its coordinator and implementer. This snapshot is prepared by Codex root (OpenAI); its PR records the independent review and merge coordination. Contract numbering remains with the assigned contract coordinator; this snapshot does not transfer other workstreams.

## Agent continuation (2026-12-15)

Claude Code, Codex or any later agent should resume from this map and the live PR Handoffs. The selected [FE#565](https://github.com/simontx1983/bcc-frontend/pull/565) and [Core#216](https://github.com/simontx1983/bcc-core/pull/216) source queue is complete; [umbrella#537](https://github.com/simontx1983/Blue-collar-crypto/pull/537) records the original authors and source checks. The broader backlog remains open. On 2026-12-15 the owner requested handing this bounded maintenance continuation to an incoming Claude agent (Anthropic). Codex root (OpenAI) is the outgoing nonwriter coordinator. The incoming agent must record its session identity and role in the live PR Handoffs under the existing handoff rules; source authors and prior reviews remain unchanged.

1. Read [README](README.md), [HANDOFF](HANDOFF.md) and [CONVENTIONS](CONVENTIONS.md), then the relevant repo instructions and live PR Handoffs. Match printed source heads, scope, posted independent reviews and CI against current main; rebuild in an owned worktree rather than switching a shared checkout.
2. Before any further plugin merge or release, the incoming agent must read the live PR Handoffs and owner/Ops private operational record for the current release hold, then confirm that hold status with owner/Ops. Keep the [existing approval gates](HANDOFF.md#approval-gates-the-owners-explicit-approval): existing action-specific approvals and hold limits remain in force, production actions require specific owner approval, and the human owner alone handles the GitHub production-environment approval. Main or staging success does not grant that authority. Operational release records remain private with owner/Ops.
3. The next backend review queue is [Trust#983](https://github.com/simontx1983/bcc-trust/pull/983) (digest preference outcomes), then [Trust#978](https://github.com/simontx1983/bcc-trust/pull/978) → [umbrella#508](https://github.com/simontx1983/Blue-collar-crypto/pull/508) → [Trust#980](https://github.com/simontx1983/bcc-trust/pull/980) (cache response consistency). These PRs remain open at this snapshot. Refresh the live Handoffs, current-base CI and review gates before proceeding; the contract companion follows #978 immediately, with numbering handled by its assigned coordinator.
4. [Trust#992](https://github.com/simontx1983/bcc-trust/pull/992) remains draft. Actual consumer SQL on both MySQL and MariaDB and the mapped compatibility checks against the new Core helper remain mandatory before consumer merge or release. Finish its source/contract/type pairing, including [umbrella#534](https://github.com/simontx1983/Blue-collar-crypto/pull/534) and the compatible [FE#576](https://github.com/simontx1983/bcc-frontend/pull/576) reader requirements, under that workstream's existing Handoff.
5. Akash endpoint, data and migration changes remain deferred. Keep production records, receipts, server details and member data out of public documentation; consult owner/Ops for the current operational state.

## Active workstreams

Open PRs at the snapshot, grouped by the repo that holds the code. A companion contract or frontend PR is named on the same line. Check `gh pr list -R simontx1983/<repo>` for the live list. These rows are an inventory; current-head approvals and merge checks are recorded on each PR.

**Cross-plugin WordPress admin presentation**

| Workstream | Source PRs | State |
|---|---|---|
| Existing WordPress admin UI/UX | core#209, trust#987, umbrella#527 | [VERIFIED] Owner reopened presentation scope on 2026-12-10 (P21). The existing Paper brand now covers the WordPress shell, safe native screens and BCC workflows on main. Codex review_admin_changes (OpenAI) coordinated core; Codex root (OpenAI) coordinated Trust and this documentation. Source implementation, independent reviews and documentation are complete. Source checks and synthetic browser QA are recorded on the code PRs; production actions retain their separate owner-approval gates |

**bcc-trust (with their contract PRs)**

| Workstream | Open PRs | State |
|---|---|---|
| Digest preferences and cache response maintenance | trust#983; trust#978 → umbrella#508 → trust#980 | [PLANNED] Next bounded review queue; confirm owner/Ops release holds and refresh live Handoffs, current-base CI and exact-head reviews before any new merge. See the agent continuation checklist above |
| NFT candidate approval and retained hiding | trust#988, trust#989, umbrella#528 and umbrella#529 merged | [VERIFIED] Approve/Hide and the confirmed-unused UI cleanup are implemented on main at Trust `388de9ed` after independent/security reviews and current-head PR CI. Existing discovery feeds, retained Hidden candidates and Hidden-tab reconsideration remain (W11); registered handlers and the live CW-721 probe are preserved. Codex root (OpenAI) coordinates, Codex implement_nft_approval implemented Trust and Codex trace_community_service implements documentation. Retired scanners stay retired; no automatic approval, new product decision or contract/schema change |
| wp-admin navigation and NFT community intake | umbrella#526; core#208 and trust#986 merged | [VERIFIED] Codex coordinate_admin_work (OpenAI) coordinated the plugin changes; Codex root implemented same-page admin returns and Codex trace_nft_setup implemented contract lookup and community confirmation at the top of the NFT page. Source checks and independent/security reviews passed. Owner request recorded in W10; any production release needs separate owner approval |
| Staff bell, and the member's reason, when the re-check ends a validator owner claim | trust#985, umbrella#516 | in review; the contract merges right after the code |
| The holder join refusal sends its requirement as data | trust#984, umbrella#515 | in review; the contract merges right after the code |
| The plain group join's ban refusal carries `reason_code: opt_out_active` | trust#979, umbrella#510 | in review |
| The plain group join documents its reputation-minimum 403 and its rate limit | umbrella#511 | in review (contract correction only) |
| Hall leave: the owner gets a 403 with a reason, and leave has its own throttle | trust#977, umbrella#509 | in review |
| Sitemap: an announcements section and `updated_at` on the public index | trust#981, umbrella#512, FE#569 | in review; contract, then frontend |
| Codex drafts: signup age eligibility | trust#913, trust#914, umbrella#435, umbrella#437, FE#440 | drafts |

**bcc-frontend**

| Workstream | Open PRs | State |
|---|---|---|
| Post analytics for authors (view counts, the owner-only stats panel) | FE#486 | open; waits for the owner's launch OK |
| Validator teams and delegated tools | trust#991, #992; FE#395; umbrella#533 | [PLANNED] Owner resumed backend and frontend completion on 2026-12-12, including working delegated tools (W12). Codex root coordinates; Codex implement_nft_approval implements owner controls and the frontend, Codex implement_team_api implements the team routes/read models, Codex implement_delegated_tools implements delegated tools, and Codex trace_community_service authors the member-team contract. Existing screens are reused. Core#210/#211 and Trust#990 are merged; D's thirteen-route contract is prepared against its source branch and must merge immediately after trust#991. Source validation, contract/type parity and current-head reviews remain required; frontend merge waits for released backend prerequisites and the separate owner approval. Inbox history policy remains outside this contract |
| Codex drafts: copyright and image-rights links, analytics and privacy disclosures, runtime dependencies | FE#438, FE#439, FE#441, umbrella#433, umbrella#436 | drafts |
| Wallet sign-up keeps a typed email | FE#354 (draft) | draft; recheck the recorded backend dependency before advancing |
| My Groups home tab | FE#330 (draft) | draft; recheck the recorded backend dependency before advancing |
| Reposts frontend | FE#326 (draft) | draft; recheck the recorded backend dependency before advancing |
| Dependency update (Dependabot) | FE#304 | open |

**Umbrella only**

| Workstream | Open PRs | State |
|---|---|---|
| Agent token-saving tools: the `show-at-main.sh` and `wait-ci.sh` scripts, and the session-state and shell-output hooks | umbrella#518, umbrella#519, umbrella#520, umbrella#521 | in review |
| Directory navigation staging trial record | umbrella#491 (draft) | draft |

Core#210/#211's validator-team prerequisites are merged; bcc-search has no open PRs at this snapshot.

## Recently shipped (2026-12-15, merged to `main`)

Source changes only; plugin deployment records remain private. The owner selected these two independent maintenance items on 2026-12-15. Codex root (OpenAI) was the nonwriter coordinator for source preflight, CI against current main and merges; Codex peepso_docs_refresh (OpenAI) prepared this companion documentation. Original source and review attribution are retained.

| Area | Highlights |
|---|---|
| Hall join explanations | [VERIFIED] FE#565 is merged at `6cd6a966`. The UI renders the server's Hall join refusal reason. After the server returns a moderator-removal refusal, Join stays visible but disabled for the mounted control; that state resets on remount. Source implementer: DA search and improvement session (Claude Code cloud session, Anthropic). |
| Published group identity reads | [VERIFIED] Core#216 is merged at `c0b600cc`. The bounded nullable published native group identity reader preserves the legacy display reader. Source implementer: delegated-tools implementer (OpenAI Codex). Trust consumer SQL and compatibility validation remain separate prerequisites before consumer activation. |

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

## Recently shipped (2026-12-04 → 12-10, merged to `main`)

Feature work only; hardening work and plugin deployment records are tracked privately.

| Area | Highlights |
|---|---|
| Code discovery | A [feature-to-code finder](CODE_MAP.md) covers 25 areas across all five repos, with feature/URL aliases, source-file and symbol lookup, explicit Git revisions and missing-target checks (umbrella#525) |
| Agent working rules | Whole-worktree reparse checks and safe Windows cleanup guidance (umbrella#522); verified command, search, test-discovery and compiled-CSS lessons, explicit role-transfer rules and the approved monitoring calibration window (umbrella#524) |
| Topic Halls | **Topic Halls 3b**: admins archive and bring back a Hall (trust#934, umbrella#464); site admins list, add and edit Halls (FE#469, trust#967) |
| Validators | Claim a Solana validator by its owner key (trust#962, trust#971, core#206, umbrella#492, umbrella#495); the member is told when a system or member end removes their ownership (trust#970); a row the status projection hides shows no rank or stake (trust#968, umbrella#513); validator admin navigation and confirmation (FE#437); the signed-out validator page (FE#554); the validator page's public verification badge (FE#424); cards show the chain, not a machine-made handle (FE#550) |
| Communities and joining | Communities ranks by activity, not verified first (trust#969, umbrella#500, FE#560); one directory filter structure (FE#549, FE#558); join refusals name their cause (trust#974, umbrella#503, umbrella#504, umbrella#507) |
| Profile and Standing | Edit About and the "Show on profile" switches (FE#295); your own Standing file says when a tier limits your reach (FE#442); signed out, one sign-in link replaces the locked action row (FE#552) |
| Posts and analytics | Author stats show "<5" for each small per-source figure (trust#972, umbrella#498); the landing peek asks for authored posts only (FE#551) |
| Notifications | Current weekly digest opt-outs are honoured at delivery (trust#912, umbrella#434) |
| Wallets and chains | "Open in wallet app" on phones with no wallet installed (FE#401); a chain icon picked from the Media Library (trust#966) |
| SEO | A static sitemap section, landing crawl paths and the post share image (FE#566); a title template, noindex on non-content pages, canonicals and description length (FE#567); structured data for the home page, detail trails and blog posts (FE#571) |
| Admin | Page history loads alongside the page (FE#562); All chains reads the server's `total_counts` (FE#563) |
| Tooling | `pr-review` and `merge-gate` skills (umbrella#502); the cadence guard can scan another checkout and says what it read (umbrella#497); an exception annotation for symbol citations (umbrella#463); a non-blocking PHPCS report of WordPress security sniffs (umbrella#457); the read-only subagents' model setting (umbrella#514); `pr-status.sh` reports a PR's merge-gate facts in one call (umbrella#517); inbound request-id precedence (core#207); Dependabot updates (FE#303, #305, #446–#448, #455, #460, #464, #548, #559) |

## Recently shipped (2026-12-04, merged to `main`)

Feature work only; hardening work and plugin deployment records are tracked privately.

| Area | Highlights |
|---|---|
| Frontend presentation | Removed the placeholder ad carousel, improved compact navigation and mobile controls, clarified disabled actions and landing copy, and removed duplicate trust signals (FE#542) |
| Frontend loading | Deferred secondary rails and optional SDK work, avoided inactive profile reads, and respected reduced motion in animated effects (FE#543) |
| Search and Watching | Honest unavailable/partial search states, keyboard tabs, public page handles and avatar fallbacks (FE#540, search#58, umbrella#488); server-labelled recorded-tier summaries with unknown-history and unavailable states (FE#541, trust#960, umbrella#487); member-search follow-up (trust#961) |
| Accessibility | Named results sections preserve heading order on discovery and member collections, landing headings follow their section hierarchy, search tier labels use readable text tokens, and the header brand preserves its word boundaries and decorative logo semantics (FE#544–#546). The actual final staging mobile audit passed the contrast, visible-name and heading-order rules; both-theme contrast is covered by regressions. |

## Recently shipped (2026-12-02 → 12-03, merged to `main`)

Feature work only; hardening work is tracked privately.

| Area | Highlights |
|---|---|
| Landing page | `GET /floor/ledger`, real recent reputation activity, honouring members' listing opt-out (trust#942, #944; umbrella#469, #473; FE#490); the hero's ledger shows those real events, and the "0 · 0 · 100%" stat row is gone (FE#512); the preloader logo animates in CSS from first paint (FE#513); the landing peek shows posts people wrote (trust#951) |
| Cards and trust signals | Community cards carry their group's cover photo (trust#938, umbrella#466); `Card.score_state`: a card says whether anything has moved its score (trust#954, umbrella#481, FE#524); "No score yet" in place of the default score on cards, the page header, the Standing panel and share images (FE#530), with the tier chip hidden while unscored (FE#533); `Card.handle_is_machine_made` for indexer-minted validator pages (trust#956, umbrella#483, FE#531); card-face micro type raised to the 10px floor (FE#522); a dash for zero stats on community cards (FE#526) |
| Member pages | The member profile and About pages use the shared detail header; the old boxed trust summary is removed (FE#525, FE#529) |
| Communities and Explore | One filter kit, and Communities applies a chain on change (FE#517); the chain select follows the URL after Back or CLEAR (FE#523); Explore shows two cards per row on desktop (FE#516) |
| Sharing | Shared links preview with a title, a line and the card (FE#515) |
| Validators | Validator teams: a fresh team for each new proof owner, and the owner's team-permissions page (trust#948, #950); reading a Solana vote account's withdraw authority (trust#949) |
| Posts | A public view count on authored posts, shown from ten views (trust#957, umbrella#484, FE#534) |
| Notifications | The weekly digest runs once at a time and sends one digest per member per window (trust#946, umbrella#474) |
| UI audit (A9 and accessibility) | Shared button roles across Hall and validator controls, public pages, the composer, the feed, messages and settings (FE#492, FE#519, FE#532, FE#535); a compact analytics consent card (FE#521); text-safe colours, hover colours and focus rings (FE#504, FE#505, FE#520, FE#528); screen-reader text on chips ends cleanly (FE#536); root and route error boundaries (FE#494–#496); an inert mobile menu, one `<main>` plus a skip link, restored focus rings, 44px tap targets, auth-form focus handling, and the hidden side of a card out of the Tab order (FE#498, #500, #503, #507, #508, #509) |
| Admin | Validator directory rows say "Owner record missing" when an owner record can't be read (FE#493, FE#497); the moderation queue's loading, first-load error and empty states (FE#501) |
| Tooling | One TypeScript-compiler comment helper for every source-scan guard (FE#527); vitest's NODE_ENV pinned to test (FE#506) |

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
