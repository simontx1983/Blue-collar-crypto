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
$serve = static function (string $file, ?string $fallback = null): never {
    global $dir;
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
        if (!is_file("{$dir}/checks-{$n}.json")) {
            fwrite(STDERR, "no checks reported on the 'x' branch\n");
            exit(1);
        }
        $serve("checks-{$n}.json");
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
        $serve("runs-{$sha}.json", '[]');
    case 'run view':
        $serve('run-log-' . ($a[2] ?? '0') . '.txt');
}
fwrite(STDERR, 'fake gh: unexpected arguments: ' . implode(' ', $a) . "\n");
exit(1);
