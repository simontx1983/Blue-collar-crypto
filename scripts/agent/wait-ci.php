<?php
/**
 * wait-ci.php: poll GitHub for a PR's checks or main's runs at a commit, print
 * only transitions, finish with one verdict line. Run through wait-ci.sh (which
 * resolves the repo and the Git Bash environment); see that file for the
 * output contract.
 *
 * Sources (all read-only):
 *   gh pr view --json headRefOid          the PR head (for sha= and the run list)
 *   gh pr checks --json name,state,bucket  check states; bucket pass|fail|pending|skipping|cancel
 *   gh run list --commit <sha> --json ...  the runs at that commit (never --limit 1)
 *
 * Decisions: fail or cancel → exit 1 at once (the gate is lost; waiting on is
 * waste); skipping is reported but does not block; "no checks reported" is
 * pending until the deadline; on bcc-frontend a Vercel check must exist and
 * pass; on a plugin repo in --main mode a Deploy run must complete with success
 * (skipped or failed → exit 1); any gh failure → exit 2, never 0; deadline →
 * exit 3 with the command to resume. The loop sleeps inside this process, so
 * the caller spends one tool call, not one per poll.
 *
 * Test overrides: BCC_GH_CMD (a fake gh); BCC_WAIT_FAKE_CLOCK=1 (no real sleep,
 * time advances by the interval per poll).
 */

declare(strict_types=1);

