# BCC Database Schema

> Generated from live `information_schema` on 2026-06-25 (dev DB). Supersedes the
> prior hand-maintained partial. Regenerate when schema changes; a declared-vs-live
> drift guard is being added in Phase 2/5.
>
> The watch tables (`wp_bcc_watch_meta` / `wp_bcc_watch_batches`) and the
> `page_follows.tier_at_watch` column were reconciled to live on 2026-06-28 after the
> pull→watch rename.
>
> **2026-07-09 reconciliation:** the 17 legacy orphan tables were dropped from the dev
> DB (they never had owning code; `includes/database/drop-legacy-orphans.php` already
> auto-drops them on fresh/prod installs). The retired `wp_bcc_trust_endorsements`
> (folded into `trust_attestations`) and `wp_bcc_trust_flags` (disputes reconciliation)
> were removed from this inventory, and three live-but-undocumented tables
> (`attestor_reliability_cache`, `collection_signals`, `trust_stokes`) were added. The
> inventory now matches code-declared == live. Row counts below remain the 2026-06-25
> snapshot unless noted.

Prefix: `wp_`. Engine: InnoDB. **68** `wp_bcc_*` tables live — all active; no orphans.
(Recounted 2026-08-04: the prior "48" was the 2026-07-23 reconcile snapshot and had
gone stale as Rank Phases 1–5, validator messaging, and search analytics appended
rows without bumping it. Rank Phase 6 itself is a net-zero swap —
`wp_bcc_trust_polls` + `wp_bcc_trust_ballots` added; `wp_bcc_dispute_panel` +
`wp_bcc_dispute_participations` dropped by the `cleanup_dispute_panel_v1` /
`cleanup_dispute_participations_v1` migrations. Rank Phase 7 (2026-08-04) added
`wp_bcc_trust_community_ownership_log`, 57 → 58. Rank Phase 8 (2026-08-04) added
`wp_bcc_trust_findings` + `wp_bcc_trust_finding_decisions`, 58 → 60.
Rank helping emitters (2026-08-04) added `wp_bcc_trust_helpful_marks`,
60 → 61. Validator relationships (2026-11-23) added
`wp_bcc_validator_relationship_log`. The handles of deleted accounts
(2026-12-23) added `wp_bcc_gone_handles`, 61 → 62. The page to stop
messages (2026-12-24) added `wp_bcc_no_more_messages`, 62 → 63. The
feedback form (2026-12-28) added `wp_bcc_feedback`, 63 → 64. The
credit history of Solana vote accounts (2026-12-30) added
`wp_bcc_onchain_solana_votes`, 64 → 65. The former addresses of
validators (2026-12-31) added `wp_bcc_onchain_former_addresses`, 65 → 66.
Staff holds on claiming added `wp_bcc_onchain_claim_holds` and the staff
decisions on disputes `wp_bcc_dispute_decisions` (both 2027-01-01), 66 → 68. The
inventory below holds 67 Active rows + 1 RETIRED marker (`wp_bcc_user_ranks`).)

Row counts are exact (`SELECT COUNT(*)`) for orphan candidates and ambiguous
tables; the rest are the InnoDB `information_schema` estimate (≈), adequate for a
reference doc. Ownership is the bcc-trust plugin unless noted; "Owning code" cites
the table-name accessor (`TableRegistry::*`), the creating schema file, or the
Repository/Service that reads it.

---

## Schema-install gate vs. data-migration runner

bcc-trust has **two independent mechanisms** under `includes/database/`. They are
easy to conflate; keeping them apart matters because conflating them is what left
the wallet-privacy backfill dormant (see `docs/wallet-privacy-policy.md` ▸ finding
14).

**(a) Schema-install gate — DDL only.** `bcc_trust_create_tables()` runs table
creation/`dbDelta` only when `BCC_TRUST_SCHEMA_VERSION` changes.
`BCC_TRUST_SCHEMA_VERSION` is the md5 of the `schema-*.php` files (plus the
`DisputeRepository` / `SignalRepository` schema contributors). A deploy that
does not alter any `schema-*.php` leaves the hash unchanged, so the gate
early-returns and `create_tables()` never fires. This is correct **for DDL** —
you do not want `dbDelta` on every request — but it means the gate is the **wrong
place to hang data migrations**: a data-only fix touches no schema file, so it
would never run.

**(b) Data-migration runner — schema-hash independent.**
`bcc_trust_run_pending_migrations()` runs on `plugins_loaded` (registered in
`bcc-trust.php`, `accepted_args=0`), regardless of `BCC_TRUST_SCHEMA_VERSION`. It
walks an **ordered registry** (`bcc_trust_pending_migrations()`), and for each
not-yet-complete migration:

- acquires a per-migration `\BCC\Core\DB\AdvisoryLock` (MySQL `GET_LOCK`,
  session-scoped so it self-releases if the request dies — crash-safe, no stuck
  lock), re-checks completion under the lock, runs the migration callback, and
  records completion **only** when the callback returns `BCC_TRUST_MIGRATION_COMPLETE`;
- a callback that returns `INCOMPLETE` (e.g. a batch cap was hit with rows still
  remaining, or the fail-closed empty-salt guard tripped) is retried on the next
  `plugins_loaded` — completion is durable and idempotent, so a re-run after a
  crash resumes rather than repeats;
- an all-done fast-path signature lets the common "nothing pending" case skip the
  registry cheaply.

Current registry: `canonical_handles_v1`, `wallet_placeholder_emails_v1`. The
schema-install path in `tables.php` is itself routed through the same runner.

> **Rule.** New data backfills register in the runner (`bcc_trust_pending_migrations()`),
> **never** inside `create_tables()` or behind the schema-version gate. A
> files-only deploy is then sufficient to migrate any DB — no schema bump, no
> reactivation, no manual `wp eval`. Added by trust#118 (2026-07-24).

---

## Master inventory

