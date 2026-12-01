<?php
/**
 * Contract-vs-code parity guard.
 *
 * Verifies parity in BOTH directions: every endpoint declared in
 * docs/api-contract-v1.md is actually registered in PHP via
 * register_rest_route(), and every in-scope registered route is either
 * documented in §4 or explicitly allowlisted in EXEMPT_INTERNAL.
 *
 * Catches the failure mode that surfaced 2026-05-26 in reverse: the
 * contract claimed `/wallets/project/{post_id}` had envelope drift,
 * but no live verification was ever performed and the claim was
 * wrong. A static parity probe (this file) + the api-contract-check.sh
 * deep-tier checker would have caught both directions of that drift
 * earlier.
 *
 * Sibling to scripts/subsystem-count-guard.php (different surface,
 * same shape: PHP token-walks code + regex-scans docs, diffs).
 *
 * Exit 0 = contract and code agree in both directions.
 * Exit 1 = drift detected. Any of:
 *            - a contract endpoint with no register_rest_route()  (clients 404)
 *            - a registered in-scope route undocumented and not allowlisted
 *            - a stale EXEMPT_INTERNAL entry (route gone / since documented)
 *
 * The latter two were WARN-only until 2026-07-24, while the 2026-05-26
 * backlog was cleared. It reached zero, so they now block — an
 * undocumented live route is a reachable surface no contract review has
 * seen, and a stale exemption silently pre-authorises whatever reappears
 * under its key.
 *
 * Run from repo root:
 *   php scripts/contract-parity-guard.php
 *
 * Scope deliberately tight:
 *   - Only the bcc/v1 + bcc-trust/v1 namespaces are compared.
 *   - Path-shape comparison only; HTTP method handled best-effort.
 *   - Live response-shape validation is the job of api-contract-check.sh
 *     (deep-tier). This guard is the cheap static gate.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run from CLI.\n");
    exit(1);
}

$REPO_ROOT = realpath(__DIR__ . '/..');
if ($REPO_ROOT === false) {
    fwrite(STDERR, "Cannot resolve repo root.\n");
    exit(1);
}

$CONTRACT_PATH = $REPO_ROOT . '/docs/api-contract-v1.md';
$PLUGIN_ROOTS = [
    $REPO_ROOT . '/app/public/wp-content/plugins/bcc-core',
    $REPO_ROOT . '/app/public/wp-content/plugins/bcc-search',
    $REPO_ROOT . '/app/public/wp-content/plugins/bcc-trust',
];

if (!is_readable($CONTRACT_PATH)) {
    fwrite(STDERR, "Missing: {$CONTRACT_PATH}\n");
    exit(2);
}

// Fail closed on a missing plugin tree. A bare umbrella checkout has no
// plugin trees; without this check the walker below silently yields zero
// files and the guard would PASS over nothing.
foreach ($PLUGIN_ROOTS as $root) {
    if (!is_dir($root)) {
        fwrite(STDERR, "Missing plugin root: {$root}\n"
            . "Check out bcc-core, bcc-search and bcc-trust under app/public/wp-content/plugins/ before running this guard.\n");
        exit(2);
    }
}

/*
|--------------------------------------------------------------------------
| NAMESPACES IN SCOPE
|--------------------------------------------------------------------------
| Only routes under these namespaces are flow through Envelope::wrap()
| and constitute the public contract surface. Others (wp/v2/*,
| akismet/*, internal admin AJAX) are intentionally out of scope.
*/

const IN_SCOPE_NAMESPACES = ['bcc/v1', 'bcc-trust/v1'];

