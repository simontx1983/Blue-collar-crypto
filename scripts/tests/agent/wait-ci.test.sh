#!/usr/bin/env bash
# Regression cases for scripts/agent/wait-ci.sh (+ wait-ci.php): a bounded wait
# that prints only transitions. Runs against the fake gh (fixtures/agent) with
# its call-sequence files and a fake clock; no network, no real sleep.
#
# Cases: --pr pending→pass prints each transition once and exit=0 with sha and
# runs; pending→fail exits 1 at once; cancelled is a failure; a network error on
# a later poll exits 2 and never 0; "no checks reported" is pending, then the
# checks arrive; on bcc-frontend a missing Vercel check is exit 1; the deadline
# gives exit 3 with a resume= command and a state file that makes the re-run
# print only new transitions; --main waits for CI and Deploy on a plugin repo,
# a skipped Deploy is exit 1, the umbrella needs CI only, a run at another
# commit is ignored; --monitor prints one command and polls nothing; usage errors.
set -u
cd "$(dirname "$0")/../../.."
pass=0; fail=0
ok()  { pass=$((pass+1)); }
bad() { fail=$((fail+1)); echo "FAIL: $1"; }
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
fx="$tmp/fx"; mkdir -p "$fx"
np() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
export BCC_GH_CMD="php \"$(np "$PWD/scripts/tests/fixtures/agent/fake-gh.php")\""
export FAKE_GH_DIR="$(np "$fx")"
export BCC_AGENT_LOG_DIR="$tmp/logs"
export BCC_WAIT_FAKE_CLOCK=1
HEAD="abc1234abc1234abc1234abc1234abc1234abc12"
reset() { rm -rf "$fx"; mkdir -p "$fx"; php -r 'echo json_encode(["headRefOid"=>$argv[1]]);' "$HEAD" > "$fx/view-7.json"; }
has() { grep -qxF "$2" <<<"$1" || bad "$3 (missing line: $2)"; }
count() { grep -cxF "$2" <<<"$1"; }
chk() { # chk <guards bucket> <vercel bucket|-> -> JSON
  if [[ "$2" == "-" ]]; then printf '[{"name":"CI / guards","state":"x","bucket":"%s"}]' "$1"
  else printf '[{"name":"CI / guards","state":"x","bucket":"%s"},{"name":"Vercel","state":"x","bucket":"%s"}]' "$1" "$2"; fi
}
runs() { printf '[{"databaseId":555,"status":"completed","conclusion":"success"}]'; }
wait_pr() { bash scripts/agent/wait-ci.sh --repo bcc-frontend --pr 7 --interval 1 "$@" 2>"$tmp/err"; }

# 1. pending → pass: each transition once, exit 0, sha and runs in the verdict
reset
chk pending pending > "$fx/checks-7-1.json"; chk pass pending > "$fx/checks-7-2.json"; chk pass pending > "$fx/checks-7-3.json"; chk pass pass > "$fx/checks-7.json"
runs > "$fx/runs-abc1234.json"
out="$(wait_pr --deadline 60)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "pending→pass must exit 0 (got $rc)"
has "$out" "t=0 CI / guards=new→pending" "first state printed"
has "$out" "t=1 CI / guards=pending→pass" "guards transition"
has "$out" "t=3 Vercel=pending→pass" "vercel transition at the fourth poll"
[[ "$(count "$out" "t=1 CI / guards=pending→pass")" == "1" && "$(grep -c '^t=' <<<"$out")" == "4" ]] && ok || bad "every transition exactly once (got $(grep -c '^t=' <<<"$out") lines)"
has "$out" "wait-ci: exit=0 all_pass sha=$HEAD runs=555" "verdict with sha and run ids"
grep -q "fake gh notice" <<<"$out" && bad "gh stderr leaked into stdout" || ok

