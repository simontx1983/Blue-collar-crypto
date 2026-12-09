#!/usr/bin/env bash
# dependency-audit.sh — report-only dependency audit for the BCC repos.
#
# Runs `composer audit` for each plugin and `npm audit` for bcc-frontend
# against the lock files at a git ref (default origin/main, fetched first;
# each repo's line names the SHA audited and says when the fetch failed or was
# skipped) and prints COUNTS BY SEVERITY only. The full reports go outside
# every repo, to $BCC_AUDIT_OUT (default ~/.agent-metrics/dependency-audit/).
#
# Local on purpose: the repos are public, and so are their CI logs. It refuses
# to run under CI, never fails (always exits 0), and never prints a package
# name. A real finding goes to the coordinator, who mints the tracker number
# (docs/ai/CONVENTIONS.md "Dependency updates").
#
# Usage: bash scripts/dependency-audit.sh [--ref <git-ref>] [--no-fetch] [--gh]
#   --ref       ref to audit in every repo (default origin/main)
#   --no-fetch  don't `git fetch origin` first
#   --gh        also print each repo's open Dependabot alert counts (gh api)
#
# Run it from the main umbrella checkout, which has the plugin and frontend
# checkouts beside it. Elsewhere (a fresh worktree has neither), point
# BCC_PLUGINS_DIR and BCC_FRONTEND_DIR at them.

set -u

# Git Bash: php, composer and git need /c/... paths converted, so path
# conversion stays on for the whole script. show() turns it off for its one
# `git show ref:path` call.
unset MSYS_NO_PATHCONV

if [ -n "${GITHUB_ACTIONS:-}" ] || [ -n "${CI:-}" ]; then
  echo "dependency-audit: local only (CI logs on these repos are public); skipped."
  exit 0
fi

REF="origin/main"; FETCH=1; GH=0
while [ $# -gt 0 ]; do
  case "$1" in
    --ref)
      if [ $# -ge 2 ]; then REF="$2"; shift 2
      else echo "dependency-audit: --ref needs a value; auditing origin/main"; shift
      fi ;;
    --no-fetch) FETCH=0; shift ;;
    --gh) GH=1; shift ;;
    *) echo "dependency-audit: unknown option $1 (ignored)"; shift ;;
  esac
done

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PLUGINS_DIR="${BCC_PLUGINS_DIR:-$ROOT/app/public/wp-content/plugins}"
FRONTEND_DIR="${BCC_FRONTEND_DIR:-$ROOT/bcc-frontend}"
OUT_BASE="${BCC_AUDIT_OUT:-${HOME:+$HOME/.agent-metrics/dependency-audit}}"
if [ -z "$OUT_BASE" ]; then
  echo "dependency-audit: no report directory (HOME is unset); set BCC_AUDIT_OUT. Nothing run."
  exit 0
fi
OUT="$OUT_BASE/$(date +%Y-%m-%d)"
mkdir -p "$OUT" 2>/dev/null || { echo "dependency-audit: cannot create $OUT; nothing run."; exit 0; }
WORK="$(mktemp -d 2>/dev/null || echo "$OUT/.work")"; mkdir -p "$WORK"
trap 'rm -rf "$WORK"' EXIT

# git show REF:path. Git Bash would rewrite "ref:path" as a Windows path list,
# so path conversion is off for this one git call (composer needs it ON). With
# conversion off a /c/... path means nothing to git, hence the cd.
show() { ( cd "$1" && MSYS_NO_PATHCONV=1 git show "$REF:$2" 2>/dev/null ); }

# Fetch, then name what will be audited: the ref's SHA, and whether it is
# known to be fresh.
fresh() {
  local how="fetched"
  if [ "$FETCH" != 1 ]; then
    how="not fetched (--no-fetch): audited a possibly stale $REF"
  elif ! git -C "$1" fetch -q origin 2>/dev/null; then
    how="FETCH FAILED: audited a possibly stale $REF"
  fi
  echo "$(git -C "$1" rev-parse --short=8 "$REF" 2>/dev/null || echo '?') ($how)"
}

