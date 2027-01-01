# GOLDEN_PATHS.md — BCC Operational Verification Doctrine

**Status:** living document. Last verified end-to-end on 2026-05-13.
**Owner:** anyone with operator access. **Do not bypass — do not gloss over a section just because "we know it works."**

This file is the canonical, evergreen runbook for verifying every operationally-load-bearing path on the Blue Collar Crypto platform. It exists so that any contributor — present or future — can, without tribal knowledge:

- confirm a single subsystem is healthy on this install
- diagnose where a failure lives when something breaks
- prove to themselves the platform is operating as designed before approving a release

This is **not** a tutorial. Each section assumes you can read PHP/TypeScript and have shell access. This is **not** a regression suite. It is the smallest set of checks that, taken together, exercise the load-bearing seams.

If a procedure in this document fails on the current branch and you cannot explain why, **stop and ask before proceeding.** A failed procedure is a real signal, not a flake.

---

## Prerequisites

- **WordPress + bcc-trust running.** Local-by-Flywheel site at `http://blue-collar-crypto-custom.local`. `wp-admin` loads. `bcc-core`, `bcc-trust`, and the PeepSo family (`peepso` + `peepso-*` modules) all active.
- **Next.js dev server running.** `cd bcc-frontend && npm run dev` → reachable at `http://localhost:3000`.
- **`BCC_FRONTEND_ORIGIN` set** in `wp-config.php` to `http://localhost:3000`.
- **At least one test user** signed up + onboarded.
- **wp-cli reachable.** Local-by-Flywheel ships wp-cli.phar under its Studio data dir. The portable form below works from any working tree:

  ```bash
  # macOS / Linux: WP-CLI is usually on PATH already.
  wp eval 'echo "ok\n";'

  # Windows / Local-by-Flywheel: bundle path varies per install. The
  # canonical pattern (verified 2026-05-13 on this dev box) is:
  PHP="<lightning-services>/php-8.2.30+1/bin/win64/php.exe"
  PHPINI="<Local-run-conf>/conf/php/php.ini"
  WPCLI="<Studio/server-files>/wp-cli.phar"
  # The port is per-site (Local's Database tab); docs/dev-setup.md has you
  # set it once as BCC_LOCAL_MYSQL_PORT. Unset, this stops with that reason
  # instead of letting PHP fall back to 3306.
  "$PHP" -c "$PHPINI" -d mysqli.default_port="${BCC_LOCAL_MYSQL_PORT:?set BCC_LOCAL_MYSQL_PORT, see docs/dev-setup.md}" "$WPCLI" eval 'echo "ok\n";'
  ```

  If running into "No such file or directory," the Local paths have changed (Local rotates the conf-dir hash). Use:
  - `find "$HOME/AppData/Roaming/Local" -name "wp-cli.phar"` (Windows)
  - `find "$HOME/Library/Application Support/Local" -name "wp-cli.phar"` (macOS)
  - The MySQL port is per-site and lives in Local's site UI (Database tab). Keep `BCC_LOCAL_MYSQL_PORT` set to it (docs/dev-setup.md); the example passes it as `-d mysqli.default_port=…`.

  Throughout this document, commands are written as `wp eval '...'` for brevity. Substitute the full PHP+phar invocation if running on Windows.

- **Background commands are not OK in this runbook.** Every check is synchronous so you can see the result before moving on.

---

## Section 1 — Auth Critical Path

**What this verifies.** The signup → JWT mint → bridge into NextAuth session → Bearer-token-protected REST works end-to-end. This is the load-bearing seam between the WordPress origin and the headless SPA.

**Constitutional law verified:** §I (WordPress is the user-account primitive), §IV.12 (NextAuth is the SPA's only session manager), §VI.22 (`bcc-core/src/Crypto/*` is the only signature verifier).

### 1.1 Sanity-check the JWT TTL alignment

```bash
wp eval '
$ttl = \BCC\Trust\Core\Support\JwtToken::TTL_SECONDS;
echo "JWT TTL_SECONDS = $ttl ( " . round($ttl / 86400, 1) . " days)" . PHP_EOL;
echo "Expected: 604800 (7 days) for V1." . PHP_EOL;
'
```

**Expected:** `JWT TTL_SECONDS = 604800 (7.0 days)`.

**Failure means:** Someone tightened or relaxed the JWT lifetime without filing a refresh-flow plan. Per `AuthSupport::JWT_TTL_SECONDS` docblock, tightening requires (a) `/auth/refresh` endpoint, (b) NextAuth silent-refresh, (c) rotating refresh-token store. The first two exist (see 1.3 and 1.5); the third does not.

### 1.2 Sign in via the SPA

Browser steps:

1. Open `http://localhost:3000/login` in a private/incognito window.
2. Submit email + password for a test account.
3. Confirm redirect to `/` (the Floor) and the header shows the operator handle.

**Expected:** `POST /api/auth/callback/credentials` returns 200; `getSession()` returns `{ user, bccToken: <non-empty>, bccTokenExpiresAt: <number ms epoch> }`.

**Failure means:** Either `/auth/login` is broken, `JwtToken::encode` is failing, or the NextAuth credentials provider's `authorize()` callback is shape-mismatched against `AuthTokenResponse`. Investigate `bcc-frontend/src/lib/auth.ts:47-114` and `app/Domain/Core/REST/AuthEndpoint.php`'s login handler.

### 1.3 Confirm how the sign-in stands

Run in browser devtools after sign-in:

```js
const s = await (await fetch('/api/auth/session', { credentials: 'include' })).json();
const remainingMs = (s.bccTokenExpiresAt ?? 0) - Date.now();
const remainingDays = remainingMs / 86400000;
console.log({ remainingDays, standing: s.bccSignIn, bccTokenIsEmpty: s.bccToken === '' });
```

**Expected:** `remainingDays ≈ 7.0`, `standing: 'live'`, `bccTokenIsEmpty: false`. From a day after sign-in `standing` is `'renew-soon'`, until the next call has renewed the token in the background.

**Failure means:** `signInStanding()` in `bcc-frontend/src/lib/auth.ts` judged the token wrongly. An empty `bccToken` is correct only once the token has ended: `'renew-now'` in the first 24 hours after that (the token is then in `bccEndedToken`), `'over'` later. If `bccTokenIsEmpty: true` and `remainingDays > 0`, the expiry math diverged, or this computer's clock is wrong (`standing` goes by the server's clock). The four states are described in [pattern-registry.md](pattern-registry.md), "NextAuth token-refresh path".

### 1.4 Bearer auth round-trip

```js
const s = await (await fetch('/api/auth/session', { credentials: 'include' })).json();
const r = await fetch('http://blue-collar-crypto-custom.local/wp-json/bcc/v1/me/account/email', {
  method: 'PATCH',
  headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${s.bccToken}` },
  body: JSON.stringify({ email: 'unused@example.com', current_password: 'definitely_wrong' }),
});
console.log({ status: r.status, body: await r.json() });
```

**Expected:** `status: 422`, `body.error.code: 'bcc_invalid_request'` (the current-password gate rejected the wrong password — that's success: it means auth was accepted, request was routed, and `verifyCurrentPassword` ran).

**Failure means:**
- `401` → JWT not accepted. Check `BearerAuth` middleware + `wp_salt('auth')` configured.
- `405` → route not registered. Plugin not loaded?
- `404` → namespace/path drift.
- 500 with `bcc_unknown` → uncaught PHP exception in the endpoint pipeline.

**Recovery:** see Section 1.1 / 1.2; if the JWT bridge is broken, fall back to logging in via the SPA and re-running the test.

### 1.5 Silent-refresh round-trip (Phase β.3)

The `/bcc/v1/auth/refresh` endpoint exchanges a near-expiry-or-recently-expired JWT for a fresh one. `JwtToken::REFRESH_GRACE_SECONDS = 86400` allows up to 1 day of post-exp survivability so a mobile client that's been backgrounded across the 7-day TTL doesn't force a re-login.

Browser steps (signed in):

```js
const s1 = await (await fetch('/api/auth/session', { credentials: 'include' })).json();
const wp = 'http://blue-collar-crypto-custom.local';

// 1. Happy path
const r1 = await fetch(`${wp}/wp-json/bcc/v1/auth/refresh`, {
  method: 'POST',
  headers: { Authorization: `Bearer ${s1.bccToken}` },
});
const fresh = (await r1.json())?.data?.token;
console.log({ status: r1.status, tokenChanged: fresh !== s1.bccToken });

// 2. Negative paths
const r2 = await fetch(`${wp}/wp-json/bcc/v1/auth/refresh`, { method: 'POST' });
const r3 = await fetch(`${wp}/wp-json/bcc/v1/auth/refresh`, {
  method: 'POST',
  headers: { Authorization: 'Bearer xyz.malformed.token' },
});
console.log({ missing: r2.status, malformed: r3.status });
```

**Expected:**
- Happy path: `status: 200, tokenChanged: true`, fresh token has the canonical `{data, _meta}` envelope.
- Missing bearer: `401 bcc_unauthorized`.
- Malformed bearer: `401 bcc_unauthorized` (every JWT failure mode collapses to one code — no info leak).

**Failure means:**
- 200 with `tokenChanged: false` → endpoint returned the original token. Decoder isn't reaching `JwtToken::encode`. Check the handler at `AuthEndpoint::refresh`.
- 401 on happy path with valid bearer → either the bearer is already past `REFRESH_GRACE_SECONDS + TTL_SECONDS` (real expiry; re-login required), or signature / revocation / suspended-user gate blocked. Check `wp-content/debug.log`.
- 429 → Throttle bucket exhausted. The limit is 30/60s: per member while the token is live, per network once it has ended; an integration smoke shouldn't trip it unless re-run rapidly.

### 1.6 Full SPA refresh-on-401 chain

Verifies the client.ts retry-on-401 + NextAuth session-update merge end-to-end. The session-update path has TWO load-bearing requirements that NextAuth 4.x silently no-ops if either is omitted:

1. Body must include `csrfToken` from `GET /api/auth/csrf`.
2. Payload must be wrapped under `data:` — NextAuth unwraps that and passes it as `session` to the jwt callback when `trigger === 'update'`.

Both gotchas are documented in `bcc-frontend/src/lib/auth/session-update.ts`, which writes the session for the renewal, a new password, an email change and removing a wallet.

Browser steps (signed in):

```js
const s1 = await (await fetch('/api/auth/session', { credentials: 'include' })).json();
const wp = 'http://blue-collar-crypto-custom.local';

