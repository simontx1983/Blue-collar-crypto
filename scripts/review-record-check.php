<?php
/**
 * Review-record check: run by the coordinator before every merge.
 *
 * docs/ai/HANDOFF.md requires every PR to carry an independent review,
 * recorded ON THE PR as a comment in the standard format, at the head that
 * gets merged, from an agent other than the implementer (two independent
 * reviewers for bcc-frontend). A review passed privately between sessions,
 * or in chat, does not count until it is posted on the PR. This script checks
 * the PR as GitHub has it and prints the exact merge command for the head it
 * checked.
 *
 * Usage:
 *   php scripts/review-record-check.php <repo | owner/repo> <pr-number>
 *   php scripts/review-record-check.php --from-json <file>    (tests: a PR snapshot, see below)
 *
 * Exit 0 = PASS: the required reviews are on the PR at its current head.
 * Exit 1 = FAIL: something is missing or wrong; each reason is printed.
 * Exit 2 = could not check (usage error, gh failure, unreadable input).
 *          Treat as FAIL: never merge on an exit 2.
 *
 * Rules, as the script applies them (fail closed wherever a rule can't decide):
 *   - A review is a PR COMMENT whose first non-empty line is the standard
 *     header. A leading byte-order mark is ignored (Windows shells add one).
 *   - Only comments by the repository owner, members or collaborators count;
 *     the repos are public, so anyone else's header is reported and ignored.
 *   - A first line that looks like a review header ("Review: <kind>" or
 *     "<kind> review" in bold, italic, plain or as a heading, followed by a
 *     separator, an upper-case verdict or "@ <sha>") but does not parse
 *     blocks the merge. A later, correct review under the same name and kind
 *     supersedes it; one that names an older head is stale.
 *   - A review header posted as a GitHub PR review (not a comment) blocks,
 *     whatever its verdict, until its body is prefixed with "Superseded:".
 *   - Reviews are never edited (GraphQL lastEditedAt). An edited review
 *     blocks whatever it says, until its first line is prefixed with
 *     "Superseded:" or it is deleted. A review hidden on GitHub counts as
 *     superseded. Superseded and hidden headers are listed in the output.
 *   - Per reviewer and kind, the latest APPROVE or CHANGES REQUESTED at the
 *     current head stands; a COMMENT never replaces it.
 *   - The implementer is the "**Implementer:**" list item of the PR body's
 *     "## Handoff" section (fenced code is skipped); it must appear exactly
 *     once and not be the template placeholder.
 *   - Reviewers are identified by the name in their header, so two reviews
 *     under the same name count as one reviewer.
 *
 * What it cannot see (the coordinator still checks these by hand):
 *   - whether the change is high-risk and needs the owner's approval
 *     (docs/ai/HANDOFF.md "Approval gates");
 *   - whether two differently-named reviewers are really different agents,
 *     or who marked a review "Superseded:". All agents share one GitHub
 *     account, so identity is what the header and the Handoff say.
 *
 * Snapshot format for --from-json:
 *   {"repo": "bcc-trust", "number": 12, "head": "<40-hex sha>", "isDraft": false, "state": "OPEN",
 *    "body": "<PR body>", "comments": [{"created_at": "...", "last_edited_at": null, "minimized": false,
 *    "body": "...", "login": "...", "association": "OWNER", "source": "comment" | "review", "id": 123}]}
 *   Without "last_edited_at", "updated_at" more than 60 s after "created_at" counts as an edit.
 *
 * BCC_GH_CMD overrides the gh command (tests use a fake gh); default "gh".
 */

declare(strict_types=1);

const OWNER = 'simontx1983';
const TWO_REVIEW_REPOS = ['bcc-frontend'];
const TRUSTED_ASSOCIATIONS = ['OWNER', 'MEMBER', 'COLLABORATOR'];
const EDIT_GRACE_SECONDS = 60;
const KINDS = 'independent|architecture|security|QA';
// The separator is "·". A review posted through a non-UTF-8 shell (Windows
// PowerShell 5.1) arrives with "?" or U+FFFD in its place; those still count,
// since everything else in the header must match exactly.
const HEADER = '/^\*\*Review:\s*(?<kind>' . KINDS . ')\s*[·?\x{FFFD}]\s*(?<who>.+?)\s*[·?\x{FFFD}]\s*'
    . '(?<verdict>APPROVE|CHANGES REQUESTED|COMMENT)\s*@\s*`(?<sha>[0-9a-f]{7,40})`\*\*/iu';
