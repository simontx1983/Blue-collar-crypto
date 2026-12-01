<?php
// Fake `gh` for scripts/tests/review-record-check.test.sh (live-path tests).
// Serves canned, already-projected output from $FAKE_GH_DIR:
//   pr view ...                                   -> view.json
//   api graphql ... -F query=@<file with comments> -> comments.jsonl
//   api graphql ... -F query=@<file with reviews>  -> reviews.jsonl
// Always writes a warning to stderr, which must never reach the JSON parser.
// FAKE_GH_FAIL=1 makes every call fail (exit 1).
fwrite(STDERR, "warning: fake gh notice on stderr\n");
if (getenv('FAKE_GH_FAIL') === '1') {
    fwrite(STDERR, "HTTP 502: fake failure\n");
    exit(1);
}
$dir = (string) getenv('FAKE_GH_DIR');
$args = array_slice($argv, 1);
if (($args[0] ?? '') === 'pr' && ($args[1] ?? '') === 'view') {
    readfile($dir . '/view.json');
    exit(0);
}
if (($args[0] ?? '') === 'api' && ($args[1] ?? '') === 'graphql') {
    $query = '';
    foreach ($args as $a) {
        if (str_starts_with($a, 'query=@')) {
            $query = (string) @file_get_contents(substr($a, 7));
        }
    }
    if (str_contains($query, 'comments(first: 100')) {
        readfile($dir . '/comments.jsonl');
        exit(0);
    }
    if (str_contains($query, 'reviews(first: 100')) {
        readfile($dir . '/reviews.jsonl');
        exit(0);
    }
}
fwrite(STDERR, 'fake gh: unexpected arguments: ' . implode(' ', $args) . "\n");
exit(1);
