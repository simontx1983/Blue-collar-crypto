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
expect block 'gh api -X POST repos/a/b/actions/runs/9/pending_deployments -f state=approved'
expect block 'gh api repos/a/b/actions/runs/9/pending_deployments -F "environment_ids[]=1" -f state=approved -f comment=ok'
expect block 'gh api --method POST /repos/a/b/actions/runs/9/pending_deployments --input approve.json'
expect block 'gh api -X PUT repos/a/b/environments/production --input rules.json'
expect block 'gh api -X DELETE repos/a/b/environments/production'
expect block 'gh api -X POST repos/a/b/environments/production/deployment-branch-policies -f name=main'
expect block 'bash -c "gh api -X POST repos/a/b/actions/runs/9/pending_deployments -f state=approved"'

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
expect allow 'gh api repos/a/b/actions/runs/9/pending_deployments'
expect allow 'gh api repos/a/b/environments'
expect allow 'gh api repos/a/b/environments/production --jq .protection_rules'
expect allow 'gh run view 9 --json status'
expect allow 'gh pr view 5 --json state'
expect allow 'npm test 2>&1'
expect allow 'echo "unbalanced'

# --- review round 1: spellings that used to get through ---
expect block 'gh -R a/b pr merge 5 --admin'
expect block 'gh --repo a/b pr merge 5 --admin --merge'
expect block 'gh pr merge 5 --admin=true'
expect block 'bash -lc "git push -f origin b"'
expect block 'sh -ec "git commit --no-verify -m x"'
expect block 'git commit --no-veri -m x'
expect block 'git push --force-w origin b'

