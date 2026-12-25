#!/usr/bin/env bash
#
# show-at-main.sh: a bounded read of one file as it is at origin/main.
#
# Usage:
#   Windows (always Git Bash, never WSL's bash; the owner's rule for every scripts/agent usage line):
#     "C:\Program Files\Git\bin\bash.exe" scripts/agent/show-at-main.sh --repo <name> --path <repo-relative> <selector> [options]
#   Linux CI:
#     bash scripts/agent/show-at-main.sh --repo <name> --path <repo-relative> <selector> [options]
#
#   --repo <name>        umbrella | bcc-core | bcc-search | bcc-trust | bcc-frontend
#   --path <path>        file path inside that repo
#   one selector:
#     --lines a,b          line range (b may be omitted for "to the end")
#     --heading "<text>"   the markdown section whose heading contains the text,
#                          up to the next heading of the same or a higher level
#     --route "<METHOD /path>"  the contract section for a REST route (same
#                          resolver as contract-parity-guard: scripts/lib/rest-routes.php)
#     --grep <regex> [--context n]  matching lines with n lines of context (default 2)
#     --symbol <Name>      the first TS/PHP declaration of Name, 40 lines around it
#   --ref <ref>          default origin/main (a sha or branch is fine)
#   --no-fetch           skip the `git fetch origin` that keeps origin/main current
#   --max-chars <n>      default 6000, ceiling 20000; more is cut at a line end
#
# Prints one header line (repo, path, the ref's full sha, selector, lines, chars),
# the text, then one verdict line:
#   show-at-main: exit=0 lines=<a-b>/<N> truncated=<yes|no> [next=--lines <b+1>,<end>]
#   show-at-main: exit=1 matched=0 of <N> lines scanned      (selector found nothing)
#   show-at-main: exit=1 missing=<path> ...                  (not at that ref; the parent folder is listed)
#   show-at-main: exit=2 ...                                 (ref not fetchable, binary file, unknown repo)
# It reads the git object, never the working tree, so what it shows is what
# main holds, not a stale shared checkout. Read-only. Logic lives in
# show-at-main.php; this wrapper resolves the repo path, fetches, enforces Git Bash.

set -u
. "$(dirname "$0")/lib/common.sh"
bcc_require_bash

repo=""; args=(); fetch=1
while [[ $# -gt 0 ]]; do
  case "$1" in
    --repo) repo="${2:-}"; shift 2 ;;
    --no-fetch) fetch=0; shift ;;
    -h|--help) sed -n '2,33p' "$0"; exit 0 ;;
    *) args+=("$1"); shift ;;
  esac
done
[[ -n "$repo" ]] || { echo "show-at-main: --repo is required" >&2; exit 2; }
dir="$(bcc_repo_path "$repo")" || exit 2
[[ -d "$dir/.git" || -f "$dir/.git" ]] || { echo "show-at-main: no git checkout for $repo" >&2; echo "show-at-main: exit=2 no_checkout repo=$repo"; exit 2; }
root="$(bcc_umbrella_root)"

if (( fetch == 1 )); then
  if ! git -C "$dir" fetch -q origin 2>/dev/null; then
    echo "show-at-main: git fetch origin failed for $repo (use --no-fetch to read what is already fetched)" >&2
    echo "show-at-main: exit=2 fetch_failed repo=$repo"
    exit 2
  fi
fi

exec php "$root/scripts/agent/show-at-main.php" --repo "$repo" --dir "$dir" --umbrella "$root" "${args[@]}"