// 1. Refresh
const r = await fetch(`${wp}/wp-json/bcc/v1/auth/refresh`, {
  method: 'POST',
  headers: { Authorization: `Bearer ${s1.bccToken}` },
});
const refreshed = await r.json();
const fresh = refreshed.data.token;
const newExp = Date.now() + refreshed.data.expires_in * 1000;

// 2. CSRF + session update (the two-gotcha shape)
const { csrfToken } = await (await fetch('/api/auth/csrf', { credentials: 'include' })).json();
await fetch('/api/auth/session', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  credentials: 'include',
  body: JSON.stringify({
    csrfToken,
    data: { bccToken: fresh, bccTokenExpiresAt: newExp },
  }),
});

// 3. Re-read session
await new Promise(r => setTimeout(r, 200));
const s2 = await (await fetch('/api/auth/session', { credentials: 'include' })).json();
console.log({
  tokenChanged: s1.bccToken !== s2.bccToken,
  sessionCarriesFreshToken: s2.bccToken === fresh,
  expAdvanced: s2.bccTokenExpiresAt > s1.bccTokenExpiresAt,
});
```

**Expected:** every field `true`.

**Failure means:**
- `tokenChanged: true` but `sessionCarriesFreshToken: false` → NextAuth received the update but didn't merge. Most likely cause: missing `csrfToken` OR missing `data:` wrapper. Both are required.
- `tokenChanged: false` → refresh endpoint is broken (see Section 1.5).
- `expAdvanced: false` → the jwt callback in `auth.ts` isn't taking over the new end. It reads it from the token itself, and uses `session.bccTokenExpiresAt` from the merge payload only when the token can't be read. Check the `trigger === 'update'` branch.

---

## Section 2 — Account Security Flows

**What this verifies.** Credential rotation (email/password/delete) is rate-limited, audit-logged, AND emits a side-channel security email. This is the most security-relevant surface on the platform.

**Constitutional law verified:** §VIII.30 (audit logging never breaks the mutation path), Pattern-registry §"Destructive mutation hardening" invariant 5 (side-channel security email).

### 2.1 Email change — full forensic chain

An email change is **two steps** (verify-before-promote): the request holds the new address pending and mails a 6-digit code to the **new** address; only the code applies the change.

Browser: navigate to `http://localhost:3000/settings/account`, fill the Change Email form with a valid new email + the test user's current password, click Save email.

**Step 1 — the request must NOT change anything yet.** Before entering the code:

```bash
wp eval '
global $wpdb;
$req = $wpdb->get_row("SELECT id, user_id, created_at FROM {$wpdb->prefix}bcc_trust_activity WHERE action = \"account_email_change_requested\" ORDER BY id DESC LIMIT 1");
echo "Latest account_email_change_requested: " . ($req ? "id={$req->id} user={$req->user_id} at={$req->created_at}" : "(none)") . PHP_EOL;
if ($req) {
    $u = get_userdata((int) $req->user_id);
    echo "user_email (must still be the OLD one): " . ($u ? $u->user_email : "(user gone)") . PHP_EOL;
}
'
```

Expected: a `account_email_change_requested` row within the last minute, `user_email` still the **old** address, and in Mailpit one "Confirm your new email address" mail to the **new** address carrying the code. If `user_email` already changed, the pending step is broken — that is the pre-hijack hole this two-step flow closes.

**Step 2 — enter the code** from that mail in the Settings form. Then inspect the trail:

```bash
wp eval '
global $wpdb;

// 1) Audit row landed? (written on CONFIRM, not on the request)
$row = $wpdb->get_row("SELECT id, user_id, action, created_at FROM {$wpdb->prefix}bcc_trust_activity WHERE action = \"account_email_changed\" ORDER BY id DESC LIMIT 1");
echo "Latest account_email_changed: " . ($row ? "id={$row->id} user={$row->user_id} at={$row->created_at}" : "(none)") . PHP_EOL;

// 2) wp_users actually updated?
if ($row) {
    $u = get_userdata((int) $row->user_id);
    echo "Current user_email: " . ($u ? $u->user_email : "(user gone)") . PHP_EOL;
}

// 3) Mail subsystem health (no degradation events = success)
$dm = apply_filters("bcc_system_health", []);
$ev = $dm["degradation_metrics"]["subsystems"]["account_security_mail"]["email_changed_send_failed"]["current"] ?? 0;
echo "email_changed_send_failed in current bucket: $ev" . PHP_EOL;
'
```

**Expected:**
- `Latest account_email_changed: id=N user=U at=YYYY-...` matching the code entry within the last minute.
- `Current user_email:` matches the new email.
- `email_changed_send_failed in current bucket: 0`.
- The SPA stays signed in: the confirm response carries a fresh token (every earlier bearer token for the account was revoked) and the SPA must have stored it. Being signed out right after confirming means the token was not swapped in.

**Failure means:**
- Missing audit row → `AuditLogger::log` failed silently (check `DegradationMetrics::record('audit_log_swallow', 'log_write_failed')` count — see Section 4).
- Stale `user_email` → the confirm did not apply: check the response of `POST /me/account/email/verify` (`422` wrong code — the pending change is kept, retry; `400` nothing pending — expired after 15 min or superseded by a newer request, start again; `409` the address was taken meanwhile).
- `email_changed_send_failed > 0` → `wp_mail` is failing. Check Local's Mailpit UI (typically `http://localhost:<mailpit-port>`) or `wp-content/bcc-logs/`.

**Authoritative artifacts:**
- `wp_bcc_trust_activity` row (canonical accountability)
- `wp_users.user_email` (canonical user state)
- Mailpit inboxes for both old + new addresses (canonical canary)

**Rollback / recovery:**
- If the audit row landed but the email didn't, `wp user update <id> --user_email=<old>` restores the user; the audit row records the intent and is forensically preserved.
- If the email landed but the audit row didn't, this is a §VIII.30 alignment issue — investigate via Section 4.

### 2.2 Password change

Same forensic shape:

```bash
wp eval '
global $wpdb;
$row = $wpdb->get_row("SELECT id, user_id, created_at FROM {$wpdb->prefix}bcc_trust_activity WHERE action = \"account_password_changed\" ORDER BY id DESC LIMIT 1");
echo "Latest account_password_changed: " . ($row ? "id={$row->id} user={$row->user_id} at={$row->created_at}" : "(none)") . PHP_EOL;
'
```

After a Save Password click, expect a fresh row with `created_at` matching the click.

**Failure means:** same diagnostic flow as 2.1.

### 2.3 Account deletion — capture-before-delete invariant

The mailer requires `email + display_name` captured BEFORE `wp_delete_user` because `get_userdata` returns false after deletion. Verify the capture by running the dev forensic test below, NOT by deleting a real account.

```bash
wp eval '
$rc = new ReflectionMethod("\\BCC\\Trust\\Core\\REST\\MyAccountEndpoint", "deleteAccount");
$src = file($rc->getFileName());
$body = implode("", array_slice($src, $rc->getStartLine() - 1, $rc->getEndLine() - $rc->getStartLine() + 1));
$captureBeforeDelete = (strpos($body, "get_userdata(\$userId)") !== false && strpos($body, "wp_delete_user(\$userId)") !== false);
$idx_get = strpos($body, "get_userdata(\$userId)");
$idx_del = strpos($body, "wp_delete_user(\$userId)");
echo "get_userdata before wp_delete_user: " . ($idx_get < $idx_del ? "YES" : "NO") . PHP_EOL;
'
```

**Expected:** `YES`.

**Failure means:** Someone reordered the deletion path. The mailer cannot send the canary email if the user record is gone before capture. This is a security regression — STOP and revert.

---

## Section 3 — Activity / Floor Write Path

**What this verifies.** The PeepSo write boundary (`bcc-core/src/PeepSo/*Writer.php`) is the only legal path for `peepso_*` table mutations.

**Constitutional law verified:** §II.6 (single graph rule), §II.7 (`PeepSoGroupWriter::join` bypasses approval — server-side gate required).

### 3.1 Confirm the boundary is intact

```bash
# Find any non-Writer file in bcc-* plugins that writes to peepso_* tables.
# Should return ZERO results.
grep -rn --include='*.php' -E 'wpdb->(insert|update|delete|query|prepare).*peepso_' \
  "app/public/wp-content/plugins/bcc-core/src" \
  "app/public/wp-content/plugins/bcc-trust/app" \
  "app/public/wp-content/plugins/bcc-search/app" \
  | grep -v 'PeepSo[A-Z][a-zA-Z]*Writer\.php' \
  | grep -v 'src/Repositories/PeepSo' \
  | grep -v 'app/Repositories/PeepSoCategoryRepository\.php'
```

**Expected:** No output.

**Failure means:** Someone has introduced a direct `peepso_*` mutation outside the canonical writer adapter. This is §II.6 violation. Investigate the offending file; the mutation must move into the appropriate `bcc-core/src/PeepSo/*Writer.php` adapter.

### 3.2 Confirm `PeepSoGroupWriter::join` callers are gated

For every caller of `PeepSoGroupWriter::join`, the call MUST be preceded by a server-side gate (eligibility check, privacy check, or trusted-backend invocation).

