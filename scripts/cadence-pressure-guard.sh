#!/usr/bin/env bash
# cadence-pressure-guard.sh
#
# Mitigation for plan §J.5 critical-risk-mitigation item #11
# ("cadence-pressure + judgment-fatigue operational bundle").
#
# Fails CI when operator-facing copy contains cadence-pressure
# patterns — language that pushes operators to attest on a schedule,
# nudges them about silence, or rewards streaks. Per the §2.7
# threat model, the platform is *information, not a nudge*; once it
# feels like a daily-streak game, attestation quality collapses
# because operators cast for the system rather than from real
# judgment.
#
# Scope: operator-facing surfaces only. Comments in code are fine
# (a comment explaining why we don't say "you should attest" must
# itself contain the phrase). Inline overrides are supported via:
#
#   // cadence-pressure-guard:allow — short reason
#   /* cadence-pressure-guard:allow — short reason */
#   # cadence-pressure-guard:allow — short reason  (shell + Python)
#
# Place the allow marker on the SAME line as the match, OR the
# immediately preceding line.
#
# Returns 0 when clean, 1 when any unallowed pattern matches.

set -euo pipefail

# ── Where this scans, and how to point it at another checkout ────────
# The umbrella root, with the plugin and frontend checkouts beside it,
# is the default — what CI reassembles and what a bare
# `bash scripts/cadence-pressure-guard.sh` reads. UNCHANGED.
#
# ⚠⚠ THAT DEFAULT CANNOT SEE A BRANCH WORKTREE. The scope paths are
# written from the umbrella root ("bcc-frontend/src/components/…"), so a
# run from, or against, a frontend or plugin worktree matched NONE of
# them and scanned this repo's policy doc alone — and said PASS.
# Frontend PRs carried a cadence claim the guard had never performed
# (support agent 2, 2026-12-08). CI is unaffected: ci.yml checks the
# siblings into their dev paths before this step, so every scope path
# resolves there exactly as before.
#
# The override follows dependency-audit.sh's convention rather than a
# new one — same variable names, same "elsewhere, point them at the
# trees" shape:
#
#   BCC_FRONTEND_DIR=<dir>   the bcc-frontend checkout to scan
#   BCC_PLUGINS_DIR=<dir>    the plugins directory to scan
#   <path> [<path> …]        scan exactly these paths instead of the
#                            scope below (relative to the umbrella root,
#                            or absolute)
#
# So a frontend worktree needs only the one variable, and still gets the
# WHOLE frontend scope:
#
#   BCC_FRONTEND_DIR=/path/to/worktree bash scripts/cadence-pressure-guard.sh
#
# ⚠ Prefer that to naming paths by hand: a path you simply forget to
# name is scanned by nobody and nothing complains, whereas the scope
# below is fail-closed per path (see the self-test).
REPO_ROOT="$(git rev-parse --show-toplevel 2>/dev/null || echo "$(pwd)")"
cd "$REPO_ROOT"

FRONTEND_DIR="${BCC_FRONTEND_DIR:-$REPO_ROOT/bcc-frontend}"
PLUGINS_DIR="${BCC_PLUGINS_DIR:-$REPO_ROOT/app/public/wp-content/plugins}"
TRUST_SERVICES="$PLUGINS_DIR/bcc-trust/app/Domain/Core/Services"

# Operator-facing scope. Tight on purpose — false positives in
# technical PHP/TS identifiers ("daysSince", "lastSeen", etc.) are
# unhelpful. Add paths as new operator-facing surfaces ship.
SCOPE_PATHS=(
  "$FRONTEND_DIR/src/app"
  "$FRONTEND_DIR/src/components"
  # Lifted copy module — the file, not a directory; a bare "copy" path
  # here resolved to nothing and was silently skipped (fixed 2026-07-23).
  "$FRONTEND_DIR/src/lib/copy.ts"
  "$TRUST_SERVICES/ContestedStateExplainer.php"
  "$TRUST_SERVICES/NotificationDispatcher.php"
  "$TRUST_SERVICES/AttestationService.php"
  "$TRUST_SERVICES/PolarizationTransitionNotifier.php"
  "docs/cadence-pressure-policy.md"
)

