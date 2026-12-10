#!/usr/bin/env bash
#
# Regression harness for .claude/hooks/bash-output-logger.mjs (the Bash
# PostToolUse hook that keeps a long result whole in a log and shows the model
# a bounded view of it).
#
# It must: leave a short result alone; for a long one write the COMPLETE output
# to the log, masked the same way as run-logged.sh, and return the documented
# PostToolUse JSON with head, marker (count + log path) and tail while keeping
# every other field of the tool result; stay under the hook stdout cap even for
# very long lines; and never change a result when the tool is not a shell, the
# result is an error string or an image, the command is already wrapped by
# run-logged.sh, the off switch is set, or the log cannot be written. Pure
# bash + node; no network.

set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
HOOK=".claude/hooks/bash-output-logger.mjs"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
export BCC_AGENT_LOG_DIR="$tmp/logs"
unset BCC_OUTPUT_HOOK BCC_OUTPUT_HOOK_MAX BCC_OUTPUT_HOOK_HEAD BCC_OUTPUT_HOOK_TAIL
pass=0; fail=0
ok()  { pass=$((pass + 1)); }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }

# event <tool_name> <command> <stdout-file> [stderr-file] -> PostToolUse JSON on stdout
event() {
  node -e '
    const fs = require("node:fs");
    const [tool, command, outFile, errFile] = process.argv.slice(1);
    const resp = { stdout: fs.readFileSync(outFile, "utf8"), stderr: errFile ? fs.readFileSync(errFile, "utf8") : "", interrupted: false, isImage: false };
    process.stdout.write(JSON.stringify({ session_id: "t", cwd: process.cwd(), hook_event_name: "PostToolUse", tool_name: tool, tool_input: { command }, tool_response: resp }));
  ' "$@"
}
run_hook() { node "$HOOK" 2>"$tmp/stderr"; }
# field <json> <js expression over `o`>
field() { node -e 'const o = JSON.parse(process.argv[1]); const v = eval(process.argv[2]); process.stdout.write(typeof v === "string" ? v : JSON.stringify(v));' "$1" "$2"; }
logs() { find "$BCC_AGENT_LOG_DIR" -type f -name '*-hook.log' 2>/dev/null; }

# 1. short result: no output from the hook, nothing logged, exit 0
printf 'line 1\nline 2\n' > "$tmp/short.txt"
out="$(event Bash 'echo hi' "$tmp/short.txt" | run_hook)"; rc=$?
[[ $rc -eq 0 && -z "$out" ]] && ok || bad "short result must pass through silently (rc=$rc, out=${out:0:80})"
[[ -z "$(logs)" ]] && ok || bad "short result must not be logged"

# 2. long result: documented JSON, head + marker + tail, every other field kept, complete log
: > "$tmp/long.txt"; for i in $(seq 1 200); do echo "stdout line $i with some padding text to make it longer" >> "$tmp/long.txt"; done
printf 'warn: first\nwarn: second\n' > "$tmp/err.txt"
out="$(event Bash 'npx vitest run' "$tmp/long.txt" "$tmp/err.txt" | run_hook)"; rc=$?
[[ $rc -eq 0 && -n "$out" ]] && ok || bad "long result must produce hook output (rc=$rc)"
[[ "$(field "$out" 'o.hookSpecificOutput.hookEventName')" == "PostToolUse" ]] && ok || bad "hookEventName"
newout="$(field "$out" 'o.hookSpecificOutput.updatedToolOutput.stdout')"
grep -qx 'stdout line 1 with some padding text to make it longer' <<<"$newout" && ok || bad "head line 1 missing"
grep -qx 'stdout line 20 with some padding text to make it longer' <<<"$newout" && ok || bad "head line 20 missing"
grep -qx 'stdout line 21 with some padding text to make it longer' <<<"$newout" && bad "line 21 should be in the omitted middle" || ok
grep -qx 'stdout line 161 with some padding text to make it longer' <<<"$newout" && ok || bad "tail line 161 missing"
grep -qx 'stdout line 200 with some padding text to make it longer' <<<"$newout" && ok || bad "tail line 200 missing"
grep -q 'bash-output-logger: 140 stdout lines / [0-9]* chars not shown' <<<"$newout" && ok || bad "marker with omitted count missing: $(grep -c . <<<"$newout") lines shown"
log="$(logs | head -1)"
[[ -n "$log" ]] && ok || bad "no log written"
grep -qF -- "$log" <<<"$newout" || grep -qF -- "$(basename "$log")" <<<"$newout" && ok || bad "marker must name the log file"
[[ "$(grep -c '^stdout line ' "$log")" == "200" ]] && ok || bad "log must hold every stdout line (got $(grep -c '^stdout line ' "$log"))"
grep -q '^=== command: npx vitest run' "$log" && grep -q '^warn: second' "$log" && ok || bad "log must hold the command and stderr"
[[ "$(field "$out" 'o.hookSpecificOutput.updatedToolOutput.stderr'; echo x)" == $'warn: first\nwarn: second\nx' ]] && ok || bad "short stderr must be kept whole"
[[ "$(field "$out" 'o.hookSpecificOutput.updatedToolOutput.interrupted')" == "false" && "$(field "$out" 'o.hookSpecificOutput.updatedToolOutput.isImage')" == "false" ]] && ok || bad "other tool_response fields must be kept"
[[ -z "$(find "$BCC_AGENT_LOG_DIR" -name '*.partial')" ]] && ok || bad "no .partial may remain"
rm -f "$log"

