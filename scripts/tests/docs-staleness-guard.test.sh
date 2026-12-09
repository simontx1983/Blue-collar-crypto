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
# ⚠⚠ THE IGNORED PATH MUST BE ONE THE PLAIN-PATH RULE CAN SEE. It cited
# `ignored-dir/out.txt` before, which the regex never matches (only the
# gitignore-allowlisted prefixes docs|scripts|.github|.claude), so the
# assertion held whether or not the filter existed. `scripts/out/` is inside
# an allowlisted prefix, so deleting the filter now turns this case red.
( cd "$R" && git init -q . && printf 'scripts/out/\n' > .gitignore ) >/dev/null 2>&1
printf '# P\n\nReal: `scripts/docs-staleness-guard.php`. Gone: `scripts/nope.php`. Ignored: `scripts/out/x.txt`.\n' \
  > "$R/docs/p.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "scripts/nope.php"; then ok "missing path detected"; else fail "missing path missed"; fi
if echo "$OUT" | grep -q "scripts/out/x.txt"; then fail "gitignored path reported"; else ok "gitignored path filtered"; fi
if echo "$OUT" | grep -q "git ignores them by design"; then ok "and says it filtered one"; else fail "no filter note"; fi
if echo "$OUT" | grep -q "docs-staleness-guard.php"; then fail "existing path reported"; else ok "existing path not reported"; fi

# ⚠ The allowlist coupling, pinned. The plain-path prefixes are exactly
# the ones the umbrella .gitignore re-includes; widen them to a denied
# prefix and the deny-all would hide every miss there silently.
if grep -qE "preg_match_all\('/\`\(\(\?:docs\|scripts\|\\\\.github\|\\\\.claude\)" "$GUARD"; then
  ok "plain-path prefixes still match the gitignore allowlist"
else
  fail "plain-path prefixes changed — re-check the gitignore coupling before widening"
fi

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
# ⚠⚠ THE SIBLING-TREE LINK GATE, pinned. This is the fix for the 132
# false broken links, and the case never asserted it: it only checked that
# no repo:path finding appeared. Deleting the gate left the harness green.
if echo "$OUT" | grep -q "broken-link"; then
  fail "a link into an absent sibling tree was reported as broken"
else
  ok "sibling-tree link not reported as broken"
fi
# ...and counted, so "not reported" cannot mean "not noticed".
if echo "$OUT" | grep -qE "plus [1-9][0-9]* link\(s\)/path\(s\) that resolve into a sibling checkout"; then
  ok "counted as into-tree"
else
  fail "into-tree count is zero or missing"
fi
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
# ⚠ The COUNT, not the label: the old assertion grepped a phrase the
# summary prints on every run, so it held even when nothing was declined.
if echo "$OUT" | grep -qE "[1-9][0-9]* ambiguous name"; then
  ok "the ambiguous name is counted as declined"
else
  fail "ambiguous count is zero — the duplicate basename was not declined"
fi
if echo "$OUT" | grep -qE "[1-9][0-9]* no class in the citation"; then
  ok "the bare function() is counted as unchecked"
else
  fail "bare function() not counted"
fi

# ── 7b. a link into a bcc tree is CHECKED; only a foreign plugin is not ──
CASES=$((CASES + 1))
echo 'case 7b: with the trees present, a broken link INTO a bcc tree is still reported'
R="$TMP/foreign"; make_root "$R" trees
mkdir -p "$R/app/public/wp-content/plugins/peepso-other"
printf '# F\n\nMissing in trust: [a](../app/public/wp-content/plugins/bcc-trust/app/Nope.php).\nThird-party: [b](../app/public/wp-content/plugins/peepso-other/x.php).\n' \
  > "$R/docs/f.md"
OUT="$(run_guard "$R")"
# ⚠⚠ THE MUTANT THIS PINS: without the !points_into_tree() condition, the
# foreign-plugin skip swallows every link under the plugins directory --
# including the four bcc trees -- and a broken link into bcc-trust is never
# reported. That HIDES findings, which is worse than a false one.
if echo "$OUT" | grep -q "bcc-trust/app/Nope.php"; then
  ok "a broken link into a bcc tree is reported"
else
  fail "a broken link into a bcc tree was swallowed as foreign"