# 2. a failing check exits 1 at once; cancelled too
reset; chk fail pending > "$fx/checks-7.json"
out="$(wait_pr --deadline 60)"; rc=$?
[[ $rc -eq 1 ]] && ok || bad "failing check must exit 1 (got $rc)"
has "$out" "wait-ci: exit=1 failed=CI / guards sha=$HEAD" "failed verdict"
[[ "$(cat "$fx/.count-checks-7")" == "1" ]] && ok || bad "must stop polling after a failure (polled $(cat "$fx/.count-checks-7"))"
reset; chk pass cancel > "$fx/checks-7.json"
out="$(wait_pr --deadline 60)"; [[ $? -eq 1 ]] && has "$out" "wait-ci: exit=1 failed=Vercel sha=$HEAD" "cancelled is a failure" && ok || bad "cancelled check must exit 1"

# 3. a network error on a later poll: exit 2, never 0
reset; chk pending pending > "$fx/checks-7-1.json"; : > "$fx/checks-7-2.fail"; chk pass pass > "$fx/checks-7.json"
out="$(wait_pr --deadline 60)"; rc=$?
[[ $rc -eq 2 ]] && ok || bad "network error must exit 2 (got $rc)"
has "$out" "wait-ci: exit=2 gh_failed step=pr_checks sha=$HEAD" "gh_failed verdict"
grep -q 'all_pass' <<<"$out" && bad "never all_pass after a network error" || ok

# 4. no checks yet, then they arrive
reset; chk pass pass > "$fx/checks-7-2.json"; runs > "$fx/runs-abc1234.json"   # call 1: no file → "no checks reported"
out="$(wait_pr --deadline 60)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "checks arriving later must end in exit 0 (got $rc)"
has "$out" "t=0 checks=new→none_yet" "no checks yet is pending, not an error"
has "$out" "t=1 CI / guards=new→pass" "checks appear on the second poll"

# 5. frontend without a Vercel check: exit 1 even when everything else passed
reset; chk pass - > "$fx/checks-7.json"
out="$(wait_pr --deadline 60)"; rc=$?
[[ $rc -eq 1 ]] && has "$out" "wait-ci: exit=1 missing=Vercel sha=$HEAD checks=1" "missing Vercel" && ok || bad "missing Vercel must exit 1 (got $rc)"
out="$(bash scripts/agent/wait-ci.sh --repo bcc-trust --pr 7 --interval 1 --deadline 60 2>/dev/null)"; [[ $? -eq 0 ]] && ok || bad "a plugin repo does not need Vercel"

# 6. deadline: exit 3 with resume command; the state file makes the re-run quiet about known states
reset; chk pending pending > "$fx/checks-7.json"
out="$(wait_pr --deadline 3 --state "$tmp/state.json")"; rc=$?
[[ $rc -eq 3 ]] && ok || bad "deadline must exit 3 (got $rc)"
# the state path is printed as php received it (Git Bash converts /tmp/... to a native path), so match its tail
grep -q "^wait-ci: exit=3 timeout pending=CI / guards,Vercel sha=$HEAD resume=wait-ci.sh --repo bcc-frontend --pr 7 --interval 1 --deadline 3 --state .*/state.json\$" <<<"$out" && ok || bad "timeout verdict with resume command: $(grep '^wait-ci:' <<<"$out")"
[[ -f "$tmp/state.json" ]] && grep -q '"Vercel": "pending"' "$tmp/state.json" && ok || bad "state file written"
rm -f "$fx/.count-checks-7"; chk pass pending > "$fx/checks-7-1.json"; chk pass pass > "$fx/checks-7.json"; runs > "$fx/runs-abc1234.json"
out="$(wait_pr --deadline 60 --state "$tmp/state.json")"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "resumed wait must finish (got $rc)"
grep -q 'new→pending' <<<"$out" && bad "a resumed wait must not re-print states already seen" || ok
has "$out" "t=0 CI / guards=pending→pass" "resumed wait prints the new transition"

