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
logdir() { find "$tmp" -mindepth 1 -maxdepth 1 -type d | head -1; }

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

# 5. retention: an expired log of ours is removed; other files are not
d="$(logdir)"
old="$d/20200101T000000Z-1-old.log"; keep="$d/notes.txt"
echo x > "$old"; echo y > "$keep"
touch -d '30 days ago' "$old" "$keep" 2>/dev/null || touch -t 202001010000 "$old" "$keep"
bash "$RUN" retention -- true >/dev/null
[[ ! -e "$old" ]] && ok || bad "expired log not deleted"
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
