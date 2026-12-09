#!/usr/bin/env bash
#
# Regression tests for the impact map, scripts/impact/bcc-impact.php.
#
# Runs the tool against a synthetic layout, scripts/tests/fixtures/impact/:
# three fake plugins, a few frontend client modules and a mini contract.
# Each case first copies the fixture to a throwaway root, so the cases that
# simulate drift (a route renamed or removed, a parameter renamed, a new
# competing route) never touch the checked-in fixture. No network, no DB,
# and independent of the sibling checkouts.
#
# A drift case whose edit does not apply fails (replace() checks that its
# text occurs exactly once), so a stale fixture cannot pass by accident.

set -uo pipefail

HARNESS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPTS="$(cd "$HARNESS_DIR/.." && pwd)"
IMPACT="$SCRIPTS/impact/bcc-impact.php"
FIXTURE="$HARNESS_DIR/fixtures/impact"
PLUGINS="app/public/wp-content/plugins"
ROUTES="$PLUGINS/bcc-trust/routes.php"

command -v php >/dev/null 2>&1 || { echo "harness: php not available" >&2; exit 2; }
[ -f "$IMPACT" ] || { echo "harness: cannot find $IMPACT" >&2; exit 2; }
[ -d "$FIXTURE/$PLUGINS" ] || { echo "harness: cannot find the fixture at $FIXTURE" >&2; exit 2; }

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