function usage(string $msg): never
{
    fwrite(STDERR, "wait-ci: {$msg}\nusage: wait-ci.sh --repo <name> (--pr <n> | --main --sha <sha>) [--deadline <s>] [--interval <s>] [--state <file>]\n");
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

/** @return array{0:int,1:string,2:string} */
function gh(array $args): array
{
    $o = getenv('BCC_GH_CMD');
    $cmd = $o !== false && $o !== '' ? $o : 'gh';
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    [$rc, $out, $err] = run($cmd);
    if ($err !== '') {
        fwrite(STDERR, $err);
    }
    return [$rc, $out, $err];
}

final class Clock
{
    private int $virtual = 0;
    public function __construct(private readonly bool $fake, private readonly int $start) {}
    public function elapsed(): int
    {
        return $this->fake ? $this->virtual : time() - $this->start;
    }
    public function wait(int $s): void
    {
        if ($this->fake) {
            $this->virtual += $s;
        } else {
            sleep($s);
        }
    }
}

function fail(int $code, string $facts): never
{
    echo "wait-ci: exit={$code} {$facts}\n";
    exit($code);
}

function main(array $argv): int
{
    $repo = '';
    $full = '';
    $pr = null;
    $mainMode = false;
    $sha = '';
    $deadline = 540;
    $interval = 30;
    $stateFile = null;
    $resume = [];
    for ($i = 1; $i < count($argv); $i++) {
        switch ($argv[$i]) {
            case '--repo': $repo = $argv[++$i] ?? ''; break;
            case '--repo-full': $full = $argv[++$i] ?? ''; break;
            case '--pr': $pr = $argv[++$i] ?? ''; $resume[] = '--pr ' . $pr; break;
            case '--main': $mainMode = true; $resume[] = '--main'; break;
            case '--sha': $sha = strtolower($argv[++$i] ?? ''); $resume[] = '--sha ' . $sha; break;
            case '--deadline': $deadline = (int) ($argv[++$i] ?? 0); $resume[] = '--deadline ' . $deadline; break;
            case '--interval': $interval = (int) ($argv[++$i] ?? 0); $resume[] = '--interval ' . $interval; break;
            case '--state': $stateFile = $argv[++$i] ?? ''; $resume[] = '--state ' . $stateFile; break;
            default: usage("unknown argument {$argv[$i]}");
        }
    }
    if ($repo === '' || $full === '') {
        usage('--repo and --repo-full are required (wait-ci.sh supplies them)');
    }
    if (($pr === null) === !$mainMode) {
        usage('one target: --pr <n> or --main --sha <sha>');
    }
    if ($pr !== null && !ctype_digit($pr)) {
        usage("PR number expected, got '{$pr}'");
    }
    if ($mainMode && !preg_match('/^[0-9a-f]{40}$/', $sha)) {
        usage('--main needs --sha <full 40-char sha> (quote it from printed output)');
    }
    if ($deadline < 1 || $deadline > 600) {
        usage('--deadline must be 1..600 seconds (the tool cap is 10 minutes)');
    }
    if ($interval < 15 && getenv('BCC_WAIT_FAKE_CLOCK') !== '1') {
        $interval = 15; // GitHub's API is shared; never hammer it
    }
    $isFrontend = str_ends_with(strtolower($full), '/bcc-frontend');
    $isPlugin = (bool) preg_match('~/bcc-(core|search|trust)$~i', $full);
    $resumeCmd = 'wait-ci.sh --repo ' . $repo . ' ' . implode(' ', $resume);

    $clock = new Clock(getenv('BCC_WAIT_FAKE_CLOCK') === '1', time());
    $seen = [];
    if ($stateFile !== null && is_file($stateFile)) {
        $seen = json_decode((string) file_get_contents($stateFile), true);
        $seen = is_array($seen) ? $seen : [];
    }
    $save = static function (array $states) use ($stateFile): void {
        if ($stateFile !== null) {
            file_put_contents($stateFile, json_encode($states, JSON_PRETTY_PRINT) . "\n");
        }
    };
    $report = static function (array $states) use (&$seen, $clock, $save): void {
        foreach ($states as $name => $state) {
            $old = $seen[$name] ?? null;
            if ($old !== $state) {
                printf("t=%d %s=%s→%s\n", $clock->elapsed(), $name, $old ?? 'new', $state);
            }
        }
        $seen = $states;
        $save($states);
    };

    if ($pr !== null) {
        [$rc, $raw] = gh(['pr', 'view', $pr, '-R', $full, '--json', 'headRefOid']);
        if ($rc !== 0) {
            fail(2, 'gh_failed step=pr_view');
        }
        $sha = strtolower((string) ((json_decode($raw, true) ?? [])['headRefOid'] ?? ''));
    }

    while (true) {
        $states = [];
        $failed = [];
        $pending = [];
        $runs = [];
        if ($pr !== null) {
            [$rc, $raw, $err] = gh(['pr', 'checks', $pr, '-R', $full, '--json', 'name,state,bucket']);
            if ($rc !== 0 && preg_match('/no checks reported/i', $err)) {
                $states['checks'] = 'none_yet';
                $pending[] = 'checks';
            } elseif ($rc !== 0) {
                $report($states === [] ? $seen : $states);
                fail(2, 'gh_failed step=pr_checks sha=' . $sha);
            } else {
                $vercel = false;
                foreach (json_decode($raw, true) ?? [] as $c) {
                    $name = (string) ($c['name'] ?? '?');
                    $bucket = (string) ($c['bucket'] ?? 'pending');
                    $states[$name] = $bucket;
                    if (preg_match('/vercel/i', $name)) {
                        $vercel = true;
                    }
                    if ($bucket === 'fail' || $bucket === 'cancel') {
                        $failed[] = $name;
                    } elseif ($bucket === 'pending') {
                        $pending[] = $name;
                    }
                }
                if ($isFrontend && !$vercel && $pending === [] && $failed === []) {
                    $report($states);
                    fail(1, 'missing=Vercel sha=' . $sha . ' checks=' . count($states));
                }
            }
        } else {
            [$rc, $raw] = gh(['run', 'list', '-R', $full, '--branch', 'main', '--commit', $sha, '--json', 'databaseId,name,event,status,conclusion,headSha', '--limit', '30']);
            if ($rc !== 0) {
                fail(2, 'gh_failed step=run_list sha=' . $sha);
            }
            $ci = null;
            $deploy = null;
            foreach (json_decode($raw, true) ?? [] as $r) {
                if (strtolower((string) ($r['headSha'] ?? $sha)) !== $sha) {
                    continue; // never trust a run at another commit
                }
                $name = (string) ($r['name'] ?? '');
                if ($ci === null && preg_match('/\bCI\b/i', $name)) {
                    $ci = $r;
                } elseif ($deploy === null && preg_match('/deploy/i', $name)) {
                    $deploy = $r;
                }
            }
            foreach (['CI' => $ci, 'Deploy' => $deploy] as $label => $r) {
                if ($label === 'Deploy' && !$isPlugin) {
                    continue;
                }
                if ($r === null) {
                    $states[$label] = 'none_yet';
                    $pending[] = $label;
                    continue;
                }
                $runs[] = (string) ($r['databaseId'] ?? '?');
                $status = (string) ($r['status'] ?? '');
                $conclusion = (string) ($r['conclusion'] ?? '');
                if ($status !== 'completed') {
                    $states[$label] = $status !== '' ? $status : 'queued';
                    $pending[] = $label;
                } else {
                    $states[$label] = 'completed:' . ($conclusion !== '' ? $conclusion : '?');
                    if ($conclusion !== 'success') {
                        $failed[] = $label . '=' . ($conclusion !== '' ? $conclusion : 'unknown');
                    }
                }
            }
        }
        $report($states);

        if ($failed !== []) {
            fail(1, 'failed=' . implode(',', $failed) . ' sha=' . $sha . ($runs !== [] ? ' runs=' . implode(',', $runs) : ''));
        }
        if ($pending === []) {
            if ($pr !== null) {
                [$rc, $rawRuns] = gh(['run', 'list', '-R', $full, '--commit', $sha, '--json', 'databaseId,status,conclusion', '--limit', '30']);
                if ($rc === 0) {
                    foreach (json_decode($rawRuns, true) ?? [] as $r) {
                        $runs[] = (string) ($r['databaseId'] ?? '?');
                    }
                }
            }
            echo 'wait-ci: exit=0 all_pass sha=' . $sha . ($runs !== [] ? ' runs=' . implode(',', $runs) : '') . "\n";
            return 0;
        }
        if ($clock->elapsed() + $interval > $deadline) {
            fail(3, 'timeout pending=' . implode(',', $pending) . ' sha=' . $sha . ' resume=' . $resumeCmd);
        }
        $clock->wait($interval);
    }
}

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run from CLI.\n");
    exit(2);
}
exit(main($argv));
