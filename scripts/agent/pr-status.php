<?php
/**
 * pr-status.php: gather one PR's merge-gate facts and print them as key=value
 * lines. Run through scripts/agent/pr-status.sh (which resolves the repo and
 * the Git Bash environment); see that file for the output contract.
 *
 * Sources (all read-only):
 *   gh pr view --json ...                 head, draft, state, mergeable, body, commits, closing refs
 *   gh pr checks --json name,state,bucket check states (Vercel included)
 *   gh api repos/<r>/compare/<base>...<head>   behind_by
 *   gh api repos/<r>/git/ref/heads/main   current main (for base_is_main)
 *   gh run list --commit <head> --json    the PR's CI run; gh run view --log for "HEAD is now at ... Merge <head> into <base>"
 *   php scripts/review-record-check.php   reviews at head, PASS/FAIL, Implementer (reused, not reimplemented)
 *
 * Fail closed. A failure of `gh pr view` or of the main-ref lookup exits 2
 * (nothing can be said about the PR). A failure of a secondary call
 * (compare, checks, run list, run view) prints `unknown` for that fact and
 * forces ready=no; `gh pr checks` reporting "no checks" is a real state
 * (checks_total=0, ready=no). A PR with no checks, an unchecked or stale CI
 * base, a base branch other than main, or any HOLD file present (even an
 * empty one) is never ready=yes. Frontend rules (Vercel check, no
 * Co-Authored-By trailer) are decided from the resolved owner/repo name.
 *
 * Test overrides: BCC_GH_CMD (a fake gh), BCC_RRC_CMD (a fake record check).
 */

declare(strict_types=1);

const RRC_DEFAULT = 'php %s'; // %s = the quoted path of review-record-check.php

function usage(string $msg): never
{
    fwrite(STDERR, "pr-status: {$msg}\nusage: pr-status.sh --repo <name> --pr <n> [--pr <n>...] [--no-base-check] [--hold-file <path>]\n");
    exit(2);
}

/** @return array{0:int,1:string,2:string} */
function run(string $cmd): array
{
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [2, '', 'cannot start: ' . $cmd];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}

function gh_cmd(): string
{
    $o = getenv('BCC_GH_CMD');
    return $o !== false && $o !== '' ? $o : 'gh';
}

/** gh that must succeed: exit 2 otherwise (fail closed). */
function gh(array $args): string
{
    $cmd = gh_cmd();
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    [$rc, $out, $err] = run($cmd);
    if ($err !== '') {
        fwrite(STDERR, $err); // gh's own notices stay diagnostics, never facts
    }
    if ($rc !== 0) {
        fwrite(STDERR, "pr-status: gh failed (exit {$rc}) for: " . implode(' ', $args) . "\n");
        echo "pr-status: exit=2 gh_failed\n";
        exit(2);
    }
    return $out;
}

/** gh that may fail: returns [rc, stdout, stderr]. */
function gh_try(array $args): array
{
    $cmd = gh_cmd();
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    [$rc, $out, $err] = run($cmd);
    if ($err !== '') {
        fwrite(STDERR, $err);
    }
    return [$rc, $out, $err];
}

function json(string $raw, string $what): mixed
{
    $v = json_decode($raw, true);
    if ($v === null && trim($raw) !== 'null') {
        fwrite(STDERR, "pr-status: {$what}: not JSON\n");
        echo "pr-status: exit=2 bad_json={$what}\n";
        exit(2);
    }
    return $v;
}

function kv(string $k, string|int|bool|null $v): void
{
    if (is_bool($v)) {
        $v = $v ? 'yes' : 'no';
    }
    echo $k, '=', $v ?? '', "\n";
}

/** The "## Handoff" section of a PR body (fenced code removed). */
function handoff_section(string $body): string
{
    $body = preg_replace('/```.*?```/s', '', $body) ?? $body;
    if (!preg_match('/^##\s*Handoff\s*$(.*?)(?=^##\s|\z)/msi', $body, $m)) {
        return '';
    }
    return $m[1];
}

