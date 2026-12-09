#!/usr/bin/env bash
#
# Regression harness for the fail-closed behaviour of four umbrella guards:
#   scripts/contract-parity-guard.php
#   scripts/dead-file-scan.php
#   scripts/subsystem-count-guard.php
#   scripts/cadence-pressure-guard.sh   (added 2026-12-08)
#
# ── WHY THIS EXISTS ──────────────────────────────────────────────────────
# Each guard used to PASS over nothing:
#   - contract-parity counted a code route as documented if ANY method on
#     its path was, read only the first verb of a multi-verb contract
#     header, let an unreadable method set fall back to a wildcard that
#     matched every documented verb, ignored unresolved register_rest_route()
#     sites, and never checked that it parsed anything at all;
#   - dead-file-scan silently skipped a missing source root;
#   - subsystem-count passed when its doc-claim regex matched no line, and
#     (F-601) checked only what the docs claimed, so a mapped subsystem
#     with no doc line passed silently.
#   - cadence-pressure resolved its scope paths from the umbrella root only,
#     so a run from or against a frontend/plugin worktree matched none of
#     them and scanned this repo's policy doc alone — and reported PASS.
# A bare umbrella checkout (no plugin trees) turned all four green.
#
# ── HOW THE CASES AVOID READING GREEN BY ACCIDENT ────────────────────────
# Each case runs a COPY of the guard inside a throwaway fixture root, with
# no DB and no sibling repos. The guards resolve their repo root from their
# own location, so they never see the real tree.
#
# contract-parity runs with BCC_CONTRACT_PARITY_EMPTY_ALLOWLIST=1. Otherwise
# every real EXEMPT_INTERNAL entry is "stale" in a fixture, every run exits
# 1, and a negative case's `rc != 0` would hold no matter what. With the
# allowlist emptied:
#   - positive cases assert rc == 0 AND the exact in-scope route count, so
#     they stay red if a route isn't extracted or a constant isn't mapped;
#   - negative cases assert the specific finding line.

set -uo pipefail

HARNESS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPTS="$(cd "$HARNESS_DIR/.." && pwd)"

command -v php >/dev/null 2>&1 || { echo "harness: php not available" >&2; exit 2; }
for g in contract-parity-guard dead-file-scan subsystem-count-guard lib/rest-routes; do
  [ -f "$SCRIPTS/$g.php" ] || { echo "harness: cannot find $SCRIPTS/$g.php" >&2; exit 2; }
done
# The fourth guard is bash, not PHP, so it needs its own precondition.
[ -f "$SCRIPTS/cadence-pressure-guard.sh" ]   || { echo "harness: cannot find $SCRIPTS/cadence-pressure-guard.sh" >&2; exit 2; }

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