fi
# ...while a plugin nothing checks out is counted, not reported.
if echo "$OUT" | grep -q "peepso-other/x.php"; then
  fail "a third-party plugin link was reported as broken"
else
  ok "third-party plugin link not reported"
fi
if echo "$OUT" | grep -qE "[1-9][0-9]* link\(s\) into a plugin nothing checks out"; then
  ok "and counted"
else
  fail "foreign-plugin count is zero"
fi

# ── 8b. a branch name is not a path, and a sibling path is not missing ───
CASES=$((CASES + 1))
echo 'case 8b: a docs/-prefixed branch name and a sibling-repo path are not reported'
R="$TMP/soft"; make_root "$R" trees
# A path that exists ONLY in a sibling checkout, cited in plain form with the
# repo named in the prose -- which is how the docs cite them. 10 of the first
# CI run's 12 non-archive findings were exactly this.
mkdir -p "$R/app/public/wp-content/plugins/bcc-trust/scripts"
printf '#!/bin/sh\n' > "$R/app/public/wp-content/plugins/bcc-trust/scripts/only-in-trust.sh"
printf '# S\n\nbcc-trust has `scripts/only-in-trust.sh`. Work on branch `docs/some-branch`. Gone: `scripts/really-gone.sh`.\n' \
  > "$R/docs/s.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "scripts/only-in-trust.sh"; then
  fail "a path that exists in a sibling checkout was reported missing"
else
  ok "sibling-repo path resolved, not reported"
fi
if echo "$OUT" | grep -qE "[1-9][0-9]* plain path\(s\) found in a sibling checkout"; then
  ok "and counted"
else
  fail "sibling-path count is zero"
fi
if echo "$OUT" | grep -q "docs/some-branch"; then
  fail "a git branch name was reported as a missing path"
else
  ok "branch name not reported"
fi
if echo "$OUT" | grep -qE "[1-9][0-9]* .docs/.-prefixed branch name"; then
  ok "and counted"
else
  fail "branch-name count is zero"
fi
# ⭐ CONTROL: a path that exists nowhere is still reported, so the three
# exemptions above cannot be satisfied by a rule that reports nothing.
if echo "$OUT" | grep -q "scripts/really-gone.sh"; then
  ok "a genuinely missing path is still reported"
else
  fail "the control path was not reported"
fi

# ── 8c. fences, per CommonMark: the TAG rule first ───────────────────────────────────────────
CASES=$((CASES + 1))
echo 'case 8c: a tagged fence never closes a block; closers must match; an unclosed one is reported'
R="$TMP/fence"; make_root "$R" trees
# ⚠ The INDENT rule, which is NOT what caused the real defect -- the tag
# rule below is. Kept because the old `^\s*(```|~~~)` test accepted any
# leading whitespace, so this condition is still worth pinning; but nothing
# at 4+ spaces affects the real corpus (one cancelling pair at :7633/:7638),
# and an earlier version of this comment wrongly called it the mechanism.
#
# ⚠ Note the LIMITATION this case encodes: CommonMark measures the 3-space
# allowance from the containing block's content column, so inside a nested
# list item a 4+-space fence IS a fence. fence_step() does not track list
# context, and errs toward SCANNING such lines rather than skipping them.
{
  printf '# F\n\n'
  printf 'Inside a real block:\n\n'
  printf '```text\n'
  printf 'a sample that itself shows a fence, indented:\n'
  printf '    ```\n'
  printf 'still inside the block\n'
  printf '```\n\n'
  printf 'After the block: `scripts/nope-after-fence.php`.\n'
} > "$R/docs/f.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "scripts/nope-after-fence.php"; then
  ok "a citation after an over-indented fence is still checked"
else
  fail "the over-indented fence swallowed the rest of the file"
fi
# ...and the block's own contents are still skipped.
if echo "$OUT" | grep -qE "[1-9][0-9]* line\(s\) inside fenced code"; then
  ok "the real block's lines are counted as skipped"
else
  fail "no fenced-line count"
fi

