# PHPCS security report

A **non-blocking** report of WordPress Coding Standards' security sniffs over
bcc-core, bcc-search and bcc-trust. It counts findings in these sniff groups:

- `WordPress.Security.EscapeOutput`: output escaping;
- `WordPress.Security.NonceVerification`: nonce checks;
- `WordPress.Security.ValidatedSanitizedInput`: input validation and sanitising;
- `WordPress.Security.SafeRedirect`: redirects;
- `WordPress.DB.PreparedSQL` and `WordPress.DB.PreparedSQLPlaceholders`: prepared SQL.

Style sniffs are deliberately left out (`bcc-security.xml`).

## Rules

- **It never blocks a merge.** The workflow (`.github/workflows/phpcs-security-report.yml`)
  is `continue-on-error`, findings never fail it, and it is not a required
  check. It runs weekly, on pushes to `main`, and on demand.
- **Public output is counts by sniff only.** All five repositories are
  public, and so are their CI logs and step summaries. The CI mode prints the
  per-sniff count table and nothing else: no file names, lines or messages, no
  artifacts, no PR comments.
- **Detailed findings stay off GitHub.** Triage runs locally, and the full
  report is written outside any repository. A finding that looks like a real
  vulnerability goes privately to the coordinator, who records it in the
  private tracker; it is never described in a public issue, PR, commit or
  comment until the fix is in production (see `docs/ai/SECURITY.md`).
- **The toolchain lives here only.** It is pinned in `composer.json` and
  `composer.lock`, and no plugin gains a dependency.

## Running it

```bash
cd scripts/phpcs && composer install && cd ../..

# Counts by sniff, as CI prints them
bash scripts/phpcs/report.sh ci app/public/wp-content/plugins/bcc-core

# Counts, plus every finding as CSV, written OUTSIDE this repository
bash scripts/phpcs/report.sh local /path/outside/repo/core.csv app/public/wp-content/plugins/bcc-core
```

Scan a fresh export of a plugin's `origin/main` (`git archive`), not the
shared plugin checkout, which may be on another branch.

## Reading the counts

Expect a high baseline. The repositories pass prepared SQL strings and
trusted SQL fragments between methods, and WPCS can't follow that, so
`PreparedSQL.NotPrepared` and `InterpolatedNotPrepared` are mostly noise.
`EscapeOutput.ExceptionNotEscaped` covers exception messages that become
JSON, not HTML. The useful signal is a count that **rises**: a new sniff
appearing, or a jump in one, points at code worth a look.

## Updating the pins

Check the current releases on Packagist, update the exact versions in
`composer.json`, run `composer update`, and commit both files. WPCS 3.x needs
PHP_CodeSniffer 3.x.