/*
|--------------------------------------------------------------------------
| EXEMPT INTERNAL ROUTES
|--------------------------------------------------------------------------
| Routes registered in-scope but intentionally NOT part of the public
| api-contract-v1.md surface: operator/admin endpoints (manage_options /
| admin_permission_check) and machine endpoints (shared-secret webhooks,
| OAuth browser-redirect callbacks, liveness probes). Each was classified
| and its permission posture verified in docs/archive/route-audit-2026-06-10.md.
|
| Keys are 'METHOD /namespace/path' in the SAME normalized form this guard
| emits (path params as :name). Each entry carries a one-line reason.
|
| Anything registered, undocumented, AND not on this list is a real §γ
| contract gap — that is the signal the allowlist preserves. Keep it tight:
| do NOT add public/member-facing routes here to silence the WARN; document
| those in §4 instead. Stale entries (route deleted, or since documented)
| are reported below so the list stays honest.
*/
const EXEMPT_INTERNAL = [
    // — Admin (manage_options / admin_permission_check) —
    'GET /bcc/v1/system/health'                 => 'admin: health aggregate',
    'GET /bcc-trust/v1/health/read-model'       => 'admin: read-model coverage/drift',
    // The eight bcc-trust/v1 fraud/stats + analyze-user entries were
    // pruned 2026-07-21 with their routes (admin-audit dead-endpoint
    // cleanup) — the wp-admin fraud surface renders server-side.
    'POST /bcc/v1/admin/digest/run-now'         => 'admin: digest trigger (in-handler manage_options)',
    'GET /bcc/v1/admin/reports'                 => 'admin: moderation queue (in-handler manage_options)',
    'POST /bcc/v1/admin/reports/:id/resolve'    => 'admin: moderation resolve',
    'POST /bcc/v1/admin/reports/undo'           => 'admin: moderation undo (token-gated)',
    'GET /bcc/v1/disputes/health'               => 'admin: dispute-system health',
    'POST /bcc/v1/disputes/:id/resolve'         => 'admin: force-resolve dispute',
    'POST /bcc/v1/onchain/:page_id/refresh'     => 'admin: force on-chain re-fetch',

    // — Machine (shared-secret / OAuth callback / liveness) —
    'GET /bcc/v1/system/ping'                   => 'machine: public liveness probe (no sensitive data)',
    'GET /bcc/v1/digest/unsubscribe'            => 'machine: HMAC-token email unsubscribe link',
    'POST /bcc/v1/digest/unsubscribe'           => 'machine: RFC 8058 one-click unsubscribe (List-Unsubscribe-Post) — same HMAC token',
    'GET /bcc-trust/v1/github/callback'         => 'machine: GitHub OAuth redirect (CSRF state)',
    'GET /bcc-trust/v1/x/callback'              => 'machine: X OAuth redirect (CSRF state)',
    'POST /bcc/v1/onchain/helius/webhook'       => 'machine: Helius webhook (hash_equals secret)',
    'POST /bcc/v1/internal/indexer/tick'        => 'machine: Vercel cron (hash_equals secret)',
    'GET /bcc/v1/internal/identity'             => 'machine: env-identity probe for the site-URL guard (X-Bcc-Internal, hash_equals, fail-closed). Returns wp_options ROWS + wp-config CONSTANTS so drift between them is visible; deliberately never the table prefix.',
    'POST /bcc/v1/auth/oauth'                   => 'machine: NextAuth SSO bridge (X-Bcc-Oauth-Secret, hash_equals, fail-closed)',
];

/*
|--------------------------------------------------------------------------
| PARSERS
|--------------------------------------------------------------------------
| The contract §4 header parser, path normalisation and the
| register_rest_route() token-walker live in scripts/lib/rest-routes.php,
| shared with scripts/impact/bcc-impact.php so the impact map reads routes
| exactly the way this guard compares them.
*/

require_once __DIR__ . '/lib/rest-routes.php';

/*
|--------------------------------------------------------------------------
| COMPARE
|--------------------------------------------------------------------------
*/

// Fixture-only switch for scripts/tests/guards-fail-closed.test.sh. The
// real allowlist names routes a fixture doesn't register, so every fixture
// run would fail on stale entries and no positive case could assert exit 0.
// The switch can only TIGHTEN the guard: an empty allowlist turns every
// exempt route into an undocumented FAIL. It cannot turn a red tree green.
$EXEMPT = getenv('BCC_CONTRACT_PARITY_EMPTY_ALLOWLIST') === '1' ? [] : EXEMPT_INTERNAL;

$contractEndpoints   = parse_contract_endpoints($CONTRACT_PATH);
$crossFileConstants  = collect_all_class_constants($PLUGIN_ROOTS);
$phpRoutes           = parse_php_routes($PLUGIN_ROOTS, $crossFileConstants);

