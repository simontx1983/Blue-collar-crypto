#!/usr/bin/env bash
#
# run-logged.sh: run a command, keep its COMPLETE output in a log file,
# and report its real exit code.
#
# Usage:
#   bash scripts/run-logged.sh <label> -- <command> [args...]
#   bash scripts/run-logged.sh --mask <in> <out>      (mask a file the same way; see below)
#
#   bash scripts/run-logged.sh phpunit-rank -- vendor/bin/phpunit tests/Unit/RankTest.php
#   bash scripts/run-logged.sh vitest-seo -- npx vitest run src/lib/seo
#
# What it prints:
#   the last RUN_LOGGED_TAIL lines of output (default 40), then one verdict line:
#     run-logged: exit=<code> duration=<s>s log=<path>
#   A missing verdict line means there is no result (the run was killed).
#
# Exit status: the command's own exit status (2 for a usage error).
#
# Why: `cmd | tail` reports tail's exit status and throws away everything
# but the last lines, so a failing run can read as a pass and the evidence
# is lost (docs/ai/CONVENTIONS.md §10, trap 1). This script implements that
# convention mechanically, for Claude Code and Codex alike.
#
# Where logs go:
#   ${BCC_AGENT_LOG_DIR:-$HOME/.agent-logs}/<repo name>/<UTC time>-<label>.log
#   This is outside every repository, so logs are never committed.
#
# Retention: on each run, this script's own logs older than
#   ${BCC_AGENT_LOG_RETENTION_DAYS:-14} days are deleted from that folder,
#   and any leftover .partial older than 1 day. Only files named like this
#   script's logs are touched.
#
# Sensitive data: before the log is saved, common credential shapes are
#   masked (bearer tokens, JWTs, GitHub tokens, sk-/sk_live_ API keys, AWS
#   access key ids, user:password@ in URLs, ?api_key=/?token= parameters,
#   PEM private key blocks). If the run is interrupted (Ctrl-C, SIGTERM), the
#   partial output is masked and published the same way. Best effort, not a
#   guarantee: don't print secrets in tests.
#
# stdin is closed, so a command that prompts for input fails instead of hanging.
# If the log folder is not writable, the command is NOT run (exit 2).

set -uo pipefail

# Mask common credential shapes from $1 into $2. Best effort, not a guarantee.
# Key and token patterns need a non-word character (or line start) on their
# left, so ordinary words like "task-queue-..." or "laughs_..." are untouched.
mask() {
  sed -E \
    -e 's/([Aa]uthorization:[[:space:]]*[Bb]earer[[:space:]]+)[A-Za-z0-9._~+\/=-]+/\1[REDACTED]/g' \
    -e 's/eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/[REDACTED_JWT]/g' \
    -e 's/(^|[^A-Za-z0-9_])(gh[pousr]_|github_pat_)[A-Za-z0-9_]{20,}/\1[REDACTED_GITHUB_TOKEN]/g' \
    -e 's/(^|[^A-Za-z0-9_-])sk-[A-Za-z0-9_-]{20,}/\1[REDACTED_API_KEY]/g' \
    -e 's/(^|[^A-Za-z0-9_])[sr]k_(live|test)_[A-Za-z0-9]{10,}/\1[REDACTED_API_KEY]/g' \
    -e 's/(^|[^A-Za-z0-9])AKIA[0-9A-Z]{16}/\1[REDACTED_AWS_KEY_ID]/g' \
    -e 's/([a-zA-Z][a-zA-Z0-9+.-]*:\/\/[^:\/@[:space:]]+:)[^@\/[:space:]]+@/\1[REDACTED]@/g' \
    -e 's/([?&]([Aa][Pp][Ii][-_]?[Kk][Ee][Yy]|access_token|token|secret)=)[^&[:space:]"]+/\1[REDACTED]/g' \
    -e 's/-----BEGIN [A-Z ]*PRIVATE KEY-----.*-----END [A-Z ]*PRIVATE KEY-----/[REDACTED_PRIVATE_KEY]/g' \
    -e '/-----BEGIN [A-Z ]*PRIVATE KEY-----/,/-----END [A-Z ]*PRIVATE KEY-----/c\[REDACTED_PRIVATE_KEY]' \
    "$1" > "$2"
}

