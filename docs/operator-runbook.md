# Operator Runbook

**Audience:** the owner and the second engineer.
**Format:** Lookup table — "I see X, what do I do?" Each row points at the admin surface that owns the signal and the next concrete action.
**This is NOT:** A verification doctrine. For "prove the platform works end-to-end," use [GOLDEN_PATHS.md](GOLDEN_PATHS.md) — it walks every load-bearing seam systematically. This runbook is for incident triage at 2am, not periodic verification.
**Last updated:** 2026-12-28:
- §9c names every secret to change after a suspected leak, where each one is kept, and the order.
- §9b: after revoke-all, a member turns push off and on again; a device doesn't register by itself.

Before that: 2026-12-19:
- §9 is now the breach runbook. It covers signing every member out with `wp bcc-trust sessions revoke-all`, who runs it and on whose yes, what it does not cover, the order to rotate keys in, and how a wrong cut-off is corrected.
- §1 treats a `BCC_ENCRYPTION_KEY` shorter than 32 characters like a missing one.

And before that: 2026-12-08:
- First-look item 1 and the Escalation note describe the Sentry uptime monitor now live on production's `/system/ping`. The Better Stack monitor named before was a phantom, per the 2026-07-21 readiness audit, Gate 2.
- §1 step 2 now lists all five checks behind a 503.