# Forbidden patterns. Each pattern targets English-text uses; the
# regex is specific enough that random variable names won't match.
# Matched CASE-INSENSITIVELY, so write them lower-case.
# Add patterns sparingly — every new pattern is a false-positive
# tax future contributors will have to navigate around.
PATTERNS=(
  # "haven't" — the canonical nudge opener
  "haven['’]?t"
  # "days since" — temporal pressure framing
  "days since (you|your)"
  # "in the last N days/weeks/months" — same
  "in the last [0-9]+ (day|week|month)"
  # "streak" — gamification language (operator-facing only)
  "\\bstreak\\b"
  # "remind(er)" + action verb — soft nudge
  # ("stand behind" retained alongside "back": the label changed in v1.56 but
  #  older copy may still say it, and a stale pattern costs nothing)
  "remind(er|ing)? to (attest|vouch|cast|back|stand behind)"
  # "you should X" with attestation verbs
  "you should (attest|vouch|cast|back|stand behind)"
  # "consider attesting" and variants
  "consider (attesting|casting|vouching|backing|standing behind)"
  # "active operators" + implied scheduling
  "active operators (attest|vouch|cast)"
)

VIOLATIONS=0

# ── Blindness self-test ────────────────────────────────────────────
# This guard was a silent no-op from its introduction until 2026-07-06:
# it used `git grep --exclude-standard` from the umbrella root, whose
# deny-all `/*` .gitignore covers every code scope path (the frontend
# and plugins are nested sibling repos the umbrella ignores). The guard
# scanned only the tracked policy doc and printed PASS on every run.
# Plain filesystem grep below fixes the scan; this self-test makes the
# failure mode structural: if the scope resolves to (almost) no files,
# the guard fails loudly instead of passing blind.
# Positional arguments replace the scope entirely. The caller named them,
# so the aggregate floor below does not apply to them — but the per-path
# check does, because a path that resolves to nothing is the exact bug
# this guard keeps having.
EXPLICIT_SCOPE=0
if [[ "$#" -gt 0 ]]; then
  SCOPE_PATHS=("$@")
  EXPLICIT_SCOPE=1
fi

# scannable_files <path> → the files this guard reads under <path>, one per
# line. The counter below and the scanner above share it, so a count can
# never describe a different set of files from the one actually read.
scannable_files() {
  local path="$1"
  if [[ -f "$path" ]]; then
    printf '%s\n' "$path"
  elif [[ -d "$path" ]]; then
    find "$path" -type f \( -name '*.ts' -o -name '*.tsx' -o -name '*.php' -o -name '*.md' \) 2>/dev/null
  fi
}

# scannable_count <path> → how many files this guard would actually read.
scannable_count() {
  local path="$1"
  # ⚠ wc -l, NOT `grep -c .`: grep exits 1 on zero matches, and under
  # `set -e` that killed the whole run at the first empty path — the guard
  # exited 1 having printed no counts, which is the diagnostic it exists
  # to print. Caught by the harness case below.
  scannable_files "$path" | wc -l | tr -d ' '
}

# ⭐ PRINT THE SCOPE, ALWAYS. A green run that scanned nothing and a green
# run that scanned everything used to read identically; now the counts are
# in the output, so a false green is visible without reading this script.
printf "cadence-pressure guard: umbrella %s\n" "$REPO_ROOT"
printf "                        frontend %s\n" "$FRONTEND_DIR"
printf "                        plugins  %s\n" "$PLUGINS_DIR"
SCANNABLE_FILES=0
EMPTY_PATHS=()
for path in "${SCOPE_PATHS[@]}"; do
  count="$(scannable_count "$path")"
  SCANNABLE_FILES=$((SCANNABLE_FILES + count))
  printf "  %6s  %s\n" "$count" "$path"
  [[ "$count" -eq 0 ]] && EMPTY_PATHS+=("$path")
done
printf "  %6s  TOTAL scannable files\n" "$SCANNABLE_FILES"

# Fail closed per path: a scope path that resolves to no files is a wrong
# path or a wrong root, never a clean sheet.
if [[ "${#EMPTY_PATHS[@]}" -gt 0 ]]; then
  printf "FAIL: %d scope path(s) resolved to no scannable file under %s:\n" \
    "${#EMPTY_PATHS[@]}" "$REPO_ROOT" >&2
  for path in "${EMPTY_PATHS[@]}"; do printf "        %s\n" "$path" >&2; done
  printf "      Refusing to pass blind. Point the guard at a tree that has them\n" >&2
  printf "      (BCC_FRONTEND_DIR / BCC_PLUGINS_DIR, or name paths as arguments).\n" >&2
  exit 1
fi

