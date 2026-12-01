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

echo "impact map: base fixture"
R="$(new_root base)"

run "$R" summary
check "summary counts every client function, route and hook" \
  '[ "$RC" -eq 0 ] && has "Frontend client functions: 9 (in 3 modules)" \
   && has "mapped exactly (every call resolves to one route): 7" \
   && has "REST endpoints registered (METHOD + path): 8 from 8 register_rest_route() sites" \
   && has "cross-plugin: 1   dynamic sites: 1"'

run "$R" summary --json
check "summary --json is valid JSON with the same counts" \
  '[ "$RC" -eq 0 ] && printf "%s" "$OUT" | php -r "\$d = json_decode(stream_get_contents(STDIN), true);
     exit(is_array(\$d) && \$d[\"client_functions\"][\"mapped\"] === 7 && \$d[\"endpoints\"][\"total\"] === 8 ? 0 : 1);"'

run "$R" client getThingSearch
check "a literal segment beats a parameter: things/search, not things/{id}" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/things/search  ->  GET /bcc/v1/things/search" \
   && has "outranked (also fit, less specific here): GET /bcc/v1/things/:id"'

run "$R" route "GET /bcc/v1/things/:id"
check "the parameter route does not list the literal caller" \
  '[ "$RC" -eq 0 ] && has "getThing  " && ! has "getThingSearch"'

run "$R" client getThing
check "a placeholder prefers the parameter route over the literal one" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/things/{id}  ->  GET /bcc/v1/things/:id" \
   && has "outranked (also fit, less specific here): GET /bcc/v1/things/search"'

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
  '[ "$RC" -eq 0 ] && has "8 from 8 register_rest_route() sites" && has "2 fired (2 sites)"'

run "$R" unresolved
check "informational kinds list the uncalled, undocumented route" \
  '[ "$RC" -eq 0 ] && has "route-no-client (1)" && has "route-undocumented (1)" \
   && has "search.php:12  GET /bcc/v1/fx-search" && ! has "contract-unregistered"'

echo "impact map: changed routes"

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
check "(d) a second parameter route of the same shape makes the call ambiguous" \
  '[ "$RC" -eq 0 ] && has "getWidget: GET /bcc/v1/widgets/{id}  | routes: GET /bcc/v1/widgets/:code, GET /bcc/v1/widgets/:id"'
run "$R" route "GET /bcc/v1/widgets/:id"
check "(d) ... the route shows it as a possible, not a definite, caller" \
  '[ "$RC" -eq 0 ] && has "frontend callers: 0" && has "ambiguous frontend calls that may hit it: 1"'
run "$R" client getPopularWidgets
check "(d) ... and a literal still beats the new parameter route" \
  '[ "$RC" -eq 0 ] && has "GET /bcc/v1/widgets/popular  ->  GET /bcc/v1/widgets/popular"'

echo "impact map: fails closed"

R="$(new_root missing-plugin)"
rm -rf "$R/$PLUGINS/bcc-search"
run "$R" summary
check "a missing plugin tree exits 2" '[ "$RC" -eq 2 ] && has "missing plugin tree"'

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
