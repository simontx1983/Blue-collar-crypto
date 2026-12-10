#!/usr/bin/env bash
# Regression cases for scripts/agent/pr-status.sh (+ pr-status.php): one call
# that reports a PR's merge-gate facts. Runs against a fake gh and a fake
# review-record-check (fixtures/agent); no network, no token.
#
# Cases: a ready PR prints every fact and ready=yes; each precondition broken
# one at a time flips ready=no with the fact that says why (draft, missing scan
# report, closing keyword, FE trailer, failing check, pending check, stale CI
# base, record check FAIL, HOLD file, no checks at all); a gh failure exits 2
# and never prints ready=yes; the Handoff SHA comparison works for a 7-char SHA.
set -u
cd "$(dirname "$0")/../../.."
pass=0; fail=0
ok()  { pass=$((pass+1)); }
bad() { fail=$((fail+1)); echo "FAIL: $1"; }
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
fx="$tmp/fx"; mkdir -p "$fx"
# Paths handed to PHP's proc_open must be native (C:/...) and quoted on
# Windows: MSYS converts arguments, not the inside of a command string.
np() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
export BCC_GH_CMD="php \"$(np "$PWD/scripts/tests/fixtures/agent/fake-gh.php")\""
export FAKE_GH_DIR="$(np "$fx")"
export BCC_RRC_CMD="bash \"$(np "$PWD/scripts/tests/fixtures/agent/fake-rrc.sh")\""
export FAKE_RRC_MODE=pass
export FAKE_RRC_ARGS_FILE="$tmp/rrc-args"
export BCC_AGENT_LOG_DIR="$tmp/logs"
HEAD="abc1234abc1234abc1234abc1234abc1234abc12"
MAIN="fedcba9876543210fedcba9876543210fedcba98"
run() { bash scripts/agent/pr-status.sh --repo bcc-frontend --pr 7 --hold-file "$tmp/HOLD" "$@" 2>"$tmp/err"; }
has() { grep -qxF "$2" <<<"$1" || bad "$3 (missing line: $2)"; }

# --- fixtures for a ready frontend PR
write_view() { # $1 draft $2 body-file $3 closing-json $4 commit-body
  php -r 'echo json_encode(["number"=>7,"url"=>"https://github.com/simontx1983/bcc-frontend/pull/7","headRefOid"=>$argv[1],"isDraft"=>$argv[2]==="1","state"=>"OPEN","mergeable"=>"MERGEABLE","mergeStateStatus"=>"CLEAN","baseRefName"=>"main","headRefName"=>"feat/x","body"=>file_get_contents($argv[3]),"closingIssuesReferences"=>json_decode($argv[4]),"commits"=>[["messageHeadline"=>"feat: x","messageBody"=>$argv[5]]]]);' \
    "$HEAD" "$1" "$2" "$3" "$4" > "$fx/view-7.json"
}
cat > "$tmp/body.md" <<'EOF'
## What
x

## CROSS-CODEBASE SCAN REPORT
- Search attempts: ...

## Handoff
- **Implementer:** some implementer (Codex)
- **Head:** @ `abc1234`
EOF
write_view 0 "$tmp/body.md" '[]' 'Relates to #1'
echo '[{"name":"CI / guards","state":"SUCCESS","bucket":"pass"},{"name":"Vercel","state":"SUCCESS","bucket":"pass"}]' > "$fx/checks-7.json"
echo '{"behind_by":3}' > "$fx/compare-abc1234.json"
printf '{"object":{"sha":"%s"}}' "$MAIN" > "$fx/ref-main.json"
echo '[{"databaseId":555,"name":"CI","event":"pull_request","status":"completed","conclusion":"success"}]' > "$fx/runs-abc1234.json"
printf 'job\t2026-12-09T00:00:00Z HEAD is now at 1111111 Merge %s into %s\n' "$HEAD" "$MAIN" > "$fx/run-log-555.txt"

