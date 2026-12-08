<?php
/**
 * DOCS-STALENESS GUARD — do the docs still point at things that exist?
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────
 * `docs/`, `docs/ai/`, CLAUDE.md, AGENTS.md and README.md are what a new
 * agent or engineer reads before touching anything, and they cite the code
 * by path and by symbol. A citation that has rotted is worse than a missing one: it
 * reads as current, so the reader goes looking, finds nothing, and either
 * guesses or reinvents. Nothing in this repo checked them.
 *
 * ── REPORT-ONLY, BY CONSTRUCTION ────────────────────────────────────────
 * ⚠⚠ In the default mode this script exits 0 WHATEVER IT FINDS. That is
 * deliberate and it is not merely a CI setting: documentation drift must
 * never block a merge, and a script that cannot fail a build cannot become
 * a required check by accident later. The CI step carries
 * `continue-on-error: true` as well, so both layers say the same thing.
 *
 * Pass `--strict` to exit 1 on findings. That is for a human at a terminal,
 * or for promoting this deliberately one day — never wire --strict into the
 * blocking job without deciding to.
 *
 * ── WHAT IT CHECKS ──────────────────────────────────────────────────────
 *   1. relative markdown links resolve (and their `#anchor`, where the
 *      target is markdown we can parse);
 *   2. plain-path citations (`docs/foo.md`, `scripts/bar.php`) exist;
 *   3. `repo:path` citations (`bcc-core:src/Log/Logger.php`) exist;
 *   4. cited SYMBOLS (`Class::method`) still appear in the file that class
 *      names -- resolved through a basename index of the four trees. ⚠ The
 *      file is resolved from the CLASS, never from a path cited nearby: the
 *      "beside a cited file" rule it replaced checked 2 spans out of 885,
 *      because these docs name classes and paths in separate breaths;
 *   5. the age of each snapshot-dated doc.
 *
 * ⚠ Checks 3 and 4 need the plugin trees, which a bare umbrella checkout
 * does not have. They then report SKIPPED WITH THE REASON — never silently
 * clean, and never a flood of "missing" for files that are simply not
 * checked out. CI checks out all four siblings, so they run there; the
 * summary says so, to stop a local SKIPPED reading as a CI pass.
 *
 * ⚠ EXTERNAL LINKS ARE COUNTED, NEVER FETCHED. A guard that reaches the
 * network is slow, flaky, and a tracking signal on every run.
 *
 * ── EXIT CODES ──────────────────────────────────────────────────────────
 *   0  always, in report mode (the default) — findings included
 *   0  --strict and nothing found
 *   1  --strict and findings, OR a setup failure in either mode
 *
 * A setup failure (no docs root, nothing scanned) DOES exit 1 even in
 * report mode: a guard that scanned nothing is not a guard that passed,
 * and that is the one thing it must not report as clean.
 *
 * @see docs/ci-topology.md
 * @see docs/ai/CONVENTIONS.md §9
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "docs-staleness-guard: CLI only.\n");
    exit(1);
}

$REPO_ROOT = dirname(__DIR__);

// ── knobs ───────────────────────────────────────────────────────────────

/**
 * Days before a snapshot-dated doc is reported.
 *
 * ⚠ This is the one check that can start reporting with NO commit behind
 * it, purely from the calendar. That is the point of a staleness guard, and
 * it is also why report-only matters more here than for the other guards.
 */
const SNAPSHOT_STALE_DAYS = 30;

/**
 * Floor below which the tree looks truncated. Mirrors
 * dead-file-scan.php's MIN_CANDIDATE_FILES and exists for the same reason:
 * a scan over nothing finds nothing and reads as a pass. On 2026-12-01 CI
 * scanned 72 files (69 under docs/, plus CLAUDE.md, AGENTS.md and
 * README.md), so this floor is well below today's size.
 */
const MIN_DOC_FILES = 20;

// ⚠ `?:` would read "0" as empty and silently restore the 30-day default,
// so a caller asking for "report every snapshot" would get the opposite of
// what they asked for. An unparseable value is REFUSED rather than
// defaulted: a threshold that quietly is not the one you set is worse than
// no threshold.
$daysRaw = getenv('BCC_DOCS_STALE_DAYS');
if ($daysRaw === false || trim($daysRaw) === '') {
    $STALE_DAYS = SNAPSHOT_STALE_DAYS;
} elseif (preg_match('/^\d+$/', trim($daysRaw)) === 1) {
    $STALE_DAYS = (int) trim($daysRaw);
} else {
    fwrite(STDERR, "docs-staleness-guard: BCC_DOCS_STALE_DAYS must be a whole number of days, got: {$daysRaw}\n");
    exit(1);
}

/**
 * "Now", injectable.
 *
 * ⚠ Without this the snapshot test would ROT: a fixture date that is fresh
 * when written drifts past any threshold as the calendar moves, and the
 * test would start failing on its own. A guard whose own test decays is
 * worse than no guard.
 */
$nowRaw = getenv('BCC_DOCS_NOW');
$NOW    = $nowRaw !== false && $nowRaw !== '' ? strtotime($nowRaw) : time();
if ($NOW === false) {
    fwrite(STDERR, "docs-staleness-guard: BCC_DOCS_NOW is not a date: {$nowRaw}\n");
    exit(1);
}

$STRICT = in_array('--strict', array_slice($argv, 1), true);

/** Repo prefixes used by `repo:path` citations, mapped to their checkout. */
const REPO_PREFIXES = [
    'bcc-core'     => 'app/public/wp-content/plugins/bcc-core',
    'bcc-trust'    => 'app/public/wp-content/plugins/bcc-trust',
    'bcc-search'   => 'app/public/wp-content/plugins/bcc-search',
    'bcc-frontend' => 'bcc-frontend',
];