# --- the owner's writes through other shapes (review round 1 of the deploy gate) ---
# attached / clustered short flags, as gh's parser accepts them
expect block 'gh api repos/a/b/actions/runs/9/pending_deployments -fstate=approved'
expect block 'gh api repos/a/b/actions/runs/9/pending_deployments -Fenvironment_ids[]=1'
expect block 'gh api -X=DELETE repos/a/b/environments/production'
expect block 'gh api -iXPOST repos/a/b/actions/runs/9/pending_deployments'
expect block 'gh api -X=PUT repos/a/b/branches/main/protection'
# GraphQL mutations: inline, from a query file, on stdin
expect block "gh api graphql -f query='mutation { approveDeployments(input:{workflowRunId:\"r\", environmentIds:[\"e\"], comment:\"ok\"}) { clientMutationId } }'"
expect block "gh api graphql -f query='mutation { deleteBranchProtectionRule(input:{branchProtectionRuleId:\"x\"}) { clientMutationId } }'"
qdir="$(mktemp -d)"; qfile="$qdir/approve.graphql"
printf 'mutation { rejectDeployments(input:{}) { clientMutationId } }' > "$qfile"
expect block "gh api graphql -F query=@$qfile"
printf 'query { viewer { login } }' > "$qfile"
expect allow "gh api graphql -F query=@$qfile"
expect block "gh api graphql -F query=@$qdir/does-not-exist.graphql"
rm -rf "$qdir"
expect block "gh api graphql --input - <<'EOF'
{\"query\":\"mutation { updateEnvironment(input:{}) { clientMutationId } }\"}
EOF"
# wrappers
expect block 'cmd /c gh api -X DELETE repos/a/b/environments/production'
expect block 'powershell -Command "gh api -X DELETE repos/a/b/environments/production"'
expect block 'pwsh -c "gh api -X POST repos/a/b/actions/runs/9/pending_deployments -f state=approved"'
enc="$(printf 'gh api -X DELETE repos/a/b/environments/production' | iconv -f UTF-8 -t UTF-16LE | base64 | tr -d '\n')"
expect block "powershell -EncodedCommand $enc"
expect block "gh alias set ok 'api -X POST repos/a/b/actions/runs/9/pending_deployments -f state=approved'"
# other HTTP clients against the GitHub API
expect block 'curl -X POST https://api.github.com/repos/a/b/environments/production'
expect block 'curl -d @approve.json https://api.github.com/repos/a/b/actions/runs/9/pending_deployments'
expect block 'wget --method=PUT https://api.github.com/repos/a/b/environments/production'
expect block 'Invoke-RestMethod -Method Post -Uri https://api.github.com/repos/a/b/actions/runs/9/pending_deployments -Body $b'
expect block 'iwr -Method DELETE https://api.github.com/repos/a/b/environments/production'
# ...and their reads stay allowed
expect allow 'gh api graphql -f query="query { viewer { login } }"'
expect allow 'gh api -X GET repos/a/b/environments -f per_page=100'
expect allow 'curl https://api.github.com/repos/a/b/environments'
expect allow 'curl -s -d x https://example.com/form'
expect allow 'gh alias list'
expect allow 'powershell -Command "gh pr view 5 --json state"'
expect allow 'cmd /c echo hello'
expect allow 'git commit -m "docs: agents never call approveDeployments"'
expect allow 'gh run cancel 9'

# --- review round 2 of the deploy gate ---
# only the query a GraphQL call actually sends counts; text that merely mentions one does not
expect allow 'git commit -m "test: gh api graphql with approveDeployments is blocked"'
expect allow 'gh pr comment 5 -b "the hook now blocks gh api graphql approveDeployments"'
expect allow 'rg -n "approveDeployments|api graphql" .claude/hooks'
expect allow "node .claude/hooks/bash-guard.mjs --check 'gh api graphql -f query=\"mutation { approveDeployments(input:{}) { clientMutationId } }\"'"
expect allow "git commit -F - <<'EOF'
test: cover gh api graphql approveDeployments shapes
EOF"
# a query on stdin: checked when a heredoc feeds it, blocked when the hook can't see it
expect block "gh api --input - graphql <<'EOF'
{\"query\":\"mutation { approveDeployments(input:{}) { clientMutationId } }\"}
EOF"
expect block "gh api -H 'Accept: application/json' graphql --input - <<'EOF'
{\"query\":\"mutation { deleteEnvironment(input:{}) { clientMutationId } }\"}
EOF"
expect allow "gh api graphql --input - <<'EOF'
{\"query\":\"query { viewer { login } }\"}
EOF"
expect allow "gh api graphql -F query=@- <<'EOF'
query { viewer { login } }
EOF"
expect block 'cat body.json | gh api graphql --input -'
expect block 'gh api graphql --input - < body.json'
expect block 'gh api graphql -f query="$(cat body.graphql)"'
expect allow 'gh api graphql -f query="query { viewer { login } }" -F owner=$OWNER -F name="$REPO"'
# relative query files resolve against the command's working directory (and an earlier cd)
rdir="$(mktemp -d)"; printf 'query { viewer { login } }' > "$rdir/read.graphql"; printf 'mutation { rejectDeployments(input:{}) { clientMutationId } }' > "$rdir/write.graphql"
expect allow "cd $rdir && gh api graphql -F query=@read.graphql"
expect block "cd $rdir && gh api graphql -F query=@write.graphql"
expect block "cd $rdir && gh api graphql -F query=@missing.graphql"
rm -rf "$rdir"
# a Git Bash /c/... path (Windows) or a plain absolute path (Linux) to a readable query file
printf 'query { viewer { login } }' > "$PWD/.bash-guard-read.graphql"
expect allow "gh api graphql -F \"query=@$PWD/.bash-guard-read.graphql\""
rm -f "$PWD/.bash-guard-read.graphql"
# curl clusters, curl to the GraphQL endpoint, wget with a separate value
expect block 'curl -sSX DELETE https://api.github.com/repos/a/b/environments/production'
expect block 'curl -sX PUT https://api.github.com/repos/a/b/environments/production'
expect block 'curl -sd @x.json https://api.github.com/repos/a/b/actions/runs/9/pending_deployments'
expect block "curl -sS https://api.github.com/graphql -d '{\"query\":\"mutation { approveDeployments(input:{}) { clientMutationId } }\"}'"
expect block 'curl -sS https://api.github.com/graphql -d @-'
expect block 'wget --method DELETE https://api.github.com/repos/a/b/environments/production'
expect allow 'curl -sS https://api.github.com/repos/a/b/environments'
expect allow 'curl -sSG -d per_page=100 https://api.github.com/repos/a/b/environments'
expect allow 'curl -in https://api.github.com/repos/a/b/environments'
expect allow "curl -sS https://api.github.com/graphql -d '{\"query\":\"query { viewer { login } }\"}'"
# PowerShell spellings, and Windows PowerShell's curl/wget aliases of Invoke-WebRequest
expect block 'Invoke-RestMethod -Method:Delete -Uri https://api.github.com/repos/a/b/environments/production'
expect block 'iwr -Me Delete -Ur https://api.github.com/repos/a/b/environments/production'
expect block 'curl -Method Delete -Uri https://api.github.com/repos/a/b/environments/production'
expect block 'powershell "gh api -X POST repos/a/b/actions/runs/9/pending_deployments -f state=approved"'
expect block 'powershell -Com "gh api -X DELETE repos/a/b/environments/production"'
expect block 'powershell -NoProfile -ExecutionPolicy Bypass -Command "gh api -X DELETE repos/a/b/environments/production"'
expect allow 'Invoke-RestMethod -Uri https://api.github.com/repos/a/b/environments'
expect allow 'powershell "Get-ChildItem"'
expect allow 'pwsh ./scripts/x.ps1'
# gh alias set NAME - (expansion on stdin)
expect block "gh alias set ok - <<'EOF'
api -X DELETE repos/a/b/environments/production
EOF"
expect block 'gh alias set ok -'
expect allow "gh alias set co 'pr checkout'"

# --- review round 3: regressions found against main, and the rest ---
# PowerShell host parameters with values never hide the command
expect block 'powershell -Exec Bypass -Command "gh api -X POST repos/a/b/actions/runs/9/pending_deployments -f state=approved"'
expect block 'powershell -exec bypass -c "gh api -X DELETE repos/a/b/environments/production"'
expect block 'powershell -WindowStyle Hidden -NoProfile -Command "gh api -X DELETE repos/a/b/environments/production"'
expect allow 'powershell -Exec Bypass -Command "gh pr view 5 --json state"'
expect allow 'pwsh -NoProfile -File ./scripts/x.ps1'
# a real curl option cluster is not a PowerShell parameter, and never swallows the URL
expect block 'curl -inf https://api.github.com/repos/a/b/environments/production -X DELETE'
expect block 'curl -sSf https://api.github.com/repos/a/b/environments/production -X DELETE'
expect allow 'curl -inf https://api.github.com/repos/a/b/environments'
# single-quoted (and escaped) $ is not a shell expansion: gh's own --paginate idiom is a read
expect allow "gh api graphql --paginate -f query='query(\$endCursor: String) { viewer { repositories(first: 100, after: \$endCursor) { nodes { name } pageInfo { hasNextPage endCursor } } } }'"
expect allow "gh api graphql -F owner=x -f query='query(\$owner: String!) { repositoryOwner(login: \$owner) { login } }'"
expect allow 'gh api graphql -f query="query(\$owner: String!) { repositoryOwner(login: \$owner) { login } }" -F owner=x'
expect block 'gh api graphql -f query="$QUERY"'
expect block "bash -c 'gh api -X DELETE repos/a/b/environments/production'"
expect block "bash -c 'echo \$(gh api -X DELETE repos/a/b/environments/production)'"
expect block "bash -c 'echo \`gh api -X DELETE repos/a/b/environments/production\`'"
# a heredoc feeds only the command on the line that opened it
expect block "cat > graphql-notes.md <<'EOF'
notes about gh api graphql
EOF
cat approve.json | gh api graphql --input -"
expect block "cat > graphql-notes.md <<'EOF'
notes
EOF
gh api graphql --input - < approve.json"
expect allow "cat <<'EOF' | gh api graphql --input -
{\"query\":\"query { viewer { login } }\"}
EOF"
expect block "cat <<'EOF' | gh api graphql --input -
{\"query\":\"mutation { approveDeployments(input:{}) { clientMutationId } }\"}
EOF"
# /dev/stdin and friends are stdin, not a readable empty file
expect block 'gh api graphql --input /dev/stdin'
expect block 'gh api graphql -F query=@/dev/fd/0'
# PowerShell 7 -CustomMethod
expect block 'Invoke-RestMethod -CustomMethod DELETE -Uri https://api.github.com/repos/a/b/environments/production'
expect allow 'Invoke-RestMethod -CustomMethod GET -Uri https://api.github.com/repos/a/b/environments'
expect block 'git push --mirr origin'
expect block 'git config core.hooksPath /tmp/nohooks'
expect block 'git config --local core.hookspath .nohooks'
expect block 'env -i git push --force'
expect block 'env -u FOO GIT_X=1 git push -f'
expect block 'timeout 60 git push -f origin b'
expect block 'nice -n 5 git commit --no-verify -m x'
# PowerShell-shaped commands (the hook also runs for the PowerShell tool)
expect block 'cd C:\repo; git push --force origin b'
expect block 'git commit --no-verify -m "x"; if ($?) { git push }'

expect block 'bash scripts/run-logged.sh x -- git push --force'
expect block './scripts/run-logged.sh x -- git commit --no-verify -m y'
expect allow 'bash scripts/run-logged.sh phpunit -- vendor/bin/phpunit --filter RankTest'
expect allow 'gh pr merge 5 --admin=false --merge'
expect allow 'git config core.hooksPath'
expect allow 'git config --unset core.hooksPath'
expect allow 'git config --get core.hooksPath'
expect allow "git commit -F - <<\\EOF
docs: we never use --no-verify or git push --force
EOF"
expect allow "git commit -F - <<'END-OF-MSG'
docs: --no-verify and --force-with-lease are banned
END-OF-MSG"
expect allow "@'
fix: never use --no-verify
'@ | git commit -F -"
expect allow 'Write-Output "git push --force is banned"'
expect allow 'git log --oneline -n 5; git status --short'
expect allow 'git push --follow-tags origin b'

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
