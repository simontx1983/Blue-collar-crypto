#!/usr/bin/env bash
#
# run-logged.sh: run a command, keep its COMPLETE output in a log file,
# and report its real exit code.
#
# Usage:
#   bash scripts/run-logged.sh <label> -- <command> [args...]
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
#   ${BCC_AGENT_LOG_RETENTION_DAYS:-14} days are deleted from that folder.
#   Only files named like this script's logs are touched.
#
# Sensitive data: before the log is saved, common credential shapes are
#   masked (bearer tokens, JWTs, GitHub tokens, sk- API keys, AWS access
#   key ids, PEM private key blocks). This is best effort, not a guarantee:
#   don't print secrets in tests.

set -uo pipefail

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

# Retention: only this script's own log names, only in this folder.
days="${BCC_AGENT_LOG_RETENTION_DAYS:-14}"
if [[ "$days" =~ ^[0-9]+$ ]]; then
  find "$dir" -maxdepth 1 -type f -name '[0-9]*T[0-9]*Z-*.log' -mtime "+$days" -delete 2>/dev/null || true
fi

start="$(date +%s)"
{
  printf '=== run-logged: label=%s started=%s cwd=%s\n' "$label" "$stamp" "$PWD"
  # Plain %s, not %q: shell-escaping would hide credential shapes from the masking below.
  printf '=== command:'; printf ' %s' "$@"; printf '\n'
} > "$raw"

"$@" >> "$raw" 2>&1 < /dev/null
rc=$?
duration=$(( $(date +%s) - start ))
printf '=== run-logged: exit=%s duration=%ss\n' "$rc" "$duration" >> "$raw"

# Mask common credential shapes, then publish the log under its final name.
if sed -E \
  -e 's/(Authorization:[[:space:]]*Bearer[[:space:]]+)[A-Za-z0-9._~+\/=-]+/\1[REDACTED]/g' \
  -e 's/eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/[REDACTED_JWT]/g' \
  -e 's/(gh[pousr]_|github_pat_)[A-Za-z0-9_]{20,}/[REDACTED_GITHUB_TOKEN]/g' \
  -e 's/sk-[A-Za-z0-9_-]{20,}/[REDACTED_API_KEY]/g' \
  -e 's/AKIA[0-9A-Z]{16}/[REDACTED_AWS_KEY_ID]/g' \
  -e 's/-----BEGIN [A-Z ]*PRIVATE KEY-----.*-----END [A-Z ]*PRIVATE KEY-----/[REDACTED_PRIVATE_KEY]/g' \
  -e '/-----BEGIN [A-Z ]*PRIVATE KEY-----/,/-----END [A-Z ]*PRIVATE KEY-----/c\[REDACTED_PRIVATE_KEY]' \
  "$raw" > "$log"
then
  rm -f "$raw"
else
  # Never publish unmasked output under the final name.
  rm -f "$log"
  echo "run-logged: masking failed; unmasked output left at $raw (delete it when done)" >&2
  log="$raw"
fi

tail -n "${RUN_LOGGED_TAIL:-40}" "$log" | grep -v '^=== run-logged: exit=' || true
printf 'run-logged: exit=%s duration=%ss log=%s\n' "$rc" "$duration" "$log"
exit "$rc"