/**
 * Where a plugin OTHER than the four lives.
 *
 * ⚠ A doc may link into a third-party plugin that CI never checks out
 * (PeepSo's own files, for one). That is unverifiable here, not broken, and
 * reporting it teaches a reader to skim the list.
 */
const FOREIGN_PLUGIN_PREFIX = 'app/public/wp-content/plugins/';

/**
 * An EXCEPTION marker for a symbol citation, and deliberately nothing more.
 *
 * ```
 * - (Other consumers route through `ServiceLocator::resolveX()`.) <!-- docs-guard: placeholder -->
 * ```
 *
 * ⛔ NEVER AN OPT-IN. The marker only ever EXCUSES a line; a line without
 * one is checked exactly as before. The inverse design — check only what
 * is tagged — inverts the guard's failure direction: an untagged citation
 * becomes invisible, so coverage shrinks silently with every new doc. That
 * is the shape of the fence bug this guard already carries scars from (24
 * real findings hidden while the summary said "Scanned 72 doc files"), so
 * it is not a design this file will adopt.
 *
 * ⚠ LINE-SCOPED, with no range or file form, for the same reason. A marker
 * that could silence a file would be one edit away from silencing the
 * corpus, and nothing in the output would say so.
 *
 * ⚠ SYMBOL-SCOPED. It does not excuse a broken link, a missing path or a
 * stale anchor — those are mechanical facts about the repository, not
 * judgement calls about prose. A placeholder is a judgement call, which is
 * why it needs a human marker at all.
 *
 * ⭐ COUNTED IN THE SUMMARY, always. An annotation that silenced a line
 * without appearing in the output would be exactly the quiet silencer the
 * fence state was. Two reasons are accepted, so the count can say which:
 *   - `placeholder` — the span is illustrative prose, not a real citation;
 *   - `historical`  — it cites a state that is deliberately no longer true.
 */
const GUARD_MARKER_RE = '/<!--\s*docs-guard:\s*(placeholder|historical)\s*-->/';

/** Docs that carry a `Snapshot: YYYY-MM-DD` marker. */
const SNAPSHOT_GLOBS = ['docs/ai/README.md', 'docs/ai/CURRENT_STATE.md', 'docs/ai/ROADMAP.md'];

// ── collect the files in scope ──────────────────────────────────────────

/**
 * Every markdown file under docs/, plus the two root instruction files.
 *
 * @return list<string> repo-relative, forward slashes
 */
function collect_docs(string $root): array
{
    $out = [];
    foreach (['CLAUDE.md', 'AGENTS.md', 'README.md'] as $rel) {
        if (is_file($root . '/' . $rel)) {
            $out[] = $rel;
        }
    }

    $docs = $root . '/docs';
    if (is_dir($docs)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($docs, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            if (!$f->isFile() || strtolower($f->getExtension()) !== 'md') {
                continue;
            }
            $abs = str_replace('\\', '/', $f->getPathname());
            $out[] = ltrim(substr($abs, strlen(str_replace('\\', '/', $root))), '/');
        }
    }

    sort($out);

    return array_values(array_unique($out));
}

/**
 * Read a file as lines, CRLF or LF alike.
 *
 * ⚠ The contract file is CRLF and most others are LF. Splitting on "\n"
 * alone leaves a trailing "\r" on every line, which breaks an anchor or
 * path match at the end of a line — silently, and only in the CRLF files.
 *
 * @return list<string>
 */
function read_lines(string $path): array
{
    $raw = (string) @file_get_contents($path);

    return preg_split("/\r\n|\n|\r/", $raw) ?: [];
}

/**
 * One line's effect on fenced-code state, per CommonMark.
 *
 * ⚠⚠ THE OLD TEST WAS `^\s*(```|~~~)`, AND IT TOGGLED. Every
 * fence-looking line flipped the state, INCLUDING AN OPENER CARRYING A
 * LANGUAGE TAG -- which CommonMark never lets close a block. That is the
 * condition that broke it, and the whole of it:
 *
 *   docs/api-contract-v1.md:1328  ```        a stray bare fence, column 0
 *                          :1355    ```json  OLD RULE CLOSED HERE
 *                          :1362    ```      the real closer
 *
 * From :1355 the parity was inverted and each later tagged opener flipped
 * it again, so 11,752 of the file's 14,540 lines were treated as code and
 * never checked: 490 symbol citations, 44 links and 19 paths. Restoring
 * only that one condition reproduces 12,679 skipped lines today.
 *
 * ⚠ INDENTATION WAS NOT THE CAUSE, though an earlier version of this
 * comment said so. The only fences indented 4+ spaces in the whole corpus
 * are a pair at :7633/:7638, and they cancel out.
 *
 * ⛔ A guard reporting CLEAN over four fifths of the file it most needs to
 * read is the precise failure this script exists to prevent, and nothing
 * in its output said so. Hence the skipped-line count in the summary.
 *
 * The rules that matter here:
 *   - an opener is 3+ backticks or 3+ tildes, indented at most 3 spaces
 *     FROM THE ⭐T OF THE LINE;
 *   - it is closed only by the SAME character, a run at least as long, and
 *     NO INFO STRING -- the condition above;
 *   - any other fence-looking line inside the block is content.
 *
 * ⚠ KNOWN LIMITATION, not a rule: CommonMark measures that 3-space
 * allowance from the CONTAINING BLOCK's content column, so inside a nested
 * list item a fence indented four or more spaces from the line start is
 * still a fence. This function does not track list context and will read
 * such a fence as indented code. It is the conservative direction -- those
 * lines get SCANNED rather than skipped, so the guard may report a citation
 * inside a deeply nested code sample, which is visible and arguable, rather
 * than hiding one, which is not. :1328's block is at the top level, so this
 * limit had no bearing on the defect above.
 *
 * @param array{0: string, 1: int}|null $state the open fence, or null
 * @return array{state: array{0: string, 1: int}|null, fence: bool}
 */
