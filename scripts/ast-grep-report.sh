#!/usr/bin/env bash
#
# ast-grep-report.sh: run the BCC ast-grep rule pack in REPORTING MODE.
#
# Usage (from the umbrella checkout):
#   bash scripts/ast-grep-report.sh                 # bcc-core, bcc-trust, bcc-search, bcc-frontend/src
#   bash scripts/ast-grep-report.sh <path> [...]    # specific trees
#
# Output on screen: finding COUNTS per rule and per tree, nothing else.
# Full findings (file, line, rule, message) are written to
#   ${BCC_AGENT_LOG_DIR:-$HOME/.agent-logs}/ast-grep/<UTC time>-findings.jsonl
# which is outside every repository, and kept for 30 days. Some rules are
# security-relevant and these repos are public: never paste findings, or
# per-rule counts from the real code, into a PR, issue, commit or CI log.
# Triage them privately.
#
# Exit status:
#   0  report produced (findings never fail the run: reporting mode)
#   2  usage problem: a path you named does not exist, nothing to scan, or
#      the log folder cannot be created
#   3  the scan itself failed (bad rule file, ast-grep error). The counts
#      would be meaningless, so none are printed.
# A missing ast-grep binary prints a notice and exits 0 (optional tooling).
#
# Needs `ast-grep` on PATH (pinned 0.51.2), or AST_GREP=/path/to/ast-grep.

set -uo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
cfg="$root/scripts/ast-grep/sgconfig.yml"
AG="${AST_GREP:-ast-grep}"

if ! command -v "$AG" >/dev/null 2>&1; then
  echo "ast-grep-report: ast-grep not found (install @ast-grep/cli@0.51.2 or set AST_GREP). No report." >&2
  exit 0
fi

targets=()
if [[ $# -gt 0 ]]; then
  for t in "$@"; do
    [[ -e "$t" ]] || { echo "ast-grep-report: no such path: $t" >&2; exit 2; }
    targets+=("$t")
  done
else
  for t in app/public/wp-content/plugins/bcc-core app/public/wp-content/plugins/bcc-trust \
           app/public/wp-content/plugins/bcc-search bcc-frontend/src; do
    [[ -d "$root/$t" ]] && targets+=("$root/$t") || echo "ast-grep-report: skipping missing tree $t" >&2
  done
fi
[[ ${#targets[@]} -gt 0 ]] || { echo "ast-grep-report: nothing to scan" >&2; exit 2; }

out_dir="${BCC_AGENT_LOG_DIR:-$HOME/.agent-logs}/ast-grep"
mkdir -p "$out_dir" || { echo "ast-grep-report: cannot create $out_dir" >&2; exit 2; }
find "$out_dir" -maxdepth 1 -type f \( -name '[0-9]*T[0-9]*Z-findings.jsonl' -o -name '[0-9]*T[0-9]*Z-parse-errors.jsonl' -o -name '[0-9]*T[0-9]*Z-scan-stderr.txt' \) \
  -mtime +30 -delete 2>/dev/null || true
stamp="$(date -u +%Y%m%dT%H%M%SZ)"
out="$out_dir/$stamp-findings.jsonl"
err="$out_dir/$stamp-scan-stderr.txt"

"$AG" scan -c "$cfg" --json=stream \
  --globs '!**/vendor/**' --globs '!**/node_modules/**' --globs '!**/tests/**' --globs '!**/.next/**' \
  "${targets[@]}" > "$out" 2> "$err"
rc=$?
if [[ $rc -ne 0 ]]; then
  echo "ast-grep-report: the scan FAILED (ast-grep exit $rc); no counts. First lines of its error output:" >&2
  head -n 5 "$err" >&2
  rm -f "$out"
  exit 3
fi
rm -f "$err"

echo "ast-grep-report: $(wc -l < "$out" | tr -d ' ') findings (reporting mode; nothing blocks)"
node -e '
  const fs = require("fs");
  const rows = fs.readFileSync(process.argv[1], "utf8").split("\n").filter(Boolean).map(JSON.parse);
  const byRule = {}, byTree = {};
  for (const r of rows) {
    byRule[r.ruleId] = (byRule[r.ruleId] || 0) + 1;
    const f = r.file.replace(/\\/g, "/");
    const m = f.match(/wp-content\/plugins\/(bcc-core|bcc-trust|bcc-search)\//) || f.match(/(bcc-frontend)\/src\//);
    const tree = m ? m[1] : "other";
    byTree[tree] = (byTree[tree] || 0) + 1;
  }
  console.log("by rule:");
  for (const [k, v] of Object.entries(byRule).sort((a, b) => b[1] - a[1])) console.log(`  ${String(v).padStart(5)}  ${k}`);
  console.log("by tree:");
  for (const [k, v] of Object.entries(byTree).sort((a, b) => b[1] - a[1])) console.log(`  ${String(v).padStart(5)}  ${k}`);
' "$out" 2>/dev/null || echo "ast-grep-report: (node not found; counts unavailable)"
echo "ast-grep-report: full findings (private, local only): $out"

# Blind-spot canary: PHP the grammar cannot parse (mostly admin view templates
# mixing inline HTML and PHP). No rule can see inside these regions, so a zero
# from a PHP rule means "none in the parsed code", not "none".
blind="$out_dir/$stamp-parse-errors.jsonl"
if "$AG" scan --inline-rules 'id: parse-error
language: php
rule:
  kind: ERROR' --json=stream \
  --globs '!**/vendor/**' --globs '!**/node_modules/**' --globs '!**/tests/**' \
  "${targets[@]}" > "$blind" 2>/dev/null; then
  node -e '
    const fs = require("fs");
    const rows = fs.readFileSync(process.argv[1], "utf8").split("\n").filter(Boolean).map(JSON.parse);
    const files = new Set(rows.map((r) => r.file));
    console.log(`ast-grep-report: blind spots: ${rows.length} PHP parse-error nodes in ${files.size} files (rules cannot see inside them; list: ${process.argv[1]})`);
  ' "$blind" 2>/dev/null || true
else
  echo "ast-grep-report: blind-spot scan failed; coverage unknown" >&2
fi
exit 0