// The start of anything shaped like a review header: an optional heading, an
// emoji, an HTML bold/italic tag and bold/italic markers, then "Review[:] <kind>"
// (the bold may close before the colon; the kind may be in parentheses) or
// "<kind> review". A leading ">" (a quote) is deliberately not allowed.
const LEAD = '^(?:#{1,6}\s*)?(?:[\p{So}\p{Sk}\x{FE0F}\x{200D}]+\s*)?(?:<(?:b|strong|em|i)>\s*)?[*_]{0,3}\s*'
    . '(?:Review\s*[*_]{0,3}\s*:?\s*[*_]{0,3}\s*\(?\s*(?<kind>' . KINDS . ')\s*\)?|(?<kind2>' . KINDS . ')\s+review)\s*[*_]{0,3}\s*';
// Looks like a review header: LEAD, then a separator (also a dash here), an
// upper-case verdict or "@ <sha>". If HEADER then fails, it is malformed and
// blocks. Prose such as "Review: independent reviewer asked why?" or
// "**Review response:**" is not one.
const LOOKS_LIKE = '/' . LEAD . '(?:[·?\x{FFFD}|\-–—]|.*(?-i:\bAPPROVE\b|\bCHANGES REQUESTED\b|\bREQUEST CHANGES\b)|.*@\s*`?[0-9a-f]{7})/iu';
// Recovers reviewer and kind (and the head it names, if any) from a malformed
// header, so a correct one can supersede it and one naming an older head is stale.
const LOOSE = '/' . LEAD . '[·?\x{FFFD}|]\s*(?<who>[^·?\x{FFFD}|]+?)\s*[·?\x{FFFD}|]/iu';
// Every "@ <sha>" on the line; the LAST one is the head the header names.
const LOOSE_SHA = '/@\s*`?([0-9a-f]{7,40})\b/iu';

function fail_usage(string $msg): never
{
    fwrite(STDERR, "review-record-check: {$msg}\n"
        . "usage: php scripts/review-record-check.php <repo | owner/repo> <pr-number>\n"
        . "       php scripts/review-record-check.php --from-json <file>\n");
    exit(2);
}

/** Run gh and return stdout only; stderr goes to a temp file. Exit 2 on any failure (fail closed). */
function gh(array $args): string
{
    $override = getenv('BCC_GH_CMD');
    $cmd = $override !== false && $override !== '' ? $override : 'gh';
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    $errFile = tempnam(sys_get_temp_dir(), 'rrc');
    if ($errFile === false) {
        fwrite(STDERR, "review-record-check: cannot create a temp file\n");
        exit(2);
    }
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes);
    if (!is_resource($proc)) {
        @unlink($errFile);
        fwrite(STDERR, "review-record-check: cannot start gh\n");
        exit(2);
    }
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $rc = proc_close($proc);
    $err = (string) @file_get_contents($errFile);
    @unlink($errFile);
    if ($rc !== 0) {
        fwrite(STDERR, "review-record-check: gh failed (exit {$rc}): " . substr(trim($err), 0, 400) . "\n");
        exit(2);
    }
    return $out;
}

