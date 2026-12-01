#!/usr/bin/env bash
#
# Regression harness for scripts/docs-staleness-guard.php.
#
# ── WHY THIS EXISTS ──────────────────────────────────────────────────────
# The guard itself is REPORT-ONLY: it exits 0 whatever it finds, so it can
# never fail a merge. That means the guard's own correctness cannot be
# proven by CI going red when the docs rot — the teeth have to live here.
# This harness is BLOCKING in CI.
#
# ⚠⚠ THE CASE THAT MATTERS MOST is the vacuity pair. A guard over a tree
# with no docs finds nothing and would "pass", and a guard whose checks are
# too narrow to ever fire reports a clean sheet forever. So:
#   - a truncated tree must EXIT 1, not report clean;
#   - a clean fixture must report ZERO findings (so a guard that always
#     reports cannot pass);
#   - every finding type must be caught on a fixture that contains it (so a
#     guard that never reports cannot pass either);
#   - the SCANNED COUNTS must be non-zero, asserted explicitly.
#
# ── NO REAL TREE, NO NETWORK, NO CLOCK ───────────────────────────────────
# Each case builds a throwaway fixture root and copies the guard into it.
# The guard resolves its repo root from its own location, so it never sees
# the real repository. `BCC_DOCS_NOW` pins "now" and `BCC_DOCS_STALE_DAYS`
# pins the threshold, so the snapshot cases cannot ROT as the calendar
# moves — a fixture date that is fresh today would otherwise cross any
# threshold on its own and start failing this harness with no code change.

set -uo pipefail

HARNESS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
GUARD="$(cd "$HARNESS_DIR/.." && pwd)/docs-staleness-guard.php"

[ -f "$GUARD" ] || { echo "harness: cannot find $GUARD" >&2; exit 2; }
command -v php >/dev/null 2>&1 || { echo "harness: php not available" >&2; exit 2; }

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

FAILED=0
CASES=0

fail() { echo "  FAIL: $*"; FAILED=$((FAILED + 1)); }
ok()   { echo "  ok: $*"; }

# Build a fixture root: docs/ with enough files to clear MIN_DOC_FILES (20),
# the guard in scripts/, and optionally the four sibling trees.
# $1 = root, $2 = "trees" to create plugin trees
make_root() {
  local root="$1" trees="${2:-}"
  mkdir -p "$root/scripts/tests" "$root/docs/ai"
  cp "$GUARD" "$root/scripts/docs-staleness-guard.php"

  # Filler docs so the floor is cleared. Deliberately citation-free, so no
  # case's expectations depend on them.
  local i
  for i in $(seq 1 24); do
    printf '# Filler %s\n\nNothing cited here.\n' "$i" > "$root/docs/filler-$i.md"
  done

  if [ "$trees" = "trees" ]; then
    mkdir -p "$root/app/public/wp-content/plugins/bcc-core/src/Log" \
             "$root/app/public/wp-content/plugins/bcc-trust/app" \
             "$root/app/public/wp-content/plugins/bcc-search" \
             "$root/bcc-frontend/src"
    printf '<?php\nclass Logger { public static function warning() {} }\n' \
      > "$root/app/public/wp-content/plugins/bcc-core/src/Log/Logger.php"
  fi
}

run_guard() {
  local root="$1"; shift
  ( cd "$root" && BCC_DOCS_NOW="${NOW:-2026-12-01}" \
      BCC_DOCS_STALE_DAYS="${DAYS:-30}" \
      php scripts/docs-staleness-guard.php "$@" 2>&1 )
}

echo "docs-staleness-guard: regression harness"
echo "────────────────────────────────────────────────────────────────────"

# ── 1. a clean fixture reports nothing ⭐ ────────────────────────────────
CASES=$((CASES + 1))
echo "case 1: a clean fixture reports ZERO findings (anti-vacuity)"
R="$TMP/clean"; make_root "$R" trees
printf '# Clean\n\nSee [filler](filler-1.md). Code at `bcc-core:src/Log/Logger.php`.\n' \
  > "$R/docs/clean.md"
OUT="$(run_guard "$R")"; RC=$?
if [ "$RC" -ne 0 ]; then fail "exit $RC, want 0"; else ok "exit 0"; fi
if echo "$OUT" | grep -q "^CLEAN: 0 finding"; then ok "reports CLEAN"; else fail "not clean:"; echo "$OUT" | tail -6; fi
# ⚠ and it really scanned something
if echo "$OUT" | grep -qE "Scanned 2[0-9] doc files"; then ok "scanned count non-zero"; else fail "scan count:"; echo "$OUT" | grep Scanned; fi

