#!/usr/bin/env bash
#
# Regression harness for scripts/run-logged.sh.
#
# It must: return the command's real exit status, keep stdout and stderr in
# full, write a verdict line, mask credential shapes in the saved log, delete
# only its own expired logs, and keep the label from escaping the log folder.

set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
RUN="scripts/run-logged.sh"
tmp="$(mktemp -d)"; export BCC_AGENT_LOG_DIR="$tmp"
pass=0; fail=0
ok()  { pass=$((pass + 1)); }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
repo="$(printf '%s' "$(basename "$(git rev-parse --show-toplevel)")" | tr -c 'A-Za-z0-9._-' '-')"
logdir() { printf '%s' "$tmp/$repo"; }

# 1. success: exit 0, verdict line, log on disk
out="$(bash "$RUN" ok -- bash -c 'echo hello')"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "success exit $rc"
grep -q '^run-logged: exit=0 ' <<<"$out" && ok || bad "no verdict line on success"
log="$(sed -n 's/.* log=//p' <<<"$out")"
[[ -f "$log" ]] && grep -q 'hello' "$log" && ok || bad "log missing or incomplete: $log"

# 2. failure: real exit status survives, stdout+stderr both kept
out="$(bash "$RUN" fails -- bash -c 'echo to-stdout; echo to-stderr >&2; exit 3')"; rc=$?
[[ $rc -eq 3 ]] && ok || bad "failure exit $rc (want 3)"
log="$(sed -n 's/.* log=//p' <<<"$out")"
grep -q 'to-stdout' "$log" && grep -q 'to-stderr' "$log" && grep -q '=== run-logged: exit=3' "$log" && ok || bad "failure log incomplete"

# 3. long output: the whole output is kept, only the tail is printed
out="$(RUN_LOGGED_TAIL=5 bash "$RUN" long -- bash -c 'for i in $(seq 1 500); do echo line-$i; done')"
log="$(sed -n 's/.* log=//p' <<<"$out")"
grep -q '^line-1$' "$log" && grep -q '^line-500$' "$log" && ok || bad "long output not kept in full"
! grep -q '^line-1$' <<<"$out" && ok || bad "printed more than the tail"

# 4. masking: credential shapes never reach the saved log
fake_jwt="eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.c2lnbmF0dXJlLXZhbHVl"
out="$(bash "$RUN" mask -- bash -c "echo 'Authorization: Bearer abcdef123456'; echo $fake_jwt; echo ghp_aaaaaaaaaaaaaaaaaaaaaaaa; echo sk-ant-aaaaaaaaaaaaaaaaaaaaaaaa; echo AKIAABCDEFGHIJKLMNOP; printf -- '-----BEGIN PRIVATE KEY-----\nMIIsecret\n-----END PRIVATE KEY-----\n'")"
log="$(sed -n 's/.* log=//p' <<<"$out")"
if grep -q -E 'abcdef123456|eyJhbGci|ghp_a|sk-ant-a|AKIAABCD|MIIsecret' "$log"; then bad "unmasked secret in log"; else ok; fi
grep -q 'REDACTED_PRIVATE_KEY' "$log" && ok || bad "private key block not replaced"

# 4b. masking must not touch ordinary words (review round 1)
out="$(bash "$RUN" words -- bash -c 'echo task-queue-integration-retry.test.ts; echo high-risk-assessment-for-the-dispute-flow; echo Disk-usage-report-for-the-nightly-job; echo laughs_aaaaaaaaaaaaaaaaaaaaaaaaa')"
log="$(sed -n 's/.* log=//p' <<<"$out")"
if grep -q REDACTED "$log"; then bad "ordinary words were masked: $(grep REDACTED "$log" | head -2)"; else ok; fi

