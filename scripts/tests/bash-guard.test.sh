#!/usr/bin/env bash
#
# Regression harness for .claude/hooks/bash-guard.mjs (the Bash PreToolUse hook).
#
# The guard must block exact verification bypasses (--no-verify, commit -n,
# hooksPath overrides, --no-gpg-sign, force pushes, gh pr merge --admin,
# protection writes) and must NOT block commands that merely mention those
# words in a quoted message, a heredoc body or a grep pattern. A guard that
# blocks legitimate work gets switched off, so the allow cases matter as much
# as the block cases.

set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
GUARD=".claude/hooks/bash-guard.mjs"
pass=0; fail=0

expect() { # expect <block|allow> <command>
  local want="$1" cmd="$2" rc
  # MSYS_NO_PATHCONV: stop Git Bash on Windows rewriting a leading /usr/bin/... argument.
  MSYS_NO_PATHCONV=1 node "$GUARD" --check "$cmd" >/dev/null 2>&1; rc=$?
  if { [[ "$want" == block && $rc -eq 2 ]] || [[ "$want" == allow && $rc -eq 0 ]]; }; then
    pass=$((pass + 1))
  else
    fail=$((fail + 1)); printf 'FAIL (%s, got exit %s): %s\n' "$want" "$rc" "$cmd"
  fi
}

# --- must block ---
expect block 'git commit --no-verify -m "x"'
expect block 'git commit -n -m "x"'
expect block 'git commit -anm "x"'
expect block 'git commit -m "x" --no-verify'
expect block 'FOO=1 git commit --no-verify -m x'
expect block 'cd repo && git commit --no-verify -m x'
expect block 'git -c core.hooksPath=/dev/null commit -m x'
expect block 'git -C ../repo commit --no-verify -m x'
expect block 'git commit --no-gpg-sign -m x'
expect block 'git merge --no-verify feature'
expect block 'git rebase --no-verify main'
expect block 'git pull --no-verify'
expect block 'git push --no-verify origin b'
expect block 'git push --force'
expect block 'git push -f origin b'
expect block 'git push -uf origin b'
expect block 'git push --force-with-lease origin b'
expect block 'git push --force-with-lease=b:abc123 origin b'
expect block 'git push --mirror origin'
expect block 'git push origin +b'
expect block 'git.exe push --force'
expect block '/usr/bin/git push -f'
expect block 'echo ok; git push --force'
expect block 'bash -c "git push --force"'
expect block 'gh pr merge 5 --admin --merge'
expect block 'gh api -X PUT repos/a/b/branches/main/protection'
expect block 'gh api --method DELETE repos/a/b/branches/main/protection'
expect block 'gh api repos/a/b/rulesets -f name=x'
expect block 'gh api -XPATCH repos/a/b/rulesets/7'

# --- must allow ---
expect allow 'git commit -m "docs: never use --no-verify"'
expect allow 'git commit -am "x"'
expect allow 'git commit -m "-n is not a flag here"'
expect allow 'git commit -F msg.txt'
expect allow "git commit -F - <<'EOF'
chore: explain why git push --force and --no-verify are banned
EOF"
expect allow 'git push origin b'
expect allow 'git push -u origin b'
expect allow 'git push origin :old-branch-name-is-not-force'
expect allow 'git log --oneline -n 5'
expect allow 'git fetch origin --force'
expect allow 'echo "git push --force"'
expect allow 'grep -rn -- "--no-verify" docs/'
expect allow 'gh pr merge 12 --merge --match-head-commit abc'
expect allow 'gh api repos/a/b/branches/main/protection'
expect allow 'gh api repos/a/b/rulesets'
expect allow 'gh pr view 5 --json state'
expect allow 'npm test 2>&1'
expect allow 'echo "unbalanced'

# --- hook (JSON stdin) mode, and the report-only rule ---
tmp="$(mktemp -d)"
json='{"tool_name":"Bash","tool_input":{"command":"git push --force"}}'
printf '%s' "$json" | BCC_AGENT_LOG_DIR="$tmp" node "$GUARD" >/dev/null 2>&1
[[ $? -eq 2 ]] && pass=$((pass + 1)) || { fail=$((fail + 1)); echo "FAIL: JSON mode did not block"; }

json='{"tool_name":"Bash","tool_input":{"command":"vendor/bin/phpunit tests/Unit 2>&1 | tail -20"}}'
printf '%s' "$json" | BCC_AGENT_LOG_DIR="$tmp" node "$GUARD" >/dev/null 2>&1; rc=$?
if [[ $rc -eq 0 ]] && grep -q '"masked-exit-code"' "$tmp/hook-reports/masked-exit-code.jsonl" 2>/dev/null \
   && ! grep -q 'tests/Unit' "$tmp/hook-reports/masked-exit-code.jsonl"; then
  pass=$((pass + 1))
else
  fail=$((fail + 1)); echo "FAIL: masked-exit report not written, or it blocked, or it stored the command text"
fi

json='{"tool_name":"Bash","tool_input":{"command":"set -o pipefail; npx vitest run | tail -5"}}'
before=$(wc -l < "$tmp/hook-reports/masked-exit-code.jsonl" 2>/dev/null || echo 0)
printf '%s' "$json" | BCC_AGENT_LOG_DIR="$tmp" node "$GUARD" >/dev/null 2>&1
after=$(wc -l < "$tmp/hook-reports/masked-exit-code.jsonl" 2>/dev/null || echo 0)
[[ "$before" -eq "$after" ]] && pass=$((pass + 1)) || { fail=$((fail + 1)); echo "FAIL: pipefail pipeline was reported"; }

printf 'not json' | node "$GUARD" >/dev/null 2>&1
[[ $? -eq 0 ]] && pass=$((pass + 1)) || { fail=$((fail + 1)); echo "FAIL: unreadable hook input blocked"; }
rm -rf "$tmp"

echo "bash-guard: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
