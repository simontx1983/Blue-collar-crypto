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
# which is outside every repository. Some rules are security-relevant, and
# these repos are public: never paste individual findings into a PR, issue,
# commit or CI log. Triage them privately.
#
# Always exits 0. This is reporting mode; promotion to enforcement is a
# separate, reviewed change (scripts/ast-grep/README.md).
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

if [[ $# -gt 0 ]]; then
  targets=("$@")
else
  targets=()
  for t in app/public/wp-content/plugins/bcc-core app/public/wp-content/plugins/bcc-trust \
           app/public/wp-content/plugins/bcc-search bcc-frontend/src; do
    [[ -d "$root/$t" ]] && targets+=("$root/$t") || echo "ast-grep-report: skipping missing tree $t" >&2
  done
fi
[[ ${#targets[@]} -gt 0 ]] || { echo "ast-grep-report: nothing to scan" >&2; exit 0; }

out_dir="${BCC_AGENT_LOG_DIR:-$HOME/.agent-logs}/ast-grep"
mkdir -p "$out_dir" || { echo "ast-grep-report: cannot create $out_dir" >&2; exit 0; }
find "$out_dir" -maxdepth 1 -type f -name '[0-9]*T[0-9]*Z-findings.jsonl' -mtime +30 -delete 2>/dev/null || true
out="$out_dir/$(date -u +%Y%m%dT%H%M%SZ)-findings.jsonl"

"$AG" scan -c "$cfg" --json=stream \
  --globs '!**/vendor/**' --globs '!**/node_modules/**' --globs '!**/tests/**' --globs '!**/.next/**' \
  "${targets[@]}" > "$out" 2>/dev/null

echo "ast-grep-report: $(wc -l < "$out" | tr -d ' ') findings (reporting mode; nothing blocks)"
node -e '
  const fs = require("fs");
  const rows = fs.readFileSync(process.argv[1], "utf8").split("\n").filter(Boolean).map(JSON.parse);
  const byRule = {}, byTree = {};
  for (const r of rows) {
    byRule[r.ruleId] = (byRule[r.ruleId] || 0) + 1;
    const f = r.file.replace(/\\/g, "/");
    const tree = (f.match(/(bcc-core|bcc-trust|bcc-search|bcc-frontend)/) || ["other"])[0];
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
blind="${out%-findings.jsonl}-parse-errors.jsonl"
"$AG" scan --inline-rules 'id: parse-error
language: php
rule:
  kind: ERROR' --json=stream \
  --globs '!**/vendor/**' --globs '!**/node_modules/**' --globs '!**/tests/**' \
  "${targets[@]}" > "$blind" 2>/dev/null || true
node -e '
  const fs = require("fs");
  const rows = fs.readFileSync(process.argv[1], "utf8").split("\n").filter(Boolean).map(JSON.parse);
  const files = new Set(rows.map((r) => r.file));
  console.log(`ast-grep-report: blind spots: ${rows.length} PHP parse-error nodes in ${files.size} files (rules cannot see inside them; list: ${process.argv[1]})`);
' "$blind" 2>/dev/null || true
exit 0