# 7. --main on a plugin repo: CI then Deploy; a skipped Deploy is a failure; umbrella needs CI only; other commits ignored
MAIN="fedcba9876543210fedcba9876543210fedcba98"
mrun() { printf '{"databaseId":%s,"name":"%s","event":"%s","status":"%s","conclusion":"%s","headSha":"%s"}' "$1" "$2" "$3" "$4" "$5" "${6:-$MAIN}"; }
reset
printf '[%s]\n' "$(mrun 1 CI push in_progress '')" > "$fx/runs-fedcba9-1.json"
printf '[%s,%s]\n' "$(mrun 1 CI push completed success)" "$(mrun 2 Deploy workflow_run queued '')" > "$fx/runs-fedcba9-2.json"
printf '[%s,%s,%s]\n' "$(mrun 1 CI push completed success)" "$(mrun 2 Deploy workflow_run completed success)" "$(mrun 9 CI push completed failure 1111111111111111111111111111111111111111)" > "$fx/runs-fedcba9.json"
out="$(bash scripts/agent/wait-ci.sh --repo bcc-trust --main --sha "$MAIN" --interval 1 --deadline 60 2>/dev/null)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "main mode CI+Deploy success must exit 0 (got $rc)"
has "$out" "t=0 CI=new→in_progress" "main: CI in progress"
has "$out" "t=0 Deploy=new→none_yet" "main: Deploy not started yet"
has "$out" "t=1 CI=in_progress→completed:success" "main: CI completed"
has "$out" "t=2 Deploy=queued→completed:success" "main: Deploy completed"
has "$out" "wait-ci: exit=0 all_pass sha=$MAIN runs=1,2" "main verdict with both run ids (the failed run at another commit ignored)"
reset; printf '[%s,%s]\n' "$(mrun 1 CI push completed success)" "$(mrun 2 Deploy workflow_run completed skipped)" > "$fx/runs-fedcba9.json"
out="$(bash scripts/agent/wait-ci.sh --repo bcc-core --main --sha "$MAIN" --interval 1 --deadline 60 2>/dev/null)"; rc=$?
[[ $rc -eq 1 ]] && has "$out" "wait-ci: exit=1 failed=Deploy=skipped sha=$MAIN runs=1,2" "skipped deploy" && ok || bad "a skipped Deploy must exit 1 (got $rc)"
reset; printf '[%s]\n' "$(mrun 1 CI push completed success)" > "$fx/runs-fedcba9.json"
out="$(bash scripts/agent/wait-ci.sh --repo umbrella --main --sha "$MAIN" --interval 1 --deadline 60 2>/dev/null)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "umbrella main mode needs CI only (got $rc)"
reset; : > "$fx/runs-fedcba9-1.fail"
out="$(bash scripts/agent/wait-ci.sh --repo umbrella --main --sha "$MAIN" --interval 1 --deadline 60 2>/dev/null)"; rc=$?
[[ $rc -eq 2 ]] && has "$out" "wait-ci: exit=2 gh_failed step=run_list sha=$MAIN" "main mode gh failure" && ok || bad "main mode network error must exit 2 (got $rc)"

# 8. --monitor prints one command and polls nothing; usage errors exit 2
reset
out="$(bash scripts/agent/wait-ci.sh --repo bcc-frontend --pr 7 --deadline 300 --monitor 2>/dev/null)"; rc=$?
[[ $rc -eq 0 ]] && grep -q 'scripts/agent/wait-ci.sh --repo bcc-frontend --pr 7 --deadline 300$' <<<"$out" && ok || bad "--monitor must print the command (rc=$rc: $out)"
[[ ! -f "$fx/.count-checks-7" ]] && ok || bad "--monitor must not poll"
bash scripts/agent/wait-ci.sh --repo bcc-frontend --interval 1 >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "no target must exit 2"
bash scripts/agent/wait-ci.sh --repo bcc-frontend --main --sha abc >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "short sha must exit 2"
bash scripts/agent/wait-ci.sh --repo nope --pr 7 >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "unknown repo must exit 2"
bash scripts/agent/wait-ci.sh --repo bcc-frontend --pr 7 --deadline 601 >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "deadline over the tool cap must exit 2"

echo "wait-ci tests: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