# ── 2. broken relative link ──────────────────────────────────────────────
CASES=$((CASES + 1))
echo "case 2: a broken relative link is reported"
R="$TMP/link"; make_root "$R" trees
printf '# L\n\nSee [gone](does-not-exist.md).\n' > "$R/docs/l.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "broken-link"; then ok "detected"; else fail "missed"; fi
if echo "$OUT" | grep -q "does-not-exist.md"; then ok "names the target"; else fail "target not named"; fi

# ── 3. broken anchor, and a good anchor is NOT reported ──────────────────
CASES=$((CASES + 1))
echo "case 3: a broken anchor is reported; a valid one is not"
R="$TMP/anchor"; make_root "$R" trees
printf '# Target\n\n## Real Heading\n\ntext\n' > "$R/docs/target.md"
printf '# A\n\n[bad](target.md#no-such-heading) and [good](target.md#real-heading).\n' \
  > "$R/docs/a.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "broken-anchor"; then ok "bad anchor detected"; else fail "bad anchor missed"; fi
if [ "$(echo "$OUT" | grep -c 'broken-anchor')" = "1" ]; then ok "only the bad one"; else fail "valid anchor also reported"; fi

# ── 4. missing local path, and gitignored paths are filtered ─────────────
CASES=$((CASES + 1))
echo "case 4: a missing local path is reported; a gitignored one is not"
R="$TMP/paths"; make_root "$R" trees
( cd "$R" && git init -q . && printf 'ignored-dir/\n' > .gitignore ) >/dev/null 2>&1
printf '# P\n\nReal: `scripts/docs-staleness-guard.php`. Gone: `scripts/nope.php`. Ignored: `ignored-dir/out.txt`.\n' \
  > "$R/docs/p.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "scripts/nope.php"; then ok "missing path detected"; else fail "missing path missed"; fi
if echo "$OUT" | grep -q "ignored-dir/out.txt"; then fail "gitignored path reported"; else ok "gitignored path filtered"; fi
if echo "$OUT" | grep -q "docs-staleness-guard.php"; then fail "existing path reported"; else ok "existing path not reported"; fi

# ── 5. repo:path citation, trees PRESENT ─────────────────────────────────
CASES=$((CASES + 1))
echo "case 5: a missing repo:path is reported when the trees are present"
R="$TMP/repo"; make_root "$R" trees
printf '# R\n\nGood `bcc-core:src/Log/Logger.php`, gone `bcc-core:src/Log/Nope.php`.\n' \
  > "$R/docs/r.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "missing-repo-path"; then ok "detected"; else fail "missed"; fi
if echo "$OUT" | grep -q "bcc-core:src/Log/Nope.php"; then ok "names the citation"; else fail "citation not named"; fi
if echo "$OUT" | grep -q "SKIPPED"; then fail "said SKIPPED with trees present"; else ok "not skipped"; fi

# ── 6. trees ABSENT ⇒ SKIPPED, not findings and not clean ⚠⚠ ────────────
CASES=$((CASES + 1))
echo "case 6: trees absent ⇒ SKIPPED with the reason, NOT false findings"
R="$TMP/notrees"; make_root "$R"
printf '# R\n\nGone `bcc-core:src/Log/Nope.php` and [deep](../app/public/wp-content/plugins/bcc-trust/x.php).\n' \
  > "$R/docs/r.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "SKIPPED"; then ok "says SKIPPED"; else fail "no SKIPPED line"; fi
if echo "$OUT" | grep -q "missing-repo-path"; then fail "false finding with trees absent"; else ok "no false repo:path finding"; fi
if echo "$OUT" | grep -q "bcc-core not checked out"; then ok "names the missing tree"; else fail "reason not named"; fi
# ⚠ and a SKIPPED run must not read as a CI pass
if echo "$OUT" | grep -q "not a CI pass"; then ok "says a local SKIPPED is not a CI pass"; else fail "missing the CI note"; fi

# ── 7. cited symbol resolved through the class index ─────────────────────
CASES=$((CASES + 1))
echo "case 7: a symbol missing from its class's file is reported"
R="$TMP/sym"; make_root "$R" trees
printf '# S\n\n`Logger::warning()` exists. `Logger::vanished()` does not.\n' > "$R/docs/s.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "missing-symbol"; then ok "detected"; else fail "missed"; fi
if echo "$OUT" | grep -q "Logger::vanished"; then ok "names the symbol"; else fail "symbol not named"; fi
if echo "$OUT" | grep -q "Logger::warning"; then fail "existing symbol reported"; else ok "existing symbol not reported"; fi