```bash
grep -rn "PeepSoGroupWriter::join" "app/public/wp-content/plugins/bcc-trust/app" "app/public/wp-content/plugins/bcc-core/src"
```

For each result, read the file at the cited line and confirm an explicit gate precedes the call. Known canonical gates:

- `NftGroupGateService::joinIfEligible()` — eligibility check, opt-out, balance, chain → then `::join` (verified 2026-05-13).
- `MyGroupsEndpoint::postJoin` — privacy=open check + closed/secret rejection → then `::join`.
- `HallsService::joinHall()` — Hall-type check + open-privacy check + already-a-member short-circuit + banned refusal → then `::join`. Halls are intentionally open-membership, so the gate's job is to prove the target really IS an open Hall rather than to check an invitation.

**Failure means:** A new code path is calling `PeepSoGroupWriter::join` without a gate. This is the most dangerous regression in the platform. Stop, revert, and run the `peepso-write-guard` skill (the durable gate check; it replaced the retired `holder-groups-reviewer` agent).

### 3.3 Status post round-trip

Browser:

1. Compose a status post via the Floor's composer.
2. Submit.

```bash
wp eval '
global $wpdb;
$row = $wpdb->get_row("SELECT id, act_user_id, act_external_id, act_module_id, act_app_id, last_act_time FROM {$wpdb->prefix}peepso_activities ORDER BY id DESC LIMIT 1");
echo "Latest peepso_activity: id={$row->id} user={$row->act_user_id} module={$row->act_module_id} at={$row->last_act_time}" . PHP_EOL;
'
```

**Expected:** A row matching the submit, `act_user_id` = your user id, `last_act_time` within the last minute.

**Failure means:** `PeepSoStatusWriter` returned 0 (insert failed) or PeepSo is not loaded. If the writer recorded `peepso_absence` via DegradationMetric, see Section 4. If not, check `wp-content/debug.log` for `[bcc-core] PeepSo not loaded` warnings.

---

## Section 4 — Audit Persistence Verification

**What this verifies.** Every destructive Next.js mutation lands a row in `bcc_trust_activity` on real state transitions, and the §VIII.30 swallow surfaces failures via `DegradationMetric`.

**Constitutional law verified:** §VIII.30 (audit-log writes must never break the mutation path; failures observable via /system/health).

### 4.1 Inventory of audit actions

```bash
wp eval '
global $wpdb;
$rows = $wpdb->get_results("SELECT action, COUNT(*) c, MAX(created_at) latest FROM {$wpdb->prefix}bcc_trust_activity WHERE action IN (
  \"vote_cast\", \"page_flag_created\", \"page_flag_removed\",
  \"holder_group_join\", \"holder_group_leave\", \"holder_group_auto_reconciled\",
  \"account_email_changed\", \"account_password_changed\", \"account_deleted\",
  \"user_blocked\", \"user_unblocked\",
  \"wallet_linked\", \"wallet_unlinked\",
  \"dispute_submitted\", \"dispute_vote_cast\", \"dispute_vote_withdrawn\",
  \"group_join\", \"group_leave\"
) GROUP BY action ORDER BY latest DESC");
foreach ($rows as $r) printf("  %-30s  count=%d  latest=%s\n", $r->action, $r->c, $r->latest);
'
```

**Expected:** All 18 actions appear at least once across the platform's lifetime (after at least one end-to-end smoke). (`dispute_panel_vote_cast` retired with the §D5 panel — Rank Phase 6; the community-vote surface writes `dispute_vote_cast` / `dispute_vote_withdrawn`.)

**Failure means:** A destructive endpoint failed to emit its audit row. Either:
- The endpoint is not on a tagged Tier 1A–1D path (verify against `pattern-registry.md §"Destructive mutation hardening"`).
- The endpoint emits the row on a code path the integration test didn't exercise.
- The `AuditLogger::log` call was deleted.

### 4.2 Verify the §VIII.30 swallow is observable

```bash
wp eval '
$dm = apply_filters("bcc_system_health", []);
$subs = $dm["degradation_metrics"]["subsystems"]["audit_log_swallow"] ?? null;
if ($subs === null) { echo "audit_log_swallow taxonomy NOT REGISTERED" . PHP_EOL; exit(1); }
foreach (["score_mutation_before_snapshot", "discovery_owner_verified_status", "leaderboard_owner_fallback", "log_write_failed"] as $event) {
  $known = isset($subs[$event]) ? "YES" : "MISSING";
  echo "  $event: $known" . PHP_EOL;
}
'
```

**Expected:** All four events present.

**Failure means:** The canonical-subsystem map in `bcc-core/bcc-core.php` is missing a taxonomy entry. New audit-swallow surfaces must register here — the map is the only place future agents discover which events are even possible.

### 4.3 Force a write failure (DEVELOPMENT ONLY)

To prove the swallow surfaces a DegradationMetric without an audit row, temporarily rename `bcc_trust_activity` and fire any audited mutation, then:

```bash
wp eval '
$dm = apply_filters("bcc_system_health", []);
echo "log_write_failed current: " . ($dm["degradation_metrics"]["subsystems"]["audit_log_swallow"]["log_write_failed"]["current"] ?? 0) . PHP_EOL;
'
```

**Expected after the forced failure:** `log_write_failed current: > 0`.

Restore the table immediately after the test. The mutation completed successfully despite the lost audit row — that's §VIII.30 working as designed.

---

## Section 5 — Rate-Limit Verification

**What this verifies.** Every destructive mutation endpoint has a per-user `Throttle::allow` gate, the gate denies after the configured ceiling, and the SPA renders contextual `bcc_rate_limited` copy.

**Constitutional law verified:** Pattern-registry §"Destructive mutation hardening" invariant 2 (Throttle BEFORE any credential gate).

### 5.1 In-process Throttle smoke

```bash
wp eval '
wp_set_current_user(<your_test_user_id>);
$results = [];
for ($i = 0; $i < 7; $i++) {
  $results[] = \BCC\Core\Security\Throttle::allow("smoke_test:" . get_current_user_id(), 5, 60) ? "allow" : "deny";
}
echo implode(", ", $results) . PHP_EOL;
'
```

**Expected:** `allow, allow, allow, allow, allow, deny, deny`.

**Failure means:**
- All seven `allow` → Throttle backend is fail-open. Check `bcc_system_health`'s `throttle` block; `rate_limiter_ready` should be 1 and `backend` should be `trust_engine` (or `object_cache` if Redis is wired).
- All seven `deny` → backend is fail-closed (no cache + no RateLimiter). The `degraded` flag in the health block should be true.
- Anything in between → likely a bucket-key collision; investigate.

### 5.2 Live HTTP Throttle drain — the verified browser-eval recipe

This is the proven recipe for tripping a Throttle gate during end-to-end testing. Playwright clicks are too slow (each click takes 3-5s, and the 60s sliding-window resets too often to drain via UI clicks).

Sign in to the SPA, open devtools console at any page, paste:

```js
(async () => {
  const s = await (await fetch('/api/auth/session', { credentials: 'include' })).json();
  const wp = 'http://blue-collar-crypto-custom.local';
  const t0 = Date.now();
  const out = await Promise.all(Array.from({ length: 8 }).map((_, i) =>
    fetch(`${wp}/wp-json/bcc/v1/me/account/email`, {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${s.bccToken}` },
      body: JSON.stringify({ email: 'unused@example.com', current_password: 'definitely_wrong' }),
    }).then(async r => ({ i, status: r.status, code: (await r.json())?.error?.code ?? null }))
  ));
  console.table(out);
  console.log('elapsedMs', Date.now() - t0);
})();
```

**Expected:** A mix of `422 / bcc_invalid_request` and `429 / bcc_rate_limited`. The 429s start once the per-user 5/60s bucket fills. Verified 2026-05-13: 4×422 then 4×429 in 657 ms.

**Failure means:**
- No 429s at all → Throttle is fail-open, OR the bucket key for `account_email:$uid` is differing between HTTP and CLI contexts.
- All 429s → bucket pre-loaded from a prior drain; wait 60 seconds and re-run.

### 5.3 Contextual copy renders for `bcc_rate_limited`

After 5.2 drains the bucket, click the in-SPA Save Email button once more. The inline alert should read **"Too many attempts. Wait a minute and try again."** (literal — that copy lives in `AccountSection.tsx`'s `ERROR_COPY` map).

**Failure means:** The component's `ERROR_COPY` map for `bcc_rate_limited` was removed or changed. Refer to commit `13deb24` for the canonical map.

### 5.4 Endpoint coverage inventory

```bash
grep -rn "Throttle::allow" "app/public/wp-content/plugins/bcc-trust/app/Domain" \
  | grep -v 'tests/' \
  | awk -F: '{ print $1 }' | sort -u
