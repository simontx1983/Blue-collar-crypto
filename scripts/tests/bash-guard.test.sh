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

# --- review round 4: a heredoc belongs to the command whose << opened it; substitutions run ---
# an unquoted heredoc is expanded by the shell before gh reads it
expect block "gh api graphql -F query=@- <<EOF
\$(cat mutation.graphql)
EOF"
expect block "gh api graphql --input - <<EOF
{\"query\":\"\`cat mutation.graphql\`\"}
EOF"
expect block "gh alias set ok - <<EOF
\$(cat alias.txt)
EOF"
expect block "curl -X POST https://api.github.com/graphql --data-binary @- <<EOF
\$(cat body.json)
EOF"
expect allow "gh api graphql --input - <<EOF
{\"query\":\"query { viewer { login } }\"}
EOF"
expect allow "gh api graphql -F query=@- <<EOF
query(\\\$o: String!) { repositoryOwner(login: \\\$o) { login } }
EOF"
# ...and the substitutions in it run, even when nothing reads the body
expect block "cat > notes.md <<EOF
\$(git push --force)
EOF"
expect allow "cat > notes.md <<'EOF'
\$(git push --force) is what we never run
EOF"
# a heredoc feeds only the command that opened it (or a plain cat piping it on)
expect block "gh api graphql -F query=@- <<'EOF'
query { viewer { login } }
EOF
cat approve.json | gh api graphql --input -"
expect block "cat approve.json | gh api graphql --input - ; cat > notes.md <<'EOF'
notes
EOF"
expect block "cat > notes.md <<'EOF' | gh api graphql --input -
{\"query\":\"query { viewer { login } }\"}
EOF"
expect block "sed s/query/mutation/ <<'EOF' | gh api graphql --input -
{\"query\":\"query { viewer { login } }\"}
EOF"
expect block "rev <<'EOF' | gh api graphql --input -
{\"query\":\"query { viewer { login } }\"}
EOF"
# a < redirect replaces the stdin a pipe or heredoc would give
expect block "cat <<'EOF' | gh api graphql --input - < approve.json
{\"query\":\"query { viewer { login } }\"}
EOF"
expect block "gh api graphql --input - <<'EOF' < approve.json
{\"query\":\"query { viewer { login } }\"}
EOF"
# command substitutions run, inside double quotes or not
expect block 'echo "$(git push --force)"'
expect block 'echo "`git push --force`"'
expect block 'x=$(git push --force)'
expect block 'gh api graphql -f query=$(cat q.graphql)'
expect block 'echo "$(echo "$(gh api -X DELETE repos/a/b/environments/production)")"'
expect block 'eval "git push --force"'
expect allow "echo '\$(git push --force)'"
# the usual commit and PR heredocs, with an apostrophe and parentheses in them
expect allow "git commit -m \"\$(cat <<'EOF'
fix: it's done (see the review)
EOF
)\""
expect allow "gh pr create --title x --body \"\$(cat <<'EOF'
## Summary
It's the round-4 fix (heredocs, substitutions).
EOF
)\""
# arithmetic: << is a shift there, not a heredoc that swallows the next lines
expect block 'echo $((1<<2))
git push --force'
expect allow 'echo $((1<<2))'
# ANSI-C quoting
expect block "echo \$'it\\'s'; git push --force"
expect allow "git commit -m \$'it\\'s fine'"
# <<- strips leading tabs from the body and from the closing delimiter
expect block "$(printf 'cat <<-EOF\n\tbody\n\tEOF\ngit push --force')"
expect allow "$(printf 'cat <<-EOF\n\tgit push --force\n\tEOF')"
# a plain variable inside a literal read query (a PR number in a loop) is checked as written;
# a command substitution, a variable where the operation type goes, or a mutation with variables is not
expect allow 'for n in 1 2; do gh api graphql -f query="{repository(owner:\"a\",name:\"b\"){pullRequest(number:$n){closingIssuesReferences{totalCount}}}}"; done'
expect allow 'gh api graphql -f query="query { node(id: \"$id\") { ... on IssueComment { isMinimized } } }"'
expect block 'gh api graphql -f query="$OP { viewer { login } }"'
expect block 'gh api graphql -f query="query { $(cat fields.txt) }"'
expect block 'gh api graphql -f query="mutation { $M(input:{}) { clientMutationId } }"'
expect block "gh api graphql --input - <<EOF
{\"query\":\"\$OP { viewer { login } }\"}
EOF"
expect allow "gh api graphql --input - <<EOF
{\"query\":\"query { repository(owner:\\\\\"a\\\\\",name:\\\\\"b\\\\\") { pullRequest(number: \$N) { title } } }\"}
EOF"
# a non-GET gh api whose endpoint has a variable where a protected path could go
expect block 'gh api -X DELETE "$EP"'
expect block 'gh api -X POST "$(echo repos/a/b/actions/runs/9/pending_deployments)" -f state=approved'
expect block 'gh api -X PUT repos/a/b/$REST'
expect block 'gh api -X PUT repos/a/b/$BR/protection'
expect block 'gh api -X POST repos/a/b/tags/protection -f pattern=v1'
expect block 'gh api -X PATCH repos/simontx1983/$r -f x=y'
expect block 'gh api -X PUT repos/a/$r/secrets/TOKEN -f encrypted_value=x'
expect allow 'gh api -X PUT repos/simontx1983/$r/vulnerability-alerts'
# variables set earlier in the same command are filled in (but not a prefix assignment)
expect block "EP='repos/a/b/environments/production'; gh api -X DELETE \"\$EP\""
expect block "export Q='mutation { approveDeployments(input:{}) { clientMutationId } }'; gh api graphql -f query=\"\$Q\""
expect allow "Q='query { viewer { login } }'; gh api graphql -f query=\"\$Q\""
expect allow 'R=repos/simontx1983/bcc-frontend/issues; gh api $R -f title=x'
expect allow "N=\$(gh pr list --json number -q '.[0].number'); gh api graphql -f query=\"{repository(owner:\\\"a\\\",name:\\\"b\\\"){pullRequest(number:\$N){title}}}\""
expect block 'X=$(cat q.graphql); gh api graphql -f query="$X"'
expect block 'R=repos/a/b/issues gh api -X POST $R -f title=x'
expect allow 'gh api "$EP"'
expect allow 'gh api -X POST repos/a/b/issues/$N/comments -f body=thanks'
expect allow 'gh api -X PATCH repos/simontx1983/bcc-frontend/pulls/$n -F body=@b.md'
expect allow 'gh api -X PATCH "repos/simontx1983/bcc-$d/pulls/${N[$d]}" -F body=@b.md'
expect allow 'gh api -X DELETE repos/$R/git/refs/heads/$b'
# Windows PowerShell's curl alias (Invoke-WebRequest) next to -Uri
expect block 'curl -Me Delete -Uri https://api.github.com/repos/a/b/environments/production'
expect block 'curl -Met Delete -Uri https://api.github.com/repos/a/b/environments/production'
# a parse failure blocks only commands shaped like the guarded ones
expect block 'git push --force "'
expect allow 'echo "it'

# --- review round 5 ---
D='gh api -X DELETE repos/a/b/environments/production'
# a case pattern's ) ends the pattern, not the $( ) around it
expect block "echo \$(case a in a) $D;; esac)"
expect block "echo \"\$(case a in a) $D;; esac)\""
expect block "echo \$(case a in (a) $D;; esac)"
expect block "echo \$(case a in a|b) $D;; esac)"
expect block "echo \$(case a in a) echo x;; b) $D;; esac)"
expect block "echo \$(case a
in a) $D;; esac)"
expect block "x=\$(case a in a) echo ok;; esac); $D"
expect allow 'case "$1" in start) echo go;; stop|halt) echo stop;; *) echo other;; esac'
expect allow 'r=$(case "$x" in a) echo 1;; *) echo 2;; esac); echo "$r"'
expect allow 'r=$(case "$x" in a) echo 1;; esac); git commit -m "$r"'
expect allow 'r=$(case "$x" in (a) echo 1;; esac); git commit -m "$r"'
expect block 'case $x in a) echo 1;; esac; git push --force'
# --- review round 6 ---
# a quoted or escaped esac is a plain pattern word, not the keyword that closes the case
expect block "echo \$(case a in \"esac\") $D;; esac)"
expect block "echo \$(case a in 'esac') $D;; esac)"
expect block "echo \$(case a in \\esac) $D;; esac)"
expect allow "x=\$(case esac in \"esac\") echo quoted;; esac); git commit -m \"\$x\""
# esac closes a case only where a command starts, not as an argument
expect block "echo \$(case a in a) echo esac;; b) $D;; esac)"
expect block "echo \$(case a in a) echo esac ;; b) $D;; esac)"
# in(a) with no space before the pattern's paren
expect block "echo \$(case a in(a) $D;; esac)"
expect allow 'r=$(case "$x" in(a) echo 1;; esac); git commit -m "$r"'
# A literal run or job ID permits normal reruns.
expect allow 'gh api -X POST "repos/example/project/actions/runs/123/rerun-failed-jobs"'
expect allow 'gh api -X POST "repos/example/project/actions/jobs/123/rerun"'
expect block 'gh api -X POST "repos/example/project/actions/runs/$RUN/rerun-failed-jobs"'
expect block 'gh api -X POST "repos/example/project/actions/jobs/$JOB/rerun"'
expect block 'gh api -X POST "repos/o/r/actions/runs/$RUN/pending_deployments" -f state=approved'
# An Actions item write requires a literal ID except for DELETE. The paths below
# are inert parser inputs with unresolved placeholders and no request payload.
for collection in runs jobs artifacts caches workflows; do
  expect block 'gh api -X POST "repos/example/project/actions/'"$collection"'/$ITEM_PATH"'
done
expect block 'bash scripts/run-logged.sh check -- gh api -X POST "repos/example/project/actions/runs/$ITEM_PATH"'
expect block 'gh api -X POST "repos/example/project/actions/runs/$RUN/rerun"'
expect block 'gh api -X POST "repos/example/project/actions/runs/$RUN/cancel"'
expect allow 'gh api -X POST "repos/example/project/actions/runs/123/rerun"'
expect allow 'gh api -X POST "repos/example/project/actions/runs/123/cancel"'
expect allow 'gh run rerun "$RUN"'
expect allow 'gh run cancel "$RUN"'
expect allow 'gh api "repos/example/project/actions/runs/$RUN"'
expect allow 'gh api -X HEAD "repos/example/project/actions/runs/$RUN"'
expect allow 'gh api -X DELETE "repos/example/project/actions/runs/$RUN"'
# runner long options that take the next word as their value
expect block "sudo --user root $D"
expect block 'watch --interval 5 git push --force'
expect block 'stdbuf --output L git push --force'
expect allow 'sudo --user root git status'
# arithmetic in $[ ] and in for/if (( )): << is a shift there
expect block "x=\$[1<<2]
$D"
expect block "for ((i=0; i<<2; i++)); do :; done
$D"
expect block "if ((1<<2)); then :; fi
$D"
expect allow 'echo $[1<<2]'
# function bodies, and prefixes that run the rest as a command
expect block "function f { $D; }; f"
expect block 'sudo -u root git push -f origin b'
expect allow 'sudo -u root git status'
expect block 'watch -n 5 git push --force'
expect block "watch -n 5 'git push --force'"
expect block 'stdbuf -oL git push --force'
expect block 'coproc git push -f'
expect block 'caffeinate -i git push -f'
# Runners leave the nested program visible with separate and attached short values.
# stdbuf has only value-taking short options, so test both of its value forms.
unresolved_write='gh api -X POST "$UNRESOLVED_ENDPOINT"'
expect block "sudo -u build-user $unresolved_write"
expect block "sudo -iu build-user $unresolved_write"
expect block "sudo -ubuildu $unresolved_write"
expect block "doas -nu build-user $unresolved_write"
expect block "watch -tn 5 $unresolved_write"
expect block "stdbuf -o L $unresolved_write"
expect block "stdbuf -oL $unresolved_write"
expect block "caffeinate -it 5 $unresolved_write"
expect allow 'sudo -i ls'
expect allow 'sudo -iu build-user ls'
expect allow 'sudo -ubuildu ls'
# branch protection's parts, and positional parameters, in a write's endpoint
expect block 'gh api -X PUT repos/o/$R/enforce_admins'
expect block 'gh api -X DELETE repos/a/b/branches/main/protection/required_signatures'
expect block 'gh api -X DELETE "$1"'
expect block "bash -c 'gh api -X DELETE \"repos/a/b/\$1\"' _ environments/production"
# "mutation" counts as an operation keyword only where one goes
expect allow "gh api graphql -f query=\"query { search(query:\\\"mutation testing\\\", type:ISSUE, first:\$N) { issueCount } }\""
expect block 'gh api graphql -f query="mutation { addComment(input:{subjectId:\"$ID\", body:\"x\"}) { clientMutationId } }"'
# <<\WORD is a quoted delimiter; cmd's %NAME% is an expansion
expect allow "cat > n.md <<\\EOF
\$(git push --force)
EOF"
expect block 'cmd /c gh api -X DELETE repos/a/b/%EP%'

# PowerShell tool commands, read with PowerShell's rules
expectps() { # expectps <block|allow> <command>
  local want="$1" cmd="$2" rc
  MSYS_NO_PATHCONV=1 node "$GUARD" --check-powershell "$cmd" >/dev/null 2>&1; rc=$?
  if { [[ "$want" == block && $rc -eq 2 ]] || [[ "$want" == allow && $rc -eq 0 ]]; }; then
    pass=$((pass + 1))
  else
    fail=$((fail + 1)); printf 'FAIL (powershell, %s, got exit %s): %s\n' "$want" "$rc" "$cmd"
  fi
}
expectps block '1..3 | ForEach-Object { git push --force }'
expectps block 'gh api -X POST "repos/example/project/actions/runs/$ITEM_PATH"'
expectps block 'gh api -X POST "repos/example/project/actions/runs/$RUN/rerun"'
expectps allow 'gh api -X POST "repos/example/project/actions/runs/123/rerun"'
expectps block 'Write-Output (git push --force)'
expectps block 'Write-Output "$(git push --force)"'
expectps block 'iex "git push --force"'
expectps block "Invoke-Expression -Command 'gh api -X DELETE repos/a/b/environments/production'"
expectps block 'curl -Me Delete https://api.github.com/repos/a/b/environments/production'
expectps block 'wget -Method Delete https://api.github.com/repos/a/b/environments/production'
expectps block 'curl.exe -X DELETE https://api.github.com/repos/a/b/environments/production'
expectps allow 'curl.exe -s https://api.github.com/repos/a/b/environments'
expectps block 'irm -Method Post -Uri https://api.github.com/graphql -Body (Get-Content q.json -Raw)'
expectps block 'gh api graphql -f query=$q'
expectps block '<# note #> git push --force'
expectps block 'git commit -m "x" ; git push --force origin b'
expectps allow 'git commit -m "line one`nline two, it`"s fine"'
expectps allow "git commit -m 'it''s fine'"
expectps allow "@'
fix: it's done, and we never use --no-verify
'@ | git commit -F -"
expectps allow 'git -C "C:\repo\" status'
expectps allow 'Push-Location ..; git status; Pop-Location'
expectps allow 'Invoke-RestMethod -Uri https://api.github.com/repos/a/b/environments'
expectps block "\$Ep = 'repos/a/b/environments/production'; gh api -X DELETE \$ep"
expectps allow "\$r = 'repos/a/b/issues'; gh api \$R -f title=x"

# nesting is memoised, capped at 8 levels, and fails closed past the cap
s='gh api -X DELETE repos/a/b/environments/production'
for _ in 1 2 3; do s="bash -c $(printf %q "$s")"; done
expect block "$s"
s='echo hi'; for _ in 1 2 3; do s="bash -c $(printf %q "$s")"; done
expect allow "$s"
s='echo hi'; for _ in $(seq 10); do s="bash -c $(printf %q "$s")"; done
expect block "$s"
start=$SECONDS
deep="$(printf 'powershell %.0s' $(seq 40))\"gh api -X DELETE repos/a/b/environments/production\""
expect block "$deep"
expect block "$(printf 'powershell -c %.0s' $(seq 20))\"Get-Date\""
expect allow "$(printf 'powershell %.0s' $(seq 3))\"Get-Date\""
expect block "$(printf 'powershell %.0s' $(seq 40))\"Get-Date\""
# wide as well as deep: allowed within the evaluation budget only because results are memoised
expect allow "$(for _ in $(seq 8); do printf 'powershell x x x x x x x x x x '; done)Get-Date"
expect block "echo $(printf '$(%.0s' $(seq 200))x$(printf ')%.0s' $(seq 200))"
reasons=$(MSYS_NO_PATHCONV=1 node "$GUARD" --check "$deep" 2>&1 >/dev/null)
elapsed=$((SECONDS - start))
if [[ $elapsed -le 10 && ${#reasons} -le 4000 && "$reasons" != *"internal error"* ]]; then pass=$((pass + 1)); else
  fail=$((fail + 1)); echo "FAIL: nested PowerShell took ${elapsed}s and wrote ${#reasons} bytes: ${reasons:0:120}"; fi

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

# hook mode: tool_name PowerShell selects PowerShell's rules (curl is Invoke-WebRequest there)
hook() { # hook <tool> <command> [env...]: prints the exit code
  local tool="$1" cmd="$2"; shift 2
  node -e 'process.stdout.write(JSON.stringify({tool_name:process.argv[1],tool_input:{command:process.argv[2]}}))' "$tool" "$cmd" \
    | env "$@" node "$GUARD" >/dev/null 2>&1
  echo $?
}
[[ $(hook PowerShell 'curl -Me Delete https://api.github.com/repos/a/b/environments/production') -eq 2 ]] \
  && pass=$((pass + 1)) || { fail=$((fail + 1)); echo "FAIL: PowerShell tool curl alias not read as Invoke-WebRequest"; }
[[ $(hook Bash 'curl -Me Delete https://api.github.com/repos/a/b/environments/production') -eq 0 ]] \
  && pass=$((pass + 1)) || { fail=$((fail + 1)); echo "FAIL: Bash tool curl read as Invoke-WebRequest"; }

# an internal error blocks only commands shaped like the guarded ones
for c in 'git push origin b' 'git commit -m "pushed"' 'gh api repos/a/b/environments' 'curl https://api.github.com/x' 'powershell -enc AAAA'; do
  [[ $(hook Bash "$c" BASH_GUARD_TEST_THROW=1) -eq 2 ]] && pass=$((pass + 1)) || { fail=$((fail + 1)); echo "FAIL: internal error let through: $c"; }
done
for c in 'git status' 'Push-Location ..' 'ls -la' 'gh pr view 5' 'echo pushed'; do
  [[ $(hook Bash "$c" BASH_GUARD_TEST_THROW=1) -eq 0 ]] && pass=$((pass + 1)) || { fail=$((fail + 1)); echo "FAIL: internal error blocked an ordinary command: $c"; }
done
rm -rf "$tmp"

echo "bash-guard: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
