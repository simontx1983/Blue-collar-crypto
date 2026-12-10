#!/usr/bin/env bash
#
# pr-status.sh: the state of one or more pull requests in one call.
#
# Usage (Git Bash on Windows; plain bash elsewhere):
#   bash scripts/agent/pr-status.sh --repo <name> --pr <n> [--pr <n> ...] [options]
#
#   --repo <name>       umbrella | bcc-core | bcc-search | bcc-trust | bcc-frontend
#   --pr <n>            PR number; repeat for several
#   --no-base-check     skip the "which main did the green run test" log lookup
#   --hold-file <path>  a freeze/hold marker; default <umbrella>/.claude/state/HOLD
#
# Prints, per PR, one key=value line per fact (head, draft, state, mergeable,
# behind, base_ci_head, checks, vercel, reviews_at_head, record_check,
# scan_report, closing_refs, fe_trailer, implementer, handoff_sha,
# handoff_stale, hold, ready), then one verdict line:
#   pr-status: exit=0 prs=<n> ready=<n>
# ready=1 means every merge-gate precondition this script can see is green.
# It is a report: it never merges, comments, closes or pushes.
#
# Exit 0 = facts gathered (read ready= per PR); 2 = could not gather (gh
# failed, unknown repo). It replaces the hand-typed cluster from the
# merge-gate and pr-review skills (gh pr view / checks / api compare / body
# greps / review-record-check), each of which cost one tool call and one
# re-sent context. Logic lives in pr-status.php (JSON parsing); this wrapper
# resolves the repo and enforces Git Bash; the library turns MSYS path
# conversion off for gh calls only, so the paths handed to php stay convertible.

set -u
. "$(dirname "$0")/lib/common.sh"
bcc_require_bash

repo=""; args=()
while [[ $# -gt 0 ]]; do
  case "$1" in
    --repo) repo="${2:-}"; shift 2 ;;
    -h|--help) sed -n '2,25p' "$0"; exit 0 ;;
    *) args+=("$1"); shift ;;
  esac
done
[[ -n "$repo" ]] || { echo "pr-status: --repo is required" >&2; exit 2; }
full="$(bcc_repo_full "$repo")" || exit 2
root="$(bcc_umbrella_root)"

exec php "$root/scripts/agent/pr-status.php" --repo "$repo" --repo-full "$full" --umbrella "$root" "${args[@]}"