# ── 8. ambiguity and bare functions are UNCHECKED, not guessed ───────────
CASES=$((CASES + 1))
echo "case 8: an ambiguous class name and a bare function() are not guessed"
R="$TMP/ambig"; make_root "$R" trees
mkdir -p "$R/app/public/wp-content/plugins/bcc-trust/app/Dup"
printf '<?php\nclass Logger {}\n' > "$R/app/public/wp-content/plugins/bcc-trust/app/Dup/Logger.php"
printf '# A\n\n`Logger::vanished()` is ambiguous now. `some_function()` names no file.\n' \
  > "$R/docs/a.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "missing-symbol"; then fail "guessed an ambiguous class"; else ok "ambiguous class not guessed"; fi
if echo "$OUT" | grep -qE "symbols checked \(.*not checked\)"; then ok "unchecked symbols counted"; else fail "no unchecked count"; fi

# ── 9. snapshot age, with an injected clock ──────────────────────────────
CASES=$((CASES + 1))
echo "case 9: a stale snapshot is reported, a fresh one is not (clock injected)"
R="$TMP/snap"; make_root "$R" trees
printf '# AI\n\n**Snapshot:** 2026-01-01\n' > "$R/docs/ai/README.md"
printf '# CS\n\n**Snapshot:** 2026-11-28\n' > "$R/docs/ai/CURRENT_STATE.md"
OUT="$(NOW=2026-12-01 DAYS=30 run_guard "$R")"
if echo "$OUT" | grep -q "stale-snapshot"; then ok "stale one detected"; else fail "stale one missed"; fi
if echo "$OUT" | grep -q "README.md.*2026-01-01"; then ok "prints the age"; else fail "age not printed"; fi
if [ "$(echo "$OUT" | grep -c 'stale-snapshot')" = "1" ]; then ok "fresh one not reported"; else fail "fresh one reported too"; fi
# the threshold is honoured
OUT2="$(NOW=2026-12-01 DAYS=3650 run_guard "$R")"
if echo "$OUT2" | grep -q "stale-snapshot"; then fail "threshold ignored"; else ok "threshold honoured"; fi

# ── 10. CRLF docs behave exactly like LF ─────────────────────────────────
CASES=$((CASES + 1))
echo "case 10: a CRLF doc is read like an LF one"
R="$TMP/crlf"; make_root "$R" trees
printf '# C\r\n\r\nGone: `scripts/nope-crlf.php`.\r\n' > "$R/docs/c.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "scripts/nope-crlf.php"; then ok "CRLF citation detected"; else fail "CRLF citation missed"; fi

# ── 11. external links counted, never fetched ────────────────────────────
CASES=$((CASES + 1))
echo "case 11: an external link is counted, not fetched or reported"
R="$TMP/ext"; make_root "$R" trees
printf '# E\n\n[x](https://example.invalid/definitely-not-there)\n' > "$R/docs/e.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "1 external link(s) counted, never fetched"; then ok "counted"; else fail "not counted:"; echo "$OUT" | grep Scanned; fi
if echo "$OUT" | grep -q "example.invalid"; then fail "reported an external link"; else ok "not reported"; fi

# ── 12. a truncated tree EXITS 1 ⚠⚠ ─────────────────────────────────────
CASES=$((CASES + 1))
echo "case 12: a truncated tree exits 1 rather than reporting clean"
R="$TMP/empty"; mkdir -p "$R/scripts/docs" ; cp "$GUARD" "$R/scripts/docs-staleness-guard.php"
mkdir -p "$R/docs"; printf '# One\n' > "$R/docs/one.md"
OUT="$(run_guard "$R")"; RC=$?
if [ "$RC" -eq 1 ]; then ok "exit 1"; else fail "exit $RC, want 1"; fi
if echo "$OUT" | grep -q "refusing to report on an incomplete tree"; then ok "says why"; else fail "no reason given"; fi
if echo "$OUT" | grep -q "^CLEAN"; then fail "reported CLEAN on an empty tree"; else ok "did not report clean"; fi

# ── 13. report mode exits 0 with findings; --strict exits 1 ──────────────
CASES=$((CASES + 1))
echo "case 13: findings exit 0 in report mode and 1 under --strict"
R="$TMP/strict"; make_root "$R" trees
printf '# S\n\n[gone](nope.md)\n' > "$R/docs/s.md"
run_guard "$R" >/dev/null; RC=$?
if [ "$RC" -eq 0 ]; then ok "report mode exits 0 with findings"; else fail "report mode exit $RC, want 0"; fi
run_guard "$R" --strict >/dev/null; RC=$?
if [ "$RC" -eq 1 ]; then ok "--strict exits 1"; else fail "--strict exit $RC, want 1"; fi

echo "────────────────────────────────────────────────────────────────────"
if [ "$FAILED" -eq 0 ]; then
  echo "PASS: $CASES case(s), all assertions held."
  exit 0
fi
echo "FAIL: $FAILED assertion(s) failed across $CASES case(s)."
exit 1
