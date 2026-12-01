#!/usr/bin/env bash
# Non-blocking PHPCS security report (scripts/phpcs/README.md).
#
#   report.sh ci <dir>...                  counts by sniff only
#   report.sh local <report-file> <dir>... counts, plus every finding as CSV
#                                          in <report-file>, which must be
#                                          outside this repository
#
# CI mode prints ONLY the per-sniff count table (--report=source): no file
# names, no lines, no messages. CI logs on a public repository are public.
# Local mode is for private triage; its full report never goes into a repo.
#
# Report-only: findings never fail the run. A PHPCS processing error (exit 3
# or above) is passed on, so a broken run is visible rather than silent.
set -u

here="$(cd "$(dirname "$0")" && pwd)"
phpcs="$here/vendor/squizlabs/php_codesniffer/bin/phpcs"
standard="$here/bcc-security.xml"

if [ ! -f "$phpcs" ]; then
    echo "report.sh: run 'composer install' in $here first" >&2
    exit 3
fi

mode="${1:-}"
shift || true

extra=()
case "$mode" in
    ci)
        ;;
    local)
        report_file="${1:-}"
        shift || true
        if [ -z "$report_file" ]; then
            echo "report.sh: local mode needs a report file path" >&2
            exit 2
        fi
        repo_root="$(cd "$here/../.." && pwd)"
        report_dir="$(cd "$(dirname "$report_file")" && pwd)"
        case "$report_dir/" in
            "$repo_root"/*)
                echo "report.sh: the full report must be written outside this repository" >&2
                exit 2
                ;;
        esac
        # CSV (file, line, column, type, message, sniff code), with paths
        # relative to the first directory scanned: one finding per row, so
        # it sorts and filters cleanly during triage.
        extra=("--report-csv=$report_file" "--basepath=${1:-.}")
        ;;
    *)
        echo "usage: report.sh ci <dir>... | report.sh local <report-file> <dir>..." >&2
        exit 2
        ;;
esac

if [ "$#" -eq 0 ]; then
    echo "report.sh: name at least one directory to scan" >&2
    exit 2
fi

# -s prints full sniff codes (WordPress.DB.PreparedSQL.NotPrepared), so the
# table reads unambiguously; --report-width keeps them from being cut short.
php "$phpcs" --standard="$standard" --report=source --report-width=120 -s --no-colors -q "${extra[@]}" "$@"
status=$?

# 0 = clean, 1/2 = findings (report-only), 3+ = PHPCS could not run.
if [ "$status" -ge 3 ]; then
    echo "report.sh: PHPCS exited with $status (processing error)" >&2
    exit "$status"
fi
exit 0