And before that: 2026-05-27 (two-engineer audit MEDIUM #7).

---

## First place to look when something feels off

Open these in order:

1. **External uptime probe** — a Sentry uptime monitor on production's `/wp-json/bcc/v1/system/ping`.
   - **What it does:** checks once a minute. After 3 failed checks in a row it opens an uptime issue in Sentry, and it recovers after one good check.
   - **What counts as a failure:** any answer outside 2xx (a 503 included), no answer within 10 s, or a DNS failure.
   - **Who hears about it:** whether that issue also reaches you by email or push depends on your Sentry notification settings.
   - **If it is red,** or `/system/ping` answers 503 when you open it by hand, the site is unreachable or one of the endpoint's five checks failed. Skip to §1.
   - **Staging:** the older Sentry monitor on the staging frontend root is paused, because production took its uptime-monitor seat.
2. **BCC System → Health.** Color-coded section badges. Any red row → §2 (find the matching scenario below).
3. **BCC System → Cron.** Any "MISSING" rows in the canonical-hooks table → §3.
4. **External monitoring (provider-side)** — Alchemy / Helius dashboards. If a third-party provider is degraded, no amount of admin clicking helps; switch to comms mode (alert users, defer launches).
5. **DegradationMetrics current+previous hour** (bottom of Health page) — any nonzero subsystem highlighted in pink? → §4.

If nothing is red anywhere but a user reports a problem: go to the **Trust Engine → Activity** cluster and search for the user.

---

## §1 — Site is unreachable / `/system/ping` returns 503

| Step | Action |
|---|---|
| 1 | Confirm the wp-admin login page loads at all. If not, hosting issue — check Local-by-Flywheel / Hostinger panel. |
| 2 | If wp-admin loads but `/system/ping` is 503: open **BCC System → Health**. The public response only says `degraded`; Health shows which check failed. A 503 means at least one of the endpoint's five checks failed: <br>• the trust read service is on its NullObject fallback <br>• the dispute adjudicator is on its NullObject fallback <br>• the score recalculation cron is more than 15 min overdue (step 4) <br>• the read-model dirty queue has been stuck for more than 10 min (step 5) <br>• the object cache is not writable <br>For the Trust row: a `BCC_ENCRYPTION_KEY` that is missing, or shorter than 32 characters once trimmed, locks out all non-admin users. |
| 3 | Confirm `BCC_ENCRYPTION_KEY` is defined in wp-config.php and is at least 32 characters once trimmed (check its length; never print it). If it is missing or short, restore it from secret storage and reload PHP. |
| 4 | If recalc cron is >15 min overdue: jump to §3 (cron). |
| 5 | If read-model dirty queue is stuck >10 min: BCC System → Developer → Read Model panel will show `Pending recalculations` count. If high (>1000), the recalc worker isn't draining. Investigate `bcc_trust_hourly_recalc` cron. |

---

## §2 — Health page is RED somewhere

The Health page is structured the same way every time. Match the failing section to one of:

### Cache section red

- **`Persistent object cache: NOT ACTIVE`** — Redis / Memcached not connected. Throttle::isReady() fails-closed → all rate-limited actions deny by default. Restore Redis before anything else.
- **`Rate-limiter degraded: DEGRADED — fail-closed`** — rate-limiter backend offline. Same root cause as above; restoring Redis fixes both.
- **`Rate-limit rows: > 50000`** — wp_options bloat. The `bcc_core_rl_cleanup` cron sweeps these every 30 min. If high, check Cron page (next section) for a stalled cleanup hook.

### Read model section red

- **`Dirty pages: > 500`** — recalc worker isn't draining. The `bcc_trust_hourly_recalc` cron should be processing these. If it's been stalled for hours and Cron page shows the hook is scheduled but not running → host-level cron issue (DISABLE_WP_CRON might be on without an external trigger). On Hostinger, an hPanel cron job (Custom type) requests `wp-cron.php` every minute for each site: check it in hPanel → Advanced → Cron Jobs, and its last output under `~/.logs/` ([hosting.md](hosting.md), "The server account").
- **`Oldest age (s): > 1800`** — the dirty queue is taking >30 minutes to drain. Same cron-stall investigation as above.

### Recalculation queue red

- **`Source: error`** — the trust-engine's RecalcQueueRead returned a query error. Database issue likely. Check the database section below.
- **`Source: unavailable`** — service-locator binding for `RecalcQueueReadInterface` is on NullObject. Trust engine plugin is not active or boot order is wrong. Reactivate bcc-trust.

### Database red

- **`Utilization > 80%`** — MySQL connection pool nearing exhaustion. Look at `Threads_running` — if also high, queries are slow / stuck. Identify long-running queries via Adminer → Processes.
- **`Threads connected vs max`** at the limit → connection leak somewhere. Restart PHP-FPM as the safety move.

### Services red

- **`TrustReadService: NullObject`** — the trust engine is inert. `BCC_ENCRYPTION_KEY` is the most common cause (see §1 step 3).
- **`DisputeAdjudicator: NullObject`** — bcc-trust isn't active or its boot failed. Check the WP plugins page for plugin errors.

### Trust subsystem red

- **`encryption_key_defined: false`** — see §1 step 3.
- Any other false → the binding above is broken; usually plugin-activation order issue.

### wp_cron red

- **`disabled: NO`** — internal wp-cron fires from page loads. That's expected on dev. **Production is in this state today** (2026-12-09): `DISABLE_WP_CRON` is not set, and an hPanel cron job also hits `wp-cron.php` every minute. If cron volume starts to hurt request latency, set `DISABLE_WP_CRON` to true in production's wp-config; the minute job keeps cron running. That is a production configuration change, so it needs the owner's approval. Staging already has it set.

---

## §3 — Cron drift detected

**BCC System → Cron** shows a red banner with N canonical hooks not currently scheduled.

| Step | Action |
|---|---|
| 1 | Identify which hooks are missing. Sort by severity — anything in `bcc_trust_hourly_recalc` / `bcc_trust_process_recalculations` / `bcc_helius_dedupe_sweep` is operationally hot. |
| 2 | The plugins_loaded self-heal in bcc-trust.php should re-register on the next page load. Refresh the Cron page after ~30 seconds — if drift persists, the self-heal itself is broken. |
| 3 | Force re-register: deactivate then reactivate bcc-trust from the WP plugins page. This fires activation hooks which re-schedule everything. (Confirm this is the path forward in non-prod first.) |
| 4 | If individual hooks won't stay scheduled, check `wp_options` for any rogue `wp_clear_scheduled_hook` calls — the V-08 retired-hooks list in CronService::register_cron_events is the only sanctioned clear path. |
| 5 | For one-time recovery: WP-CLI `wp cron event schedule <hook> now hourly` works as a manual repair. |

**See also:** GOLDEN_PATHS.md §11 (cron verification).

---

## §4 — DegradationMetric subsystem firing

Bottom of Health page shows the degradation table: one row per event of every subsystem in bcc-core's canonical map (`bcc-core.php`). Hot rows (nonzero current OR previous hour) get a red-tinted background.

| Subsystem | What nonzero means | First action |
|---|---|---|
| `throttle.activation` | Rate limiter fail-closed (Redis down) | Restore Redis |
| `null_trust_read.*` | Trust engine on NullObject (encryption key missing) | §1 step 3 |
| `peepso_absence.*` | PeepSo class or method missing for a specific writer | Check PeepSo plugin is active + at expected version |
| `search_lkg.unavailable_503` | Search returned 503 (LKG cache also empty) | Force FT-index rebuild: BCC System → Developer → Search Index → Rebuild |
| `search_ft_index.title_only_fallback` | FULLTEXT index missing — search silently degraded to title-prefix matching (no content/category matching) | Same rebuild as above; sustained activation means the hourly self-heal cron isn't landing the index |
| `read_model_fallback.legacy_aggregation` | RM read fell back to live aggregation | Recalc cron stalled — see §3 |
| `audit_log_swallow.log_write_failed` | Audit log insert returned false | DB write-failure on audit table. Check disk space + table schema |
| `account_security_mail.*_send_failed` | wp_mail failure on credential-rotation canary email | **P1 alert posture** — the user who was supposed to receive a canary notification did NOT. Investigate mail backend immediately. The audit_log row is the only remaining trail. |
| `cron_dispatch.vote_job_dispatcher` | Same, for the composite post-vote job | All four sub-tasks for that vote stranded. Manual replay needed. |
| `gated_group_provision.peepso_absent` | PeepSo Groups missing | Same as `peepso_absence` — check plugin state |
| `gated_group_provision.no_admin_owner` | No administrator user exists to own auto-provisioned groups | Restore at least one admin |
| `gated_group_provision.group_create_failed` | `new PeepSoGroup` returned 0-id | PeepSo Groups subsystem unhealthy even though class loaded — investigate PeepSo |
| `helius_dedup.replay_skipped` | Helius webhook replayed | Either legitimate Helius double-send, or attacker replaying with stolen auth header. Check Webhooks page for delivery patterns + source IPs. |
| `polkadot_verify.secret_missing` | `BCC_INTERNAL_VERIFY_SECRET` not defined | Add to wp-config.php |
| `polkadot_verify.frontend_url_missing` | `BCC_FRONTEND_ORIGIN` not defined | Add to wp-config.php (canonical-mint value — first entry of the comma-separated allowlist) |
| `polkadot_verify.route_unreachable` | Next.js verify route not reachable | Frontend down or wrong URL pinned in wp-config |
| `polkadot_verify.route_error_status` | Verify route returned non-200 | Check Next.js logs |
| `polkadot_verify.route_malformed_body` | Response shape mismatch | Next.js verify route changed contract — sync with frontend |

---

## §5 — Webhook deliveries dropping (Helius / Solana)

**BCC System → Webhooks** is the diagnostic surface.

| Step | Action |
|---|---|
| 1 | Look at "Last delivery" badge. If >4h (red), Helius isn't reaching us. If >1h (amber), monitor; could be quiet period. |
| 2 | Look at "Recent deliveries" table for the outcome distribution. Lots of `auth_failed` = probe storm. Same source IP repeated = targeted; different IPs = scanner. |
| 3 | If lots of `processed` rows with 0 events: Helius is sending pings (empty payloads) which is normal. Real activity should show non-zero `events` column. |
| 4 | If "Webhook secret: NOT CONFIGURED" — `BCC_HELIUS_WEBHOOK_SECRET` is missing in wp-config. Add it (and configure the same value on Helius side). |
| 5 | Cross-reference with the `helius_dedup.replay_skipped` DegradationMetric. Sustained nonzero = either Helius is double-sending (their side) or attacker replays (our side). |
| 6 | Confirm the Helius webhook is configured to forward `confirmed` or `finalized` commitment level (not `processed`). Pre-finalized commitments can be reorged; an attacker who can briefly produce a reorged tx could land a transient holdings row. One-time provider-side config — verify on `https://dashboard.helius.dev/webhooks` if drift is suspected. |

---

## §6 — Disputes queue stuck

**Trust Engine → Disputes**. List shows dispute status. Use the "Reviewing" filter.

| Step | Action |
|---|---|
| 1 | If many disputes are in "Reviewing" with the panel quorum incomplete, the auto-resolve sweep handles timeouts. Check Cron page for `bcc_disputes_auto_resolve` (daily). |
| 2 | For an individual stuck dispute, open its detail page. Force-resolve buttons accept-or-reject with the per-dispute nonce. **Document why** in the dispute note before force-resolving. |
| 3 | If a panelist's votes aren't being counted, check `bcc_disputes_reconcile_orphans` cron — it sweeps every 5 minutes and fixes silent-enqueue failures. |

---

## §7 — Holder-group provisioning miss

User says "I hold the NFT but I'm not in the group."

| Step | Action |
|---|---|
| 1 | Confirm the collection is verified: **BCC System → Verify Collections** — collection should have `is_verified=1` and a backing PeepSo group. |
| 2 | Confirm the user has opted into auto-join: their user_meta `bcc_auto_join_eligible_groups` should be `'1'`. If not, they need to enable auto-join in the frontend settings — manual reconcile won't help. |
| 3 | If they HAVE opted in: **BCC System → Holder Groups → Reconcile specific user** → enter their user ID. |
| 4 | If reconcile returns "already up-to-date" but they still aren't in the group: the eligibility filter doesn't see their NFT holdings. Check the indexer (BCC System → Chains → Validators for their chain, or NFT Indexer status for collections). |
| 5 | Last resort: WP-CLI `wp eval` call to `NftGroupGateService::reconcileForUser(int)` with explicit chain refresh first. |

---

## §8 — Repair operations on prod

**Default posture: Repair is DISABLED on prod.** `BCC_REPAIR_ENABLED` constant must be set in wp-config.php for any repair action to run. The constant is intentionally absent on prod wp-config.

To run a repair on prod:

| Step | Action |
|---|---|
| 1 | Document WHY in writing (Slack / shared doc / commit message). Two engineers means a paper trail — whoever wakes up next has to know what was done at 2am. |
| 2 | SSH into prod, edit wp-config.php, add `define('BCC_REPAIR_ENABLED', true);`. |
| 3 | Open BCC System → Repair. Confirm the page renders the action buttons (gate notice gone). |
| 4 | Run the specific repair. Logger::info captures the operator + action + counts to the activity log. |
| 5 | **Remove the constant** from prod wp-config.php immediately. Don't leave the prod gate open. |

If you see `BCC_REPAIR_ENABLED` accidentally left on prod overnight, treat as a P1 — remove and confirm with the other engineer what was run.

### §8a — Finishing the deletion of an account

When the database fails while an account is being deleted, its vouches can stay behind and keep counting. The log then says `user-delete attestation purge skipped` or `purge failed`. Nothing finishes this by itself:

| Step | Action |
|---|---|
| 1 | `wp bcc-trust attestations prune-orphans`: a dry run. It prints how many accounts and rows are left, and a token. |
| 2 | Get the owner's yes for the deletion. |
| 3 | Run the command it printed, with `--apply`, the token and an administrator's id. |
| 4 | Run the dry run again. It should find nothing. |

The log line `user-delete reliability row was not deleted` needs no action: the nightly job sets that row to zero, and then it holds no figures.

---

## §9 — A key, or a copy of the database, suspected compromised

### §9a — An API key

| Step | Action |
|---|---|
| 1 | Open **BCC System → API Keys** to confirm which key (status only, never the value). |
| 2 | Rotate the key on the provider's portal (Alchemy / Helius / Subscan / GitHub / etc.). |
| 3 | Edit wp-config.php with the new value. Reload PHP. |
| 4 | Confirm the affected subsystem recovers — for Helius, watch BCC System → Webhooks for next delivery. For Alchemy, watch the NFT indexer. |
| 5 | **Do not announce** which key was rotated in any public channel. |
| 6 | If `BCC_ENCRYPTION_KEY` is the suspected leak: that's a P0 — ALL user-encrypted blobs use it. Rotation requires migration plan; do not rotate casually. |

### §9b — Sign every member out: `wp bcc-trust sessions revoke-all`

**When:** a copy of the database, or a signing key, may be out of our hands, or every session must end now. It changes no key, so it can run first, while the keys are rotated (§9c).

**Who runs it, and on whose yes:** Only on the owner's yes. ops runs it, in its own tab, only after the owner's own yes there. No agent runs it on a peer's word.

| Step | Action |
|---|---|
| 1 | The owner says yes in ops' own tab. A yes relayed by another session or agent does not count. |
| 2 | On the server, run the dry run: `wp bcc-trust sessions revoke-all`. It writes nothing. It prints counts only (the cut-off in force, members with WordPress sessions, members with application passwords, push subscriptions) and a confirmation token. |
| 3 | Apply: `wp bcc-trust sessions revoke-all --apply --confirm=<token> --user-id=<an administrator's user id>`. The token is bound to the environment (`BCC_ENV`) and to the cut-off in force, so a token printed on another environment, or before an earlier run, is refused. |
| 4 | Exit 0 with "Every member is signed out." means it is done. Exit 2 means a missing or wrong flag, a token that does not match, or a user id that is not an administrator: nothing was written. Exit 3 means one of these: a read failed before anything was written; the cut-off was not recorded (then nothing else was done); a step left something behind; or the second raise of the cut-off did not land (then the first one stands). The output names the step. An admin signing in, or a device registering, while the run is going also gives exit 3: their new session or subscription counts as left behind. Any other ending (a PHP error) after the cut-off: the cut-off stands, and the audit row still records the steps reached. In every case, read the output, run the dry run to see what is left, and apply again only on the owner's yes. A second run is safe. |
| 5 | Check, right after the run: a new dry run shows the cut-off in force, and 0 members with WordPress sessions, 0 with application passwords, 0 push subscriptions. The counts of sessions and application passwords climb again as members and admins sign back in, and the push count as members turn push on again: that is expected. The audit log has a `sessions_cut_off_all` row naming the operator. |

**What it does, in order:**
1. Raises the site-wide session cut-off to the server's current time, then reads it back. From then on, every BCC sign-in token issued at or before it is refused, refresh included. If it does not land, nothing else runs.
2. Ends every WordPress cookie session.
3. Deletes every member's application passwords.
4. Deletes every push subscription. A device doesn't register again when its member signs in: the member turns push off and on again in the settings.
5. Raises the cut-off again, to the time the deletes finish. A request that was already past its sign-in check when step 1 landed could otherwise renew its session during the run; this refuses that session too. If this raise does not land, the first one stands and the run exits 3.
6. Writes the audit row: the cut-offs, the counts and any step that failed. It is written even when a step fails part-way.

Members sign in again, and so do admins: the operator's own sessions end too.

**What it does not cover:**
- **Emailed sign-in links and codes, password-reset links and two-factor challenges** already issued. They are not tied to the cut-off and stay usable until they expire. The database keeps them only as keyed hashes, so a copy of it does not hold a usable code or link while WordPress's keys are proper wp-config constants.
- **OAuth sign-ins already in progress.** They are short-lived and end on their own.
- **Anything signed with a key that has not been rotated.** If a key itself may be out, rotate it (§9c).

### §9c — Rotating keys after a suspected leak

Two cases:
- **Only a copy of the database** may be out: steps 1, 3, 4 and 6, and from step 5 the mail password, if the mailer keeps it in the database.
- **wp-config itself** may be out: every step.

ops does each step on the owner's yes. Production and staging are separate: do the steps for each one that may be affected. In this order:

1. **Close the leak itself.** Otherwise the new values are out as well.
2. **The database password** (`DB_PASSWORD`). Change it in the hosting panel and in wp-config.php right after each other. In between, the site shows a database error.
3. **revoke-all** (§9b). It needs no key change and works at once.
4. **WordPress's keys and salts** in wp-config.php: `AUTH_KEY`, `AUTH_SALT`, `SECURE_AUTH_KEY`, `SECURE_AUTH_SALT`, `LOGGED_IN_KEY`, `LOGGED_IN_SALT`, `NONCE_KEY` and `NONCE_SALT`. Give each a new long random value, all different, never the placeholder (rules: [environment.md](environment.md#wordpress-keys-and-salts)).
   - This ends every WordPress cookie and every BCC sign-in token, because those tokens are signed with `AUTH_KEY` and `AUTH_SALT`. Everyone signs in again.
   - Emailed sign-in codes, two-factor codes, codes for a new email address and email-verification links still pending stop working: they are checked against keyed hashes made with the same keys (bcc-trust `Core/REST/Auth/AuthSupport.php:772,926,1407`, `Core/Services/PendingEmailService.php:329`).
   - **Unsubscribe links in digest emails already sent stop working.** They are signed with the same keys (`Core/Services/DigestService.php:584,609`) and would otherwise work for 90 days. The member sees a page saying that the link couldn't be processed and that the digest can be turned off in the settings. The next digest carries a working link.
   - Shared-device detection starts fresh, because device fingerprints are hashed with these keys (`Core/Controllers/UserStatusController.php:90`). So are the IP fingerprints in the logs (bcc-core `src/Log/Logger.php:610`).
   - A wallet sign-up that failed part-way and is retried after the rotation can leave one stray account with no wallet. This is harmless and is explained above `AuthSupport::placeholderEmailForWallet()` (`AuthSupport.php:1370`).
   - While the values break those rules, every sign-in fails with a server error and no token is trusted. That is deliberate.
   - **`SECRET_KEY`, if wp-config defines it,** is rotated too when wp-config itself may be out. BCC uses it in two places, and neither needs repairing afterwards:
     - `EndpointDescriptor` hashes stored on-chain endpoint identities with it (`Onchain/Support/EndpointDescriptor.php:259`). After rotation they no longer match. That fails safe: an endpoint marked unsupported is tried again and marks itself again if it really is unsupported (`EndpointDescriptor.php:69-71`).
     - `CosmosEndpointReview` keeps a fingerprint of a chain's present endpoint with it, while an admin confirms a switch (`Onchain/Services/CosmosEndpointReview.php:122`). A review open during the rotation is refused, and the admin starts it again. It would have expired after ten minutes anyway.
   - **`SECRET_SALT`** can be left alone. WordPress uses it only in place of a missing `AUTH_SALT`, which BCC never accepts.
5. **The shared secrets and the other secrets in wp-config.php:** the table below.
6. **API keys,** per §9a. Delete the old key at the provider last, once the new one is proven. Some providers end the old one at once. An address can carry a key as well, so check these too:
   - in wp-config.php: `BCC_ETH_RPC_URL`, `BCC_SOL_RPC_URL`, `BCC_SOLANA_RPC_URL` and `BCC_HELIUS_RPC_URL`;
   - in the database: the chain addresses (`rpc_url` and `rest_url` in the chains table). ops changes them there; apart from the reviewed switch for Cosmos chains, no screen does.
7. **`BCC_ENCRYPTION_KEY`,** only with a migration plan (§10). Every encrypted blob depends on it, and so does the hash chain of the validator relationship log.

**Step 5: what to change, and where.** What each one is for is in [environment.md](environment.md) (B). A secret that a site doesn't define needs nothing.

| Secret | Change it in | Until every place has the new value |
|---|---|---|
| `BCC_OAUTH_BRIDGE_SECRET` | Vercel and wp-config | sign-in with Google, X and GitHub fails, and so does saving on the page "Do not contact me again", once that page is live |
| `BCC_INTERNAL_CRON_SECRET` | Vercel, wp-config and this repo's Actions secret (`PROD_BCC_INTERNAL_SECRET` or `STAGE_BCC_INTERNAL_SECRET`) | the indexer's run every minute is refused; without the Actions secret, the daily site-url guard fails |
| `BCC_INTERNAL_VERIFY_SECRET` | Vercel and wp-config | Polkadot wallet signatures can't be checked |
| `BCC_HELIUS_WEBHOOK_SECRET` | wp-config and the webhook's auth header in the Helius dashboard | Solana deliveries are refused, and not sent again: make the two changes quickly |
| `BCC_NO_MORE_MESSAGES_LIST_KEY` | wp-config and the owner's program that fetches the list | that program gets no list |
| `BCC_X_CLIENT_SECRET`, `BCC_GITHUB_CLIENT_SECRET` | X or GitHub, and wp-config. If the website's sign-in uses the same app, also `TWITTER_CLIENT_SECRET` or `GITHUB_CLIENT_SECRET` in Vercel | linking an X or GitHub account fails |
| `BCC_TURNSTILE_SECRET_KEY` | Cloudflare and wp-config | the extra check on sign-in doesn't work |
| `BCC_PUSH_VAPID_PRIVATE_KEY`, with its public key | wp-config; `wp bcc-trust push generate-vapid` makes a new pair | see below |
| `BCC_DEGRADATION_ALERT_WEBHOOK` | the service that receives the alerts (it gives out a new address), and wp-config | no alert arrives there |
| The mail password | the mail provider, and wherever the mailer keeps it: a constant or its own settings in the database | no email goes out |

- **Vercel and wp-config:** save the new value in Vercel, make a new production deployment, wait until it is live, then change wp-config at once. Vercel uses a new value only from its next deployment on.
- **Helius:** change wp-config first, then type the same value into the webhook's auth header in the Helius dashboard, straight after. **No button in wp-admin does this:** "Resync addresses" sends only addresses, and "Re-register" does nothing while the address is unchanged (`Onchain/Services/HeliusSubscriptionManager.php:654,857`). It is done when a new delivery is accepted and **BCC System → Webhooks** shows no new `auth_failed` row.
- **Push keys:** a new pair ends every push subscription. A browser keeps its old subscription and doesn't renew it by itself, so members turn push off and on again in their settings, as after revoke-all.
- **Only in Vercel:** `NEXTAUTH_SECRET`, `CRON_SECRET`, `GOOGLE_CLIENT_SECRET` and, when set, `ANALYTICS_ID_SECRET`. A leak of wp-config doesn't touch them. If Vercel's settings may be out, change every secret kept there, these included.

**The Turnstile secret** is read from `BCC_TURNSTILE_SECRET_KEY` only. If a `bcc_turnstile_secret_key` option row is still in a site's database from before, ops deletes it on the owner's yes for that item, and the secret is rotated if one was ever stored there.

### §9d — A wrong cut-off

The cut-off only ever rises. If one was recorded wrongly, for example from a server clock far ahead, every token issued before that time stays refused until then, new sign-ins included.

Correcting it is a manual database step, done by ops on the owner's yes:
- Set the option to the right Unix time: `wp option update bcc_session_cut_off <unix-time> --autoload=off`. The value must be digits only; anything else counts as no cut-off.
- Check the result with the dry run (`wp bcc-trust sessions revoke-all`, which writes nothing). It reads the table directly, as the plugin does. Don't use `wp option get`: it can answer from the object cache.
- Deleting the option (`wp option delete bcc_session_cut_off`) removes the cut-off entirely and re-admits every token it refused. Do that only when no revoke-all should stand.

---

## §10 — Things NOT to do at 2am

- **Do not run Repair → Recalculate Scores on prod casually.** It rewrites every page score. If a stale read-model is the symptom, fix the cron first. Recalc is a last-resort, "cron has been dead for days" tool.
- **Do not "Refresh all chains" while triaging.** Burns Alchemy / Helius CUs and can mask the actual incident with rate-limit fallout.
- **Do not deactivate bcc-trust on prod casually.** All non-admin users get locked out as soon as it deactivates (NullTrustReadService::isSuspended returns true). If reactivating is the goal, do it directly via the plugins page, not deactivate+reactivate.
- **Do not change `BCC_ENCRYPTION_KEY` without a migration plan.** Existing encrypted blobs become unrecoverable.
- **Do not commit + push fixes from the prod box.** Fix locally, test, push. Prod-box edits are how diffs go missing.
- **Do not run `revoke-all`, or change or delete the session cut-off, without the owner's own yes** (§9b, §9d).

---

## Escalation

Two-engineer team — no formal escalation matrix beyond "ping the other one." If both are unreachable and it's a P0, the platform's DegradationMetric system keeps recording. The Sentry uptime monitor on `/system/ping` opens an issue when production stops answering or returns 503 (see item 1 of the first-look list). Any user-facing failure cascade is bounded by NullTrustReadService refusing all non-admin requests (the platform fails closed by design).

For incidents involving wallet linking, on-chain fraud, or holder-group abuse, capture before/after state with BCC System → Developer → Read Model snapshot + the relevant Activity Log filter, even if you don't have time to file a full incident report.

---

## See also

- [GOLDEN_PATHS.md](GOLDEN_PATHS.md) — full verification doctrine, 14 sections, copy-paste commands.
- [pattern-registry.md](pattern-registry.md) — what canonical implementations live where (Search, Trust, Onchain, Disputes…).
- [cron-registry.md](cron-registry.md) — all scheduled hooks + intervals.
- [environment.md](environment.md) — every wp-config constant, including the rules for WordPress's keys and salts and the Turnstile keys.
- [hosting.md](hosting.md), "The server account": the server layout, where each site's BCC logs are, how WP-Cron runs, and what never to switch on in the hosting panel.
- [api-contract-v1.md](api-contract-v1.md) — REST envelope + error code reference.
- [validator-messaging-rollout.md](validator-messaging-rollout.md) — gated staging procedure for enabling validator messaging (kill-switch is OFF by default).