function fence_step(string $line, ?array $state): array
{
    if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $m) !== 1) {
        return ['state' => $state, 'fence' => false];
    }

    $char = $m[1][0];
    $len  = strlen($m[1]);
    $info = trim($m[2]);

    if ($state === null) {
        // An opener may carry an info string (```json); a closer may not.
        return ['state' => [$char, $len], 'fence' => true];
    }

    [$openChar, $openLen] = $state;
    if ($char === $openChar && $len >= $openLen && $info === '') {
        return ['state' => null, 'fence' => true];
    }

    // A different character, a shorter run, or an info string: content.
    return ['state' => $state, 'fence' => false];
}

/** GitHub-style heading slug: lowercase, drop punctuation, spaces to dashes. */
function slugify(string $heading): string
{
    $s = strtolower(trim($heading));
    $s = preg_replace('/[^\p{L}\p{N}\s-]+/u', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', '-', trim($s)) ?? $s;

    return trim((string) preg_replace('/-+/', '-', $s), '-');
}

/**
 * Every anchor a markdown file offers: heading slugs plus explicit
 * name/id attributes.
 *
 * @param list<string> $lines
 * @return array<string, true>
 */
function anchors_of(array $lines): array
{
    $out   = [];
    $fence = null;
    foreach ($lines as $line) {
        $step  = fence_step($line, $fence);
        $fence = $step['state'];
        if ($step['fence'] || $fence !== null) {
            continue;
        }
        if (preg_match('/^\s{0,3}#{1,6}\s+(.*?)\s*#*\s*$/', $line, $m) === 1) {
            $slug = slugify($m[1]);
            if ($slug !== '') {
                $out[$slug] = true;
            }
        }
        if (preg_match_all('/<a[^>]+(?:name|id)=["\']([^"\']+)["\']/i', $line, $mm) > 0) {
            foreach ($mm[1] as $a) {
                $out[strtolower($a)] = true;
            }
        }
    }

    return $out;
}

// ── findings ────────────────────────────────────────────────────────────

/** @var list<array{file: string, line: int, kind: string, detail: string}> $findings */
$findings = [];
/** @var array<string, int> $counts */
$counts = [
    'files'            => 0,
    'links_relative'   => 0,
    'links_external'   => 0,
    'links_mailto'     => 0,
    'anchors_checked'  => 0,
    'anchors_unchecked' => 0,
    'paths'            => 0,
    'repo_citations'   => 0,
    'symbols'          => 0,
    'symbols_unchecked' => 0,
    'snapshots'        => 0,
    'into_trees'       => 0,
    'paths_in_sibling' => 0,
    'branch_names'     => 0,
    'foreign_plugin'   => 0,
    'sym_no_class'     => 0,
    'sym_no_file'      => 0,
    'sym_ambiguous'    => 0,
    'sym_no_trees'     => 0,
    'sym_placeholder'  => 0,
    'sym_unreadable'   => 0,
    'sym_historical'   => 0,
    'lines_in_fence'   => 0,
];

/**
 * Findings in `docs/archive/**`, reported apart from the rest.
 *
 * @var list<array{file: string, line: int, kind: string, detail: string}> $archived
 */
$archived = [];

/**
 * ⚠ `docs/archive/**` is reported SEPARATELY, because archived docs are
 * frozen by design: they describe what was true when they were written and
 * nobody is going to repair their citations. 40 of the first run's 52
 * missing paths were in there, which is how a list stops being read.
 */
function is_archived(string $file): bool
{
    return strpos($file, 'docs/archive/') === 0;
}

function finding(string $file, int $line, string $kind, string $detail): void
{
    global $findings, $archived;
    $row = ['file' => $file, 'line' => $line, 'kind' => $kind, 'detail' => $detail];
    if (is_archived($file)) {
        $archived[] = $row;

        return;
    }
    $findings[] = $row;
}

/**
 * Does this plain path exist in exactly one sibling checkout?
 *
 * ⚠⚠ THE DOCS CITE SIBLING FILES IN PLAIN FORM. "bcc-trust's
 * `scripts/phpstan-local.sh`", "Each plugin repo has
 * `.github/workflows/deploy.yml`" — the repo is named in the PROSE, not in
 * the span, so the path looks umbrella-local and is not. 11 of the first
 * CI run's 12 non-archive missing paths were this, every one of them a file
 * that does exist in that sibling's main.
 *
 * Resolved against the trees rather than guessed from the sentence: if
 * exactly one sibling has it, the citation is sound. Several, and it is
 * still sound — "each plugin repo has X" is true of all of them.
 */
function exists_in_sibling(string $root, string $rel): bool
{
    foreach (REPO_PREFIXES as $prefix) {
        if (is_dir($root . '/' . $prefix) && file_exists($root . '/' . $prefix . '/' . $rel)) {
            return true;
        }
    }

    return false;
}

$docFiles = collect_docs($REPO_ROOT);

// ⚠ Fail closed on an empty or truncated scope, exactly as
// dead-file-scan.php does: scanning nothing finds nothing and reads clean.
if (count($docFiles) < MIN_DOC_FILES) {
    fwrite(STDERR, sprintf(
        "docs-staleness-guard: refusing to report on an incomplete tree: only %d doc file(s) found (floor %d).\n"
        . "Run this from the umbrella repository root.\n",
        count($docFiles),
        MIN_DOC_FILES
    ));
    exit(1);
}

// Which plugin trees are actually present? Checks 3 and 4 depend on them.
$missingRepos = [];
foreach (REPO_PREFIXES as $prefix => $rel) {
    if (!is_dir($REPO_ROOT . '/' . $rel)) {
        $missingRepos[$prefix] = $rel;
    }
}
$treesPresent = $missingRepos === [];

/** Cache of parsed anchors per doc, so a hub file is read once. */
$anchorCache = [];

/**
 * Missing local paths, pending the gitignore question.
 *
 * @var list<array{file: string, line: int, path: string}> $pathCandidates
 */
$pathCandidates = [];

foreach ($docFiles as $rel) {
    $abs   = $REPO_ROOT . '/' . $rel;
    $lines = read_lines($abs);
    $counts['files']++;
    $fence     = null;
    $openedAt  = 0;

    foreach ($lines as $i => $line) {
        $lineNo = $i + 1;

        // Skip fenced code: a sample command is not a citation.
        $step  = fence_step($line, $fence);
        if ($step['state'] !== null && $fence === null) {
            $openedAt = $lineNo;
        }
        $fence = $step['state'];
        if ($step['fence']) {
            continue;
        }
        if ($fence !== null) {
            $counts['lines_in_fence']++;
            continue;
        }

        // ── 1. markdown links ───────────────────────────────────────────
        if (preg_match_all('/\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $line, $mm) > 0) {
            foreach ($mm[1] as $target) {
                if (preg_match('#^https?://#i', $target) === 1) {
                    $counts['links_external']++;
                    continue; // counted, never fetched
                }
                if (stripos($target, 'mailto:') === 0) {
                    $counts['links_mailto']++;
                    continue;
                }

                [$path, $anchor] = array_pad(explode('#', $target, 2), 2, null);

                // A bare "#anchor" points inside this same file.
                $targetRel = $path === '' || $path === null
                    ? $rel
                    : resolve_relative($rel, rawurldecode($path));

                if ($path !== '' && $path !== null) {
                    $counts['links_relative']++;
                    // ⚠ A target inside a sibling checkout is only checkable
                    // when that checkout is present. Counted, not guessed.
                    if ($targetRel !== null && !$treesPresent && points_into_tree($targetRel)) {
                        $counts['into_trees']++;
                        continue;
                    }
                    // ⚠ A plugin that is NOT one of the four is never checked
                    // out, here or in CI, so its files cannot be verified
                    // either way. Unverifiable, not broken.
                    if ($targetRel !== null
                        && strpos($targetRel, FOREIGN_PLUGIN_PREFIX) === 0
                        && !points_into_tree($targetRel)
                    ) {
                        $counts['foreign_plugin']++;
                        continue;
                    }
                    if ($targetRel === null || !file_exists($REPO_ROOT . '/' . $targetRel)) {
                        finding($rel, $lineNo, 'broken-link', $target);
                        continue;
                    }
                }

                if ($anchor === null || $anchor === '') {
                    continue;
                }

                // ⚠ Anchors are CHECKED where the target is markdown we can
                // read, and COUNTED AS UNCHECKED otherwise. Never silently
                // passed: "not checked" and "fine" are different answers.
                if ($targetRel === null
                    || substr(strtolower($targetRel), -3) !== '.md'
                    || !is_file($REPO_ROOT . '/' . $targetRel)
                ) {
                    $counts['anchors_unchecked']++;
                    continue;
                }

                if (!isset($anchorCache[$targetRel])) {
                    $anchorCache[$targetRel] = anchors_of(read_lines($REPO_ROOT . '/' . $targetRel));
                }
                $available = $anchorCache[$targetRel];

                // A file with no headings at all tells us nothing; don't
                // invent a finding from an unparseable target.
                if ($available === []) {
                    $counts['anchors_unchecked']++;
                    continue;
                }

                $counts['anchors_checked']++;
                if (!isset($available[strtolower(rawurldecode($anchor))])
                    && !isset($available[slugify(rawurldecode($anchor))])
                ) {
                    finding($rel, $lineNo, 'broken-anchor', $target);
                }
            }
        }

        // ── 3. repo:path citations ──────────────────────────────────────
        if (preg_match_all(
            '/\b(bcc-core|bcc-trust|bcc-search|bcc-frontend):([A-Za-z0-9_][A-Za-z0-9_.\/-]*)/',
            $line,
            $mm
        ) > 0) {
            foreach ($mm[0] as $k => $whole) {
                $prefix = $mm[1][$k];
                $sub    = rtrim($mm[2][$k], '.,;:');
                $counts['repo_citations']++;
                if (!$treesPresent) {
                    continue; // reported once, as SKIPPED, in the summary
                }
                $abs2 = $REPO_ROOT . '/' . REPO_PREFIXES[$prefix] . '/' . $sub;
                if (!file_exists($abs2)) {
                    finding($rel, $lineNo, 'missing-repo-path', $whole);
                }
            }
        }

        // ── 2. plain-path citations, umbrella-local ─────────────────────
        // ⚠ The prefixes here are exactly the ones the umbrella `.gitignore`
        // RE-INCLUDES (`/*` denies, then `!/docs/ !/scripts/ !/.claude/
        // !/.github/`). That is why the gitignore filter below is safe:
        // every candidate is already inside an allowlisted prefix. ⛔ Widen
        // this to `app/` or `bcc-frontend/` and the deny-all would hide every
        // miss there — see the harness case that fails if you do.
        if (preg_match_all('/`((?:docs|scripts|\.github|\.claude)\/[A-Za-z0-9_.\/-]+)`/', $line, $mm, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($mm[1] as $hit) {
                $p      = rtrim($hit[0], '.,;:');
                $offset = (int) $hit[1];
                $counts['paths']++;

                // ⚠ A git BRANCH name, not a path. `docs/`-prefixed branches
                // are a house convention, so "branch `docs/foo-bar`" reads as
                // a citation of a directory that never existed.
                $before = substr($line, 0, max(0, $offset - 1));
                if (preg_match('/\bbranch(?:es)?\s*$/i', rtrim($before, " \t`")) === 1) {
                    $counts['branch_names']++;
                    continue;
                }

                if (!$treesPresent && points_into_tree($p)) {
                    $counts['into_trees']++;
                    continue;
                }
                if (file_exists($REPO_ROOT . '/' . $p)) {
                    continue;
                }

                // ⚠ Before calling it missing: the docs cite SIBLING files in
                // plain form, with the repo named in the prose.
                if ($treesPresent && exists_in_sibling($REPO_ROOT, $p)) {
                    $counts['paths_in_sibling']++;
                    continue;
                }
                if (!$treesPresent) {
                    // Cannot tell whether a sibling holds it. Counted, not
                    // reported — the same rule the link check follows.
                    $counts['into_trees']++;
                    continue;
                }

                // Held back, not reported yet: a path git IGNORES by design
                // is not a stale citation, and that is one batched question
                // rather than one call per path.
                $pathCandidates[] = ['file' => $rel, 'line' => $lineNo, 'path' => $p];
            }
        }

        // ── 4. cited symbols, only BESIDE a cited file ──────────────────
        //
        // ⚠ "BESIDE" IS DELIBERATELY NARROW: the same line, which for a
        // markdown list item or table row is the same item or row. docs/ai
        // holds ~1180 backticked spans and only ~36 are symbol-shaped, so
        // checking every backticked token would be ~97% noise and would
        // teach everyone to ignore this guard. A symbol cited with no file
        // on its line is NOT checked, and is not counted as checked
        // either.
        // ⚠ An ANNOTATED line excuses its symbol spans, and every excused
        // span is COUNTED so the excuse shows up in the output rather than
        // thinning the corpus quietly. {@see GUARD_MARKER_RE}.
        $markerMatch = [];
        $marker = preg_match(GUARD_MARKER_RE, $line, $markerMatch) === 1
            ? $markerMatch[1]
            : null;

        foreach (symbols_on_line($line) as $sym) {
            if ($marker !== null) {
                $counts['symbols_unchecked']++;
                $counts[$marker === 'historical' ? 'sym_historical' : 'sym_placeholder']++;
                continue;
            }

            // ⚠⚠ THE CLASS NAMES ITS OWN FILE. Measured over 885 symbol
            // spans in these docs: requiring the file to be cited BESIDE the
            // symbol checks 2 of them on the same line (4 in the same block,
            // 12 in the same file), because the docs cite classes by name and
            // files by path and almost never pair the two. Resolving the file
            // from the CLASS checks 792 with no ambiguous names.
            //
            // ⚠ Unchecked, deliberately, and counted rather than dropped:
            //   - a bare `function()` -- nothing says which file it is in;
            //   - a class with NO file of that name (third-party, renamed, or
            //     a interface named differently);
            //   - a class whose basename matches MORE THAN ONE file -- the
            //     wrong one would produce a confident false finding.
            if ($sym['class'] === null) {
                $counts['symbols_unchecked']++;
                $counts['sym_no_class']++;
                continue;
            }
            if (!$treesPresent) {
                // ⚠ Counted WITH a reason. This branch used to increment the
                // total and no bucket, so the breakdown below did not sum and
                // the largest share of "not checked" had no stated cause.
                $counts['symbols_unchecked']++;
                $counts['sym_no_trees']++;
                continue;
            }

            $owner = symbol_index($REPO_ROOT)[strtolower($sym['class'])] ?? [];
            if ($owner === []) {
                // A third-party or vendored class, an interface named
                // differently, or one that has been renamed away.
                $counts['symbols_unchecked']++;
                $counts['sym_no_file']++;
                continue;
            }
            if (count($owner) > 1) {
                $counts['symbols_unchecked']++;
                $counts['sym_ambiguous']++;
                continue;
            }

            $hay = (string) @file_get_contents($REPO_ROOT . '/' . $owner[0]);
            if ($hay === '') {
                // ⚠ Unreadable or empty. A confident finding drawn from a
                // file we could not read is worse than no finding, so this
                // still declines — but it is now counted WITH a reason
                // instead of being tallied as CHECKED, which is what the
                // old `$hay !== ''` guard did: the "symbols checked" figure
                // silently included files that were never read.
                $counts['symbols_unchecked']++;
                $counts['sym_unreadable']++;
                continue;
            }

            $counts['symbols']++;

            // ⚠⚠ EXACT MEMBER MATCH, case-sensitive and whole-word.
            //
            // This was `stripos($hay, $member) === false` — a
            // case-insensitive SUBSTRING search over the file's whole text.
            // Note which way that failed: it made the guard MISS drift, not
            // invent it. `Logger::warn()` was satisfied by `warning()`, and
            // `Logger::WARNING()` by `warning()`, so a citation could name a
            // member that does not exist and read as present.
            //
            // ⚠ Expect this to ADD findings on the real corpus. That is the
            // point, and it is safe precisely because the guard is
            // report-only: it cannot turn a merge red, so a burst of newly
            // visible drift is information rather than an outage.
            //
            // ⚠ WHAT IT STILL CANNOT SEE: a member named only in a COMMENT
            // reads as present, because the haystack is raw file text. A
            // comment-stripping pass would need `token_get_all` for PHP and
            // something else for the `.ts`/`.tsx` files this index also
            // covers, so it is deliberately left as a follow-up rather than
            // half-done for one language.
            if (preg_match('/\b' . preg_quote($sym['member'], '/') . '\b/', $hay) !== 1) {
                finding($rel, $lineNo, 'missing-symbol', sprintf(
                    '%s::%s is not in %s',
                    $sym['class'],
                    $sym['member'],
                    $owner[0]
                ));
            }
        }
    }

    // ⚠ An UNCLOSED fence is REPORTED, not merely tolerated. It silences
    // every citation after it in the file, and nothing else in the output
    // would say so: the file simply stops producing findings, which reads
    // exactly like a clean file. That is the shape of the bug this fence
    // handling fixes, so the guard now names it.
    if ($fence !== null) {
        finding($rel, $openedAt, 'unclosed-fence', sprintf(
            'a %s fence opened here is never closed, so %d later line(s) were not checked',
            $fence[0] === '`' ? 'backtick' : 'tilde',
            count($lines) - $openedAt
        ));
    }
}

// ── filter the held-back paths through gitignore ────────────────────────

$ignoredPaths = git_ignored($REPO_ROOT, array_values(array_unique(
    array_map(static fn (array $c): string => $c['path'], $pathCandidates)
)));
$gitAvailable = $ignoredPaths !== null;
$ignoredHits  = 0;

foreach ($pathCandidates as $c) {
    if ($gitAvailable && isset($ignoredPaths[$c['path']])) {
        $ignoredHits++;
        continue;
    }
    finding($c['file'], $c['line'], 'missing-path', $c['path']);
}

// ── 5. snapshot ages ────────────────────────────────────────────────────

$snapshotReport = [];
foreach (SNAPSHOT_GLOBS as $rel) {
    $abs = $REPO_ROOT . '/' . $rel;
    if (!is_file($abs)) {
        continue;
    }
    $lines = read_lines($abs);
    foreach ($lines as $i => $line) {
        if (preg_match('/\**Snapshot:?\**[:\s]+(\d{4}-\d{2}-\d{2})/', $line, $m) !== 1) {
            continue;
        }
        $when = strtotime($m[1] . ' 00:00:00 UTC');
        if ($when === false) {
            break;
        }
        $ageDays = (int) floor(($NOW - $when) / 86400);
        $counts['snapshots']++;
        // ⚠ ALWAYS printed, finding or not: the age is the useful number,
        // and a threshold alone tells a reader nothing about how close a
        // doc is to it.
        $snapshotReport[] = sprintf('%-28s %s (%d days)', $rel, $m[1], $ageDays);
        if ($ageDays > $STALE_DAYS) {
            finding($rel, $i + 1, 'stale-snapshot', sprintf(
                '%s is %d days old (threshold %d)',
                $m[1],
                $ageDays,
                $STALE_DAYS
            ));
        }
        break; // the first marker is the file's snapshot
    }
}

// ── report ──────────────────────────────────────────────────────────────

echo "DOCS-STALENESS GUARD — report-only\n";
echo str_repeat('─', 72) . "\n";

if ($snapshotReport !== []) {
    echo "Snapshot ages (threshold {$STALE_DAYS} days):\n";
    foreach ($snapshotReport as $l) {
        echo "  {$l}\n";
    }
    echo "\n";
}

if ($findings !== []) {
    $byKind = [];
    foreach ($findings as $f) {
        $byKind[$f['kind']][] = $f;
    }
    ksort($byKind);
    foreach ($byKind as $kind => $list) {
        printf("%s (%d):\n", $kind, count($list));
        foreach ($list as $f) {
            printf("  %s:%d  %s\n", $f['file'], $f['line'], $f['detail']);
        }
        echo "\n";
    }
}

// ⚠ THE COUNTS ARE THE POINT. A guard that says only "PASS" cannot be told
// apart from a guard that scanned nothing, which is how a guard dies.
printf(
    "Scanned %d doc files: %d relative links, %d anchors checked (%d not checked), "
    . "%d local paths, %d repo:path citations, %d symbols checked (%d not checked), "
    . "%d snapshot markers. %d external link(s) counted, never fetched.\n",
    $counts['files'],
    $counts['links_relative'],
    $counts['anchors_checked'],
    $counts['anchors_unchecked'],
    $counts['paths'],
    $counts['repo_citations'],
    $counts['symbols'],
    $counts['symbols_unchecked'],
    $counts['snapshots'],
    $counts['links_external']
);

// ⚠⚠ "NOT CHECKED" IS BROKEN DOWN BY REASON, so every claim about this
// check can be read off the guard's own output. The PR that introduced it
// quoted "792 checked, 0 ambiguous" from a side measurement while the guard
// on the same trees reports a different split — a number nobody could have
// contradicted, because the guard did not print it.
$symReasons = $counts['sym_no_class'] + $counts['sym_no_file']
    + $counts['sym_ambiguous'] + $counts['sym_no_trees']
    + $counts['sym_placeholder'] + $counts['sym_historical']
    + $counts['sym_unreadable'];
printf(
    "  symbols not checked: %d no class in the citation, %d no file of that name, %d ambiguous name, "
    . "%d sibling tree absent, %d annotated placeholder, %d annotated historical, %d unreadable file.\n",
    $counts['sym_no_class'],
    $counts['sym_no_file'],
    $counts['sym_ambiguous'],
    $counts['sym_no_trees'],
    $counts['sym_placeholder'],
    $counts['sym_historical'],
    $counts['sym_unreadable']
);

// ⚠⚠ THE HAND-WRITTEN EXCEPTIONS GET THEIR OWN LINE, so nobody has to read
// the breakdown to notice that a human switched checks off. An annotation
// is the one "not checked" reason a person chooses, so it is the one most
// worth seeing grow: a rising number here means the corpus is being
// excused rather than fixed.
if ($counts['sym_placeholder'] + $counts['sym_historical'] > 0) {
    printf(
        "  %d symbol span(s) excused by an in-doc `docs-guard:` annotation (%d placeholder, %d historical).\n",
        $counts['sym_placeholder'] + $counts['sym_historical'],
        $counts['sym_placeholder'],
        $counts['sym_historical']
    );
}

// ⚠⚠ THE BREAKDOWN MUST SUM, and says so when it does not. Every bucket
// above is incremented beside the total, so a remainder means a `continue`
// was added without one -- exactly the omission that left 880 of 1231 with
// no stated reason. Printing it is cheaper than trusting the next edit.
if ($symReasons !== $counts['symbols_unchecked']) {
    printf(
        "  ⚠ %d not-checked symbol(s) UNATTRIBUTED: a skip was added without a reason bucket.\n",
        $counts['symbols_unchecked'] - $symReasons
    );
}

// ⚠⚠ THE SKIPPED-LINE COUNT IS PART OF THE ANSWER. A fence bug made this
// script skip 9,787 lines -- 11,752 of the contract's 14,540 -- and report
// CLEAN over them with nothing in its output to show it. A reader can now
// see how much of the corpus was treated as code.
printf(
    "  %d line(s) inside fenced code, not checked (sample commands are not citations).\n",
    $counts['lines_in_fence']
);

if ($counts['paths_in_sibling'] > 0 || $counts['branch_names'] > 0 || $counts['foreign_plugin'] > 0) {
    printf(
        "  not reported: %d plain path(s) found in a sibling checkout, %d `docs/`-prefixed branch name(s), "
        . "%d link(s) into a plugin nothing checks out.\n",
        $counts['paths_in_sibling'],
        $counts['branch_names'],
        $counts['foreign_plugin']
    );
}

// ⚠ Archived docs, apart. They are frozen by design: they record what was
// true when they were written, and nobody is going to repair their
// citations. COUNTED so they are visible, not listed so they are never
// mistaken for live drift.
if ($archived !== []) {
    // ⚠ "counted, not listed", said plainly. Listing them would bury the
    // live findings under the archive's -- compare the two counts in the
    // summary -- which is the failure mode splitting them off exists to
    // prevent.
    //
    // ⚠⚠ The figure that used to sit here, "46 against 17 on today's
    // tree", is exactly how a comment goes stale: the live count moved with
    // the fence fix. A comment that points at the output cannot.
    printf(
        "%d finding(s) in docs/archive/ counted separately and NOT listed:"
        . " archived docs are frozen by design, so they are not live drift.\n",
        count($archived)
    );
}

if ($gitAvailable) {
    if ($ignoredHits > 0) {
        printf(
            "%d missing path(s) not reported: git ignores them by design "
            . "(generated artifacts, transient worktrees).\n",
            $ignoredHits
        );
    }
} else {
    // ⚠ Said out loud. Without git the gitignore question cannot be asked,
    // so generated artifacts WILL appear below. That is a different output
    // from the same tree, and a reader should know which they are looking at.
    echo "NOTE: git not available — generated/ignored paths are NOT filtered out.\n";
}

if (!$treesPresent) {
    echo "\n";
    printf(
        "SKIPPED: repo:path and cited-symbol checks (%d citation(s) seen, 0 verified),\n"
        . "         plus %d link(s)/path(s) that resolve into a sibling checkout.\n",
        $counts['repo_citations'],
        $counts['into_trees']
    );
    foreach ($missingRepos as $prefix => $relDir) {
        printf("  - %s not checked out at %s\n", $prefix, $relDir);
    }
    // ⚠ Said plainly, because a SKIPPED here must not be mistaken for a
    // clean CI run: the CI job checks out all four siblings, so these two
    // classes DO run there.
    echo "  These two classes are NOT verified in this run. CI checks out all four\n";
    echo "  sibling repos, so they are checked there — a local SKIPPED is not a CI pass.\n";
}

echo "\n";
printf(
    "%s: %d finding(s). Report-only — this never fails the build.\n",
    $findings === [] ? 'CLEAN' : 'FINDINGS',
    count($findings)
);

// Report mode exits 0 whatever it found. Only --strict can exit 1, and only
// a human or a deliberate promotion passes it.
exit($STRICT && $findings !== [] ? 1 : 0);

// ── helpers ─────────────────────────────────────────────────────────────

/**
 * Does this repo-relative path fall inside one of the sibling checkouts?
 *
 * ⚠⚠ THE GATE FOLLOWS THE RESOLVED PATH, NOT THE CITATION'S SYNTAX. A
 * plain markdown link can traverse into a plugin tree
 * (`../../app/public/wp-content/plugins/bcc-trust/...`), and on a bare
 * umbrella checkout that is "missing" for the same reason a `repo:path`
 * citation is. Gating only the `repo:path` form reported 132 false broken
 * links on the first real-tree run.
 */
function points_into_tree(string $rel): bool
{
    foreach (REPO_PREFIXES as $prefix) {
        if ($rel === $prefix || strpos($rel, $prefix . '/') === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Resolve a relative link target against the citing file's directory.
 * Returns null when it climbs out of the repository.
 */
function resolve_relative(string $fromRel, string $target): ?string
{
    if ($target === '') {
        return null;
    }
    if ($target[0] === '/') {
        return ltrim($target, '/');
    }

    $base  = rtrim(str_replace('\\', '/', dirname($fromRel)), '/');
    $parts = $base === '' || $base === '.' ? [] : explode('/', $base);

    foreach (explode('/', $target) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            if ($parts === []) {
                return null; // outside the repo
            }
            array_pop($parts);
            continue;
        }
        $parts[] = $seg;
    }

    return implode('/', $parts);
}

/**
 * Symbol-shaped backticked spans on one line.
 *
 * Only the QUALIFIED forms carry a class: `Class::method`,
 * `Class::method()`, `Class->method()`. That class name is what ties the
 * citation to a file, so it is kept.
 *
 * ⚠ A bare `function_name()` is returned with a null class and is NEVER
 * checked. Nothing in the text says which file it belongs to, and guessing
 * from the nearest path on the line is precisely what produced three false
 * findings out of three. It is counted as unchecked so the narrowing is
 * visible in the summary rather than silent.
 *
 * @return list<array{class: string|null, member: string}>
 */
function symbols_on_line(string $line): array
{
    $out  = [];
    $seen = [];
    if (preg_match_all('/`([^`]+)`/', $line, $spans) > 0) {
        foreach ($spans[1] as $span) {
            $span = trim($span);
            if (preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)(?:::|->)([A-Za-z_][A-Za-z0-9_]*)\(?\)?$/', $span, $m) === 1) {
                $cls = $m[1];
                // A fully-qualified name cites its own basename.
                if (($pos = strrpos($cls, '\\')) !== false) {
                    $cls = substr($cls, $pos + 1);
                }
                $key = $cls . '::' . $m[2];
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $out[]      = ['class' => $cls, 'member' => $m[2]];
                }
                continue;
            }
            if (preg_match('/^([a-z_][a-z0-9_]*)\(\)$/i', $span, $m) === 1) {
                $key = '()' . $m[1];
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $out[]      = ['class' => null, 'member' => $m[1]];
                }
            }
        }
    }

    return $out;
}

/**
 * Lowercased class basename => the file(s) of that name across the four
 * trees, built once.
 *
 * ⚠ A name held by SEVERAL files is returned with all of them, so the
 * caller can decline to guess. Picking one would turn an ambiguous name
 * into a confident false finding, which is the failure mode this whole
 * guard is trying not to have.
 *
 * `vendor/`, `node_modules/`, `.git/` and `.next/` are skipped: a vendored
 * class of the same name is not what a doc cites.
 *
 * @return array<string, list<string>>
 */
function symbol_index(string $root): array
{
    static $index = null;
    if ($index !== null) {
        return $index;
    }

    $index = [];
    $skip  = ['vendor' => true, 'node_modules' => true, '.git' => true, '.next' => true];

    foreach (REPO_PREFIXES as $rel) {
        $abs = $root . '/' . $rel;
        if (!is_dir($abs)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($abs, RecursiveDirectoryIterator::SKIP_DOTS),
                static function ($current) use ($skip): bool {
                    /** @var SplFileInfo $current */
                    return !$current->isDir() || !isset($skip[$current->getFilename()]);
                }
            )
        );
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            if (!$f->isFile()) {
                continue;
            }
            $ext = strtolower($f->getExtension());
            if ($ext !== 'php' && $ext !== 'ts' && $ext !== 'tsx') {
                continue;
            }
            $base = strtolower($f->getBasename('.' . $f->getExtension()));
            $path = str_replace('\\', '/', $f->getPathname());
            $index[$base][] = ltrim(substr($path, strlen(str_replace('\\', '/', $root))), '/');
        }
    }

    return $index;
}