/** Fetch a PR snapshot from GitHub in the --from-json shape. */
function fetch_live(string $repoArg, int $number): array
{
    $override = getenv('BCC_GH_CMD');
    if ($override !== false && $override !== '') {
        fwrite(STDERR, "review-record-check: using BCC_GH_CMD={$override}\n");
    }
    $full = str_contains($repoArg, '/') ? $repoArg : OWNER . '/' . $repoArg;
    $view = json_decode(gh(['pr', 'view', (string) $number, '-R', $full, '--json', 'number,headRefOid,isDraft,state,body']), true);
    if (!is_array($view) || !isset($view['headRefOid'])) {
        fwrite(STDERR, "review-record-check: unexpected gh pr view output\n");
        exit(2);
    }
    [$owner, $name] = explode('/', $full, 2) + [1 => ''];
    $comments = [];
    // GraphQL, not REST: it reports real edits (lastEditedAt) and hidden comments
    // (isMinimized); REST's updated_at also moves when a comment is hidden.
    // The query goes in a file so no shell has to quote "$" or "!".
    // One JSON object per line (@json escapes newlines), so pages concatenate safely.
    $sources = [
        ['comment', 'comments', 'createdAt lastEditedAt isMinimized body authorAssociation author { login }',
         '.data.repository.pullRequest.comments.nodes[] | {created_at: .createdAt, last_edited_at: .lastEditedAt, minimized: .isMinimized, body, login: .author.login, association: .authorAssociation} | @json'],
        ['review', 'reviews', 'databaseId submittedAt lastEditedAt body authorAssociation author { login }',
         '.data.repository.pullRequest.reviews.nodes[] | {id: .databaseId, created_at: .submittedAt, last_edited_at: .lastEditedAt, minimized: false, body, login: .author.login, association: .authorAssociation} | @json'],
    ];
    foreach ($sources as [$source, $conn, $fields, $jq]) {
        $query = 'query($owner: String!, $name: String!, $number: Int!, $endCursor: String) { repository(owner: $owner, name: $name) { pullRequest(number: $number) { '
            . $conn . '(first: 100, after: $endCursor) { pageInfo { hasNextPage endCursor } nodes { ' . $fields . ' } } } } }';
        $qFile = tempnam(sys_get_temp_dir(), 'rrq');
        if ($qFile === false || file_put_contents($qFile, $query) === false) {
            fwrite(STDERR, "review-record-check: cannot write the GraphQL query file\n");
            exit(2);
        }
        $raw = gh(['api', 'graphql', '--paginate', '-F', "query=@{$qFile}", '-F', "owner={$owner}", '-F', "name={$name}", '-F', "number={$number}", '--jq', $jq]);
        @unlink($qFile);
        foreach (explode("\n", $raw) as $line) {
            $line = rtrim($line, "\r");
            if (trim($line) === '') {
                continue;
            }
            $c = json_decode($line, true);
            if (!is_array($c)) {
                fwrite(STDERR, "review-record-check: unreadable comment line from gh\n");
                exit(2);
            }
            $c['source'] = $source;
            $comments[] = $c;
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

/** Lines of a UTF-8 text with byte-order marks removed from line starts, or null when not valid UTF-8. */
function lines(string $text): ?array
{
    $text = preg_replace('/^\x{FEFF}+/mu', '', $text);
    if ($text === null) {
        return null;
    }
    $l = preg_split('/\R/u', $text);
    return $l === false ? null : $l;
}

/**
 * The implementer from the "## Handoff" section's "**Implementer:**" list item.
 *
 * @return array{value: ?string, error: ?string}
 */
function implementer(string $body): array
{
    $ls = lines($body);
    if ($ls === null) {
        return ['value' => null, 'error' => 'the PR body is not valid UTF-8'];
    }
    $in = false;
    $fence = false;
    $found = [];
    foreach ($ls as $line) {
        if (preg_match('/^\s*(```|~~~)/u', $line)) {
            $fence = !$fence;
            continue;
        }
        if ($fence) {
            continue;
        }
        if (preg_match('/^\s*#{1,6}\s/u', $line)) {
            $in = (bool) preg_match('/^\s*#{2,3}\s*Handoff\b/iu', $line);
            continue;
        }
        if ($in && preg_match('/^\s*[-*]\s.*?\*\*Implementer:\*\*\s*(.+?)(?:\s+\*\*[A-Z][^*]*:\*\*.*)?$/u', $line, $m)) {
            $found[] = trim($m[1], " \t.");
        }
    }
    if ($found === []) {
        return ['value' => null, 'error' => 'the PR body\'s "## Handoff" section has no "**Implementer:**" list item, so independence cannot be checked'];
    }
    if (count($found) > 1) {
        return ['value' => null, 'error' => 'the Handoff section names the implementer more than once'];
    }
    if ($found[0] === '' || preg_match('/^<.*>$|<agent/u', $found[0])) {
        return ['value' => null, 'error' => 'the Handoff "**Implementer:**" line is still the template placeholder'];
    }
    return ['value' => $found[0], 'error' => null];
}

function ts(string $iso): ?int
{
    $t = strtotime($iso);
    return $t === false ? null : $t;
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
    $repo = strtolower((string) ($pr['repo'] ?? ''));
    $need = in_array($repo, TWO_REVIEW_REPOS, true) ? 2 : 1;

    if (!empty($pr['isDraft'])) {
        $reasons[] = 'the PR is a draft';
    }
    $state = strtoupper((string) ($pr['state'] ?? 'OPEN'));
    if ($state !== 'OPEN') {
        $reasons[] = "the PR is not open (state {$state})";
    }

    $impl = implementer((string) ($pr['body'] ?? ''));
    if ($impl['error'] !== null) {
        $reasons[] = $impl['error'];
    } else {
        $info[] = "implementer (Handoff): {$impl['value']}";
    }

    // Oldest first; equal timestamps keep their original order.
    $comments = array_values($pr['comments'] ?? []);
    $order = array_keys($comments);
    usort($order, function ($a, $b) use ($comments) {
        return [(string) ($comments[$a]['created_at'] ?? ''), $a] <=> [(string) ($comments[$b]['created_at'] ?? ''), $b];
    });

    $supersede = 'prefix its first line with "Superseded:" (or delete it) and post a new review';
    $latest = [];
    $staleBlocks = [];
    $stale = 0;
    foreach ($order as $i) {
        $c = $comments[$i];
        $created = (string) ($c['created_at'] ?? '');
        if ($created === '') {
            continue; // a pending (unsubmitted) PR review
        }
        $ls = lines((string) ($c['body'] ?? ''));
        if ($ls === null) {
            $reasons[] = "a comment posted at {$created} is not valid UTF-8; check it by hand";
            continue;
        }
        $first = '';
        foreach ($ls as $line) {
            if (trim($line) !== '') {
                $first = trim($line);
                break;
            }
        }
        if (preg_match('/^Superseded:\s*(.*)$/iu', $first, $sm) && preg_match(LOOKS_LIKE, $sm[1])) {
            $info[] = 'superseded (not counted): ' . mb_substr($sm[1], 0, 120);
            continue;
        }
        $login = (string) ($c['login'] ?? '?');
        $assoc = strtoupper((string) ($c['association'] ?? ''));
        $trusted = in_array($assoc, TRUSTED_ASSOCIATIONS, true);
        if (array_key_exists('last_edited_at', $c)) {
            $edited = $c['last_edited_at'] !== null && $c['last_edited_at'] !== '';
        } else {
            // Snapshot without GraphQL data: fall back to updated_at. Unparseable times count as edited.
            $c0 = ts($created);
            $u0 = ts((string) ($c['updated_at'] ?? $created));
            $edited = $c0 === null || $u0 === null || $u0 - $c0 > EDIT_GRACE_SECONDS;
        }
        if (!preg_match(LOOKS_LIKE, $first)) {
            // An edit that turns a review into a non-header (strikethrough, a quote,
            // a prefix word) would otherwise remove its verdict silently.
            if ($trusted && $edited) {
                $probe = preg_replace('/^[\s>~*_]+/u', '', $first) ?? $first;
                $probe2 = preg_replace('/^[\s>~*_]*\S+[\s:\-–—]+[\s>~*_]*/u', '', $first) ?? '';
                if (preg_match(LOOKS_LIKE, $probe) || preg_match(LOOKS_LIKE, $probe2)) {
                    $reasons[] = "the review posted at {$created} was edited so its first line is no longer a header, and reviews are never edited:"
                        . ' to withdraw one, prefix its first line with "Superseded:" instead';
                }
            }
            continue;
        }
        if (!$trusted) {
            $info[] = "ignored a review header by @{$login} ({$assoc}): only the owner's and collaborators' reviews count";
            continue;
        }
        if (!empty($c['minimized'])) {
            $info[] = 'hidden on GitHub, treated as superseded (not counted): ' . mb_substr($first, 0, 120);
            continue;
        }
        if (($c['source'] ?? 'comment') === 'review') {
            $id = isset($c['id']) ? (string) $c['id'] : '<review-id>';
            $reasons[] = "a review header posted at {$created} is a GitHub PR review, not a PR comment. Post the review as a comment, then"
                . " prefix this review's body with \"Superseded:\" (gh api -X PUT repos/{$pr['full']}/pulls/{$pr['number']}/reviews/{$id} -f body=...)";
            continue;
        }
        if ($edited) {
            $reasons[] = "the review posted at {$created} was edited after posting, and reviews are never edited: {$supersede}";
            continue;
        }
        if (!preg_match(HEADER, $first, $m)) {
            $named = preg_match_all(LOOSE_SHA, $first, $all) ? strtolower((string) end($all[1])) : '';
            if ($named !== '' && !str_starts_with($head, $named)) {
                $stale++;
                $info[] = "a malformed review header names older head {$named} and is not counted";
            } elseif (preg_match(LOOSE, $first, $lm)) {
                $k = ($lm['kind'] ?? '') !== '' ? $lm['kind'] : ($lm['kind2'] ?? '');
                $kind = strtolower($k) === 'qa' ? 'QA' : strtolower($k);
                $who = trim($lm['who'], " \t*_");
                $key = norm($who) . "\0" . $kind;
                $latest[$key] = ['who' => $who, 'key' => norm($who), 'kind' => $kind, 'verdict' => 'MALFORMED'];
                unset($staleBlocks[$key]);
            } else {
                $reasons[] = "a review header posted at {$created} does not parse and names no reviewer: {$supersede}";
            }
            continue;
        }
        $who = trim($m['who']);
        $kind = strtolower($m['kind']) === 'qa' ? 'QA' : strtolower($m['kind']);
        $verdict = strtoupper(preg_replace('/\s+/', ' ', $m['verdict']) ?? $m['verdict']);
        $sha = strtolower($m['sha']);
        $key = norm($who) . "\0" . $kind;
        if (!str_starts_with($head, $sha)) {
            $stale++;
            if ($verdict === 'CHANGES REQUESTED') {
                $staleBlocks[$key] = "{$who} ({$kind}) requested changes at older head {$sha}";
            }
            continue;
        }
        if ($verdict === 'COMMENT') {
            continue; // a comment never replaces a verdict
        }
        // Keyed by reviewer AND kind: one agent's later security review must
        // not overwrite its own earlier independent review.
        $latest[$key] = ['who' => $who, 'key' => norm($who), 'kind' => $kind, 'verdict' => $verdict];
        unset($staleBlocks[$key]);
    }
    foreach ($latest as $r) {
        $info[] = sprintf('at head: %-17s %-12s %s', $r['verdict'], $r['kind'], $r['who']);
    }
    if ($stale > 0) {
        $info[] = "{$stale} review(s) name an older head and are not counted";
    }
    foreach ($staleBlocks as $line) {
        $info[] = "{$line}; check the delta review at this head addresses it";
    }

    $independent = [];
    foreach ($latest as $r) {
        if ($r['verdict'] === 'MALFORMED') {
            $reasons[] = "{$r['who']} ({$r['kind']}) posted a review header that does not parse: post a corrected review under the same name and kind (it supersedes this one), or {$supersede}";
            continue;
        }
        if ($r['verdict'] === 'CHANGES REQUESTED') {
            $reasons[] = "{$r['who']} ({$r['kind']}) requested changes at this head and has not approved since";
            continue;
        }
        if ($impl['value'] !== null && $r['key'] === norm($impl['value'])) {
            $reasons[] = "{$r['who']} is the implementer named in the Handoff; its approval does not count";
            continue;
        }
        if ($r['kind'] === 'independent') {
            $independent[$r['key']] = true;
        }
    }
    if (count($independent) < $need) {
        $reasons[] = sprintf('%s needs %d independent approving reviewer(s) at the current head; found %d',
            $repo !== '' ? $repo : 'this repo', $need, count($independent));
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