# ⚠⚠ A CLOSER MUST MATCH the opener's character AND at least its length.
# Each citation below sits on the line DIRECTLY AFTER a mismatched fence --
# the only place a wrong closer rule is visible. An earlier version of this
# case put it further down, where the next fence-looking line re-opened the
# block and the citation was skipped either way; the mutant survived.
R3="$TMP/fence-closer"; make_root "$R3" trees
{
  printf '# C\n\n'
  printf 'A, character mismatch:\n\n'
  printf '````text\n'
  printf '~~~\n'
  printf 'inside A: `scripts/nope-inside-a.php`\n'
  printf '````\n\n'
  printf 'B, length mismatch:\n\n'
  printf '````text\n'
  printf '```\n'
  printf 'inside B: `scripts/nope-inside-b.php`\n'
  printf '````\n\n'
  printf 'After both: `scripts/nope-after-closer.php`.\n'
} > "$R3/docs/c.md"
OUT3="$(run_guard "$R3")"
if echo "$OUT3" | grep -q "scripts/nope-inside-a.php"; then
  fail "a tilde fence closed a backtick block"
else
  ok "a tilde fence is content inside a backtick block"
fi
if echo "$OUT3" | grep -q "scripts/nope-inside-b.php"; then
  fail "a shorter backtick run closed a longer block"
else
  ok "a run shorter than the opener is content"
fi
if echo "$OUT3" | grep -q "scripts/nope-after-closer.php"; then
  ok "a closer of the same character and length does end the block"
else
  fail "the matching closer did not end the block"
fi

# ⚠⚠ A FENCE LINE CARRYING A LANGUAGE TAG MUST NOT CLOSE A BLOCK. This is
# THE condition that caused the real defect, and the one case 8c did not
# have: a mutant dropping only `$info === ''` survived all 16 cases and put
# 12,679 lines back inside fences on the real tree. The character and the
# length were tested; the info string was not.
#
# Shaped like the real file: a bare opener, a TAGGED fence inside it, then
# the true closer. Under the mutant the tagged line closes early and the
# true closer re-opens, inverting the parity for everything after.
R4="$TMP/fence-tagged"; make_root "$R4" trees
{
  printf '# T\n\n'
  printf '```text\n'
  printf 'a sample that shows a tagged fence:\n'
  printf '  ```json\n'
  printf 'inside: `scripts/nope-inside-tagged.php`\n'
  printf '```\n\n'
  printf 'After the true closer: `scripts/nope-after-tagged.php`.\n'
} > "$R4/docs/t.md"
OUT4="$(run_guard "$R4")"
# ⭐ THE HIDING DIRECTION, which is the dangerous one: under the mutant the
# parity is inverted here and this citation falls INSIDE a block, so it
# vanishes from the report entirely.
if echo "$OUT4" | grep -q "scripts/nope-after-tagged.php"; then
  ok "a tagged fence does not close the block, so later citations are still checked"
else
  fail "a tagged fence closed the block and the rest of the file was swallowed"
fi
# ...and the converse: the line after the tagged fence is still inside.
if echo "$OUT4" | grep -q "scripts/nope-inside-tagged.php"; then
  fail "a tagged fence closed the block early"
else
  ok "the line after a tagged fence is still inside the block"
fi

# ⚠ An UNCLOSED fence is reported. Without this a file that opens a
# fence and never closes it simply stops producing findings, which is
# indistinguishable from a clean file.
R2="$TMP/fence-open"; make_root "$R2" trees
{
  printf '# U\n\n'
  printf '```text\n'
  printf 'opened and never closed\n'
  printf 'Gone: `scripts/nope-unreachable.php`.\n'
} > "$R2/docs/u.md"
OUT2="$(run_guard "$R2")"
if echo "$OUT2" | grep -q "unclosed-fence"; then
  ok "an unclosed fence is reported"
else
  fail "an unclosed fence was silently tolerated"
fi
# ⭐ CONTROL: the citation inside the unclosed block is NOT reported,
# which is correct -- it is inside a fence - so the finding above is the
# only way a reader learns the rest of the file went unchecked.
if echo "$OUT2" | grep -q "scripts/nope-unreachable.php"; then
  fail "a citation inside the unclosed block was reported"
else
  ok "the unreachable citation is not reported, so the fence finding is the signal"
fi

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