PASSED=0
FAILED=0
ok()   { PASSED=$((PASSED + 1)); printf '  ok   %s\n' "$1"; }
bad()  { FAILED=$((FAILED + 1)); printf '  FAIL %s\n' "$1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }
check() { if eval "$2"; then ok "$1"; else bad "$1 (rc=$RC)" "$OUT"; fi; }

PLUGINS_REL="app/public/wp-content/plugins"

# new_root <name>: fixture root with all three guard copies and the three
# plugin dirs (empty). Prints the root path.
new_root() {
  local root="$TMP/$1"
  mkdir -p "$root/scripts/lib" "$root/docs"
  cp "$SCRIPTS/contract-parity-guard.php" "$SCRIPTS/dead-file-scan.php" \
     "$SCRIPTS/subsystem-count-guard.php" "$root/scripts/"
  # contract-parity-guard.php requires its parsers from scripts/lib/.
  cp "$SCRIPTS/lib/rest-routes.php" "$root/scripts/lib/"
  for p in bcc-core bcc-search bcc-trust; do mkdir -p "$root/$PLUGINS_REL/$p"; done
  printf '%s' "$root"
}

# run <root> <guard> → sets OUT and RC
run() {
  OUT="$(cd "$1" && BCC_CONTRACT_PARITY_EMPTY_ALLOWLIST=1 php "scripts/$2.php" 2>&1)"
  RC=$?
}

has()  { printf '%s\n' "$OUT" | grep -qF -- "$1"; }

# ── contract-parity fixtures ─────────────────────────────────────────────
# contract_root <name> <contract-body> <php-body>
# Always adds a documented, registered `GET /bcc/v1/anchor`, so in-scope
# counts below are 1 + the case's own routes.
contract_root() {
  local root; root="$(new_root "$1")"
  printf '%s\n' "$ANCHOR_DOC" "$2" > "$root/docs/api-contract-v1.md"
  printf '<?php\n%s\n' "$3" > "$root/$PLUGINS_REL/bcc-trust/routes.php"
  cat > "$root/$PLUGINS_REL/bcc-core/anchor.php" <<'PHP'
<?php
register_rest_route('bcc/v1', '/anchor', ['methods' => 'GET']);
PHP
  printf '%s' "$root"
}
ANCHOR_DOC='#### `GET /bcc/v1/anchor`'

echo "contract-parity-guard"

R="$(contract_root control '' '')"
run "$R" contract-parity-guard
check "control: a fully documented fixture exits 0" \
  '[ "$RC" -eq 0 ] && has "in-scope: 1)"'

R="$(contract_root editable '#### `PATCH /bcc/v1/prefs`' \
"register_rest_route('bcc/v1', '/prefs', ['methods' => WP_REST_Server::EDITABLE, 'callback' => 'h']);")"
run "$R" contract-parity-guard
check "EDITABLE triple is documented by PATCH (exit 0, 3 verbs extracted)" \
  '[ "$RC" -eq 0 ] && has "in-scope: 4)"'

R="$(contract_root editable-fq '#### `POST /bcc/v1/prefs`' \
"register_rest_route('bcc/v1', '/prefs', ['methods' => \\WP_REST_Server::EDITABLE, 'callback' => 'h']);")"
run "$R" contract-parity-guard
check "\\WP_REST_Server::EDITABLE (leading backslash) is documented by POST" \
  '[ "$RC" -eq 0 ] && has "in-scope: 4)"'

R="$(contract_root editable-undoc '' \
"register_rest_route('bcc/v1', '/prefs', ['methods' => WP_REST_Server::EDITABLE, 'callback' => 'h']);")"
run "$R" contract-parity-guard
check "undocumented EDITABLE lists all three verbs (pins the mapping)" \
  'has "  - POST /bcc/v1/prefs" && has "  - PUT /bcc/v1/prefs" && has "  - PATCH /bcc/v1/prefs"'

R="$(contract_root literal-triple '#### `POST /bcc/v1/prefs`' \
"register_rest_route('bcc/v1', '/prefs', ['methods' => 'POST, PUT, PATCH', 'callback' => 'h']);")"
run "$R" contract-parity-guard
check "literal 'POST, PUT, PATCH' triple is documented by POST" \
  '[ "$RC" -eq 0 ] && has "in-scope: 4)"'

R="$(contract_root post-only '#### `PATCH /bcc/v1/prefs`' \
"register_rest_route('bcc/v1', '/prefs', ['methods' => 'POST', 'callback' => 'h']);")"
run "$R" contract-parity-guard
check "POST-only route is NOT documented by PATCH" \
  '[ "$RC" -ne 0 ] && has "  - POST /bcc/v1/prefs"'

R="$(contract_root split-configs '#### `PATCH /bcc/v1/prefs`' \
"register_rest_route('bcc/v1', '/prefs', [
  ['methods' => 'POST',  'callback' => 'a'],
  ['methods' => 'PUT',   'callback' => 'b'],
  ['methods' => 'PATCH', 'callback' => 'c'],
]);")"
run "$R" contract-parity-guard
check "three separate configs are NOT grouped (distinct handlers)" \
  '[ "$RC" -ne 0 ] && has "  - POST /bcc/v1/prefs" && has "  - PUT /bcc/v1/prefs" && ! has "  - PATCH /bcc/v1/prefs"'

R="$(contract_root triple-plus-post '#### `PATCH /bcc/v1/prefs`' \
"register_rest_route('bcc/v1', '/prefs', ['methods' => WP_REST_Server::EDITABLE, 'callback' => 'a']);
register_rest_route('bcc/v1', '/prefs', ['methods' => 'POST', 'callback' => 'b']);")"
run "$R" contract-parity-guard
check "a separate POST config beside a triple is NOT covered (per-config)" \
  '[ "$RC" -ne 0 ] && has "  - POST /bcc/v1/prefs" && ! has "  - PUT /bcc/v1/prefs"'

R="$(contract_root delete-sibling '#### `POST /bcc/v1/feed/{id}/stoke`' \
"register_rest_route('bcc/v1', '/feed/(?P<id>\\d+)/stoke', [
  ['methods' => 'POST',   'callback' => 'a'],
  ['methods' => 'DELETE', 'callback' => 'b'],
]);")"
run "$R" contract-parity-guard
check "DELETE sibling of a documented POST still FAILS" \
  '[ "$RC" -ne 0 ] && has "  - DELETE /bcc/v1/feed/:id/stoke" && ! has "  - POST /bcc/v1/feed/:id/stoke"'

R="$(contract_root const-delete '#### `GET /bcc/v1/thing`' \
"final class ThingEndpoint {
  private const METHOD = 'DELETE';
  public static function register(): void {
    register_rest_route('bcc/v1', '/thing', ['methods' => 'GET', 'callback' => 'a']);
    register_rest_route('bcc/v1', '/thing', ['methods' => self::METHOD, 'callback' => 'b']);
  }
}")"
run "$R" contract-parity-guard
check "self::CONST method resolves: DELETE with only GET documented FAILS" \
  '[ "$RC" -ne 0 ] && has "  - DELETE /bcc/v1/thing" && has "in-scope: 3)" && ! has "UNRESOLVED"'

R="$(contract_root var-method '#### `GET /bcc/v1/thing`' \
"register_rest_route('bcc/v1', '/thing', ['methods' => \$m, 'callback' => 'a']);")"
run "$R" contract-parity-guard
check "a variable method set is UNRESOLVED, not a wildcard" \
  '[ "$RC" -ne 0 ] && has "FAIL: UNRESOLVED" && has "methods=UNRESOLVED"'

R="$(contract_root var-config '#### `GET /bcc/v1/thing`' \
"register_rest_route('bcc/v1', '/thing', \$config);")"
run "$R" contract-parity-guard
check "a variable config (no 'methods' key) is UNRESOLVED, not a wildcard" \
  '[ "$RC" -ne 0 ] && has "methods=UNRESOLVED"'

R="$(contract_root multi-verb-header '#### `POST /bcc/v1/feed/:id/stoke` · `DELETE /bcc/v1/feed/:id/stoke`' \
"register_rest_route('bcc/v1', '/feed/(?P<id>\\d+)/stoke', ['methods' => 'POST', 'callback' => 'a']);
register_rest_route('bcc/v1', '/feed/(?P<id>\\d+)/stoke', ['methods' => 'DELETE', 'callback' => 'b']);")"
run "$R" contract-parity-guard
check "second \`METHOD /path\` on a header is parsed" \
  '[ "$RC" -eq 0 ] && has "Contract endpoints parsed: 3"'

R="$(contract_root bare-method-header '#### `GET /bcc/v1/me/prefs` and `PATCH` (v2)' \
"register_rest_route('bcc/v1', '/me/prefs', ['methods' => 'GET', 'callback' => 'a']);
register_rest_route('bcc/v1', '/me/prefs', ['methods' => 'PATCH', 'callback' => 'b']);")"
run "$R" contract-parity-guard
check "bare \`PATCH\` on a header inherits the preceding path" \
  '[ "$RC" -eq 0 ] && has "Contract endpoints parsed: 3"'

R="$(contract_root unresolved-path '' \
"register_rest_route('bcc/v1', \$this->path(), ['methods' => 'GET']);")"
run "$R" contract-parity-guard
check "unresolved register_rest_route() path FAILS" \
  '[ "$RC" -ne 0 ] && has "FAIL: UNRESOLVED"'

R="$(contract_root zero-contract '' '')"
printf 'no endpoint headers here\n' > "$R/docs/api-contract-v1.md"
run "$R" contract-parity-guard
check "zero parsed contract endpoints FAILS" \
  '[ "$RC" -ne 0 ] && has "FAIL: parsed 0 contract endpoints"'

R="$(new_root zero-in-scope)"
printf '%s\n' "$ANCHOR_DOC" > "$R/docs/api-contract-v1.md"
cat > "$R/$PLUGINS_REL/bcc-core/other.php" <<'PHP'
<?php
register_rest_route('other/v1', '/anchor', ['methods' => 'GET']);
PHP
run "$R" contract-parity-guard
check "zero in-scope code routes FAILS" \
  '[ "$RC" -ne 0 ] && has "FAIL: parsed 0 in-scope register_rest_route() endpoints"'

R="$(contract_root missing-root '' '')"
rm -rf "$R/$PLUGINS_REL/bcc-search"
run "$R" contract-parity-guard
check "missing plugin root FAILS (exit 2)" \
  '[ "$RC" -eq 2 ] && has "Missing plugin root"'

# ── dead-file-scan ───────────────────────────────────────────────────────
echo "dead-file-scan"

R="$(new_root dfs-missing)"
run "$R" dead-file-scan
check "missing source roots FAIL" \
  '[ "$RC" -ne 0 ] && has "missing root: app/public/wp-content/plugins/bcc-core/src"'

R="$(new_root dfs-truncated)"
for d in bcc-core/src bcc-search/app bcc-trust/app bcc-trust/includes; do
  mkdir -p "$R/$PLUGINS_REL/$d"
  printf '<?php\nclass C%s {}\n' "$RANDOM" > "$R/$PLUGINS_REL/$d/One.php"
done
run "$R" dead-file-scan
check "a tree below the file-count floor FAILS" \
  '[ "$RC" -ne 0 ] && has "only 4 candidate files found"'

R="$(new_root dfs-empty-root)"
mkdir -p "$R/$PLUGINS_REL/bcc-core/src" "$R/$PLUGINS_REL/bcc-search/app" \
         "$R/$PLUGINS_REL/bcc-trust/app" "$R/$PLUGINS_REL/bcc-trust/includes"
run "$R" dead-file-scan
check "an existing but empty source root FAILS" \
  '[ "$RC" -ne 0 ] && has "source root has no PHP files"'

# ── subsystem-count-guard ────────────────────────────────────────────────
echo "subsystem-count-guard"

# subsys_root <name> <map-body> <pattern-registry> <golden-paths> [allowlist-entries]
# No 5th argument → no allowlist file, which the guard reads as an EMPTY
# list (so the real allowlist never leaks into a fixture).
subsys_root() {
  local root; root="$(new_root "$1")"
  printf '<?php\nDegradationMetrics::healthSnapshot([\n%s\n]);\n' "$2" \
    > "$root/$PLUGINS_REL/bcc-core/bcc-core.php"
  printf '%s\n' "$3" > "$root/docs/pattern-registry.md"
  printf '%s\n' "$4" > "$root/docs/GOLDEN_PATHS.md"
  if [ "$#" -ge 5 ]; then
    printf '<?php\nreturn [%s];\n' "$5" > "$root/scripts/subsystem-count-allowlist.php"
  fi
  printf '%s' "$root"
}
MAP="    'demo_sub' => ['a.one', 'a.two'],"

R="$(subsys_root ssc-clean "$MAP" '`demo_sub` (2 events)' 'demo_sub / 2 events')"
run "$R" subsystem-count-guard
check "control: matching claims in both docs PASS (2 compared)" \
  '[ "$RC" -eq 0 ] && has "(2 doc claims compared across 2 docs"'

R="$(subsys_root ssc-drift "$MAP" '`demo_sub` (3 events)' 'demo_sub / 2 events')"
run "$R" subsystem-count-guard
check "control: a count mismatch FAILS" \
  '[ "$RC" -ne 0 ] && has "'"'"'demo_sub'"'"' claims 3 events but canonical map has 2"'

R="$(subsys_root ssc-blind "$MAP" '`demo_sub` (2 events)' 'this doc lost its claims')"
run "$R" subsystem-count-guard
check "a doc with zero recognisable claims FAILS" \
  '[ "$RC" -ne 0 ] && has "docs/GOLDEN_PATHS.md — 0 subsystem-count claims compared"'

R="$(subsys_root ssc-skipped-only "$MAP" '`demo_sub` (2 events)' 'total (5 events) across everything')"
run "$R" subsystem-count-guard
check "a doc whose only hit is a skipped underscore-free name FAILS" \
  '[ "$RC" -ne 0 ] && has "docs/GOLDEN_PATHS.md — 0 subsystem-count claims compared"'

R="$(subsys_root ssc-empty-map "" '`demo_sub` (2 events)' 'demo_sub / 2 events')"
run "$R" subsystem-count-guard
check "an empty canonical map FAILS" \
  '[ "$RC" -ne 0 ] && has "canonical subsystem map parsed as EMPTY"'

# Map → docs (F-601): every mapped subsystem needs a claim or an allowlist entry.
MAP2="$MAP
    'quiet_sub' => ['q.one'],"

R="$(subsys_root ssc-unclaimed "$MAP2" '`demo_sub` (2 events)' 'demo_sub / 2 events')"
run "$R" subsystem-count-guard
check "a mapped subsystem neither doc claims FAILS" \
  '[ "$RC" -ne 0 ] && has "canonical map has '"'"'quiet_sub'"'"' (1 event) but neither doc claims it"'

R="$(subsys_root ssc-one-doc "$MAP2" '`demo_sub` (2 events), `quiet_sub` (1 event)' 'demo_sub / 2 events')"
run "$R" subsystem-count-guard
check "a claim in ONE of the two docs is enough" \
  '[ "$RC" -eq 0 ] && has "2 claimed, 0 allowlisted"'

R="$(subsys_root ssc-allowlisted "$MAP2" '`demo_sub` (2 events)' 'demo_sub / 2 events' "'quiet_sub' => 'documented as a family'")"
run "$R" subsystem-count-guard
check "an allowlisted unclaimed subsystem PASSES and is counted" \
  '[ "$RC" -eq 0 ] && has "1 claimed, 1 allowlisted"'

R="$(subsys_root ssc-stale-gone "$MAP" '`demo_sub` (2 events)' 'demo_sub / 2 events' "'gone_sub' => 'retired'")"
run "$R" subsystem-count-guard
check "an allowlist entry not in the map FAILS (stale)" \
  '[ "$RC" -ne 0 ] && has "'"'"'gone_sub'"'"' is allowlisted but not in the bcc-core.php canonical map"'

R="$(subsys_root ssc-stale-claimed "$MAP" '`demo_sub` (2 events)' 'demo_sub / 2 events' "'demo_sub' => 'old reason'")"
run "$R" subsystem-count-guard
check "an allowlist entry a doc now claims FAILS (stale)" \
  '[ "$RC" -ne 0 ] && has "'"'"'demo_sub'"'"' is allowlisted but a doc now claims it"'

R="$(subsys_root ssc-no-reason "$MAP2" '`demo_sub` (2 events)' 'demo_sub / 2 events' "'quiet_sub' => '  '")"
run "$R" subsystem-count-guard
check "an allowlist entry without a reason FAILS" \
  '[ "$RC" -ne 0 ] && has "'"'"'quiet_sub'"'"' needs a non-empty reason"'

# ── cadence-pressure-guard (bash, not PHP) ───────────────────────────────
# Added 2026-12-08. This guard had no harness at all, and its default scope
# resolves from the UMBRELLA root, so it could only ever see the reassembled
# layout — a run from or against a frontend/plugin worktree resolved none of
# its paths and scanned one doc. The cases below pin both halves: the scope
# accounting (so a run that reads nothing can never report PASS) and the
# pattern matching itself (so a guard that reads everything and notices
# nothing cannot pass either).
echo "cadence-pressure-guard"

CADENCE="$SCRIPTS/cadence-pressure-guard.sh"

# cad_root <name>: fixture root with the guard and a frontend-shaped tree.
# $2 clean .tsx files under src/components, so a scope is never empty by
# accident; cases add their own copy on top.
cad_root() {
  local root="$TMP/$1" n="${2:-12}" i
  mkdir -p "$root/scripts" "$root/src/app" "$root/src/components" "$root/src/lib" "$root/docs"
  cp "$CADENCE" "$root/scripts/cadence-pressure-guard.sh"
  for i in $(seq 1 "$n"); do
    printf 'export const C%s = "Your standing is Trusted.";\n' "$i" > "$root/src/components/C$i.tsx"
  done
  printf 'export const APP = "The floor.";\n' > "$root/src/app/page.tsx"
  printf 'export const COPY = "Operators on the floor.";\n' > "$root/src/lib/copy.ts"
  printf '%s' "$root"
}

# cad_siblings <root>: the scope paths that are NOT the frontend, so a case
# about the frontend is not also failing on the trust services and the policy
# doc. Without it every case would report eight empty paths instead of one.
cad_siblings() {
  local root="$1" f
  mkdir -p "$root/app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services"
  for f in ContestedStateExplainer NotificationDispatcher AttestationService PolarizationTransitionNotifier; do
    printf '<?php
' > "$root/app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/$f.php"
  done
  printf 'policy
' > "$root/docs/cadence-pressure-policy.md"
}

# run_cadence <root> <frontend-dir> [paths…] → sets OUT and RC.
# <frontend-dir> is what BCC_FRONTEND_DIR points at — the same variable
# dependency-audit.sh uses. "-" leaves it unset, so the default (the
# umbrella's own bcc-frontend/) applies, which is CI's shape.
run_cadence() {
  local root="$1" fe="$2"; shift 2
  if [ "$fe" = "-" ]; then
    OUT="$(cd "$root" && bash scripts/cadence-pressure-guard.sh "$@" 2>&1)"
  else
    OUT="$(cd "$root" && BCC_FRONTEND_DIR="$fe" bash scripts/cadence-pressure-guard.sh "$@" 2>&1)"
  fi
  RC=$?
}

# ⭐ POSITIVE CONTROL. Everything below is an exit-code assertion, so the
# suite is worthless unless the guard can actually catch copy. One nudge
# string in one component must fail, naming the pattern.
R="$(cad_root cad-control)"
printf 'export const N = "You haven%st cast in a while.";\n' "'" > "$R/src/components/Nudge.tsx"
run_cadence "$R" "$R" src/components
check "CONTROL: a nudge string in scope FAILS, naming the pattern" \
  '[ "$RC" -ne 0 ] && has "cadence-pressure violation" && has "src/components/Nudge.tsx"'

# The mirror of the control: the same tree without the nudge must PASS, so a
# guard that failed on everything could not pass this suite either.
R="$(cad_root cad-clean)"
run_cadence "$R" "$R" src/components
check "a clean tree PASSES" '[ "$RC" -eq 0 ] && has "PASS: no cadence-pressure patterns"'

# ⚠ ANTI-VACUITY: the PASS above must be a PASS over real files. The scope
# line is printed on every run, so assert the count rather than trusting it.
check "a passing run reports how many files it read" \
  'has "12  src/components" && has "12  TOTAL scannable files"'

# The patterns are written lower-case and were matched case-sensitively, so
# a sentence-initial nudge shipped (support agent 7, 2026-12-08). Measured
# before the change: -i costs zero false positives on the current trees.
R="$(cad_root cad-case)"
printf 'export const N = "Haven%st cast lately?";\n' "'" > "$R/src/components/Cap.tsx"
run_cadence "$R" "$R" src/components
check "a sentence-initial capital Haven t is caught (case-insensitive match)" \
  '[ "$RC" -ne 0 ] && has "Cap.tsx"'

# ── the bug this change fixes ────────────────────────────────────────────
# Default scope under a tree with no reassembled layout: every path resolves
# to nothing. It used to scan the policy doc alone; it must refuse.
R="$(cad_root cad-blind)"
printf 'policy\n' > "$R/docs/cadence-pressure-policy.md"
run_cadence "$R" "-"
check "default scope against a worktree FAILS and names the empty paths" \
  '[ "$RC" -ne 0 ] && has "resolved to no scannable file" && has "bcc-frontend/src/components"'

# A single named path that resolves to nothing is the same bug, even when
# the other named paths are full — this is the case the aggregate floor
# could never catch, because 12 files cleared it.
R="$(cad_root cad-one-empty)"
run_cadence "$R" "-" src/components src/does-not-exist
check "one empty path among full ones FAILS (the aggregate floor missed this)" \
  '[ "$RC" -ne 0 ] && has "src/does-not-exist"'

# ── the override, which is the point of the change ───────────────────────
R="$(cad_root cad-explicit)"
printf 'export const N = "Here is your streak.";\n' > "$R/src/app/Streak.tsx"
run_cadence "$R" "$R" src/components
check "explicit paths scan ONLY those paths (a violation outside them is not read)" \
  '[ "$RC" -eq 0 ] && ! has "Streak.tsx"'
run_cadence "$R" "$R" src/app src/components
check "naming the other path finds it" '[ "$RC" -ne 0 ] && has "Streak.tsx"'

# The scan root is what relative paths resolve against: same arguments, a
# different root, a different tree.
# ⭐ THE CASE THE CHANGE IS FOR: the guard runs in checkout A and reads
# checkout B's frontend, under the DEFAULT scope — no path list, so a
# path someone forgets to name cannot silently narrow the scan.
R="$(cad_root cad-root-a)"
R2="$(cad_root cad-root-b)"
cad_siblings "$R"
printf 'export const N = "You haven%st cast in a while.";\n' "'" > "$R2/src/components/Nudge.tsx"
run_cadence "$R" "$R2"
check "BCC_FRONTEND_DIR decides which frontend is read, under the default scope" \
  '[ "$RC" -ne 0 ] && has "Nudge.tsx"'

R="$(cad_root cad-fe-missing)"
cad_siblings "$R"
run_cadence "$R" "$R/nope"
check "a frontend dir that does not exist FAILS (never a clean sheet)" \
  '[ "$RC" -ne 0 ] && has "resolved to no scannable file"'

# ── behaviour that must NOT have changed ─────────────────────────────────
R="$(cad_root cad-allow)"
printf 'export const N = "You haven%st cast."; // cadence-pressure-guard:allow — fixture\n' "'" \
  > "$R/src/components/Allowed.tsx"
run_cadence "$R" "$R" src/components
check "the inline allow marker still suppresses a match" '[ "$RC" -eq 0 ]'

R="$(cad_root cad-comment)"
printf '// we never say "you haven%st cast" to anyone\nexport const N = "Standing.";\n' "'" \
  > "$R/src/components/Comment.tsx"
run_cadence "$R" "$R" src/components
check "a comment line is still exempt" '[ "$RC" -eq 0 ]'

# ⛔ CI RUNS THIS GUARD WITH NO ARGUMENTS AND NO ENV VAR. The reassembled
# layout is what it sees, so this case proves the default path still passes
# over a full tree — i.e. this change cannot have altered CI's answer.
R="$(cad_root cad-ci 12)"
mkdir -p "$R/bcc-frontend/src/app" "$R/bcc-frontend/src/components" "$R/bcc-frontend/src/lib" \
         "$R/app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services"
printf 'export const A = "The floor.";\n' > "$R/bcc-frontend/src/app/page.tsx"
for i in 1 2 3 4 5 6 7 8 9 10; do
  printf 'export const K%s = "Trusted.";\n' "$i" > "$R/bcc-frontend/src/components/K$i.tsx"
done
printf 'export const COPY = "Operators.";\n' > "$R/bcc-frontend/src/lib/copy.ts"
for f in ContestedStateExplainer NotificationDispatcher AttestationService PolarizationTransitionNotifier; do
  printf '<?php\n// %s\n' "$f" > "$R/app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/$f.php"
done
printf 'policy\n' > "$R/docs/cadence-pressure-policy.md"
OUT="$(cd "$R" && bash scripts/cadence-pressure-guard.sh 2>&1)"; RC=$?
check "CI's exact invocation (no args, no env) still PASSES over a full layout" \
  '[ "$RC" -eq 0 ] && has "PASS: no cadence-pressure patterns" && has "TOTAL scannable files"'

echo
echo "passed=$PASSED failed=$FAILED"
[ "$FAILED" -eq 0 ]