| Table | ~rows | Purpose | Owning code | Status |
|---|---|---|---|---|
| wp_bcc_trust_votes | ≈2 | Per-(voter,page,category) trust votes; weight + vesting | TableRegistry::votes / VoteRepository | Active |
| wp_bcc_trust_page_scores | 403 | Per-(page,category) aggregate score row (self-page tier lives here) | TableRegistry::scores / PageScoreRepository | Active |
| wp_bcc_trust_score_events | 3969 | Audit trail of score/tier transitions per page | TableRegistry::scoreEvents | Active |
| wp_bcc_trust_page_scores_velocity | 1 | Daily score-delta track per page | TableRegistry::scoreVelocity | Active |
| wp_bcc_trust_login_days | 0 | Explicit-login day buckets (Rank Phase 1; RankLoginListener is the only writer — no request-touch) | TableRegistry::loginDays / schema-login-days.php | Active |
| wp_bcc_trust_tier_days | 0 | Daily trust-tier ordinal per user (Rank Phase 1; feeds the §13.1 promotion windows; missing row = non-qualifying day) | TableRegistry::tierDays / schema-tier-days.php | Active |
| wp_bcc_trust_rank_events | 0 | Append-only Rank evidence ledger (Rank Phase 4, shadow; one row per event×category; reversal = status flip; NEVER pruned) | TableRegistry::rankEvents / schema-rank-events.php / RankEventsRepository | Active |
| wp_bcc_trust_cluster_findings | 0 | Formal non-independence determinations (Rank Phase 4, R3; representative-member semantics; distinct from patterns/fraud_analysis signal stores) | TableRegistry::clusterFindings / schema-cluster-findings.php / ClusterFindingsRepository | Active |
| wp_bcc_trust_rank_state | 0 | Canonical Rank progression row (Rank Phase 5; one row per RANKED member — missing row = New Member fail-safe; column is rank_slug because RANK is a MySQL 8 reserved word) | TableRegistry::rankState / schema-rank-state.php / RankStateRepository | Active |
| wp_bcc_trust_rank_pending | 0 | 24h Apprentice confirmation clock (Rank Phase 5, R1; states pending/confirmed/voided; voided re-arms on a new contribution, F-71) | TableRegistry::rankPending / schema-rank-pending.php / RankPendingRepository | Active |
| wp_bcc_trust_community_ownership_log | 0 | Append-only custody ledger for User-kind communities (Rank Phase 7, §21.2; events create/receive/transfer_out; cooldown = MAX(created_at) per user, read live; rows never mutate) | TableRegistry::communityOwnershipLog / schema-community-ownership-log.php / CommunityOwnershipLogRepository | Active |
| wp_bcc_trust_findings | 0 | Formal misconduct findings per member (Rank Phase 8, §15; wp-admin issuance ONLY; penalty/ceiling values are issuance-time snapshots; status active/reversed; once-only appeal gate on appeal_status; distinct from cluster_findings) | TableRegistry::findings / schema-findings.php / FindingsRepository | Active |
| wp_bcc_trust_finding_decisions | 0 | Append-only decision history per finding (Rank Phase 8, §15.5; issued + upheld/reduced/reversed/remanded rows; no update, no delete — original penalty snapshot survives in the issued row) | TableRegistry::findingDecisions / schema-finding-decisions.php / FindingDecisionsRepository | Active |
| wp_bcc_trust_helpful_marks | 0 | Deliberate "Mark helpful" endorsements on posts/comments (Rank helping emitters, 2026-08-04; §9.2 credible-Helpful-mark route — a credible marker credits the content author's `helping` evidence; UNIQUE(act_id,user_id) = one mark per person per act; distinct from cosmetic reactions/stoke) | TableRegistry::helpfulMarks / schema-helpful-marks.php / HelpfulMarkRepository | Active |
| wp_bcc_trust_attestations | 9 | §J attestation layer (Vouch / Back); successor to the retired endorsements table | TableRegistry::trustAttestations / schema-trust-attestations.php | Active |
| wp_bcc_attestor_reliability_cache | 4 | Nightly recompute cache of AttestationOutcomeClassifier per attestor (PK user_id); cron owns writes, reads fall back to live compute | TableRegistry::attestorReliabilityCache / schema-attestor-reliability-cache.php | Active |
| wp_bcc_trust_stokes | 7 | One row per (act_id,user_id) stoke; feeds feed heat_stage + public stoke_count (never scores) | TableRegistry::stokes / schema-stokes.php | Active |
| wp_bcc_trust_activity | 571 | Recent trust-action activity log (rate-limit + fraud signal) | TableRegistry::activity | Active |
| wp_bcc_trust_activity_archive | 115 | Aged-out rows from trust_activity | TableRegistry::activityArchive | Active |
| wp_bcc_trust_page_flags | 0 | Public page flags (signal only, no score impact) | TableRegistry::pageFlags / schema-page-flags.php | Active |
| wp_bcc_trust_edges | 1 | Directed trust graph edges (PageRank inputs) | TableRegistry::edges | Active |
| wp_bcc_trust_patterns | 0 | Detected behavioral patterns per user (fraud) | TableRegistry::patterns | Active |
| wp_bcc_trust_device_fingerprints | 0 | Device fingerprints + automation scoring per user | TableRegistry::fingerprints | Active |
| wp_bcc_trust_fraud_analysis | 120 | Cached fraud-score analysis per user (TTL) | TableRegistry::fraudAnalysis | Active |
| wp_bcc_trust_suspensions | 0 | User suspension ledger | TableRegistry::suspensions | Active |
| wp_bcc_trust_user_info | 119 | Denormalized per-user trust/fraud summary (source of truth) | TableRegistry::userInfo / schema-user-info.php | Active |
| wp_bcc_trust_user_verifications | 2 | Per-user external verifications (GitHub/X/domain/wallet) | TableRegistry::userVerifications | Active |
| wp_bcc_trust_quest_log | 9 | Onboarding quest completions per user | TableRegistry::questLog | Active |
| wp_bcc_post_shortcodes | 133 | Sidecar act_id → 8-letter public shortcode for post permalinks (`/u/{handle}/post/{code}`) | PostShortcodeRepository / schema-post-shortcodes.php | Active |
| wp_bcc_trust_post_reach_daily | 0 | F-324 post analytics REACH: additive views / daily-unique-viewers / profile-visits per (post, UTC day, source). Day-keyed so no lifetime row goes hot; deliberately NO 'cold-start' source (FeedColdStartService forbids per-block comparison) | TableRegistry::postReachDaily / schema-post-reach-daily.php | Active |
| wp_bcc_trust_post_view_dedupe | 0 | F-324 post analytics: a per-day guard so one reader counts once per post per day, with rows swept at a 36-hour age TTL (held below the "within 48 hours" deletion the privacy copy promises; a row is only useful while its own UTC day is current, i.e. at most 24h). Holds a per-day-salted keyed HMAC, never an identity — the TTL IS the erasure story (no on-request delete path; the hash is not reversible to a user id) | TableRegistry::postViewDedupe / schema-post-view-dedupe.php | Active |
| wp_bcc_trust_digest_sends | 0 | F-618: one row per (member, weekly digest window) recording that the §I1 email digest was mailed, so a retried, overlapping or resumed run cannot mail the same member twice. The PK collision IS the "already sent" answer. `window_start` is the weekly SLOT, not the run time — a stable bucket, or two runs minutes apart would both send | TableRegistry::digestSends / schema-digest-sends.php | Active |
| wp_bcc_user_ranks | 0 | Awarded ranks per user — backed the never-built conferred-Foreman role | none (repo + schema deleted 2026-07-09); dropped by `includes/database/drop-user-ranks-table.php` | RETIRED |
| wp_bcc_page_read_model | 2777 | Denormalized page read model for discovery/search | TableRegistry::pageReadModel / schema-project.php | Active |
| wp_bcc_rm_dirty_queue | 0 | Dirty-page queue driving read-model recompute | TableRegistry::dirtyQueue | Active |
| wp_bcc_page_follows | 12 | Who watches which page, with or without an owner | TableRegistry::pageFollows | Active |
| wp_bcc_watch_meta | 24 | Per-follow watch bookkeeping | TableRegistry::watchMeta | Active |
| wp_bcc_watch_batches | 13 | Watch batch emission log | TableRegistry::watchBatches | Active |
| wp_bcc_gone_handles | 0 | Handles of deleted accounts, as fingerprints, so nobody else can take one; one column, rows only added | TableRegistry::goneHandles / schema-gone-handles.php / GoneHandleRepository | Active |
| wp_bcc_no_more_messages | 0 | Codes of the page "Do not contact me again": a code and a time, nothing else; rows only added, about 100,000 at most | TableRegistry::noMoreMessages / schema-no-more-messages.php / NoMoreMessagesRepository | Active |
| wp_bcc_feedback | 0 | What members tell the team from the feedback form; one row per message, deleted with the account or after 12 months | TableRegistry::feedback / schema-feedback.php / FeedbackRepository | Active |
| wp_bcc_photo_alts | 1 | a11y alt-text sidecar 1:1 with peepso_photos.pho_id | TableRegistry::photoAlts | Active |
| wp_bcc_blog_chain_tags | 3 | Many-to-many blog post ↔ chain tags | schema-blog-chain-tags.php | Active |
| wp_bcc_content_reports | 0 | User content reports (moderation queue) | TableRegistry::contentReports | Active |
| wp_bcc_user_reports | 2 | Member-on-member reports | UserReportRepository | Active |
| wp_bcc_hidden_activities | 0 | Moderator-hidden activity ids | TableRegistry::hiddenActivities | Active |
| wp_bcc_target_divergence_state | 5 | §J.8 divergence-state notifier sidecar (prior-state memory) | TableRegistry::targetDivergenceState | Active |
| wp_bcc_disputes | 1 | Vote disputes (status, adjudication) — members vote in open community polls (Rank Phase 6), staff confirm every result | Disputes domain (DisputeRepository) | Active |
| wp_bcc_dispute_decisions | 0 | The staff decision on a dispute, one per dispute | Disputes domain (DisputeDecisionRepository) | Active |
| wp_bcc_trust_polls | 0 | Generic meaningful-voting poll engine — one row per poll over a subject (Rank Phase 6; `dispute` is the first poll_type; one OPEN poll per subject via STORED generated `open_lock` + unique index) | TableRegistry::polls / schema-polls.php / PollRepository | Active |
| wp_bcc_trust_ballots | 0 | Per-voter poll ballots — one row per CAST (recast/withdraw close a row; §16.6 weight snapshot copied verbatim; close-time cluster-audit columns; one ACTIVE ballot per voter per poll via `active_lock`) | TableRegistry::ballots / schema-ballots.php / BallotRepository | Active |
| wp_bcc_push_subscriptions | 3 | Web-push VAPID subscriptions per user/device | TableRegistry::pushSubscriptions | Active |
| wp_bcc_chains | 21 | Supported chains registry (RPC/REST/explorer config); also carries the three per-chain NFT flags — `cosmwasm_nft_discovery_enabled` (CosmWasm-scanner opt-in, 2026-08), plus `bcc_supports_nft_collections` and `manual_collection_discovery_enabled` (per-chain NFT capability model, 2026-08 — the latter is misleadingly named and gates ONE-contract manual intake, not chain-wide discovery; see its column entry). All three are DEFAULT 0 with no backfill — installing or updating opts in exactly zero chains | schema-chains.php (Onchain) | Active |
| wp_bcc_chain_nft_capabilities | 0 | Per-chain NFT driver OVERRIDES: one row per (chain, operation, driver) that DISABLES or REORDERS a driver the code registry already offers. Narrow-only — a row can never grant a driver operation the code does not implement, and an absent row means "registry default applies". Empty on every install | schema-chain-nft-capabilities.php / ChainNftCapabilityRepository | Active |
| wp_bcc_chain_checkpoints | 8 | Per-chain indexer checkpoint + CU budget (the 2026-08 `cw_*` CosmWasm-discovery columns were dropped with the scanner schema in S9b) | schema-chain-checkpoints.php | Active |
| wp_bcc_discovery_runs | retired | PR 7A durable run ledger for administrator-requested discovery scans (status, lease, attempts, bounded stop reason, work counts). PR 7.3 adds `chunks_used`, bounding one authorized multi-chunk session. Execution HISTORY only — it holds no cursor, so it is not a second progress table. ⛔ **DORMANT since the 2026-09-18 scanner freeze (bcc-trust #261)**: no new run can be created, claimed or executed, and `bcc_discovery_run_maintenance` no longer prunes, so existing history is retained rather than aged out. ⛔ **DROPPED** by the migration `drop_scanner_schema_v1` (bcc-trust #290). No `schema-*.php` file declares it, so dbDelta neither creates nor re-creates it | schema-discovery-runs.php | RETIRED |
| wp_bcc_cosmwasm_code_families | retired | CosmWasm code-family inventory: one row per (chain, code id) with its CW-721 classification, bounded probe evidence, retry/backoff state and contract-enumeration cursor (CosmWasm discovery 2026-08; `not_cw721` is terminal and never routinely re-classified). ⛔ **DORMANT since the 2026-09-18 scanner freeze (bcc-trust #261)** — the scanner that discovers, classifies and enumerates is frozen, so **no new row can be created**. ⚠ Not write-inert, though: the **unfrozen** Cosmos endpoint switch (`ChainsPage::ACTION_ENDPOINT_SWITCH` → `CosmosEndpointTransition::execute()`) still calls `CosmwasmCodeFamilyRepository::clearContractCursors()` on EXISTING rows, so the table is maintained, not abandoned. ⛔ **DROPPED** by the migration `drop_scanner_schema_v1` (bcc-trust #290). No `schema-*.php` file declares it, so dbDelta neither creates nor re-creates it | schema-cosmwasm-code-families.php / CosmwasmCodeFamilyRepository | RETIRED |
| wp_bcc_cosmwasm_contracts | retired | CosmWasm contract candidate ledger: one row per (chain, contract address) with classification, retry state, cached operator-deny flag and emit marker (CosmWasm discovery 2026-08; this durable row IS the memory that stops previously-inspected contracts being reprocessed). ⛔ **DORMANT since the 2026-09-18 scanner freeze (bcc-trust #261)** — the scanner is the only thing that discovers contracts, so **no new row can be created**. Manual Add Collection does not touch this table at all: `ManualCollectionIntakeService` uses `ChainRepository` and `CollectionRepository::addManual()` only. ⚠ Not write-inert, though: the **unfrozen** Hide/Unhide stance actions (`VerifyCollectionsPage::ACTION_HIDE` / `ACTION_UNHIDE` → `CosmwasmDiscoveryService::syncDenyFlags()` → `CosmwasmContractRepository::setDenied()`) still UPDATE the `denied` column on an EXISTING row. That path inserts nothing — `syncDenyFlags()` skips an address with no row. ⛔ **DROPPED** by the migration `drop_scanner_schema_v1` (bcc-trust #290). No `schema-*.php` file declares it, so dbDelta neither creates nor re-creates it | schema-cosmwasm-contracts.php / CosmwasmContractRepository | RETIRED |
| wp_bcc_wallet_links | 9 | User↔wallet links per chain | schema-wallets.php / WalletRepository | Active |
| wp_bcc_onchain_signals | 3 | Unified on-chain trust signals (wallet age/tx/role boost) | schema-core.php / OnchainSignalRepository | Active |
| wp_bcc_onchain_claims | 0 | Entity claims (incl. page claims via entity_type='page'; page team rows: claim_role administrator/representative, status invited/active) | schema-claims.php | Active |
| wp_bcc_onchain_claim_holds | 0 | Staff holds on wallet claims with one validator key; a running hold has no ended_at, an ended one stays as a record | schema-claim-holds.php / ClaimHoldRepository | Active |
| wp_bcc_validator_relationship_log | 0 | Hash-chained, append-only history of validator relationships (owner links, revokes, cancels, supersessions, team changes); rows never mutate | TableRegistry::validatorRelationshipLog / schema-validator-relationship-log.php / ValidatorRelationshipLogRepository | Active |
| wp_bcc_operator_profiles | 0 | One shared public branding/profile record per validator operator account (brand name, bio, links, logo attachment) | schema-operator-profiles.php / OperatorProfileRepository | Active |
| wp_bcc_operator_profile_overrides | 0 | Optional per-validator-page profile overrides; null inherits the operator's shared value | schema-operator-profiles.php / OperatorProfileRepository | Active |
| wp_bcc_onchain_collections | 314 | NFT collection metadata cache (TTL) | schema-collections.php | Active |
| wp_bcc_validator_step_ups | 0 | Short-lived, single-use staff re-confirmations (password + emailed code) for validator relationship changes; purged after expiry | TableRegistry::validatorStepUps / schema-validator-step-ups.php / ValidatorStepUpRepository | Active |
| wp_bcc_collection_signals | 2 | Per-(user,collection) demand/verify stance signals (airdrop-proof demand queue) | schema-collection-signals.php / CollectionSignalRepository | Active |
| wp_bcc_onchain_collection_pieces | 0 | Individual NFT pieces within a collection (TTL) | schema-collection-pieces.php | Active |
| wp_bcc_onchain_validators | 3060 | Validator registry + enrichment (Cosmos/etc.) | schema-validators.php | Active |
| wp_bcc_onchain_solana_votes | 0 | Per Solana validator: the last finished epoch and credit total seen on its vote account, and its open case if there is one | schema-solana-votes.php / SolanaVoteRepository | Active |
| wp_bcc_onchain_former_addresses | 0 | The operator addresses a stored validator had before | schema-former-addresses.php / FormerAddressRepository | Active |
| wp_bcc_onchain_delegations | 0 | Per-wallet validator delegations (TTL) | schema-delegations.php | Active |
| wp_bcc_validator_msg_activation | 0 | Validator-messaging first-activation record (one row per validator page; the pre-claim backlog belongs to the first verified operator claim) | schema-validator-msg-activation.php | Active |
| wp_bcc_validator_msg_queue | 0 | Validator-messaging pre-claim message queue (messages to a not-yet-claimed validator; delivered to the first verified operator on claim) | schema-validator-msg-queue.php | Active |
| wp_bcc_nft_holdings | 0 | Confirmed NFT holdings per wallet link | schema-nft-holdings.php | Active |
| wp_bcc_nft_spam_contracts | 0 | NFT spam contract allow/deny rules | schema-nft-spam-contracts.php | Active |
| wp_bcc_user_nft_selections | 2 | User-curated NFT showcase selections | schema-nft-selections.php | Active |
| wp_bcc_helius_seen_signatures | 0 | Solana Helius webhook dedup (seen signatures) | schema-helius-seen-signatures.php | Active |
| wp_bcc_search_terms | 5 | Search-analytics aggregate per (norm_term, vertical, day); self-heal installed, daily-pruned (bcc-search) | SearchTermsRepository (bcc-search) | Active |

> ### ⚠ Scanner retirement: the three CosmWasm tables and the `cw_*` columns
>
> **These tables and columns can hold data.** Dropping them destroys it, so the
> drop needs a verified backup first. An estimate of `0` in this inventory is
> not proof that a table is empty.
>
> ### The retirement is a TWO-DEPLOY sequence, and the order is load-bearing
>
> **S9a — code only, already prepared, no schema change.**
> `ChainCheckpointRepository::COLUMNS` stops naming the seven `cw_*` columns
> and `ChainRepository::COLUMNS` stops naming `cosmwasm_nft_discovery_enabled`;
> the twelve `cw_*` repository writers that went callerless when the scanner
> was deleted are removed. **Every table, every column and every
> `schema-*.php` installer stays exactly as it is.**
>
> **S9b — the drop, behind a verified backup.** Removes the three
> `schema-*.php` files and their registry accessors, and drops the three
> tables and the eight columns.
>
> **⚠⚠ THESE INVENTORY ROWS FLIP TO `Status = RETIRED` IN A PRECEDING
> UMBRELLA PR, NOT "in the same commit".** An earlier version of this note
> said the same commit, which is impossible — the rows live in THIS repo and
> the `CREATE TABLE` lives in bcc-trust — and it is also the wrong order.
> Measured against a local replica of this repo's CI, all four combinations:
>
> | docs Status | bcc-trust | declared | documented | guard |
> |---|---|---|---|---|
> | Active | main (pre-S9b) | 65 | 65 Active, 1 ORPHAN | PASS, exit 0 |
> | **RETIRED** | **main (pre-S9b)** | 65 | 62 Active, 4 ORPHAN | **PASS, exit 0, 0 info** |
> | Active | S9b head | 62 | 65 Active, 1 ORPHAN | **FAIL, exit 1, 3 drift** |
> | RETIRED | S9b head | 62 | 62 Active, 4 ORPHAN | PASS, exit 0 |
>
> Check 1a is *every documented-Active table must be declared in code*, and
> `RETIRED` is treated as `ORPHAN` — expected absent from code, INFO-only —
> so a RETIRED row whose table is still declared is not flagged at all. The
> reverse order fails from the moment bcc-trust `main` loses the declarations.
>
> **⚠ Guard changed after this was measured (issue #162).** The guard now
> *fails* a documented-RETIRED (or ORPHAN) table that is still declared —
> otherwise relabelling a live table was a static false-green. The window
> above is still the required order, but it now has to be opened explicitly:
> the umbrella PR that flips a row to `RETIRED` while bcc-trust `main` still
> declares the table must also add that table, with a reason, to
> `RETIREMENT_WINDOW` in `scripts/schema-drift-guard.php`. The follow-up
> umbrella PR removes the entry once the drop has merged; an entry left behind
> fails as stale. The Status cell must also be exactly `Active`, `ORPHAN` or
> `RETIRED` — any other wording fails.
>
> ⚠ And it cannot be dodged by timing: `.github/workflows/ci.yml` checks the
> plugin out with no `ref:`, so `actions/checkout` takes bcc-trust's **default
> branch**. This repo's CI always compares its docs against bcc-trust `main`,
> never against a PR head.
>
> So during the window between the two merges the `Status` column reads
> `RETIRED` while the prose below still says "still declared, still created by
> dbDelta". That is accurate for the window and deliberate: the Status cell is
> what the guard reads, and it has to move first. The prose is corrected when
> S9b lands.
>
> **Why not one deploy.** A `SELECT` that names a dropped column does not
> degrade — it fails outright. `ChainRepository` caches an `ERROR_SENTINEL`, so
> the operator-visible symptom of getting this backwards is **every chain
> reporting UNKNOWN**, cached, with nothing in the log. Removing the columns
> from the projection first means the drop cannot produce that.
>
> **⚠ Two traps in S9b specifically.**
>
> 1. `bcc_onchain_add_chains_cosmwasm_discovery_column()` must be deleted in
>    the *same commit* as the column drop. It is retained by S9a and still
>    re-adds the column on a schema pass, so a drop without it is undone by
>    the next request.
> 2. Removing the three `schema-*.php` files changes
>    `BCC_TRUST_SCHEMA_VERSION`, which is a content hash over
>    `glob(includes/database/schema-*.php)` plus two named self-installers:
>    **`1a0bf150b1` → `db054e2c71`** (55 inputs → 52). An earlier version of
>    this note said `6e7f3a39e6`, which was wrong twice over: the stamp hashes
>    file BYTES, and this repo's working copies are CRLF while its blobs and
>    the deployed files are LF; and it had been computed over a tree that still
>    held the three deleted files. Recomputed two independent ways — from a
>    `core.eol=lf` archive, and straight out of the object database with
>    `git cat-file blob` — with `c1ecd1d9` as a control, which must reproduce
>    `1a0bf150b1 (55 inputs)` and does. dbDelta therefore fires on the very next
>    request after an S9b deploy, and a files-only rsync is enough to trigger
>    it — there is no separate "run migrations" step.
>
> **Columns: what CI polices now (issue #132).** When this was written, the
> guard compared only table names and index tuples, so the `cw_*` drop was
> invisible to it in both directions. That drift then sat in this document,
> green, until #132. CHECK 3 now compares every documented-Active table's
> column block with the columns its shipped schema code declares, statically
> and in both directions. It still sees only the code and the doc, never a
> database: whether a drop migration has actually RUN on an environment is
> covered by the integration tests on real engines —
> `ChainCheckpointRetiredColumnsIntegrationTest` and
> `ChainsCapabilityColumnAnchorIntegrationTest`, both of which run the
> projection with the retired columns present *and* dropped, on MySQL and
> MariaDB.

> The 17 legacy orphan tables previously listed here (`onchain_dao_stats`,
> `onchain_treasury`, `user_locals`, `page_claims`, `wallet_signals`,
> `trust_eligibility`, `trust_user_risk`, `endorsement_types`,
> `trust_endorsement_types`, and the six `project_*` / `trust_page_*` pre-self-page
> tables) were dropped 2026-07-09. They had no owning code; see
> `includes/database/drop-legacy-orphans.php`.

---

## Active tables — per-table detail

Legend: column rows are `name · type · null · key` (key: PK / UQ unique / K indexed; FK·generated·auto noted inline).
`OPTIONAL` in a row marks a column that **no schema install creates**. Only a hand-run script, named on that row, adds it, so code must not assume it exists.
A bullet beginning `*Column dropped:*` or `*Columns dropped:*` is history, not a column row.
Indexes listed as `name (cols) [unique]`.

### Core / trust engine

#### wp_bcc_trust_votes
Per-(voter,page,category) trust vote with weight + vesting lifecycle.
- id · bigint unsigned · NO · PK auto
- voter_user_id · bigint unsigned · NO · K
- page_id · bigint unsigned · NO · K
- category_id · bigint unsigned · NO
- vote_type · tinyint · NO
- weight · decimal(8,4) · NO
- vested_weight · decimal(8,4) · NO
- fraud_score_at_vote · tinyint unsigned · YES
- vesting_stage · tinyint unsigned · NO · K
- vesting_started_at / fully_vested_at · datetime · YES
- weight_corrected_at · datetime · YES · K
- reason · varchar(100) · YES
- explanation · text · YES
- status · tinyint · NO — `0` retracted by the voter (re-casting restores the row; purged after `BCC_TRUST_CLEANUP_VOTES` days) · `1` active (the only value any score, feed or count reads) · `2` removed by accepted dispute (no new downvote on this page after a decision by BCC staff; an upvote is possible; never purged by the cleanup sweep) · `3` removed by moderation — admin clear, ring invalidation, account deletion (re-vote blocked; restorable via `VoteRemovalService::restoreModeratedVotes()` for `MODERATION_RESTORE_WINDOW_DAYS` = 90 days, then purged; a downvote that BCC staff found unfair in a dispute is not restored). Constants on `VoteRepository::STATUS_*`. Bulk removal only ever moves `1 → 3` (bcc-trust #428)
- ip_address · varbinary(16) · YES · K
- created_at · datetime · NO · K
- updated_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uq_voter_page_cat (voter_user_id,page_id,category_id) [uq]; idx_page_recent (page_id,status,created_at); idx_page_score (page_id,status,weight); idx_page_voter (page_id,voter_user_id,status); idx_page_votes (page_id,vote_type,status); idx_votes_page_cat_status (page_id,category_id,status); idx_vote_lookup (voter_user_id,page_id,category_id,status); idx_voter_history (voter_user_id,created_at); idx_voter_status_date (voter_user_id,status,created_at); idx_vesting (vesting_stage,fully_vested_at); idx_correction (weight_corrected_at,fraud_score_at_vote); idx_created (created_at); idx_ip_lookup (ip_address,created_at) — dup `idx_voter_created` dropped by drop-legacy-indexes v2 (2026-07-23)

#### wp_bcc_trust_page_scores
Per-(page,category) aggregate score row. Self-page tier is the page row here.
- page_id · bigint unsigned · NO · PK
- category_id · bigint unsigned · NO · PK
- page_owner_id · bigint unsigned · NO · K — `0` means the page has no owner. That is an author an admin cleared, or, since bcc-trust #733, a **released page**: revoking a claim hands the page back, and its rows move from the revoked owner to `0`. They keep their score history until the next claim takes them over, and their `onchain_bonus` is cleared. A row is never *created* at `0`: `ScoreRepository::createIfNotExists()` refuses an unresolved owner and returns the existing row instead. Owner-keyed reads skip `0` (vote-integrity voted pages, vouch edges, the trust-edge backfill), since there is nobody to draw an edge to
- total_score · decimal(5,2) · NO
- onchain_bonus / attestation_bonus · decimal(10,2) · NO — `attestation_bonus` is the trust-attestation (vouch) synthesis term in `TrustScoreService`. It replaced `endorsement_bonus`, which `includes/database/drop-endorsement-bonus.php` dropped from both score tables (Slice E follow-up, 2026-06-28)
  - `onchain_bonus` is the page owner's: the same on every entity page they own (`BonusService::recomputeAndApply()` writes them all), and 0 on their self-page while they own one (DECISIONS W22)
- positive_score / negative_score · decimal(5,2) · NO
- vote_count / unique_voters · int unsigned · NO
- confidence_score · decimal(3,2) · NO · K
- reputation_tier · varchar(20) · NO · K
- endorsement_count · int unsigned · NO
- last_vote_at · datetime · YES
- last_calculated_at · datetime · NO
- fraud_metadata · text · YES
- recalculate_required · tinyint(1) · NO · K
- recalc_failures · int unsigned · NO · K
- contribution_bonus / penalty_adjustment · decimal(10,2) · NO
- elite_eligible · tinyint(1) · NO · K — §J.12 cross-table gate on the top tier (distinct backers / tenure / clean dispute record), owned by `EliteEligibilityService`. Denormalized here so the eight inline tier-writing UPDATEs can read it without a join.
- elite_eligible_at · datetime · YES · K — last evaluation. **NULL means "never evaluated" and is GRANDFATHERED by `TrustScoreService::tierSql()`** — without that, shipping the column would itself demote every existing elite. `elite_eligibility_backfill_v1` converts NULLs into real verdicts; once drained the disjunct is dead code and can be dropped.
- Indexes: PRIMARY (page_id,category_id) [uq]; idx_cat_score (category_id,positive_score,total_score); idx_owner_scores (page_owner_id,total_score); idx_tier_lookup (reputation_tier,total_score); idx_confidence (confidence_score); idx_recalculate (recalculate_required,last_calculated_at); idx_recalc_failures (recalc_failures,recalculate_required); idx_elite_sweep (elite_eligible_at,total_score)

#### wp_bcc_trust_score_events
Append-only audit of score/tier transitions per page.
- id · bigint unsigned · NO · PK auto
- page_id · bigint unsigned · NO · K
- event_type · varchar(50) · NO · K
- score_before / score_after / delta · decimal(5,2) · YES
- tier_before / tier_after · varchar(20) · YES
- reason · varchar(255) · YES
- actor_user_id · bigint unsigned · YES
- meta · json · YES
- created_at · datetime · YES · K
- Indexes: PRIMARY (id) [uq]; idx_page_created (page_id,created_at); idx_page_id (page_id); idx_event_type (event_type); idx_created_at (created_at)

#### wp_bcc_trust_page_scores_velocity
Daily score-delta per page (velocity tracking).
- page_id · bigint unsigned · NO · PK
- track_date · date · NO · PK
- score_delta · decimal(8,4) · NO
- Indexes: PRIMARY (page_id,track_date) [uq]; idx_date (track_date)

#### wp_bcc_trust_login_days
Explicit-login day buckets (Rank redesign Phase 1). Written only by
RankLoginListener on deliberate-auth events; refresh/re-mint paths never
reach it. Feeds time credit, the inactivity clock, and DormancyDetector.
- user_id · bigint unsigned · NO · PK
- day · date · NO · PK
- source · varchar(20) · NO
- created_at · datetime · NO
- Indexes: PRIMARY (user_id,day) [uq]; idx_day (day)

#### wp_bcc_trust_tier_days
Daily trust-tier ordinal per user (Rank redesign Phase 1). Written by
TierSnapshotService (daily sweep + lazy today-row fallback), INSERT
IGNORE; a missing row is a non-qualifying day (fail-safe strict).
- user_id · bigint unsigned · NO · PK
- day · date · NO · PK
- tier_ord · tinyint unsigned · NO
- Indexes: PRIMARY (user_id,day) [uq]; idx_day (day)

#### wp_bcc_trust_rank_events
Append-only Rank evidence ledger (Rank redesign Phase 4, shadow).
One row per (event, category); INSERT IGNORE idempotency via the
unique key; reversal flips status (rows never mutate otherwise);
NEVER pruned — Rank stays reproducible from this ledger (§24.1).
- id · bigint unsigned · NO · PK auto
- event_uid · varchar(120) · NO · UQ(+category)
- subject_user_id · bigint unsigned · NO · K
- source_type · varchar(30) · NO · K
- source_id · bigint unsigned · NO
- category · varchar(20) · NO
- relationship_user_id · bigint unsigned · NO
- raw_value · decimal(8,4) · NO
- capped_value · decimal(8,4) · NO
- status · varchar(12) · NO
- created_at · datetime · NO
- effective_at · datetime · NO
- reversed_at · datetime · YES
- reversal_reason · varchar(120) · YES
- Indexes: PRIMARY (id) [uq]; uq_event_category (event_uid,category) [uq]; idx_subject_status (subject_user_id,status,category); idx_source (source_type,source_id)

#### wp_bcc_trust_cluster_findings
Formal non-independence determinations (Rank redesign Phase 4, R3).
Representative-member semantics: one counted voice per confirmed
cluster. Distinct from the expiring signal stores (patterns,
fraud_analysis) — determinations are decided, auditable, reversible.
- id · bigint unsigned · NO · PK auto
- level · varchar(12) · NO · K
- member_user_ids · text · NO (JSON list)
- representative_user_id · bigint unsigned · NO
- selection_method · varchar(30) · NO
- evidence_refs · text · YES (JSON)
- confidence · decimal(4,3) · NO
- decided_by · bigint unsigned · NO
- decided_at · datetime · NO
- effective_at · datetime · NO
- reversed_at · datetime · YES
- reversal_reason · varchar(160) · YES
- Indexes: PRIMARY (id) [uq]; idx_active_level (reversed_at,level)

#### wp_bcc_trust_rank_state
Canonical Rank progression state (Rank redesign Phase 5, §24). One row
per RANKED member; a MISSING row is the New Member account state
(fail-safe: no row ⇒ no rank ⇒ no reputation-bearing capability).
Column is `rank_slug`, not `rank` — RANK is a MySQL 8 reserved word.
`apprentice_awarded_at` is the §16.3 maturity epoch (vesting runs from
it and survives promotion). Scores are a materialization of
RankScoreCalculator over the append-only rank_events ledger — the
ledger is authoritative; this row is reproducible from it and is
rewritten by the promotion engine, never hand-edited.
`recovery_status='grace'` + `recovery_deadline` carry the §14.1 90-day
evidence-loss grace.
- user_id · bigint unsigned · NO · PK
- rank_slug · varchar(12) · NO · K
- apprentice_awarded_at · datetime · NO
- journeyman_awarded_at · datetime · YES
- veteran_awarded_at · datetime · YES
- score · decimal(7,4) · NO
- cat_contribution · decimal(7,4) · NO
- cat_helping · decimal(7,4) · NO
- cat_recognition · decimal(7,4) · NO
- cat_outcomes · decimal(7,4) · NO
- cat_time · decimal(7,4) · NO
- recovery_status · varchar(12) · NO
- recovery_deadline · datetime · YES
- updated_at · datetime · NO
- Indexes: PRIMARY (user_id) [uq]; idx_rank (rank_slug)

#### wp_bcc_trust_rank_pending
24-hour Apprentice confirmation clock (Rank redesign Phase 5, R1 — NO
HELD state). One row per New Member whose first qualifying contribution
started the §5.2 confirmation. The 5-minute sweep
(`bcc_rank_confirmation_sweep`) awards Apprentice at `due_at` iff the
six R1 conditions hold; pending reports and report-volume auto-hide
never pause, reset, or extend the clock. States: pending → confirmed |
voided, and voided → pending when a NEW qualifying contribution re-arms the
clock (`RankPendingRepository::restartIfVoided`, F-71). A void for a content
reason (`content_removed`, `content_unpublished`, `report_upheld`) re-arms only
7 days after the void (`resolved_at`); `suspended` re-arms immediately. No
column change. `content_act_id` sits alongside the wp_posts id because content
reports key feed items by activity id (the R1 report-resolution check
needs it).
- user_id · bigint unsigned · NO · PK
- source_type · varchar(30) · NO
- source_id · bigint unsigned · NO
- content_act_id · bigint unsigned · NO
- due_at · datetime · NO · K
- status · varchar(12) · NO · K
- voided_reason · varchar(120) · YES
- created_at · datetime · NO
- resolved_at · datetime · YES
- Indexes: PRIMARY (user_id) [uq]; idx_due (status,due_at)

#### wp_bcc_trust_community_ownership_log
Append-only custody ledger for User-kind (member-created) communities
(Rank redesign Phase 7, §21.2). One row per custody event: `create`
(the user created a community), `receive` (ownership transferred TO
the user), `transfer_out` (the user transferred ownership away) —
`counterparty_user_id` records the other side of a transfer (NULL for
`create`). Every event (re)arms the actor's 30-day GLOBAL custody
cooldown, which the CapabilityResolver reads **live** as
`MAX(created_at)` per user
(`CommunityOwnershipLogRepository::lastCustodyEventAtOrFail`) — nothing is
materialized, and rows are NEVER updated or deleted. Currently-owned
group counts (the per-rank caps 2/5/10) are read **live from the
PeepSo owner rows** (`PeepSoGroupRepository::countOwnedUserGroups`),
never derived from this log. `created_at` is UTC computed in PHP
(`gmdate`), never MySQL `NOW()` (session tz is not UTC on this host).
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- group_id · bigint unsigned · NO · K
- event · varchar(16) · NO
- counterparty_user_id · bigint unsigned · YES
- created_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; idx_user_created (user_id,created_at); idx_group (group_id)

#### wp_bcc_validator_step_ups
Short-lived, single-use re-confirmations a staff member completes before a
validator relationship change (link, revoke or cancel an owner; add or
remove a team member). Each row is bound to (user_id, action, page_id,
target_user_id, role); the consume matches EVERY binding column, inside the
change's transaction, only while unused, unexpired and under the attempt
cap, and, for a step-up that carries a code, only once the right code was
recorded (code_verified_at). The emailed code is stored only as HMAC-SHA256
under an HKDF-derived key, bound to the id (NULL for password-only actions);
attempts are counted atomically BEFORE a code is compared. A resend clears
the code verification and never extends a step-up past created_at + 30
minutes. Times are UTC computed in PHP. A daily cron
(`bcc_validator_step_up_purge`) purges expired rows in bounded batches.
- id · char(32) · NO · PK — an opaque 128-bit token (the client's step_up_id)
- user_id · bigint unsigned · NO · K
- action · varchar(32) · NO
- page_id · bigint unsigned · NO · default 0
- target_user_id · bigint unsigned · NO · default 0
- role · varchar(20) · NO · default ''
- code_hash · char(64) · YES
- credential_verified · tinyint(1) · NO · default 0
- attempts · tinyint unsigned · NO · default 0
- created_at · datetime · NO
- expires_at · datetime · NO · K
- resend_after · datetime · YES
- used_at · datetime · YES
- code_verified_at · datetime · YES — set only when the right code was entered
- Indexes: PRIMARY (id) [uq]; idx_user_created (user_id,created_at); idx_expires (expires_at)

#### wp_bcc_trust_findings
Formal misconduct findings against a member (Rank redesign Phase 8,
§15). One row per finding. §15.1: raw reports / downvotes /
accusations NEVER create rows — issuance is an explicit admin decision
(wp-admin Rank Findings is the only writer). `source` records
provenance: `admin` (direct), `dispute` (an admin read a closed
dispute and issued manually — §18.4 forbids automation from dispute
outcomes), or `fraud_detection` (reserved enum value; NO writer
exists). `score_penalty` / `ceiling_rank_slug` / expiries are
**SNAPSHOT from the §15.3 config at issuance** — config edits never
rewrite history; the promotion engine reads them as calculation-time
inputs (capped active penalties fold into the score; the lowest
active ceiling caps the rung). `status` is `active`/`reversed`
(reversal is an atomic status='active'-guarded claim — two admins
cannot both reverse). `appeal_status` is the once-only member appeal
machine: `''` → `requested` (single guarded UPDATE — the
`POST /me/findings/:id/appeal` gate) → `upheld`/`reduced`/`reversed`/
`remanded` written by admin reconsideration (which may consume the
slot without a member appeal). `restriction_note` is free text
recording suspension/restriction context; enforcement stays in the
Permissions machinery (§15.2). Decision history is append-only in
`wp_bcc_trust_finding_decisions`. BOUNDARY: distinct from
`wp_bcc_trust_cluster_findings` (Phase 4 non-independence
determinations) — different domain, different lifecycle; do not merge.
- id · bigint unsigned · NO · PK auto
- subject_user_id · bigint unsigned · NO · K
- finding_type · varchar(40) · NO
- severity · varchar(12) · NO (minor|moderate|serious|severe)
- evidence_refs · text · YES
- source · varchar(20) · NO (admin|dispute|fraud_detection)
- issued_by · bigint unsigned · NO
- created_at · datetime · NO
- effective_at · datetime · NO
- score_penalty · decimal(6,2) · NO
- ceiling_rank_slug · varchar(20) · YES
- ceiling_expires_at · datetime · YES
- penalty_expires_at · datetime · NO
- restriction_note · text · YES
- status · varchar(12) · NO (default 'active'; active|reversed)
- appeal_status · varchar(12) · NO (default ''; ''|requested|upheld|reduced|reversed|remanded)
- reversed_at · datetime · YES
- reversal_reason · varchar(160) · YES
- Indexes: PRIMARY (id) [uq]; idx_subject_status (subject_user_id,status); idx_appeal (appeal_status)

#### wp_bcc_trust_finding_decisions
APPEND-ONLY decision history for misconduct findings (Rank redesign
Phase 8, §15.5). One row per decision on a finding: `issued` at
creation — **carrying the original penalty snapshot in
`penalty_after`, which survives forever whatever later reductions
do** — then any number of reconsiderations
(`upheld`|`reduced`|`reversed`|`remanded`). §15.5: appeal decisions
never edit the original silently — a reduction updates the finding's
CURRENT `score_penalty` column, but the issued row here preserves the
original. The owning repository (`FindingDecisionsRepository`)
exposes **append + bounded read ONLY — no update, no delete** —
append-only by construction, like the rank_events ledger.
- id · bigint unsigned · NO · PK auto
- finding_id · bigint unsigned · NO · K
- decision · varchar(12) · NO (issued|upheld|reduced|reversed|remanded)
- decided_by · bigint unsigned · NO
- reason · text · NO
- penalty_after · decimal(6,2) · YES
- created_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; idx_finding (finding_id)

#### wp_bcc_trust_endorsements — RETIRED (2026-07-02)
Folded into `wp_bcc_trust_attestations` (kind=`vouch`); dropped by
`includes/database/drop-endorsements-table.php`. Column detail removed.

#### wp_bcc_trust_attestations
§J attestation layer (Vouch / Back); generalized successor to endorsements.
- id · bigint unsigned · NO · PK auto
- attestor_user_id · bigint unsigned · NO · K
- target_kind · varchar(20) · NO · K
- target_id · bigint unsigned · NO
- kind · varchar(20) · NO
- weight_at_time · decimal(8,4) · NO
- context_note · text · YES
- attestation_order_in_target · int unsigned · NO
- created_at · datetime · NO · K
- reaffirmed_at / revoked_at · datetime · YES
- Indexes: PRIMARY (id) [uq]; uq_active_attestation (attestor_user_id,target_kind,target_id,kind,revoked_at) [uq]; idx_attestor_active (attestor_user_id,kind,revoked_at,created_at); idx_attestor_target (attestor_user_id,target_kind,target_id); idx_target_active (target_kind,target_id,kind,revoked_at,created_at); idx_created (created_at)

#### wp_bcc_trust_activity / wp_bcc_trust_activity_archive
Recent trust-action log (rate-limit + fraud signal); archive holds aged-out rows. Identical column shape. Rows move to the archive after 90 days. After 12 months they are deleted from both tables, except records of staff actions, page owners, votes and disputes, which stay with `ip_address` NULL (`bcc_trust_daily_cleanup`; list: `AuditLogRepository::KEPT_ACTIONS`).
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- action · varchar(50) · NO · K
- target_type · varchar(50) · NO · K
- target_id · bigint unsigned · NO
- ip_address · varbinary(16) · YES · K
- created_at · datetime · NO · K
- meta · longtext · YES — redacted JSON context, or NULL when the caller passed none (added 2026-09-01). Written only through `AuditMeta::encode()`; NULL and `'[]'` are deliberately not interchangeable. **Added to BOTH tables by an explicit ALTER** — the archive is created `LIKE` the live table, so it does not inherit later columns, and `archiveBatch()`'s explicit column list would otherwise drop meta at the 90-day boundary.
- Indexes (activity): PRIMARY (id) [uq]; idx_user (user_id); idx_action (action); idx_action_created (action,created_at); idx_user_action_date (user_id,action,created_at); idx_target (target_type,target_id); idx_ip_lookup (ip_address,created_at); idx_created (created_at). Dup `idx_ip_created` dropped by drop-legacy-indexes v2 (2026-07-23).
- Indexes (archive): PRIMARY (id); idx_user; idx_action; idx_target; idx_ip_lookup (ip_address,created_at); idx_created (created_at); idx_archive_created (created_at).

#### wp_bcc_trust_flags — RETIRED (2026-07-08)
Write-dead vote-flag table; disputes now live in `wp_bcc_disputes` (Domain/Disputes).
Dropped by `includes/database/drop-trust-flags-table.php`. Column detail removed.

#### wp_bcc_trust_page_flags
Public page flags (signal only, no score impact).
- id · bigint unsigned · NO · PK auto
- page_id · bigint unsigned · NO · K
- user_id · bigint unsigned · NO · K
- reason · varchar(255) · YES
- created_at · datetime · YES · K
- Indexes: PRIMARY (id) [uq]; uq_page_user (page_id,user_id) [uq]; idx_page_id; idx_user_id; idx_created_at

#### wp_bcc_trust_edges
Directed trust graph edges (PageRank inputs).
- id · bigint unsigned · NO · PK auto
- source_user_id · bigint unsigned · NO · K
- target_user_id · bigint unsigned · NO · K
- weight · decimal(10,4) · NO
- vote_count · int unsigned · NO
- edge_type · varchar(20) · NO · K
- created_at · datetime · NO
- updated_at · datetime · NO
- last_updated · datetime · YES
- Indexes: PRIMARY (id) [uq]; uniq_edge (source_user_id,target_user_id,edge_type) [uq]; idx_source (source_user_id); idx_target (target_user_id); idx_target_source (target_user_id,source_user_id); idx_type_weight (edge_type,weight); idx_pagerank (edge_type,source_user_id,target_user_id,weight)

#### wp_bcc_trust_patterns
Detected behavioral patterns per user (fraud).
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- pattern_type · varchar(50) · NO · K
- pattern_data · text · NO
- confidence · decimal(3,2) · YES
- detected_at · datetime · NO · K
- expires_at · datetime · YES · K
- Indexes: PRIMARY (id) [uq]; idx_user (user_id); idx_user_type (user_id,pattern_type); idx_type (pattern_type); idx_detected (detected_at); idx_expires (expires_at)

#### wp_bcc_trust_device_fingerprints
Device fingerprints + automation scoring per user.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- fingerprint · varchar(64) · NO · K
- automation_score · tinyint unsigned · YES · K
- automation_signals · text · YES
- first_seen / last_seen · datetime · NO
- ip_address · varbinary(16) · YES · K
- user_agent · text · YES
- risk_level · varchar(20) · YES
- screen_resolution · varchar(20) · YES
- Indexes: PRIMARY (id) [uq]; idx_fingerprint (fingerprint); idx_user (user_id); idx_user_fingerprint (user_id,fingerprint); idx_user_fingerprint_lastseen (user_id,fingerprint,last_seen); idx_ip_fingerprint (ip_address,fingerprint); idx_automation (automation_score); idx_automation_risk (automation_score,risk_level)

#### wp_bcc_trust_fraud_analysis
Cached fraud-score analysis per user (TTL via expires_at).
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- fraud_score · tinyint unsigned · NO · K
- risk_level · varchar(20) · NO · K
- confidence · decimal(3,2) · NO
- triggers · text · NO
- details · text · YES
- analyzed_at · datetime · NO
- expires_at · datetime · YES · K
- Indexes: PRIMARY (id) [uq]; idx_user (user_id); idx_user_recent (user_id,analyzed_at); idx_score (fraud_score); idx_risk (risk_level); idx_expires (expires_at)

#### wp_bcc_trust_suspensions
User suspension ledger.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- suspended_by · bigint unsigned · NO
- reason · varchar(100) · NO
- fraud_score_at_time · tinyint unsigned · YES
- notes · text · YES
- suspended_at · datetime · NO · K
- expires_at · datetime · YES · K
- unsuspended_at · datetime · YES · K
- unsuspended_by · bigint unsigned · YES
- Indexes: PRIMARY (id) [uq]; idx_user (user_id); idx_active (unsuspended_at,expires_at); idx_status (suspended_at,unsuspended_at); idx_expires (expires_at)

#### wp_bcc_trust_user_info
Denormalized per-user trust/fraud summary (source of truth; ~40 cols). Key columns:
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · UQ
- user_login · varchar(60) / user_email · varchar(100) / display_name · varchar(250)
- registered · datetime · YES; usr_last_activity · datetime · YES · K
- usr_views / usr_likes · int · YES; usr_role · varchar(50) · YES
- fraud_score · int · YES · K; trust_rank · float · YES · K; risk_level · varchar(20) · YES · K
- is_suspended · tinyint(1) · YES · K; is_verified · tinyint(1) · YES · K
- votes_cast / endorsements_given / automation_score / behavior_score(K) · int · YES
- device_fraud_probability · float · YES; signals_updated_at · datetime · YES
- pages_owned / groups_owned / posts_created / comments_made · int · YES
- last_login · datetime · YES; last_ip_address · varchar(45) · YES; device_fingerprint · varchar(255) · YES
- created_at · datetime · YES; updated_at · datetime · YES · K
- peak_fraud_score · int · YES; fraud_triggers · text · YES; page_ids_owned · text · YES
- risk_label · varchar(20) · NO; risk_color · varchar(10) · NO; reputation_tier · varchar(20) · NO · K
- Indexes: PRIMARY (id) [uq]; user_id [uq]; idx_fraud_risk (fraud_score,risk_level); risk_level; idx_reputation_tier; idx_suspended; idx_verification (is_verified,fraud_score); idx_trust_rank; idx_behavior_score; usr_last_activity; idx_updated_at. The single-col `fraud_score` index (covered by idx_fraud_risk's left prefix) was dropped by drop-legacy-indexes v2 (2026-07-23).

#### wp_bcc_trust_user_verifications
Per-user external verifications (GitHub/X/domain/wallet).
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- type · varchar(50) · NO · K
- provider_id / provider_username / provider_avatar · varchar(255) · YES
- meta · text · YES; access_token · text · YES
- refresh_token · text · YES — OAuth refresh token, stored ENCRYPTED like `access_token` (`XRepository` writes both through `encryptToken()`); NULL when the provider issued none
- token_expires_at · datetime · YES — UTC (`gmdate`) expiry of `access_token`, from the provider's `expires_in`; NULL when not supplied
- trust_boost · float · YES · K; fraud_reduction · int · YES
- status · varchar(20) · NO · K
- verified_at · datetime · YES · K; last_synced · datetime · YES
- created_at / updated_at · datetime · YES
- Indexes: PRIMARY (id) [uq]; unique_provider (type,provider_id) [uq]; unique_user_type (user_id,type) [uq]; idx_user (user_id); idx_user_status (user_id,status); idx_status; idx_type; idx_trust_boost; idx_verified

#### wp_bcc_trust_quest_log
Onboarding quest completions per user.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- quest_slug · varchar(50) · NO
- completed_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uq_user_quest (user_id,quest_slug) [uq]; idx_user (user_id)

#### wp_bcc_trust_helpful_marks
The §9.2 deliberate "Mark helpful" store (`schema-helpful-marks.php`). One row per (act_id, user_id). The row's existence IS the mark: there is no counter, and un-marking hard-deletes the row. This is NOT a cosmetic reaction. A credible marker's mark credits the content author's Rank `helping` evidence, which is why it is kept apart from `wp_bcc_trust_stokes` and PeepSo's reactions.
- id · bigint unsigned · NO · PK auto — the STABLE source id the Rank evidence ledger keys on (`helpful_mark:{id}:{author}`), so un-marking reverses exactly the evidence the mark minted
- act_id · bigint unsigned · NO · K (peepso_activities.act_id)
- user_id · bigint unsigned · NO — the marker
- created_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uq_act_user (act_id,user_id) [uq]; idx_act_id (act_id)

#### wp_bcc_trust_stokes
One row per (act_id, user_id) stoke (`schema-stokes.php`, `TableRegistry::stokes`). The row's existence is the stoke. It feeds feed `heat_stage` and the public `stoke_count`, is cosmetic for trust, and is never written to a score.
- id · bigint unsigned · NO · PK auto
- act_id · bigint unsigned · NO · K (peepso_activities.act_id)
- user_id · bigint unsigned · NO
- stoke_count · tinyint unsigned · NO — vestigial, always 1. `StokeRepository` inserts it once via `INSERT IGNORE` and never increments it. Presence and `COUNT(*)` are the signal
- last_stoked_at · datetime · YES · K
- created_at · datetime · YES
- Indexes: PRIMARY (id) [uq]; uq_act_user (act_id,user_id) [uq]; idx_act_id (act_id); idx_last_stoked_at (last_stoked_at)

#### wp_bcc_attestor_reliability_cache
§J.3.2 per-attestor memoization of `AttestationOutcomeClassifier::classifyForAttestor` (`schema-attestor-reliability-cache.php`, `TableRegistry::attestorReliabilityCache`). This is a RECOMPUTE CACHE, not a source of truth. The daily `bcc_attestor_reliability_sweep` cron owns every write. Readers (`/me/reliability`, `ReliabilityStandingComputer`) fall back to a live compute on a miss and never write.
- user_id · bigint unsigned · NO · PK — the attestor
- operator_reliability / consensus_reliability / early_read_accuracy · decimal(4,3) · NO — the two §J.3.2.1 sub-tracks (`consensus_reliability`, `early_read_accuracy`) stay at their defaults until Slice 4 populates them
- reliability_standing · varchar(20) · NO — default `newly_active`
- attestation_count · int unsigned · NO
- trend · varchar(10) · NO — default `steady`
- reliability_baseline · decimal(4,3) · NO; baseline_at · datetime · YES
- targets_disputed_and_upheld / targets_disputed_and_dismissed / targets_received_further_attestations / targets_clean_and_active · int unsigned · NO — the classifier's track-record breakdown, populated by the sweep so that a cache hit and a miss serve the same `track_record`
- computed_at · datetime · NO · K
- Indexes: PRIMARY (user_id) [uq]; idx_computed (computed_at)

#### wp_bcc_post_shortcodes
Sidecar mapping `peepso_activities.act_id` → the 8-letter public shortcode used in post
permalinks (`/u/{handle}/post/{code}`). Codes mint lazily on first feed emission
(`PostShortcodeRepository::ensureForActIds`); append-only, one code per activity forever.
Sidecar (not a column) because PeepSo owns `peepso_activities`.
- act_id · bigint(20) unsigned · NO · PK (peepso_activities.act_id)
- short_id · char(8) · NO · UQ (letters-only — disjoint from the numeric /feed/{id} route)
- created_at · datetime · NO (UTC via gmdate(); never a DB default — clock-split norm)
- Indexes: PRIMARY (act_id) [uq]; short_id (short_id) [uq]

#### wp_bcc_trust_post_reach_daily
F-324 post analytics, REACH half. One row per (post, UTC day, distribution source)
holding three additive counters, written on the request path via a single
`INSERT … ON DUPLICATE KEY UPDATE col = col + 1`. Day-keyed on purpose: a
lifetime-per-post row would serialise every view of a popular post behind one row
lock. `source` is part of the PRIMARY KEY because one post legitimately accrues views
from several surfaces the same day. Natural composite PK rather than the surrogate
id + unique key used by `wp_bcc_search_terms`, because these key columns are narrow
(8+3+20 bytes) so the extra secondary index would buy nothing.
Source values: feed | hot | tag | profile | group | direct — there is deliberately NO
'cold-start' value (`FeedColdStartService` forbids per-block performance comparison;
cold-start views record as 'feed'). Writes fail open — analytics must never break a
feed render. Reads fail closed, so a broken query never reports as zero views.
`unique_viewers` is a DAILY figure (see the dedupe table); summing days overcounts a
returning reader, so any lifetime engagement rate derived from it is a conservative
LOWER bound and must be labelled "per daily unique viewer".
Retention: NONE — daily rows are kept indefinitely, with no collapse and no prune.
An earlier draft planned a 90-day window collapsed into a lifetime totals row; the
rows are too small to earn it (~70 bytes each, and a row exists only for a (day,
source) pair that actually delivered a view — on the order of ~11 MB/year at a modest
modelled posting rate). Not collapsing is also safer: a collapse would have to be
archive-then-delete in one guarded method, so that a purge can never run ahead of
the archive, and keeping the rows means that class of defect cannot arise here.
Growth is watched via `RetentionHealthRepository`. The 36-hour age purge on the dedupe table is unaffected and
stays mandatory — that retention is a privacy promise, this one was housekeeping.
- post_id · bigint unsigned · NO · PK (peepso_activities.act_id)
- day · date · NO · PK (UTC, gmdate('Y-m-d'))
- source · varchar(20) · NO · PK
- views · int unsigned · NO · default 0
- unique_viewers · int unsigned · NO · default 0
- profile_visits · int unsigned · NO · default 0
- created_at · datetime · NO
- Indexes: PRIMARY (post_id,day,source) [uq]; idx_day (day)

#### wp_bcc_trust_post_view_dedupe
F-324 post analytics. Short-retention guard so one reader is counted once per post per
UTC day, which is what makes `post_reach_daily.unique_viewers` meaningful. The ONLY
table in this feature holding anything viewer-derived, and what it holds is a keyed
one-way hash: `HMAC-SHA256(key = BCC_ENCRYPTION_KEY, msg = 'viewer:' || day || subject)`
truncated to
16 bytes, where subject is the viewer's user id when signed in, or the /24-or-/48 subnet
plus user-agent when signed out (signed-out views count; bots never fire the beacon).
Mixing the DAY into the message is what bounds linkability — the same reader hashes
differently tomorrow, so rows cannot be correlated across days and no durable pseudonym
exists anywhere. That is also exactly why `unique_viewers` can only ever be a per-day
figure. Mints nothing if the HMAC key is absent (fail closed, per AuthSupport): an
unkeyed digest of a low-entropy subject is a confirmation oracle.
⚠ Retention IS the erasure story. Rows delete within 48 hours and there is deliberately
NO on-request delete path — `viewer_hash` is not reversible to a user id, so a per-user
erasure request could not target this table. Belt and suspenders per
`HeliusSeenSignaturesRepository`: an age TTL AND a row cap, with the overgrown alarm via
RetentionHealthRepository, because here a silently-unkept 48-hour promise IS a broken
privacy guarantee.
- post_id · bigint unsigned · NO · PK (peepso_activities.act_id)
- day · date · NO · PK (UTC, gmdate('Y-m-d'))
- viewer_hash · binary(16) · NO · PK (keyed HMAC, per-day salt — never an identity)
- seen_at · datetime · NO
- Indexes: PRIMARY (post_id,day,viewer_hash) [uq]; idx_seen_at (seen_at)

#### wp_bcc_gone_handles
The handles of deleted accounts. A handle on this list is reported taken to
everyone, for good (`HandleService::isAvailable()`). One row per handle and
nothing else: `fingerprint` is SHA-256 (hex) of `bcc-gone-handle:v1:` plus the
handle in lower case. No handle, no user id, no date. The fingerprint has no
key: somebody who can read this table can test whether a given handle belonged
to a deleted account; nothing else is stored. `GoneHandles::remember()`
writes at the start of an account's deletion: the current handle, every retired
one, and the one in the login `u_<handle>`. Not written: `member-<id>`, and the
handle of an account that never finished signing up. Rows are only added.
A list that can't be read answers "taken". A request that arrives before the
table exists creates it once.
- fingerprint · char(64) · NO · PK
- Indexes: PRIMARY (fingerprint) [uq]

#### wp_bcc_no_more_messages
The page `/no-more-messages` (contract §4.38): one row per code whose button
was pressed. A code and the time, and nothing else: no address, no IP address,
no browser. `NoMoreMessagesService::save()` adds a row; a second press keeps
the first one. Rows are only added, about `MOST_CODES` (100,000) at most. `id` gives
the owner's list a fixed order to page through.
- id · bigint(20) unsigned · NO · PK auto_increment
- code · char(12) · NO · UNI
- created_at · datetime · NO (UTC)
- Indexes: PRIMARY (id) [uq]; code (code) [uq]

#### wp_bcc_feedback
What signed-in members tell the team from the feedback form, one row per message.
`FeedbackRepository` is the only reader and writer. `kind`, `page_kind`, `device`,
`browser` and `theme` are short words from lists in the code, so a new word needs no
table change. `page_path` holds an address only for public pages that belong to no
person; elsewhere it is NULL and `page_kind` says what kind of page it was. NULL in a
context column means "unknown". No IP address, location, wallet, email address or full
browser string. `client_key` is a random id the form makes once per message, so the
same message sent twice stays one row.
Rows go with the member's account (`deleted_user`), or `FeedbackRepository::KEEP_MONTHS`
(12) after sending, done or not. The daily clean-up does the second, and also takes any
row whose member no longer has an account. Every time is UTC.
- id · bigint unsigned · NO · PK auto_increment
- user_id · bigint unsigned · NO · K
- client_key · char(36) · NO
- kind · varchar(20) · NO · K
- message · text · NO
- follow_up · text · YES
- may_message · tinyint(1) · NO (default 0)
- page_kind · varchar(40) · NO
- page_path · varchar(191) · YES
- device · varchar(20) · YES; browser · varchar(20) · YES; browser_version · smallint unsigned · YES
- window_width · smallint unsigned · YES; window_height · smallint unsigned · YES
- theme · varchar(10) · YES
- site_version · varchar(40) · YES
- runs_validator_page · tinyint(1) · YES (at the time of sending)
- sent_at · datetime · NO · K
- mailed_at · datetime · YES
- done_at · datetime · YES · K; done_by · bigint unsigned · YES
- Indexes: PRIMARY (id) [uq]; member_key (user_id,client_key) [uq]; idx_kind_done (kind,done_at); idx_done (done_at); idx_sent (sent_at)

#### wp_bcc_trust_digest_sends
F-618. One row per (member, weekly digest window) recording that the §I1 email digest
was actually mailed to that member for that window. The row IS the decision, not a note
about it: `DigestSendLedgerRepository::claimOrUnknown()` does an INSERT IGNORE whose PK
collision is the "already sent" answer, in one round-trip with no read-then-write race.
Modelled on `PostReachRepository::claimDailyViewer()`.
⚠ WHY A LEDGER AND NOT A CURSOR. DigestService selects CONTENT by timestamp (the
trailing window of unread rows) and still does — a member who catches up between runs
correctly gets nothing. What a content cursor cannot answer is "was this member already
mailed for this window", and a send does not mark notifications read, so a repeated run
composed the same email again. This table answers only the second question.
⚠ THE SAFE DIRECTION IS THE OPPOSITE OF post_view_dedupe's. There, an undecidable
claim counts the view as non-unique (under-counting beats over-counting). Here an
undecidable claim means DO NOT SEND: a missed digest is one quiet week, a duplicate is a
second email in a real person's inbox. Do not copy a caller across.
⚠ EVERY DATETIME IS UTC, deliberately NOT the site-local `created_at` convention
(F-87 L3): `window_start` is an identity, not an observation, and must not shift under a
timezone change. `window_start` is the most recent occurrence of the admin-chosen weekday
+ hour at or before the run, derived from `DigestSettings::currentWindowStart()`. It
follows the weekly SEND cadence, never the 1-30 day CONTENT lookback.
One digest per member per week however it was sent — a manual "Run now" counts as that
week's for the members it reached (owner decision, 2026-12-02). TWO GUARDS, because this
key is only one of them: `window_start` holds the rule only when the manual run comes
AFTER the slot, since a manual run BEFORE it records the previous slot's key and the
scheduled run then opens a new one (a Sun 18:00 "Run now" and the Mon 09:00 cron are
different buckets, so the PK cannot see the duplicate). The run therefore also skips any
member whose `sent_at` is inside `DigestSendLedgerRepository::MIN_RESEND_INTERVAL_SECONDS`
(6 days — not 7, so a cron that fires early or across DST is not blocked for the week),
which holds in both orders. The PK stays the backstop for the same-bucket case, for two
overlapping runs, and for a run resumed after a crash — the only case it alone covers.
Retention per the post_view_dedupe contract: an age TTL (two windows) AND a row cap,
swept in bounded batches by `bcc_trust_daily_cleanup`, registered in
RetentionHealthRepository so a stalled prune has something watching it. The cap stays
BELOW `RetentionHealthSnapshot::DEFAULT_ALARM_THRESHOLD` — a cap above the shared
watermark makes a healthy table read as permanently overgrown (PostReachRepository
shipped exactly that bug once). Unlike post_view_dedupe this table holds a real user_id:
it records a mail the site sent, there is nothing to pseudonymise, and the row goes with
the member on account erasure: the table is in the purge map
`UserLifecycleService::onUserDeleted()` hands to `PageReadModelRepository::deleteUserData()`,
so erasure removes it at once instead of waiting up to two windows for the TTL.
- user_id · bigint unsigned · NO · PK (wp_users.ID)
- window_start · datetime · NO · PK (UTC, the weekly slot — not the run time)
- sent_at · datetime · NO (UTC)
- Indexes: PRIMARY (user_id,window_start) [uq]; idx_window_start (window_start)

#### wp_bcc_search_terms (bcc-search)
Search-analytics aggregate: one row per (norm_term, vertical, day), UPSERT-collided on the
unique key by `SearchTermsRepository::record()`. Self-heal installed (option-guarded,
advisory-locked); rows past the 30-day retention window pruned daily (was 120 days
until F-53, 2026-11-11; the users vertical — names of people searched — is never
recorded)
(`bcc_search_terms_prune` cron). The only bcc-search-owned table.
- id · bigint unsigned · NO · PK auto
- norm_term · varchar(100) · NO
- vertical · varchar(16) · NO
- day · date · NO
- result_count · int · NO · default 0
- hits · int · NO · default 0
- updated_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uq_term_vertical_day (norm_term,vertical,day) [uq]; day_idx (day); vertical_day_hits (vertical,day,hits)

#### wp_bcc_user_ranks — RETIRED (2026-07-09)
Awarded ranks per user (e.g. Foreman role). **Retired with the never-built conferred-Foreman
role** (contract v1.36, Option B ranking slice): `UserRankRepository` + schema deleted, and
`includes/database/drop-user-ranks-table.php` drops the table on `init` (resurrection-guarded).
Ranks are a 1:1 relabel of the feature-access LEVEL — no table backs them. If this table
physically exists on a box, it is leftover data, not an active surface. Column shape below kept
for historical reference:
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- rank_key · varchar(32) · NO · K
- awarded_by · bigint unsigned · YES · K
- awarded_at · datetime · NO
- revoked_at · datetime · YES; revoke_reason · varchar(255) · YES
- Indexes: PRIMARY (id) [uq]; idx_user_active (user_id,revoked_at); idx_rank_key (rank_key); idx_awarded_by (awarded_by)

### Read-model / feed

#### wp_bcc_page_read_model
Denormalized page read model for discovery/search reads (updated via score/vote/endorse hooks).
- page_id · bigint unsigned · NO · PK
- owner_id · bigint unsigned · NO · K
- trust_score · decimal(5,2) · NO · K
- reputation_tier · varchar(20) · NO · K
- confidence_score · decimal(3,2) · NO · K
- vote_count / unique_voters · int unsigned · NO
- endorsement_count · int unsigned · NO · K
- follower_count · int unsigned · NO · K
- page_type · varchar(50) · NO · K
- is_verified · tinyint(1) · NO · K
- has_verified_claim · tinyint(1) · NO · K — 1 while the page's owner, and no other member, holds the verified owner claim on what the page stands for, tied by a wallet link or by the page's own validator id (`PageReadModelRepository::ownerAloneHoldsTheClaim`). Feeds the claim-verified term of the discovery ranking score (`ScoreReadService::computeRankingScore`, filter `bcc_rank_claim_verified_bonus`)
- positive_score / negative_score / onchain_bonus · decimal(5,2) · NO
- attestation_bonus · decimal(10,2) · NO — mirror of `wp_bcc_trust_page_scores.attestation_bonus`. The former `endorsement_bonus` was dropped by `includes/database/drop-endorsement-bonus.php`
- github_username · varchar(100) · YES; github_followers · int unsigned · NO
- x_username · varchar(100) · YES; x_followers · int unsigned · NO
- has_wallet · tinyint(1) · NO
- last_vote_at / last_endorsement_at · datetime · YES
- updated_at · datetime · NO — the row timestamp (`ON UPDATE CURRENT_TIMESTAMP`). There is no `last_updated` column on this table
- Indexes: PRIMARY (page_id) [uq]; idx_trust_sort (trust_score); idx_tier_trust (reputation_tier,trust_score); idx_type_trust (page_type,trust_score); idx_verified_trust (is_verified,trust_score); idx_claim_verified_trust (has_verified_claim,trust_score); idx_endorsement_sort (endorsement_count); idx_follower_sort (follower_count); idx_owner (owner_id); idx_confidence (confidence_score)

#### wp_bcc_rm_dirty_queue
Dirty-page queue driving read-model recompute.
- page_id · bigint unsigned · NO · PK
- created_at · datetime(6) · NO
- Indexes: PRIMARY (page_id) [uq]

#### wp_bcc_page_follows
Who watches which page: one row per member and page, whether or not the page has an owner. A claim leaves the rows; only the new owner's own row and those of members in a block with them go. Following a member is a PeepSo follow, not a row here.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- page_id · bigint unsigned · NO · K
- card_kind · varchar(32) · NO · K
- tier_at_watch · varchar(20) · YES
- created_at · datetime · NO · K
- Indexes: PRIMARY (id) [uq]; uq_user_page (user_id,page_id) [uq]; idx_user_id; idx_page_id; idx_card_kind; idx_created_at

#### wp_bcc_watch_meta
Per-follow watch bookkeeping.
- follow_id · bigint unsigned · NO · PK
- tier_at_watch · varchar(20) · YES · K
- batch_id · varchar(64) · YES · K
- visibility · varchar(20) · NO
- watched_at · datetime · NO · K
- Indexes: PRIMARY (follow_id) [uq]; idx_batch_id; idx_tier_at_watch; idx_watched_at

#### wp_bcc_watch_batches
Watch batch emission log.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- batch_id · varchar(64) · NO · UQ
- card_count / more_count · int unsigned · NO
- emitted_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uk_batch_id (batch_id) [uq]; idx_user_emitted (user_id,emitted_at)

#### wp_bcc_photo_alts
a11y alt-text sidecar, 1:1 with peepso_photos.pho_id.
- pho_id · bigint unsigned · NO · PK
- owner_id · bigint unsigned · NO · K
- alt_text · varchar(500) · NO
- updated_at · datetime · NO · K
- Indexes: PRIMARY (pho_id) [uq]; idx_owner_id; idx_updated_at

#### wp_bcc_blog_chain_tags
Many-to-many blog post ↔ chain tags.
- post_id · bigint unsigned · NO · PK
- chain_id · bigint unsigned · NO · PK
- created_at · datetime · NO
- Indexes: PRIMARY (post_id,chain_id) [uq]; idx_chain (chain_id)

### Moderation / reports

#### wp_bcc_content_reports
User content reports (moderation queue).
- id · bigint unsigned · NO · PK auto
- target_kind · varchar(20) · NO · K
- target_id · bigint unsigned · NO
- reporter_user_id · bigint unsigned · NO · K
- reason_code · varchar(40) · NO
- comment · text · YES
- status · tinyint · NO · K
- resolved_by · bigint unsigned · YES; resolved_at · datetime · YES
- created_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; unique_reporter_target (reporter_user_id,target_kind,target_id) [uq]; idx_target_status (target_kind,target_id,status); idx_status_created (status,created_at); idx_reporter (reporter_user_id,created_at)

#### wp_bcc_user_reports
Member-on-member reports.
- id · bigint unsigned · NO · PK auto
- reported_id · bigint unsigned · NO · K
- reporter_id · bigint unsigned · NO · K
- reason_key · varchar(100) · NO
- reason_detail · varchar(1000) · NO
- status · varchar(20) · NO · K
- created_at · datetime · NO
- reviewed_at / notified_at / admin_notified_at · datetime · YES
- Indexes: PRIMARY (id) [uq]; idx_reported; idx_reporter; idx_reporter_reported (reporter_id,reported_id); idx_status. The pre-M1 status-blind UNIQUEs `uq_reporter_reported` / `uq_reporter_reported_reason` were dropped by drop-legacy-indexes v2 (2026-07-23) — they blocked legitimate re-reports after resolution (createReport's dupe check is deliberately `status IN ('open','reviewing')`-filtered).

#### wp_bcc_hidden_activities
Moderator-hidden activity ids.
- act_id · bigint unsigned · NO · PK
- hidden_at · datetime · NO · K
- hidden_by_user_id · bigint unsigned · NO
- reason_code · varchar(40) · NO · K
- related_report_id · bigint unsigned · YES
- Indexes: PRIMARY (act_id) [uq]; idx_hidden_at; idx_reason (reason_code)

#### wp_bcc_target_divergence_state
§J.8 divergence-state notifier sidecar (prior-state memory + cooldown).
`current_state` holds one of the five states, or `mixed` for "no state": an
internal word that no response carries.
- id · bigint unsigned · NO · PK auto
- target_kind · varchar(20) · NO · K
- target_id · bigint unsigned · NO
- current_state · varchar(20) · NO · K
- computed_at · datetime · NO · K
- last_notified_at · datetime · YES · K
- Indexes: PRIMARY (id) [uq]; uq_target (target_kind,target_id) [uq]; idx_state; idx_computed_at; idx_last_notified_at

### Disputes

#### wp_bcc_disputes
Vote disputes (status, adjudication, reopen). Members vote in open community
polls since Rank Phase 6 (D-7); when the vote closes the dispute waits as
`awaiting_staff` until staff decide (`wp_bcc_dispute_decisions`). A dispute is
open while it is `reviewing` or `awaiting_staff`, and `active_vote_lock` is
its vote_id for exactly that long: one open dispute per downvote. The panel-era denormalised tally columns
(`panel_accepts` / `panel_rejects` / `panel_size`) were dropped by the
`cleanup_dispute_panel_v1` migration. For the reporter-result email,
`resolved_notified_at` is the claim marker (set before the send) and
`resolved_emailed_at` is the settled marker (set once the email is
delivered, or when there is nobody to send to); the stuck-claim reset
releases only claims that were never settled.
- id · bigint unsigned · NO · PK auto
- vote_id · bigint unsigned · NO · K
- page_id · bigint unsigned · NO · K
- reporter_id · bigint unsigned · NO · K
- voter_id · bigint unsigned · NO
- reason · varchar(1000) · NO
- evidence_url · varchar(2083) · YES
- status · varchar(20) · NO · K
- created_at · datetime · NO; resolved_at · datetime · YES
- adjudication_status · varchar(20) · NO · K
- reopen_count · tinyint unsigned · NO
- resolved_notified_at · datetime · YES
- resolved_emailed_at · datetime · YES
- active_vote_lock · bigint unsigned · YES · UQ (STORED GENERATED)
- resolution_enqueued_at · datetime · YES
- awaiting_staff_at · datetime · YES (since when the dispute waits for staff)
- review_deleted_at · datetime · YES (when the writer deleted the review while the dispute was open, UTC; their 30 days without a new review of this page or member count from here. Emptied when the writer's account is deleted)
- Indexes: PRIMARY (id) [uq]; uq_active_vote (active_vote_lock) [uq]; idx_vote; idx_page; idx_reporter; idx_reporter_created; idx_status; idx_status_created; idx_adjudication; idx_reconcile (status,adjudication_status,resolved_at)

#### wp_bcc_dispute_decisions
Who decided a dispute, when, how and why: both the permanent record and the
lock. The UNIQUE key makes the first decision final, and a dispute gets its
result only through this row. Written once; only `penalty_applied_at` and
`downvote_result` (`removed` / `kept` / `gone`) are filled later, when the
decision is carried out. `vote_active`, `vote_type` and `vote_text_hash`
describe the downvote as staff saw it. Deleted together with the page's
disputes.
- id · bigint unsigned · NO · PK auto
- dispute_id · bigint unsigned · NO · UQ
- decided_by · bigint unsigned · NO
- decided_at · datetime · NO
- decision · varchar(20) · NO (`accepted` / `rejected` / `timeout_no_quorum`)
- vote_outcome · varchar(20) · NO (`passed` / `failed` / `inconclusive` / `none`)
- counted_voters · int unsigned · NO
- weight_uphold · decimal(12,4) · NO; weight_reject · decimal(12,4) · NO
- quorum_met · tinyint unsigned · NO; apply_penalty · tinyint unsigned · NO
- reason · varchar(1000) · NO
- vote_active · tinyint unsigned · NO; vote_type · tinyint · NO
- vote_text_hash · char(64) · NO
- penalty_applied_at · datetime · YES
- downvote_result · varchar(10) · YES
- Indexes: PRIMARY (id) [uq]; uq_dispute (dispute_id) [uq]

#### wp_bcc_trust_polls
Generic meaningful-voting poll engine (Rank Phase 6, §16–§19) — one row
per poll over a SUBJECT (`poll_type` + `subject_type` + `subject_id`);
`dispute` is the first poll_type. Windows are precomputed UTC at open
(`binding_earliest_at` = day-7, `expires_at` = day-90) and NEVER reset;
the hourly `bcc_rank_poll_close_sweep` cron (`PollService::closeDuePolls`)
closes `passed`/`failed` on dual quorum + 60% majority past binding, or
`inconclusive` at expiry. C10: while a row is `open`, no read surface
exposes tallies — the closed tally is derived from the ballot closure
audit only after `closed_at` is set. One-OPEN-poll-per-subject is a
DATABASE constraint via the generated-column trick: STORED `open_lock`
(1 while status='open', NULL otherwise) inside UNIQUE
`uniq_open_subject` — MySQL UNIQUE ignores NULLs, so closed rows fall
out of the constraint. dbDelta can't express generated columns, so
`open_lock` + the unique index are added by an idempotent post-install
migration (`bcc_trust_migrate_polls_open_lock`), not the CREATE TABLE.
- id · bigint unsigned · NO · PK auto
- poll_type · varchar(20) · NO
- subject_type · varchar(20) · NO
- subject_id · bigint unsigned · NO
- status · varchar(12) · NO
- outcome · varchar(16) · YES
- opened_at · datetime · NO
- binding_earliest_at · datetime · NO
- expires_at · datetime · NO
- closed_at · datetime · YES
- open_lock · tinyint · YES · UQ (STORED GENERATED, post-install migration)
- Indexes: PRIMARY (id) [uq]; idx_status_expiry (status,expires_at); idx_subject (subject_type,subject_id); uniq_open_subject (poll_type,subject_type,subject_id,open_lock) [uq]

#### wp_bcc_trust_ballots
Per-voter ballots for the poll engine (Rank Phase 6). One row per CAST —
recasts/withdrawals never rewrite a row's substance; they close it
(`superseded`/`withdrawn`) and a recast inserts a fresh `active` row.
The §16.6 weight-input snapshot (`rank_slug` … `effective_weight`) is
captured at the ORIGINAL cast and copied verbatim onto every recast row
(snapshot model, no re-weighting). The cluster-audit columns
(`suspected_cluster_id` / `confirmed_cluster_id` / `counted_weight` /
`counted`) stay NULL until the `bcc_rank_poll_close_sweep` close
evaluates the poll — they record what actually counted after the §18/§19
cluster rules, and the C10-sealed closed tally is derived from them.
One-ACTIVE-ballot-per-voter-per-poll uses the same generated-column
uniqueness trick as the polls table (`active_lock` + UNIQUE
`uniq_active_ballot`, added by the idempotent post-install migration
`bcc_trust_migrate_ballots_active_lock`).
- id · bigint unsigned · NO · PK auto
- poll_id · bigint unsigned · NO · K
- voter_user_id · bigint unsigned · NO · K
- choice · varchar(16) · NO
- status · varchar(12) · NO
- recast_count · tinyint unsigned · NO
- rank_slug · varchar(20) · YES
- maturity · decimal(6,4) · NO
- rank_multiplier · decimal(6,4) · NO
- trust_multiplier · decimal(6,4) · NO
- trust_score · decimal(6,2) · NO
- fraud_discount · decimal(6,4) · NO
- effective_weight · decimal(8,4) · NO
- suspected_cluster_id · bigint unsigned · YES
- confirmed_cluster_id · bigint unsigned · YES
- counted_weight · decimal(8,4) · YES
- counted · tinyint(1) · YES
- cast_at · datetime · NO
- last_action_at · datetime · NO
- withdrawn_at · datetime · YES
- superseded_at · datetime · YES
- active_lock · tinyint · YES · UQ (STORED GENERATED, post-install migration)
- Indexes: PRIMARY (id) [uq]; idx_poll_status (poll_id,status); idx_voter (voter_user_id); uniq_active_ballot (poll_id,voter_user_id,active_lock) [uq]

(`wp_bcc_dispute_panel` and `wp_bcc_dispute_participations` — the §D5
panel + participation-credit tables — were dropped by the
`cleanup_dispute_panel_v1` / `cleanup_dispute_participations_v1`
migrations, Rank Phase 6 D-7.)

### Onchain

#### wp_bcc_chains
Supported chains registry (RPC/REST/explorer config).
- id · bigint unsigned · NO · PK auto
- slug · varchar(50) · NO · UQ
- name · varchar(100) · NO
- chain_type · varchar(20) · NO · K
- chain_id_hex · varchar(20) · YES
- rpc_url / rest_url / explorer_url / icon_url · varchar(500) · YES
- native_token · varchar(20) · YES; color · char(7) · YES
- is_testnet · tinyint(1) · NO
- is_active · tinyint(1) · NO · K
- description · text · YES — the "About this chain" copy, edited in the admin Chains ▸ Identity editor (`ChainRepository`). Fresh installs get it from the CREATE TABLE and existing databases from the guarded ALTER in `schema-chains.php`
- bcc_supports_nft_collections · tinyint(1) · NO — **BCC's PRODUCT decision**: "we support NFT collections on this chain." Never a claim about the blockchain; a chain can be perfectly CW-721 capable and still sit at 0 because BCC has not taken it on. Added 2026-08 with the per-chain NFT capability model. **DEFAULT 0 with no backfill**, so no chain gains NFT product support by installing or updating.
- manual_collection_discovery_enabled · tinyint(1) · NO — **PERMISSION** for an administrator to submit ONE contract address on ONE chain through manual intake. ⚠ **The name is historical and now misleading: despite the word "discovery" this column does NOT authorize, start, resume or unfreeze chain-wide discovery, and never re-arms the frozen scanner.** It is read through `NftChainCapability::manualDiscoveryState()` by exactly one consumer — `ManualCollectionIntakeService`, which refuses with `manual_discovery_disabled` when it is not `1` — and it gates the intake of a single submitted chain + contract. **No cron reads it**: every recurring discovery hook was retired in 2026-08 and cannot re-arm, so this column can only ever be consulted by a human-initiated action. It is deliberately NOT renamed in this documentation PR. **DEFAULT 0 with no backfill.** Kept separate from `bcc_supports_nft_collections` because the two answer to different people — fusing them would mean an operator granting permission implicitly asserted product support, and a product decision implicitly armed a button. ⚠ Several bcc-trust source comments still describe it as permission to start a chain-wide discovery (`NftCapabilityEditor`, `NftChainCapability`, `NftDiscoveryPage`); those are the origin of this wording and are not corrected by an umbrella docs change.
- created_at · datetime · NO
- decimals · tinyint unsigned · NO; bech32_prefix · varchar(20) · YES
- marketplace_template · text · YES
- Indexes: PRIMARY (id) [uq]; slug [uq]; chain_type; is_active
- *Column dropped:* `cosmwasm_nft_discovery_enabled` (the frozen CosmWasm scanner's per-chain opt-in) was dropped by `includes/database/drop-scanner-schema.php` (scanner retirement S9b) and is no longer in the CREATE TABLE.

> **Authored vs derived.** These two tinyint flags are the only AUTHORED part
> of the NFT capability model. Technical capability is never authored: it is
> DERIVED at read time (the code-owned driver registry, and per-driver
> provider readiness, which is deliberately NOT stored because a column would
> be stale the moment a key rotated). The MEASURED half, the scanner's
> `wp_bcc_chain_checkpoints.cw_discovery_state = 'unsupported'`, was dropped
> with the scanner schema in S9b.

#### wp_bcc_chain_nft_capabilities
Per-chain NFT driver overrides — one row per (chain, operation, driver).

**This table can only take capability away.** Rows exist solely to DISABLE or
REORDER a driver that the code-owned registry already offers for that chain and
operation. An absent row means "registry default applies", which is why the
table is empty on every install and everything still works. A row naming a
driver, operation or chain the build does not implement is inert: the read
intersects these rows against the code registry and discards the rest, so a row
written by a future admin screen, a manual `INSERT`, a botched migration or a
backup restored from a build with a different driver set cannot grant anything.

- id · bigint unsigned · NO · PK auto
- chain_id · bigint unsigned · NO — `wp_bcc_chains.id`; no FK declared, matching the rest of the Onchain tables
- operation · varchar(32) · NO — one of `enumeration`, `curated_feed`, `wallet_discovery`, `validation`, `metadata`, `ownership`
- driver_key · varchar(32) · NO — e.g. `cosmwasm_enumeration`, `cw721_lcd`, `alchemy_nft`, `alchemy_transfers`, `evm_rpc`, `das_rpc`, `das_helius`, `magiceden`, `talis_whitelist`, `stargaze_marketplace`. Solana DAS support uses two drivers because the paths call different endpoints: `das_rpc` (wallet discovery and ownership) uses the chain row's `rpc_url`; `das_helius` (metadata) uses the Helius constants. A row naming a driver this build does not implement—including the retired plain das key—is silently discarded by the narrow-only registry, so an override must use an implemented key exactly.
- enabled · tinyint(1) · NO — **DEFAULT 0.** Because an ABSENT row already means "registry default", a row that exists must default to the restrictive value; otherwise a blank row inserted by accident would silently re-enable something an operator had turned off
- priority · int · NO · DEFAULT 0 — ascending; overrides the registry's default ordering within one operation
- updated_at · datetime · NO · DEFAULT CURRENT_TIMESTAMP
- Indexes: PRIMARY (id) [uq]; uq_chain_op_driver (chain_id, operation, driver_key) [uq]; idx_chain_op (chain_id, operation)

`uq_chain_op_driver` is load-bearing and is verified through
`INFORMATION_SCHEMA` after `dbDelta` rather than trusted to it: without the
unique key the override set would admit duplicates and stop being
deterministic.

Reads are bounded at 200 rows per chain and request one row beyond that
ceiling: **201 returned rows make the result unavailable, while exactly 200
remains a complete, valid result.** The extra row is what distinguishes a set
that fits from one that was truncated — a truncated set would apply some of an
operator's restrictions while silently dropping others, so it is never applied
partially.

#### wp_bcc_chain_checkpoints
Per-chain indexer checkpoint + compute-unit budget. Shared "where is each
chain-walking worker up to" primitive, read by the EVM indexer, the circuit
breaker and the daily CU budget.
- chain_id · bigint unsigned · NO · PK
- last_processed_block / head_block · bigint unsigned · NO
- state · varchar(20) · NO
- cu_used_today · int unsigned · NO
- cu_budget_reset_at · date · NO
- last_run_at · datetime · YES; last_error · varchar(255) · YES
- block_progression_history · varchar(500) · YES
- Indexes: PRIMARY (chain_id) [uq]
- *Columns dropped:* the CosmWasm scanner had extended this table with seven `cw_*` columns (`cw_discovery_state`, `cw_code_cursor`, `cw_max_code_id`, `cw_backfill_completed_at`, `cw_last_discovery_at`, `cw_metadata_refreshed_at`, `cw_last_error`) and the `idx_cw_discovery` index. `includes/database/drop-scanner-schema.php` (scanner retirement S9b) dropped all of them, index first, and they are no longer in the CREATE TABLE.

#### wp_bcc_discovery_runs

Durable execution history for administrator-requested discovery scans (PR 7A).

**This is not a second checkpoint table.** `schema-chain-checkpoints.php` warns
that a second per-chain PROGRESS table "would be exactly the parallel
implementation §11 forbids", and that rule is respected here: a checkpoint
answers *where does the worker resume?* and is keyed by chain; a run answers
*what happened when an administrator started a scan?* and is keyed by run. The
line that keeps them apart is that this table stores **counts of work done**
and **never a cursor or resumable position**. The moment a column here could
tell a worker where to restart, it has become the table §11 forbids.

It mirrors `wp_bcc_validator_msg_queue`, which already solves the same problem
in production: closed status vocabulary, lease token and expiry, attempt count
with backoff, a bounded reason code, an atomic compare-and-swap claim, and a
reaper that returns an expired lease *without* bumping the attempt counter.

⚠ **No market data, ever.** BCC is never a price or trading platform. There is
no floor price, volume, listing or sale column here and none may be added; the
counts describe WORK, not worth. A mutation control adds one and requires the
suite to fail.

- id · bigint unsigned · NO · PK
- run_uuid · char(36) · NO · UQ — opaque public handle; the id is internal
- job_kind · varchar(32) · NO — closed: `cosmwasm_discovery` | `evm_indexer`
- scan_mode · varchar(16) · NO — closed: `historical` | `incremental`. **Chosen by the server**, resolved once at request time from `cw_backfill_completed_at` and frozen onto the row, so a checkpoint that completes mid-flight cannot rewrite what a run did. The administrator sees one Scan button and never picks a mode.
- chain_id · bigint unsigned · NO
- status · varchar(16) · NO · default `queued` — closed: `queued` `running` `succeeded` `failed` `cancelled`
- active_marker · tinyint unsigned · YES — `1` while queued or running, `NULL` once terminal
- requested_by · bigint unsigned · NO — a real WP user id; **0 is never valid**
- requested_at / started_at / finished_at · datetime
- lease_token · char(36) · YES — a capability, never exposed in a read model
- lease_expires_at / heartbeat_at · datetime
- attempt_count · smallint unsigned · NO · default 0 — max 3, **per CHUNK, not per session** (PR 7.3 resets it when a chunk succeeds)
- chunks_used · smallint unsigned · NO · default 0 — **PR 7.3**; bounded chunks already spent by one administrator-authorized session, ceiling `DiscoveryScanSession::MAX_CHUNKS` (25). Monotonic, never decremented
- next_retry_at · datetime · YES — backoff 60 / 300 / 900 s; **also the inter-chunk delay gate** (60 s since PR 7.5, was 15 s)
- retry_of_run_id · bigint unsigned · YES — a manual retry is a NEW row pointing at the original, so history is never rewritten
- stop_reason · varchar(40) · YES — the existing `CosmwasmPassStopReason` vocabulary
- error_code · varchar(40) · YES — bounded operational fault; **never free text**
- partial · tinyint(1) · NO · default 0
- audit_degraded · tinyint(1) · NO · default 0 — the terminal result stood but its secondary audit could not be written
- requests_used / pages_fetched · smallint unsigned · NO · default 0
- families_seen / contracts_seen / collections_emitted / collections_denied · int unsigned · NO · default 0
- updated_at · datetime · NO
- Indexes: PRIMARY (id); uq_run_uuid (run_uuid) [uq]; **uq_active (job_kind, chain_id, active_marker) [uq]**; idx_claimable (status, next_retry_at, id); idx_lease_reap (status, lease_expires_at); idx_chain_history (job_kind, chain_id, finished_at)

##### How two active runs become impossible

`uq_active` with `active_marker` set to `1` while active and `NULL` on every
terminal transition. MySQL treats NULLs as distinct in a unique index, so
terminal history is unlimited while **at most one active run per (job kind,
chain) can exist**. A second concurrent request fails on a duplicate key at
`INSERT` — before any lock, any provider call, any work. The button being
disabled in the UI is a courtesy; this is the guarantee.

`scan_mode` is deliberately **absent** from that key. Historical and
incremental write the same `cw_*` checkpoint columns, so they must exclude each
other on a chain.

The race has two halves, and both are handled. If the insert loses and an
active run is found, the caller is refused with that run's id. If the insert
loses and **no** active run is found — the winner terminalized in between — a
bounded three-attempt loop retries rather than reporting a run that no longer
exists. A nonexistent or stale active run is never returned.

##### Age is not a failure

There is deliberately **no `queued → failed` transition**. On an installation
whose WP-Cron is disabled or externally driven, a queued run is *waiting*, not
broken. Age only derives a read-time `pickup_overdue` flag; the status read
model computes it from `requested_at` and **writes nothing** to report it.

If cron is not driven at all, the recovery sweep cannot run either — it is
itself a cron job — so the run simply stays `queued` until cron returns, and
is then re-dispatched. Nothing is lost and nothing is invented.

##### Attempts, leases and recovery

An **attempt is a successful database claim**. It does not prove a provider was
contacted: a run claimed and killed before its first request has still consumed
one, which is correct, because the alternative is an infinite claim loop.

A **lease expiry is not an attempt**. The reaper returns `running → queued`
without bumping the counter — a dead worker is not the run's fault, and
counting it twice would burn all three attempts on a healthy run inside fifteen
minutes. Only when a run has already consumed every attempt does an expired
lease become terminal `failed` / `max_attempts_exhausted`.

The executor's claim admits `queued` only; reclaiming an expired lease belongs
to the reaper. Keeping them apart is what makes `attempt_count` mean one thing.

##### One administrator action, many chunks (PR 7.3)

The 2026-09-04 Cosmos Hub canaries measured a chunk at 48 requests and ~16 s,
settling about **seven families**. With 730 remaining that is roughly **104
administrator clicks** to finish one chain. So one click now authorizes a
bounded **session**: up to `MAX_CHUNKS` chunks of the *same run*.

**Automatic scan CREATION stays forbidden. Bounded CONTINUATION of an already
authorized run is permitted.** The distinction is structural, not a policy
note:

- `insertQueued()` has exactly one caller, `DiscoveryRunService::createRun()`,
  reached only from the administrator request and retry actions;
- `DiscoveryRunMaintenance` never calls it, and `findDispatchable()` contains
  no chain-selection logic of any kind;
- a continuation calls `releaseForNextChunk()` — which updates *this* row — and
  schedules the *same run id*. It cannot name a chain.

`releaseForNextChunk()` does `running → queued` and deliberately **leaves
`active_marker` set**, so `uq_active` keeps refusing a second session for the
chain while chunks are still coming. It resets `attempt_count`, because a
completed chunk proves the worker is alive and the three-attempt protection is
about one chunk's execution; the session's own bound is `chunks_used`, which
nothing ever decrements.

Counts **accumulate** (`col = col + n`) rather than overwrite, so the row
carries the session total. For a single-chunk run the result is identical to
the old assignment — every counter starts at zero and a retry creates a new row.

The ceilings, all conservative and — since PR 7.5 — all derived from a live
circuit-breaker trip rather than from the canaries:

| bound | value | enforced by |
|---|---|---|
| chunks per session | 25 | `chunks_used` |
| requests per chunk | 25 | `CosmwasmDiscoveryGate::DEFAULT_REQUEST_BUDGET` |
| cumulative requests | 625 | accumulated `requests_used`, plus `DiscoveryScanSession::chunkRequestAllowance()` |
| wall-clock age | 3600 s | `requested_at` |
| cumulative execution | 500 s | transitive: 25 × the 20 s per-chunk deadline |
| gap between chunks | 60 s | `next_retry_at` |
| provider-error chunks | 1 | ends the session |

⚠ **The pacing halved on 2026-09-07 because a provider said so.** Run 5
(`b04efa96-…`) spent **772 requests in 970 s** against the free public Cosmos
Hub LCD and the circuit breaker **opened**; `prepareChain()` refused and the
run ended honestly as `chain_not_ready` / `chain_refused_to_prepare`. The
breaker behaved correctly — the pace did not. 25 × 25 = 625 is deliberately
below the 772 that provoked the trip.

⚠ **PR 7.6 (2026-09-08) found that the pace was not the whole story, and gave
the breaker its own stop reason.** Run 6 tripped the same breaker after only
50 requests, so volume was not the controlling variable. An open circuit now
ends a session as **`provider_circuit_open`**, not `chain_refused_to_prepare`
— see the attribution note further down. The pacing numbers above are
UNCHANGED by that PR; lowering them again is explicitly not the response.

⚠ **The breaker counter and its open-state now share one lifecycle.** The
failure count lives in an option with no expiry and `opened_at` in a 6-hour
transient, so an expired transient used to leave a surviving count that
described a window that no longer existed, and the next single failure would
have re-opened the breaker instantly on ONE request. `recordFailure()` now
reconciles: no state means the window is gone, so counting restarts at the failure in hand. An intact open breaker is never
touched, and nothing resets a live counter out of band.

⚠ **Retry accounting is PER LOGICAL REQUEST (bcc-trust #263).** One endpoint,
one subject, one operation — **including every retry of that operation** —
finishes with **at most one** breaker outcome, decided after semantic
validation. Intermediate retries are local retry state and charge nothing. So
with `FAILURE_THRESHOLD = 5`, **five consecutive failed logical requests** are
required to open the breaker, absent an intervening success (a success clears
the counter).

> **Superseded — historical only.** Before #263 accounting was **per attempt**:
> one failing request charged up to four times (the attempt plus three
> retries), so **two** failing requests opened a threshold-five breaker, and
> chain 8 opened on a counter of exactly 8. That is the behaviour the
> paragraphs written for PR 7.6/7.7/7.8 describe, and it is **no longer how
> the breaker behaves**. The measured before/after on chain 14: 2 requests / 8–9
> attempts / counter 8 → 5 requests / 20–21 attempts / counter 5.

⚠ The trade #263 accepted, stated plainly: provider traffic on a persistently
failing chain rises roughly 2.3×, because it now takes five failing requests
rather than two to back off. That was the intended cost of not letting a
single failing head poll open a chain-wide breaker on its own.

⚠ The breaker is still keyed by **chain id alone** and shared by discovery,
enrichment, chain refresh and the EVM indexer. Re-keying it by
`(chain, request class)` is **not** done: the existing `ProviderRequestClass`
vocabulary (`smart_query`, `standard_request`, `batch_request`) describes
transport shape, not foreground/background workload, so keying on it would not
reliably stop a validator or enrichment failure from blocking an interactive
ownership request. That needs a design audit before any code.

⚠ **The per-chunk override cannot uncap a session.**
`BCC_COSMWASM_REQUEST_BUDGET` still overrides the chunk budget within 1..500,
but `chunkRequestAllowance()` hands each chunk only `min(budget, 625 − spent)`,
so 25 chunks at 500 authorize 625 requests, not 12,500.

##### Why a breaker charged: attribution at the shared boundary (PR 7.8)

⚠⚠ **PER-PATH TELEMETRY COULD NOT ANSWER THIS, AND RUN 8 PROVED IT.** The
half-open canary on 2026-09-09 re-opened chain 8's breaker with eight charges
and left no durable explanation. `cw_last_error` was **correctly NULL** —
every CosmWasm enumeration read had succeeded — so the charges came from a
request class with no telemetry hook of its own. That is not a missing hook;
it is the shape of the approach. The breaker is keyed by chain id alone and is
shared by nine chains and five subsystems, so **any caller without its own
hook charges invisibly**, and adding hooks one path at a time can never close
a set that is open by construction.

Attribution therefore now lives where the charge happens.
`OnchainCircuitBreaker::recordFailure()` accepts an optional bounded failure
kind and request class, validates both against closed vocabularies, and stores
them beside `failures` / `opened_at`.

**Ten executable call sites charge this breaker** — re-counted at bcc-trust
`8c027ca4` by a `token_get_all()` walk over 552 files under `app/`, filtered to
`OnchainCircuitBreaker::recordFailure()`. (A raw grep returns 25, because
`PushMetrics`, `V1FetchFailureTracker`, `ChainCheckpointRepository` and the
separate `Core\Support\CircuitBreaker` all have a method of the same name. The
figures below count only this breaker.)

| owner | sites | kind |
|---|---|---|
| `ApiRetry` — `settleFailure()` `:674`, `getBatchSameHost()` `:632` | **2** | transport, a nameable wire outcome |
| `ChainRefreshService` `:259` `:275` `:432` | 3 | domain judgement |
| `CosmwasmDiscoveryWorker` `:384` `:608` `:870` | 3 | domain judgement (frozen paths) |
| `NftEthIndexerWorker` `:245` `:466` | 2 | domain judgement |

⚠ It was **twelve sites, four inside `ApiRetry`** before #263. `ApiRetry`'s
four charge points (429, 5xx, transport, batch) were funnelled into **one**
settlement helper plus the batch wave, which is what makes "at most one charge
per logical request" structural rather than a convention. The matching credit
side is six `recordSuccess()` sites, two of them in `ApiRetry`
(`settleSuccess()` `:692`, `getBatchSameHost()` `:620`).

The eight domain sites are DOMAIN JUDGEMENTS — an empty validator index, a
caught exception, `eth_blockNumber` returning 0 — with no HTTP status and no
transport error.

⚠ **A domain verdict and a transport charge must not both fire for one
request.** That is what `ProviderOutcomeReceipt` is for: the caller passes one
in, `ApiRetry` records what it already charged, and `domainMayCharge()` returns
false when transport has charged (the verdict would be a second charge) or when
an open breaker refused the call (nothing was observed). It returns true when
transport charged nothing, and when transport credited a SUCCESS — a provider
answering 200 with an unusable payload has genuinely failed, and that failure
duplicates nothing. Before this, four transport charges plus one domain verdict
made **five** — the entire threshold — so a single failing head poll opened the
chain-wide breaker by itself.
⚠ **They pass nothing and read back as null, deliberately.** Forcing one of
the three tokens onto them would be the fabricated diagnosis this whole effort
exists to remove; `null` is the honest answer to "which wire outcome was
this?" when there was no wire outcome. A surface must render a null as **"not
recorded"**, never as "no failure".

⚠ **One measured exception: `refused` (simontx1983/bcc-trust#890).** When a
provider REFUSES a request with a 4xx other than 429 (Subscan answering a page
larger than the key's plan allows with HTTP 403 `row_limit_exceeded`),
`ApiRetry` still charges nothing, but it notes the refusal on the caller's
receipt (`recordProviderRefusal()`). If that refusal ends the operation and the
domain verdict charges, the validator index (`ChainRefreshService`, both of its
charge sites) records `refused` (`domainChargeKind()`). A later success, charge
or open-breaker refusal on the same receipt clears it, because the last request
is the one that ended the operation. The other domain sites still pass nothing,
and `ProviderFailureKind::fromOutcome()` still returns null for every 4xx: the
transport charging rule in the table below is unchanged.

**The vocabulary is exactly as wide as the charging rule** — measured by
driving the real retry loop against a scripted wire, not asserted:

Outcomes as of #263, per **logical request** (`ApiRetry.php`, line numbers at
bcc-trust `8c027ca4`):

| outcome | charges | per logical request | token |
|---|---|---|---|
| HTTP 429 | yes | **1** — terminal, never retried (`:346`) | `rate_limited` |
| HTTP ≥ 500, including 501 — retries exhausted | yes | **1** for the whole sequence (`:404`) | `http_5xx` |
| wire failure (`WP_Error`) — retries exhausted | yes | **1** for the whole sequence (`:451`) | `transport` |
| **intermediate retry of either** | no | **0** — local retry state only (`continue` at `:399`, `:446`) | — |
| HTTP 2xx, payload usable | no | 0 | records a SUCCESS (`:332`) |
| HTTP 2xx rejected by `validate_success` | yes | **1** logical failure, not retried (`:323`) | null — no wire fault to name |
| HTTP 4xx other than 429 | no | 0 (`:420`) | — not charged; noted on the receipt, so a domain charge that follows records `refused` |
| HTTP 3xx and other codes | no | 0 (`:424`) | — nothing recorded |
| 5xx claimed by `application_error` | no | 0 (`:373`) | — a contract ANSWER, not a fault |
| breaker already open | no | 0 — refused before any request | receipt reads `BLOCKED` |

**Every charging outcome now costs exactly one.** A 429 and an exhausted 5xx
sequence cost the same, so the threshold means the same thing for every
failure type — which was not true before #263.

⚠ **A 2xx is not automatically a success.** `validate_success` is an opt-in
predicate; where a caller supplies one, a 200 carrying an unusable payload is
one logical **failure**, charged once and deliberately not retried (the host
answered; a payload-level refusal is deterministic). Before this, a 2xx was
credited *before* semantic validation, which made 200-level failures
untrippable — the counter oscillated 0→1→0→1 — and accepted a failed half-open
probe as recovery.

⚠ **Batch requests settle once for the whole wave.** `getBatchSameHost()`
issues one batch, never retries, and records exactly one outcome for it: a
SUCCESS if **any** URL answered (`:620`), or a single `transport` /
`batch_request` failure if **every** URL errored at transport (`:632`) —
**not** one charge per URL.

An optional **request class** is stored alongside: `smart_query`,
`standard_request` or `batch_request`. ⚠ **It is derived from the retry
OPTIONS, never from the URL** — the only signal read is whether the caller
supplied the `application_error` opt-in, which already distinguishes a
question addressed to a CONTRACT from one addressed to a NODE. No host, path,
query, provider name or contract address is involved, so nothing identifying
can reach durable state through it.

⚠ **NO SCHEMA CHANGE.** Breaker state is a `wp_cache` entry with a transient
fallback, not a table. `getState()` re-validates both new keys **on the way
out** as well as in, because that store is writable by other code; a value
outside the closed vocabulary is dropped rather than handed to a renderer.

⚠ **OLD RECORDS REMAIN READABLE AND BEHAVE IDENTICALLY.** A record written
before PR 7.8 has neither key, reads back as null for both, and drives exactly
the phase it drove before — the phase calculation never consults them. A
confirmed success clears the counter, the open state and the attribution in
one write, so a recovered chain cannot keep displaying the reason it was last
broken.

**Thresholds, retry counts, request budgets, pacing and half-open behaviour
are untouched**, and a test pins attempt and backoff counts per outcome so the
attribution work cannot smuggle in accounting drift.

###### ⚠⚠ A STATUS PAGE MUST NOT CONSUME THE THING IT REPORTS ON

`isOpen()` HAS A SIDE EFFECT: in the HALF-OPEN window it atomically claims a
cluster-wide advisory lock, and whoever wins it is expected to go and make a
request. The breaker admin tab called it **once per chain per render**, so an
administrator opening that tab could claim the single probe slot for EVERY
chain at once — turning away the worker that had waited out the cooldown, and
doing it invisibly, because a dashboard is the last thing anyone suspects of
causing an outage. `phase()` was added in PR 7.6 exactly so that observing is
not probing, and until this change **nothing in production used it**.

⚠ **The caller table that stood here was stale.** It listed five operational
callers as entitled to claim the probe and said "the six operational callers
are unchanged". That stopped being true with bcc-trust **#265**
(issue #264). PR 7.8 had removed the *status page* from the
claiming path; #265 finished the job by removing the four outer preflights as
well. The corrected model is below.

###### Half-open probe ownership belongs to `ApiRetry` alone (#265)

`isOpen()` is the **mutating** reader: in the HALF-OPEN window it claims the
cluster-wide probe. **Only `ApiRetry` may use that path.** The outer preflight
callers use the **non-mutating** `isResting()`, which returns true only for a
fully OPEN (still-in-cooldown) chain and takes no lock.

Executable call sites at bcc-trust `8c027ca4a09a6e7d4b4df2e92ee50603060cebd1`,
by `token_get_all()` walk over 552 files under `app/` — prose mentions and
`{@see}` references excluded, which is why a grep of this codebase overcounts:

| call site | method | claims the probe? |
|---|---|---|
| `ApiRetry::request()` — `ApiRetry.php:200` | `isOpen()` | **yes** |
| `ApiRetry::getBatchSameHost()` — `ApiRetry.php:599` | `isOpen()` | **yes** |
| `ChainRefreshService.php:170` | `isResting()` | no |
| `EnrichmentScheduler.php:158` | `isResting()` | no |
| `CosmwasmDiscoveryWorker.php:999` | `isResting()` | no |
| `NftEthIndexerWorker.php:197` | `isResting()` | no |

**Two** executable `isOpen()` sites, both inside `ApiRetry`; **four**
`isResting()` sites, all outer preflights. No other executable caller of
either exists. `SettingsPage` is not in this table at all — it observes
through `getAllStatus()` and calls neither.

The inventory is enforced in code, not only documented:
`BreakerAdminObservationTest` walks the plugin tree for executable
`OnchainCircuitBreaker::isOpen(` call sites and fails when one appears outside
its allow-list, which is now the single entry `Domain/Onchain/Support/ApiRetry.php`.
(That test strips comments before matching, for the same reason the figures
above come from a token walk: this tree carries far more `{@see …::isOpen()}`
references than real calls.)

**Why the split.** An outer preflight runs before the caller knows it will
contact a provider, so letting it claim was wrong in both directions: it could
take the single probe slot and then exit early without ever making a request,
stranding the lock; and it granted the probe to a caller that does not
coordinate the request. Skipping a **fully OPEN** chain needs no lock — that
is a pure phase question, and `isResting()` answers it. **HALF-OPEN is
deliberately *not* "resting"**, so the preflight lets callers through and
`ApiRetry` decides who probes.

`ApiRetry` owns the claim because it owns the request: it makes the call and
settles the outcome.

**Release, precisely.** Both entry points wrap their work in `try … finally`,
and the `finally` calls `OnchainCircuitBreaker::releaseProbe()`
(`ApiRetry.php:472`, `:647`). That guarantees cleanup for **an admitted request
that entered the protected block** — including the exits that settle nothing at
all (`application_error` 5xx, non-429 4xx, 3xx, or a throw), which would
otherwise hold the lock until the PHP worker exits.

⚠ **A refused request never reaches that `finally`, and does not need to.** The
`isOpen()` check and its `return` sit **before** the `try` (`:200–204`,
`:599–604`), so a caller turned away by an open breaker — or one that lost the
half-open race — returns without entering the protected block. It neither won
nor owns a probe, so there is nothing to release. It is refused with
`circuit_breaker_open`, its receipt reads `BLOCKED`, and it charges nothing.

The two recording paths release on different terms, and the difference matters:

- **`recordSuccess()` releases unconditionally** (`OnchainCircuitBreaker.php:345`) —
  a recovered chain must not stay blocked waiting for MySQL to drop the lock on
  session close.
- **`recordFailure()` releases only when it opens or re-opens the breaker**
  (`:550`) — inside `if ($failures >= FAILURE_THRESHOLD)` **and**
  `if ($openedAt === 0 || $cooldownElapsed)`. That is the failed-probe case,
  where the release exists so a *future* half-open window can claim a fresh
  probe. An ordinary `recordFailure()` that merely increments the counter
  releases nothing.

`releaseProbe()` is idempotent, so where the `finally` and a recording path
both fire, the second release is a harmless no-op.

###### What PR 7.8 fixed on the admin tab (unchanged by #265)

The admin tab takes **one** `getAllStatus()` call for all chains — the same
shared phase calculation, one clock for the whole sweep so two chains cannot
straddle the cooldown boundary mid-render, no lock, no write, no provider
request. The previous shape made the damage proportional to the number of
chains.

**The tab also surfaces the attribution, as wording rather than tokens:**
`rate_limited` → “Provider rate limit”, `http_5xx` → “Provider server error”,
`transport` → “Network connection failure”, `refused` → “Provider rejected the
request” (never “refused”: the tab must not render a raw token), with the
request class alongside
(“Smart contract query”, “Standard provider request”, “Batch provider
request”). ⚠ A pre-PR-7.8 record and a domain-level charge both render as
**“Not recorded”** — not a success, and not provider blame. An unrecognised or
hostile stored value takes the same path, so nothing can be echoed into an
admin page.

⚠ **HALF-OPEN now reads “cooldown complete; one cautious probe may be
attempted.”** It previously implied a probe was already in flight, and it must
never imply the provider has recovered: Run 8 sat half-open for roughly a
hundred minutes having recovered from nothing.

###### One finding recorded rather than fixed — SINCE FIXED by #263

> **Superseded — historical only.** PR 7.8 recorded per-attempt accounting as
> "recommendation, not a change": one failure per exhausted logical request was
> the more defensible semantic, but PR 7.8 and PR 7.6 both declined it, because
> the breaker is shared by four independent callers and dividing the effective
> count by four would lengthen how long each keeps hammering a failing provider
> before backing off. The stated entry price was per-service failure-profile
> evidence that nobody had gathered.

**That recommendation was adopted in bcc-trust #263.** One logical request now
finishes with one effective breaker outcome, decided after semantic validation. The cost the earlier PRs feared was
measured rather than assumed: roughly 2.3× provider traffic on a persistently
failing chain, accepted deliberately because the alternative was a single
failing head poll opening a chain-wide breaker on its own. The accounting is
pinned by `BreakerChargePerLogicalRequestTest` and by a mutation-control suite,
so it cannot drift back silently.

When a ceiling is reached with work remaining the run finishes **honestly**:
`succeeded`, a `session_*` stop reason, `active_marker` released, nothing
scheduled, and the panel shows `Continue scan`. Another session needs another
explicit administrator action.

⚠ **Delayed work is never completion.** The classifier's minimum backoff is
six hours and a session's whole window is one, so work waiting on
`next_attempt_at` can never become eligible inside a session. The session ends
with `session_delayed_work` and the counts are reported separately.

##### An unresolved family is not a completed scan

`remaining_families` counts what a pass could **claim**, and its predicate
excludes `retry_count >= MAX_RETRIES`. A family that gave up after six attempts
therefore leaves the queue **without ever being resolved**, and with only such
families left `remaining` reads 0. Completion consequently needs **three**
proven conditions, not two:

1. enumeration complete;
2. nothing claimable;
3. **nothing unresolved**.

Without the third, the panel said *"Scan complete. All 10 contract families
were checked. No supported NFT collections were confirmed"* over a family
nobody ever resolved — measured on real MySQL. It was checked six times and we
still do not know, which is not the same as knowing there is nothing there.

The honest third state is stated outright, and is neither of the other two:

> Scan session finished. Checked 10 of 10 contract families. 1 family could not
> be resolved and is still unknown — that is not a result of "no NFT
> collection".

`more_work_available` stays **no**, so no `Continue scan` is offered — there is
genuinely nothing to claim.

##### Five outcomes, five separate numbers

`not_cw721` and a six-times-unreachable family differ **only** by
`retry_count`, so the read model is the only place the distinction can survive:

| outcome | field |
|---|---|
| **confirmed** CW-721 | `confirmed_families` |
| **probable** CW-721 — needs administrator review | `probable_families` |
| confirmed **negative** (terminal) | `negative_families` |
| temporarily **delayed** (backoff) | `delayed_families` |
| retry-**exhausted**, unresolved | `exhausted_families` |
| unreadable | `ok = false` · every count `null`, never `0` |

⚠ **`collection_families` is gone (PR 7.5), not renamed.** It counted
`confirmed_cw721` **and** `probable_cw721`, and the panel printed the sum under
the word "confirmed": on 2026-09-07 Cosmos Hub's **12 confirmed + 1 probable**
was rendered as **"13 NFT collection families are confirmed so far"**. A
probable family is evidence, not a verdict — it is reported in its own clause
("1 possible NFT collection family needs administrator review") and never added
to the confirmed count. The combined method was deleted rather than kept, so no
future caller can print a candidate total as confirmed.

⚠ **Probable is settled for the SCANNER and unsettled for a HUMAN.** The
pending predicate excludes it, so it is not rescanned routinely — a chain can
therefore reach *scanning complete* while probable candidates still await
review. The final "no supported NFT collections were confirmed" sentence now
requires **six** conditions: enumeration complete, zero remaining, zero
delayed, zero exhausted, **zero confirmed and zero probable**.

⚠ Delayed and exhausted must not collapse into one another: delayed work comes
back on its own, exhausted work needs an operator or a classifier-version bump.
Reporting either as the other misleads in opposite directions.

##### Terminal writes are confirmed, or nothing is claimed

Every post-claim write carries `AND lease_token = … AND status = 'running'`, so
a revived process cannot overwrite a re-leased row. A terminal write that is
**not confirmed** is never reported as success: the lease is left to expire and
the reaper returns the run, which is the only honest response to *we do not
know whether the result landed*.

A time- or item-budget stop is `succeeded` + `partial = 1` + the exact stop
reason. **It is not a failure** — the pass did real work and stopped at a
ceiling it was told to respect.

##### Retention

Terminal runs are kept 90 days and pruned in bounded batches of 200. Pruning
never touches a row with `active_marker IS NOT NULL`, and always keeps the
newest `succeeded` and newest `failed` per (job kind, chain) so the status read
model's last-success and last-failure can never go blank. The keeper is
resolved with the *same* ordering the read model uses (`finished_at DESC, id
DESC`), or pruning could delete exactly the run about to be displayed.

#### wp_bcc_cosmwasm_code_families
CosmWasm code-family inventory + CW-721 classification + contract-enumeration
state. One row per (chain, code id). A "code family" is a stored wasm binary;
every contract instantiated from it shares that binary byte-for-byte, which is
why an already-classified same-checksum twin can settle a family for zero
requests.
- id · bigint unsigned · NO · PK auto
- chain_id / code_id · bigint unsigned · NO · UQ (uk_chain_code)
- checksum · varchar(64) · YES · K — hex sha256 from the code LISTING (`data_hash`); the per-code endpoint is never fetched because it returns the whole binary
- classification · varchar(24) · NO · K — confirmed_cw721 | probable_cw721 | not_cw721 | inconclusive | temporarily_unreachable
- classification_reason · varchar(64) · YES; probes_ok / probes_failed · varchar(128) · YES — bounded structured evidence tokens
- classifier_version · smallint unsigned · NO — a bump requeues only the explicitly-affected classifications, never settled negatives
- sample_contract · varchar(128) · YES — the instance the family verdict was sampled from; also the migration-check subject
- classified_at / last_attempted_at / next_attempt_at · datetime · YES — `next_attempt_at` is a PRECOMPUTED backoff target so retry selection is one indexed range scan
- retry_count · smallint unsigned · NO; last_error · varchar(255) · YES
- contracts_cursor · varchar(255) · YES; contracts_enumerated · int unsigned · NO (absolute high-water mark, written with GREATEST so it is monotonic); enumeration_complete · tinyint(1) · NO
- last_enumerated_at / metadata_checked_at · datetime · YES
- created_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uk_chain_code (chain_id,code_id) [uq]; idx_chain_classification (chain_id,classification); idx_chain_checksum (chain_id,checksum); idx_retry (chain_id,classification,next_attempt_at); idx_enumeration (chain_id,classification,enumeration_complete,last_enumerated_at)

#### wp_bcc_cosmwasm_contracts
CosmWasm contract candidate ledger. One row per (chain, contract address) —
including the ones that turn out NOT to be NFTs, because that negative
knowledge is what stops a contract being re-inspected forever. Candidates are
kept here rather than on `wp_bcc_onchain_collections`: not one reader of that
table filters on an "is-NFT" predicate, so parking minters and factories there
would pollute the gallery, the verify queue, enrichment's backlog and every
count at once.
- id · bigint unsigned · NO · PK auto
- chain_id · bigint unsigned · NO; contract_address · varchar(128) · NO · UQ (uk_chain_contract) — lowercase; 128 because cosmos bech32 runs to 66 chars and the old varchar(64) truncated them
- code_id · bigint unsigned · NO · K — re-pointed in place when a contract MIGRATES, so a migration never creates a second collection
- classification · varchar(24) · NO · K — same five states as the family table
- classification_reason · varchar(64) · YES; probes_ok / probes_failed · varchar(128) · YES
- classifier_version · smallint unsigned · NO
- classified_at / last_attempted_at / next_attempt_at · datetime · YES; retry_count · smallint unsigned · NO; last_error · varchar(255) · YES
- denied · tinyint(1) · NO — CACHE of "an operator deny rule covered this". Source of truth stays `wp_bcc_nft_spam_contracts`; every emit path re-consults it
- collection_row_written · tinyint(1) · NO — set once emitted toward `wp_bcc_onchain_collections`, so a later sweep cannot re-upsert over operator-curated name/artwork
- migrated_at · datetime · YES; discovered_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uk_chain_contract (chain_id,contract_address) [uq]; idx_chain_code (chain_id,code_id); idx_chain_classification (chain_id,classification); idx_pending (chain_id,classification,denied,next_attempt_at); idx_emit (chain_id,classification,denied,collection_row_written)

#### wp_bcc_wallet_links
User↔wallet links per chain.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- post_id · bigint unsigned · NO · K
- wallet_address · varchar(128) · NO · K
- chain_id · bigint unsigned · NO · K
- wallet_type · varchar(20) · NO · K
- label · varchar(100) · YES
- verified_at · datetime · YES
- is_primary · tinyint(1) · NO
- created_at · datetime · NO
- last_holdings_refresh_at · datetime · YES
- helius_managed · tinyint(1) · NO
- Indexes: PRIMARY (id) [uq]; uq_chain_address (chain_id,wallet_address) [uq]; user_chain_wallet (user_id,chain_id,wallet_address) [uq]; user_id; post_id; chain_id; wallet_address; wallet_type

#### wp_bcc_onchain_signals
Unified on-chain trust signals (wallet age/tx/role). Supersedes the orphan bcc_wallet_signals.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- wallet_address · varchar(255) · NO · K
- chain · varchar(20) · NO
- wallet_age_days · int unsigned · NO
- first_tx_at · datetime · YES
- tx_count / contract_count · int unsigned · NO
- score_contribution · decimal(6,2) · NO
- raw_data · longtext · YES
- fetched_at · datetime · NO
- role · varchar(20) · NO
- contract_address · varchar(128) · YES
- meta · text · YES; last_synced · datetime · YES
- Indexes: PRIMARY (id) [uq]; uq_wallet_chain (wallet_address(191),chain) [uq]; idx_user
- *Columns dropped:* `trust_boost`, `fraud_reduction` and the `idx_trust_boost` index backed the role-based wallet trust boost, which had no scoring consumer. They were dropped 2026-07-07 by `includes/database/drop-onchain-role-boost-columns.php`. The working claim-bonus path (`score_contribution` → BonusService) never read them.

#### wp_bcc_onchain_claims
Entity claims (incl. page claims via entity_type='page' — absorbed bcc_page_claims).
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- entity_type · varchar(20) · NO · K
- entity_id · bigint unsigned · NO
- wallet_address · varchar(128) · NO
- chain_id · bigint unsigned · NO
- claim_role · varchar(20) · NO
- status · varchar(20) · NO · K
- verified_at · datetime · YES
- created_at · datetime · NO
- recovery_pending · tinyint(1) · NO · K
- verification_method · varchar(32) · NO · default `wallet` — how the claim was proven: `wallet` (a linked wallet matched on-chain; every row before this column), `siws` / `solana_identity` (key proofs) or `staff` (approved by staff). Wallet-keyed paths (unlink revoke + purge, the re-verify sweep) act on `wallet` rows only.
- verified_by · bigint unsigned · YES — the staff user who approved a `staff` claim. Two kinds of row store no wallet, `wallet_address` '' and `chain_id` 0 (the columns stay NOT NULL): a `staff` claim, and the ended (`revoked`) owner row of a member whose wallet is removed while they are still the page's author. That row stays until they are not the author any more, or their account goes; it lets the page ownership job free the page, and counts for nothing else.
- invited_by · bigint unsigned · YES — page team rows: who invited the member
- invite_expires_at · datetime · YES — page team rows: when a pending invite lapses
- accepted_at · datetime · YES — page team rows: when the member accepted
- added_by_staff · tinyint(1) · NO · default 0 — page team rows: staff added the member
- reconfirmed · tinyint(1) · NO · default 0 — page team rows: added (or since re-confirmed) with a password re-confirmation; set only by that step-up
- show_publicly · tinyint(1) · NO · default 0 — page team rows: the member's own choice to be listed publicly
- verified_operator_slot · varchar(41) STORED generated · YES · UQ · OPTIONAL — **not part of the schema install**, so an environment may or may not have it: check before relying on it. The CREATE TABLE never declares it. It exists only where someone has hand-run `bcc-trust/scripts/claims-verified-operator-constraint.php apply` (deliberately not wired into activation or the schema-version hook). That script adds the column, `CASE WHEN claim_role='operator' AND status='verified' THEN CONCAT(entity_type, ':', entity_id) END`, together with `uq_verified_operator (verified_operator_slot) [uq]`, a DB backstop for "at most one verified operator claim per entity". Rollback is in the script's header. Code must not assume the column exists.
- Indexes: PRIMARY (id) [uq]; uq_user_entity (user_id,entity_type,entity_id) [uq]; idx_entity (entity_type,entity_id); idx_entity_role (entity_type,entity_id,claim_role,status); idx_user; idx_status; idx_recovery_pending
- Page team rows (administrator, representative) use status `invited` / `active`, never `verified`, so readers of verified claims never see them; every reader of `entity_type='page'` rows names the roles it reads (PageClaimRolePolicy, D1).

#### wp_bcc_onchain_claim_holds
One row per hold staff put on wallet claims with one validator key. While
`ended_at` is NULL nobody can claim a validator with that key, on any chain.
Keys are compared in PHP, never in SQL (the columns ignore case, Solana and
Polkadot addresses don't). Rows are never deleted; each change is also in the
relationship log. Times are UTC computed in PHP.
- id · bigint unsigned · NO · PK
- page_id · bigint unsigned · NO — where the hold was set
- validator_id · bigint unsigned · NO
- claim_key · varchar(160) · NO — the validator's key as `ClaimKey` writes it
- owner_key · varchar(160) · YES — Solana only: an owner key the announcement names
- source · varchar(500) · NO — link to the public announcement
- named_address · varchar(128) · NO · default ''
- note · text · NO
- owner_yes · text · NO — the recorded yes of BCC's owner, where a second person was needed
- set_by · bigint unsigned · NO
- set_at · datetime · NO
- last_try_at · datetime · YES — the last refused claim with a held key
- last_try_by · bigint unsigned · YES
- ended_by · bigint unsigned · YES
- ended_at · datetime · YES · K
- end_reason · text · YES
- Indexes: PRIMARY (id) [uq]; idx_ended (ended_at)

#### wp_bcc_validator_relationship_log
Hash-chained, append-only history of validator relationships: owner links
(staff-approved or proven), revokes, cancels, supersessions and team
changes. ONE global chain: `seq` is assigned by the application
(head.seq + 1 under the named lock `bcc_vrl_append`, taken before the
transaction that writes the change and released after COMMIT), UNIQUE and
hashed; `id` is a surrogate outside the hash. `row_hash` = HMAC-SHA256 over
the canonical JSON of the hashed fields plus `prev_hash`, keyed by an HKDF
of `BCC_ENCRYPTION_KEY` (`key_id` 1). `prev_hash` is the previous row's
`row_hash` (a constant genesis value for seq 1). Evidence text is stored
with its SHA-256 digests and the chain hashes the digests, so a logged
redaction can clear the text without breaking the chain. `created_at` is
UTC computed in PHP. Rows are NEVER updated or deleted; the only writer is
`ValidatorRelationshipLogRepository::append()` (a guard test fails on any
other write). `RelationshipLogVerifier` re-walks the chain and reports the
first bad seq; it never repairs.
- id · bigint unsigned · NO · PK auto
- seq · bigint unsigned · NO · UQ
- created_at · datetime · NO
- action · varchar(40) · NO
- page_id · bigint unsigned · NO · default 0 · K
- subject_user_id · bigint unsigned · YES · K
- actor_kind · varchar(10) · NO — `staff` | `member` | `system`
- actor_user_id · bigint unsigned · YES · K
- payload · text · NO — canonical JSON (prev/new state, reason, meta); no floats
- evidence_note · text · YES
- evidence_ref · varchar(2048) · YES
- evidence_note_sha256 · char(64) · YES
- evidence_ref_sha256 · char(64) · YES
- key_id · tinyint unsigned · NO · default 1
- prev_hash · char(64) · NO
- row_hash · char(64) · NO
- Indexes: PRIMARY (id) [uq]; uq_seq (seq) [uq]; idx_page_seq (page_id,seq); idx_subject_seq (subject_user_id,seq); idx_actor_seq (actor_user_id,seq)

#### wp_bcc_onchain_collections
NFT collection metadata cache (TTL via expires_at). Distinct from the dropped legacy bcc_collections.
- id · bigint unsigned · NO · PK auto
- wallet_link_id · bigint unsigned · YES · K
- contract_address · varchar(128) · NO · K — the ORIGINAL/display identifier, preserved byte-for-byte as supplied
- canonical_identifier · varchar(128) COLLATE utf8mb4_bin · YES · K — chain-aware canonical identity (PR 5a)
- chain_id · bigint unsigned · NO · K
- collection_name · varchar(200) · YES
- collection_symbol · varchar(32) · YES — display only (PR 7). ⚠ NEVER an identity: a symbol can never verify a collection, select a gate or approve a marketplace link. Absence is normal.
- token_standard · varchar(20) · YES
- total_supply · int unsigned · YES — CURRENT collection size, i.e. how many items exist. Not maximum supply, not items sold, not listed items. ⚠ Deliberately NOT widened by PR 7: a value above the `INT UNSIGNED` ceiling is REFUSED and stored as NULL rather than clamped, because a clamped 4,294,967,295 is a number nobody measured. NULL on Solana and Cosmos — see the PR 7 note below.
- chain_description · text · YES — the BLOCKCHAIN COLLECTION description (PR 7), imported from chain metadata. Untrusted evidence. ⚠ **Never publicly serialized AT ALL during scanner retirement** — not even once approved; see the PR E note below.
- chain_description_state · varchar(16) · NO · default `none` — `none` \| `pending` \| `approved` \| `rejected` (PR 7). ⚠ `approved` is an **administrative review state, not publication** (DECISION 17).
- chain_description_source · varchar(32) · YES — which provider claimed it (PR 7)
- metadata_state · varchar(16) · NO · default `unavailable` — `complete` \| `partial` \| `unavailable` (PR E). How much of the metadata read SUCCEEDED, rolled up from per-field states. ⚠ COMPUTED, never accepted from a caller: a caller that could set it could describe a failed read as `complete`. ⚠ Scoped PER FAMILY — a field the family never fetches is `not_applicable` and is not a shortfall, which is why a fully successful EVM or Solana read reaches `complete` despite fetching fewer fields than Cosmos.
- metadata_checked_at · datetime · YES · default NULL — when metadata was **ATTEMPTED** (PR E), not when it succeeded. ⚠ Deliberately separate from `fetched_at`: any holdings write bumps `fetched_at`, so a row can carry a recent `fetched_at` and metadata nobody ever read. NULL means never attempted.
- marketplace_url · varchar(500) · YES — ONE administrator-approved research link (PR 7). ⚠ NULL for every row today: the host allowlist is empty pending owner ratification.
- ~~floor_price~~ · decimal(20,8) · YES · K — ⚠ RETIRED (PR 7). No writer populates it; the migration NULLs existing values. Column kept only until a caller-safe DROP is proven.
- ~~floor_currency~~ · varchar(20) · YES — ⚠ RETIRED (PR 7). Solana wrote a hardcoded `'SOL'` here; it was a constant, not an observation.
- ~~unique_holders~~ · int unsigned · YES — ⚠ RETIRED (PR 7). Never populated; `getOwnersForContract` is deliberately not called.
- ~~total_volume~~ · decimal(20,8) · YES · K — ⚠ RETIRED (PR 7)
- ~~listed_percentage~~ / ~~royalty_percentage~~ · decimal(5,2) · YES — ⚠ RETIRED (PR 7)
- metadata_storage · varchar(30) · YES
- fetched_at · datetime · NO; expires_at · datetime · NO · K
- show_on_profile · tinyint(1) · NO
- image_url · varchar(500) · YES
- is_verified · tinyint(1) · NO · K
- source · varchar(20) · NO
- provisioning_state · varchar(20) · NO · K — `none` | `requested` | `provisioned` | `failed` (PR 6)
- provisioning_requested_at · datetime · YES — when an administrator asked (PR 6)
- provisioning_requested_by · bigint unsigned · YES — WHICH administrator asked (PR 6)
- provisioning_failure_code · varchar(32) · YES — bounded code from a closed set; never free text (PR 6)
- Indexes: PRIMARY (id) [uq]; uq_chain_contract (chain_id,contract_address) [uq]; uq_chain_canonical (chain_id,canonical_identifier) [uq]; chain_id; contract_address; wallet_link_id; expires_at; idx_floor; idx_volume; idx_verified; idx_provisioning_state_id (provisioning_state,id). The redundant pre-"collections are global" UNIQUE `wallet_chain_contract` was dropped by drop-legacy-indexes v2 (2026-07-23) — uq_chain_contract is strictly tighter, so it could never be the deciding upsert collision.

##### Metadata state (PR E) — and why CI cannot catch this row drifting

`metadata_state` and `metadata_checked_at` were added by PR E (bcc-trust
`513d998e`) through an idempotent `ALTER`, not a `CREATE TABLE` change.

⚠⚠⚠ **`scripts/schema-drift-guard.php` IS BLIND TO THESE TWO COLUMNS.** Its
static mode diffs `CREATE TABLE` declarations and index tuples against this
document. PR E adds no table and no index, so the guard has nothing to compare
and **passes whether or not this row is correct**. That is not a false green in
the guard's own terms — it is outside what the guard checks — but it does mean
this inventory row is maintained by hand and by review only. Treat an edit to
`bcc_onchain_metadata_state_columns()` in
`includes/database/schema-collections.php` as requiring a matching edit here,
because nothing automated will say so.

The rejected alternative was inferring state from NULLs plus `fetched_at`. That
conflates "this collection has no image" with "we could not read it", and
`fetched_at` cannot rescue the distinction because any holdings write bumps it.

**Migration properties:** its own advisory lock; an `INFORMATION_SCHEMA` probe
per column that **aborts rather than `ALTER`s** when unreadable; `=== false` checked on `wpdb::query()` because a
successful DDL returns `0`; a re-verify after each `ALTER`; idempotent across
repeated loads; existing rows and legacy `source` values untouched.

Existing rows start at the column defaults: `metadata_state = unavailable` and
`metadata_checked_at` NULL.

##### The description is not published, even when approved (DECISION 17)

PR E added the admin review interface on Verify Collections — the text, its
provider, its state, and Approve/Reject controls while `pending`. **That screen
is the only reader.** There is no public REST field, no view-model field and no
serializer that carries `chain_description`, and
`CollectionRepository::findApprovedChainDescription()` has **no production
caller at all**, which is the design rather than an oversight. `approved`
records that an administrator read that exact text and accepted it; it confers
no right to display it. A public reader requires an explicitly authorized
contract change and is not to be built merely to stop the field looking unused.

##### Community-focused collection metadata (PR 7)

**BCC is a community and trust platform, not a marketplace analytics
platform.** PR 7 makes that physical rather than aspirational.

⚠ **The market columns are retired, not merely unused.** No fetcher, service
or writer populates `floor_price`, `floor_currency`, `unique_holders`,
`total_volume`, `listed_percentage` or `royalty_percentage` any more;
`CollectionRepository::applyEnrichment()` no longer even READS a caller's
`floor_price`, and a bounded idempotent migration NULLs the values already
stored. The columns stay physically present ONLY because callers outside this
repository still select them and a caller-safe `DROP` has not been proven —
see the frontend-coordination note below. A realistic marketplace payload is
stripped at the PARSER boundary by
`CollectionMetadataRules::stripMarketFields()`, so a price is gone before any
writer could see it, and the suite asserts exactly that with a positive
control.

**Collection SIZE is allowed** because it describes the collection rather than
its market performance. That is the whole distinction: how many items exist is
a fact about the thing; what they sell for is not BCC's business.

###### What is captured, per chain — and what is NOT

| | name | symbol | size | description | image |
|---|---|---|---|---|---|
| Cosmos / CW-721 | yes | yes | **no** | yes¹ | yes¹ |
| EVM | yes | yes | yes | no | yes |
| Solana | yes² | yes² | **no** | no | no |

¹ From `get_collection_info_and_extension` only, which many CW-721s do not
implement. Absence is normal and is never a reason to ask again.

² From the COLLECTION-level grouping metadata only — never from an arbitrary
member token, a name similarity or a marketplace symbol.

⚠ **`total_supply` is NULL on both Cosmos and Solana. This is an
owner-accepted outcome (2026-09-03), and it CORRECTS AN EARLIER ASSUMPTION.**

* **Solana** would require paginating every asset in the collection — an
  unbounded provider loop.
* **Cosmos** looked free, because `num_tokens` is part of the CW-721 base
  spec. It is not. `CosmwasmClassifier` probes `num_tokens` during
  CLASSIFICATION, **discards the count**, and runs per CODE FAMILY — a
  different pass from the per-contract emission where a collection row is
  written. Reading a size at emission would therefore mean a NEW request per
  contract, and PR 7 adds none.

The earlier design note claimed the Cosmos count was free at the
collection-emission boundary. **That was wrong**, and it is recorded here so it
is not re-derived: filling it would mean adding a provider request per
contract, and PR 7 adds none.

An unknown count stays unknown. It never becomes 0, it never becomes a guess,
and no request is added to go and find it. EVM captures a validated
`totalSupply` only when it is already present in the metadata response — with
strict overflow and malformed-value rejection either way, so an out-of-range
count is refused rather than clamped.

###### Zero additional provider requests

Everything captured comes out of a response the discovery path already
fetched. `fetchContractInfo()` was already calling
`contract_info` → `get_collection_info_and_extension` and throwing the
description and image away; EVM's `getContractMetadata` already carried symbol
and `totalSupply`. Call-count tests pin this.

⚠ The `wp_cache` key for the CW-721 contract-info response was bumped to
`cw721_contract_info_v2_`. The old entry stored only `name` and `symbol`, and
the cache guard tested only those two keys — so a pre-PR-7 entry would satisfy
it and return a shape with no description, which reads as "this collection has
none" rather than "not fetched yet".

###### Two descriptions, deliberately

`chain_description` describes the NFT COLLECTION. It is imported from metadata
a contract author controls, so it is **untrusted evidence**: it lands as
`pending`, is never publicly serialized, and becomes public only when an
administrator approves it (POST + nonce + explicit administrator identity +
`manage_options` + a checked audit). If a later scan finds DIFFERENT text the
state resets to `pending`, because new text must not inherit the approval of
text nobody read. Re-importing IDENTICAL text is a no-op, so a rejected
description is not re-queued on every scan.

**Community About** is something else entirely: the PeepSo community
biography, written by community managers, whose provisioning default is
`On-chain verified holders of {name}. Auto-managed.` A scan may never write
it. The separation is structural — the collection description lives on this
row and the biography on the PeepSo group — and the suite proves it with a
whole-row fingerprint plus a structural assertion that the importer has no
path to a post, a group or PeepSo at all.

###### The empty-image normalization

`COALESCE(image_url, %s)` replaces NULL and leaves `''` exactly as it was, so
a row holding an empty string could never receive an image no matter how often anything ran. A bounded idempotent migration
normalizes `image_url = ''` to SQL NULL, and every writer now treats `''` and
NULL as the SAME absence. This is what makes the column fillable again; it is
not cosmetic.

⚠ **The five-minute enrichment query was NOT broadened.**
`findPendingEnrichment()` still selects only `collection_name IS NULL`.
Widening it to "name OR image OR description missing" would turn a cron into a
permanent provider loop against every row that legitimately has no image. New
metadata capture is tied to the explicit administrator-requested scan instead.

###### Marketplace research link — owner-approved policy

`marketplace_url` holds ONE administrator-approved research link. The host
allowlist is an explicit **security policy ratified by the product owner on
2026-09-03**, keyed by CHAIN FAMILY:

| chain family | approved hosts |
|---|---|
| `evm` | `opensea.io` |
| `cosmos` | `stargaze.zone` |
| `solana` | `magiceden.io`, `magiceden.us` |

⚠ **This is a policy, not an inference.** An earlier draft shipped the list
EMPTY on purpose, because no ratification existed and an allowlist nobody
approved is not a control. The hosts appearing in `GroupsDiscoveryEndpoint`'s
per-chain TEMPLATE map serve a different, pre-existing link BUILDER and were
deliberately not promoted.

⚠ **The pairing is per family, and the gaps are deliberate.** Magic Eden is
NOT approved for EVM and OpenSea is NOT approved for Solana in this first
version, even though both marketplaces operate on those chains. Validation
therefore takes the chain family as an argument — there is no signature that
validates a URL without naming the chain, because validating against the union
of all approved hosts would grant exactly the pairings the owner withheld.

⚠ **`www.stargaze.zone` is not an approved hostname.** The canonical host is
`stargaze.zone`; a `www.` variant is a different hostname under exact matching,
and admitting it starts the subdomain erosion the list exists to prevent. An
administrator-facing CANDIDATE is normalized to the canonical host instead, and
that normalization only folds `www.` when the remainder is already approved —
`www.evil.com` is returned untouched and still refused.

Everything else the boundary enforces: HTTPS only; parsed scheme and host,
never a substring test; exact case-folded hostname membership; trailing dot
folded (same host) but percent-encoded and non-`[a-z0-9.-]` hosts refused
outright rather than decoded; credentials and explicit ports refused;
fragment and tracking/affiliate parameters stripped by REBUILDING the URL from
parsed components. No API hosts, help centres, creator or studio portals. No
search-results fallback and no name- or symbol-derived construction — the
link is omitted when an exact destination is unavailable.

Nothing becomes public until an administrator confirms the exact destination
(POST + nonce + explicit administrator identity + `manage_options` + checked
audit). Public presentation, for the separate frontend agent: label
`Research on marketplace`, a DYOR notice, `rel="noopener noreferrer nofollow"`,
never `Buy now`, and never any price, sale or market figure beside it.

###### Discovery still decides nothing

A scan discovers candidates. It does not verify a collection, mark a scam,
provision a community, change a gate, admit a member, enable a capability,
alter trust or ranking, or resolve an unresolved alias. Discovered rows land
on the schema default `is_verified = 0` and stay in the existing administrator
review workflow.

###### Which chains get an NFT Scan control (PR 7.1)

**`wp_bcc_chains.bcc_supports_nft_collections` is the owner-controlled
statement that BCC currently offers NFT discovery on a chain**, and it is the
FIRST question the eligibility decision asks — before the per-chain opt-in and
before the environment allowlist. Chains without it get no Scan control at
all, not a disabled one: a validator-only chain is not a chain waiting for a
toggle, and a greyed-out button invites a support ticket asking why it cannot
be enabled. A forged POST for such a chain is refused server-side.

Because support is asked first, **no capability row and no allowlist entry can
make an unsupported chain scannable** — those inputs are never reached. The
allowlist can only ever NARROW.

Current product intent, as data rather than code:

| chain | NFT support | why |
|---|---|---|
| Cosmos Hub | on | the migrated Stargaze collections live here; Stargaze remains the MARKETPLACE, Cosmos Hub is the on-chain identity |
| Injective | on | supported |
| every other Cosmos chain | off | Osmosis, Akash, Juno, Jackal and Cronos POS are validator-only in BCC today |

⚠ **Nothing about that table is hardcoded.** It is the state of one column, so
enabling a chain when it develops an NFT ecosystem is an administrator toggle,
not a deploy — and a test forbids any chain id, slug or name appearing in the
eligibility logic. A healthy CosmWasm endpoint is NOT evidence of support:
Jackal answers `/cosmwasm/wasm/v1/code` with a real code list and is still off.

###### The environment switches are separate gates, and mode-scoped

**Neither switch arms anything, and there is no longer anything to arm.** The
2026-09-18 scanner freeze (bcc-trust #261) made `ScannerFreeze::frozen()` a
hard-coded `true` that refused every discovery entry point ahead of these
constants. S4 then withdrew those entry points and **S8 deleted the class**, so
there is no flag left to consult and no engine for either constant to start.
They are described here as retained mechanism, not as an available control.
The "SCHEDULED engine" referred to below is gone in its own right: the four
`bcc_cosmwasm_*` hooks were retired in 2026-08, before the freeze — see
[cron-registry.md](cron-registry.md).

`BCC_COSMWASM_DISCOVERY_ENABLED` armed the SCHEDULED engine;
`BCC_COSMWASM_BACKFILL_ENABLED` arms the HISTORICAL walk. Undefined means
disabled for both. They are NOT the same thing as the per-chain opt-in, and
they are consulted **by scan mode**: only the historical pass reads them, so a
supervised incremental run is not withheld by a switch its executor never
reads. A chain that has never been walked always resolves to historical, so on
a fresh chain the backfill switch is the one that decides.

###### A successful pass is not a completed chain scan (PR 7.2)

⚠ **THIS IS A THIRD OUTCOME, AND THE 2026-09-04 COSMOS HUB CANARY IS THE
WORKED EXAMPLE.** That run was `succeeded`, `partial = 0`, stop reason
`pass_completed`, 48 of 50 requests in 17 seconds (the budget was 50 then;
PR 7.5 halved it to 25), 0 collections emitted.
Every value is true of the pass. Read together they say the scan finished
and found nothing. It had classified **5 of 737** contract families.

Two different questions, two answers, never conflated:

| | question | owner | canary answer |
|---|---|---|---|
| **pass outcome** | did this one bounded run execute? | the run row — `status`, `partial`, `stop_reason` | **yes** |
| **scan completeness** | is every discovered family classified? | derived from `wp_bcc_cosmwasm_code_families` + the checkpoint | **no** |

`partial` is unchanged and remains a property of ONE executor pass. It was
not overloaded with a second meaning; completeness is a separate derived
read (`DiscoveryScanProgress`), because a field with two conflicting
meanings is how this became confusing in the first place.

**A chain scan is complete only when BOTH hold:**

1. code enumeration is complete, AND
2. no unvisited or requeueable classification work remains.

It must **never** become true merely because the code cursor reached the
end, `cw_backfill_completed_at` is populated, the checkpoint says
`backfilled`, one bounded pass succeeded, zero collections were emitted, or
the run's `partial` is zero. Each of those was true on 2026-09-04 while 732
families had never been looked at.

⚠ **`inconclusive` with a NULL `classification_reason` and a NULL
`classified_at` is the creation-time DEFAULT — "not looked at yet", not a
verdict.** Enumeration writes it. Treating it as settled is the single
mistake that turns an unexamined chain into a finished one. Only
`not_cw721` is a terminal negative.

**Remaining work is derived, never stored.** There is no progress table and
no counter column — either would be a second copy of a number the families
table already holds. The count uses the same predicate
`findPendingClassification()` uses, so the figure an operator sees is the
figure the next pass will claim.

**Progress reads fail CLOSED.** If a count cannot run the answer is
`unknown` — never zero-remaining, never complete, and never an SQL error on
screen. The worker's own count deliberately still fails open (an exception
mid-tick is worse than a skipped tick there); the operator surface uses
`…OrThrow` siblings sharing one prepared-SQL builder.

**Resuming.** After a bounded pass the administrator sees `Continue scan`,
not `Start over`: the next request resumes from the pending queue and does
not restart enumeration. Each click runs one more bounded pass. Nothing
continues automatically — the maintenance cron may recover or dispatch a
run an administrator already created, never create the next one.

###### An unexecuted scan is not a successful zero

Two outcomes must never look alike:

- **Nothing ran** — product support off, the engine disabled, the chain not
  opted in, or the configuration changed between queueing and execution. The
  run is terminal `failed` with a bounded code NAMING the blocker, zero
  provider calls, and no collection counts.
- **A genuine empty result** — a provider was asked a valid
  collection-discovery question and returned nothing. That is `succeeded` with
  zero discoveries.

⚠ The historical failure was not that a disabled engine reported success — the
PR 7A status split already refused to call a non-running pass a success. It was
that the refusal could not be ATTRIBUTED: `chain_refused_to_prepare` was also
what a pause, an open circuit breaker and a missing driver produced, so an
operator who had just enabled a chain had no way to learn a global switch was
off, and "this chain has no NFTs" was the cheapest wrong conclusion available.

⚠ **PR 7.6 removed the breaker from that list.** An open provider circuit now
stops a session as **`provider_circuit_open`**, and the operator is told three
things: the connection was paused for safety, **no unresolved family was
declared negative because of it**, and to wait rather than press Continue
again — which only spends a chunk against a pause that has to elapse on its
own. `chain_refused_to_prepare` now means pause, unsupported or no driver, and
nothing else. The CLI exit code is deliberately unchanged (6): those codes are
a scripting contract, and the distinction is carried in the stop reason.

⚠ **An enumeration failure now leaves a bounded trace.** The code-tail path
incremented the breaker and recorded nothing at all, so when chain 8's circuit
opened after eight consecutive failures in 23 seconds, `cw_last_error` was
NULL and the audit could not establish what had failed. That column now holds
one token from a fixed vocabulary — `rate_limited`, `http_5xx`, `transport`,
`malformed_json`, `unexpected_response` — derived from the classifier's error
kind and the HTTP status. It never holds a response body, a header, a URL, an
exception message or any contract-chosen prose, and it is still cleared by the
next successful enumeration. `timeout` and `dns` exist in the vocabulary but
are never emitted: WordPress collapses both into one `WP_Error`, and guessing
between them would be exactly the fabricated diagnosis this replaces.

⚠⚠ **PR 7.6 INSTRUMENTED THE CODE LISTING AND MISSED THE CONTRACT LISTING —
PR 7.7 CLOSES IT.** The paragraph above was written from the code walk, and a
staging canary on 2026-09-09 proved it incomplete: one authorized Cosmos Hub
session opened chain 8's breaker again after **eight failures in a ten-second
window**, and `cw_last_error` was **NULL a second time**. The failing requests
were on `/cosmwasm/wasm/v1/code/{id}/contracts`, which has three call sites —
the classification sample, the forward walk and the reverse tail — and had a
telemetry hook on none of them while charging the same chain-wide breaker.
They could only be identified by elimination, and the HTTP status had to be
reported as **unknown**. All three now read through one seam that records on a
provider fault and clears on a confirmed success.

**Which outcomes are recorded, and which are answers.** `ApiRetry` charges the
breaker on exactly three things: **429**, **HTTP ≥ 500** where no
`application_error` opt-in claims it, and a **`WP_Error`**. The recording gate
is a deliberate SUPERSET of that rule, so **every outcome that charges the
breaker leaves a token**:

| outcome | token | charges the breaker |
|---|---|---|
| HTTP 429 | `rate_limited` | yes |
| HTTP ≥ 500, including 501 | `http_5xx` | yes |
| wire failure (`WP_Error`) | `transport` | yes |
| HTTP 200, unreadable body | `malformed_json` | no — `ApiRetry` saw a 2xx |

⚠ **A NON-429 4xx IS AN ANSWER, NOT A FAULT, AND IS NOT RECORDED.** `ApiRetry`
neither retries nor charges for it — "code bug, not provider load", a rule
written after the Stargaze unpadded-base64 regression burned fifty calls in
seconds. Nor is the local invalid-code-id guard, which returns a failure
without contacting anyone; nor `query_unsupported`, which is a contract's own
refusal and belongs to classification. **`unexpected_response` is therefore
never emitted by the contract-listing path** — every outcome that would name it
is one of those exclusions. That is a decision, and a test fails if a future
change makes the token reachable without it being revisited.

⚠ **501 is NOT excluded on the contract path, though it is on the code path.**
There `isUnsupportedChainError()` turns "this chain has no wasm module" into
the durable `unsupported` state and a token would fight that state machine.
The contract path has no state machine to fight, and a 501 is a 5xx that
charges the breaker — excluding it would leave a breaker-charging failure with
`cw_last_error` NULL, which is this defect's exact shape. (It charged **four**
times when this was written; since #263 an exhausted 5xx sequence charges
**once**. The reasoning is unaffected — what matters is that it charges at
all.)

⚠ **THIS IS TELEMETRY, NOT A SECOND CHARGE.** No breaker charge is added
anywhere: `ApiRetry` already charges from inside the transport, and a second
one would silently make a failing contract page cost more than it costs today
on a breaker keyed by chain id alone and shared by discovery, enrichment,
chain refresh and the EVM indexer. Retry accounting is **measured** by PR 7.7
and unchanged *by PR 7.7* — at that time one failing request charged **four**
times, so **two** opened a threshold-five breaker. ⚠ **That is no longer
current**: since #263 one failing request charges **once**, so **five** are
needed. The point this paragraph makes — that telemetry must not add a second
charge — holds under either rule. `CosmwasmClassifier::VERSION` stays at
**2**, and no schema changes: the same column and the same value object.

⚠ **`fetchContractCodeId()` REMAINS UNINSTRUMENTED, DELIBERATELY.** It is the
monthly migration check — a point lookup, not an enumeration — and it charges
the breaker but returns `?int` with no error shape, so recording from it means
changing its signature. Recorded here as a known gap rather than left for the
next canary to rediscover.

Readiness is re-asked immediately before provider work, because configuration
is not frozen onto a queued run — and it is re-judged against the mode FROZEN
on the run row, so a backfill completing mid-wait cannot re-classify a run onto
a path whose switch was never consulted for it.

###### Discovery runs are administrator-created, always — and now no one can create one

⛔ **Since the 2026-09-18 scanner freeze (bcc-trust #261), no administrator and
no cron job can start, resume, retry or cancel a discovery run.** The three
scan-request admin-post routes are frozen, `bcc_discovery_run_maintenance` is
still scheduled every five minutes but its tick returns zero counts before
touching anything, and `bcc_discovery_run_execute` is still bound but its
callback refuses **before claiming or otherwise mutating the run**. Both
retained hooks are documented in [cron-registry.md](cron-registry.md). The
rule below still describes the design; it is simply no longer reachable.

Cron may claim, continue, retry or recover a run an administrator created. It
may never choose a chain and invent one. `bcc_discovery_run_maintenance` acts
only on existing ledger rows; `bcc_discovery_run_execute` is a single event
dispatched per administrator-created run and is never scheduled. The five
former automatic discovery hooks are retired with no handler, and as of
2026-09-03 so is `bcc_nft_enrichment_tick` — the last recurring hook that could
reach an NFT provider with nobody behind it.


##### Community provisioning (PR 6)

**Verification is necessary for a holder community, and never sufficient.**

Before PR 6, `is_verified = 1` did double duty: it was both the eligibility
predicate for a community and the authorization to create one. The daily
`bcc_gated_group_provision` sweep enumerated
`CollectionRepository::listVerified()`, and that enumeration *was* the
decision — so ticking Verify produced a live PeepSo community within ~24h with
no second approval (bcc-trust#215). The four columns above separate the two.

`provisioning_state` — a closed set with a closed transition table
(`app/Domain/Onchain/ValueObjects/ProvisioningState.php`):

| State | Meaning | May become |
|---|---|---|
| `none` | nobody has asked | `requested` |
| `requested` | an administrator explicitly asked | `provisioned`, `failed`, `requested` (idempotent), `none` (verification removed) |
| `provisioned` | a live, gated community exists | `provisioned` only |
| `failed` | an attempt was refused or failed; retryable and visible | `requested` (retry), `none` (verification removed) |

Two asymmetries are deliberate and enforced at the SQL level, not by
convention:

- **`provisioned` is terminal.** Removing verification withdraws a *pending*
  request and never touches an existing community — the community, its
  members and its gate metadata all survive. `withdrawPendingProvisioning()`
  names only `requested` and `failed` in its `WHERE` clause, so `provisioned`
  is unreachable from that path whatever a caller passes.
- **A retry always goes through `requested`.** There is no `failed →
  provisioned` edge, so a second attempt is always preceded by recorded
  intent.

`provisioning_requested_by` exists because the cron reads the ROW, not the
audit log. Without it, "authorized by administrator N" could only reach
provision time through a query back into `wp_bcc_trust_activity`. It is also
what replaces the previous lowest-user-id guess: the community's PeepSo owner
is now the administrator who requested it, and provisioning fails closed if
that account no longer resolves or no longer holds `manage_options`.

`provisioning_failure_code` is a bounded vocabulary
(`ProvisioningFailureCode`), NOT a message: `peepso_absent`, `no_admin_owner`,
`group_create_failed`, `gate_write_refused`, `identity_unresolved`,
`awaiting_metadata`, `not_verified`, `owner_unresolved`, `standard_unsupported`. bcc-trust#215
proposed `provisioning_last_error VARCHAR(255)`; that was rejected because a
durable free-text column is where provider prose and exception messages
eventually land — the channel the PR 5b audit work removed. Exception detail
stays in the short-retention file log, correlated by the audit row.

The first three codes mirror bcc-core's canonical `gated_group_provision`
DegradationMetrics events exactly. **PR 6 adds no fourth event**: a new one
would require bcc-core, `pattern-registry.md` and `GOLDEN_PATHS.md` to change
together, and `subsystem-count-guard.php` would hold umbrella CI red until all
three landed. The new failure modes are carried by this column instead.

`idx_provisioning_state_id (provisioning_state, id)` serves the queue query
`WHERE provisioning_state = ? AND id > ? ORDER BY id ASC LIMIT ?` — equality,
cursor range and ordering from one index, with no filesort. A state-only index
would satisfy the equality and then sort.

###### Migration and backfill

Additive, idempotent, fail-closed, probe-driven, and resumable after every
step. It drops nothing, does not touch `canonical_identifier` or
`is_verified`, creates no community and enables no capability.

- Collections that ALREADY have a live community (a published `peepso-group`
  post carrying `_bcc_group_kind = 'holders'` and `_bcc_gate_collection_id`)
  are marked `provisioned`. A draft or trashed group is not a community and
  does not count.
- **Everything else stays `none`, including every already-verified row.**
  Pre-existing verification must not be retro-read as authorization; that is
  the entire point of the change. The accepted consequence, stated rather than
  hidden: a verified-but-unprovisioned collection simply stops being
  auto-provisioned until an operator asks.
- Backfilled rows keep `provisioning_requested_by = NULL`, because those
  communities predate the concept of a request and no administrator authorized
  them. Inventing a plausible one would fabricate an authorization that never
  happened. This is the only state that accepts a missing requester.
- The postcondition is a RELATIONSHIP, not a census: every row marked
  `provisioned` must have a live community. Asserting a fixed count would stop
  being true the first time anyone adds one.

###### What makes "resumable" true

Resumability is not a property of the migration on its own. `bcc-trust` runs
its installers behind a single option, `bcc_trust_schema_version`:

```
stored === computed  ->  do nothing
otherwise            ->  run every installer, then stamp
```

and `computed` is a content hash of the schema files. So if that stamp is
written after a migration that did **not** finish, nothing will ever bump the
version again — the files have not changed — and the "resumable" migration is
never retried. It would have been resumable only in the case where something
else happened to bump the version, which is not the case resumability is for.

The provisioning migration therefore **reports completion**, and the stamp is
conditional on it (`includes/database/schema-completion.php`). Declining to
stamp costs one extra installer pass per request until the underlying problem
clears; because every step is probe-guarded and idempotent, that pass is cheap
and safe, and it is the entire mechanism by which a partial migration heals
itself. Stamping a version the schema has not reached is the expensive
mistake: silent, permanent, and visible later only as a column that should
exist and does not.

Two consequences worth knowing before reading the code:

- **An unreadable probe is not an absent column.** `bcc_onchain_probe_count()`
  returns `null` — never `0` — when a `COUNT(*)` fails, because a `0` here
  means "the column is missing" and would send the migration to ALTER
  something that is already there, or report a schema complete that is not.
- **The stamp is re-read after it is written.** A stale persistent object
  cache makes `update_option()` succeed while `get_option()` keeps serving the
  old value; without the re-read the gate would report the version advanced,
  every request would keep finding `stored !== computed`, and the installer
  would run forever with nothing saying so.

Scope is deliberately narrow: only this migration reports completion. Every
historical installer keeps its existing void semantics and is unchanged.

###### A failure is durable, or it did not happen

A `failed` row is a statement about a person's request and is the state an
operator is most likely to have to explain, so the state transition and its
audit row commit **in one transaction** via `AuditLogger::logChecked()` — not
the unchecked `log()`, which returns `void` and still writes a row when its
`$meta` could not be encoded. If the record cannot be committed, the
transition rolls back and the collection stays `requested`: as far as anything
durable is concerned the attempt never happened, and the queue will try again.

Callers are told which of three things occurred — the failure is on the record,
the record could not be committed, or there was nothing to record — because
the middle one is a data-loss window and the other two are ordinary outcomes.
A boolean would collapse them.

The same rule governs reads. `wpdb::get_results()` hands back an empty array
for a **failed** query exactly as it does for a genuine no-rows result, so the
provisioning reads return an explicit availability flag alongside their data.
An unreadable queue is never reported as a drained one, and an unreadable row
is never reported as a missing collection: no community is created, no state
is written and no audit row is logged on the strength of an answer that was
never received. These are operational faults, not facts about a collection, so
they never reach `provisioning_failure_code` — marking a healthy row `failed`
because the database hiccupped would need a human to notice and undo it.

**Rollback is code-only.** Reverting the sweep to `listVerified()` restores the
previous behaviour with the four columns simply unread; dropping them is safe
but unnecessary, and no data is destroyed at any point.

##### Collection identity (PR 5a — TRANSITIONAL)

A collection's identity is its contract or mint — never its name, symbol or
marketplace alias. Comparison is chain-aware, so one shared service
(`app/Domain/Onchain/Support/NftCollectionIdentifier.php`) owns the rule and
every reader and writer goes through it:

| chain_type | canonical form |
|---|---|
| `evm` | strict `0x` + 40 hex, lowercased (EIP-55 case is a checksum, not identity) |
| `cosmos` | strict bech32 decode via bcc-core's `BCC\Core\Crypto\Bech32` (checksum, case, length and padding: only the canonical spelling), lowercased |
| `solana` | base58 **decoding to exactly 32 bytes**, encoded text preserved byte-for-byte — **never folded** |
| `near`, `thorchain`, `polkadot`, `utxo`, unknown | **refused** — no identity rule, fail closed |

`canonical_identifier` is `utf8mb4_bin` (case-SENSITIVE) so two Solana mints
differing only by letter case are two different collections. The collation is
declared explicitly, never inherited: the table default is
`utf8mb4_unicode_520_ci`, which would silently fold case.

A Solana identifier is **decoded**, not pattern-matched: a 32–44 character
base58 string is not necessarily a key (`str_repeat('a',32)` decodes to 24
bytes, `str_repeat('a',44)` to 33). The decoder is
`app/Domain/Onchain/Support/Base58.php` — pure PHP, no extension dependency.
An Ed25519 on-curve check is deliberately **not** applied, because
program-derived addresses are chosen to be off-curve.

**`NULL` means "legacy identity unresolved", NOT "safe canonical identity."**
Rows predating PR 5a may hold a Magic Eden `symbol` (e.g. `mad_lads`) rather
than a mint. The service cannot canonicalise a symbol, so those rows keep
`canonical_identifier = NULL` and are quarantined for PR 5b. They remain
present, verified and community-linked, reachable only through the explicitly
named `CollectionRepository::findLegacyByChainContractInsensitive()`; strict
canonical lookup refuses them and never silently falls back.

> How many such rows an environment holds is not maintained here: count them
> there before PR 5b.

**Both unique keys are present on purpose, and this is the transitional state.**
`uq_chain_contract` is case-INSENSITIVE and therefore strictly stronger than
`uq_chain_canonical` for every family, so it remains the binding constraint:
**the schema does not yet permit case-distinct Solana rows in this table.**
It is kept because (a) MySQL exempts NULLs from a unique key, so
`uq_chain_canonical` alone would leave every NULL-canonical legacy row with no
uniqueness constraint at all, and (b) all four `INSERT … ON DUPLICATE KEY UPDATE` writers
in `CollectionRepository` resolve their conflict against it. PR 5b resolves the
legacy aliases, then drops `uq_chain_contract` and makes the column `NOT NULL`.

The migration lives in `includes/database/schema-collections.php` beside the
`CREATE TABLE` it amends — deliberately, because `scripts/schema-drift-guard.php`
treats the first file declaring a table as the authority on its index set, and a
separate `schema-collections-canonical.php` sorts earlier in the glob.

#### wp_bcc_onchain_collection_pieces
Individual NFT pieces within a collection (TTL).
- id · bigint unsigned · NO · PK auto
- chain_id · bigint unsigned · NO · K
- contract_address · varchar(128) · NO
- token_id · varchar(255) · NO
- name · varchar(255) · YES; description · text · YES
- image_url / image_url_thumb · text · YES
- attributes_json · longtext · YES
- fetched_at · datetime · NO; expires_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uniq_chain_contract_token (chain_id,contract_address,token_id) [uq]; idx_chain_expires (chain_id,expires_at)

#### wp_bcc_onchain_validators
Validator registry + enrichment (Cosmos/etc.).
- id · bigint unsigned · NO · PK auto
- wallet_link_id · bigint unsigned · YES · K
- operator_address · varchar(128) · NO · K
- chain_id · bigint unsigned · NO · K
- moniker · varchar(200) · YES
- status · varchar(20) · NO · K
- commission_rate · decimal(5,2) · YES
- commission_read_at · datetime · YES — NEAR only: when the staking pool last answered the fee read (UTC), whether or not its answer could be read. Moved only by `ValidatorRepository::enrichByOperator()` when `NearFetcher` reports an answer; a rate limit, server error or timeout leaves it. It orders the next fee reads, NULL first.
- total_stake / self_stake · decimal(30,8) · YES
- delegator_count · int unsigned · YES
- delegator_count_at · datetime · YES — when `delegator_count` was last READ successfully from the chain (UTC). Moved only by `ValidatorRepository::enrichByOperator()` / `upsert()` when the Cosmos fetcher reports a successful read; never by the index sweep, never by a skipped or failed read. NULL means due. `CosmosFetcher::enrich_validator()` ages the count from this, not from `fetched_at`, which every enrichment and the index sweep re-stamp.
- uptime_30d · decimal(5,2) · YES — there is no `governance_participation` column, and no CREATE TABLE in bcc-trust's history has ever declared one. Two display paths used to read it as an always-absent property; bcc-trust `8221d3c` (M1.5) removed them, and nothing references it now
- uptime_at · datetime · YES — when the Cosmos signing figure was last measured (UTC). Moved only when the window and the signing record were both read; NULL means due, and no Cosmos figure is served. `CosmosFetcher::enrich_validator()` ages the figure from this, not from `fetched_at`.
- uptime_window_blocks · int unsigned · YES — Cosmos only: the number of blocks `uptime_30d` covers (the chain's `signed_blocks_window`, or fewer while the counter has not covered one).
- uptime_missed_blocks · int unsigned · YES — Cosmos only: blocks missed among them.
- jailed_count · int unsigned · YES
- voting_power_rank · int unsigned · YES · K
- fetched_at · datetime · NO; expires_at · datetime · NO
- last_enriched_at / next_enrichment_at(K) / retry_after · datetime · YES
- enrichment_attempts · tinyint unsigned · NO
- identity · varchar(64) · YES
- vote_account · varchar(64) · YES — Solana only: the validator's vote account (`votePubkey` from `getVoteAccounts`), written by the index run (`SolanaFetcher` → `ValidatorRepository::bulkUpsert`). It is what makes a Solana validator the same one (`SolanaRowDecision`). On a validator with a page, a claim or a linked wallet, a stored value is never cleared or replaced because its identity address names another account; a row with none of these takes the new one when its own is gone from the list and no other row has the new one. NULL on other chains, and on a row that never had one. A Solana claim reads the validator's authorities from it (F-550)
- logo_url / logo_source_ref · varchar(2048) · YES — the locally stored automatic logo and the source it came from. With no logo stored, `logo_source_ref` can be the source last tried (an address, or `keybase:<username>`), or `removed-by-staff` for a logo staff took down, which nothing fetches again until it is allowed (Chains ▸ Validator logos)
- logo_checked_at · datetime · YES
- last_indexed_at · datetime · YES — the start of the last CLEAN validator-index run that returned this row (`ChainRefreshService` → `ValidatorRepository::markIndexed`, which runs only after a fetch passes partial-fetch detection). NULL until a clean run returns the row. Each chain's last three clean-run instants live in the option `bcc_onchain_validator_clean_runs`; a row stored as `active` whose `last_indexed_at` is older than its chain's second most recent clean run reads status `unknown` to members (`ValidatorStatusProjection`; a stored `jailed` or `inactive` is never judged this way, and reads `unknown` only when the chain's data is stale). Nothing is written to `status`, and the next clean run that returns the row restores it
- Indexes: PRIMARY (id) [uq]; uq_chain_operator (chain_id,operator_address) [uq]; wallet_link_id; operator_address; chain_id; status; voting_power_rank; expires_at; identity (the same-operator lookup on a validator page); idx_enrichment_schedule (next_enrichment_at,retry_after); idx_chain_last_indexed (chain_id,last_indexed_at)

#### wp_bcc_onchain_solana_votes
One row per Solana validator: what proves that its vote account is still the same one, and its open case if there is one. Public chain data only. A row without a stored history can't be claimed yet.
- validator_id · bigint unsigned · NO · PK — `wp_bcc_onchain_validators.id`
- vote_account · varchar(64) · YES — whose history this is
- epoch / credits · bigint unsigned · YES — the last finished epoch seen and the credit total at its end
- case_kind · varchar(20) · YES — `new_identity`, `identity_taken`, `history`, `other_vote`, `names_many`, `no_vote`; NULL without an open case
- case_state · varchar(12) · YES · K — `waiting` (its figures go on; the index run gives a proven `new_identity` its address, everything else is for staff), `suspected` (two services are asked), `held` (it takes nothing)
- seen_identity / seen_vote · varchar(64) · YES — what the validator list showed for the case
- case_since(K) / unclear_since / checked_at · datetime · YES — UTC
- keep_name · tinyint(1) · NO — the stored name stays until the new identity publishes one
- Indexes: PRIMARY (validator_id) [uq]; idx_case (case_state,case_since)

#### wp_bcc_onchain_former_addresses
One row for each time a stored validator got a new operator address: the address it had until then. The present one is in `wp_bcc_onchain_validators` only. Written in the transaction that changes the address (`SolanaIdentityChange`), and kept for good. Public chain data only.
- validator_id · bigint unsigned · NO · PK — `wp_bcc_onchain_validators.id`
- address · varchar(128) · NO · PK, K
- changed_at · datetime · NO · PK — UTC
- chain_id · bigint unsigned · NO · K
- changed_by · varchar(8) · NO — `staff` (the button) or `run` (the validator index)
- Indexes: PRIMARY (validator_id,address,changed_at) [uq]; idx_chain_address (chain_id,address)

#### wp_bcc_onchain_delegations
Per-wallet validator delegations (TTL).
- id · bigint unsigned · NO · PK auto
- wallet_link_id · bigint unsigned · NO · K
- chain_id · bigint unsigned · NO · K
- validator_address · varchar(128) · NO
- shares · decimal(40,18) · YES
- amount · decimal(30,8) · YES
- fetched_at · datetime · NO; expires_at · datetime · NO · K
- Indexes: PRIMARY (id) [uq]; uq_wallet_validator (wallet_link_id,validator_address) [uq]; chain_validator (chain_id,validator_address); wallet_link_id; expires_at

#### wp_bcc_nft_holdings
Confirmed NFT holdings per wallet link.
- id · bigint unsigned · NO · PK auto
- wallet_link_id · bigint unsigned · NO · K
- chain_id · bigint unsigned · NO · K
- contract_address · varchar(64) · NO
- token_id · varchar(128) · NO
- token_standard · varchar(16) · YES
- balance · int unsigned · NO
- metadata_status · tinyint unsigned · NO · K
- name · varchar(255) · YES
- image_url / metadata_uri · varchar(500) · YES
- collection_name · varchar(255) · YES
- last_seen_block · bigint unsigned · NO
- confirmed_at · datetime · NO; indexed_at · datetime · NO
- enriched_at · datetime · YES · K
- Indexes: PRIMARY (id) [uq]; uk_wallet_token (wallet_link_id,contract_address,token_id) [uq]; idx_wallet_chain (wallet_link_id,chain_id); idx_chain_contract (chain_id,contract_address); idx_metadata_status; idx_enriched_at

#### wp_bcc_nft_spam_contracts
NFT spam contract allow/deny rules.
- id · bigint unsigned · NO · PK auto
- chain_id · bigint unsigned · NO · K
- contract_address · varchar(64) · NO
- rule · varchar(10) · NO · K
- reason · varchar(255) · YES
- created_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uk_chain_contract (chain_id,contract_address) [uq]; idx_rule (rule)

#### wp_bcc_user_nft_selections
User-curated NFT showcase selections.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- wallet_link_id · bigint unsigned · NO · K
- chain_id · bigint unsigned · NO · K
- contract_address · varchar(128) · NO
- token_id · varchar(128) · NO
- collection_name / name · varchar(200) · YES
- image_url / metadata_uri · varchar(500) · YES
- token_standard · varchar(30) · YES
- display_order · int unsigned · NO
- added_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uq_user_token (user_id,chain_id,contract_address,token_id) [uq]; user_order (user_id,display_order); user_id; wallet_link_id; chain_id

#### wp_bcc_helius_seen_signatures
Solana Helius webhook dedup (seen signatures).
- signature · varchar(96) · NO · PK
- seen_at · datetime · NO · K
- Indexes: PRIMARY (signature) [uq]; idx_seen_at

#### wp_bcc_collection_signals
One row per (user, chain, contract): the user's declared stance on a discovered collection (`schema-collection-signals.php`, `CollectionSignalRepository`). A user holds exactly ONE stance per collection. It can be switched but not stacked, and the unique key enforces this. The row is kept after the user joins a live community, for the demand-tally history.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- chain_id · bigint unsigned · NO · K
- contract_address · varchar(128) · NO · K
- stance · varchar(10) · NO · K — `waitlist` ("give this collection a community and count me in", the airdrop-proof demand signal behind the Verify Collections queue) or `spam` ("airdropped junk", tallied for the soft-hide threshold and the admin queue's red-flag count)
- notified_at · datetime · YES — stamps the go-live bell, so provisioning re-runs cannot re-notify
- created_at / updated_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uq_user_collection (user_id,chain_id,contract_address) [uq]; collection_stance (chain_id,contract_address,stance); user_id (user_id)

#### wp_bcc_operator_profiles
One shared public branding record per validator-operator account: brand name, bio, links and logo (`schema-operator-profiles.php`, `OperatorProfileRepository`). Per-page overrides live in `wp_bcc_operator_profile_overrides`.
- user_id · bigint unsigned · NO · PK — the operator account
- brand_name · varchar(100) · NO — default `''`
- bio · text · NO
- website_url / x_url / discord_url / telegram_url / youtube_url · varchar(255) · NO — default `''`
- links · text · YES — the operator's own links as one JSON list of `{label, url}` (`OperatorLinkRules::toStore()`); NULL or `''` = none
- logo_attachment_id · bigint unsigned · YES — the logo's WP attachment id. Not overridable per page
- hidden_at · datetime · YES — when staff took this operator's profile off the public pages (UTC); NULL while it shows. No operator write changes it
- created_at · datetime · NO
- updated_at · datetime · NO · K
- Indexes: PRIMARY (user_id) [uq]; idx_updated_at (updated_at)

#### wp_bcc_operator_profile_overrides
Optional per-validator-page overrides of `wp_bcc_operator_profiles` (same schema file and repository). Every branding field is nullable, and **NULL inherits** the operator's shared value.
- page_id · bigint unsigned · NO · PK — the validator page the override applies to
- user_id · bigint unsigned · NO · K — the operator account
- brand_name · varchar(100) · YES
- bio · text · YES
- website_url / x_url / discord_url / telegram_url / youtube_url · varchar(255) · YES
- links · text · YES — as in `wp_bcc_operator_profiles`; NULL inherits, `''` = none on this page
- created_at / updated_at · datetime · NO
- Indexes: PRIMARY (page_id) [uq]; idx_user_page (user_id,page_id)

#### wp_bcc_validator_msg_activation
Validator-messaging first-activation record (`schema-validator-msg-activation.php`). There is one row per validator page, created atomically the FIRST time the page gains a verified operator claim. The pre-claim backlog belongs to this activation alone. A later claim transfer never replays it, and a previously activated page that is currently unclaimed does not reopen the first-claim queue. All timestamps are UTC.
- id · bigint unsigned · NO · PK auto
- page_id · bigint unsigned · NO · UQ
- entity_id · bigint unsigned · NO — the claimed validator
- first_operator_user_id · bigint unsigned · NO
- first_activated_at · datetime · NO
- backlog_status · varchar(16) · NO · K — `scheduled` → `running` → `completed` | `failed` (the vmq sweep's recovery pass may return `failed` to `running`)
- backlog_started_at / backlog_completed_at · datetime · YES
- last_error_code · varchar(40) · YES — a CODE only: never a message body, never free text
- sweep_attempts · int unsigned · NO
- updated_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uq_page (page_id) [uq]; idx_backlog_status (backlog_status)

#### wp_bcc_validator_msg_queue
Validator-messaging pre-claim queue (`schema-validator-msg-queue.php`, `ValidatorMsgQueueRepository`): messages to a validator page that has never had a verified operator. Rows are durable. An accepted message is never silently deleted and never expires. It leaves the queue only by being delivered, suppressed with a `reason_code`, or parked as `failed_terminal`. **PRIVACY: `body` lives here and, after delivery, in the PeepSo message post. It never goes into logs, metrics, audit meta or error text.** All timestamps are UTC.
- id · bigint unsigned · NO · PK auto
- page_id · bigint unsigned · NO · K
- sender_user_id · bigint unsigned · NO · K
- body · text · NO
- created_at · datetime · NO · K
- status · varchar(16) · NO · K — `queued` | `processing` | `delivered` | `retryable` | `suppressed` | `failed_terminal`. The three terminal states are `delivered`, `suppressed` and `failed_terminal`
- lease_token · char(36) · YES; lease_expires_at · datetime · YES · K — a worker leases a row with one atomic UPDATE, and every later write on that row carries the token. The sweep returns an expired lease to `retryable`, so rows never stick in `processing`
- attempt_count · int unsigned · NO; next_retry_at · datetime · YES · K
- resolved_operator_user_id / delivered_conversation_id / delivered_message_id · bigint unsigned · YES
- delivered_at / suppressed_at · datetime · YES
- reason_code · varchar(40) · YES
- idempotency_key · char(36) · NO · UQ — a UUIDv4 minted at accept time and never rewritten. It is mirrored onto the delivered PeepSo message as post_meta `_bcc_vmq_idem`, which proves at-most-once delivery across crashes
- updated_at · datetime · NO
- Indexes: PRIMARY (id) [uq]; uq_idem (idempotency_key) [uq]; idx_page_status (page_id,status); idx_status_retry (status,next_retry_at); idx_sender_created (sender_user_id,created_at); idx_lease (status,lease_expires_at)

### Infra / notifications

#### wp_bcc_push_subscriptions
Web-push VAPID subscriptions per user/device.
- id · bigint unsigned · NO · PK auto
- user_id · bigint unsigned · NO · K
- endpoint · varchar(500) · NO
- endpoint_hash · char(64) · NO
- p256dh_key · varchar(128) · NO
- auth_key · varchar(48) · NO
- user_agent · varchar(255) · YES
- created_at · datetime · NO; last_used_at · datetime · YES
- Indexes: PRIMARY (id) [uq]; uniq_user_endpoint (user_id,endpoint_hash) [uq]; idx_user_id

---

## Core-table storage — no `wp_bcc_*` table (post types, post meta, comments)

Some BCC features store in WordPress's own tables rather than a `wp_bcc_*` table. They are
recorded here because **nothing else records them**: the master inventory above only tracks
`wp_bcc_*` tables, and `schema-drift-guard.php` is column-blind
([umbrella #132](https://github.com/simontx1983/Blue-collar-crypto/issues/132)) and does not see
post types, post meta or comment types at all. **This section is the only durable record — a
change here is a manual review item, not a guarded one.**

### Validator announcements (2026-09-30)

Contract: [api-contract-v1.md](api-contract-v1.md) §4.32. Ships behind
`bcc_announcements_enabled` (option, default **OFF**). **No `wp_bcc_*` table is added**, so the
master inventory count is unchanged.

**Post type `bcc_announcement`** (`wp_posts`) — 16 chars, safely under the `post_type`
`varchar(20)` limit that a 22-char slug once silently blew.

| Arg | Value | Note |
|---|---|---|
| `public` / `publicly_queryable` | `false` | no WP front-end route; canonical URL is the Next.js page |
| `show_ui` / `show_in_menu` | `false` | hidden from wp-admin editing |
| `show_in_rest` | **`false`** | 🔒 **security control, not a preference** — WP's comment controller resolves post readability via the posts controller, which rejects non-REST-exposed types *before* checking post status. This one arg closes the core single-comment routes, post-scoped collections and comment creation for every role, administrators included. |
| `exclude_from_search` | `true` | |
| `supports` | `title`, `editor`, `excerpt`, `author`, `revisions` | **`comments` deliberately omitted** |
| `capability_type` / `map_meta_cap` | custom caps, `map_meta_cap => true` | generic `edit_posts` must never satisfy `edit_post` here |
| `rewrite` | `false` | |

Native column use: `post_title` = title (≤200) · `post_excerpt` = **required** operator-written
summary (≤300, plain text, never derived from the body) · `post_content` = Markdown source
(≤20 000) · `post_author` = the resolved validator operator · `post_date_gmt` = actual or
scheduled publication time (UTC; `post_date` is never read for logic). Statuses: `draft`,
`future`, `publish`, plus a non-public blocked state for rows that fail the publication
authorization recheck.

**Post meta on `bcc_announcement`** (`wp_postmeta`):

| Meta key | Meaning |
|---|---|
| `_bcc_announcement_page_id` | the `peepso-page` post id this announcement belongs to |
| `_bcc_announcement_pinned` | `1` when pinned; **one per validator page**, advisory-locked; cleared on archive |
| `_bcc_announcement_comments_enabled` | gates **only** the custom BCC comment-create endpoint. **Never an input to `comments_open()`**, which is unconditionally `false` for this post type. |
| `_bcc_announcement_archived_at` | UTC timestamp; presence = archived. **Archive never uses `wp_trash_post()`** — the permalink, publication date and discussion all survive. One-way in v1. |
| `_bcc_announcement_publish_authorized_at` | UTC; written **only** after authoritative operator resolution succeeds |
| `_bcc_announcement_publish_authorized_user_id` | the resolved operator at authorization time; must equal `post_author` for the marker to be valid |

⚠ The last two are the **publication-authorization marker**. Public visibility requires
**three** predicates — `post_status='publish'` **and** `post_date_gmt <= ` now (UTC) **and** a
valid marker — because a row forced to `publish` early would otherwise become public the moment
its date arrived, having never passed the ownership recheck. These meta keys are never exposed
on the wire.

**Comment type `bcc_announcement_comment`** (`wp_comments`) — `comment_post_ID` is the
announcement id. This is BCC's **first** use of `wp_comments`; every other BCC comment is a
PeepSo activity. v1 comments are **flat** (no `comment_parent` use) and **plain text**
(1–2 000 chars). Validator/author removal is a soft removal via comment status plus private
comment meta (`removed_at`, `removed_by_actor_type` ∈ `author`|`validator`, `removed_by_user_id`);
the row is never deleted, and administrators can restore it.

Four narrowly scoped guards keep these rows out of core WordPress surfaces without removing
`/wp/v2/comments` or affecting any other comment type: `comments_open` → always `false` for this
post type; a `comments_clauses` filter excluding this comment type from every `WP_Comment_Query`;
`show_in_rest => false` (above); and `map_meta_cap` denying `edit_comment` on this type.

**Feed projection** writes one `peepso_activities` row per published announcement with
`act_module_id = 205` and `act_external_id` = the announcement post id. `205` was verified unused
against both the PeepSo module inventory (`0,1,3,4,6,7,8,9,10,30,111,6661`) and
`PeepSoActivityWriter::MODULE_ID_BY_NAME` (`200–204`); the column is `SMALLINT(5) UNSIGNED`.
**Re-verify before enablement** — PeepSo is third-party.

---

## Orphan tables — DROPPED 2026-07-09 (historical record)

All 17 had **zero reads/writes in current plugin code**. `drop-legacy-orphans.php`
(`add_action('init', …, 26)`) drops them on fresh/prod installs; they were removed
from the dev DB manually on 2026-07-09. The rationale table below is kept as a record
of what each table was and why it was retired — dev row counts are pre-drop.

| Table | rows (dev) | Why orphaned |
|---|---|---|
| wp_bcc_user_locals | 0 | Removed in code; Hall membership moved to PeepSo `peepso_group_members`, primary-Hall pointer is `wp_usermeta.bcc_primary_hall_group_id` (single-graph rule). Removal comments in tables.php / TableRegistry / HallsService; no schema file, no accessor. |
| wp_bcc_page_claims | 0 | Merged into `wp_bcc_onchain_claims` (entity_type='page'; recovery_pending lives there). Removal comments in tables.php + TableRegistry; no accessor. |
| wp_bcc_wallet_signals | 0 | Superseded by `wp_bcc_onchain_signals` (unified). WalletSignalRepository docblock: "former bcc_trust_wallet_signals table is no longer written to." No active write/read. |
| wp_bcc_trust_eligibility | 0 | Replaced by the in-process cache in VoteEligibilityChecker (120s TTL); docblock: "Replaces the previous DB-backed bcc_trust_eligibility table — no INSERT/DELETE." No accessor. |
| wp_bcc_trust_user_risk | 0 | Merged into `wp_bcc_trust_user_info`. CronService comment: "user_risk table merged into user_info" (hourly_risk_refresh cron retired). No accessor. |
| wp_bcc_endorsement_types | 5 | Endorsement type catalog from an old design; the active path uses `wp_bcc_trust_endorsements` directly (its endorsement_type_id FK is unused/nullable). Zero code references. |
| wp_bcc_trust_endorsement_types | 5 | Duplicate of the above (same shape). Zero code references. Both type-catalog tables are dead. |
| wp_bcc_project_identities | 0 | Pre-self-page "projects as separate entities" design; superseded by member self-page + `wp_bcc_trust_user_verifications`. Zero references; not created by current installer (the stale `bcc_trust_create_page_tables` comment is misleading — schema-project.php only creates the read model). |
| wp_bcc_project_scores | 0 | Same pre-self-page design; scores now live in `wp_bcc_trust_page_scores`. Zero references; stale-installer leftover. |
| wp_bcc_project_metrics_history | 0 | Same pre-self-page design; no metric-history feature ships. Zero references; stale-installer leftover. |
| wp_bcc_project_verifications | 0 | Same pre-self-page design; verifications are per-user in `wp_bcc_trust_user_verifications`. Zero references; stale-installer leftover. |
| wp_bcc_trust_page_composites | 0 | Page-scoped twin of project_scores from the same abandoned design; superseded by `wp_bcc_trust_page_scores`. Zero references; stale-installer leftover. |
| wp_bcc_trust_page_identities | 0 | Page-scoped twin of project_identities; superseded by user verifications on the self-page. Zero references; stale-installer leftover. |
| wp_bcc_trust_page_metrics | 0 | Page-scoped twin of project_metrics_history. Zero references; stale-installer leftover. |
| wp_bcc_trust_page_verifications | 0 | Page-scoped twin of project_verifications; superseded by `wp_bcc_trust_user_verifications`. Zero references; stale-installer leftover. |
| wp_bcc_onchain_dao_stats | 0 | DAO governance-stats feature never wired: no `CREATE TABLE`/accessor anywhere in code, zero reads/writes. Live-only leftover (surfaced by `schema-drift-guard.php`, 2026-06-25). |
| wp_bcc_onchain_treasury | 0 | DAO-treasury twin of dao_stats; same — no creator/reader in code. Live-only leftover (surfaced by `schema-drift-guard.php`, 2026-06-25). |

### Notes / prior-cleanup confirmations
- `wp_bcc_collections`, `wp_bcc_collection_images`, `wp_bcc_onchain_contracts` (dropped in the 2026-06-04 legacy cleanup) are **absent from live** — confirmed gone. Active `wp_bcc_onchain_collections` (314 rows) is the live NFT collection cache and is unrelated to the dead `bcc_collections`.
- Known-orphan candidates that turned out **ACTIVE** (kept off the drop list): `wp_bcc_trust_patterns`, `wp_bcc_trust_page_flags` (registered in `TableRegistry::all()` / created by active schema files), and `wp_bcc_trust_edges` (1 row, registered). (`wp_bcc_user_ranks` was on this list until 2026-07-09 — since RETIRED and actively dropped; see its section above.)
