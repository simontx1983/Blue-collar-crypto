#!/usr/bin/env bash
#
# wait-ci.sh: wait for CI in one tool call and print only what changed.
#
# Usage:
#   Windows (always Git Bash, never WSL's bash; the owner's rule for every scripts/agent usage line):
#     "C:\Program Files\Git\bin\bash.exe" scripts/agent/wait-ci.sh --repo <name> (--pr <n> | --main --sha <sha>) [options]
#   Linux CI:
#     bash scripts/agent/wait-ci.sh --repo <name> (--pr <n> | --main --sha <sha>) [options]
#
#   --repo <name>       umbrella | bcc-core | bcc-search | bcc-trust | bcc-frontend
#   --pr <n>            wait for every check of the PR (Vercel included on bcc-frontend)
#   --main --sha <sha>  wait for main's CI run at that commit, and on a plugin
#                       repo for the staging Deploy run it triggers
#   --deadline <s>      give up after this many seconds (default 540: under the
#                       10-minute tool cap); --interval <s> poll spacing (default 30, min 15)
#   --state <file>      remember the states seen, so a re-run prints only new transitions
#   --monitor           print the one command to hand to the Monitor tool, then exit 0
#
# Prints one line per transition, `t=<s> <check>=<old>→<new>`, then one verdict:
#   wait-ci: exit=0 all_pass sha=<sha> runs=<ids>
#   wait-ci: exit=1 failed=<names> ...  (a failed or cancelled check, a skipped Deploy, a missing Vercel)
#   wait-ci: exit=2 gh_failed            (never 0 on a network error)
#   wait-ci: exit=3 timeout pending=<names> resume=<this command again>
# It waits and reports; it never merges, re-runs, cancels or comments.
#
# Replaces the sleep-and-poll turns (each of which re-sent the whole context),
# `gh run list --limit 1` (which can return the previous run) and
# `gh pr checks --watch` (which can exit 0 on a network error; CONVENTIONS trap 14).
# Logic lives in wait-ci.php; this wrapper resolves the repo and enforces Git Bash.

set -u
. "$(dirname "$0")/lib/common.sh"
bcc_require_bash

repo=""; args=(); monitor=0
while [[ $# -gt 0 ]]; do
  case "$1" in
    --repo) repo="${2:-}"; shift 2 ;;
    --monitor) monitor=1; shift ;;
    -h|--help) sed -n '2,29p' "$0"; exit 0 ;;
    *) args+=("$1"); shift ;;
  esac
done
[[ -n "$repo" ]] || { echo "wait-ci: --repo is required" >&2; exit 2; }
full="$(bcc_repo_full "$repo")" || exit 2
root="$(bcc_umbrella_root)"

if (( monitor == 1 )); then
  # The Monitor tool runs this and feeds each printed line back; no loop in the agent's turn.
  if [[ "${OS:-}" == "Windows_NT" ]]; then
    printf '"C:\\Program Files\\Git\\bin\\bash.exe" scripts/agent/wait-ci.sh --repo %s' "$repo"
  else
    printf 'bash scripts/agent/wait-ci.sh --repo %s' "$repo"
  fi
  printf ' %s' "${args[@]}"; printf '\n'
  exit 0
fi

exec php "$root/scripts/agent/wait-ci.php" --repo "$repo" --repo-full "$full" "${args[@]}"