# 3. masking: credential shapes never reach the saved log; ordinary words untouched
fake_jwt="eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.c2lnbmF0dXJlLXNpZ25hdHVyZS1zaWduYXR1cmU"
{ for i in $(seq 1 80); do echo "task-queue-item $i laughs_at_nothing"; done; echo "Authorization: Bearer abcdef123456"; echo "$fake_jwt"; echo "ghp_aaaaaaaaaaaaaaaaaaaaaaaa"; echo "https://user:hunter2pass@db.example.test/x"; } > "$tmp/secret.txt"
out="$(event Bash 'curl -s https://api.example.test/x' "$tmp/secret.txt" | run_hook)"
log="$(logs | head -1)"
[[ -n "$log" ]] && ok || bad "masking case: no log"
if grep -q -E 'abcdef123456|eyJhbGci|ghp_a|hunter2pass' "$log"; then bad "unmasked secret in log"; else ok; fi
grep -q 'REDACTED' "$log" && ok || bad "masked markers missing from log"
[[ "$(grep -c 'task-queue-item' "$log")" == "80" ]] && ok || bad "ordinary lines must be kept"
rm -f "$log"

# 4. very long lines: the hook's whole stdout stays under the 10,000-char cap
: > "$tmp/wide.txt"; for i in $(seq 1 60); do printf 'L%03d %s\n' "$i" "$(head -c 5000 /dev/zero | tr '\0' x)" >> "$tmp/wide.txt"; done
out="$(event Bash 'cat big.json' "$tmp/wide.txt" | run_hook)"
[[ -n "$out" && ${#out} -le 10000 ]] && ok || bad "hook stdout must stay under 10000 chars (got ${#out})"
grep -q 'chars of this line cut' <<<"$out" && ok || bad "long lines must be cut with a note"
[[ "$(grep -c '^L' "$(logs | head -1)")" == "60" ]] && ok || bad "log must hold the wide lines whole"
rm -f "$(logs | head -1)"

# 5. threshold is configurable
: > "$tmp/few.txt"; for i in $(seq 1 10); do echo "few lines but over the threshold $i" >> "$tmp/few.txt"; done
out="$(event Bash 'echo hi' "$tmp/few.txt" | BCC_OUTPUT_HOOK_MAX=20 run_hook)"
[[ -z "$out" ]] && ok || bad "a result with fewer lines than head+tail is shown whole even over the threshold"
[[ -z "$(logs)" ]] && ok || bad "a result shown whole leaves no log behind"
: > "$tmp/mid.txt"; for i in $(seq 1 70); do echo "m$i" >> "$tmp/mid.txt"; done
out="$(event Bash 'echo hi' "$tmp/mid.txt" | BCC_OUTPUT_HOOK_MAX=20 run_hook)"
grep -q 'bash-output-logger: 10 stdout lines' <<<"$out" && ok || bad "BCC_OUTPUT_HOOK_MAX must lower the threshold"
rm -f "$(logs | head -1)"

# 6. never changed: other tool, error-string response, image, run-logged wrapper, off switch
out="$(event Edit 'x' "$tmp/long.txt" | run_hook)"; [[ -z "$out" ]] && ok || bad "Edit result must pass through"
out="$(event Bash 'bash scripts/run-logged.sh t -- npx vitest' "$tmp/long.txt" | run_hook)"; [[ -z "$out" ]] && ok || bad "run-logged wrapped command must pass through"
out="$(event Bash 'x' "$tmp/long.txt" | BCC_OUTPUT_HOOK=0 run_hook)"; [[ -z "$out" ]] && ok || bad "BCC_OUTPUT_HOOK=0 must switch the hook off"
out="$(printf '{"tool_name":"Bash","tool_input":{"command":"x"},"tool_response":"Error: command failed with a long message %s"}' "$(head -c 4000 /dev/zero | tr '\0' e)" | run_hook)"; [[ -z "$out" ]] && ok || bad "error-string response must pass through"
out="$(node -e 'const fs=require("node:fs"); process.stdout.write(JSON.stringify({tool_name:"Bash",tool_input:{command:"x"},tool_response:{stdout:fs.readFileSync(process.argv[1],"utf8"),stderr:"",interrupted:false,isImage:true}}))' "$tmp/long.txt" | run_hook)"; [[ -z "$out" ]] && ok || bad "image result must pass through"
[[ -z "$(logs)" ]] && ok || bad "pass-through cases must not log"

# 7. unreadable input and an unwritable log dir: output unchanged, exit 0, a note on stderr
out="$(printf 'not json' | run_hook)"; rc=$?; [[ $rc -eq 0 && -z "$out" ]] && ok || bad "bad JSON must exit 0 silently (rc=$rc)"
: > "$tmp/not-a-dir"
out="$(event Bash 'x' "$tmp/long.txt" | BCC_AGENT_LOG_DIR="$tmp/not-a-dir" run_hook)"; rc=$?
[[ $rc -eq 0 && -z "$out" ]] && ok || bad "unwritable log dir must leave the output unchanged (rc=$rc)"
grep -q 'could not write the log' "$tmp/stderr" && ok || bad "unwritable log dir must be reported on stderr"

echo "bash-output-logger: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
