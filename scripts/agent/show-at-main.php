<?php
/**
 * show-at-main.php: print a bounded part of one file at a git ref. Run through
 * scripts/agent/show-at-main.sh (which resolves the repo path, fetches and
 * enforces Git Bash); see that file for the output contract.
 *
 * Sources (read-only): `git rev-parse <ref>^{commit}`, `git show <ref>:<path>`,
 * `git ls-tree` for a missing path. The contract's route headings are resolved
 * with parse_contract_endpoints() from scripts/lib/rest-routes.php, the same
 * parser contract-parity-guard.php and bcc-impact.php use (no second parser).
 *
 * Fail closed: an unknown ref or a binary file is exit 2; a selector that
 * matches nothing or a path missing at the ref is exit 1 (never silent). The
 * output names the repo and the path, never a local directory (that goes to
 * stderr only).
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/rest-routes.php';

const MAX_DEFAULT = 6000;
const MAX_CEILING = 20000;
const SYMBOL_AROUND = 40;

function usage(string $msg): never
{
    fwrite(STDERR, "show-at-main: {$msg}\nusage: show-at-main.sh --repo <name> --path <path> (--lines a,b | --heading <text> | --route \"<METHOD /path>\" | --grep <regex> [--context n] | --symbol <Name>) [--ref <ref>] [--no-fetch] [--max-chars <n>]\n");
    exit(2);
}

/** @return array{0:int,1:string,2:string} */
function git(string $dir, array $args): array
{
    $cmd = 'git -C ' . escapeshellarg($dir);
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['MSYS_NO_PATHCONV' => '1'] + getenv());
    if (!is_resource($proc)) {
        return [2, '', 'cannot start git'];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}

/** Heading level (1–6) of a markdown line, 0 when it is not a heading. */
function heading_level(string $line): int
{
    return preg_match('/^(#{1,6})\s+\S/', $line, $m) ? strlen($m[1]) : 0;
}

/** [from, to] (1-based, inclusive) of the section that starts at line $start. */
function section_range(array $lines, int $start): array
{
    $level = heading_level($lines[$start - 1]);
    $n = count($lines);
    $end = $n;
    for ($i = $start; $i < $n; $i++) {           // $i is the 0-based index of line $i+1
        $l = heading_level($lines[$i]);
        if ($l > 0 && $l <= $level) {
            $end = $i;                            // the section ends on the line before this heading
            break;
        }
    }
    while ($end > $start && trim($lines[$end - 1]) === '') {
        $end--;                                   // drop trailing blank lines
    }
    return [$start, $end];
}

