#!/usr/bin/env bash
#
# Regression harness for .claude/hooks/session-state.mjs (the read-only
# SessionStart / PreCompact hook that hands an agent its ledger line, the
# coordinator and prod lines and the HOLD marker instead of having it re-read
# the shared files).
#
# It must: on SessionStart print the documented JSON with the HOLD state, the
# caller's own ledger line (only when BCC_AGENT_NAME names one; never a guess),
# the ledger's top bullets and the Prod and Coordination bullets of MEMORY.md,
# staying under the 10,000-char hook cap with the own line kept first; on
# PreCompact print plain-text instructions; print nothing for other events, bad
# input, the off switch or a missing memory folder (HOLD aside); never write.
# Pure bash + node; no network.

set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
HOOK=".claude/hooks/session-state.mjs"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
mem="$tmp/memory"; mkdir -p "$mem" "$tmp/project/.claude/state"
export BCC_MEMORY_DIR="$mem" BCC_HOLD_FILE="$tmp/project/.claude/state/HOLD" CLAUDE_PROJECT_DIR="$tmp/project"
unset BCC_AGENT_NAME BCC_STATE_HOOK
pass=0; fail=0
ok()  { pass=$((pass + 1)); }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }

cat > "$mem/LEDGERS.md" <<'EOF'
# Agent ledgers (owners update their OWN line)

Intro paragraph, not a bullet.

- ⛔ FREEZE line: all agents stop (owner, 12-08)
- 🧭 COORDINATOR = "main agent 2" since 12-09
  - nested detail of the coordinator line
- phillip [8a8370] (Fable) · 2026-12-09: research complete; PR #517 open
- Review Agent 2 · reviewing #517
- ops · hosting move
EOF
cat > "$mem/MEMORY.md" <<'EOF'
# Index
## Rules
- rule one
## Prod
- PROD 12-09 22:38Z: core 9a0cfe61 / search a9c563cc / trust 2dc27eb5
- older release line
## Coordination
- HOSTING MOVE DONE, FREEZE LIFTED 12-09
- second coordination line
## Product
- product line
EOF

event() { printf '{"session_id":"t","cwd":"%s","hook_event_name":"%s","source":"%s","trigger":"%s"}' "$tmp/project" "$1" "${2:-}" "${3:-}"; }
run_hook() { node "$HOOK" 2>"$tmp/stderr"; }
field() { node -e 'const o = JSON.parse(process.argv[1]); const v = eval(process.argv[2]); process.stdout.write(typeof v === "string" ? v : JSON.stringify(v));' "$1" "$2"; }

# 1. SessionStart without a name: HOLD none, top bullets, prod, coordination, no guessed identity
out="$(event SessionStart compact | run_hook)"; rc=$?
[[ $rc -eq 0 && -n "$out" ]] && ok || bad "SessionStart must produce output (rc=$rc)"
[[ "$(field "$out" 'o.hookSpecificOutput.hookEventName')" == "SessionStart" ]] && ok || bad "hookEventName"
ctx="$(field "$out" 'o.hookSpecificOutput.additionalContext')"
grep -q '^\[session-state\] source=compact' <<<"$ctx" && ok || bad "header with source"
grep -q '^HOLD: none$' <<<"$ctx" && ok || bad "HOLD none"
grep -q 'BCC_AGENT_NAME is not set' <<<"$ctx" && ok || bad "must say no identity is known"
grep -q 'phillip \[8a8370\]' <<<"$ctx" && bad "must not show another agent's line without a name" || ok
grep -q 'FREEZE line' <<<"$ctx" && grep -q 'COORDINATOR = "main agent 2"' <<<"$ctx" && ok || bad "ledger top bullets"
grep -q 'nested detail of the coordinator line' <<<"$ctx" && ok || bad "continuation lines of a top bullet are kept"
grep -q 'Review Agent 2 · reviewing' <<<"$ctx" && bad "only the top two ledger bullets belong in the block" || ok
grep -q 'PROD 12-09 22:38Z: core 9a0cfe61' <<<"$ctx" && ok || bad "prod bullet"
grep -q 'older release line' <<<"$ctx" && bad "only the first Prod bullet" || ok
grep -q 'HOSTING MOVE DONE' <<<"$ctx" && ok || bad "coordination bullet"
grep -q 'product line\|rule one' <<<"$ctx" && bad "other MEMORY.md sections must not leak in" || ok
grep -q 'about 300K context' <<<"$ctx" && ok || bad "300K rule reminder"

# 2. with a name (case-insensitive match on the bullet start): own line present, whole
out="$(event SessionStart resume | BCC_AGENT_NAME="Phillip" run_hook)"
ctx="$(field "$out" 'o.hookSpecificOutput.additionalContext')"
grep -q '^Own ledger line (LEDGERS.md' <<<"$ctx" && grep -q 'phillip \[8a8370\] (Fable) · 2026-12-09: research complete; PR #517 open' <<<"$ctx" && ok || bad "own line missing"
out="$(event SessionStart startup | BCC_AGENT_NAME="nobody here" run_hook)"
grep -q 'none found for "nobody here"' <<<"$(field "$out" 'o.hookSpecificOutput.additionalContext')" && ok || bad "unknown name must be reported, not guessed"