```

Every destructive mutation endpoint should appear in this list. Cross-reference against pattern-registry §"Destructive mutation hardening" — any endpoint not listed needs investigation.

---

## Section 6 — Mail Subsystem Verification

**What this verifies.** `wp_mail` is reachable, dispute notifications route correctly, and the AccountSecurityMailer side-channel emails fire on credential changes.

### 6.1 Confirm a sender identity

```bash
wp eval '
echo "admin_email: " . get_option("admin_email") . PHP_EOL;
echo "blogname: " . get_bloginfo("name") . PHP_EOL;
'
```

**Expected:** A real address + a real site name. AccountSecurityMailer's `From:` header is composed from these (`fromHeader()` in `AccountSecurityMailer.php`).

**Failure means:** The site's identity is unconfigured. Security emails will go out with an unrecognizable sender, increasing the chance of being marked spam.

### 6.2 Mailpit reachable (Local-by-Flywheel)

Local-by-Flywheel ships Mailpit as the SMTP capture. Find its port via the Local UI (Site → Tools → Mailpit), then:

```bash
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:<mailpit-port>
```

**Expected:** `200`.

### 6.3 Fire a real security email

Trigger an email change via the SPA (Section 2.1) **and confirm it with the code** — the canary is sent on confirmation, not on the request (the request only sends the "Confirm your new email address" code mail to the new address). Then check Mailpit. Expect TWO security emails:

- To OLD address: subject `[<site_name>] Your account email was changed`, body containing "AWAY from this address" + "if you did NOT make this change."
- To NEW address: subject `[<site_name>] Email change confirmed`.

**Failure means:**
- No emails → check `account_security_mail.email_changed_send_failed` DegradationMetric (Section 6.4).
- Only one email → one of the two `send()` calls failed silently; check `bcc-logs/`. The two sends are independent by design — one failure doesn't block the other.

### 6.4 Mailer health snapshot

```bash
wp eval '
$dm = apply_filters("bcc_system_health", []);
$subs = $dm["degradation_metrics"]["subsystems"]["account_security_mail"] ?? null;
if ($subs === null) { echo "account_security_mail taxonomy NOT REGISTERED" . PHP_EOL; exit(1); }
foreach (["email_changed_send_failed", "password_changed_send_failed", "account_deleted_send_failed", "wallet_linked_send_failed", "wallet_unlinked_send_failed", "sessions_revoked_all_send_failed", "password_reset_requested_send_failed", "validator_owner_replaced_send_failed", "validator_team_changed_send_failed"] as $ev) {
  $cur = $subs[$ev]["current"] ?? 0;
  $prev = $subs[$ev]["previous"] ?? 0;
  echo "  $ev: cur=$cur prev=$prev" . PHP_EOL;
}
'
```

**Expected:** All zero in steady state.

**Failure means:** Sustained nonzero on any event = a P1 alert per the bcc-core/bcc-core.php taxonomy comment. The user who was supposed to receive a canary signal did not, and only the audit_log row remains. Investigate `wp_mail` / SMTP / Mailpit configuration immediately.

---

## Section 7 — Wallet-Link Lifecycle

**What this verifies.** Wallet challenge → signature → link → unlink works end-to-end, with audit + security email + DegradationMetric coverage.

**Constitutional law verified:** §VI.22 (bcc-core/src/Crypto is the only signature verifier).

### 7.1 Challenge round-trip

Browser console (signed in):

```js
const s = await (await fetch('/api/auth/session', { credentials: 'include' })).json();
const r = await fetch('http://blue-collar-crypto-custom.local/wp-json/bcc/v1/auth/nonce?chain_slug=ethereum&wallet_address=0x0000000000000000000000000000000000000000', {
  headers: { Authorization: `Bearer ${s.bccToken}` },
});
console.log(r.status, await r.json());
```

**Expected:** `200`, body contains `nonce`, `message`, `expires_at`.

**Failure means:** ChallengeRepository is broken, advisory-lock acquisition is failing, or the chain registry doesn't recognize the slug. Check `wp_bcc_chains` for an active row matching the slug.

### 7.2 Link audit + security email pair

The full sign-and-link flow requires MetaMask/Keplr/Phantom — out of scope for a purely scripted golden path. After a manual link via the SPA's Wallet settings:

```bash
wp eval '
global $wpdb;
$row = $wpdb->get_row("SELECT id, user_id, target_id, created_at FROM {$wpdb->prefix}bcc_trust_activity WHERE action = \"wallet_linked\" ORDER BY id DESC LIMIT 1");
echo "Latest wallet_linked: " . ($row ? "id={$row->id} user={$row->user_id} wallet_link_id={$row->target_id} at={$row->created_at}" : "(none)") . PHP_EOL;
'
```

**Expected:** Row matching the link, plus a corresponding `wallet_linked_send_failed` count of 0 in the security-mail subsystem.

### 7.3 Unlink only fires on real state transition

After unlinking via the SPA, then immediately attempting to unlink the (already-gone) wallet via `curl -X DELETE`:

```bash
wp eval '
global $wpdb;
$rows = $wpdb->get_results("SELECT id, target_id, created_at FROM {$wpdb->prefix}bcc_trust_activity WHERE action = \"wallet_unlinked\" ORDER BY id DESC LIMIT 5");
foreach ($rows as $r) echo "  id={$r->id} wallet_link_id={$r->target_id} at={$r->created_at}" . PHP_EOL;
'
```

**Expected:** Exactly one row per real unlink. The idempotent second-tap unlink (with `removed: false`) does NOT generate an audit row — this is the "audit on real state transition only" invariant.

**Failure means:** Audit-log noise on idempotent re-attempts. See pattern-registry §"Destructive mutation hardening" invariant 1.

---

## Section 8 — Holder-Group Gating

**What this verifies.** The trusted-backend `PeepSoGroupWriter::join` door is always preceded by `NftGroupGateService::joinIfEligible`'s gate stack (config / opt-out / membership / chain / balance).

**Constitutional law verified:** §II.7 (the load-bearing-est invariant in the platform).

### 8.1 Run the `peepso-write-guard` skill

This is the canonical check (`/peepso-write-guard` — it replaced the retired
`holder-groups-reviewer` agent when the Holder Groups feature shipped). Run it on every PR
that touches:
- `bcc-trust/app/Domain/Onchain/Services/NftGroupGateService.php`
- `bcc-trust/app/Domain/Onchain/REST/HolderGroupsEndpoint.php`
- `bcc-core/src/PeepSo/PeepSoGroupWriter.php`
- Any new caller of `PeepSoGroupWriter::join`.

**Expected:** "Gate integrity — CLEAN" with the canonical execution order: auth → throttle → joinIfEligible → writer.

**Failure means:** A regression in the most consequential invariant on the platform. Block the PR.

### 8.2 Static call-site audit

```bash
grep -rn "PeepSoGroupWriter::join\|member_join\|PeepSoGroupUser->member_join" \
  "app/public/wp-content/plugins/bcc-core/src" \
  "app/public/wp-content/plugins/bcc-trust/app"
```

**Expected callers (verified 2026-05-13):**

- `bcc-core/src/PeepSo/PeepSoGroupWriter.php` — the writer itself
- `bcc-trust/app/Domain/Onchain/Services/NftGroupGateService.php:87` — gated by `joinIfEligible`
- `bcc-trust/app/Domain/Onchain/Services/NftGroupGateService.php:184` — gated by `reconcileForUser` (which is gated by `findEligibleGroups` + opt-out)
- `bcc-trust/app/Domain/Core/REST/MyGroupsEndpoint.php:133` — gated by privacy=open check + Throttle
- `bcc-trust/app/Domain/Core/Services/HallsService.php` — Halls are intentionally open-membership

Any other caller is a violation.

### 8.3 Reconcile audit granularity

```bash
wp eval '
global $wpdb;
$rows = $wpdb->get_results("SELECT id, user_id, target_id, JSON_EXTRACT((SELECT \"\"), \"\") AS placeholder, created_at FROM {$wpdb->prefix}bcc_trust_activity WHERE action = \"holder_group_join\" ORDER BY id DESC LIMIT 10");
foreach ($rows as $r) echo "  id={$r->id} user={$r->user_id} group={$r->target_id} at={$r->created_at}" . PHP_EOL;
'
```

The audit log should distinguish explicit joins (via=`explicit`) from cron-reconcile joins (via=`reconcile`) via the meta payload. Per commit `25b54d9`, every reconcile-driven join lands its own row — this is what makes "why was user X added to group Y" forensically answerable.

**Failure means:** Reconcile audit was reverted or the `via` meta key was lost.

---

## Section 9 — Feed Propagation

**What this verifies.** A post submitted via the SPA appears in `/feed`, `/feed/hot`, `/groups/{id}/feed` (if scoped), and the read-model's denormalized projections within the configured stale window.

### 9.1 Post then fetch

After a status post via the Floor composer, in browser console:

```js
const s = await (await fetch('/api/auth/session', { credentials: 'include' })).json();
const r = await fetch('http://blue-collar-crypto-custom.local/wp-json/bcc/v1/feed?per_page=5', {
  headers: { Authorization: `Bearer ${s.bccToken}` },
});
const body = await r.json();
console.log('latest items:', body.data?.items?.slice(0, 3).map(i => ({ id: i.id, body: i.body?.slice(0, 50) })));
```

**Expected:** The most recent item matches the post just submitted.

**Failure means:**
- `FeedItemNormalizer` is rejecting the row → check `peepso_activities.act_module_id` for the inserted row; it must be a known kind.
- `ActivityFeedService` is reading a different table → confirm the source is `peepso_activities` and the read goes through `PeepSoActivityRepository`.

### 9.2 Hot feed sanity

```js
const r = await fetch('http://blue-collar-crypto-custom.local/wp-json/bcc/v1/feed/hot?per_page=5');
console.log(r.status, (await r.json()).data?.items?.length);
```

**Expected:** 200, items count > 0 on any seeded install. Hot feed is anonymous-accessible.

---

## Section 10 — Notification Path

**What this verifies.** In-app notifications (PeepSo), push (V2 Phase 1), and digest emails all share the `NotificationDispatcher` fan-out without parallel pipelines.

**Constitutional law verified:** §V.17 (no duplicate notification systems).

### 10.1 Confirm single dispatcher

```bash
grep -rn "add_notification\|PeepSoNotifications::add_notification\|PEEPSO_NOTIFICATIONS_TYPE" \
  "app/public/wp-content/plugins/bcc-trust/app" \
  "app/public/wp-content/plugins/bcc-core/src" \
  | grep -v 'tests/'
