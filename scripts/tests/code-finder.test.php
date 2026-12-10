<?php
/** External CLI acceptance tests against synthetic Git repos; no app, network or DB. */
declare(strict_types=1);

$finder = dirname(__DIR__) . '/impact/bcc-find.php';
$scratchParent = (string) realpath(sys_get_temp_dir());
$scratch = $scratchParent . '/bcc-find-fixture-' . bin2hex(random_bytes(6));
$passed = 0;
$failed = 0;

function test_command(array $command, ?string $cwd = null): array
{
    $pipes = [];
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($proc)) {
        throw new RuntimeException('fixture process could not start');
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}

function fixture_write(string $path, string $contents): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    if (file_put_contents($path, $contents) === false) {
        throw new RuntimeException('cannot write fixture');
    }
}

function fixture_git(string $dir, array $args): string
{
    [$code, $out, $err] = test_command(array_merge(['git', '-C', $dir], $args));
    if ($code !== 0) {
        throw new RuntimeException('fixture Git ' . $args[0] . ' failed: ' . $err);
    }
    return trim($out);
}

function fixture_commit(string $dir, string $message): string
{
    fixture_git($dir, ['add', '.']);
    fixture_git($dir, ['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
        'commit', '-q', '-m', $message]);
    return fixture_git($dir, ['rev-parse', 'HEAD']);
}

function run_finder(array $args, bool $json = true): array
{
    global $finder, $scratch;
    $command = array_merge([PHP_BINARY, $finder], $args,
        ['--root', $scratch, '--catalog', $scratch . '/catalog.json']);
    if ($json) {
        $command[] = '--json';
    }
    [$code, $out, $err] = test_command($command);
    return [$code, $json ? json_decode($out, true) : $out, $err, $out];
}

function expect_case(string $name, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo '  ok ' . $name . "\n";
    } else {
        $failed++;
        echo '  FAIL ' . $name . "\n";
    }
}

function fixture_remove(string $dir): void
{
    foreach (new DirectoryIterator($dir) as $entry) {
        if ($entry->isDot()) {
            continue;
        }
        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            fixture_remove($path);
        } else {
            // Git can mark object files read-only on Windows.
            chmod($path, 0666);
            unlink($path);
        }
    }
    rmdir($dir);
}

