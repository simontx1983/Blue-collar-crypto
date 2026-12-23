<?php
// Fake `gh` for scripts/tests/review-record-check.test.sh (live-path tests).
//   pr view ...                          -> $FAKE_GH_DIR/view.json
//   api repos/.../files --jq F           -> $FAKE_GH_DIR/files.json (a REST array), filtered through jq;
//                                           exit 1 when that file is absent.
//   api graphql -F query=@<file> --jq F  -> $FAKE_GH_DIR/graphql-comments.json or graphql-reviews.json,
//                                           a RAW GraphQL page, filtered through the real `jq -r F`.
// The query must request every field the fixture page's nodes carry, so a
// regression that drops one (e.g. lastEditedAt) from the query fails here,
// and the script's own jq filter is what projects the page.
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
if (($args[0] ?? '') === 'api' && preg_match('#^repos/[^/]+/[^/]+/pulls/\d+/files$#', $args[1] ?? '')) {
    $at = array_search('--jq', $args, true);
    if (!is_file($dir . '/files.json') || $at === false) {
        fwrite(STDERR, "HTTP 502: fake failure\n");
        exit(1);
    }
    passthru('jq -r ' . escapeshellarg($args[$at + 1]) . ' ' . escapeshellarg($dir . '/files.json'), $rc);
    exit($rc);
}
if (($args[0] ?? '') !== 'api' || ($args[1] ?? '') !== 'graphql') {
    fwrite(STDERR, 'fake gh: unexpected arguments: ' . implode(' ', $args) . "\n");
    exit(1);
}
$query = '';
$filter = null;
for ($i = 0; $i < count($args); $i++) {
    if (str_starts_with($args[$i], 'query=@')) {
        $query = (string) @file_get_contents(substr($args[$i], 7));
    }
    if ($args[$i] === '--jq') {
        $filter = $args[$i + 1] ?? null;
    }
}
$conn = str_contains($query, 'comments(first: 100') ? 'comments' : (str_contains($query, 'reviews(first: 100') ? 'reviews' : '');
if ($conn === '' || $filter === null) {
    fwrite(STDERR, "fake gh: query names no known connection, or no --jq filter\n");
    exit(1);
}
$page = (string) @file_get_contents("{$dir}/graphql-{$conn}.json");
$data = json_decode($page, true);
$nodes = $data['data']['repository']['pullRequest'][$conn]['nodes'] ?? null;
if (!is_array($nodes)) {
    fwrite(STDERR, "fake gh: fixture graphql-{$conn}.json is not a GraphQL page\n");
    exit(1);
}
foreach ($nodes as $n) {
    foreach (array_keys($n) as $field) {
        if (!preg_match('/\b' . preg_quote($field, '/') . '\b/', $query)) {
            fwrite(STDERR, "fake gh: the query does not request field '{$field}'\n");
            exit(1);
        }
    }
}
$proc = proc_open('jq -r ' . escapeshellarg($filter), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($proc)) {
    fwrite(STDERR, "fake gh: jq not available\n");
    exit(1);
}
fwrite($pipes[0], $page);
fclose($pipes[0]);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$rc = proc_close($proc);
if ($rc !== 0) {
    fwrite(STDERR, "fake gh: jq failed: {$err}\n");
    exit(1);
}
echo $out;