function main(array $argv): int
{
    $repo = '';
    $dir = '';
    $path = '';
    $ref = 'origin/main';
    $max = MAX_DEFAULT;
    $selector = null;
    $arg = '';
    $context = 2;
    for ($i = 1; $i < count($argv); $i++) {
        switch ($argv[$i]) {
            case '--repo': $repo = $argv[++$i] ?? ''; break;
            case '--dir': $dir = $argv[++$i] ?? ''; break;
            case '--umbrella': ++$i; break;
            case '--path': $path = $argv[++$i] ?? ''; break;
            case '--ref': $ref = $argv[++$i] ?? ''; break;
            case '--max-chars': $max = (int) ($argv[++$i] ?? 0); break;
            case '--context': $context = (int) ($argv[++$i] ?? 2); break;
            case '--lines': case '--heading': case '--route': case '--grep': case '--symbol':
                if ($selector !== null) {
                    usage('one selector only');
                }
                $selector = substr($argv[$i], 2);
                $arg = $argv[++$i] ?? '';
                break;
            default: usage("unknown argument {$argv[$i]}");
        }
    }
    if ($repo === '' || $dir === '') {
        usage('--repo and --dir are required (show-at-main.sh supplies them)');
    }
    if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..')) {
        usage('--path must be a repo-relative path');
    }
    if ($selector === null || $arg === '') {
        usage('one selector with a value is required');
    }
    if ($max < 200 || $max > MAX_CEILING) {
        usage('--max-chars must be 200..' . MAX_CEILING);
    }

    // the ref, as a full sha
    [$rc, $sha] = git($dir, ['rev-parse', '--verify', '--quiet', "{$ref}^{commit}"]);
    $sha = trim($sha);
    if ($rc !== 0 || !preg_match('/^[0-9a-f]{40}$/', $sha)) {
        fwrite(STDERR, "show-at-main: ref '{$ref}' not found in the {$repo} checkout\n");
        echo "show-at-main: exit=2 unknown_ref ref={$ref} repo={$repo}\n";
        return 2;
    }

    // the file
    [$rc, $content] = git($dir, ['show', "{$ref}:{$path}"]);
    if ($rc !== 0) {
        $parent = str_contains($path, '/') ? dirname($path) : '';
        [$lrc, $listing] = git($dir, ['ls-tree', '--name-only', $parent === '' ? $ref : "{$ref}:{$parent}"]);
        $entries = $lrc === 0 ? array_values(array_filter(explode("\n", trim($listing)), 'strlen')) : [];
        echo "repo={$repo} path={$path} ref={$sha}\n";
        printf("missing at %s: %s\nin %s (%d entries%s):\n", $ref, $path, $parent === '' ? '/' : $parent . '/', count($entries), count($entries) > 50 ? ', first 50 shown' : '');
        foreach (array_slice($entries, 0, 50) as $e) {
            echo "  {$e}\n";
        }
        echo "show-at-main: exit=1 missing={$path} ref={$sha}\n";
        return 1;
    }
    if (str_contains($content, "\0")) {
        echo "show-at-main: exit=2 binary={$path} ref={$sha}\n";
        return 2;
    }
    $lines = explode("\n", $content);
    if ($lines !== [] && end($lines) === '') {
        array_pop($lines);                        // the trailing newline is not a line
    }
    $n = count($lines);
    $total = strlen($content);

    // the selector → one or more [from, to] ranges
    $ranges = [];
    $label = "{$selector}=" . $arg;
    switch ($selector) {
        case 'lines':
            if (!preg_match('/^(\d+)(?:,(\d*))?$/', $arg, $m)) {
                usage('--lines wants a,b or a');
            }
            $a = max(1, (int) $m[1]);
            $b = isset($m[2]) ? ($m[2] === '' ? $n : (int) $m[2]) : $a;
            if ($a > $n) {
                echo "repo={$repo} path={$path} ref={$sha} selector={$label} lines=none of {$n}\n";
                echo "show-at-main: exit=1 matched=0 of {$n} lines scanned (starts past the end)\n";
                return 1;
            }
            $ranges[] = [$a, min($b, $n)];
            break;
        case 'heading':
            $needle = mb_strtolower(trim($arg));
            for ($i = 0; $i < $n; $i++) {
                if (heading_level($lines[$i]) > 0 && str_contains(mb_strtolower($lines[$i]), $needle)) {
                    $ranges[] = section_range($lines, $i + 1);
                    break;
                }
            }
            break;
        case 'route':
            if (!preg_match('/^(GET|POST|PUT|PATCH|DELETE)\s+(\/\S+)$/i', trim($arg), $m)) {
                usage('--route wants "METHOD /path"');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'sam');
            file_put_contents($tmp, $content);
            $endpoints = parse_contract_endpoints($tmp);
            unlink($tmp);
            $wantMethod = strtoupper($m[1]);
            $wantPath = normalize_path($m[2]);
            foreach ($endpoints as $e) {
                if ($e['method'] === $wantMethod && $e['path'] === $wantPath) {
                    $ranges[] = section_range($lines, $e['lineno']);
                    break;
                }
            }
            if ($ranges === []) {
                $label .= ' (' . count($endpoints) . ' route headings in the file)';
            }
            break;
        case 'grep':
            $re = '/' . str_replace('/', '\/', $arg) . '/';
            if (@preg_match($re, '') === false) {
                usage('--grep: invalid regular expression');
            }
            $context = max(0, min(20, $context));
            for ($i = 0; $i < $n; $i++) {
                if (preg_match($re, $lines[$i])) {
                    $from = max(1, $i + 1 - $context);
                    $to = min($n, $i + 1 + $context);
                    if ($ranges !== [] && $from <= $ranges[count($ranges) - 1][1] + 1) {
                        $ranges[count($ranges) - 1][1] = $to;   // merge overlapping or touching blocks
                    } else {
                        $ranges[] = [$from, $to];
                    }
                }
            }
            break;
        case 'symbol':
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $arg)) {
                usage('--symbol wants an identifier');
            }
            $decl = '/^\s*(?:export\s+(?:default\s+)?|abstract\s+|final\s+|readonly\s+|public\s+|private\s+|protected\s+|static\s+|async\s+)*(?:function\s*\*?\s*|class\s+|interface\s+|trait\s+|enum\s+|type\s+|const\s+|let\s+|var\s+)' . preg_quote($arg, '/') . '\b/';
            for ($i = 0; $i < $n; $i++) {
                if (preg_match($decl, $lines[$i])) {
                    $ranges[] = [max(1, $i + 1 - SYMBOL_AROUND), min($n, $i + 1 + SYMBOL_AROUND)];
                    break;
                }
            }
            break;
    }
    if ($ranges === []) {
        echo "repo={$repo} path={$path} ref={$sha} selector={$label} lines=none of {$n}\n";
        echo "show-at-main: exit=1 matched=0 of {$n} lines scanned\n";
        return 1;
    }

    // print, bounded
    $out = '';
    $printed = [];
    $truncated = false;
    $next = '';
    foreach ($ranges as $k => [$from, $to]) {
        if ($k > 0) {
            $out .= "--\n";
        }
        for ($l = $from; $l <= $to; $l++) {
            $line = $lines[$l - 1] . "\n";
            if (strlen($out) + strlen($line) > $max) {
                $truncated = true;
                $next = "--lines {$l}," . $ranges[count($ranges) - 1][1];
                break 2;
            }
            $out .= $line;
            $printed[$k] = [$from, $l];
        }
    }
    $shown = implode(',', array_map(static fn($r) => $r[0] === $r[1] ? (string) $r[0] : "{$r[0]}-{$r[1]}", $printed));
    printf("repo=%s path=%s ref=%s selector=%s lines=%s of %d chars=%d of %d\n", $repo, $path, $sha, $label, $shown, $n, strlen($out), $total);
    echo $out;
    printf("show-at-main: exit=0 lines=%s/%d truncated=%s%s\n", $shown, $n, $truncated ? 'yes' : 'no', $next !== '' ? " next={$next}" : '');
    return 0;
}

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run from CLI.\n");
    exit(2);
}
exit(main($argv));
