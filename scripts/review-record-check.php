<?php
/**
 * Review-record check: run by the coordinator before every merge.
 *
 * docs/ai/HANDOFF.md requires every PR to carry an independent review,
 * recorded ON THE PR as a comment in the standard format, at the head that
 * gets merged, from an agent other than the implementer (two reviewers for
 * bcc-frontend). A review passed privately between sessions, or in chat,
 * does not count until it is posted on the PR. This script checks the PR as
 * GitHub has it and prints the exact merge command for the head it checked.
 *
 * Usage:
 *   php scripts/review-record-check.php <repo | owner/repo> <pr-number>
 *   php scripts/review-record-check.php --from-json <file>    (tests: a PR snapshot, see below)
 *
 * Exit 0 = PASS: the required reviews are on the PR at its current head.
 * Exit 1 = FAIL: something is missing; each reason is printed.
 * Exit 2 = could not check (usage error, gh failure, unreadable input).
 *          Treat as FAIL: never merge on an exit 2.
 *
 * What it cannot see (the coordinator still checks these by hand):
 *   - whether the change is high-risk and needs the owner's approval
 *     (docs/ai/HANDOFF.md "Approval gates");
 *   - whether two differently-named reviewers are really different agents.
 *     All agents share one GitHub account, so identity is what the review
 *     header and the PR body's "**Implementer:**" line say.
 *
 * Snapshot format for --from-json:
 *   {"repo": "bcc-trust", "number": 12, "head": "<40-hex sha>", "isDraft": false,
 *    "body": "<PR body>", "comments": [{"created_at": "...", "body": "..."}]}
 */

declare(strict_types=1);

const OWNER = 'simontx1983';
const TWO_REVIEW_REPOS = ['bcc-frontend'];
// The separator is "·". A review posted through a non-UTF-8 shell (Windows
// PowerShell 5.1) arrives with "?" or U+FFFD in its place; those still count,
// since everything else in the header must match exactly.
const HEADER = '/^\*\*Review:\s*(?<kind>independent|architecture|security|QA)\s*[·?\x{FFFD}]\s*(?<who>.+?)\s*[·?\x{FFFD}]\s*'
    . '(?<verdict>APPROVE|CHANGES REQUESTED|COMMENT)\s*@\s*`(?<sha>[0-9a-f]{7,40})`\*\*/iu';

function fail_usage(string $msg): never
{
    fwrite(STDERR, "review-record-check: {$msg}\n"
        . "usage: php scripts/review-record-check.php <repo | owner/repo> <pr-number>\n"
        . "       php scripts/review-record-check.php --from-json <file>\n");
    exit(2);
}

/** Run gh and return stdout; exit 2 on any failure (fail closed). */
function gh(array $args): string
{
    $cmd = 'gh';
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    $out = [];
    $rc = 0;
    exec($cmd . ' 2>&1', $out, $rc);
    $text = implode("\n", $out);
    if ($rc !== 0) {
        fwrite(STDERR, "review-record-check: gh failed (exit {$rc}): " . substr($text, 0, 400) . "\n");
        exit(2);
    }
    return $text;
}

/** Fetch a PR snapshot from GitHub in the --from-json shape. */
function fetch_live(string $repoArg, int $number): array
{
    $full = str_contains($repoArg, '/') ? $repoArg : OWNER . '/' . $repoArg;
    $view = json_decode(gh(['pr', 'view', (string) $number, '-R', $full, '--json', 'number,headRefOid,isDraft,state,body']), true);
    if (!is_array($view) || !isset($view['headRefOid'])) {
        fwrite(STDERR, "review-record-check: unexpected gh pr view output\n");
        exit(2);
    }
    $comments = [];
    // One JSON object per line (@json), so paginated pages concatenate safely.
    $sources = [
        ["repos/{$full}/issues/{$number}/comments", '.[] | {created_at, body} | @json'],
        ["repos/{$full}/pulls/{$number}/reviews", '.[] | {created_at: .submitted_at, body} | @json'],
    ];
    foreach ($sources as [$path, $jq]) {
        $raw = gh(['api', '--paginate', $path, '--jq', $jq]);
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $c = json_decode($line, true);
            if (!is_array($c)) {
                fwrite(STDERR, "review-record-check: unreadable comment line from gh\n");
                exit(2);
            }
            $comments[] = ['created_at' => (string) ($c['created_at'] ?? ''), 'body' => (string) ($c['body'] ?? '')];
        }
    }
    return [
        'repo' => basename($full),
        'full' => $full,
        'number' => (int) $view['number'],
        'head' => (string) $view['headRefOid'],
        'isDraft' => (bool) ($view['isDraft'] ?? false),
        'state' => (string) ($view['state'] ?? 'OPEN'),
        'body' => (string) ($view['body'] ?? ''),
        'comments' => $comments,
    ];
}