```

**Expected:** All notification writes go through `bcc-core/src/PeepSo/PeepSoNotificationWriter.php`. Any direct `PeepSoNotifications::add_notification` outside the writer is a §II.6 violation.

### 10.2 Push subscription smoke

```bash
wp eval '
global $wpdb;
$cnt = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bcc_push_subscriptions");
echo "Push subscriptions: $cnt" . PHP_EOL;
'
```

**Expected:** Some number > 0 on a seeded install. Subscriptions are written by `MyPushSubscriptionEndpoint`.

### 10.3 @mention fan-out check

After a real @mention in a feed post, expect:
- A row in `wp_bcc_trust_activity` with `action='mention_dispatched'` (or whatever the registered action name is — verify against `pattern-registry.md`)
- A corresponding in-app notification for the mentioned user
- A push payload if the user has an active push subscription

**Failure means:** The §4.10 mention dispatch is broken. See memory note `project_mention_dispatch.md` for the policy locks (original-write only, structural dedup, bell+push from day one).

---

## Section 11 — Drift / Read-Model Integrity

**What this verifies.** `bcc_page_read_model` is fresh enough; the legacy aggregation fallback is the documented fallback, not a parallel authority.

**Constitutional law verified:** §III.11 (read-model is canonical; legacy aggregation is a fallback only).

### 11.1 Read-model freshness

```bash
wp eval '
global $wpdb;
$row = $wpdb->get_row("SELECT COUNT(*) c, MIN(last_calculated_at) oldest, MAX(last_calculated_at) newest FROM {$wpdb->prefix}bcc_page_read_model");
echo "page_read_model rows: {$row->c}" . PHP_EOL;
echo "  oldest last_calculated_at: {$row->oldest}" . PHP_EOL;
echo "  newest last_calculated_at: {$row->newest}" . PHP_EOL;
$queue = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bcc_rm_dirty_queue");
echo "Recalc queue depth: $queue" . PHP_EOL;
'
```

**Expected:** Queue depth < 100 in steady state; oldest entry < 2h old (per the hourly safety-net cron in `CronService::hourlyRecalc`).

**Failure means:** The 5-minute processor cron isn't running OR the hourly safety net is throttled. Check `wp cron event list | grep bcc_trust_process_recalculations`.

### 11.2 Fallback trigger

```bash
wp eval '
$dm = apply_filters("bcc_system_health", []);
$ev = $dm["degradation_metrics"]["subsystems"]["read_model_fallback"]["legacy_aggregation"]["current"] ?? 0;
echo "read_model_fallback.legacy_aggregation current: $ev" . PHP_EOL;
'
```

**Expected:** 0 in steady state.

**Failure means:** Sustained nonzero = `PageReadModelRepository` is taking the legacy-aggregation path repeatedly. The read model is empty or stale on a hot read. Either:
- Initial bootstrap incomplete — re-run `wp cron event run bcc_trust_initial_read_model_sync`.
- A specific page hasn't been recalculated — find it via `bcc_rm_dirty_queue`.

---

## Section 12 — Health / Degradation Taxonomy Validation

**What this verifies.** The `/wp-json/bcc/v1/system/health` filter surfaces every registered DegradationMetric subsystem with all its registered events.

### 12.1 Filter contents

```bash
wp eval '
$dm = apply_filters("bcc_system_health", []);
echo "Top-level keys: " . implode(", ", array_keys($dm)) . PHP_EOL;
echo "DegradationMetrics subsystems:" . PHP_EOL;
foreach (($dm["degradation_metrics"]["subsystems"] ?? []) as $name => $events) {
  echo "  $name: " . count($events) . " events catalogued" . PHP_EOL;
}
'
```

**Expected (verified 2026-05-13):** at minimum these subsystems registered:

- `throttle` (1 event — `activation`; every switch into rate-limit fail-closed mode)
- `null_trust_read` (3 events — `activation`, plus the fail-closed `is_suspended` and `lock_active_vote_for_dispute`) + 10 other `null_*` NullService activations (each a single `activation` event; listed by name in `scripts/subsystem-count-allowlist.php`)
- `peepso_absence` (23 events — the newest two are F-542, 2026-11-24, bcc-core `OrphanedPostRepair`: `orphan_repair_unconfirmed` (a post the hijack guard destroyed, whose removal could not be CONFIRMED because the read that would confirm it is the read that had already failed, so a pinned best-effort trash ran and a bounded retry was queued) and `orphan_repair_abandoned` (that retry gave up with the post still unconfirmed). Since the F-615 follow-up the same two events also count the repair's draft target: a group post left published outside its group, put back to draft; the log line's `target` field tells them apart. ⚠ Neither event means "the post is still there" — only that nobody could prove it is gone, so both need the §12.3 check rather than a count alone; expected steady state zero)
- `search_lkg` (2 events)
- `search_ft_index` (1 event — FT-eligible query served by title-prefix fallback because the FULLTEXT index is missing; added 2026-07-19)
- `search_trust` (1 event — `enrichment_unavailable`; a search or trending result served WITHOUT trust enrichment: text-only ranking, no impersonation guard; tagged `system_degraded`, cached 10 s, never as LKG; added 2026-11-11, F-24)
- `read_model_fallback` (1 event)
- `audit_log_swallow` (4 events)
- `account_security_mail` (10 events — Tier D `sessions_revoked_all_send_failed` added 2026-05-16; `password_reset_requested_send_failed` added 2026-05-30; `validator_owner_replaced_send_failed` added 2026-12-03, the email to a Solana validator page's node-key owner whom the validator's owner key replaced; `sign_in_method_added_send_failed` added 2026-12-17, the notice that a GitHub, X or Google account was added as a way to sign in)
- `cron_dispatch` (1 event — `vote_job_dispatcher`, a soft wp_schedule_single_event / AsyncDispatcher enqueue failure of the post-vote job on the unrecoverable trust async surface; `endorsement_fraud_analyzer` retired 2026-11-24 (simontx1983/bcc-core#187): its only writer, the endorsement fraud-analysis enqueue, was removed with the Endorse→Attestation cutover, so the counter could never move)
- `post_commit_task` (1 event — `vote_subtask_failed`; a post-commit trust step threw during execution and was swallowed; NOT a wp_options signal. `dispute_backfill_failed` retired with the §D5 backfill, Rank Phase 6)
- `helius_dedup` (3 events — `replay_skipped` (webhook replay-protection activations; sustained = double-send or replay attempt), `ingest_failed_unmarked` (ingest threw, signatures unmarked so Helius can redeliver — recovered), `unmark_failed` (ingest threw and unmark incomplete — batch lost, resend refused, P1 manual replay))
- `gated_group_provision` (3 events — `bcc_gated_group_provision` cron sweep failure modes; sustained = retry path not catching up)
- `contribution_recovery` (1 event — `user_eval_failed`; per-user failure in the daily trust-recovery sweep; sustained = caution/risky cohort silently stops climbing back)
- `attestation_synthesis` (2 events — `event_recompute_failed` (per cast/revoke/reaffirm) + `decay_recompute_failed` (daily decay sweep); Slice E attestation→score fold; sustained = `attestation_bonus` going stale, backing stops moving the score)
- `elite_eligibility` (4 events — `event_recompute_failed` (per cast/revoke/reaffirm) + `dispute_recompute_failed` (dispute resolved) + `tier_celebration_failed` (promotion notification) + `schema_unavailable` (code ahead of dbDelta; verdict not persisted, retryable); §J.12 cross-table gate on the top tier; sustained = FAIL-OPEN, unevaluated pages stay grandfathered as elite — trust-integrity alarm)
- `validator_messaging` (5 events — `ambiguous_operator` (>1 verified operator claim on one validator page; surface fails closed, any occurrence is an incident), `schedule_failed` (backlog-delivery enqueue soft-failed at first activation; recurring sweep re-enqueues), `delivery_failed_terminal` (queued message exhausted MAX_ATTEMPTS; durably parked, needs `wp bcc-trust vmq` recovery), `lease_reaped` (expired processing lease returned to retryable; delivery worker died mid-row), `delivery_context_unsupported` (delivery ran where PeepSo's Chat writer is not booted — canonically WP-CLI; nothing delivered, no row touched, cooldown-throttled; sustained = delivery is being run via WP-CLI cron instead of the HTTP Action Scheduler / WP-Cron runner))
- `rank_scoring` (4 events — `tier_snapshot_failed` (the daily per-user tier-day snapshot sweep threw; the §13.1 trust-window history develops gaps — fail-safe strict, a gap can only delay a promotion, never grant one, but sustained activation means promotions will resolve conservatively) + `login_write_failed` (a RankLoginListener login-day write threw; that member's login day may be missing from the time-credit / inactivity clocks) + `evidence_ingest_failed` (a Phase 4 rank_events ledger subscriber threw; that evidence event is missing from the member's ledger — fail-safe strict, but sustained activation means the ledger is silently under-recording) + `poll_close_failed` (the hourly Phase 6 meaningful-vote poll-close sweep threw; due polls stop closing, so disputes stall open in `reviewing` — fail-safe strict, no outcome is ever applied early, recovers when the sweep next succeeds); Rank redesign Phases 1+4+6, 2026-08-04)
- `collection_persist` (3 events — `write_failed` (a `CollectionPersistBatch::persist()` batch lost at least one collection row; partial loss, and the failed row keeps its old `expires_at` so the chain-refresh cron re-selects it — sustained activation means the retry is not catching up) + `batch_total_failure` (`failed === total` with `total > 0`: the wallet made no progress at all, which usually means the table or the connection rather than the data) + `watermark_withheld` (⚠⚠ **declared in the map but NOT WIRED** — it was specified as the gallery refresh declining to advance `markHoldingsRefreshed()` after a failed batch, and no such path exists; the only withholding is `HoldingsService:1039` on an incomplete provider walk, a holdings-read concern that never sees a persist batch, so a zero for this event is vacuous until it has a writer); two call sites — `WalletSeedService:140` and `ChainRefreshService:1112` — not the three bcc-trust #221 names; bcc-core #61 + bcc-trust #221, 2026-11-10)
- `moderation_hidden_ids` (5 events — `exists_read_failed` (a single-row hidden check errored and was answered "hidden", failing closed) + `list_read_failed` (the full hidden-id list read errored; never cached) + `served_last_good` (the persisted last-known-good list was served instead; the paired error log carries `last_good_age_seconds`) + `no_last_good` (a failed read with no last-good list: the request fails rather than show hidden posts) + `ceiling_reached` (more than the 50,000-row read ceiling, so the OLDEST hidden posts beyond it are not excluded); bcc-trust `HiddenActivityRepository`, F-98/F-77, 2026-11-10; expected steady state zero, not yet baked)
- `caution_list` (5 events — `list_read_failed` (the caution/risky shadow-limit list read errored; never answered as []) + `served_last_good` (the persisted last-known-good list, within its 24 h bound, was served) + `last_good_expired` (a failed read whose last-good list is past the bound, so the request answers 503) + `no_last_good` (a failed read with no last-good list, so the request answers 503 and the anonymous hot feed writes no cache) + `ceiling_reached` (more caution/risky members than the reader's row ceiling, so the list as read may be missing some of them); bcc-trust F-454, every per-viewer feed, the permalink, the hot feed and suggestions exclude this list; expected steady state zero; added 2026-11-19)
- `caution_list_risky_ceiling` (1 event — `risky_fills_ceiling` (the caution/risky list is read risky first, and the risky members alone fill the reader's ceiling); P1 through bcc-trust's `bcc_degradation_p1_subsystems` filter, while `caution_list` is P2; bcc-trust F-454; expected steady state zero; added 2026-11-23)
- `auth_throttle` (4 events — `wallet_login_ceiling` + `oauth_login_ceiling` (the 300/min route-wide ceiling on `/auth/wallet-login` or `/auth/oauth` tripped, so every identity on that route is refused for the rest of the minute: a flood, or the ceiling set too low for real traffic); bcc-trust `AuthSupport::allowIdentityAttempt()`, F-123/F-131, 2026-11-11 · `login_failure_spike` (a failed sign-in while more than 50 have failed site-wide in 5 min, which turns the `POST /auth/login` captcha step-up on for everyone; counted per failure, so a real wave crosses `DegradationAlerter`'s threshold) + `turnstile_unavailable` (Cloudflare Turnstile siteverify unreachable, non-200, malformed, or rejecting the secret, so the step-up failed open to the login limits); bcc-trust `LoginStepUp` / `TurnstileVerifier`, 2026-11-17; expected steady state zero for all four, any activation is worth a look)
- `password_breach_check` (1 event — `unavailable` (the Pwned Passwords range lookup failed: a transport error, non-200, empty body or exception, so the password was accepted unchecked; the check fails open by design, and the event is counted per password set); bcc-trust `BreachedPasswordCheck` (sign-up, reset and password change), #712, 2026-11-18; expected steady state zero, sustained counts mean breached passwords are getting through)
- `meta_cache` (2 events — `post_meta_read` (a post-meta cache read could not be trusted) and `user_meta_read` (the same for user meta); bcc-core `MetaCacheGuard`, F-459, 2026-11-19; a post- or user-meta read is verified through `ProbesReads` before its result is cached, and a read that cannot be trusted caches nothing, so the next request reads again rather than being served a remembered answer — no behaviour change on a healthy database; ⚠ containment only — the failing request still reads the meta as absent, and F-460 / F-461 close the residual by teaching gates to refuse; expected steady state zero)
- `page_privacy` (1 event — `member_list_over_cap` (a member's Reviews or Disputes list, read by anyone else, covers more than `PageAccess::HIDDEN_LIST_CAP` secret pages, so it was refused with 503 rather than checked page by page; since F-571 (v1.242) also a batch of member cards whose members together cover more than the cap, whose reviews and disputes counts then show 0 instead); bcc-trust `PageAccess::refuseOverCap()`, F-528, 2026-11-23; ⚠ persistent for that member while they stay over the cap, so any count means real tabs cannot be read, and the paired error log names the member; expected steady state zero)
- `auth_token` (1 event — `revoke_write_failed` (a token revocation write did not land: the revoke-all version bump on a password or email change, sign out everywhere or a suspension, a sign-out's denylist entry, or a refresh's retired-list entry; the caller answers 503 or logs it and claims nothing); bcc-trust `JwtToken`, the F-495 follow-up, 2026-11-23; expected steady state zero, any activation is worth a look)
- `suspension_check` (1 event — `write_refused_unknown` (it could not be read whether the member is suspended or banned, so the write was answered 503 "try again"; counted once per request); bcc-trust `SuspendedWriteGate`, registered ahead of it, 2026-12-24; expected steady state zero, a count that stays up means members cannot write)
- `validator_relationships` (14 events — bcc-trust's validator owner and team relationship writers: `unknown_verification_method`, `log_lock_unavailable`, `claim_lock_unavailable`, `log_append_failed`, `followup_failed`, `page_owner_locked`, `page_owner_unknown`, `page_owner_misaligned`, `align_backlog_full`, `deletion_revoke_failed`, `log_chain_broken` (the daily log verification found a break; every administrator is emailed; any occurrence is an incident), `log_verify_incomplete`, `log_anchor_missing`, `directory_owner_unreadable` (the staff validator directory listed a page whose owner record is inconsistent, without an owner; added 2026-12-02); expected steady state zero, bake before alerting the rest; added 2026-11-24)
- `validator_index` (1 event — `solana_shared_identity` (a Solana identity named more than one vote account in `getVoteAccounts`, so no new row takes a vote account from it, while a stored one stays; counted once per identity per run); bcc-trust `SolanaFetcher`, F-550, 2026-11-23; expected rare)
- `cosmos_tx_proof` (3 events — `endpoint_disagreement` (the two proof operators returned different bytes, height, result code or block time for one transaction hash), `network_mismatch` (a proof node or a block header it served named a network other than the pinned one) and `contact_disagreement` (the operators returned different `security_contact` values, so no warning email is sent); bcc-trust `CosmosTxInclusionFetcher`, the validator memo claim's inclusion check. Each leaves the claim "not yet" or the email unsent; expected steady state zero)
- `member_erasure` (1 event — `stuck` (a run of the erasure job while a deleted member's data could not be removed yet: a step keeps failing, or the 90-day round is overdue); bcc-trust's erasure job, E-59, registered ahead of it in bcc-core #238, 2026-12-22; expected steady state zero)
- `solana_vote_authority` (2 events — `disagreement` (the two RPC endpoints gave different answers for one vote account, so nothing was decided: the owner-key claim is "not now" and the weekly re-verify skips the claim as unknown) and `owner_key_changed` (the weekly re-verify found both endpoints agreeing on a withdraw authority other than the wallet that proved an owner-key claim: in enforce mode the claim is ended, the relationship log records the reason and the member is told; in report mode it is audited; any count needs a look); bake before alerting, and `DegradationAlerter` sums both events against its one shared threshold, so a single `owner_key_changed` raises no alert by itself; bcc-trust `SolanaVoteAuthorityFetcher`, the Solana owner-key claim, F-591, 2026-12-03)
- `validator_memo_claim` (2 events — `crowded_valoper` (a challenge was issued while 5 or more members hold live challenges on the same validator, which looks like a phishing campaign against that operator; the paired warning names the validator; flag for staff) and `valoper_backstop` (a new member was refused because 50 challenges are already live on one validator, the denial-of-service backstop); bcc-core `ValidatorMemoChallenge::issue()`, design A2, 2026-11-24; expected steady state zero for both)
- `db_transaction` (3 events — `probe_unknown` (the probe could not tell whether a transaction is open, so the write was refused), `nested_start_refused` (code that starts its own transaction was called while one was open, and refused) and `required_missing` (code that must run inside a transaction was called outside one, and refused); for bcc-trust's transaction guard, which will ask bcc-core `DB\TransactionState::current()` (F-599 P3/P4; registered ahead of it). Steady state zero)
- `wallet_challenge` (1 event — `tx_probe_unknown` (`ChallengeRepository::transactionState()`, the SAVEPOINT / RELEASE probe `consume()` and `consumeInTransaction()` ask first, could not tell whether a transaction is open: any error other than 1305, read by number, so the consume was refused); bcc-core, design A2, 2026-11-24; expected steady state zero; a sustained count means wallet sign-in and linking are failing, a P1)
- `nft_indexer` (1 event — `dense_block_stall`; bcc-trust's `NftEthIndexerWorker` could not make forward progress over a block range, see pattern-registry.md)
- `auth_mail` (7 events — `verify_email_send_failed` (`/auth/signup`, `/auth/resend-verification`), `welcome_email_send_failed` (`/auth/verify-email`, after confirmation), `step_up_email_send_failed` (bcc-trust's validator staff step-up code, so the admin cannot confirm the change), `validator_log_mail_failed` (bcc-trust's relationship-log health alert to administrators), `password_reset_email_send_failed` (bcc-trust's password-reset email was not delivered), `2fa_email_send_failed` (bcc-trust's two-factor email code was not delivered) and `degradation_alert_mail` (the degradation alert mail itself was not delivered); a send failed and nothing else changed)
- `polkadot_verify` (5 events — `secret_missing` (`BCC_INTERNAL_VERIFY_SECRET` not defined), `frontend_url_missing` (`BCC_FRONTEND_ORIGIN` not defined), `route_unreachable`, `route_error_status` and `route_malformed_body`; bcc-core's `PolkadotSignatureVerifier` delegates sr25519 checks to the frontend's internal route, and any of these refuses the signature (fails closed), so Polkadot wallets cannot link or sign in)

**Failure means:** A registered subsystem dropped out of the canonical map in `bcc-core/bcc-core.php`. New subsystems wired into `DegradationMetrics::record()` MUST register here — the map is the only place future agents discover which events are even possible.

### 12.2 Health endpoint reachable

```bash
curl -s "http://blue-collar-crypto-custom.local/wp-json/bcc/v1/system/health" | head -200
```

**Expected:** Envelope-wrapped JSON `{data: {...}, _meta: {...}}`.

**Failure means:** Either `/bcc/v1` namespace is broken (Envelope wrapper not loaded) or the health endpoint itself was removed.

---

### 12.3 Orphaned-post repair — unconfirmed lines must be chased by hand

`orphan_repair_unconfirmed` and `orphan_repair_abandoned` count something no
other subsystem does: a post the platform tried to take out of view and
**could not prove it did**. `AsyncDispatcher::scheduleSingle()` returns
`void`, so a retry that was never queued leaves NO trace in the queue. The
file log is the only durable record, which is why `OrphanedPostRepair` writes
it **before** it touches the database or the scheduler.

The repair has two targets, and each log line names its own in a `target`
field:
- **`trash`:** a post the platform refused to serve and tried to destroy (F-542). Lines written before the `target` field existed are all this kind.
- **`draft`:** a group post that was published but could not be attached to its group, and could not be put back to draft either (F-615 follow-up, private tracker). The repair puts it back to draft, so the author's work is kept.

```bash
# Run from the BCC log directory (hosting.md, "The server account"):
#   PROD ~/domains/<site>/bcc-logs · STAGING ~/logs/bcc-stage
# The filename carries a per-site secret, so glob it — never print or paste it.
grep -h 'orphaned post repair' bcc-*.log bcc-*.log.*.old 2>/dev/null \
  | grep -oE '"post_id":[0-9]+' | sort -u
