# BCC Cron Registry

Single greppable inventory of every `bcc_*` cron hook and custom
interval registered by BCC plugins. Generated from the codebase on
2026-05-09.

This is **documentation only** — no automation reads this file. Its
purpose is to answer "what runs hourly?" / "where is hook X
registered?" without a multi-file grep, because today the registration
sites are spread across activation, runtime constructors, and service
classes (Stabilization Cleanup Plan §3 — V-10).

> **Constitutional reference**: Platform Constitution §VIII.29 — cron
> events under `bcc-trust.php` activation are the canonical schedule
> registry. New events must register there or in their service-class
> `__construct`. No ad-hoc scheduling.

When a new hook is added, append to the appropriate table below in the
same commit. When a hook is retired (cleared via
`wp_clear_scheduled_hook`), move it to the "Retired hooks" section.

---

## Recurring hooks

| Hook | Interval | Registered in | Handler |
|---|---|---|---|
| `bcc_core_rl_cleanup` | `bcc_thirty_minutes` | [bcc-core/bcc-core.php:288](../app/public/wp-content/plugins/bcc-core/bcc-core.php#L288) | bcc-core/bcc-core.php:226 — `OptionCleanupRepository::deleteExpiredRange` for `_bcc_rl_*` and `_transient_bcc_rl_*` rows. |
| `bcc_search_terms_prune` | `daily` | bcc-search/bcc-search.php (`bcc_search_terms_prune` schedule on `init`) | bcc-search/bcc-search.php — `SearchTermsRepository::ensureTable()` (self-heal, F-50) then `::prune()`: deletes search-analytics rows older than `RETENTION_DAYS` (30). |
| `bcc_search_ensure_ft_index` | `hourly` | [bcc-search/bcc-search.php:96](../app/public/wp-content/plugins/bcc-search/bcc-search.php#L96) | bcc-search/bcc-search.php:105 — `SearchRepository::ensureFulltextIndex`. Self-deschedules once `bcc_ft_index_v2_installed` option is set. |
| `bcc_trust_daily_cleanup` | `daily` | [bcc-trust/app/Domain/Core/Services/CronService.php:581](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CronService.php#L581) | bcc-trust/bcc-trust.php:311 — `cronService()->dailyCleanup()`. |
| `bcc_trust_hourly_recalc` | `hourly` | CronService.php:582 | bcc-trust/bcc-trust.php:314 — `cronService()->hourlyRecalc()`. |
| `bcc_trust_daily_ml_update` | `daily` | CronService.php:583 | bcc-trust/bcc-trust.php:317 — `cronService()->dailyFraudRefresh()`. |
| `bcc_trust_daily_graph_update` | `daily` | CronService.php:584 | bcc-trust/bcc-trust.php:320 — `cronService()->dailyGraphUpdate()`. The actual graph + ring computation is performed by `BCC\Trust\Core\Security\TrustGraph::batchCalculateAllRanks` + `::detectVoteRings` + `::detectEndorsementRings` (Phase B V-18 classification). |
| ~~`bcc_trust_daily_vesting`~~ | — | RETIRED 2026-07-31 | Rank Phase 2 (audit #10): the graduation recompute erased velocity-capped `vested_weight` corrections. Handler deleted; hook moved to `cleanup_only` in cron-hooks.php. Vote-TIME vesting stays live until the Phase 6 weight cutover. |
| `bcc_trust_process_recalculations` | `bcc_five_minutes` | CronService.php:586 | bcc-trust/bcc-trust.php:326 — `cronService()->processRecalculations()`. |
| `bcc_trust_feed_hot_warm` | `bcc_one_minute` | CronService.php `scheduleAll()` jobs map | bcc-trust/bcc-trust.php — `cronService()->warmHotFeed()`; rebuilds the anonymous `/feed/hot` first-page payload cache (`FeedRankingService::warmHotFeed`, TTL 300s, key includes the §K1-C hidden-activity generation). Failure is benign: requests fall back to inline build. |
| `bcc_trust_peepso_upkeep` | `bcc_five_minutes` | CronService.php `ownedJobs()` jobs map (F-581, bcc-trust #868) | bcc-trust/bcc-trust.php — `Integration\PeepSoUpkeep::runScheduled()`; the PeepSo upkeep BCC depends on, run by BCC because PeepSo's own maintenance bundle is not run: hashtags (`hashtags_build_posts(50)` + `hashtags_build_hashtags(20)`, the only writer of `peepso_hashtags`, which the trending-hashtags surface reads), expired `peepso_mayfly` rows (`PeepSo3_Mayfly::clr()`, expired only), and registration-avatar temp files (`PeepSoRegisterAvatarAjax::purge_old()`, PeepSo's 2h TTL). Each step isolated; advisory-locked. ⛔ Never the rest of the bundle (its notification purge would cut BCC's notification history; its group/page post deletes act on posts), and never PeepSo's public maintenance trigger. ⚠ Under WP-CLI, PeepSo registers no autoloader, so the mayfly and avatar steps are skipped there (the hashtag steps still run); an HTTP wp-cron request runs all three. |
| `bcc_trust_peepso_ban_expiry` | `hourly` | CronService.php `ownedJobs()` jobs map | bcc-trust/bcc-trust.php — `Integration\PeepSoBanExpiry::runScheduled()`; ends PeepSo bans whose end date is reached: role back to PeepSo's `member`, end date removed, PeepSo's `peepso_action_user_role_change` fired for each member. At most 100 members per run. The condition is part of the write, so a ban renewed in the meantime goes on and the job needs no lock. A suspension by BCC stays. |
| `bcc_trust_post_reach_dedupe_sweep` | `hourly` | CronService.php `ownedJobs()` jobs map (F-324) | bcc-trust/bcc-trust.php — `PostReachRepository::sweepDedupe()`; post-view dedupe rows: a 36-hour age TTL (`PostReachRepository::DEDUPE_MAX_AGE_SECONDS`) plus a row-cap trim. The cutoff is held BELOW the "within 48 hours" deletion the user-facing privacy copy promises, because what a reader experiences is the cutoff plus this interval plus WP-cron drift — at 48h that arithmetic went past the promise. Hourly, not daily, so a missed run still cannot break it. (Row added with F-581: the job predates it but was missing here.) |
| `bcc_trust_daily_maintenance` | `daily` | CronService.php:587 | bcc-trust read-model sync safety net. |
| `bcc_trust_weekly_digest` | `bcc_weekly` | CronService.php:588 until an admin saves **BCC System → Email Digest**; from then `DigestScheduler` owns it (weekday + hour in the site timezone; removed from `CronService::ownedJobs()` via `bcc_trust_owned_cron_jobs`, re-added daily at the chosen slot, never at `time()`) | bcc-trust/bcc-trust.php — `digestService()->sendWeeklyDigest('cron')`. Switched **off** on that page ⇒ unscheduled, handler is a no-op, and the hook is dropped from `bcc_expected_cron_hooks` (not reported MISSING). Each run is recorded in option `bcc_digest_runs` (last 8). |
| `bcc_rank_confirmation_sweep` (`RankScheduler::EVENT_CONFIRMATION_SWEEP`) | `bcc_five_minutes` | [bcc-trust/app/Domain/Rank/Services/RankScheduler.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Rank/Services/RankScheduler.php) (self-heal `boot()` on every request; DisputeScheduler pattern) | `ApprenticeReadinessService::runConfirmationSweep` — Rank Phase 5 R1 24h Apprentice-confirmation resolver (awards at `due_at` iff the six R1 conditions hold). Writes `bcc_rank_confirmation_sweep_last_run`/`_last_success` heartbeat options. |
| `bcc_rank_daily_evaluate` (`RankScheduler::EVENT_DAILY_EVALUATE`) | `daily` | [RankScheduler.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Rank/Services/RankScheduler.php) (same self-heal boot) | `RankPromotionEngine::runDailyEvaluate` — Rank Phase 5 promotion/demotion sweep over ranked members (rank-events assessment + trust windows + decay + recovery deadline; Phase 8 folds capped active misconduct-finding penalties + the lowest active rank ceiling into the same assessment). Since Rank Phase 8 (2026-08-04) the recovery + decay notices also ride this sweep — **no separate cron**: `bcc_rank_recovery_reminder` fires at exactly 30 and 7 whole days before the §14.1 recovery deadline, and `bcc_rank_decay_warning` fires while §12.3 inactivity decay is active (30-day per-user usermeta re-notify throttle). All bell-only self-notifications, deadline-framed per §2.7. Writes `bcc_rank_daily_evaluate_last_run`/`_last_success` heartbeat options. |
| `bcc_rank_stewardship_sweep` (`RankScheduler::EVENT_STEWARDSHIP_SWEEP`) | `bcc_weekly` | [RankScheduler.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Rank/Services/RankScheduler.php) (same self-heal boot) | `StewardshipSweepService` — Rank helping emitter (2026-08-04): credits owners of genuinely-active User-kind communities (`actives ≥ 5` distinct 7-day posters via `getActivityHeat`) with `stewardship` evidence (→ contribution + helping), idempotent per (group, ISO-week), responsible-owner-gated (not suspended/fraud/recovery). Bounded batch (100 / 30s). Failure records `rank_scoring`/`evidence_ingest_failed`; writes `bcc_rank_stewardship_sweep_last_run`/`_last_success` heartbeat options. |
| `bcc_rank_poll_close_sweep` (`RankScheduler::EVENT_POLL_CLOSE_SWEEP`) | `hourly` | [RankScheduler.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Rank/Services/RankScheduler.php) (same self-heal boot) | `PollService::closeDuePolls` — Rank Phase 6 meaningful-voting close sweep: evaluates open polls past their day-7 binding window (dual quorum 10 voters & 7.5 counted weight + 60% effective-weight majority → `passed`/`failed`) and closes polls past day-90 expiry that never bound as `inconclusive`. Decisive dispute outcomes route via `bcc_trust_poll_closed` → `DisputeVoteService::onPollClosed` → the existing async dispute resolution. Failure records `rank_scoring`/`poll_close_failed`; writes `bcc_rank_poll_close_sweep_last_run`/`_last_success` heartbeat options. |
| `bcc_onchain_daily_refresh` | `daily` | [bcc-trust/bcc-trust.php:1190](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php#L1190) | bcc-trust onchain — daily holdings refresh sweep. |
| `bcc_onchain_retry_bonus` | `hourly` | [bcc-trust/bcc-trust.php:1193](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php#L1193) | bcc-trust onchain — bonus-application retry. |
| `bcc_gated_group_provision` | `daily` | [bcc-trust/bcc-trust.php:1196](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php#L1196) | bcc-trust/bcc-trust.php:337 — `gatedGroupProvisioningService()->provisionAll()`. **Holder-group write surface — see §II.7 + `peepso-write-guard` skill.** |
| `bcc_gated_group_reconcile_sweep` | `twicedaily` | [bcc-trust/bcc-trust.php:1203](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php#L1203) | bcc-trust holder-group reconcile sweep. **Same write-surface caveat as `bcc_gated_group_provision`.** |
| ~~`bcc_hall_provision`~~ | ~~`daily`~~ | **RETIRED (administrator-created Halls)** | **No longer scheduled and no longer bound to a handler.** It swept `ChainRepository::getActive()` daily and created one OPEN, PUBLIC PeepSo group (`"{Chain} Hall"`) per chain that lacked one — so REGISTERING A CHAIN published a public space within ~24h, with no administrator decision at the moment of creation and no capability exercised. A Hall is now an official, administrator-created, chain-connected group: created one named chain at a time from `ChainsPage::ACTION_HALL_CREATE` (Chains ▸ Halls), behind `manage_options` + a per-chain nonce + a POST check. All three registration sites are gone (handler binding, `plugins_loaded` self-heal, activation schedule) and `provisionAll()` is deleted, so no caller can mass-create. ⚠ **This hook was never listed in this registry while it was live** — a pre-existing documentation gap, recorded here on retirement. Cleared from live installs by the `unschedule_hall_provision_v1` migration entry (its own `done_option`, `bcc_trust_hall_provision_unscheduled`; fail-closed — COMPLETE only once `wp_next_scheduled()` proves the event is gone). Existing Halls are untouched: the migration removes a SCHEDULE, not anything it created. **Was a holder-group-class write surface — see §II.7 + `peepso-write-guard` skill.** |
| `bcc_nft_eth_indexer_tick` | `bcc_one_minute` | [bcc-trust/bcc-trust.php:1209](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php#L1209) | bcc-trust/bcc-trust.php:364 — `NftEthIndexerWorker::runAllChains`. Hook-name constant: `\BCC\Trust\Onchain\Workers\NftEthIndexerWorker::CRON_HOOK`. |
| `bcc_helius_dedupe_sweep` | `bcc_five_minutes` | [bcc-trust/bcc-trust.php:1218](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php#L1218) | bcc-trust onchain — Helius signature replay-protection LRU eviction. |
| ~~`bcc_nft_enrichment_tick`~~ | ~~`bcc_five_minutes`~~ | **RETIRED 2026-09-03 (PR 7.1)** | `\BCC\Trust\Onchain\Services\NftEnrichmentService::CRON_HOOK`. **No longer scheduled and no longer bound to a handler.** It ran every five minutes, iterated EVERY active chain via `runAllChains()`, and called that chain's metadata provider for any row with a NULL `collection_name` — with no capability gate, no per-chain opt-in, no administrator-created discovery run, and independent of `BCC_COSMWASM_DISCOVERY_ENABLED`. ⚠ It was dormant only by DATA (zero pending rows measured on staging and production on 2026-09-03), not by design: a discovery scan emits `collection_name => null` for any CW-721 whose `contract_info` carries no name, which would have handed this loop provider work on a chain *cron* picked. All three registration sites are gone (handler binding, `plugins_loaded` self-heal, activation schedule) and `register()` is a documented no-op. Cleared from live installs by the `unschedule_automatic_nft_discovery_v2` migration entry — a SECOND entry with its own `done_option`, because v1's is already set everywhere it ran. The service itself is preserved for an explicit administrator action; `findPendingEnrichment()` is deliberately not broadened. |
| `bcc_discovery_run_maintenance` | — **no schedule; `cleanup_only`** | ⛔ **RETIRED IN S6.** `DiscoveryRunMaintenance::register()` is deleted — **both halves**, the `add_action` binding *and* the `registerRecurring()` call — because removing only one of them resurrects the loop from the `plugins_loaded` self-heal. The hook moved from `recurring` to `cleanup_only` in [bcc-trust/includes/cron-hooks.php:165](../app/public/wp-content/plugins/bcc-trust/includes/cron-hooks.php#L165), which is what drops it from drift expectation; `CronHookRegistryTest::testRecurringAndCleanupAreDisjoint` enforces exactly one list. `unschedule-discovery-maintenance.php` clears any event an existing install already had and then asks WordPress for the postcondition rather than trusting the return value, with its own `done_option` `bcc_trust_discovery_maintenance_unscheduled`. ⚠ **A code deletion alone would have done nothing** for installs that already had the event in `wp_options.cron`. `DiscoveryRunMaintenance` itself was deleted in S8. **Measured on staging 2026-10-09: 0 scheduled events for this hook**, against a denominator of 91 events / 84 hooks, with the `done_option` set. |
| `bcc_watch_batch_sweep` (`WatchBatchAggregator::SWEEP_HOOK`; legacy hook name `bcc_pull_batch_sweep` retired 2026-05-13 — self-heal `wp_clear_scheduled_hook` on `plugins_loaded`) | `bcc_minute` (every minute; `WatchBatchAggregator::SWEEP_INTERVAL`) | [bcc-trust/app/Domain/Core/Plugin.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Plugin.php) — `Plugin::registerAsyncJobs()` | `Plugin::registerAsyncJobs()` registers the `cron_schedules` filter, schedules `WatchBatchAggregator::SWEEP_HOOK` at `::SWEEP_INTERVAL`, and dispatches to `watchBatchAggregator()->sweep()`. Cited by symbol, not line number: the previous entry pointed at `Plugin.php:1320`/`:1327` and had drifted ~640 lines, and claimed an interval slug (`bcc_pull_batch_sweep_minute`) that never existed anywhere in the codebase. |
| `bcc_disputes_auto_resolve` (`DisputeScheduler::EVENT_AUTO_RESOLVE`) | `daily` | [bcc-trust/app/Domain/Disputes/Services/DisputeScheduler.php:23](../app/public/wp-content/plugins/bcc-trust/app/Domain/Disputes/Services/DisputeScheduler.php#L23) | DisputeScheduler — daily poll→dispute reconciliation backstop (Rank Phase 6; advisory-locked, bounded batch of 50). For each dispute stuck in `reviewing` >1h, `DisputeVoteService::reconcileReviewingDispute` self-heals a missing poll (submit-time open failed), skips an open one (the hourly `bcc_rank_poll_close_sweep` owns closing), and re-drives the outcome of a closed poll whose close hook or async job was lost. Writes `bcc_disputes_auto_resolve_last_run`/`_last_success`/`_last_failure`. |
| `bcc_disputes_reconcile_orphans` (`DisputeScheduler::EVENT_RECONCILE`) | `bcc_five_minutes` | [DisputeScheduler.php:20](../app/public/wp-content/plugins/bcc-trust/app/Domain/Disputes/Services/DisputeScheduler.php#L20) | DisputeScheduler reconcile-sweep — covers cron lag + Action-Scheduler silent-enqueue failures. Writes `bcc_disputes_reconcile_last_run`/`_last_success` heartbeat options. (Monitors watched the wrong name `bcc_disputes_reconcile` until 2026-07-06 — false MISSING alarm.) |
| `bcc_trust_deferred_rm_sync` | `bcc_thirty_seconds` | [bcc-trust/app/Domain/Core/Services/PageReadModelSync.php:109](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/PageReadModelSync.php#L109) | PageReadModelSync — deferred read-model rebuild for staleness recovery. |
| `bcc_trust_divergence_state_sweep` | `daily` | [bcc-trust/bcc-trust.php](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php) (activation + `plugins_loaded` self-heal) | `PolarizationTransitionNotifier::sweep()` — daily walk of attestation-touched + dispute-touched candidates over a 48h window, classifies each via `DivergenceStateClassifier`, persists to `bcc_target_divergence_state` sidecar, fires §J.7 `divergence_state_warning` notifications on transitions INTO `polarizing`/`disputed`. Per-(recipient, target, state) 24h coalescing via `last_notified_at`. Fire-and-forget posture: per-target failures contained, sweep degrades silently. PR-8b. |
| `bcc_refresh_validators` | `hourly` | [bcc-trust/app/Domain/Onchain/Services/ChainRefreshService.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/ChainRefreshService.php) `schedule_crons()` jobs map (self-heals when the event is missing); registered in `bcc-trust/includes/cron-hooks.php` (bcc-trust#1005) | `ChainRefreshService::refresh_validators()` — runs `EnrichmentScheduler::run()` (expensive per-validator enrichment on expired rows) and stores the run's stats in the `bcc_onchain_enrichment_stats` option for the admin dashboard. |
| `bcc_index_validators` | `every_4_hours` | same `schedule_crons()` jobs map | `ChainRefreshService::index_validators()` — the validator discovery/seeding path: fetches the active validator set for every Cosmos chain into the validators table. Takes the `index_validators` lock. |
| `bcc_refresh_collections` | `every_4_hours` | same `schedule_crons()` jobs map | `ChainRefreshService::refresh_collections()` — refreshes only the collections a verified wallet holds (`CollectionRepository::getExpiredWalletLinked()`, batch of `BATCH_SIZE`); chain-wide collection discovery is retired. Takes the `refresh_collections` lock. |

Per-chain `bcc_chain_refresh_*` hooks are registered dynamically via
`\BCC\Trust\Onchain\Services\ChainRefreshService::schedule_crons()`
([bcc-trust/app/Domain/Onchain/Services/ChainRefreshService.php:83](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/ChainRefreshService.php#L83))
during activation and runtime. Hook names are derived from the
chain row at registration time; see ChainRefreshService for the
naming pattern.

## Single-event hooks (transactional async)

These use `wp_schedule_single_event` for fire-once-soon jobs;
deduplication is via WordPress's `(hook, serialized args)` keying.

| Hook | Scheduled in | Use |
|---|---|---|
| `bcc_trust_initial_user_sync` | [bcc-trust/bcc-trust.php:1181](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php#L1181) (T+60s on activation) | One-shot post-activation user sync. |
| `bcc_trust_initial_read_model_sync` | [bcc-trust/bcc-trust.php:1185](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php#L1185) (T+120s on activation) | One-shot post-activation read-model rebuild. |
| `bcc_trust_async_suspension_fanout` | [UserInfoRepository.php:634](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Repositories/UserInfoRepository.php#L634) | Async suspension cache invalidation per user. |
| `bcc_trust_async_user_recalc` (and friends) | [UserInfoRepository.php:325](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Repositories/UserInfoRepository.php#L325) | Async per-user score recalc fan-out. |
| ~~`bcc_trust_async_endorsement_fraud_analysis` (`EndorsementFraudAnalyzer::HOOK`)~~ | **REMOVED in the 2026-07-02 Endorse→Attestation cutover** (bcc-trust #31 deleted `EndorsementFraudAnalyzer`; no equivalent hook — post-vote fraud analysis rides `bcc_trust_async_post_vote` below). The `endorsement_fraud_analyzer` DegradationMetric event name remains registered in the bcc-core canonical map. Historical row kept per append-only convention; not an active hook. | Was: async endorsement fraud analysis after the endorsement transaction commits. |
| `bcc_discovery_run_execute` (`DiscoveryRunExecutor::HOOK`) | One-shot. ⚠ **Nothing dispatches it any more** — `DiscoveryRunService::createRun()`, which was its only dispatcher, was deleted in S8. The callback is still bound at [bcc-trust/bcc-trust.php](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php). **Not in `includes/cron-hooks.php` by design** — it is a one-shot, never recurring, so the drift detector must not expect a schedule for it. | ⚠ **STILL BOUND, AND REFUSES UNCONDITIONALLY.** `DiscoveryRunExecutor` is now 75 lines: `HOOK` plus `handleQueuedAction()`, which logs a WARNING and returns `['status' => 'retired', 'run_id' => $runId]` **without touching the run**. It makes zero provider requests and has no `execute()` to reach. The unconditional refusal is strictly stronger than the `ScannerFreeze` flag it replaced, which is why that flag could be deleted with it. **The binding is kept on purpose:** deleting what CREATES work does not remove work that already exists, so an action queued before the retirement still fires on its own schedule and has to be refused — and *"an unregistered callback on a scheduled event is drift a health check has to explain; a registered no-op is not."* `ScannerRemovedInventoryTest::testTheExecutorHookIsStillRegisteredSoAPendingActionIsRefusedNotUnhandled` pins this. ⚠ **Unbinding needs an operator to confirm the queue is drained, and `wp_clear_scheduled_hook` with no args will MISS the wp-cron fallback events, which carry `[$runId]`.** Measured on staging 2026-10-09: `wp_actionscheduler_actions` holds **37 rows for this hook, all `complete`** — zero pending, failed or in-progress — against a denominator of 249 action rows of which 7 were pending for other hooks, so the zero is real and not an artifact; and `wp_bcc_discovery_runs WHERE active_marker = 1` is **0**. ⛔ **Production is unmeasured.** |
| `\BCC\Trust\Core\REST\CreatorGalleryEndpoint::REFRESH_HOOK` | [CreatorGalleryEndpoint.php:239](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/CreatorGalleryEndpoint.php#L239) | Single-event refresh of a creator's gallery (5-minute throttle). |
| `bcc_trust_async_post_vote` (composite) | [VoteJobDispatcher.php:130](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/Vote/VoteJobDispatcher.php#L130) | Composite post-vote job. Fans out via `do_action()` to `VoteFraudAnalyzer::HOOK` (`bcc_trust_async_fraud_analysis`) + trust-graph-update + reputation-recalculate + stats-refresh — all run synchronously in the same worker invocation. The fan-out hooks are registered as `add_action`s in [Plugin.php:1473+](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Plugin.php#L1473) but are NOT independently scheduled (formerly `bcc_trust_vote_fraud_analyze` row, retired 2026-05-26 with `VoteFraudAnalyzer::schedule` dead-code removal). Action Scheduler primary, `wp_schedule_single_event` fallback. |
| `bcc_trust_async_fraud_analysis_retry` (`VoteJobDispatcher::FRAUD_RETRY_HOOK`) | [VoteJobDispatcher.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/Vote/VoteJobDispatcher.php) `scheduleFraudRetry()` (bcc-trust #546) | F-107: delayed retry of a FAILED post-vote fraud analysis — the one `bcc_trust_async_post_vote` sub-task with no recurring sweep. Args `[voteId, attempt]` (unique per attempt). Backoff 5/10/20/40/80 min, cap 5 attempts, then a loud error log. Action Scheduler `as_schedule_single_action` primary, `wp_schedule_single_event` fallback; a failed schedule records `cron_dispatch/vote_job_dispatcher`. Bound in `Plugin::registerAsyncJobs` (2 args). |
| `bcc_trust_async_post_vote_retry` (`VoteJobDispatcher::POST_VOTE_RETRY_HOOK`) | [VoteJobDispatcher.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/Vote/VoteJobDispatcher.php) `dispatch()` / `handlePostVoteRetry()` (bcc-trust #550) | F-107 follow-up: ONE delayed retry (+5 min) of the whole post-vote job when its dispatch was MISSED (enqueue failed, or the dispatch lock timed out with nothing scheduled). Args `[voteId]`. The handler runs `handlePostVote()` inline, so the fraud stage keeps its own retries above. Action Scheduler primary, `wp_schedule_single_event` fallback; a failed schedule records `cron_dispatch/vote_job_dispatcher`. Bound in `Plugin::registerAsyncJobs`. |
| ~~PeepSo shadow-page user-cleanup (`ShadowPageSyncService::USER_CLEANUP_HOOK`)~~ | **REMOVED with the retired `blue-collar-crypto-peepso-integration` plugin** — the file no longer exists and no current equivalent hook was found in `bcc-core`/`bcc-trust` (verified 2026-07-19). Historical row kept per this registry's append-only convention; not an active hook. | Was: cleanup of orphaned shadow-CPT posts after user delete (T+30s). |

**Observability cross-reference**: enqueue failures on the unrecoverable
single-event paths surface as `cron_dispatch` DegradationMetric events
(canonical registry in [bcc-core/bcc-core.php](../app/public/wp-content/plugins/bcc-core/bcc-core.php),
documented in [pattern-registry.md §observability](pattern-registry.md)).
The instrumented site is the `VoteJobDispatcher::enqueue` wp-cron
fallback (event `vote_job_dispatcher`). The `endorsement_fraud_analyzer`
event went with `EndorsementFraudAnalyzer` (retired from the map
2026-11-24, simontx1983/bcc-core#187). Recoverable surfaces with a
reconciliation sweep (e.g. `bcc_disputes_reconcile`) intentionally
stay out of the subsystem — see pattern-registry for the policy.

## Custom cron intervals

Registered via the WordPress `cron_schedules` filter. New intervals
should join an existing service's `registerIntervals` / `addCronIntervals`
method rather than registering a fresh filter — multiple filters work
but make `wp cron schedule list` harder to read.

| Interval | Seconds | Display | Registered in |
|---|---|---|---|
| `bcc_thirty_seconds` | 30 | "BCC: Every 30 Seconds" | [PageReadModelSync::registerIntervals](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/PageReadModelSync.php#L45) |
| `bcc_one_minute` | 60 | "BCC: Every Minute" | [CronService::addCronIntervals](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CronService.php) |
| `bcc_pull_batch_sweep_minute` (legacy interval slug retained per §4.5.1) | 60 | "BCC: Every Minute" | [Plugin.php:1309](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Plugin.php#L1309) (`WatchBatchAggregator::SWEEP_INTERVAL`) |
| `bcc_five_minutes` | 300 | (CronService) | [CronService::addCronIntervals](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CronService.php) |
| `bcc_thirty_minutes` | 1800 | "Every 30 Minutes (BCC RL Cleanup)" | [bcc-core/bcc-core.php:275](../app/public/wp-content/plugins/bcc-core/bcc-core.php#L275) |
| `bcc_weekly` | 604800 | (CronService) | [CronService::addCronIntervals](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CronService.php) |
| `every_4_hours` | 14400 | "Every 4 Hours" | [ChainRefreshService::add_cron_intervals](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/ChainRefreshService.php) (added only when no other plugin already defines it) |

`ChainRefreshService::add_cron_intervals` and
`DisputeScheduler::registerIntervals` may register additional intervals
internally; see the service classes for the current set.

## Retired hooks (cleared via `wp_clear_scheduled_hook`)

Cleared in [CronService::register_cron_events](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CronService.php#L592)
on every run so orphaned schedules from prior deploys are evicted.

| Hook | Cleared in | Note |
|---|---|---|
| `bcc_trust_hourly_graph_update` | CronService.php:593 | **Legacy alias for `bcc_trust_daily_graph_update`.** `@retire-after`: production confirms zero scheduled instances for 30+ days. (Stabilization Plan V-24.) |
| `bcc_trust_hourly_ring_detection` | CronService.php:594 | Merged into `bcc_trust_daily_graph_update`. |
| `bcc_trust_hourly_risk_refresh` | CronService.php:595 | `user_risk` table merged into `user_info`. |
| `bcc_trust_backfill_edges` | CronService.php:596 | Fresh system, no history to backfill. |
| `bcc_trust_archive_activity_event` | CronService.php:597 | Merged into `bcc_trust_daily_cleanup`. |

### The five automatic NFT-discovery hooks (retired 2026-08)

⚠ **These are cleared by a different path** from the rows above, so they are
listed separately rather than folded into that table. They sit in
`cleanup_only` in [bcc-trust/includes/cron-hooks.php](../app/public/wp-content/plugins/bcc-trust/includes/cron-hooks.php)
— cleared on deactivate/uninstall, and on installs that are never deactivated
by the one-shot
[includes/database/unschedule-automatic-nft-discovery.php](../app/public/wp-content/plugins/bcc-trust/includes/database/unschedule-automatic-nft-discovery.php)
migration. Being in `cleanup_only` also means they are **excluded from drift
detection**, which is correct: a "missing" retired hook is the intended state.

All five had **no handler and no registration** well before the 2026-09-18
scanner freeze — they are a separate, earlier retirement, and none of them was
a `ScannerFreeze` entry point. ⚠ `ScannerFreeze` itself was deleted in S8;
[cosmwasm-discovery.md](cosmwasm-discovery.md) §6 records what it was, in the
past tense. These five are kept here because that document is now a retirement
note and no longer carries a schedule section of its own.

| Hook | Cleared in | Note |
|---|---|---|
| ~~`bcc_index_collections`~~ | `cleanup_only` + `unschedule-automatic-nft-discovery.php` | **RETIRED 2026-08.** Four-hourly sweep of EVERY active EVM/Solana/Cosmos chain for "top collections". |
| ~~`bcc_cosmwasm_backfill_tick`~~ | same | **RETIRED 2026-08.** Five-minutely historical CW-721 backfill slice, chain picked round-robin. |
| ~~`bcc_cosmwasm_daily_discovery`~~ | same | **RETIRED 2026-08.** Daily incremental CW-721 pass over every opted-in chain. |
| ~~`bcc_cosmwasm_weekly_retry`~~ | same | **RETIRED 2026-08.** Weekly retry pass over the same set. |
| ~~`bcc_cosmwasm_metadata_refresh`~~ | same | **RETIRED 2026-08.** Daily hook plus a durable 30-day guard; migration + metadata check over every opted-in chain. |

Every one of them chose chains on its own, which is what made them
incompatible with the operator-initiated discovery rule. Their replacement —
the administrator-created discovery run — has itself now been **removed, not
merely frozen**: S6 retired its maintenance schedule and S8 deleted the service
that created runs. See the `bcc_discovery_run_maintenance` and
`bcc_discovery_run_execute` rows above.

---

## Deliberate non-registrations

Features that need periodic work but **intentionally add no hook**. Recorded here so the
`bcc_expected_cron_hooks` drift detector's expectations stay explainable, and so a future
reader does not "fix" a missing entry by registering one.

### Validator announcements — PLANNED, no new hook (2026-09-30)

Contract: [api-contract-v1.md](api-contract-v1.md) §4.32. Announcements need a bounded
reconciler for scheduled publication. It **rides the existing
`bcc_trust_process_recalculations` event** (`bcc_five_minutes`) rather than registering its
own, so:

- **no new hook**, **no new interval**, and **no new per-minute polling loop**;
- `includes/cron-hooks.php` is unchanged, and the drift detector's expected set is unchanged.

Scheduled publication itself rides WordPress's native `publish_future_post` single event, which
is core behaviour and is likewise not registered here.

The reconciler is a bounded sweep (50 rows/tick, deterministic order, advisory-locked per
announcement) with three arms:

| Arm | Repairs |
|---|---|
| A | overdue `future` announcements that need publication |
| B | due, authorized, published announcements whose feed activity is missing |
| C | due `publish` rows with **no valid publication-authorization marker** — re-resolves ownership, authorizes and projects if valid, otherwise moves the row to a non-public blocked state and writes a queryable audit event |

⚠ Arm C exists because **WordPress core has no missed-schedule recovery**: a lost
`publish_future_post` event strands a post in `future` indefinitely, and conversely a row forced
to `publish` by hand would go public the moment its date passed. Arm C is what makes "a forced
status change never becomes public merely because time passed" enforceable.

🚨 **Publication must not run under WP-CLI.** PeepSo disables itself when
`php_sapi_name() === 'cli' && WP_CLI`, and publication triggers the feed projection. This is the
same constraint that governs validator-messaging delivery — see
[validator-messaging-rollout.md](validator-messaging-rollout.md) ▸ "Delivery requires an HTTP
context". Do **not** wire `wp cron event run` as the runner.

---

## Phase A V-19 scoping note (2026-05-09)

The Stabilization Cleanup Plan §1.1 + §5.5 listed ~25 V-19 "legacy"
markers as candidates for `@migration-status` / `@retire-after`
tagging during Phase A. After file-level triage on 2026-05-09,
Phase A actually shipped **only one** inline retire-after marker:

- [CronService.php:593](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CronService.php#L593)
  — `bcc_trust_hourly_graph_update` (V-24, listed above in "Retired
  hooks").

The other ~24 V-19 sites stay deferred to Phase D (the post-MVP
consolidation phase) for the following reasons:

- Most legacy markers describe **localized internal semantics** (e.g.,
  "fail-soft … one corrupt legacy row" in `DisputeRepository`) that do
  not represent a file-level migration posture. A class-level marker
  would mislabel an otherwise canonical file.
- Several V-19 sites are **already self-documenting at the class
  header** (`PageTypeMap`, `AuthEndpoint`, `CardsListEndpoint`) —
  adding another marker is duplication.
- One site is **explicitly LOCKED** (`WatchingService` `is_legacy`
  field, "LOCKED — do not violate in UI/feed"; class renamed
  from `BinderService` on 2026-05-13 per `api-contract-v1.md §4.5.1`)
  — re-tagging risks weakening the existing lock signal.
- The Onchain `CircuitBreaker` `:323` / `:357` "legacy keys" markers
  are already covered by the V-04 class-header annotation work
  shipped in Phase A (see
  [docs/pattern-registry.md](pattern-registry.md) "Same-name-different-class
  index").

When Phase D opens, the V-19 collective is the right unit of work
— review every legacy marker against its actual retirement trigger
in the same pass, rather than tagging them piecemeal.

## Phase B classification note (2026-05-09)

`bcc_trust_daily_graph_update` (above) is now formally linked to its
implementation class: `BCC\Trust\Core\Security\TrustGraph`. Prior to
the Phase B V-18 read-only sweep, that class was UNKNOWN-status per
the canonical inventory; it has since been classified **alive** and
listed in [docs/pattern-registry.md](pattern-registry.md) under
"Reputation" alongside `TrustScoreService` (the canonical formula).
The trust-graph implementation has not changed — only its
classification status.

The hook merge history captured in `CronService::scheduleAll`
remains: `bcc_trust_hourly_graph_update` and
`bcc_trust_hourly_ring_detection` both fold into
`bcc_trust_daily_graph_update`. Do not reinstate either alias.

---

This file will be updated as new cron hooks are registered or retired.