# 3. HOLD present: first non-empty line, or "present" for an empty file
printf '\n\nFREEZE: release in flight (owner)\n' > "$BCC_HOLD_FILE"
out="$(event SessionStart compact | run_hook)"; grep -q '^HOLD: FREEZE: release in flight (owner)$' <<<"$(field "$out" 'o.hookSpecificOutput.additionalContext')" && ok || bad "HOLD text"
: > "$BCC_HOLD_FILE"
out="$(event SessionStart compact | run_hook)"; grep -q '^HOLD: present$' <<<"$(field "$out" 'o.hookSpecificOutput.additionalContext')" && ok || bad "empty HOLD must read present"
rm -f "$BCC_HOLD_FILE"

# 4. cap: a huge own line and huge bullets stay under 10,000 chars, own line kept first
big="$(head -c 6000 /dev/zero | tr '\0' o)"
{ echo "- ⛔ FREEZE $(head -c 4000 /dev/zero | tr '\0' f)"; echo "- 🧭 COORD $(head -c 4000 /dev/zero | tr '\0' c)"; echo "- bigagent · START ${big} END"; } > "$mem/LEDGERS.md"
out="$(event SessionStart compact | BCC_AGENT_NAME=bigagent run_hook)"
ctx="$(field "$out" 'o.hookSpecificOutput.additionalContext')"
[[ ${#ctx} -le 10000 ]] && ok || bad "additionalContext over the cap: ${#ctx}"
grep -q "START ${big} END" <<<"$ctx" && ok || bad "own line must be kept whole before other blocks are cut"
grep -q '\[cut\]' <<<"$ctx" && ok || bad "other blocks must be cut with a marker"

# 5. PreCompact: plain text instructions, not JSON
out="$(event PreCompact '' auto | run_hook)"
grep -q '^\[session-state\] compaction (auto)' <<<"$out" && ok || bad "PreCompact header"
grep -q 'head SHA as last PRINTED' <<<"$out" && grep -q 'exact next action' <<<"$out" && ok || bad "PreCompact must name the Handoff fields"
grep -q 'hookSpecificOutput' <<<"$out" && bad "PreCompact output must be plain text" || ok

# 5b. default memory folder: ~/.claude/projects/<slug>/memory, slug = project path with non-alphanumerics as "-",
#     matched case-insensitively (Claude Code may lower-case a Windows drive letter)
slug="$(node -p 'process.env.CLAUDE_PROJECT_DIR.replace(/[^A-Za-z0-9]/g, "-")')"   # as node sees the path (Git Bash converts it)
upper="$(printf '%s' "$slug" | sed 's/\([a-z]\)/\U\1/')"   # first lower-case letter upper-cased: same slug, different case
[[ "$upper" != "$slug" ]] || upper="$(printf '%s' "$slug" | sed 's/\([A-Z]\)/\L\1/')"
mkdir -p "$tmp/home/.claude/projects/$upper/memory"
printf -- '- top bullet\n- defaultagent · found through the default folder\n' > "$tmp/home/.claude/projects/$upper/memory/LEDGERS.md"
out="$(event SessionStart startup | env -u BCC_MEMORY_DIR HOME="$tmp/home" USERPROFILE="$tmp/home" BCC_AGENT_NAME=defaultagent node "$HOOK" 2>/dev/null)"
grep -q 'found through the default folder' <<<"$(field "$out" 'o.hookSpecificOutput.additionalContext')" && ok || bad "default memory folder not resolved (slug $slug, folder $upper)"

# 6. nothing for other events, bad input, the off switch; HOLD still shown when the memory folder is missing
out="$(event PostToolUse | run_hook)"; [[ -z "$out" ]] && ok || bad "other events must print nothing"
out="$(printf 'not json' | run_hook)"; rc=$?; [[ $rc -eq 0 && -z "$out" ]] && ok || bad "bad input must exit 0 silently"
out="$(event SessionStart compact | BCC_STATE_HOOK=0 run_hook)"; [[ -z "$out" ]] && ok || bad "off switch"
echo "HOLD by owner" > "$BCC_HOLD_FILE"
out="$(event SessionStart compact | BCC_MEMORY_DIR="$tmp/missing" BCC_AGENT_NAME=x run_hook)"
ctx="$(field "$out" 'o.hookSpecificOutput.additionalContext')"
grep -q '^HOLD: HOLD by owner$' <<<"$ctx" && grep -q 'file not found' <<<"$ctx" && ok || bad "missing memory folder: HOLD shown, ledger absence stated"
rm -f "$BCC_HOLD_FILE"
[[ -z "$(find "$tmp" -newer "$HOOK" -type f -name '*.log' 2>/dev/null)" ]] && ok || bad "the hook must not write files"

echo "session-state: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