try {
    $dirs = ['umbrella' => $scratch, 'bcc-core' => $scratch . '/app/public/wp-content/plugins/bcc-core',
        'bcc-trust' => $scratch . '/app/public/wp-content/plugins/bcc-trust',
        'bcc-search' => $scratch . '/app/public/wp-content/plugins/bcc-search',
        'bcc-frontend' => $scratch . '/bcc-frontend'];
    fixture_write($scratch . '/.gitignore', "app/\nbcc-frontend/\ncatalog.json\n");
    fixture_write($scratch . '/docs/features.md', "# Synthetic features\n");
    fixture_write($dirs['bcc-core'] . '/src/SharedHelper.php', '<?php namespace Core; final class SharedHelper {}');
    fixture_write($dirs['bcc-trust'] . '/app/ClaimService.php', <<<'PHP'
<?php
namespace Demo;
// function ImaginaryMention() {} and class CommentOnly {}
final class ClaimService {
    public function claim(): bool { return true; }
}
function actualHelper(): void {}
PHP);
    fixture_write($dirs['bcc-trust'] . '/includes/database/schema.php', '<?php function installFixtureSchema(): void {}');
    fixture_write($dirs['bcc-trust'] . '/app/Mention.php', '<?php $text = "class CommentOnly {}";');
    fixture_write($dirs['bcc-trust'] . '/vendor/Ignored.php', '<?php class DependencyOnly {}');
    fixture_write($dirs['bcc-trust'] . '/tests/Fake.php', '<?php class FixtureOnly {}');
    fixture_write($dirs['bcc-search'] . '/app/SearchController.php', '<?php namespace Search; final class SearchController {}');
    fixture_write($dirs['bcc-frontend'] . '/src/client.ts', <<<'TS'
// function CommentOnly() {}
export async function getSearchSuggestions(): Promise<string[]> { return []; }
export const SearchBox = () => null;
type SearchResult = { id: string };
TS);
    fixture_write($dirs['bcc-frontend'] . '/tailwind.config.ts', 'export default {};');
    $baselines = [];
    foreach ($dirs as $repo => $dir) {
        fixture_git($dir, ['init', '-q']);
        $baselines[$repo] = fixture_commit($dir, 'fixture source');
        fixture_git($dir, ['update-ref', 'refs/remotes/origin/main', $baselines[$repo]]);
    }
    $catalog = ['version' => 1, 'baselines' => $baselines, 'features' => [
        ['id' => 'claims', 'title' => 'Ownership claims', 'aliases' => ['validator claim', 'claim'],
            'ui' => ['/v/[slug]'], 'docs' => ['umbrella:docs/features.md#synthetic-features'],
            'entrypoints' => ['bcc-trust:app/ClaimService.php', 'bcc-core:src/SharedHelper.php'],
            'impact' => ['php scripts/impact/bcc-impact.php tests bcc-trust:app/ClaimService.php']],
        ['id' => 'communities', 'title' => 'Communities', 'aliases' => ['join community', 'claim'],
            'ui' => ['/communities', '/communities/[slug]', '/u/me?tab=communities'],
            'docs' => ['umbrella:docs/features.md'], 'entrypoints' => ['bcc-trust:app/ClaimService.php'], 'impact' => []],
        ['id' => 'search', 'title' => 'Search suggestions', 'aliases' => ['autocomplete'], 'ui' => ['/search'],
            'docs' => ['umbrella:docs/features.md'],
            'entrypoints' => ['bcc-frontend:src/client.ts', 'bcc-search:app/SearchController.php'], 'impact' => []],
    ]];
    $saveCatalog = static function () use (&$catalog, $scratch): void {
        fixture_write($scratch . '/catalog.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    };
    $saveCatalog();

    [$rc, $data, $err] = run_finder(['features']);
    expect_case('catalog lists features without implying source validation', $rc === 0 && $err === ''
        && $data['total_matches'] === 3 && str_contains($data['validation'], 'catalog-only'));
    [$rc, $data, $err] = run_finder(['feature', 'validator claim']);
    expect_case('everyday alias finds cross-repo entrypoints', $rc === 0 && $err === ''
        && $data['matches'][0]['id'] === 'claims' && count($data['matches'][0]['entrypoints']) === 2
        && count($data['sources']) === 5 && strlen($data['catalog']['sha256']) === 64);
    expect_case('clean matching checkouts get executable impact root overrides', $data['relationship_lookup']['checkout_inputs_ready']
        && str_contains($data['matches'][0]['impact'][0], "--root '" . str_replace('\\', '/', $scratch) . "'")
        && str_contains($data['matches'][0]['impact'][0], '--plugins-dir')
        && str_contains($data['matches'][0]['impact'][0], '--frontend'));
    [$rc, $data] = run_finder(['feature', 'join community']);
    expect_case('join community phrase finds membership area', $rc === 0 && $data['matches'][0]['id'] === 'communities');
    [$rc, $data] = run_finder(['feature', 'https://bluecollarcrypto.io/communities?page=2&utm_source=fixture#tab']);
    expect_case('full URL strips pagination tracking and fragment', $rc === 0 && $data['matches'][0]['id'] === 'communities');
    [$rc, $data] = run_finder(['feature', '/v/example-validator']);
    expect_case('concrete dynamic UI path finds template', $rc === 0 && $data['matches'][0]['id'] === 'claims');
    [$rc, $data] = run_finder(['feature', 'https://bluecollarcrypto.io/u/me?tab=communities&utm_source=fixture']);
    expect_case('semantic tab is preserved', $rc === 0 && $data['matches'][0]['id'] === 'communities');
    [$rc, $data] = run_finder(['feature', 'claim', '--limit', '1']);
    expect_case('ambiguous alias is explicit and output bounded', $rc === 0 && $data['ambiguous']
        && $data['total_matches'] === 2 && $data['truncated'] && count($data['matches']) === 1);
    [$rc, $data] = run_finder(['feature', 'unmapped phrase']);
    expect_case('unknown feature is no match', $rc === 1 && $data['matches'] === []);
    [$rc, $data, $err] = run_finder(['check']);
    expect_case('whole catalog validates all selected repo targets', $rc === 0 && $err === '' && $data['unresolved'] === []);
    [$rc, $data] = run_finder(['symbol', 'ClaimService::claim', '--repo', 'bcc-trust']);
    expect_case('PHP method is a parsed declaration with source location', $rc === 0 && $data['total_matches'] === 1
        && $data['matches'][0]['symbol'] === 'Demo\\ClaimService::claim' && $data['matches'][0]['line'] > 0);
    [$rc, $data] = run_finder(['symbol', 'SharedHelper']);
    expect_case('symbol search reaches another plugin', $rc === 0 && $data['matches'][0]['target'] === 'bcc-core:src/SharedHelper.php');
    [$rc, $data] = run_finder(['symbol', 'getSearchSuggestions', '--repo', 'bcc-frontend']);
    expect_case('TS exported function reuses lexer declarations', $rc === 0 && $data['total_matches'] === 1
        && $data['matches'][0]['kind'] === 'function');
    [$rc, $data] = run_finder(['symbol', 'SearchResult', '--repo', 'bcc-frontend']);
    expect_case('TS local type declaration is discoverable', $rc === 0 && $data['matches'][0]['kind'] === 'type');
    [$rc, $data] = run_finder(['symbol', 'CommentOnly']);
    expect_case('comments and strings never become definitions', $rc === 1 && $data['matches'] === []);
    [$rc, $data] = run_finder(['symbol', 'DependencyOnly']);
    expect_case('dependency code is excluded', $rc === 1 && $data['matches'] === []);
    [$rc, $data] = run_finder(['symbol', 'FixtureOnly']);
    expect_case('test fixture code is excluded', $rc === 1 && $data['matches'] === []);
    [$rc, $data] = run_finder(['symbol', 'installFixtureSchema', '--repo', 'bcc-trust']);
    expect_case('first-party includes and database declarations are covered', $rc === 0
        && $data['matches'][0]['target'] === 'bcc-trust:includes/database/schema.php');
    [$rc, $data] = run_finder(['file', 'schema', '--repo', 'bcc-trust']);
    expect_case('file search discovers includes path without reading code', $rc === 0 && $data['total_matches'] === 1);
    [$rc, $data] = run_finder(['file', 'tailwind.config.ts', '--repo', 'bcc-frontend']);
    expect_case('root source filenames can contain several dots', $rc === 0
        && $data['matches'][0]['target'] === 'bcc-frontend:tailwind.config.ts');
    [$rc, $data] = run_finder(['symbol', 'ClaimService; echo never-executed', '--repo', 'bcc-trust']);
    expect_case('shell metacharacters remain a literal query', $rc === 1 && $data['matches'] === []);

    // Dirty and committed checkout changes must not replace the selected origin/main blobs.
    fixture_write($dirs['bcc-trust'] . '/app/ClaimService.php', '<?php class DirtyOnly {}');
    [$rc, $data] = run_finder(['feature', 'validator claim']);
    expect_case('dirty checkout never inherits Git-blob provenance for impact', $rc === 0
        && !$data['relationship_lookup']['checkout_inputs_ready']
        && str_contains($data['matches'][0]['impact'][0], '<matching plugin trees>')
        && !$data['sources']['bcc-trust']['worktree_clean']);
    [$rc, $data] = run_finder(['symbol', 'DirtyOnly', '--repo', 'bcc-trust']);
    expect_case('uncommitted source never changes selected Git-ref lookup', $rc === 1 && $data['matches'] === []);
    fixture_commit($dirs['bcc-trust'], 'fixture divergent checkout');
    [$rc, $data] = run_finder(['symbol', 'ClaimService::claim', '--repo', 'bcc-trust']);
    expect_case('divergent checkout head is identified and origin content retained', $rc === 0
        && !$data['sources']['bcc-trust']['checkout_head_matches_ref']);
    [$rc, $data] = run_finder(['symbol', 'DirtyOnly', '--repo', 'bcc-trust', '--ref', 'HEAD']);
    expect_case('explicit HEAD reads branch code and marks changed catalog revision', $rc === 0
        && $data['sources']['bcc-trust']['catalog_revision_changed']);
    [$rc, $data] = run_finder(['symbol', 'DirtyOnly', '--repo', 'bcc-trust', '--ref', 'missing-ref']);
    expect_case('missing Git ref is unavailable instead of no matches', $rc === 2);

    $catalog['features'][0]['entrypoints'][] = 'bcc-trust:app/RenamedAway.php';
    $saveCatalog();
    [$rc, $data] = run_finder(['check']);
    expect_case('renamed or missing catalog path fails with exact unresolved target', $rc === 1
        && $data['unresolved'][0]['target'] === 'bcc-trust:app/RenamedAway.php');
    array_pop($catalog['features'][0]['entrypoints']);
    $saveCatalog();

    [$rc, , $err] = run_finder(['symbol', 'ClaimService', '--repo', 'bcc-trust', '--plugins-dir', $scratch . '/absent']);
    expect_case('missing source repo fails closed', $rc === 2 && str_contains($err, 'missing repo'));
    mkdir($scratch . '/fake-plugins/bcc-trust', 0777, true);
    [$rc, , $err] = run_finder(['symbol', 'ClaimService', '--repo', 'bcc-trust', '--plugins-dir', $scratch . '/fake-plugins']);
    expect_case('nonrepo child cannot silently fall back to umbrella Git root', $rc === 2 && str_contains($err, 'not its own Git checkout'));
    [$rc] = run_finder(['feature', 'validator claim', '--limit', '0']);
    expect_case('invalid output limit is rejected', $rc === 2);

    // More candidate blobs than the cap cannot be reported as a complete no-match answer.
    $capRepo = $scratch . '/cap-sources/bcc-search';
    for ($i = 0; $i < 401; $i++) {
        fixture_write($capRepo . '/app/Lead' . $i . '.php', '<?php // CapNeedle is a mention, not a definition.');
    }
    fixture_git($capRepo, ['init', '-q']);
    fixture_commit($capRepo, 'fixture candidate cap');
    [$rc, $data] = run_finder(['symbol', 'CapNeedle', '--repo', 'bcc-search', '--ref', 'HEAD',
        '--plugins-dir', $scratch . '/cap-sources']);
    expect_case('candidate cap returns incomplete coverage even with no definitions', $rc === 2
        && $data['coverage']['partial'] && $data['coverage']['candidate_files_parsed'] === 400);

    // Same inputs yield identical output, and read-only commands do not move source heads or create tracked changes.
    $before = [];
    $indexBefore = [];
    foreach ($dirs as $repo => $dir) {
        $before[$repo] = [fixture_git($dir, ['rev-parse', 'HEAD']), fixture_git($dir, ['status', '--porcelain'])];
        $indexBefore[$repo] = hash_file('sha256', $dir . '/.git/index');
    }
    [$rc, , , $first] = run_finder(['feature', 'search suggestions']);
    [$rc2, , , $second] = run_finder(['feature', 'search suggestions']);
    $after = [];
    $indexAfter = [];
    foreach ($dirs as $repo => $dir) {
        $indexAfter[$repo] = hash_file('sha256', $dir . '/.git/index');
        $after[$repo] = [fixture_git($dir, ['rev-parse', 'HEAD']), fixture_git($dir, ['status', '--porcelain'])];
    }
    expect_case('stable inputs give deterministic JSON', $rc === 0 && $rc2 === 0 && $first === $second);
    expect_case('lookup leaves all source heads and working trees unchanged', $before === $after);
    expect_case('lookup does not refresh or rewrite source Git indexes', $indexBefore === $indexAfter);
} catch (Throwable $error) {
    $failed++;
    echo '  HARNESS ERROR: ' . $error->getMessage() . "\n";
} finally {
    // Only this newly created, uniquely named fixture is eligible for recursive cleanup.
    if (is_dir($scratch) && realpath(dirname($scratch)) === $scratchParent
        && str_starts_with(basename($scratch), 'bcc-find-fixture-') && !is_link($scratch)) {
        fixture_remove($scratch);
    }
}
echo 'code-finder: passed=' . $passed . ' failed=' . $failed . "\n";
exit($failed === 0 ? 0 : 1);
