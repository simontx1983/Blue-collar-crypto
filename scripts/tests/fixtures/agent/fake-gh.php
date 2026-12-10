<?php
// Fake `gh` for scripts/tests/agent/*.test.sh. Serves fixture files from
// $FAKE_GH_DIR by subcommand; fails loudly on anything it does not know, so a
// new gh call in a script needs a fixture (and a test) before it passes.
//   pr view <n> ...                          -> view-<n>.json
//   pr checks <n> ...                        -> checks-<n>.json (missing file = "no checks", exit 1 like gh)
//   api repos/<o>/<r>/compare/<base>...<head>-> compare-<head7>.json
//   api repos/<o>/<r>/git/ref/heads/main     -> ref-main.json
//   run list ... --commit <sha> ...          -> runs-<sha7>.json (missing = [])
//   run view <id> ... --log                  -> run-log-<id>.txt
// Sequences (for the waiting scripts): `pr checks` and `run list` count their
// calls per fixture name in $FAKE_GH_DIR/.count-<file>; when <file>-<k>.json
// exists for the k-th call it is served instead of <file>.json, and
// <file>-<k>.fail makes that call fail (exit 1, "network error" on stderr).
// Without numbered files the plain file is served every time.
// FAKE_GH_FAIL=1 makes every call fail (exit 1). Always writes a notice to
// stderr: callers must never feed stderr to their JSON parser.
fwrite(STDERR, "warning: fake gh notice on stderr\n");
if (getenv('FAKE_GH_FAIL') === '1') {
    fwrite(STDERR, "HTTP 502: fake failure\n");
    exit(1);
}
$dir = rtrim((string) getenv('FAKE_GH_DIR'), '/');
$a = array_slice($argv, 1);
$sub = ($a[0] ?? '') . ' ' . ($a[1] ?? '');
$serve = static function (string $file, ?string $fallback = null, bool $sequence = false): never {
    global $dir;
    if ($sequence) {
        $counter = "{$dir}/.count-" . preg_replace('/\.json$/', '', $file);
        $k = is_file($counter) ? (int) file_get_contents($counter) + 1 : 1;
        file_put_contents($counter, (string) $k);
        $base = preg_replace('/\.json$/', '', $file);
        if (is_file("{$dir}/{$base}-{$k}.fail")) {
            fwrite(STDERR, "error connecting to api.github.com (fake network error, call {$k})\n");
            exit(1);
        }
        if (is_file("{$dir}/{$base}-{$k}.json")) {
            readfile("{$dir}/{$base}-{$k}.json");
            exit(0);
        }
    }
    $p = "{$dir}/{$file}";
    if (is_file($p)) {
        readfile($p);
        exit(0);
    }
    if ($fallback !== null) {
        echo $fallback;
        exit(0);
    }
    fwrite(STDERR, "fake gh: no fixture {$file}\n");
    exit(1);
};
switch ($sub) {
    case 'pr view':
        $serve('view-' . ($a[2] ?? '0') . '.json');
    case 'pr checks':
        $n = $a[2] ?? '0';
        $counter = "{$dir}/.count-checks-{$n}";
        $k = is_file($counter) ? (int) file_get_contents($counter) + 1 : 1;
        if (!is_file("{$dir}/checks-{$n}.json") && !is_file("{$dir}/checks-{$n}-{$k}.json") && !is_file("{$dir}/checks-{$n}-{$k}.fail")) {
            file_put_contents($counter, (string) $k);
            fwrite(STDERR, "no checks reported on the 'x' branch\n");
            exit(1);
        }
        $serve("checks-{$n}.json", null, true);
    case 'api ' . ($a[1] ?? ''):
        $path = $a[1] ?? '';
        if (preg_match('~/compare/[^.]+\.\.\.([0-9a-f]{7})~', $path, $m)) {
            $serve('compare-' . $m[1] . '.json');
        }
        if (str_ends_with($path, '/git/ref/heads/main')) {
            $serve('ref-main.json');
        }
        fwrite(STDERR, "fake gh: unexpected api path {$path}\n");
        exit(1);
    case 'run list':
        $i = array_search('--commit', $a, true);
        $sha = $i !== false ? substr((string) ($a[$i + 1] ?? ''), 0, 7) : '';
        $serve("runs-{$sha}.json", '[]', true);
    case 'run view':
        $serve('run-log-' . ($a[2] ?? '0') . '.txt');
}
fwrite(STDERR, 'fake gh: unexpected arguments: ' . implode(' ', $a) . "\n");
exit(1);