# Counts by severity from a composer or npm JSON report: one line, no names.
count() { php -r '
  $j = json_decode((string) @file_get_contents($argv[1]), true);
  if (!is_array($j)) { echo "unavailable (no report)"; exit; }
  $c = ["critical"=>0,"high"=>0,"medium"=>0,"low"=>0,"unknown"=>0];
  if ($argv[2] === "npm") {
    $v = $j["metadata"]["vulnerabilities"] ?? null;
    if (!is_array($v)) { echo "unavailable (" . ($j["error"]["code"] ?? "no metadata") . ")"; exit; }
    $c["critical"] = (int) ($v["critical"] ?? 0); $c["high"] = (int) ($v["high"] ?? 0);
    $c["medium"] = (int) ($v["moderate"] ?? 0); $c["low"] = (int) ($v["low"] ?? 0) + (int) ($v["info"] ?? 0);
  } else {
    foreach (($j["advisories"] ?? []) as $list) {
      foreach ((array) $list as $a) {
        $s = strtolower((string) ($a["severity"] ?? ""));
        $s = $s === "moderate" ? "medium" : $s;
        $c[isset($c[$s]) ? $s : "unknown"]++;
      }
    }
    $c["abandoned"] = is_array($j["abandoned"] ?? null) ? count($j["abandoned"]) : 0;
  }
  $parts = []; foreach ($c as $k => $n) { $parts[] = "$k=$n"; } echo implode(" ", $parts);
' "$1" "$2"; }

echo "dependency-audit @ $REF  (full reports: $OUT)"

for p in bcc-core bcc-search bcc-trust; do
  repo="$PLUGINS_DIR/$p"; d="$WORK/$p"; mkdir -p "$d"
  if [ ! -d "$repo/.git" ] && [ ! -f "$repo/.git" ]; then echo "  $p composer: unavailable (no checkout at $repo)"; continue; fi
  echo "  $p @ $(fresh "$repo")"
  if ! show "$repo" composer.json > "$d/composer.json" || ! show "$repo" composer.lock > "$d/composer.lock"; then
    echo "  $p composer: unavailable (no composer.json/lock at $REF)"; continue
  fi
  for mode in prod all; do
    flag=""; [ "$mode" = prod ] && flag="--no-dev"
    ( cd "$d" && composer audit --locked $flag --format=json --no-interaction > "$OUT/$p-composer-$mode.json" 2> "$OUT/$p-composer-$mode.err" )
    if [ ! -s "$OUT/$p-composer-$mode.json" ] && grep -q "No packages" "$OUT/$p-composer-$mode.err" 2>/dev/null; then
      echo "  $p composer ($mode): no packages to audit"
    else
      echo "  $p composer ($mode, advisories): $(count "$OUT/$p-composer-$mode.json" composer)"
    fi
  done
done

repo="$FRONTEND_DIR"; d="$WORK/bcc-frontend"; mkdir -p "$d"
if [ -d "$repo/.git" ] || [ -f "$repo/.git" ]; then
  echo "  bcc-frontend @ $(fresh "$repo")"
  if show "$repo" package.json > "$d/package.json" && show "$repo" package-lock.json > "$d/package-lock.json"; then
    for mode in prod all; do
      flag=""; [ "$mode" = prod ] && flag="--omit=dev"
      ( cd "$d" && npm audit --package-lock-only $flag --json > "$OUT/bcc-frontend-npm-$mode.json" 2>/dev/null )
      echo "  bcc-frontend npm ($mode, vulnerable packages): $(count "$OUT/bcc-frontend-npm-$mode.json" npm)"
    done
  else
    echo "  bcc-frontend npm: unavailable (no package.json/lock at $REF)"
  fi
else
  echo "  bcc-frontend npm: unavailable (no checkout at $repo)"
fi

if [ "$GH" = 1 ]; then
  for repo in "$ROOT" "$PLUGINS_DIR/bcc-core" "$PLUGINS_DIR/bcc-search" "$PLUGINS_DIR/bcc-trust" "$FRONTEND_DIR"; do
    slug="$(git -C "$repo" remote get-url origin 2>/dev/null | sed -E 's#^https://github.com/##; s#^git@github.com:##; s#\.git$##')"
    [ -n "$slug" ] || continue
    line="$(MSYS_NO_PATHCONV=1 gh api "repos/$slug/dependabot/alerts?state=open&per_page=100" --paginate \
      --jq '.[] | .security_advisory.severity' 2>/dev/null | sort | uniq -c | awk '{printf "%s=%s ", $2, $1}')"
    echo "  $slug Dependabot open alerts (one per advisory and manifest): ${line:-none (or unavailable)}"
  done
fi

exit 0
