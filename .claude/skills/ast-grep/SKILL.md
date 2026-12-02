---
name: ast-grep
description: Structural code search for the BCC repos with ast-grep. Use it to find WordPress hook registrations (add_action/add_filter), REST routes (register_rest_route), $wpdb call shapes, frontend fetch() calls or any syntax pattern, and to run the BCC rule pack in reporting mode. Prefer it over grep when the question is about code structure rather than text. For "where is X defined / who calls X" use the LSP tool first.
---

# ast-grep for BCC

`ast-grep` matches code by its syntax tree, so a pattern finds every call of a given *shape*, whatever the formatting, and ignores comments and strings that merely mention it. It needs no index, so it is never stale and works the same in any worktree.

This file is the single source for both agents. Codex reads it directly (AGENTS.md points here); Claude Code loads it as a skill.

## Which tool to use

| Question | Tool |
|---|---|
| Where is this class or function defined? Who references it? | **LSP** (Claude Code: `goToDefinition`, `findReferences`). PHP needs about 80 s to index bcc-trust on first use, and TypeScript about 45 s to load the project: until then, results can be **empty or incomplete**, so re-check before concluding "unused". Codex has no LSP: use ast-grep or `rg`. |
| Every call or registration of a given shape (hooks, routes, `$wpdb->get_results(...)`, `fetch(...)`) | **ast-grep** |
| A string, config key, log message or comment | `rg` / Grep |

## Setup

- Pinned version: `@ast-grep/cli@0.51.2`. The command is **`ast-grep`**; `sg` is a deprecated alias.
- Run from anywhere; pass the tree(s) to scan as paths.
- Exclusions: when the path you scan is absolute, write globs as `--globs '!**/vendor/**'`, not `'!vendor/**'`, or they silently don't match. Always exclude `vendor/` and `node_modules/`.
- PHP metavariables are **UPPERCASE** (`$HOOK`, `$$$ARGS`); lowercase `$wpdb` is a literal PHP variable.
- Frontend: `-l tsx` covers `.tsx`. For `.ts`, run again with `-l ts`, or use the rule pack, which parses both with TSX.
- Windows/Git Bash: plain-text `ast-grep run` output piped into another command can abort with `fatal runtime error: I/O error`. Use `--json=stream`, or redirect to a file and read that.

## Recipes

Set `P` to the plugins folder and `FE` to `bcc-frontend/src` first.

```bash
# WordPress hooks registered in a plugin (inventory)
ast-grep run -l php -p 'add_action($HOOK, $$$REST)' --globs '!**/vendor/**' --globs '!**/tests/**' "$P/bcc-trust"
ast-grep run -l php -p 'add_filter($HOOK, $$$REST)' --globs '!**/vendor/**' "$P/bcc-core"

# Who hooks a specific action
ast-grep run -l php -p "add_action('bcc_wallet_verified', \$\$\$REST)" --globs '!**/vendor/**' "$P"

# REST routes: namespace, path and arguments (compare with docs/api-contract-v1.md §4)
ast-grep run -l php -p 'register_rest_route($NS, $ROUTE, $$$REST)' --globs '!**/vendor/**' --globs '!**/tests/**' "$P/bcc-trust"

# $wpdb calls of one method
ast-grep run -l php -p '$wpdb->get_results($$$ARGS)' --globs '!**/vendor/**' "$P/bcc-trust"

# Frontend: raw fetch outside the API client
ast-grep run -l ts -p 'fetch($$$ARGS)' --globs '!**/lib/api/**' --globs '!**/*.test.*' "$FE"
ast-grep run -l tsx -p 'fetch($$$ARGS)' --globs '!**/*.test.*' "$FE"

# Machine-readable output: one JSON object per match, with file, range and metavariables
ast-grep run -l php -p 'register_rest_route($NS, $ROUTE, $$$REST)' --json=stream "$P/bcc-search"
```

## The BCC rule pack (reporting mode)

The rules live in `scripts/ast-grep/` (see its README). They cover REST permission callbacks, interpolated SQL, possible N+1 queries, empty catch blocks, `@` suppression, deprecated functions, request data in logs, and frontend raw `fetch` and empty catch.

```bash
bash scripts/ast-grep-report.sh                     # from the umbrella; counts only
ast-grep test -c scripts/ast-grep/sgconfig.yml --skip-snapshot-tests   # rule tests
```

Nothing in the pack blocks. The report prints counts and writes full findings to `~/.agent-logs/ast-grep/`, outside every repo. **Some findings are security-relevant and the repos are public:** never paste findings, or per-rule counts from the real code, into a PR, issue, commit or CI log. Report them to the coordinator privately. The script exits 2 for a usage problem (a named path missing, nothing to scan, or no log folder) and 3 if the scan itself failed, so a failed scan never reads as "0 findings".

## Adding or changing a rule

1. §11 first: make sure the check isn't already enforced. `arch-guardrails.sh` covers raw `$wpdb` outside repositories, `SELECT *` and unbounded queries; `endpoint-exposure-guard.php` covers credentials reaching outputs; `contract-parity-guard.php` covers routes against the contract.
2. Add the rule to `scripts/ast-grep/rules/*.yml` with a `message` and a `note` that states its blind spots. Severity `hint`, `info` or `warning` only.
3. Add `valid` and `invalid` cases to `scripts/ast-grep/rule-tests/rules-test.yml`, including the look-alikes it must not flag. Run `ast-grep test`.
4. Run the report and sample the findings for precision before proposing promotion.