/**
 * Of the given repo-relative paths, which does git deliberately ignore?
 *
 * ⚠ A path the repository does not track is not a stale citation. 12 of
 * the first run's 64 missing-path findings were generated artifacts
 * (`scripts/perf/results/*.out`) and transient worktrees, which exist on
 * the machine that made them and nowhere else. Reporting them teaches a
 * reader to skim the list, which costs more than the findings are worth.
 *
 * One `git check-ignore --stdin` call, not one per path. If git is not
 * available nothing is filtered, and the summary says so rather than
 * quietly dropping the distinction.
 *
 * @param list<string> $paths
 * @return array<string, true>
 */
function git_ignored(string $root, array $paths): ?array
{
    if ($paths === []) {
        return [];
    }

    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open(
        'git check-ignore --stdin',
        $desc,
        $pipes,
        $root
    );
    if (!is_resource($proc)) {
        return null;
    }

    fwrite($pipes[0], implode("\n", $paths) . "\n");
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($proc);

    // ⚠⚠ THE EXIT STATUS IS THE ANSWER. `proc_open()` succeeds whenever a
    // shell starts, so without this a missing git (127) or a non-repository
    // (128) returned an EMPTY set and read as "git answered: nothing is
    // ignored". The summary then claimed a distinction it could not make.
    // check-ignore uses 0 = some path ignored, 1 = none; anything else is
    // not an answer.
    if ($status !== 0 && $status !== 1) {
        return null;
    }

    $ignored = [];
    foreach (preg_split("/\r\n|\n/", $out) ?: [] as $l) {
        $l = trim($l);
        if ($l !== '') {
            $ignored[str_replace('\\', '/', $l)] = true;
        }
    }

    return $ignored;
}