function norm(string $s): string
{
    $s = preg_replace('/[*_`]/u', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return strtolower(trim($s, " \t.;,"));
}

/** The text after "**Implementer:**" in the PR body, up to the next bold label or line end. */
function implementer(string $body): ?string
{
    if (preg_match('/\*\*Implementer:\*\*\s*(.+?)(?:\s+\*\*[A-Z][^*]*:\*\*|\s*$)/mu', $body, $m)) {
        $v = trim($m[1], " \t.");
        return $v === '' ? null : $v;
    }
    return null;
}

/**
 * Decide PASS/FAIL for a snapshot. Pure: no I/O, so the tests can drive it.
 *
 * @return array{ok: bool, reasons: list<string>, info: list<string>}
 */
function evaluate(array $pr): array
{
    $reasons = [];
    $info = [];
    $head = strtolower((string) ($pr['head'] ?? ''));
    if (!preg_match('/^[0-9a-f]{40}$/', $head)) {
        return ['ok' => false, 'reasons' => ['the PR head is not a full 40-character SHA'], 'info' => []];
    }
    $repo = (string) ($pr['repo'] ?? '');
    $need = in_array($repo, TWO_REVIEW_REPOS, true) ? 2 : 1;

    if (!empty($pr['isDraft'])) {
        $reasons[] = 'the PR is a draft';
    }
    if (isset($pr['state']) && strtoupper((string) $pr['state']) !== 'OPEN') {
        $reasons[] = 'the PR is not open (state ' . $pr['state'] . ')';
    }

    $impl = implementer((string) ($pr['body'] ?? ''));
    if ($impl === null) {
        $reasons[] = 'the PR body has no "**Implementer:**" line (Handoff section), so independence cannot be checked';
    } else {
        $info[] = "implementer (Handoff): {$impl}";
    }

    // Latest verdict per reviewer at the current head; reviews of older heads are stale.
    $comments = $pr['comments'] ?? [];
    usort($comments, fn($a, $b) => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')));
    $latest = [];
    $stale = 0;
    foreach ($comments as $c) {
        $first = '';
        foreach (preg_split('/\R/', (string) ($c['body'] ?? '')) ?: [] as $line) {
            if (trim($line) !== '') {
                $first = trim($line);
                break;
            }
        }
        if (!preg_match(HEADER, $first, $m)) {
            continue;
        }
        $sha = strtolower($m['sha']);
        if (!str_starts_with($head, $sha)) {
            $stale++;
            continue;
        }
        $who = trim($m['who']);
        $kind = strtolower($m['kind']) === 'qa' ? 'QA' : strtolower($m['kind']);
        // Keyed by reviewer AND kind: one agent's later security review must
        // not overwrite its own earlier independent review.
        $latest[norm($who) . "\0" . $kind] = [
            'who' => $who,
            'key' => norm($who),
            'kind' => $kind,
            'verdict' => strtoupper($m['verdict']),
            'at' => (string) ($c['created_at'] ?? ''),
        ];
    }
    foreach ($latest as $r) {
        $info[] = sprintf('at head: %-17s %-12s %s', $r['verdict'], $r['kind'], $r['who']);
    }
    if ($stale > 0) {
        $info[] = "{$stale} review(s) name an older head and are not counted";
    }

    $approvers = [];
    $independent = false;
    foreach ($latest as $r) {
        if ($r['verdict'] === 'CHANGES REQUESTED') {
            $reasons[] = "{$r['who']} ({$r['kind']}) requested changes at this head and has not approved since";
            continue;
        }
        if ($r['verdict'] !== 'APPROVE') {
            continue;
        }
        if ($impl !== null && $r['key'] === norm($impl)) {
            $reasons[] = "{$r['who']} is the implementer named in the Handoff; its approval does not count";
            continue;
        }
        $approvers[$r['key']] = true;
        if ($r['kind'] === 'independent') {
            $independent = true;
        }
    }
    if (!$independent) {
        $reasons[] = 'no independent review approves the current head';
    }
    if (count($approvers) < $need) {
        $reasons[] = sprintf('%s needs %d approving reviewer(s) at the current head; found %d', $repo ?: 'this repo', $need, count($approvers));
    }
    return ['ok' => $reasons === [], 'reasons' => array_values(array_unique($reasons)), 'info' => $info];
}

function main(array $argv): int
{
    if (($argv[1] ?? '') === '--from-json') {
        $file = $argv[2] ?? '';
        $raw = $file !== '' && is_readable($file) ? file_get_contents($file) : false;
        $pr = $raw === false ? null : json_decode($raw, true);
        if (!is_array($pr)) {
            fail_usage("cannot read a PR snapshot from '{$file}'");
        }
        $pr['full'] = $pr['full'] ?? OWNER . '/' . ($pr['repo'] ?? '?');
    } else {
        if (count($argv) !== 3 || !ctype_digit($argv[2] ?? '')) {
            fail_usage('expected a repo and a PR number');
        }
        $pr = fetch_live($argv[1], (int) $argv[2]);
    }

    $res = evaluate($pr);
    printf("review-record-check: %s#%d head %s\n", $pr['full'], (int) ($pr['number'] ?? 0), $pr['head'] ?? '?');
    foreach ($res['info'] as $line) {
        echo "  {$line}\n";
    }
    if ($res['ok']) {
        echo "  PASS: the required reviews are recorded on the PR at its current head.\n";
        printf("  merge: gh pr merge %d -R %s --merge --match-head-commit %s\n", (int) $pr['number'], $pr['full'], $pr['head']);
        echo "  still yours to check: owner approval for high-risk changes (docs/ai/HANDOFF.md \"Approval gates\") and green CI.\n";
        return 0;
    }
    foreach ($res['reasons'] as $r) {
        echo "  FAIL: {$r}\n";
    }
    echo "  Do not merge. A review relayed between sessions counts only once it is posted on the PR in the standard format.\n";
    return 1;
}

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run from CLI.\n");
    exit(2);
}
exit(main($argv));