PASSED=0
FAILED=0
ok()   { PASSED=$((PASSED + 1)); printf '  ok   %s\n' "$1"; }
bad()  { FAILED=$((FAILED + 1)); printf '  FAIL %s\n' "$1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }
check() { if eval "$2"; then ok "$1"; else bad "$1 (rc=$RC)" "$OUT"; fi; }

# new_root <name>: a fresh copy of the fixture. Prints its path.
new_root() {
  local root="$TMP/$1"
  cp -R "$FIXTURE" "$root"
  printf '%s' "$root"
}

# run <root> <args...>: sets OUT and RC. Runs from inside the root so no
# path argument needs converting on Windows.
run() {
  local root="$1"; shift
  OUT="$(cd "$root" && php "$IMPACT" "$@" --root . 2>&1)"
  RC=$?
}

# replace <root> <file> <from> <to>: edit one file of a case root; fails
# unless <from> occurs exactly once.
replace() {
  (cd "$1" && php -r '
    $s = file_get_contents($argv[1]);
    if (substr_count($s, $argv[2]) !== 1) { fwrite(STDERR, "replace: expected one \"{$argv[2]}\" in {$argv[1]}\n"); exit(1); }
    file_put_contents($argv[1], str_replace($argv[2], $argv[3], $s));
  ' "$2" "$3" "$4")
}

has()  { printf '%s\n' "$OUT" | grep -qF -- "$1"; }

# run_strict <root> <args...>: like run, with every PHP notice enabled and
# stderr kept apart in ERR, so a test can require that there is none.
run_strict() {
  local root="$1"; shift
  OUT="$(cd "$root" && php -d error_reporting=-1 -d display_errors=1 "$IMPACT" "$@" --root . 2>"$TMP/stderr")"
  RC=$?
  ERR="$(cat "$TMP/stderr")"
}

json_ok() { printf '%s' "$OUT" | php -r 'json_decode(stream_get_contents(STDIN)); exit(json_last_error() === 0 ? 0 : 1);'; }

ORDER_SEARCH="register_rest_route('bcc/v1', '/things/search', ['methods' => 'GET', 'callback' => [\$this, 'search'], 'permission_callback' => '__return_true']);"
ORDER_ID="register_rest_route('bcc/v1', '/things/(?P<id>[a-z0-9-]+)', ['methods' => 'GET', 'callback' => [\$this, 'thing'], 'permission_callback' => '__return_true']);"
# The same route string as ORDER_ID, registered for POST.
ORDER_ID_POST="register_rest_route('bcc/v1', '/things/(?P<id>[a-z0-9-]+)', ['methods' => 'POST', 'callback' => [\$this, 'thingPost'], 'permission_callback' => '__return_true']);"
# The same key as ORDER_ID (GET /bcc/v1/things/:id) under a regex that rejects "search".
ORDER_ID_DIGITS="register_rest_route('bcc/v1', '/things/(?P<id>\d+)', ['methods' => 'GET', 'callback' => [\$this, 'thingById'], 'permission_callback' => '__return_true']);"

echo "impact map: base fixture"
R="$(new_root base)"

run "$R" summary
check "summary counts every client function, route and hook" \
  '[ "$RC" -eq 0 ] && has "Frontend client functions in bcc-frontend/src/lib/api: 14 (in 5 modules)" \
   && has "mapped exactly (every call resolves to one route):  11" \
   && has "REST endpoints registered (METHOD + path): 16 from 14 register_rest_route() sites" \
   && has "with a caller in src/lib/api: 14" && has "cross-plugin: 3   dynamic sites: 1"'

run "$R" summary --json
check "summary --json is valid JSON with the same counts" \
  '[ "$RC" -eq 0 ] && printf "%s" "$OUT" | php -r "\$d = json_decode(stream_get_contents(STDIN), true);
     exit(is_array(\$d) && \$d[\"client_functions\"][\"mapped\"] === 11 && \$d[\"endpoints\"][\"total\"] === 16 ? 0 : 1);"'

run "$R" client getThingSearch
check "registration order decides between a literal and a parameter route (same file)" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/things/search  ->  GET /bcc/v1/things/search" \
   && has "registration order decides (one file, read top to bottom; WordPress serves the first match): GET /bcc/v1/things/search at app/public/wp-content/plugins/bcc-trust/routes.php:25; GET /bcc/v1/things/:id at app/public/wp-content/plugins/bcc-trust/routes.php:26"'

run "$R" route "GET /bcc/v1/things/:id"
check "the parameter route does not list the literal caller" \
  '[ "$RC" -eq 0 ] && has "getThing  " && ! has "getThingSearch"'

run "$R" route "GET /bcc/v1/things/search"
check "the literal route lists its caller, marked as decided by registration order" \
  '[ "$RC" -eq 0 ] && has "getThingSearch  bcc-frontend/src/lib/api/things-endpoints.ts:6  (call :7 bccFetchAsClient)  [by registration order]"'

run "$R" client getThing
check "a placeholder prefers the parameter route over the literal one" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/things/{id}  ->  GET /bcc/v1/things/:id" \
   && has "outranked (a placeholder is taken as a parameter value, not this literal): GET /bcc/v1/things/search"'

run "$R" client getFileAb
check "a spanning route registered first serves a longer literal path" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/files/a/b  ->  GET /bcc/v1/files/:path" \
   && has "GET /bcc/v1/files/:path at app/public/wp-content/plugins/bcc-trust/more-routes.php:14; GET /bcc/v1/files/a/b at app/public/wp-content/plugins/bcc-trust/more-routes.php:15"'

run_strict "$R" client getFileAb --json
check "routes of different lengths compare without a notice, and --json stays valid" \
  '[ "$RC" -eq 0 ] && [ -z "$ERR" ] && json_ok'

run_strict "$R" unresolved --json
check "the full unresolved list raises no notice either" '[ "$RC" -eq 0 ] && [ -z "$ERR" ] && json_ok'

run "$R" route "POST /bcc/v1/prefs"
check "an EDITABLE verb is documented by its sibling's contract heading" \
  '[ "$RC" -eq 0 ] && has "contract:   docs/api-contract-v1.md:20  \`PATCH /bcc/v1/prefs\`  (documented as PATCH; same handler set)"'

run "$R" unresolved
check "EDITABLE siblings of a documented, called verb are neither undocumented nor uncalled" \
  '[ "$RC" -eq 0 ] && ! has "POST /bcc/v1/prefs" && ! has "PUT /bcc/v1/prefs"'

run "$R" client pingRaw
check "a bare fetch() takes its namespace from /wp-json/<ns>/" \
  '[ "$RC" -eq 0 ] && has "POST /bcc/v1/ping-raw  ->  POST /bcc/v1/ping-raw"'

run "$R" client poke
check "a route registered without a methods argument matches any method" \
  '[ "$RC" -eq 0 ] && has "PUT /bcc/v1/wild  ->  * /bcc/v1/wild"'

run "$R" unresolved --kind client-truncated
check "a path with more alternatives than the cap is reported, not cut silently" \
  '[ "$RC" -eq 0 ] && has "more-endpoints.ts:22  getManyShapes"'

run "$R" client listGadgetItems
check "module constants, a module helper and a query helper build the path" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/gadgets/items  ->  GET /bcc/v1/gadgets/items"'

run "$R" client getWidget
check "a template literal in an exported arrow function resolves" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/widgets/{id}  ->  GET /bcc/v1/widgets/:id"'

run "$R" client getPopularWidgets
check "a method chosen by a ternary of option objects is read" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/widgets/popular  ->  GET /bcc/v1/widgets/popular"'

run "$R" client endorse
check "bccTrustFetch resolves into the bcc-trust/v1 namespace" \
  '[ "$RC" -eq 0 ] && has "POST /bcc-trust/v1/endorse  ->  POST /bcc-trust/v1/endorse"'

run "$R" unresolved --kind client-method-mismatch
check "a method the route does not accept is a method mismatch" \
  '[ "$RC" -eq 0 ] && has "deleteGadgetItems: DELETE /bcc/v1/gadgets/items  | routes: GET /bcc/v1/gadgets/items"'

run "$R" unresolved --kind client-no-path
check "a path built only from a parameter is listed, not matched" \
  '[ "$RC" -eq 0 ] && has "gadgets-endpoints.ts:32  fetchAnything: GET /bcc/v1/{path}"'

run "$R" route "GET /bcc/v1/fx/:slug"
check "a route built from class constants shows contract, class, callback and permission" \
  '[ "$RC" -eq 0 ] && has "contract:   docs/api-contract-v1.md:16" && has "routes.php:12  class FxEndpoint" \
   && has "callback:            [\$this, '"'"'show'"'"']  (config at :13)" \
   && has "permission_callback: [self::class, '"'"'canRead'"'"']" && has "getFx  "'

run "$R" route "GET fx/{name}"
check "a route query may omit the namespace and name its parameter differently" \
  '[ "$RC" -eq 0 ] && has "matched by same path, different parameter names" && has "GET /bcc/v1/fx/:slug"'

run "$R" route "GET /bcc/v1/nope"
check "an unknown route exits 1" '[ "$RC" -eq 1 ] && has "No registered route matches GET /bcc/v1/nope"'

run "$R" hooks
check "the cross-plugin hook is listed with both sites; same-plugin and test hooks are not" \
  '[ "$RC" -eq 0 ] && has "fx_core_event  (action, cross-plugin)" \
   && has "fired     bcc-core   app/public/wp-content/plugins/bcc-core/core.php:20  do_action" \
   && has "listened  bcc-search app/public/wp-content/plugins/bcc-search/search.php:4  add_action" \
   && ! has "fx_local_event" && ! has "fx_from_tests" && ! has "StubTest"'

run "$R" unresolved --kind hook-dynamic
check "a dynamic hook name is listed with its expression" \
  '[ "$RC" -eq 0 ] && has "bcc-core/core.php:22  do_action('"'"'fx_'"'"' . \$kind . '"'"'_changed'"'"')"'

run "$R" unresolved --kind hook-external
check "listened-only hooks are external; a matching dynamic fire site is named" \
  '[ "$RC" -eq 0 ] && has "core.php:14  init  | 1 listener(s)" && has "rest_api_init  | 1 listener(s)" \
   && has "fx_item_changed  | 1 listener(s); a dynamic fire site may produce it: app/public/wp-content/plugins/bcc-core/core.php:22"'

run "$R" hook fx_const_changed
check "hooks named by class constants (self::, imported, fully qualified) are joined across plugins" \
  '[ "$RC" -eq 0 ] && has "fx_const_changed  (action, cross-plugin)" \
   && has "fired     bcc-core   app/public/wp-content/plugins/bcc-core/hooks.php:12  do_action" \
   && has "listened  bcc-search app/public/wp-content/plugins/bcc-search/search.php:21  add_action" \
   && has "listened  bcc-trust  app/public/wp-content/plugins/bcc-trust/more-routes.php:21  add_filter"'

run "$R" hook fx_ref_event
check "a file whose only hook call is do_action_ref_array() is scanned" \
  '[ "$RC" -eq 0 ] && has "fx_ref_event  (action, cross-plugin)" \
   && has "fired     bcc-core   app/public/wp-content/plugins/bcc-core/ref.php:7  do_action_ref_array"'

run "$R" hook fx_local_event
check "hook shows a same-plugin hook, not marked cross-plugin" \
  '[ "$RC" -eq 0 ] && has "fx_local_event  (action)"'

run "$R" hook fx_nope
check "an unknown hook exits 1" '[ "$RC" -eq 1 ]'

run "$R" client shouldNotBeScanned
check "*.test.ts files are not scanned" '[ "$RC" -eq 1 ]'

run "$R" route "GET /bcc/v1/from-tests"
check "plugin tests/ directories are not scanned" '[ "$RC" -eq 1 ]'

R2="$(new_root dot-dirs)"
mkdir -p "$R2/$PLUGINS/bcc-trust/.git/cache"
printf '<?php\nregister_rest_route("bcc/v1", "/from-git", ["methods" => "GET"]);\ndo_action("fx_from_git");\n' \
  > "$R2/$PLUGINS/bcc-trust/.git/cache/cached.php"
run "$R2" summary
check "PHP under a plugin's dot-directories (.git caches) is not scanned" \
  '[ "$RC" -eq 0 ] && has "16 from 14 register_rest_route() sites" && has "4 fired (4 sites)"'

run "$R" unresolved
check "informational kinds list the uncalled and undocumented routes" \
  '[ "$RC" -eq 0 ] && has "route-no-client (2)" && has "route-undocumented (1)" \
   && has "search.php:12  GET /bcc/v1/fx-search" && has "more-routes.php:15  GET /bcc/v1/files/a/b" \
   && ! has "contract-unregistered"'

run "$R" route "GET /bcc/v1/fx/:slug"
check "frontend callers are labelled with the scope they were looked for in" \
  '[ "$RC" -eq 0 ] && has "frontend callers (src/lib/api only): 1"'

echo "impact map: changed routes"

R="$(new_root order-swapped)"
replace "$R" "$ROUTES" "$ORDER_SEARCH" "__ORDER_SWAP__"
replace "$R" "$ROUTES" "$ORDER_ID" "$ORDER_SEARCH"
replace "$R" "$ROUTES" "__ORDER_SWAP__" "$ORDER_ID"
run "$R" client getThingSearch
check "registration order swapped: the parameter route registered first now serves things/search" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/things/search  ->  GET /bcc/v1/things/:id" \
   && has "GET /bcc/v1/things/:id at app/public/wp-content/plugins/bcc-trust/routes.php:25; GET /bcc/v1/things/search at app/public/wp-content/plugins/bcc-trust/routes.php:26"'
run "$R" route "GET /bcc/v1/things/search"
check "... and the literal route is left with no caller" \
  '[ "$RC" -eq 0 ] && has "frontend callers (src/lib/api only): 0" && ! has "getThingSearch"'

R="$(new_root order-across-files)"
replace "$R" "$ROUTES" "$ORDER_ID" "// moved to bcc-core"
printf '<?php\n%s\n' "$ORDER_ID" > "$R/$PLUGINS/bcc-core/things-id.php"
run "$R" unresolved --kind client-order-dependent
check "registered in different files: the call is order-dependent, with both sites" \
  '[ "$RC" -eq 0 ] && has "getThingSearch: GET /bcc/v1/things/search  | routes: GET /bcc/v1/things/:id, GET /bcc/v1/things/search; registered at app/public/wp-content/plugins/bcc-core/things-id.php:2, app/public/wp-content/plugins/bcc-trust/routes.php:25"'
run "$R" route "GET /bcc/v1/things/search"
check "... and each route lists it as a possible caller only" \
  '[ "$RC" -eq 0 ] && has "frontend callers (src/lib/api only): 0" \
   && has "getThingSearch  bcc-frontend/src/lib/api/things-endpoints.ts:7  /bcc/v1/things/search  [client-order-dependent]"'

# WordPress keys routes by their route string: a later registration of the
# same string (any method) takes the FIRST one's place in the order.
# Lines: 25 things/:id POST, 26 things/search GET, 27 things/:id GET.
R="$(new_root order-slot)"
replace "$R" "$ROUTES" "$ORDER_SEARCH" "$ORDER_ID_POST
$ORDER_SEARCH"
run "$R" client getThingSearch
check "a route's order is set by the first registration of its exact path, whatever the method" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/things/search  ->  GET /bcc/v1/things/:id" \
   && has "GET /bcc/v1/things/:id at app/public/wp-content/plugins/bcc-trust/routes.php:27 (its path is first registered at :25); GET /bcc/v1/things/search at app/public/wp-content/plugins/bcc-trust/routes.php:26"'
check "... a same-file registration for another method shows as the slot note, not as a site" \
  '! has "POST /bcc/v1/things/:id at"'

# WordPress's order is global: another file registering the same route
# string (here for POST) may hold its slot first, depending on load order.
R="$(new_root order-string-in-other-file)"
printf '<?php\n%s\n' "$ORDER_ID_POST" > "$R/$PLUGINS/bcc-core/things-post.php"
run "$R" unresolved --kind client-order-dependent
check "a route string also registered in another file makes the call order-dependent, with all sites" \
  '[ "$RC" -eq 0 ] && has "getThingSearch: GET /bcc/v1/things/search  | routes: GET /bcc/v1/things/:id, GET /bcc/v1/things/search; registered at app/public/wp-content/plugins/bcc-core/things-post.php:2, app/public/wp-content/plugins/bcc-trust/routes.php:25, app/public/wp-content/plugins/bcc-trust/routes.php:26"'

# A key registered under two regexes: only the one that fits takes part.
# Lines: 25 things/(?P<id>\d+) GET (does not fit "search"), 26 search, 27 things/:id GET.
R="$(new_root order-unfit-regex)"
replace "$R" "$ROUTES" "$ORDER_SEARCH" "$ORDER_ID_DIGITS
$ORDER_SEARCH"
run "$R" client getThingSearch
check "a registration whose regex does not fit the path does not take part in the order" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/things/search  ->  GET /bcc/v1/things/search" \
   && has "GET /bcc/v1/things/search at app/public/wp-content/plugins/bcc-trust/routes.php:26; GET /bcc/v1/things/:id at app/public/wp-content/plugins/bcc-trust/routes.php:27" \
   && ! has "routes.php:25"'

R="$(new_root renamed-route)"
replace "$R" "$ROUTES" "'/widgets/popular'" "'/widgets/trending'"
run "$R" unresolved
check "(a) a renamed route path leaves its client unresolved and its contract entry unregistered" \
  '[ "$RC" -eq 0 ] && has "getPopularWidgets: GET /bcc/v1/widgets/popular  | as written: \"widgets/popular\"" \
   && has "docs/api-contract-v1.md:10  GET /bcc/v1/widgets/popular" && has "client-unmatched (1)"'

R="$(new_root renamed-param)"
replace "$R" "$ROUTES" "'/widgets/(?P<id>\d+)'" "'/widgets/(?P<widget_id>\d+)'"
run "$R" client getWidget
check "(b) a renamed route parameter still matches (parameters are positional)" \
  '[ "$RC" -eq 0 ] && has "[mapped]" && has "GET /bcc/v1/widgets/{id}  ->  GET /bcc/v1/widgets/:widget_id"'
run "$R" unresolved --kind contract-unregistered
check "(b) ... while the contract join, by name like the guard, lists the old entry" \
  '[ "$RC" -eq 0 ] && has "docs/api-contract-v1.md:12  GET /bcc/v1/widgets/{id}"'

R="$(new_root removed-route)"
replace "$R" "$ROUTES" "register_rest_route('bcc/v1', '/gadgets/items'," "// removed('bcc/v1', '/gadgets/items',"
run "$R" unresolved
check "(c) a contract entry whose route was removed is listed, and its client is unmatched" \
  '[ "$RC" -eq 0 ] && has "contract-unregistered (1)" && has "docs/api-contract-v1.md:14  GET /bcc/v1/gadgets/items" \
   && has "listGadgetItems: GET /bcc/v1/gadgets/items"'

R="$(new_root ambiguous)"
replace "$R" "$ROUTES" "add_action('rest_api_init'" \
  "register_rest_route('bcc/v1', '/widgets/(?P<code>[a-z0-9]+)', ['methods' => 'GET', 'callback' => 'fx_widget_code']);
add_action('rest_api_init'"
run "$R" unresolved --kind client-ambiguous
check "(d) a second parameter route with another regex makes a placeholder call ambiguous" \
  '[ "$RC" -eq 0 ] && has "getWidget: GET /bcc/v1/widgets/{id}  | routes: GET /bcc/v1/widgets/:code, GET /bcc/v1/widgets/:id"'
run "$R" route "GET /bcc/v1/widgets/:id"
check "(d) ... the route shows it as a possible, not a definite, caller" \
  '[ "$RC" -eq 0 ] && has "frontend callers (src/lib/api only): 0" \
   && has "frontend calls that may hit it (ambiguous or order-dependent): 1"'
run "$R" client getPopularWidgets
check "(d) ... while the literal route, registered first in the same file, still serves its literal call" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/widgets/popular  ->  GET /bcc/v1/widgets/popular" \
   && has "registration order decides"'
run "$R" route "GET /bcc/v1/widgets/42"
check "(d) ... and a concrete path both routes accept is answered by registration order" \
  '[ "$RC" -eq 0 ] && has "matched by pattern" \
   && has "WordPress serves the first registered (one file, read top to bottom): GET /bcc/v1/widgets/:id"'

R="$(new_root after-class)"
replace "$R" "$PLUGINS/bcc-trust/more-routes.php" "// Listens to a hook named by an imported class constant." \
  "register_rest_route('bcc/v1', '/after-class', ['methods' => 'GET', 'callback' => 'fx_after']);
// Listens to a hook named by an imported class constant."
run "$R" route "GET /bcc/v1/after-class"
check "a route registered after a class body is not attributed to that class" \
  '[ "$RC" -eq 0 ] && has "registered: bcc-trust  app/public/wp-content/plugins/bcc-trust/more-routes.php:20" && ! has "class FxMore"'
run "$R" route "POST /bcc/v1/prefs"
check "... while one inside the class still is" '[ "$RC" -eq 0 ] && has "more-routes.php:11  class FxMore"'

echo "impact map: evaluator limits and notices"

# chain <var> <prefix> <n>: `v === 1 ? "p1" : … : "pn"`, an n-way ternary.
chain() {
  local s="" i
  for ((i = 1; i < $3; i++)); do s+="$1 === $i ? \"$2$i\" : "; done
  printf '%s"%s%s"' "$s" "$2" "$3"
}
R="$(new_root overflow)"
cat > "$R/bcc-frontend/src/lib/api/overflow-endpoints.ts" <<'TS'
import { bccFetchAsClient } from "@/lib/api/client";

export function getThingByKind(half: boolean, kind: number): Promise<unknown> {
  return bccFetchAsClient(half ? (__KIND_CHAIN_A__) : (__KIND_CHAIN_B__));
}

export function getThingSearchFiltered(a: boolean, b: boolean, c: boolean, d: boolean, e: boolean, f: boolean): Promise<unknown> {
  return bccFetchAsClient(`things/search?${a ? "a=1&" : ""}${b ? "b=1&" : ""}${c ? "c=1&" : ""}${d ? "d=1&" : ""}${e ? "e=1&" : ""}${f ? "f=1" : ""}`);
}

export function getThingOddMethod(pick: number): Promise<unknown> {
  return bccFetchAsClient("things/search", { method: __METHOD_CHAIN__ });
}
TS
# 17 + 16 = 33 path alternatives, each chain shallow enough for the
# evaluator's nesting guard, so only the union (ts_dedupe) overflows.
replace "$R" bcc-frontend/src/lib/api/overflow-endpoints.ts "__KIND_CHAIN_A__" "$(chain kind things/a 17)"
replace "$R" bcc-frontend/src/lib/api/overflow-endpoints.ts "__KIND_CHAIN_B__" "$(chain kind things/b 16)"
# Parenthesised: unbracketed, `a ? b : c || d ? e : f` is one 33-deep ternary
# that hits the evaluator's nesting guard instead of overflowing.
replace "$R" bcc-frontend/src/lib/api/overflow-endpoints.ts "__METHOD_CHAIN__" "($(chain pick m 17)) || ($(chain pick n 16))"
run "$R" unresolved --kind client-truncated
check "33 alternatives from ternaries alone (no concatenation) are reported as truncated" \
  '[ "$RC" -eq 0 ] && has "overflow-endpoints.ts:4  getThingByKind"'
check "a query string's 64 variants do not count against the cap" '! has "getThingSearchFiltered"'
check "an overflowing method expression does not mark the path truncated" '! has "getThingOddMethod"'
run "$R" client getThingSearchFiltered
check "... and that path still resolves" '[ "$RC" -eq 0 ] && has "[mapped]" && has "GET /bcc/v1/things/search  ->  GET /bcc/v1/things/search"'
run "$R" unresolved --kind client-method-unknown
check "... while the unreadable method itself is reported" '[ "$RC" -eq 0 ] && has "getThingOddMethod: ? /bcc/v1/things/search"'

# A notice raised while the tool runs must reach stderr, never stdout. It is
# raised from an auto_prepend_file's shutdown function, which runs after the
# tool's own ini_set(): the same on every OS, with a fixed marker, and no
# test hook in the tool itself.
R="$(new_root notice)"
printf '<?php\nregister_shutdown_function(static function (): void { trigger_error("impact-test-notice", E_USER_NOTICE); });\n' \
  > "$R/notice-prepend.php"
# ./ resolves against the working directory on every OS, whatever include_path is.
OUT="$(cd "$R" && php -d error_reporting=-1 -d display_errors=1 -d auto_prepend_file=./notice-prepend.php \
  "$IMPACT" summary --json --root . 2>"$TMP/stderr")"
RC=$?
ERR="$(cat "$TMP/stderr")"
check "a PHP notice goes to stderr and --json stays valid" \
  '[ "$RC" -eq 0 ] && json_ok && printf "%s" "$ERR" | grep -qF "impact-test-notice"'

# glob('*.ts') also returns a directory named like a module.
R="$(new_root dir-named-ts)"
mkdir -p "$R/bcc-frontend/src/lib/api/weird.ts"
run_strict "$R" summary
check "a directory named *.ts is not read as a client module" \
  '[ "$RC" -eq 0 ] && [ -z "$ERR" ] && has "(in 5 modules)"'

echo "impact map: tests command"

# Its own synthetic layout (fixtures/impact/tests-command): three plugins with
# composer scripts and phpunit configs, a frontend with import hops, mocks and
# a source scan, and a contract fixture copied into two repos.
T="$(new_root tests-command)/tests-command"

run "$T" tests bcc-core:src/FxRepo.php
check "tests: CI still runs everything, and the output says so" \
  '[ "$RC" -eq 0 ] && has "Suggestions only: CI still runs every suite in full, and nothing here is skipped."'
check "tests: a PHP test calling the changed class statically, with the command" \
  'has "tests/FxRepoTest.php  [composer test]" && has "[map] references FxRepo::topThings() (static)  (bcc-core:tests/FxRepoTest.php:13)" \
   && has "run run-now (bcc-core root, test, 5): composer test -- --filter '"'"'FxConstTest|FxReflectionTest|FxRepoTest|FxStubbedTest|FxHookWiringTest'"'"'"'
check "tests: a support file under tests/ is credited to the test that loads it" \
  'has "[map] loads support file tests/Stubs/fx-stubs.php, which matched: references FxRepo::topThings() (static)  (bcc-core:tests/FxStubbedTest.php:8)"'
check "tests: an unrelated PHP test is not suggested" '! has "FxNoiseTest"'
check "tests: a cross-plugin listener of a hook the change fires" \
  'has "hook   fx_top_changed  <- do_action at bcc-core:src/FxRepo.php:10" \
   && has "[map] references FxSearchListener::onTop() (static call)  (bcc-search:tests/Unit/FxSearchListenerTest.php:13)"'
check "tests: a cross-plugin static call reaches the route its handler serves" \
  'has "route  GET /bcc/v1/fx-top  <- registered at bcc-trust:app/FxTopEndpoint.php:13"'
check "tests: an integration test gets the integration command and its setup note" \
  'has "tests/Integration/FxTopIntegrationTest.php  [composer test:integration]" \
   && has "composer test:integration -- --filter '"'"'FxTopIntegrationTest'"'"'" && has "needs the throwaway MySQL database"'
check "tests: a PHP source scan of the handler file is labelled as one" \
  'has "[mention-path] mentions \"FxTopEndpoint\" (file bcc-trust:app/FxTopEndpoint.php): source scan, a quoted path to the file  (bcc-trust:tests/Unit/FxTopEndpointWiringTest.php:12)"'
check "tests: route -> client -> importers, with the hop count, up to 3 hops" \
  'has "ts     src/lib/api/top-endpoints.ts (hop 0)  <- getTop calls GET /bcc/v1/fx-top" \
   && has "ts     src/hooks/useTop.ts (hop 1)" && has "ts     src/components/TopList.tsx (hop 2)" \
   && has "ts     src/components/Shell.tsx (hop 3)" && ! has "src/app/page.tsx (hop" \
   && has "[ts-hop-cap] bcc-frontend:src/components/Shell.tsx  | 1 importer(s) beyond hop 3 not followed"'
check "tests: a frontend test importing a reached module" \
  'has "[map] imports src/hooks/useTop.ts (hop 2: imports src/lib/api/top-endpoints.ts at src/hooks/useTop.ts:2)  (bcc-frontend:src/hooks/useTop.test.ts:1)"'
check "tests: vi.mock by the @/ alias and by a relative path" \
  'has "[mock] vi.mock(\"@/hooks/useTop\") of a reached module" && has "[mock] vi.mock(\"../hooks/useTop\") of a reached module"'
check "tests: a frontend source scan reading a reached component" \
  'has "[mention-path] mentions \"TopList\" (module bcc-frontend:src/components/TopList.tsx (hop 2)): source scan, a quoted path to the file  (bcc-frontend:src/app/source-scan.test.ts:4)"'
check "tests: an importer of the same module but not of the reached export is not a hop" \
  '! has "useUnrelated" && ! has "unrelated.test.ts"'
check "tests: cumulative vitest commands, run-now + worth-running and all" \
  'has "run run-now + worth-running (bcc-frontend root, vitest, 5): npm test -- src/hooks/useTop.test.ts src/components/top-list-alias-mock.test.tsx src/components/top-list-relative-mock.test.tsx src/app/listing-scan.test.ts src/app/source-scan.test.ts" \
   && has "run all (bcc-frontend root, vitest, 8): npm test -- src/hooks/useTop.test.ts src/components/top-list-alias-mock.test.tsx src/components/top-list-relative-mock.test.tsx src/app/listing-scan.test.ts src/app/source-scan.test.ts src/components/shell.test.tsx src/components/top-list.test.tsx src/app/shell-mock.test.tsx" \
   && ! has "run run-now (bcc-frontend"'
check "tests: a test importing a hop-3 module is an indirect candidate at hop 4" \
  'has "  indirect      src/components/shell.test.tsx" \
   && has "[map] imports src/components/Shell.tsx (hop 4: imports src/components/TopList.tsx at src/components/Shell.tsx:2)  (bcc-frontend:src/components/shell.test.tsx:1)"'
check "tests: a test importing a hop-2 module is indirect (hop 3)" \
  'has "  indirect      src/components/top-list.test.tsx" \
   && has "[map] imports src/components/TopList.tsx (hop 3: imports src/hooks/useTop.ts at src/components/TopList.tsx:2)  (bcc-frontend:src/components/top-list.test.tsx:1)"'
check "tests: a mock of a hop-2 module is indirect, a mock of a hop-1 module worth running" \
  'has "  indirect      src/app/shell-mock.test.tsx" && has "  worth-running src/components/top-list-alias-mock.test.tsx"'
check "tests: references to the change are run-now, a source scan of a reached handler worth running" \
  'has "  run-now       tests/FxRepoTest.php  [composer test]" && has "  worth-running tests/Unit/FxTopEndpointWiringTest.php  [composer test]" \
   && has "  run-now       tests/Integration/FxTopIntegrationTest.php" \
   && has "bcc-frontend (8 tests: 0 run-now, 5 worth-running, 3 indirect)" && has "bcc-core (6 tests: 5 run-now, 1 worth-running, 0 indirect)" \
   && ! has "run all (bcc-core root"'
check "tests: a caller one class away is worth running, and its own callers are listed as not followed" \
  'has "  worth-running tests/FxServiceTest.php  [composer test]" \
   && has "[php-caller-not-followed] Fx\\Core\\FxService::build()  | reached as a caller of the change; 1 site(s) call it in turn, not followed (first: bcc-core:src/FxServiceUser.php:10)" \
   && has "run run-now + worth-running (bcc-core root, test, 6): composer test -- --filter '"'"'FxConstTest|FxReflectionTest|FxRepoTest|FxStubbedTest|FxHookWiringTest|FxServiceTest'"'"'"'
check "tests: a use line is not a text mention, and a later code line wins over a docblock" \
  'has "[mention-text] mentions \"FxRepo\" (class Fx\\Core\\FxRepo): text mention  (bcc-core:tests/FxRepoTest.php:13)" \
   && has "  worth-running tests/Unit/FxTopEndpointWiringTest.php" \
   && has "[mention-path] mentions \"FxTopEndpoint\" (file bcc-trust:app/FxTopEndpoint.php): source scan, a quoted path to the file  (bcc-trust:tests/Unit/FxTopEndpointWiringTest.php:12)"'
check "tests: a support file whose only match is a comment passes nothing to its loaders" '! has "FxCommentStubTest"'
check "tests: naming a support file in prose is not loading it" '! has "FxStubsWordTest"'
check "tests: a listener of a hook the change fires is worth running" \
  'has "  worth-running tests/Unit/FxSearchListenerTest.php  [composer test]"'
check "tests: a test naming a changed hook in code is run-now" \
  'has "  run-now       tests/FxHookWiringTest.php  [composer test]" \
   && has "[mention-text] mentions \"fx_top_changed\" (hook fx_top_changed): names the hook in code  (bcc-core:tests/FxHookWiringTest.php:12)"'
check "tests: an integration command is not repeated in a wider scope it gains nothing in" \
  '[ "$(printf "%s" "$OUT" | grep -c "composer test:integration -- --filter")" -eq 1 ]'
check "tests: a type-only importer is not followed, and is counted" \
  '! has "top-types.test.ts" && ! has "TopTypeUser" && ! has "top-shape.test.ts" \
   && has "[ts-type-only] bcc-frontend:src/hooks/useTop.ts  | 3 importer(s) import only its types"'
check "tests: a named import of a type and a value together is a run-time import" \
  'has "[map] imports src/hooks/useTop.ts (hop 2: imports src/lib/api/top-endpoints.ts at src/hooks/useTop.ts:2)  (bcc-frontend:src/hooks/useTop.test.ts:1)"'
check "tests: a listener wired inside a method that uses the change does not reach that hook" '! has "fx_unrelated_hook"'
check "tests: names are searched only in their own stack" '! has "FxCrossStackTest" && ! has "fxrepo-name.test.ts"'
check "tests: a test naming the change only in a comment is shown apart, with no command" \
  'has "Named only in a comment (shown for completeness; not candidates, no command): 1" \
   && has "  bcc-core:tests/FxCommentOnlyTest.php  (bcc-core:tests/FxCommentOnlyTest.php:2: mentions" \
   && ! has "tests/FxCommentOnlyTest.php  [composer test]"'
check "tests: a lower-case file name is searched by its path, not its generic stem" \
  'has "[mention-path] mentions \"components/listing.tsx\" (module bcc-frontend:src/components/listing.tsx (hop 2)): source scan, a quoted path to the file  (bcc-frontend:src/app/listing-scan.test.ts:4)"'
check "tests: dynamic hooks and dynamic imports are listed as unresolved" \
  'has "[hook-dynamic] do_action('"'"'fx_'"'"' . \$n . '"'"'_dynamic'"'"')  | bcc-core:src/FxRepo.php:11" \
   && has "[ts-dynamic] import(<non-literal>)  | bcc-frontend:src/components/TopList.tsx:7"'
check "tests: a route with no copied fixture says so" 'has "no copied contract fixture names a reached route"'
check "tests: a reference outside a route's handler method does not reach that route" '! has "route  GET /bcc/v1/fx-panel"'
check "tests: a module past hop 2 is reached but its name is not searched as text" \
  'has "ts     src/components/TopFrame.tsx (hop 3)" && ! has "frame-scan.test.ts"'
check "tests: a hook reached approximately first and firmly later is firm" \
  'has "hook   fx_synced  <- do_action at bcc-trust:app/FxSyncLater.php:12" && ! has "[approximate]" && ! has "approximate instance call]"'

run "$T" tests "FxRepo::count"
check "tests: an instance call matched by method name is approximate, in tests and in source" \
  '[ "$RC" -eq 0 ] && has "[map-approximate] references ->count() (instance call; the file references FxRepo)  (bcc-core:tests/FxRepoTest.php:14)" \
   && has "[php-instance-call] ->count() (instance call; the file references FxRepo)  | bcc-trust:app/FxTopEndpoint.php:19" \
   && ! has "[hook-dynamic]"'
check "tests: what an approximate call reaches is marked, and every test it yields is indirect" \
  'has "route  GET /bcc/v1/fx-top  <- registered at bcc-trust:app/FxTopEndpoint.php:13 [approximate]" \
   && has "hook   fx_synced  <- do_action at bcc-search:app/FxSearchSync.php:12 [approximate]" \
   && has "bcc-frontend (8 tests: 0 run-now, 0 worth-running, 8 indirect)" && has "bcc-trust (2 tests: 0 run-now, 0 worth-running, 2 indirect)" \
   && has "[mock] vi.mock(\"@/hooks/useTop\") of a reached module (hop 1: imports src/lib/api/top-endpoints.ts at src/hooks/useTop.ts:2) [reached through an approximate instance call]" \
   && ! has "  worth-running "'
check "tests: a test calling the changed instance method by name is run-now" \
  'has "bcc-core (1 test: 1 run-now, 0 worth-running, 0 indirect)" && has "  run-now       tests/FxRepoTest.php"'

# Changed lines narrow a file to the declarations they fall in.
printf '%s\n' '--- a/src/FxRepo.php' '+++ b/src/FxRepo.php' '@@ -15,4 +15,4 @@ final class FxRepo' \
  '     public function count(): int' '     {' '-        return 1;' '+        return 0;' '     }' > "$T/count.diff"
run "$T" tests --diff bcc-core:count.diff
check "tests: --diff reads a changed line and a deletion (at the code lines around it) and narrows to their method" \
  '[ "$RC" -eq 0 ] && has "Candidate tests for: bcc-core:src/FxRepo.php:15,17" \
   && has "note: bcc-core:src/FxRepo.php: narrowed by its changed lines to FxRepo::count(), and the methods of its class that call them: summary()" \
   && ! has "hook   fx_top_changed" && ! has "  run-now       tests/FxStubbedTest.php" && has "  run-now       tests/FxRepoTest.php"'

# A deleted statement followed by a blank line still counts, in its method.
printf '%s\n' '--- a/src/FxRepo.php' '+++ b/src/FxRepo.php' '@@ -32,7 +32,6 @@ final class FxRepo' \
  '     public function total(): int' '     {' '         $n = 0;' '-        $n += $this->extra();' ' ' '         return $n;' '     }' > "$T/total.diff"
run "$T" tests --diff bcc-core:total.diff
check "tests: a deletion before a blank line is attributed to its method, not dropped" \
  '[ "$RC" -eq 0 ] && has "Candidate tests for: bcc-core:src/FxRepo.php:34,36" \
   && has "narrowed by its changed lines to FxRepo::total()" && has "  run-now       tests/FxRepoTest.php"'

# A deleted method or export is still reached: the test calling it will fail.
printf '%s\n' '--- a/src/FxSorter.php' '+++ b/src/FxSorter.php' '@@ -12,8 +12,3 @@ final class FxSorter' \
  '     }' ' ' '-    public static function legacy(): int' '-    {' '-        return 3;' '-    }' '-' \
  '     private static function compareRows(int $a, int $b): int' > "$T/legacy.diff"
run "$T" tests --diff bcc-core:legacy.diff
check "tests: a deleted method is reached, so the test that calls it is run-now" \
  '[ "$RC" -eq 0 ] && has "Candidate tests for: bcc-core:src/FxSorter.php:-~legacy@14" && ! has "  run-now       tests/FxSorterTest.php" \
   && has "deleted declaration(s), still reached so their callers'"'"' tests run: FxSorter::legacy()" \
   && has "  run-now       tests/FxLegacyTest.php"'
printf '%s\n' '--- a/src/lib/api/top-endpoints.ts' '+++ b/src/lib/api/top-endpoints.ts' '@@ -7,7 +7,3 @@' \
  ' export function getUnrelated(): Promise<unknown> {' '   return bccFetchAsClient("fx-unrelated");' ' }' '-' \
  '-export function getLegacy(): Promise<unknown> {' '-  return bccFetchAsClient("fx-legacy");' '-}' > "$T/legacy-ts.diff"
run "$T" tests --diff bcc-frontend:legacy-ts.diff
check "tests: a deleted export is reached, so its only importer is run-now" \
  '[ "$RC" -eq 0 ] && has "Candidate tests for: bcc-frontend:src/lib/api/top-endpoints.ts:-~getLegacy@10" && ! has "useUnrelated.test.ts" \
   && has "  run-now       src/lib/api/legacy.test.ts"'
printf '%s\n' '--- a/src/FxSorter.php' '+++ b/src/FxSorter.php' '@@ -14,4 +14,4 @@ final class FxSorter' \
  '-    private static function compareRows(int $a, int $b): int' '+    private static function compareRows(int $a, int $b, bool $desc = false): int' \
  '     {' '         return $a <=> $b;' '     }' > "$T/edited-sig.diff"
run "$T" tests --diff bcc-core:edited-sig.diff
check "tests: an edited signature is not a deleted declaration" \
  '[ "$RC" -eq 0 ] && has "Candidate tests for: bcc-core:src/FxSorter.php:14" && ! has "~compareRows" && ! has "deleted declaration"'

printf '%s\n' '--- a/src/hooks/useTop.ts' '+++ b/src/hooks/useTop.ts' '@@ -5,7 +5,5 @@' '   return getTop();' ' }' ' ' \
  '-export type TopRow = { id: number };' '-' ' export interface TopShape { id: number }' > "$T/type-gone.diff"
run "$T" tests --diff bcc-frontend:type-gone.diff
check "tests: a deleted type export is named, and reaches no test (no test runs types)" \
  '[ "$RC" -eq 0 ] && has "Candidate tests for: bcc-frontend:src/hooks/useTop.ts:-~!TopRow@8" \
   && has "only type-only export(s) TopRow deleted" && ! has "TopShape" && ! has "  run-now "'

# A deleted file: its classes (PHP) or its path (TS) are still reached.
printf '%s\n' 'diff --git a/src/FxGone.php b/src/FxGone.php' 'deleted file mode 100644' '--- a/src/FxGone.php' '+++ /dev/null' \
  '@@ -1,11 +0,0 @@' '-<?php' '-' '-namespace Fx\Core;' '-' '-final class FxGone' '-{' \
  '-    public static function make(): int' '-    {' '-        return 1;' '-    }' '-}' > "$T/gone.diff"
run "$T" tests --diff bcc-core:gone.diff
check "tests: a deleted PHP file reaches its classes, so the test using them is run-now" \
  '[ "$RC" -eq 0 ] && has "Candidate tests for: bcc-core:src/FxGone.php~*@0,Fx\\Core\\FxGone@0" \
   && has "deleted; still reached so the tests that use them run: FxGone" && has "  run-now       tests/FxGoneTest.php" \
   && ! has "target-not-found"'
printf '%s\n' 'diff --git a/src/lib/api/gone-endpoints.ts b/src/lib/api/gone-endpoints.ts' 'deleted file mode 100644' \
  '--- a/src/lib/api/gone-endpoints.ts' '+++ /dev/null' '@@ -1,3 +0,0 @@' '-export function getGone(): number {' '-  return 1;' '-}' > "$T/gone-ts.diff"
run "$T" tests --diff bcc-frontend:gone-ts.diff
check "tests: a deleted TS module reaches its importers and mocks by path" \
  '[ "$RC" -eq 0 ] && has "  run-now       src/lib/api/gone.test.ts" && has "  run-now       src/hooks/gone-mock.test.ts" \
   && has "[map] imports src/lib/api/gone-endpoints.ts (hop 1; deleted module)  (bcc-frontend:src/lib/api/gone.test.ts:1)" \
   && ! has "target-not-found"'

# Import lines that only moved are not a change.
printf '%s\n' '--- a/app/FxTopEndpoint.php' '+++ b/app/FxTopEndpoint.php' '@@ -6,3 +6,3 @@' \
  '-use Fx\Core\FxRepo;' ' ' '+use Fx\Core\FxRepo;' > "$T/moved.diff"
run "$T" tests --diff bcc-trust:moved.diff
check "tests: a moved import line is not a change" \
  '[ "$RC" -eq 0 ] && has "Candidate tests for: bcc-trust:app/FxTopEndpoint.php:-" && has "no changed line is code"'

run "$T" tests bcc-trust:app/FxTopEndpoint.php:7
check "tests: a changed import reaches the methods that use the imported class" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to FxTopEndpoint::top(), and the methods of its class that call them: register()" \
   && has "route  GET /bcc/v1/fx-top  <- registered at bcc-trust:app/FxTopEndpoint.php:13 [changed]"'

run "$T" tests bcc-trust:app/FxTopEndpoint.php
check "tests: a source scan of a changed file is run-now" \
  '[ "$RC" -eq 0 ] && has "  run-now       tests/Unit/FxTopEndpointWiringTest.php"'

run "$T" tests bcc-frontend:src/hooks/useTop.ts:2
check "tests: a changed TS import reaches the exports that use the imported name" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to export(s) useTop" && has "  run-now       src/hooks/useTop.test.ts"'

run "$T" tests bcc-core:src/FxCounting.php:10
check "tests: a changed trait method reaches tests calling it through a class that uses the trait" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to FxCounting::tally()" \
   && has "[map] references FxRepo::tally() (static call; trait FxCounting)  (bcc-core:tests/FxRepoTest.php:16)" \
   && has "  run-now       tests/FxRepoTest.php"'

run "$T" tests bcc-core:src/FxRepo.php:39
check "tests: a changed trait use line reaches its class" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to FxRepo (class-level)" && has "  run-now       tests/FxConstTest.php"'

run "$T" tests bcc-core:src/FxSorter.php:16
check "tests: an in-class call through a callable [self::class, m] is followed" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to FxSorter::compareRows(), and the methods of its class that call them: sorted()" \
   && has "  run-now       tests/FxSorterTest.php"'
check "tests: the --filter names the test class, not a stub class declared before it" \
  'has "run run-now (bcc-core root, test, 2): composer test -- --filter '"'"'FxSorterTest|FxStubFirstTest'"'"'" && ! has "Permissions"'

run_strict "$T" tests bcc-core:src/FxAnon.php:20
check "tests: a method after an anonymous class stays a method of its class" \
  '[ "$RC" -eq 0 ] && [ -z "$ERR" ] && has "narrowed by its changed lines to FxAnon::second()" && has "  run-now       tests/FxAnonTest.php"'
check "tests: a suite bootstrap that matches is a note, not a reason to name every test that says bootstrap" \
  'has "[suite-bootstrap] bcc-core:tests/bootstrap.php  | the bootstrap of the test suite matched" && ! has "FxBootWordTest"'
check "tests: a calling function is a worth-running caller; its callers and top-level callers are listed" \
  'has "  worth-running tests/FxFunctionsTest.php" \
   && has "[php-caller-not-followed] fx_top_count()  | reached as a caller of the change; 1 site(s) call it in turn, not followed (first: bcc-core:src/fx-functions.php:13)" \
   && has "[php-caller-not-followed] top-level code at bcc-core:src/fx-functions.php:16"'
check "tests: a stub's stand-ins for a real class or a global class credit no test" \
  '! has "loads support file tests/Stubs/fx-standin-stubs.php" && ! has "FxRequestTest" && ! has "FxDoubleTest" \
   && has "[support-file-unloaded] bcc-core:tests/Stubs/fx-standin-stubs.php" && has "[support-file-unloaded] bcc-core:tests/Stubs/fx-global-stubs.php"'
check "tests: a support class a test uses by name (autoloaded) is credited to that test" \
  'has "[map] loads support file tests/Support/FxFakeClock.php, which matched: references FxAnon::second() (static call)  (bcc-core:tests/FxClockTest.php:6)"'

run "$T" tests bcc-search:app/FxSearchListener.php:13
check "tests: a changed listener reaches the hooks it is the callback of" \
  '[ "$RC" -eq 0 ] && has "hook   fx_search_ready  <- add_action at bcc-search:app/FxSearchListener.php:18 [changed]"'
check "tests: a support file passes its strongest match to its loader, not its first" \
  'has "  run-now       tests/Unit/FxHookStubTest.php" \
   && has "loads support file tests/Stubs/fx-hook-stub.php, which matched: mentions \"fx_top_changed\""'

run "$T" tests bcc-core:src/FxRepo.php:22
check "tests: a changed private helper reaches the methods of its class that call it" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to FxRepo::clampLimit(), and the methods of its class that call them: topThings()" \
   && has "hook   fx_top_changed  <- do_action at bcc-core:src/FxRepo.php:10 [changed]" \
   && has "  run-now       tests/FxRepoTest.php" && ! has "->count()"'
check "tests: a test naming a changed method in code (a reflection string) is run-now" \
  'has "  run-now       tests/FxReflectionTest.php" \
   && has "[mention-text] mentions \"clampLimit\" (method Fx\\Core\\FxRepo::clampLimit): names the method in code  (bcc-core:tests/FxReflectionTest.php:12)"'

run "$T" tests bcc-core:src/FxRepo.php:30
check "tests: a changed constant reaches its readers in the class and tests that reference it, not the whole class" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to FxRepo::TOP_MAX (constant), and the methods of its class that call them: clampLimit(), topThings()" \
   && has "1 constant(s)" && has "[map] references FxRepo::TOP_MAX (constant)  (bcc-core:tests/FxConstTest.php:12)" \
   && has "  run-now       tests/FxConstTest.php" && has "0 PHP class(es)" \
   && ! has "[map] references FxRepo (import)  (bcc-core:tests/FxRepoTest.php:6)"'

run "$T" tests bcc-core:src/FxRepo.php:6
check "tests: a changed class-level line reaches the whole class" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to FxRepo (class-level)" && has "  run-now       tests/FxRepoTest.php" \
   && ! has "hook   fx_top_changed"'

run "$T" tests bcc-trust:app/FxTopEndpoint.php:13
check "tests: a changed registration line reaches its route, and the route's fixture-free client chain" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to FxTopEndpoint::register()" \
   && has "route  GET /bcc/v1/fx-top  <- registered at bcc-trust:app/FxTopEndpoint.php:13 [changed]" \
   && has "  worth-running src/hooks/useTop.test.ts"'

run "$T" tests bcc-core:src/FxRepo.php:2
check "tests: changed lines that are only comments reach nothing but the file name" \
  '[ "$RC" -eq 0 ] && has "no changed line is code" && has "0 method(s)" && ! has "  run-now       tests/FxRepoTest.php"'

run "$T" tests bcc-frontend:src/lib/api/top-endpoints.ts:8
check "tests: a changed line in one export narrows the module to that export" \
  '[ "$RC" -eq 0 ] && has "narrowed by its changed lines to export(s) getUnrelated" \
   && has "  worth-running src/hooks/useUnrelated.test.ts" && ! has "useTop.test.ts" && ! has "route  GET /bcc/v1/fx-top"'

run "$T" tests bcc-frontend:src/hooks/useTop.ts:10
check "tests: a change to a type-only export reaches no test" \
  '[ "$RC" -eq 0 ] && has "only type-only export(s) TopShape changed" && has "0 TS module(s)" \
   && ! has "  run-now " && ! has "  worth-running "'

run "$T" tests bcc-frontend:src/hooks/useTop.ts:5
check "tests: a test importing the changed module is run-now" \
  '[ "$RC" -eq 0 ] && has "  run-now       src/hooks/useTop.test.ts" && has "  run-now       src/components/top-list-alias-mock.test.tsx" \
   && has "  worth-running src/app/source-scan.test.ts"'

run "$T" tests "FxRepo::count" "FxRepo::topThings"
check "tests: a hook an approximate call reaches first and a firm one later is firm" \
  '[ "$RC" -eq 0 ] && has "hook   fx_synced  <- do_action at bcc-trust:app/FxSyncLater.php:12" \
   && ! has "hook   fx_synced  <- do_action at bcc-search:app/FxSearchSync.php:12"'
check "tests: a support file passes its strongest match by tier (run-now) over a stronger source (map, worth-running)" \
  'has "  run-now       tests/Unit/FxMixedStubTest.php" && ! has "FxUsedToRequireTest" \
   && has "[mention-text] loads support file tests/Stubs/fx-mixed-stubs.php, which matched: mentions \"topThings\""'

run "$T" tests bcc-core:src/Ranking.php
check "tests: a class named by a plain word is not searched as text, and says so" \
  '[ "$RC" -eq 0 ] && has "[mention-not-searched] Ranking" && ! has "FxRankingWordTest"'

run "$T" tests "GET /bcc/v1/fx-panel"
check "tests: every copy of a contract fixture, with the tests that load each" \
  '[ "$RC" -eq 0 ] && has "  bcc-trust:tests/Fixtures/fx-panel.contract.json  (contract: GET /bcc/v1/fx-panel)" \
   && has "    loaded by bcc-trust:tests/Unit/FxPanelContractTest.php:12" \
   && has "  bcc-frontend:src/lib/api/__contracts__/fx-panel.contract.json  (contract: GET /bcc/v1/fx-panel)" \
   && has "    loaded by bcc-frontend:src/lib/api/panel-contract.test.ts:1" \
   && has "[fixture] loads the copied contract fixture bcc-trust:tests/Fixtures/fx-panel.contract.json"'
check "tests: a fixture whose contract matches no route is unresolved" \
  'has "[fixture-no-route] bcc-trust:tests/Fixtures/fx-orphan.contract.json  | its contract \"GET /bcc/v1/fx-gone\" matches no registered route"'

run "$T" tests bcc-frontend:src/lib/api/panel-endpoints.ts
check "tests: a frontend client file reaches its routes' fixtures, not the backend handler" \
  '[ "$RC" -eq 0 ] && has "route  GET /bcc/v1/fx-panel  <- called by getPanel" && has "loaded by bcc-trust:tests/Unit/FxPanelContractTest.php:12" \
   && has "0 method(s)"'

run "$T" tests fx_top_changed
check "tests: a hook target reaches its listeners in other plugins" \
  '[ "$RC" -eq 0 ] && has "tests/Unit/FxSearchListenerTest.php"'

run "$T" tests bcc-core:tests/FxRepoTest.php
check "tests: a changed test file is a candidate itself" '[ "$RC" -eq 0 ] && has "[map] is a changed test file itself"'

printf '# one target per line\nbcc-core:src/FxRepo.php\n\nGET /bcc/v1/fx-panel\n' > "$T/targets.txt"
run "$T" tests --files-from targets.txt
check "tests: --files-from reads one target per line, skipping comments and blanks" \
  '[ "$RC" -eq 0 ] && has "Candidate tests for: bcc-core:src/FxRepo.php, GET /bcc/v1/fx-panel" && has "FxPanelContractTest" && has "FxRepoTest"'

run "$T" tests bcc-core:src/Nope.php
check "tests: a target that resolves to nothing exits 1 and says so" '[ "$RC" -eq 1 ] && has "[target-not-found] bcc-core:src/Nope.php"'

run_strict "$T" tests bcc-core:src/FxRepo.php --json
check "tests: --json is valid, raises no notice, and carries the note" \
  '[ "$RC" -eq 0 ] && [ -z "$ERR" ] && json_ok && printf "%s" "$OUT" | php -r "\$d = json_decode(stream_get_contents(STDIN), true);
     exit(\$d[\"note\"] !== \"\" && count(\$d[\"groups\"]) === 4 ? 0 : 1);"'

run "$T" tests
check "tests: no target is a usage error" '[ "$RC" -eq 2 ] && has "tests needs at least one target"'

echo "impact map: fails closed"

R="$(new_root missing-plugin)"
rm -rf "$R/$PLUGINS/bcc-search"
run "$R" summary
check "a missing plugin tree exits 2" '[ "$RC" -eq 2 ] && has "missing plugin tree"'

R="$(new_root empty-plugin)"
rm -rf "$R/$PLUGINS/bcc-core"/*
run "$R" summary
check "an existing but empty plugin tree exits 2 and is named" \
  '[ "$RC" -eq 2 ] && has "plugin tree(s) with no PHP files" && has "plugins/bcc-core"'
run "$R" hooks
check "... for the hook commands too" '[ "$RC" -eq 2 ] && has "plugin tree(s) with no PHP files"'

R="$(new_root missing-frontend)"
rm -rf "$R/bcc-frontend"
run "$R" summary
check "a missing frontend exits 2" '[ "$RC" -eq 2 ] && has "missing frontend API client dir"'
run "$R" hooks
check "hooks need only the plugin trees" '[ "$RC" -eq 0 ] && has "fx_core_event"'

R="$(new_root missing-contract)"
rm -f "$R/docs/api-contract-v1.md"
run "$R" route "GET /bcc/v1/fx/:slug"
check "a missing contract exits 2" '[ "$RC" -eq 2 ] && has "missing contract"'

R="$(new_root empty-contract)"
printf 'no endpoint headings\n' > "$R/docs/api-contract-v1.md"
run "$R" summary
check "a contract with no endpoint headings exits 2" '[ "$RC" -eq 2 ] && has "parsed 0"'

R="$(new_root no-clients)"
rm -f "$R"/bcc-frontend/src/lib/api/*.ts
run "$R" summary
check "a frontend with no client functions exits 2" '[ "$RC" -eq 2 ] && has "found no client functions"'

R="$(new_root no-routes)"
printf '<?php\n' > "$R/$ROUTES"
printf '<?php\n' > "$R/$PLUGINS/bcc-trust/more-routes.php"
printf '<?php\n' > "$R/$PLUGINS/bcc-search/search.php"
run "$R" summary
check "plugin trees with no routes exit 2" '[ "$RC" -eq 2 ] && has "parsed 0 register_rest_route() endpoints"'

R="$(new_root usage)"
run "$R" frobnicate
check "an unknown command exits 2" '[ "$RC" -eq 2 ] && has "unknown command"'
run "$R" unresolved --kind nope
check "an unknown kind exits 2" '[ "$RC" -eq 2 ] && has "unknown kind"'

echo
echo "passed=$PASSED failed=$FAILED"
[ "$FAILED" -eq 0 ]