# ── 10. CRLF and LF produce the SAME report ──────────────────────────────
CASES=$((CASES + 1))
echo "case 10: a CRLF doc and an LF doc give identical findings"
# ⚠⚠ HONEST ABOUT WHAT THIS PINS. The review showed the old case could
# not fail: with read_lines() reduced to an LF-only split, every rule still
# matched, because each one is bounded by a backtick, a paren or a character
# class that excludes \r. So this does NOT pin read_lines(); it pins the
# PROPERTY that the two encodings agree, which is what a reader cares about,
# and it would catch a future rule that captures to end-of-line.
#
# read_lines() stays as defence for exactly that future rule. It is not
# claimed to be test-pinned, here or in the PR.
R="$TMP/crlf"; make_root "$R" trees
R2="$TMP/lf"; make_root "$R2" trees
printf '# C\r\n\r\nGone: `scripts/nope-crlf.php`. See [x](missing-crlf.md#h).\r\n' > "$R/docs/c.md"
printf '# C\n\nGone: `scripts/nope-crlf.php`. See [x](missing-crlf.md#h).\n'       > "$R2/docs/c.md"
OUT="$(run_guard "$R")"
OUT2="$(run_guard "$R2")"
if echo "$OUT" | grep -q "scripts/nope-crlf.php"; then ok "CRLF citation detected"; else fail "CRLF citation missed"; fi
if [ "$(echo "$OUT" | grep -cE '^  docs/c\.md:')" = "$(echo "$OUT2" | grep -cE '^  docs/c\.md:')" ]; then
  ok "CRLF and LF report the same number of findings"
else
  fail "CRLF and LF disagree: $(echo "$OUT" | grep -cE '^  docs/c\.md:') vs $(echo "$OUT2" | grep -cE '^  docs/c\.md:')"
fi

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

# ── 14. an in-doc annotation excuses a symbol span, and ONLY its own line ─
CASES=$((CASES + 1))
echo "case 14: a docs-guard annotation excuses a symbol span, is counted, and does not leak"
R="$TMP/marker"; make_root "$R" trees
printf '# M\n\nIllustrative: `Logger::resolveX()` is a stand-in. <!-- docs-guard: placeholder -->\nReal citation: `Logger::alsoGone()` on the NEXT line.\n' \
  > "$R/docs/m.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "Logger::resolveX"; then
  fail "the annotated span was still reported"
else
  ok "annotated span not reported"
fi
# ⚠⚠ THE MUTANT THIS PINS: hoist the marker out of the per-line loop (or
# make it file-scoped) and this assertion goes quiet — one annotation would
# then excuse every citation after it. That is the quiet-silencer shape the
# fence bug had, and it is worse than no marker at all.
if echo "$OUT" | grep -q "Logger::alsoGone"; then
  ok "the unannotated span on the next line is still reported"
else
  fail "the annotation leaked past its own line"
fi
# ⚠ An excuse that does not appear in the output is indistinguishable from
# a check that was never written.
if echo "$OUT" | grep -qE "[1-9][0-9]* symbol span\(s\) excused by an in-doc"; then
  ok "the excuse is counted on its own line"
else
  fail "an annotation silenced a span without appearing in the output"
fi
if echo "$OUT" | grep -qE "[1-9][0-9]* annotated placeholder"; then
  ok "and attributed in the breakdown"
else
  fail "the breakdown does not attribute the annotation"
fi
if echo "$OUT" | grep -q "UNATTRIBUTED"; then
  fail "the not-checked breakdown stopped summing"
else
  ok "the breakdown still sums"
fi

# ── 15. the annotation is SYMBOL-scoped: it excuses no link or path ──────
CASES=$((CASES + 1))
echo "case 15: the annotation does not excuse a broken link on the same line"
R="$TMP/markerlink"; make_root "$R" trees
printf '# ML\n\n[x](./gone.md) beside `Logger::nope()`. <!-- docs-guard: placeholder -->\n' \
  > "$R/docs/ml.md"
OUT="$(run_guard "$R")"
if echo "$OUT" | grep -q "gone.md"; then
  ok "a broken link on an annotated line is still reported"
else
  fail "the annotation excused a broken link"
fi
if echo "$OUT" | grep -q "Logger::nope"; then
  fail "the annotated symbol span was reported"
else
  ok "the symbol span on that line is excused"
fi