# 4c. more credential shapes
out="$(bash "$RUN" mask2 -- bash -c "echo 'authorization: bearer lowercaseheadervalue123'; echo 'https://user:hunter2pass@db.example.test/x'; echo 'GET /v1/x?api_key=abcdef123456&q=1'; echo 'key sk_live_abcdefghij1234'")"
log="$(sed -n 's/.* log=//p' <<<"$out")"
if grep -q -E 'lowercaseheadervalue123|hunter2pass|abcdef123456|sk_live_abcdefghij' "$log"; then bad "credential shape left unmasked"; else ok; fi
grep -q 'q=1' "$log" && grep -q 'db.example.test' "$log" && ok || bad "masking removed non-secret context"

# 4d. an interrupted run is still masked and published; no .partial is left
d0="$tmp/interrupt"; mkdir -p "$d0"
BCC_AGENT_LOG_DIR="$d0" bash "$RUN" killed -- bash -c 'echo "Authorization: Bearer abcdef123456"; sleep 30' > "$d0/out.txt" 2>&1 &
pid=$!
for _ in $(seq 1 50); do ls "$d0"/*/*.partial >/dev/null 2>&1 && break; sleep 0.1; done
sleep 0.5; kill -TERM "$pid" 2>/dev/null; wait "$pid"; rc=$?
[[ $rc -eq 143 ]] && ok || bad "interrupted run exit $rc (want 143)"
if ls "$d0"/*/*.partial >/dev/null 2>&1; then bad "a .partial was left after SIGTERM"; else ok; fi
klog="$(ls "$d0"/*/*-killed.log 2>/dev/null | head -1)"
[[ -n "$klog" ]] && grep -q 'interrupted by signal TERM' "$klog" && ! grep -q 'abcdef123456' "$klog" && ok || bad "interrupted log missing, unmarked or unmasked"

# 4e. an unwritable log folder: the command must NOT run
d1="$tmp/ro"; rd="$d1/$repo"; mkdir -p "$rd"; chmod a-w "$rd" 2>/dev/null
if ! touch "$rd/probe" 2>/dev/null; then
  marker="$tmp/ran-marker"
  BCC_AGENT_LOG_DIR="$d1" bash "$RUN" ro -- bash -c "touch '$marker'" >/dev/null 2>&1; rc=$?
  [[ $rc -eq 2 && ! -e "$marker" ]] && ok || bad "unwritable folder: exit $rc, command ran=$([[ -e $marker ]] && echo yes || echo no)"
else
  echo "SKIP: cannot make a folder read-only on this platform"; rm -f "$rd/probe"
fi
chmod -R u+w "$d1" 2>/dev/null

# 5. retention: an expired log of ours is removed; other files are not
d="$(logdir)"
old="$d/20200101T000000Z-1-old.log"; keep="$d/notes.txt"
echo x > "$old"; echo y > "$keep"
touch -d '30 days ago' "$old" "$keep" 2>/dev/null || touch -t 202001010000 "$old" "$keep"
bash "$RUN" retention -- true >/dev/null
[[ ! -e "$old" ]] && ok || bad "expired log not deleted"
stale="$d/20200101T000000Z-2-stale.log.partial"; echo "Authorization: Bearer zzz" > "$stale"
touch -d '2 days ago' "$stale" 2>/dev/null || touch -t 202001010000 "$stale"
bash "$RUN" retention2 -- true >/dev/null
[[ ! -e "$stale" ]] && ok || bad "stale .partial not deleted"
[[ -e "$keep" ]] && ok || bad "a non-log file was deleted"

# 6. a hostile label stays inside the log folder
bash "$RUN" '../../escape' -- true >/dev/null
[[ -z "$(find "$tmp/.." -maxdepth 1 -name '*escape*' 2>/dev/null)" ]] && ok || bad "label escaped the log folder"

# 7. usage errors exit 2 and run nothing
bash "$RUN" nolabel true >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "missing -- not rejected"
bash "$RUN" >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "no arguments not rejected"

rm -rf "$tmp"
echo "run-logged: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
