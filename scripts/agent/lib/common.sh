#!/usr/bin/env bash
#
# scripts/agent/lib/common.sh: shared conventions for the deterministic agent
# library under scripts/agent/. Source it; do not run it.
#
#   . "$(dirname "$0")/lib/common.sh"
#
# What it gives a script:
#   bcc_require_bash          refuse to run under WSL/cmd on Windows (Git Bash only)
#   bcc_umbrella_root         absolute path of the umbrella checkout this file lives in
#   bcc_repo_full <name>      owner/repo on GitHub for a short repo name
#   bcc_repo_path <name>      the shared checkout of that repo on this machine
#   bcc_log_dir <name>        the log folder scripts/run-logged.sh uses, checked writable
#   bcc_lock <name> <max-age-s> / bcc_unlock   one heavy run at a time, no flock needed
#   bcc_gh <args...>          gh with path conversion off and the test override honoured
#   bcc_kv <key> <value>      one "key=value" fact line on stdout
#   bcc_verdict <script> <exit> [facts...]     the single verdict line, then exit
#
# Output contract (every script in scripts/agent/): facts as key=value lines,
# then exactly one verdict line "<script>: exit=<n> <facts>". Exit 0 = the
# verdict is true, 1 = it is false and the facts say why, 2 = could not decide
# (tool missing, empty result, unexpected shape). Nothing else goes to stdout;
# the local log path, when there is one, goes to stderr so it is never pasted
# into a PR (docs/ai/CONVENTIONS.md: no local log paths in public repos).
#
# Environment (same names as the existing scripts):
#   BCC_GH_CMD            gh replacement for tests (scripts/review-record-check.php)
#   BCC_AGENT_LOG_DIR     log root, default $HOME/.agent-logs (scripts/run-logged.sh)
#   BCC_PLUGINS_DIR       plugin checkouts root (scripts/cadence-pressure-guard.sh)
#   BCC_FRONTEND_DIR      frontend checkout (same)
#
# Windows notes (why these exist): from PowerShell, `bash` is the WSL launcher,
# not Git Bash, so a script that silently ran there would see different tools,
# auth and paths. Git Bash rewrites arguments that look like POSIX paths
# (origin/main:docs/x.md, repos/o/r/compare/a...b), which breaks git and gh;
# MSYS_NO_PATHCONV=1 turns that off for one call. Git Bash has no flock.

set -u

# Stop a script that was launched by something other than Git Bash on Windows.
# On Linux/macOS (CI) this is a no-op.
bcc_require_bash() {
  if [[ "${OS:-}" == "Windows_NT" ]]; then
    local os_name
    os_name="$(uname -o 2>/dev/null || true)"
    if [[ "$os_name" != "Msys" && "$os_name" != "Cygwin" ]]; then
      echo "common.sh: this script needs Git Bash on Windows (uname -o = $os_name)." >&2
      echo "  run it as: \"C:\\Program Files\\Git\\bin\\bash.exe\" scripts/agent/<script>.sh ..." >&2
      exit 2
    fi
  fi
}

# The umbrella checkout: two levels above this file's folder.
bcc_umbrella_root() {
  local here
  here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  (cd "$here/../../.." && pwd)
}