out="$(run)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "ready PR: exit $rc"
has "$out" "head=$HEAD" "ready: head"
has "$out" "draft=no" "ready: draft"
has "$out" "behind=3" "ready: behind"
has "$out" "checks=pass=2 fail=0 pending=0 skipping=0 cancel=0" "ready: checks"
has "$out" "vercel=pass" "ready: vercel"
has "$out" "base_ci_head=$MAIN" "ready: base_ci_head"
has "$out" "base_is_main=yes" "ready: base_is_main"
has "$out" "reviews_at_head=independent:review_agent_2_new:APPROVE,security:security_agent:APPROVE" "ready: reviews"
has "$out" "record_check=PASS" "ready: record"
has "$out" "implementer=some implementer (Codex)" "ready: implementer"
grep -qx 'simontx1983/bcc-frontend 7' "$tmp/rrc-args" && ok || bad "record check must receive the full repo name (got: $(cat "$tmp/rrc-args" 2>/dev/null))"
has "$out" "scan_report=yes" "ready: scan"
has "$out" "closing_refs=0" "ready: closing"
has "$out" "fe_trailer=clean" "ready: trailer"
has "$out" "handoff_sha=abc1234" "ready: handoff sha"
has "$out" "handoff_stale=no" "ready: handoff stale"
has "$out" "hold=none" "ready: hold"
has "$out" "unknown=none" "ready: unknown"
has "$out" "ready=yes" "ready: ready"
has "$out" "pr-status: exit=0 prs=1 ready=1" "ready: verdict"
grep -q "fake gh notice" "$tmp/err" && ok || bad "stderr of gh must reach our stderr, not stdout"
grep -q "fake gh notice" <<<"$out" && bad "gh stderr leaked into stdout" || ok

# --- each precondition broken on its own
flip() { # $1 label $2 expected fact line
  out="$(run)"; rc=$?
  [[ $rc -eq 0 ]] || bad "$1: exit $rc"
  has "$out" "$2" "$1"
  has "$out" "ready=no" "$1 must not be ready"
}
write_view 1 "$tmp/body.md" '[]' 'x';                       flip "draft" "draft=yes"
sed 's/CROSS-CODEBASE SCAN REPORT/scan/' "$tmp/body.md" > "$tmp/noscan.md"
write_view 0 "$tmp/noscan.md" '[]' 'x';                     flip "no scan report" "scan_report=no"
write_view 0 "$tmp/body.md" '[{"number":3}]' 'x';           flip "closing keyword" "closing_refs=1"
write_view 0 "$tmp/body.md" '[]' 'Co-Authored-By: Someone'; flip "FE trailer" "fe_trailer=found"
write_view 0 "$tmp/body.md" '[]' 'x'
cp "$fx/checks-7.json" "$tmp/checks.bak"
echo '[{"name":"CI / guards","state":"FAILURE","bucket":"fail"},{"name":"Vercel","state":"SUCCESS","bucket":"pass"}]' > "$fx/checks-7.json"
flip "failing check" "checks_failed=CI / guards"
echo '[{"name":"CI / guards","state":"PENDING","bucket":"pending"},{"name":"Vercel","state":"SUCCESS","bucket":"pass"}]' > "$fx/checks-7.json"
flip "pending check" "checks=pass=1 fail=0 pending=1 skipping=0 cancel=0"
echo '[{"name":"CI / guards","state":"SUCCESS","bucket":"pass"}]' > "$fx/checks-7.json"
flip "no Vercel on frontend" "vercel=n/a"
rm "$fx/checks-7.json";                                      flip "no checks at all" "checks_total=0"
cp "$tmp/checks.bak" "$fx/checks-7.json"
printf 'HEAD is now at 1111111 Merge %s into 0000000000000000000000000000000000000000\n' "$HEAD" > "$fx/run-log-555.txt"
flip "stale CI base" "base_is_main=no"
printf 'HEAD is now at 1111111 Merge %s into %s\n' "$HEAD" "$MAIN" > "$fx/run-log-555.txt"
echo '[{"databaseId":555,"name":"CI","event":"pull_request","status":"in_progress","conclusion":""}]' > "$fx/runs-abc1234.json"
flip "CI run in progress" "base_ci_run=555 in_progress"
echo '[{"databaseId":555,"name":"CI","event":"pull_request","status":"completed","conclusion":"success"}]' > "$fx/runs-abc1234.json"
out="$(FAKE_RRC_MODE=fail run)"; has "$out" "record_check=FAIL: bcc-frontend needs 1 independent approving reviewer(s) at the current head; found 0" "record FAIL"; has "$out" "ready=no" "record FAIL not ready"
out="$(FAKE_RRC_MODE=error run)"; has "$out" "record_check=ERROR: review-record-check exit 2" "record ERROR"; has "$out" "ready=no" "record ERROR not ready"
has "$out" "implementer=some implementer (Codex)" "implementer read from the Handoff line when the record check gives none"
echo "FREEZE: release in flight (owner, 12-09)" > "$tmp/HOLD"
flip "hold file" "hold=FREEZE: release in flight (owner, 12-09)"
: > "$tmp/HOLD";                                             flip "empty hold file (review finding 2)" "hold=present"
printf '

   
reason on line 4
' > "$tmp/HOLD";          flip "hold file with blank first lines" "hold=reason on line 4"
rm "$tmp/HOLD"