// Build a set of code-registered endpoints in scope: { (method, full-path) }
// where full-path = /{namespace}/{path-normalized}, restricted to
// IN_SCOPE_NAMESPACES.
$codeSet = [];
// $editableKey[KEY] is true only when EVERY config that registers KEY is
// an EDITABLE triple. One plain POST config on the path makes it false.
$editableKey = [];
$unresolved = [];
foreach ($phpRoutes as $r) {
    // An unresolved namespace/path can't be scoped, so it always fails.
    // An unresolved method set only matters for an in-scope route.
    $pathUnresolved = $r['namespace'] === '?' || $r['path'] === '?';
    if ($pathUnresolved) {
        $unresolved[] = $r;
        continue;
    }
    if (!in_array($r['namespace'], IN_SCOPE_NAMESPACES, true)) {
        continue;
    }
    if ($r['methods_unresolved']) {
        $unresolved[] = $r;
        continue;
    }
    $fullPath = '/' . $r['namespace'] . normalize_path($r['path']);
    $fullPath = rtrim($fullPath, '/');
    foreach ($r['configs'] as $c) {
        foreach ($c['methods'] as $m) {
            $key = $m . ' ' . $fullPath;
            $codeSet[$key] = $r;
            $editableKey[$key] = ($editableKey[$key] ?? true) && $c['triple'];
        }
    }
}

// Match each contract endpoint.
$missing = [];
foreach ($contractEndpoints as $ce) {
    $key = $ce['method'] . ' ' . $ce['path'];
    $altKey = '* ' . $ce['path']; // catch-all-methods registrations
    if (!isset($codeSet[$key]) && !isset($codeSet[$altKey])) {
        // Try cross-method match: maybe code registers EDITABLE (POST/PUT/PATCH)
        // but the contract only specified POST — already handled above by
        // exploding methods.
        $missing[] = $ce;
    }
}

// Contract-extra warnings: code endpoints not declared in contract.
$contractPathSet = [];
foreach ($contractEndpoints as $ce) {
    $contractPathSet[$ce['method'] . ' ' . $ce['path']] = true;
}
$undocumented = [];
$exemptMatched = [];
foreach ($codeSet as $key => $r) {
    if (!isset($contractPathSet[$key])) {
        // Match on METHOD + path. Documenting `GET /x` must not also
        // document a code-registered `DELETE /x`. Two narrow exceptions:
        //  - a registration with no explicit methods ('*') may match any
        //    documented method on its path, because the parser genuinely
        //    can't see its method set;
        //  - a POST/PUT/PATCH verb from a single EDITABLE-triple config is
        //    documented when any verb of the triple is (one handler).
        [$m, $p] = explode(' ', $key, 2);
        $documented = false;
        $siblings = [];
        if ($m === '*') {
            $siblings = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
        } elseif (($editableKey[$key] ?? false) && in_array($m, ['POST', 'PUT', 'PATCH'], true)) {
            $siblings = ['POST', 'PUT', 'PATCH'];
        }
        foreach ($siblings as $candidate) {
            if (isset($contractPathSet[$candidate . ' ' . $p])) {
                $documented = true;
                break;
            }
        }
        if (!$documented) {
            // Intentionally-internal (admin/machine) routes are allowlisted
            // and don't belong in the public contract. Everything else is a
            // real §γ gap.
            if (array_key_exists($key, $EXEMPT)) {
                $exemptMatched[$key] = true;
            } else {
                $undocumented[] = $key;
            }
        }
    }
}

// Allowlist hygiene: an EXEMPT_INTERNAL entry is stale if its route is no
// longer registered (renamed/deleted) or has since been documented in the
// contract (redundant). Either way the entry should be pruned so the list
// keeps meaning what it says.
$staleExempt = [];
foreach ($EXEMPT as $exemptKey => $_reason) {
    $registered = isset($codeSet[$exemptKey]);
    $documented = isset($contractPathSet[$exemptKey]);
    if (!$registered) {
        $staleExempt[$exemptKey] = 'no longer registered — remove from allowlist';
    } elseif ($documented) {
        $staleExempt[$exemptKey] = 'now documented in §4 — remove from allowlist';
    }
}

/*
|--------------------------------------------------------------------------
| REPORT
|--------------------------------------------------------------------------
*/