# `bash scripts/run-logged.sh --mask <in> <out>`: apply the same masking to a
# file written by something else (the Bash output hook uses it), so there is
# one list of credential shapes in the repo. Exit 0 on success, 2 on usage.
if [[ "${1:-}" == "--mask" ]]; then
  [[ $# -eq 3 && -r "$2" ]] || { echo "usage: bash scripts/run-logged.sh --mask <in> <out>" >&2; exit 2; }
  mask "$2" "$3"
  exit $?
fi

usage() {
  echo "usage: bash scripts/run-logged.sh <label> -- <command> [args...]" >&2
  exit 2
}

[[ $# -ge 3 ]] || usage
label="$1"; shift
[[ "$1" == "--" ]] || usage
shift
[[ $# -ge 1 ]] || usage

# Label: keep it a plain file-name fragment.
label="$(printf '%s' "$label" | tr -c 'A-Za-z0-9._-' '-' | cut -c1-60)"
label="${label#.}"
[[ -n "$label" ]] || label="run"

repo="$(basename "$(git rev-parse --show-toplevel 2>/dev/null || echo no-repo)")"
repo="$(printf '%s' "$repo" | tr -c 'A-Za-z0-9._-' '-')"
dir="${BCC_AGENT_LOG_DIR:-$HOME/.agent-logs}/$repo"
mkdir -p "$dir" || { echo "run-logged: cannot create log folder $dir" >&2; exit 2; }

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
log="$dir/$stamp-$$-$label.log"
raw="$log.partial"

# The log must be writable BEFORE the command runs; otherwise nothing runs.
if ! { : > "$raw"; } 2>/dev/null; then
  echo "run-logged: cannot write a log in $dir; the command was NOT run" >&2
  exit 2
fi

# Retention: only this script's own log names, only in this folder.
# Finished logs expire after N days; a .partial (left by a run killed with
# SIGKILL, which cannot be trapped) is deleted after 1 day.
days="${BCC_AGENT_LOG_RETENTION_DAYS:-14}"
if [[ "$days" =~ ^[0-9]+$ ]]; then
  find "$dir" -maxdepth 1 -type f -name '[0-9]*T[0-9]*Z-*.log' -mtime "+$days" -delete 2>/dev/null || true
fi
find "$dir" -maxdepth 1 -type f -name '[0-9]*T[0-9]*Z-*.log.partial' -mtime +0 ! -path "$raw" -delete 2>/dev/null || true

# Publish $raw as the masked $log. Never leave unmasked output under the final name.
finalize() {
  if mask "$raw" "$log"; then
    rm -f "$raw"
  else
    rm -f "$log" "$raw"
    echo "run-logged: masking failed; output discarded so nothing unmasked stays on disk" >&2
    log="(none)"
  fi
}

# Interrupted (Ctrl-C, a tool timeout's SIGTERM): still mask and publish what we have.
on_signal() {
  printf '=== run-logged: interrupted by signal %s\n' "$1" >> "$raw"
  finalize
  echo "run-logged: interrupted ($1); partial log=$log" >&2
  exit $(( 128 + $2 ))
}
trap 'on_signal INT 2' INT
trap 'on_signal TERM 15' TERM
trap 'on_signal HUP 1' HUP

start="$(date +%s)"
{
  printf '=== run-logged: label=%s started=%s cwd=%s\n' "$label" "$stamp" "$PWD"
  # Plain %s, not %q: shell-escaping would hide credential shapes from the masking.
  printf '=== command:'; printf ' %s' "$@"; printf '\n'
} > "$raw"

# stdin is closed (< /dev/null) so an interactive prompt fails instead of hanging.
# The command runs in the FOREGROUND on purpose: Ctrl-C then reaches the whole
# process tree (composer -> php phpunit, npx -> node vitest), so nothing keeps
# running unseen on the shared PC. The signal traps above run once it has
# stopped, and still mask and publish the output.
"$@" >> "$raw" 2>&1 < /dev/null
rc=$?
duration=$(( $(date +%s) - start ))
printf '=== run-logged: exit=%s duration=%ss\n' "$rc" "$duration" >> "$raw"
trap - INT TERM HUP
finalize

if [[ -f "$log" ]]; then
  tail -n "${RUN_LOGGED_TAIL:-40}" "$log" | grep -v '^=== run-logged: exit=' || true
fi
printf 'run-logged: exit=%s duration=%ss log=%s\n' "$rc" "$duration" "$log"
exit "$rc"
