# BCC ast-grep rule pack

Structural checks for the BCC plugins and frontend, written for [ast-grep](https://ast-grep.github.io/) `0.51.2`. **All rules are in reporting mode:** they inform, and none of them blocks a merge.

How to search with ast-grep, and when to use it instead of the LSP or grep: [`.claude/skills/ast-grep/SKILL.md`](../../.claude/skills/ast-grep/SKILL.md).

## Run it

```bash
bash scripts/ast-grep-report.sh                                       # counts per rule and per tree
ast-grep test -c scripts/ast-grep/sgconfig.yml --skip-snapshot-tests    # rule tests (also run in CI)
```

The report scans `bcc-core`, `bcc-trust`, `bcc-search` and `bcc-frontend/src` under the umbrella checkout, skipping `vendor/`, `node_modules/`, `tests/` and `.next/`. It prints **counts only** and writes the full findings to `~/.agent-logs/ast-grep/` (outside every repo; kept for 30 days).

**Findings stay private.** Several rules are security-relevant and these repositories are public. Never paste findings, or per-rule counts from the real code, into a PR, issue, commit message or CI log. That is why CI runs the rule *tests* (synthetic snippets) but not a scan of the real code.

Exit status: 0 = report produced (findings never fail it); 2 = usage problem (a named path doesn't exist, nothing to scan, or the log folder can't be created); 3 = the scan itself failed, so no counts are printed. The report also prints how much PHP the grammar couldn't parse (inline-HTML admin templates), because no rule can see inside those regions.

## Rules

| Rule | Lang | Severity | Flags |
|---|---|---|---|
| `rest-route-missing-permission-callback` | PHP | warning | An endpoint array of `register_rest_route()` (has `'callback'`) without `permission_callback`, checked per endpoint |
| `rest-route-public` | PHP | info | Inventory of endpoints with `permission_callback => '__return_true'` (auth, if any, must be in the callback) |
| `wpdb-interpolated-sql` | PHP | warning | A variable or `implode()` after `=`, `<`, `>`, `LIKE '`, `IN (`, `VALUES (`, `LIMIT` or `OFFSET` in SQL passed straight to `$wpdb` |
| `db-query-in-loop` | PHP | hint | `$wpdb` reads and `get_posts/get_users/get_comments/get_terms` in a loop body (possible N+1; never to be enforced) |
| `empty-catch-php` | PHP | info | `catch` with an empty body (a comment-only body counts as documented) |
| `error-suppression` | PHP | hint | `@` on a call whose result is thrown away (cleanup like `@unlink` excluded) |
| `deprecated-php-wp-functions` | PHP | warning | Calls to deprecated or removed PHP/WordPress functions |
| `request-data-in-logs` | PHP | warning | Request superglobals or `WP_REST_Request` params/body/headers passed to `error_log`, `print_r`, `var_export`, `var_dump`, `trigger_error` or `Logger::*` |
| `fe-raw-fetch` | TS/TSX | warning | `fetch()` outside `src/lib/api`, excluding route handlers, the auth bridge and same-origin `/api/auth/*` |
| `fe-empty-catch` | TS/TSX | info | Empty `catch` body or empty promise `.catch(() => {})` |

Function-name rules also match fully qualified calls (`\register_rest_route()`). Each rule's `note` in `rules/*.yml` lists its blind spots.

**Not repeated here** (already enforced elsewhere):
- `bcc-trust/scripts/arch-guardrails.sh`: raw `$wpdb` outside repositories, `SELECT *`, unbounded queries, no UI in PHP;
- `bcc-trust/scripts/endpoint-exposure-guard.php`: credential values reaching outputs;
- `scripts/contract-parity-guard.php`: REST routes against `docs/api-contract-v1.md`.

## Promoting a rule to enforcement

A rule moves from reporting to blocking only through a reviewed PR that shows:
1. **Precision of at least 90%** on the real code, measured by classifying every finding as true positive, low-risk true positive or false positive. A sample is acceptable only if its one-sided 95% lower bound reaches 90%: at least 29 randomly chosen findings with no false positive. Twelve out of twelve correct only shows about 78%. Record the results privately, not in this repo.
2. **The existing true positives are fixed, or explicitly allow-listed** with a reason, so that enforcement starts at zero.
3. **Rule tests** covering the look-alikes the rule must not flag.
4. **An enforcement point that keeps findings private,** e.g. a local or pre-merge check that prints file:line only to the author, until the codebase is clean for that rule.

## Adding a rule

See the skill's "Adding or changing a rule". Every rule needs a `message`, a `note` stating its blind spots, and `valid`/`invalid` cases in `rule-tests/rules-test.yml`.