# Short repo name -> owner/repo. The umbrella repo is not named after its folder.
bcc_repo_full() {
  case "${1:-}" in
    umbrella|Blue-collar-crypto) echo "simontx1983/Blue-collar-crypto" ;;
    bcc-core|bcc-search|bcc-trust|bcc-frontend) echo "simontx1983/$1" ;;
    simontx1983/*) echo "$1" ;;
    *) echo "common.sh: unknown repo '${1:-}' (umbrella, bcc-core, bcc-search, bcc-trust, bcc-frontend)" >&2; return 2 ;;
  esac
}

# Short repo name -> the shared checkout on this machine. Same mapping and
# overrides as the PHP guards (BCC_PLUGINS_DIR, BCC_FRONTEND_DIR).
bcc_repo_path() {
  local root
  root="$(bcc_umbrella_root)"
  case "${1:-}" in
    umbrella|Blue-collar-crypto) echo "$root" ;;
    bcc-core|bcc-search|bcc-trust) echo "${BCC_PLUGINS_DIR:-$root/app/public/wp-content/plugins}/$1" ;;
    bcc-frontend) echo "${BCC_FRONTEND_DIR:-$root/bcc-frontend}" ;;
    *) echo "common.sh: unknown repo '${1:-}'" >&2; return 2 ;;
  esac
}

# Log folder for a repo, created and checked writable. Prints the path.
# Fails closed (exit 2) like run-logged.sh: a run whose evidence cannot be kept
# must not start. Codex sandboxes may deny writes outside the workspace.
bcc_log_dir() {
  local dir="${BCC_AGENT_LOG_DIR:-$HOME/.agent-logs}/${1:-agent}"
  mkdir -p "$dir" 2>/dev/null || { echo "common.sh: cannot create log folder (set BCC_AGENT_LOG_DIR to a writable path)" >&2; return 2; }
  local probe="$dir/.write-probe-$$"
  : > "$probe" 2>/dev/null || { echo "common.sh: log folder not writable: set BCC_AGENT_LOG_DIR" >&2; return 2; }
  rm -f "$probe"
  echo "$dir"
}

# mkdir-based lock: bcc_lock <name> <max-age-seconds>. Succeeds (0) when the
# lock is taken; fails (1) when another live run holds it. A lock whose owner
# PID is gone, or which is older than max-age (a tool timeout killed the
# holder), is stale and is taken over.
BCC_LOCK_DIR=""
bcc_lock() {
  local name="${1:?lock name}" max_age="${2:-900}"
  local root="${BCC_AGENT_LOG_DIR:-$HOME/.agent-logs}/locks"
  mkdir -p "$root" 2>/dev/null || return 2
  local dir="$root/$name.lock"
  local now; now="$(date +%s)"
  if mkdir "$dir" 2>/dev/null; then
    printf '%s %s\n' "$$" "$now" > "$dir/owner"
    BCC_LOCK_DIR="$dir"
    return 0
  fi
  local pid started alive=0
  if read -r pid started < "$dir/owner" 2>/dev/null && [[ "$started" =~ ^[0-9]+$ ]]; then
    if [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null; then alive=1; fi
  else
    # No owner file yet: another taker is between its mkdir and its write.
    # Count it as alive and age the lock by the directory itself, so a
    # half-written lock is never taken over while it is fresh.
    pid=""; started="$(stat -c %Y "$dir" 2>/dev/null || echo "$now")"; alive=1
  fi
  local age=$(( now - ${started:-0} ))
  if (( alive == 1 )) && (( age < max_age )); then
    echo "common.sh: lock '$name' held by pid $pid for ${age}s" >&2
    return 1
  fi
  # stale: take it over
  rm -rf "$dir" 2>/dev/null
  mkdir "$dir" 2>/dev/null || return 1
  printf '%s %s\n' "$$" "$now" > "$dir/owner"
  BCC_LOCK_DIR="$dir"
  echo "common.sh: took over stale lock '$name' (pid ${pid:-?}, age ${age}s)" >&2
  return 0
}
bcc_unlock() {
  [[ -n "$BCC_LOCK_DIR" && -d "$BCC_LOCK_DIR" ]] && rm -rf "$BCC_LOCK_DIR"
  BCC_LOCK_DIR=""
}

# gh with Git Bash path conversion off (ref:path and API paths survive) and
# the test override honoured. BCC_GH_CMD may hold a command with arguments.
bcc_gh() {
  local cmd="${BCC_GH_CMD:-gh}"
  # shellcheck disable=SC2086
  MSYS_NO_PATHCONV=1 $cmd "$@"
}

# One fact line. Values keep their spaces; keys never have any.
bcc_kv() { printf '%s=%s\n' "$1" "${2:-}"; }

# The verdict line, then exit with that code.
bcc_verdict() {
  local script="${1:?script}" code="${2:?exit}"; shift 2
  printf '%s: exit=%s' "$script" "$code"
  local f; for f in "$@"; do printf ' %s' "$f"; done
  printf '\n'
  exit "$code"
}
