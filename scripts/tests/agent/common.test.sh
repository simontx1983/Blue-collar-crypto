#!/usr/bin/env bash
# Regression cases for scripts/agent/lib/common.sh: repo name mapping, the
# verdict-line contract, the writable-log-dir check, the mkdir lock (held,
# released, stale takeover) and the Git Bash requirement on Windows. Pure bash.
set -u
cd "$(dirname "$0")/../../.."
pass=0; fail=0
ok()  { pass=$((pass+1)); }
bad() { fail=$((fail+1)); echo "FAIL: $1"; }
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
. scripts/agent/lib/common.sh

# repo mapping
[[ "$(bcc_repo_full umbrella)" == "simontx1983/Blue-collar-crypto" ]] && ok || bad "umbrella full name"
[[ "$(bcc_repo_full bcc-trust)" == "simontx1983/bcc-trust" ]] && ok || bad "trust full name"
[[ "$(bcc_repo_full simontx1983/bcc-core)" == "simontx1983/bcc-core" ]] && ok || bad "already-full name passes through"
bcc_repo_full nope >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "unknown repo returns 2"
root="$(bcc_umbrella_root)"
[[ -f "$root/scripts/run-logged.sh" ]] && ok || bad "umbrella root resolves to the checkout ($root)"
[[ "$(bcc_repo_path bcc-core)" == "$root/app/public/wp-content/plugins/bcc-core" ]] && ok || bad "core path"
[[ "$(BCC_PLUGINS_DIR=/p bcc_repo_path bcc-search)" == "/p/bcc-search" ]] && ok || bad "BCC_PLUGINS_DIR override"
[[ "$(BCC_FRONTEND_DIR=/f bcc_repo_path bcc-frontend)" == "/f" ]] && ok || bad "BCC_FRONTEND_DIR override"

# verdict line (in a subshell: it exits)
out="$( (bcc_verdict demo 1 a=1 "b=two words") )"; rc=$?
[[ "$out" == "demo: exit=1 a=1 b=two words" ]] && ok || bad "verdict line text: $out"
[[ $rc -eq 1 ]] && ok || bad "verdict exit code propagated (got $rc)"
[[ "$(bcc_kv k 'v w')" == "k=v w" ]] && ok || bad "kv line"

# log dir: created and writable; unwritable path fails closed with 2
d="$(BCC_AGENT_LOG_DIR="$tmp/logs" bcc_log_dir demo)"; rc=$?
[[ $rc -eq 0 && -d "$d" ]] && ok || bad "log dir created"
: > "$tmp/notadir"
BCC_AGENT_LOG_DIR="$tmp/notadir" bcc_log_dir demo >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "unwritable log root must return 2"

# lock: take, refuse while held by a live process, release, stale takeover
export BCC_AGENT_LOG_DIR="$tmp/logs"
bcc_lock demo 60 && ok || bad "first lock"
( . scripts/agent/lib/common.sh; bcc_lock demo 60 2>/dev/null ); [[ $? -eq 1 ]] && ok || bad "second taker must be refused while held"
bcc_unlock
[[ ! -d "$tmp/logs/locks/demo.lock" ]] && ok || bad "unlock removes the lock dir"
mkdir -p "$tmp/logs/locks/demo.lock"; printf '%s %s\n' 999999 1 > "$tmp/logs/locks/demo.lock/owner"   # dead pid, ancient
bcc_lock demo 60 2>/dev/null && ok || bad "stale lock (dead pid, old) must be taken over"
bcc_unlock
mkdir -p "$tmp/logs/locks/demo.lock"; printf '%s %s\n' "$$" "$(date +%s)" > "$tmp/logs/locks/demo.lock/owner"  # live pid, fresh
( . scripts/agent/lib/common.sh; bcc_lock demo 60 2>/dev/null ); [[ $? -eq 1 ]] && ok || bad "fresh lock of a live pid must be refused"
rm -rf "$tmp/logs/locks/demo.lock"
mkdir -p "$tmp/logs/locks/demo.lock"                                   # a taker between mkdir and its owner write
( . scripts/agent/lib/common.sh; bcc_lock demo 60 2>/dev/null ); [[ $? -eq 1 ]] && ok || bad "a fresh lock dir without an owner file must be refused (race window)"
touch -d '-2 hours' "$tmp/logs/locks/demo.lock"
bcc_lock demo 60 2>/dev/null && ok || bad "an old lock dir without an owner file must be taken over"
bcc_unlock
rm -rf "$tmp/logs/locks/demo.lock"

# Git Bash requirement: simulate Windows without Msys -> exit 2 with the hint
out="$( OS=Windows_NT PATH="$tmp/bin:$PATH" bash -c 'mkdir -p "'"$tmp"'/bin"; printf "#!/bin/sh\necho GNU/Linux\n" > "'"$tmp"'/bin/uname"; chmod +x "'"$tmp"'/bin/uname"; . scripts/agent/lib/common.sh; bcc_require_bash' 2>&1 )"; rc=$?
[[ $rc -eq 2 ]] && ok || bad "non-Msys on Windows must exit 2 (got $rc)"
grep -q "Git Bash" <<<"$out" && ok || bad "refusal names Git Bash"
out="$( OS=Windows_NT PATH="$tmp/bin:$PATH" bash -c 'printf "#!/bin/sh\necho Msys\n" > "'"$tmp"'/bin/uname"; . scripts/agent/lib/common.sh; bcc_require_bash && echo fine' 2>&1 )"
[[ "$out" == "fine" ]] && ok || bad "Msys on Windows passes"

echo "common.sh tests: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
