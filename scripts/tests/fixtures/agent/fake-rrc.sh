#!/usr/bin/env bash
# Fake scripts/review-record-check.php for scripts/tests/agent/*.test.sh.
# Prints the real script's output shape; FAKE_RRC_MODE selects pass | fail | error.
# Args: <repo> <pr>; recorded in $FAKE_RRC_ARGS_FILE when set, so a test can
# check what the caller handed over.
[[ -n "${FAKE_RRC_ARGS_FILE:-}" ]] && printf '%s %s\n' "$1" "$2" > "$FAKE_RRC_ARGS_FILE"
case "${FAKE_RRC_MODE:-pass}" in
  pass)
    echo "review-record-check: simontx1983/$1#$2 head abc1234abc1234abc1234abc1234abc1234abc12"
    echo "  implementer (Handoff): some implementer (Codex)"
    echo "  at head: APPROVE           independent   review agent 2 new"
    echo "  at head: APPROVE           security      security agent"
    echo "  PASS: the required reviews are recorded on the PR at its current head."
    echo "  merge: gh pr merge $2 -R simontx1983/$1 --merge --match-head-commit abc1234abc1234abc1234abc1234abc1234abc12"
    exit 0 ;;
  fail)
    echo "review-record-check: simontx1983/$1#$2 head abc1234abc1234abc1234abc1234abc1234abc12"
    echo "  implementer (Handoff): some implementer (Codex)"
    echo "  FAIL: $(printf "%s" "${1##*/}" | tr "[:upper:]" "[:lower:]") needs 1 independent approving reviewer(s) at the current head; found 0"
    echo "  Do not merge."
    exit 1 ;;
  *)
    echo "review-record-check: gh failed (exit 1): fake" >&2
    exit 2 ;;
esac