function main(array $argv): int
{
    $repo = '';
    $full = '';
    $umbrella = '';
    $prs = [];
    $baseCheck = true;
    $hold = null;
    for ($i = 1; $i < count($argv); $i++) {
        switch ($argv[$i]) {
            case '--repo': $repo = $argv[++$i] ?? ''; break;
            case '--repo-full': $full = $argv[++$i] ?? ''; break;
            case '--umbrella': $umbrella = $argv[++$i] ?? ''; break;
            case '--pr': $prs[] = $argv[++$i] ?? ''; break;
            case '--no-base-check': $baseCheck = false; break;
            case '--hold-file': $hold = $argv[++$i] ?? ''; break;
            default: usage("unknown argument {$argv[$i]}");
        }
    }
    if ($repo === '' || $full === '' || $umbrella === '') {
        usage('--repo, --repo-full and --umbrella are required (pr-status.sh supplies them)');
    }
    if ($prs === []) {
        usage('at least one --pr <n>');
    }
    foreach ($prs as $p) {
        if (!ctype_digit($p)) {
            usage("PR number expected, got '{$p}'");
        }
    }
    $hold ??= $umbrella . '/.claude/state/HOLD';
    $holdPresent = is_file($hold);
    $holdText = '';
    if ($holdPresent) {
        foreach (preg_split('/\R/', (string) file_get_contents($hold)) ?: [] as $line) {
            if (trim($line) !== '') {
                $holdText = trim($line);
                break;
            }
        }
        if ($holdText === '') {
            $holdText = 'present';
        }
    }
    $isFrontend = str_ends_with(strtolower($full), '/bcc-frontend');
    $rrc = getenv('BCC_RRC_CMD');
    $rrc = $rrc !== false && $rrc !== '' ? $rrc : sprintf(RRC_DEFAULT, escapeshellarg($umbrella . '/scripts/review-record-check.php'));

    $mainSha = '';
    if ($baseCheck) {
        $ref = json(gh(['api', "repos/{$full}/git/ref/heads/main"]), 'ref main');
        $mainSha = strtolower((string) ($ref['object']['sha'] ?? ''));
    }

    $ready = 0;
    foreach ($prs as $n) {
        $n = (int) $n;
        $view = json(gh(['pr', 'view', (string) $n, '-R', $full, '--json',
            'number,headRefOid,isDraft,state,mergeable,mergeStateStatus,baseRefName,headRefName,body,closingIssuesReferences,commits,url']), "pr view {$n}");
        $head = strtolower((string) ($view['headRefOid'] ?? ''));
        $body = (string) ($view['body'] ?? '');
        $base = (string) ($view['baseRefName'] ?? 'main');

        kv('pr', $n);
        kv('url', (string) ($view['url'] ?? ''));
        kv('head', $head);
        kv('draft', (bool) ($view['isDraft'] ?? true));
        kv('state', (string) ($view['state'] ?? 'UNKNOWN'));
        kv('mergeable', (string) ($view['mergeable'] ?? 'UNKNOWN'));
        kv('merge_state', (string) ($view['mergeStateStatus'] ?? 'UNKNOWN'));
        kv('base_branch', $base);
        $unknown = []; // facts a secondary gh call could not supply; any of them keeps ready=no

        // behind main
        [$rc, $cmp] = gh_try(['api', "repos/{$full}/compare/{$base}...{$head}"]);
        $behind = $rc === 0 ? (int) ((json_decode($cmp, true) ?? [])['behind_by'] ?? -1) : -1;
        if ($behind < 0) {
            $unknown[] = 'behind';
        }
        kv('behind', $behind >= 0 ? $behind : 'unknown');

        // checks ("no checks reported" is a real state, not a failure)
        [$rc, $raw, $err] = gh_try(['pr', 'checks', (string) $n, '-R', $full, '--json', 'name,state,bucket']);
        $checks = $rc === 0 ? (json_decode($raw, true) ?? []) : [];
        if ($rc !== 0 && !preg_match('/no checks reported/i', $err)) {
            $unknown[] = 'checks';
        }
        $counts = ['pass' => 0, 'fail' => 0, 'pending' => 0, 'skipping' => 0, 'cancel' => 0];
        $failed = [];
        $vercel = 'n/a';
        foreach ($checks as $c) {
            $b = (string) ($c['bucket'] ?? 'pending');
            $counts[$b] = ($counts[$b] ?? 0) + 1;
            if ($b === 'fail' || $b === 'cancel') {
                $failed[] = (string) ($c['name'] ?? '?');
            }
            if (preg_match('/vercel/i', (string) ($c['name'] ?? ''))) {
                $vercel = $b;
            }
        }
        $total = count($checks);
        kv('checks_total', $total);
        kv('checks', sprintf('pass=%d fail=%d pending=%d skipping=%d cancel=%d', $counts['pass'], $counts['fail'], $counts['pending'], $counts['skipping'], $counts['cancel']));
        kv('checks_failed', implode(',', $failed));
        kv('vercel', $vercel);

        // which main did the PR's CI run test
        $baseCiHead = 'skipped';
        $baseIsMain = 'skipped';
        if ($baseCheck) {
            $baseCiHead = 'unknown';
            $baseIsMain = 'unknown';
            [$rc, $runsRaw] = gh_try(['run', 'list', '-R', $full, '--commit', $head, '--json', 'databaseId,name,event,status,conclusion', '--limit', '20']);
            $runs = $rc === 0 ? (json_decode($runsRaw, true) ?? []) : [];
            if ($rc !== 0) {
                $unknown[] = 'base_ci_run';
            }
            $run = null;
            foreach ($runs as $r) {
                if (($r['event'] ?? '') === 'pull_request' && preg_match('/\bCI\b/i', (string) ($r['name'] ?? ''))) {
                    $run = $r;
                    break;
                }
            }
            if ($run === null) {
                foreach ($runs as $r) {
                    if (($r['event'] ?? '') === 'pull_request') {
                        $run = $r;
                        break;
                    }
                }
            }
            if ($run === null) {
                kv('base_ci_run', 'none');
            } elseif (($run['status'] ?? '') !== 'completed') {
                kv('base_ci_run', (string) ($run['databaseId'] ?? '?') . ' in_progress');
            } else {
                kv('base_ci_run', (string) ($run['databaseId'] ?? '?'));
                [$rc, $log] = gh_try(['run', 'view', (string) ($run['databaseId'] ?? ''), '-R', $full, '--log']);
                if ($rc !== 0) {
                    $unknown[] = 'base_ci_head';
                }
                if ($rc === 0 && preg_match('/HEAD is now at [0-9a-f]+ Merge [0-9a-f]+ into ([0-9a-f]{7,40})/i', $log, $m)) {
                    $baseCiHead = strtolower($m[1]);
                    $baseIsMain = $mainSha !== '' && str_starts_with($mainSha, $baseCiHead) ? 'yes' : 'no';
                }
            }
        }
        kv('base_ci_head', $baseCiHead);
        kv('main_sha', $mainSha !== '' ? $mainSha : 'skipped');
        kv('base_is_main', $baseIsMain);

        // review record (reused script)
        // the record check takes <repo | owner/repo>; the umbrella's short name
        // is not its GitHub name, so always hand it the full one
        [$rrcRc, $rrcOut] = run($rrc . ' ' . escapeshellarg($full) . ' ' . $n);
        $reviews = [];
        $implementer = 'missing';
        $firstFail = '';
        foreach (preg_split('/\R/', $rrcOut) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^at head:\s+(APPROVE|CHANGES REQUESTED|MALFORMED)\s+(\S+)\s+(.+)$/', $line, $m)) {
                $reviews[] = $m[2] . ':' . str_replace(' ', '_', $m[3]) . ':' . str_replace(' ', '_', $m[1]);
            } elseif (preg_match('/^implementer \(Handoff\):\s*(.+)$/i', $line, $m)) {
                $implementer = $m[1];
            } elseif ($firstFail === '' && preg_match('/^FAIL:\s*(.+)$/', $line, $m)) {
                $firstFail = $m[1];
            }
        }
        if ($implementer === 'missing' && preg_match('/^\s*-\s*\*\*Implementer:\*\*\s*(.+?)\s*$/mi', $body, $m)) {
            $implementer = $m[1]; // the record check did not get that far; read the Handoff line ourselves
        }
        $record = $rrcRc === 0 ? 'PASS' : ($rrcRc === 1 ? 'FAIL: ' . ($firstFail !== '' ? $firstFail : 'see review-record-check') : 'ERROR: review-record-check exit ' . $rrcRc);
        kv('reviews_at_head', implode(',', $reviews));
        kv('record_check', $record);
        kv('implementer', $implementer);

        // body and commits
        $scan = (bool) preg_match('/CROSS-CODEBASE SCAN REPORT/', $body);
        $closing = count($view['closingIssuesReferences'] ?? []);
        $trailer = 'n/a';
        if ($isFrontend) {
            $trailer = 'clean';
            foreach ($view['commits'] ?? [] as $c) {
                if (preg_match('/co-authored-by/i', (string) ($c['messageBody'] ?? '') . "\n" . (string) ($c['messageHeadline'] ?? ''))) {
                    $trailer = 'found';
                    break;
                }
            }
        }
        $section = handoff_section($body);
        $handoffSha = '';
        if (preg_match('/@\s*`?([0-9a-f]{7,40})\b/i', $section, $m) || preg_match('/\b([0-9a-f]{7,40})\b/', $section, $m)) {
            $handoffSha = strtolower($m[1]);
        }
        kv('scan_report', $scan);
        kv('closing_refs', $closing);
        kv('fe_trailer', $trailer);
        kv('handoff_section', $section !== '');
        kv('handoff_sha', $handoffSha !== '' ? $handoffSha : 'missing');
        kv('handoff_stale', $handoffSha === '' ? 'unknown' : (str_starts_with($head, $handoffSha) ? 'no' : 'yes'));
        kv('hold', $holdPresent ? $holdText : 'none');
        kv('unknown', $unknown === [] ? 'none' : implode(',', $unknown));

        $isReady = ($view['state'] ?? '') === 'OPEN'
            && !($view['isDraft'] ?? true)
            && ($view['mergeable'] ?? '') === 'MERGEABLE'
            && $record === 'PASS'
            && $scan
            && $closing === 0
            && $trailer !== 'found'
            && $total > 0
            && $counts['fail'] === 0 && $counts['cancel'] === 0 && $counts['pending'] === 0
            && (!$isFrontend || $vercel === 'pass')
            && $base === 'main'
            && $baseIsMain === 'yes'
            && $unknown === []
            && !$holdPresent;
        kv('ready', $isReady);
        if ($isReady) {
            $ready++;
        }
        echo "\n";
    }
    printf("pr-status: exit=0 prs=%d ready=%d\n", count($prs), $ready);
    return 0;
}

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run from CLI.\n");
    exit(2);
}
exit(main($argv));