# --- the owner/repo form must apply the frontend rules too (review finding 1)
run_full() { bash scripts/agent/pr-status.sh --repo simontx1983/bcc-frontend --pr 7 --hold-file "$tmp/HOLD" "$@" 2>"$tmp/err"; }
echo '[{"name":"CI / guards","state":"SUCCESS","bucket":"pass"}]' > "$fx/checks-7.json"
out="$(run_full)"; has "$out" "vercel=n/a" "owner/repo form: Vercel still required"; has "$out" "ready=no" "owner/repo form without Vercel must not be ready"
cp "$tmp/checks.bak" "$fx/checks-7.json"
write_view 0 "$tmp/body.md" '[]' 'Co-Authored-By: Someone'
out="$(run_full)"; has "$out" "fe_trailer=found" "owner/repo form: trailer still checked"; has "$out" "ready=no" "owner/repo form with a trailer must not be ready"
write_view 0 "$tmp/body.md" '[]' 'x'
out="$(run_full)"; has "$out" "ready=yes" "owner/repo form of a ready PR is ready"

# --- a secondary gh failure prints unknown and keeps ready=no (review finding 4)
mv "$fx/compare-abc1234.json" "$tmp/compare.bak";             flip "compare failure" "behind=unknown"
has "$out" "unknown=behind" "compare failure listed under unknown"
mv "$tmp/compare.bak" "$fx/compare-abc1234.json"
mv "$fx/run-log-555.txt" "$tmp/runlog.bak";                   flip "run log failure" "unknown=base_ci_head"
mv "$tmp/runlog.bak" "$fx/run-log-555.txt"

# --- a base branch other than main is never ready (review finding 5)
sed -i 's/"baseRefName":"main"/"baseRefName":"develop"/' "$fx/view-7.json"
flip "stacked PR" "base_branch=develop"
write_view 0 "$tmp/body.md" '[]' 'x'

# --- --no-base-check skips the log lookup; an unchecked base is never ready (review finding 5)
out="$(run --no-base-check)"; has "$out" "base_is_main=skipped" "no-base-check"; has "$out" "ready=no" "no-base-check must not be ready"
grep -q 'run view' "$tmp/err" && bad "no-base-check must not fetch the run log" || ok

# --- the default record-check command works from a checkout path with a space (review finding 3)
mkdir -p "$tmp/with space/scripts"
printf '%s
' '<?php' 'echo "review-record-check: stub
";' 'echo "  implementer (Handoff): stub implementer
";' 'echo "  at head: APPROVE           independent   stub reviewer
";' 'echo "  PASS: stub
";' > "$tmp/with space/scripts/review-record-check.php"
out="$(env -u BCC_RRC_CMD php scripts/agent/pr-status.php --repo bcc-frontend --repo-full simontx1983/bcc-frontend --umbrella "$(np "$tmp/with space")" --pr 7 --hold-file "$tmp/HOLD" 2>"$tmp/err")"
has "$out" "record_check=PASS" "default record-check path with a space must run"
has "$out" "implementer=stub implementer" "default record-check output must be parsed"

# --- Handoff SHA that names an older head
sed 's/abc1234/9999999/' "$tmp/body.md" > "$tmp/stale.md"
write_view 0 "$tmp/stale.md" '[]' 'x'
out="$(run)"; has "$out" "handoff_sha=9999999" "stale handoff sha"; has "$out" "handoff_stale=yes" "stale handoff flag"
write_view 0 "$tmp/body.md" '[]' 'x'

# --- gh failure: exit 2, no ready=yes
out="$(FAKE_GH_FAIL=1 run)"; rc=$?
[[ $rc -eq 2 ]] && ok || bad "gh failure must exit 2 (got $rc)"
grep -q "ready=yes" <<<"$out" && bad "gh failure printed ready=yes" || ok
grep -q "pr-status: exit=2" <<<"$out" && ok || bad "gh failure must print the exit=2 verdict"

# --- unknown repo and missing --pr are usage errors (exit 2)
bash scripts/agent/pr-status.sh --repo nope --pr 1 >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "unknown repo must exit 2"
bash scripts/agent/pr-status.sh --repo bcc-core >/dev/null 2>&1;    [[ $? -eq 2 ]] && ok || bad "missing --pr must exit 2"

# --- positive control for the fail-closed path: a fake that serves nothing must not pass
FAKE_GH_DIR="$tmp/empty" run >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "empty fixture dir must exit 2"

echo "pr-status tests: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