# ── 16. an unrecognised annotation value excuses NOTHING ─────────────────
CASES=$((CASES + 1))
echo "case 16: a misspelt or unknown docs-guard value excuses nothing"
R="$TMP/markerbad"; make_root "$R" trees
printf '# MB\n\n`Logger::stillGone()` <!-- docs-guard: plcaeholder -->\nAnd `Logger::alsoStillGone()` <!-- docs-guard -->\n' \
  > "$R/docs/mb.md"
OUT="$(run_guard "$R")"
# ⚠ FAIL-CLOSED on the marker itself. A typo in an annotation must not
# silence a citation: the quiet direction is the dangerous one, so an
# unknown value is simply not a marker.
if echo "$OUT" | grep -q "Logger::stillGone"; then
  ok "a misspelt value does not excuse"
else
  fail "a misspelt annotation silenced a citation"
fi
if echo "$OUT" | grep -q "Logger::alsoStillGone"; then
  ok "a valueless marker does not excuse"
else
  fail "a valueless annotation silenced a citation"
fi
if echo "$OUT" | grep -qE "[1-9][0-9]* annotated placeholder"; then
  fail "an unknown value was counted as a placeholder"
else
  ok "nothing was counted as excused"
fi

# ── 17. the member match is EXACT: whole-word and case-sensitive ─────────
CASES=$((CASES + 1))
echo "case 17: a prefix of a real member, and a wrong-case member, are both reported"
R="$TMP/exact"; make_root "$R" trees
# The fixture's Logger declares warning() and nothing else.
printf '# E\n\nPrefix: `Logger::warn()`.\nWrong case: `Logger::WARNING()`.\nReal: `Logger::warning()`.\n' \
  > "$R/docs/e.md"
OUT="$(run_guard "$R")"
# ⚠⚠ BOTH OF THESE PASSED SILENTLY under the old substring match
# (`stripos($hay, $member) === false`): "warn" is inside "warning", and
# stripos ignores case. The failure direction was to MISS drift, so these
# two assertions are the whole point of the exact match.
if echo "$OUT" | grep -q "Logger::warn is not in"; then
  ok "a prefix of a real member is reported"
else
  fail "a prefix of a real member was satisfied by the longer name"
fi
if echo "$OUT" | grep -q "Logger::WARNING is not in"; then
  ok "a wrong-case member is reported"
else
  fail "a wrong-case member was satisfied case-insensitively"
fi
# ⚠ THE CONTROL. Without it, "always report" passes both assertions above
# and the guard becomes noise on every correct citation in the corpus.
if echo "$OUT" | grep -q "Logger::warning is not in"; then
  fail "the real member was reported — exact matching is too strict"
else
  ok "the real member is still accepted"
fi

# ── 18. an unreadable owning file DECLINES with a reason ─────────────────
CASES=$((CASES + 1))
echo "case 18: an empty or unreadable owning file is counted as not checked, not as checked"
R="$TMP/unreadable"; make_root "$R" trees
: > "$R/app/public/wp-content/plugins/bcc-core/src/Log/Hollow.php"
printf '# U\n\n`Hollow::anything()` names a file we cannot read.\n' > "$R/docs/u.md"
OUT="$(run_guard "$R")"
# ⚠ A finding drawn from a file that was never read would be a confident
# wrong answer, so the guard declines...
if echo "$OUT" | grep -q "Hollow::anything"; then
  fail "reported a finding from a file it could not read"
else
  ok "declines rather than guessing"
fi
# ...but ⭐ it must not count as CHECKED either, which is what the old
# `$hay !== ''` guard did: the "symbols checked" total silently included
# files that were never read.
if echo "$OUT" | grep -qE "[1-9][0-9]* unreadable file"; then
  ok "counted with a reason"
else
  fail "an unreadable file was not attributed in the breakdown"
fi
if echo "$OUT" | grep -q "UNATTRIBUTED"; then
  fail "the not-checked breakdown stopped summing"
else
  ok "the breakdown still sums"
fi

echo "────────────────────────────────────────────────────────────────────"
if [ "$FAILED" -eq 0 ]; then
  echo "PASS: $CASES case(s), all assertions held."
  exit 0
fi
echo "FAIL: $FAILED assertion(s) failed across $CASES case(s)."
exit 1