# Which of those are draft-target leads:
grep -h 'orphaned post repair' bcc-*.log bcc-*.log.*.old 2>/dev/null \
  | grep '"target":"draft"' | grep -oE '"post_id":[0-9]+' | sort -u
```

**Expected:** no output.

**Failure means:** each `post_id` printed is a **lead, not a verdict**. Check
that post's current status and act on it. For a **trash-target** lead (every
lead not in the second list):

| current status | what it means | action |
|---|---|---|
| no such post | the repair, or the original destroy, worked after all | none |
| `trash` | the repair worked on a later attempt | none |
| anything else | ⛔ a live orphan — a post the guard refused to serve, still published | trash it by hand, then find out why five attempts could not |

For a **draft-target** lead, also check whether the post is in a group
(`wp post meta get <post_id> peepso_group_id`, a positive id):

| current status | what it means | action |
|---|---|---|
| `draft` | the repair worked | none |
| no such post, or `trash` | removed by someone; the repair never brings back a trashed post | none |
| `publish`, in a group | the author published it properly afterwards | none |
| `publish` with no group, or anything else | ⛔ still readable outside its group | set it to draft by hand (status only; keep its content), then find out why five attempts could not |

⚠⚠ **Do NOT read "no `orphan_repair_abandoned`" as "resolved."** A retry chain
can stop without ever abandoning: if the *reschedule* fails, the chain simply
ends with an `unconfirmed` line and no `abandoned` one. That is precisely the
case this check exists to catch, and checking the posts is the only way to see
it.

⚠ A repair chain runs for at most `MAX_ATTEMPTS × RETRY_DELAY` ≈ **25 minutes**
from the first unconfirmed outcome. An administrator who deliberately restores
one of these posts inside that window should expect it to be re-trashed by a
pending attempt; restore it after the window, or confirm the chain has ended
first. A draft-target chain is different: it leaves a post alone once it is a
draft, in the trash, or published in a group. So an author who publishes the
post properly inside the window keeps it published. A post that has no group
yet still goes back to draft.

---

## Section 13 — Cron / Indexer Sanity

**What this verifies.** All canonical cron events are scheduled, no events are unscheduled, and the V2 NFT indexer worker is healthy.

### 13.1 Cron registry

```bash
wp cron event list --fields=hook,next_run_relative,recurrence
```

**Expected events** (verified 2026-05-13 post-resolution):

| Event | Recurrence | Notes |
|---|---|---|
| `bcc_trust_daily_cleanup` | daily | Audit-log retention via archiveBatch |
| `bcc_trust_process_recalculations` | bcc_five_minutes | Read-model recalc |
| `bcc_trust_hourly_recalc` | hourly | Read-model safety net (page-score recalc sweep) |
| `bcc_search_ensure_ft_index` | hourly | FT index self-heal |
| `bcc_helius_dedupe_sweep` | bcc_five_minutes | Helius dedup table sweep |
| `bcc_onchain_daily_refresh` | daily | NFT/wallet refresh |
| `bcc_onchain_retry_bonus` | hourly | Failed bonus retry |
| `bcc_gated_group_provision` | daily | Gated-group provisioning |
| `bcc_gated_group_reconcile_sweep` | twicedaily | Holder-group reconcile |
| `bcc_core_rl_cleanup` | bcc_thirty_minutes | Rate-limit table cleanup; also bcc-core's own log files older than 30 days, once that is switched on (`wp bcc-core log-files`) |
| `<NftEthIndexerWorker::CRON_HOOK>` | bcc_one_minute | V2 NFT indexer |

**Failure means:** A cron didn't get scheduled on plugin activation. Per memory note `project_v2_nft_cron_drift_incident.md`, the activation hook only fires on plugin activate — sites upgraded in-place may never schedule new events. Re-activation (deactivate → activate) re-fires the activation block. Plugin code now also self-heals on `plugins_loaded` — DO NOT remove the apparent redundancy.

**Data migrations follow the same `plugins_loaded` self-heal rule (trust#118).**
One-shot data backfills run through the data-migration runner
(`bcc_trust_run_pending_migrations()`) on `plugins_loaded`, **independent of the
`BCC_TRUST_SCHEMA_VERSION` schema-install gate**. Do **not** fold a backfill back
into `bcc_trust_create_tables()` or gate it on the schema hash — that dependency
is exactly what left the wallet-privacy placeholder-email backfill dormant when
v1.51 shipped (the fix changed no `schema-*.php`, so the gate never fired). The
runner is idempotent, ordered, and crash-safe (per-migration `AdvisoryLock`);
a files-only deploy migrates the DB on the next request with no reactivation or
manual `wp eval`. Full mechanism: `docs/database-schema.md` ▸ *Schema-install gate
vs. data-migration runner*.

### 13.2 NFT indexer health snapshot

```bash
wp eval '
if (class_exists("\\BCC\\Trust\\Onchain\\Services\\NftIndexerHealthSnapshot")) {
  $h = \BCC\Trust\Onchain\Services\NftIndexerHealthSnapshot::snapshot();
  print_r($h);
}
'
```

**Expected:** A populated snapshot with per-chain checkpoints. Stale checkpoints (> 1 hour for active chains) are a degradation signal.

### 13.3 Helius dedup table bounded

```bash
wp eval '
global $wpdb;
$cnt = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bcc_helius_seen_signatures");
echo "helius_seen_signatures rows: $cnt" . PHP_EOL;
'
```

**Expected:** ≤ ~10,000 (capped by `bcc_helius_dedupe_sweep` which trims to 10k oldest-first).

**Failure means:** The sweep cron is unscheduled — return to Section 13.1.

---

## Section 14 — Frontend API Contract Verification

**What this verifies.** The frontend's `lib/api/types.ts` shapes match the actual REST envelope. Drift here is the canonical source of "frontend rendered nothing and no error showed up."

### 14.1 Run the contract guard

```bash
bash app/public/wp-content/plugins/bcc-trust/scripts/arch-guardrails.sh --with-contract
```

This invokes `scripts/api-contract-check.sh` against the live site, diffs every REST endpoint's actual response shape against the documented one in `docs/api-contract-v1.md` and `bcc-frontend/src/lib/api/types.ts`.

**Expected:** `PASS`.

**Failure means:** A REST endpoint added/removed/renamed a field without updating the contract. Per the constitution §9, contract breaks are P0. Fix the contract OR fix the response — do not merge until aligned.

### 14.2 TypeScript strict check

```bash
cd bcc-frontend && npx tsc --noEmit
```

**Expected:** No output (exit 0).

**Failure means:** `types.ts` is out of sync with itself, OR a hook/component references a removed field. Fix before merging.

### 14.3 Envelope smoke — three shapes

The Envelope wrapper recognizes three already-enveloped shapes and refuses to re-wrap any of them. The browser-eval below probes all three from the same authenticated session and verifies each endpoint produces the expected shape.

```js
// In browser devtools, signed in:
const s = await (await fetch('/api/auth/session', { credentials: 'include' })).json();
const wp = 'http://blue-collar-crypto-custom.local';
const probes = [
  // Canonical /bcc/v1 success → { data, _meta }
  { name: 'canonical success', method: 'GET',  path: '/bcc/v1/me/holder-groups', expect: 'canonical-success' },
  // Canonical /bcc/v1 error → { error, _meta }
  { name: 'canonical error',   method: 'PATCH', path: '/bcc/v1/me/account/email',
    body: { email: 'bad', current_password: 'wrong' }, expect: 'canonical-error' },
  // Legacy bcc-trust/v1 → { success: true, data }  (no _meta, no double-wrap)
  { name: 'legacy trust',      method: 'GET',  path: '/bcc-trust/v1/user/status', expect: 'legacy-trust' },
];
const out = await Promise.all(probes.map(async p => {
  const init = { method: p.method, headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${s.bccToken}` } };
  if (p.body) init.body = JSON.stringify(p.body);
  const r = await fetch(`${wp}/wp-json${p.path}`, init);
  const b = await r.json();
  const k = Object.keys(b);
  let shape = 'unknown';
  if (k.includes('success') && k.includes('data') && !k.includes('_meta')) shape = 'legacy-trust';
  else if (k.includes('data') && k.includes('_meta')) shape = 'canonical-success';
  else if (k.includes('error') && k.includes('_meta')) shape = 'canonical-error';
  return { ...p, actual: shape, pass: shape === p.expect, topKeys: k };
}));
console.table(out);
```

**Expected:** every row has `pass: true`.

**Failure means:**
- One row reports `unknown` shape → Envelope `wrap()` is producing an off-contract response. Run the offline test (next subsection) to isolate.
- Canonical-success/error probes report `legacy-trust` shape → Envelope is letting `/bcc/v1` responses through without wrapping. Check whether the canonical-recognition rules in `isAlreadyEnveloped()` got loosened.
- Legacy-trust probe reports `canonical-success` (with `_meta`) → Envelope is double-wrapping the legacy trust shape again. This is the regression that Phase α fixed; the recognition rule at `Envelope.php::isAlreadyEnveloped()` was removed or weakened. Restore it.

### 14.4 Envelope offline test

The recognition logic has a hand-rolled CLI test that runs without WP:

```bash
php app/public/wp-content/plugins/bcc-trust/tests/Unit/EnvelopeRecognitionTest.php
```

**Expected:** `PASS: 20/20 assertions`.

This locks the four envelope-recognition rules — canonical success, canonical error, legacy trust, and the false-positive guards. If a future contributor weakens `isAlreadyEnveloped()` (e.g. relaxes the strict `=== true` match or drops the `!_meta` disambiguator), this test catches it.

**Failure means:** the recognition behavior has drifted from the contract documented in `docs/api-contract-v1.md §1.4 / §1.5` and the legacy-trust note in `Envelope.php`'s docblock. Read the test output for the exact assertion that failed; the per-case label names the rule being violated.

### 14.5 Dual-client namespace discipline

The frontend ships two HTTP clients per the dual-namespace migration shim (V-07 / V-29 in the audit doc):

- `bcc-frontend/src/lib/api/client.ts` → `/bcc/v1/*` (envelope: `{ data, _meta }`)
- `bcc-frontend/src/lib/api/bcc-trust-client.ts` → `/bcc-trust/v1/*` (envelope: `{ success: true, data }`)

These envelopes have **incompatible parser shapes**. Any new endpoint adapter must call the correct client for its namespace.

```bash
# Confirm every endpoint adapter's bcc*Fetch call matches the namespace.
# Should produce a tabular listing; review by hand.
grep -rn "bccFetch\|bccTrustFetch\|bccFetchAsClient" "bcc-frontend/src/lib/api/" | grep -v 'types.ts'
```

**Failure means:** A new adapter is calling the wrong client. The envelope parser will throw `bcc_invalid_envelope` at first contact. See `audit-doc V-07 / V-29` and Agent B's coupling-audit Finding #2.

### 14.6 Phase γ — Error-code branching discipline

The frontend MUST branch on `err.code`, not on `err.message`. The English copy on any error code is **debugging surface only** (logs, Sentry); rewriting it should never break a UI path. The canonical helper lives at `bcc-frontend/src/lib/api/errors.ts` and exposes two functions:

- `isCode(err, "bcc_unauthorized")` — type-narrowing predicate for one-off branches
- `humanizeCode(err, copyMap, defaultCopy)` — map `err.code` to call-site-owned copy; NEVER falls back to `err.message`

```bash
# Phase γ regression guard — runs three scans:
#   A) err.message / error.message presentation fallback (HARD FAIL)
#   B) err.message.includes() / pattern-matching (HARD FAIL)
#   C) err.status === N branching outside whitelist (WARN)
bash bcc-frontend/scripts/error-contract-guard.sh
```

**Expected:** `OK — no Phase γ regressions detected.`

**Failure means:** A code change has re-introduced one of the Phase γ anti-patterns. Possible causes:

- A new humanizer function falls back to `err.message` in its default case → replace with `humanizeCode(err, { ... }, "Default copy.")`.
- A new branch uses `err.message.includes("permission")` instead of typed error classes → introduce a typed error in `lib/push/register.ts` or `lib/wallet/*.ts` (browser-side) or add a server-side stable code (server-side).
- A new branch uses `err.status === N` without a whitelist entry → either branch on `err.code` (preferred) OR document the backend file:line debt and update the whitelist comment in the script.

The whitelist is deliberately tight: server-component `notFound()` short-circuits (`app/**/page.tsx`, `status === 404`), the transport-level 401 refresh hook (`lib/api/bcc-trust-client.ts`), and the documented backend-contract debt in `components/onchain/NftPickerModal.tsx`. New whitelist entries require a comment naming the backend file + a code that should land there.

### 14.7 Phase γ — Client-side typed errors

Browser-side failures (Notification permission, ServiceWorker registration, wallet provider unavailable, user-rejected signature) MUST be thrown as typed error classes — not as plain `new Error("text")`.

Typed classes live in:

- `bcc-frontend/src/lib/push/register.ts` → `PushUnsupportedError`, `ServiceWorkerError`, `PushPermissionDeniedError`, `PushSubscriptionKeysError`
- `bcc-frontend/src/lib/wallet/keplr.ts` → `KeplrUnavailableError`, `KeplrUserRejectedError`, `KeplrError`, `KeplrUnsupportedChainError`
- `bcc-frontend/src/lib/wallet/metamask.ts` → `MetaMaskUnavailableError`, `MetaMaskUserRejectedError`, `MetaMaskError`
- `bcc-frontend/src/lib/wallet/phantom.ts` → `PhantomUnavailableError`, `PhantomUserRejectedError`, `PhantomError`

UI consumers branch via `instanceof` and pass through `err.message` from these classes — that copy is **authored by us at construction time**, not server-supplied, so it is safe to render directly.

**Failure means:** A plain `new Error("text")` thrown from a browser-side helper is the regression. Pattern-matching `err.message.includes(...)` is the downstream symptom that γ.5's Section B catches. The fix is upstream — introduce a typed error class and update consumers to branch on `instanceof`.

---

## Appendix A — Failure Severity Decision Tree

When a Golden Path check fails, walk this triage:

1. **Did the platform serve the request at all?** No → site/plugin loading issue. Check plugin activation status.
2. **Was the response shape malformed?** Yes → contract break. Section 14.
3. **Did the mutation NOT persist to the canonical table?** Yes → repository or transaction bug. Check `wp-content/debug.log`.
4. **Did the mutation persist but no audit row?** Yes → §VIII.30 swallow fired silently. Section 4.2.
5. **Did the user experience generic error copy instead of contextual?** Yes → per-component `ERROR_COPY` map missing the code. Cosmetic, not operational.
6. **Did a DegradationMetric fire?** Yes → see the appropriate subsystem section.

## Appendix B — Things That Look Like Bugs But Aren't

These behaviors are intentional. If a future contributor "fixes" them, that's a regression:

- **Empty audit rows on no-op mutations** — `holder_group_join` does NOT fire on `CODE_ALREADY_MEMBER`. This is correct per pattern-registry §"Destructive mutation hardening" invariant 1.
- **`NullTrustReadService::isSuspended() → true`** — deny-by-default. If bcc-trust isn't loaded, every suspension check denies. This is the only correct fail-closed posture for a suspension gate.
- **`PeepSoGroupWriter::join` returning true on no-op** — its contract documents this. The audit gating in `MyGroupsEndpoint` pre-checks membership before calling the writer.
- **`Throttle::allow` fail-closed on no cache backend** — without Redis + without bcc-trust's `RateLimiter`, every mutation denies. This is by design — a previous wp_options-backed fallback caused write amplification on a contended table.
- **`AuditLogger::log` swallowing insert failures** — §VIII.30. Failure observable via `audit_log_swallow.log_write_failed`.
- **Sentry replay disabled** — by design until a redaction policy exists for wallet addresses, NFT holdings, dispute content.
- **Two HTTP clients on the frontend** — necessary scaffolding for the dual REST namespace migration; collapses when V-07 closes.

## Appendix C — Procedures That Are Not in This Document (Yet)

These are operational checks that warrant golden-path coverage but require more verification work before codifying:

- **Open community dispute voting — binding close.** End-to-end test requires ≥10 eligible voters (Apprentice+ AND Trust Neutral+, non-parties) to satisfy the dual quorum (10 counted voters & 7.5 counted effective weight) plus the 60% majority past the day-7 window. Never exercised end-to-end; the poll engine's unit suite covers the mechanics, not the live close→async-resolve chain.
- **OAuth verification (X / GitHub).** Round-trip requires live OAuth app credentials.
- **Helius webhook signature verification.** Requires Helius secret + a way to forge a delivery.
- **Search FULLTEXT index rebuild under load.** Requires a stampede simulator.
- **Cron-event scheduling during plugin re-activation.** Procedure exists but the failure mode (V2 NFT cron drift incident) is documented as a separate memory note.

Add these as they become exercisable.

---

## How to use this document

- **Before a release:** run every section. Mark failures. Do not release if any fail without an explicit deferral.
- **After a backend deploy:** run Sections 4, 5, 11, 12, 13. These catch the most common deploy regressions.
- **After a frontend deploy:** run Sections 1, 5.3, 14. These catch envelope drift + copy regressions.
- **When investigating a user report:** start with the section most likely to contain the failed surface. Each section names its canonical DB tables + DegradationMetrics for direct inspection.
- **When adding a new destructive mutation:** the recipe in pattern-registry §"Destructive mutation hardening" is the implementation doctrine; the verification doctrine is here. Add a new section if the mutation is operationally distinct (e.g. crosses the PeepSo boundary, emits a new audit action, registers a new DegradationMetric).

If a procedure here is wrong, **fix it**. This document is the canonical operational record, not a historical artifact. PRs to this file are reviewed like any other PR — see commit `0df0e87`'s shape for the pattern.
