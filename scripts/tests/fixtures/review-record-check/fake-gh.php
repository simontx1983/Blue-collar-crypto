<?php
// Fake `gh` for scripts/tests/review-record-check.test.sh (live-path tests).
// Serves canned, already-projected output from $FAKE_GH_DIR:
//   pr view ...                 -> view.json
//   api ... /issues/N/comments  -> issues.jsonl
//   api ... /pulls/N/reviews    -> reviews.jsonl
// Always writes a warning to stderr, which must never reach the JSON parser.
// FAKE_GH_FAIL=1 makes every call fail (exit 1).
fwrite(STDERR, "warning: fake gh notice on stderr\n");
if (getenv('FAKE_GH_FAIL') === '1') {
    fwrite(STDERR, "HTTP 502: fake failure\n");
    exit(1);
}
$dir = (string) getenv('FAKE_GH_DIR');
$args = implode(' ', array_slice($argv, 1));
if (($argv[1] ?? '') === 'pr' && ($argv[2] ?? '') === 'view') {
    readfile($dir . '/view.json');
} elseif (($argv[1] ?? '') === 'api' && str_contains($args, '/issues/')) {
    readfile($dir . '/issues.jsonl');
} elseif (($argv[1] ?? '') === 'api' && str_contains($args, '/pulls/')) {
    readfile($dir . '/reviews.jsonl');
} else {
    fwrite(STDERR, "fake gh: unexpected arguments: {$args}\n");
    exit(1);
}