# And the aggregate floor, for the default scope only: the original
# blindness self-test, kept as it was.
if [[ "$EXPLICIT_SCOPE" -eq 0 && "$SCANNABLE_FILES" -lt 10 ]]; then
  printf "FAIL: cadence-pressure guard resolved only %d scannable file(s) — the scope paths are wrong or the guard is running from the wrong root. Refusing to pass blind.\n" "$SCANNABLE_FILES" >&2
  exit 1
fi

for pattern in "${PATTERNS[@]}"; do
  for path in "${SCOPE_PATHS[@]}"; do
    [[ -e "$path" ]] || continue

    # Plain filesystem grep (NOT git grep): the frontend and plugins are
    # nested sibling git repos that the umbrella's deny-all .gitignore
    # covers, so `git grep --exclude-standard` from this root silently
    # skipped every code path (the guard passed green while checking
    # nothing — 2026-07-06 audit). -r recurse, -n line numbers, -I skip
    # binary, -E extended regex. Scope paths are tight source dirs, so
    # no ignore-file handling is needed.
    # -H forces the filename prefix even when the scope path is a single
    # file (grep omits it otherwise and the file:line parse below breaks).
    # -i since 2026-12-08: the patterns are written lower-case, so a
    # sentence-initial "Haven't you cast lately?" matched nothing and
    # shipped (support agent 7). Measured before changing it: with -i the
    # current trees still PASS over all 831 scannable files, so the
    # case-insensitive match costs ZERO false positives today.
    # ⚠⚠ ONE FILE AT A TIME, AND THE LINE NUMBER PARSED FROM A `-n`-ONLY
    # GREP. The previous shape was a recursive `grep -rnH` whose output
    # this loop split as "file:line:text" with `${match%%:*}` — which
    # breaks the moment a path is absolute on Windows, because the FIRST
    # colon is the drive letter ("C:/…"). The file then parsed as "C",
    # the line number as the rest of the path, and the arithmetic below
    # failed: the match was neither reported nor allowed, just dropped
    # with a stderr note, while the guard still printed PASS. Making the
    # scope paths absolute (so another checkout can be scanned) would
    # have shipped exactly that, so the filename is never parsed now.
    while IFS= read -r file; do
      [[ -z "$file" ]] && continue
      matches="$(grep -nIEi "$pattern" "$file" 2>/dev/null || true)"
      [[ -z "$matches" ]] && continue

      # For each match, check the same line and preceding line for an
      # allow marker. The marker grants permission to use the pattern
      # in that specific spot (e.g. explanatory copy in a policy doc).
      while IFS= read -r match; do
        [[ -z "$match" ]] && continue
        lineno="${match%%:*}"
        # A line number is all we split off, so a path cannot corrupt it.
        [[ "$lineno" =~ ^[0-9]+$ ]] || continue

        # Pull the matched line + one above it.
        same_line="$(sed -n "${lineno}p" "$file" 2>/dev/null || echo "")"
        prev_lineno=$((lineno - 1))
        prev_line=""
        if [[ "$prev_lineno" -ge 1 ]]; then
          prev_line="$(sed -n "${prev_lineno}p" "$file" 2>/dev/null || echo "")"
        fi

        if echo "$same_line" | grep -qE "cadence-pressure-guard:allow" \
           || echo "$prev_line" | grep -qE "cadence-pressure-guard:allow"; then
          # Allowed — skip.
          continue
        fi

        # Comment lines are exempt per the header ("a comment explaining
        # why we don't say 'you should attest' must itself contain the
        # phrase"). A line whose first non-whitespace is a comment opener
        # can't be operator-facing copy. String literals that merely
        # FOLLOW a comment on the same line still match (the opener test
        # anchors at line start).
        if echo "$same_line" | grep -qE '^[[:space:]]*(//|/\*|\*|#)'; then
          continue
        fi

        printf "❌ cadence-pressure pattern \"%s\" — %s:%s\n" "$pattern" "$file" "$match" >&2
        VIOLATIONS=$((VIOLATIONS + 1))
      done <<< "$matches"
    done < <(scannable_files "$path")
  done
done

if [[ "$VIOLATIONS" -gt 0 ]]; then
  printf "\n" >&2
  printf "FAIL: %d cadence-pressure violation(s). See docs/cadence-pressure-policy.md\n" "$VIOLATIONS" >&2
  printf "      To allow a specific match, place this marker on the same or\n" >&2
  printf "      preceding line:  cadence-pressure-guard:allow — <short reason>\n" >&2
  exit 1
fi

printf "PASS: no cadence-pressure patterns in operator-facing copy.\n"
exit 0