echo "Contract endpoints parsed: " . count($contractEndpoints) . "\n";
echo "Code-registered routes parsed: " . count($phpRoutes) . " (in-scope: " . count($codeSet) . ")\n";
if ($unresolved !== []) {
    echo "Unresolved (could not extract namespace/path from PHP): " . count($unresolved) . "\n";
}
echo "\n";

$exit = 0;

// Vacuity floor: a parse that finds nothing compares nothing. Zero contract
// endpoints means the §4 header format drifted; zero in-scope code routes
// means the plugin trees are empty or the extractor broke. Either way every
// check below would trivially pass.
if (count($contractEndpoints) === 0) {
    $exit = 1;
    echo "FAIL: parsed 0 contract endpoints from docs/api-contract-v1.md; the §4 `#### `METHOD /path`` header format may have changed.\n\n";
}
if (count($codeSet) === 0) {
    $exit = 1;
    echo "FAIL: parsed 0 in-scope register_rest_route() endpoints; the plugin trees are empty or the extractor broke.\n\n";
}

if ($missing !== []) {
    $exit = 1;
    echo "FAIL: " . count($missing) . " contract endpoint(s) not registered in any plugin's register_rest_route():\n";
    foreach ($missing as $m) {
        echo sprintf(
            "  - %s %s  (docs/api-contract-v1.md:%d)\n",
            $m['method'], $m['raw'], $m['lineno']
        );
    }
    echo "\n";
} else {
    echo "PASS: every contract-declared endpoint has a matching register_rest_route() in PHP.\n\n";
}

echo "Exempt internal routes (allowlisted admin/machine — see EXEMPT_INTERNAL): " . count($exemptMatched) . "\n\n";

if ($staleExempt !== []) {
    // Blocking: a stale entry means the route was deleted or has since been
    // documented, but its exemption lingers — and a lingering exemption
    // silently pre-authorises any future route that reappears under the same
    // key. Pruning is trivial; leaving it rots the allowlist.
    $exit = 1;
    echo "FAIL: " . count($staleExempt) . " stale EXEMPT_INTERNAL allowlist entr(y/ies) — prune:\n";
    foreach ($staleExempt as $k => $why) {
        echo "  - {$k}  ({$why})\n";
    }
    echo "\n";
}

if ($undocumented !== []) {
    // Blocking as of 2026-07-24. This was a WARN while the 2026-05-26 first
    // run's backlog was being cleared (contract v1.22/v1.23 retractions); that
    // backlog reached zero, so the ratchet now engages. An undocumented
    // in-scope route is a LIVE, reachable surface that no contract review has
    // seen — precisely how forgotten endpoints accumulate. §9 requires the
    // contract be verified, not assumed, so the docs land in the same PR as
    // the route. Genuinely internal routes have an escape hatch:
    // EXEMPT_INTERNAL, with a stated reason.
    $exit = 1;
    echo "FAIL: " . count($undocumented) . " in-scope route(s) registered in PHP, undocumented in §4, and NOT allowlisted.\n";
    echo "Each is a real §γ gap: document it in docs/api-contract-v1.md §4, or — if genuinely\n";
    echo "internal — add it to the EXEMPT_INTERNAL allowlist with a reason.\n";
    foreach ($undocumented as $u) {
        echo "  - {$u}\n";
    }
    echo "\n";
} else {
    echo "PASS: every undocumented in-scope route is accounted for by the EXEMPT_INTERNAL allowlist.\n\n";
}

if ($unresolved !== []) {
    // Blocking: an unresolved site is a route the guard cannot see, so it
    // can be neither matched against the contract nor reported as
    // undocumented. Treating it as a pass would let any route escape review
    // just by building its path from an expression the parser can't follow.
    $exit = 1;
    echo "\nFAIL: UNRESOLVED PHP register_rest_route() sites (couldn't parse namespace or path):\n";
    foreach ($unresolved as $u) {
        echo sprintf("  - %s:%d (namespace=%s, path=%s%s)\n",
            str_replace($REPO_ROOT, '', $u['file']), $u['lineno'], $u['namespace'], $u['path'],
            $u['methods_unresolved'] ? ', methods=UNRESOLVED' : '');
    }
    echo "\nThese sites use cross-file constants or non-string expressions; the parser couldn't resolve.\n";
    echo "Add same-file `const NAME = 'literal'` if the site is in-scope.\n";
}

exit($exit);
