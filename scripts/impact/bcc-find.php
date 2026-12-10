<?php
/**
 * Small feature-to-code finder. Reads Git objects, never the live site's files.
 * Locations are navigation leads, not a claim that every caller was followed.
 */
declare(strict_types=1);

require_once __DIR__ . '/ts-clients.php';
require_once __DIR__ . '/tests-map.php';

const FIND_REPOS = ['umbrella', 'bcc-core', 'bcc-trust', 'bcc-search', 'bcc-frontend'];
const FIND_MAX_FILES = 400;

function find_usage(): string
{
    return <<<'TXT'
usage: php scripts/impact/bcc-find.php <command> [query] [options]
  features               list the compact feature catalog (no source validation)
  feature "words or URL" feature aliases, entry points and impact follow-ups
  file "path or name"    matching first-party tracked file locations
  symbol "name"          PHP classes/methods/functions and TS top-level declarations
  check                  validate every catalog target against the selected Git refs
options:
  --root <umbrella>       checkout holding the five repos (default: this checkout)
  --plugins-dir <dir>     override the directory containing the three plugin repos
  --frontend <dir>        override bcc-frontend's checkout
  --ref <ref>             Git ref in each source repo (default: origin/main)
  --repo <name>           narrow file/symbol queries to one repo (umbrella included)
  --catalog <file>        alternate feature catalog (default: features.json beside CLI)
  --limit <1..50>         maximum result entries (default: 8; features/check list all)
  --json                 machine-readable output
Lookup reads locally cached Git refs. Fetch them explicitly when current main is needed.
Exit: 0 found/valid; 1 no match or stale catalog target; 2 unavailable/invalid input.
TXT;
}

/** Run Git without a shell. No command here writes or fetches. */
function find_git(string $repo, array $args, array $allowed = [0]): string
{
    $pipes = [];
    $process = proc_open(array_merge(['git', '--no-optional-locks', '-C', $repo], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('cannot start Git');
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if (!in_array($code, $allowed, true)) {
        // Git stderr can contain machine paths; the public-facing diagnostic needs none.
        throw new RuntimeException('Git read failed (' . $args[0] . ', exit ' . $code . ')');
    }
    if ($out === false || $err === false) {
        throw new RuntimeException('cannot read Git result');
    }
    return $out;
}

function find_options(array $argv): array
{
    $out = ['command' => $argv[1] ?? '', 'query' => [], 'root' => dirname(__DIR__, 2),
        'ref' => 'origin/main', 'catalog' => __DIR__ . '/features.json', 'limit' => 8];
    for ($i = 2; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '--json') {
            $out['json'] = true;
        } elseif (str_starts_with($arg, '--')) {
            $key = substr($arg, 2);
            if (!in_array($key, ['root', 'plugins-dir', 'frontend', 'ref', 'repo', 'catalog', 'limit'], true)
                || !isset($argv[$i + 1]) || str_starts_with($argv[$i + 1], '--')) {
                throw new InvalidArgumentException('unknown option or missing value: ' . $arg);
            }
            $out[$key] = $argv[++$i];
        } else {
            $out['query'][] = $arg;
        }
    }
    $out['query'] = trim(implode(' ', $out['query']));
    if (!ctype_digit((string) $out['limit']) || (int) $out['limit'] < 1 || (int) $out['limit'] > 50) {
        throw new InvalidArgumentException('--limit must be 1..50');
    }
    $out['limit'] = (int) $out['limit'];
    if (isset($out['repo']) && !in_array($out['repo'], FIND_REPOS, true)) {
        throw new InvalidArgumentException('--repo must name one of: ' . implode(', ', FIND_REPOS));
    }
    if ($out['ref'] === '' || str_starts_with($out['ref'], '-') || str_contains($out['ref'], ':')) {
        throw new InvalidArgumentException('invalid Git ref');
    }
    return $out;
}

function find_target(string $target): array
{
    if (preg_match('/^(umbrella|bcc-core|bcc-trust|bcc-search|bcc-frontend):([^#]+)(?:#.*)?$/D', $target, $m) !== 1
        || str_starts_with($m[2], '/') || str_contains($m[2], '\\')
        || preg_match('~(^|/)\.{1,2}(/|$)~', $m[2]) === 1) {
        throw new InvalidArgumentException('invalid catalog target: ' . $target);
    }
    return [$m[1], $m[2]];
}

function find_catalog(string $path): array
{
    if (!is_readable($path)) {
        throw new InvalidArgumentException('catalog is missing or unreadable');
    }
    $catalog = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($catalog) || ($catalog['version'] ?? null) !== 1 || !is_array($catalog['features'] ?? null)
        || $catalog['features'] === [] || !is_array($catalog['baselines'] ?? null)) {
        throw new InvalidArgumentException('invalid feature catalog schema');
    }
    $ids = [];
    foreach ($catalog['features'] as $feature) {
        if (!is_array($feature) || !is_string($feature['id'] ?? null) || !is_string($feature['title'] ?? null)
            || isset($ids[$feature['id']])) {
            throw new InvalidArgumentException('catalog requires unique feature ids and titles');
        }
        $ids[$feature['id']] = true;
        foreach (['aliases', 'ui', 'docs', 'entrypoints', 'impact'] as $key) {
            if (!is_array($feature[$key] ?? null)) {
                throw new InvalidArgumentException('catalog feature missing list: ' . $key);
            }
            foreach ($feature[$key] as $value) {
                if (!is_string($value)) {
                    throw new InvalidArgumentException('catalog lists must contain strings');
                }
            }
        }
        foreach (array_merge($feature['docs'], $feature['entrypoints']) as $target) {
            find_target($target);
        }
    }
    return $catalog;
}

/** Repo locations are explicit; a missing nested repo cannot fall back to its parent. */
function find_sources(array $opts, array $names): array
{
    $root = (string) $opts['root'];
    $plugins = (string) ($opts['plugins-dir'] ?? $root . '/app/public/wp-content/plugins');
    $paths = ['umbrella' => $root, 'bcc-core' => $plugins . '/bcc-core',
        'bcc-trust' => $plugins . '/bcc-trust', 'bcc-search' => $plugins . '/bcc-search',
        'bcc-frontend' => (string) ($opts['frontend'] ?? $root . '/bcc-frontend')];
    $sources = [];
    foreach ($names as $name) {
        $path = realpath($paths[$name]);
        if ($path === false || !is_dir($path)) {
            throw new RuntimeException('missing repo: ' . $name . ' (use --root/--plugins-dir/--frontend)');
        }
        $top = trim(find_git($path, ['rev-parse', '--show-toplevel']));
        if (strtolower(str_replace('\\', '/', $top)) !== strtolower(str_replace('\\', '/', $path))) {
            throw new RuntimeException('input is not its own Git checkout: ' . $name);
        }
        $sha = trim(find_git($path, ['rev-parse', '--verify', $opts['ref'] . '^{commit}']));
        $head = trim(find_git($path, ['rev-parse', '--verify', 'HEAD^{commit}']));
        $clean = trim(find_git($path, ['status', '--porcelain', '--untracked-files=normal'])) === '';
        $sources[$name] = ['path' => $path, 'ref' => $opts['ref'], 'revision' => $sha,
            'checkout_head_matches_ref' => $sha === $head, 'worktree_clean' => $clean];
    }
    return $sources;
}

function find_provenance(array $sources, array $catalog): array
{
    $out = [];
    foreach ($sources as $name => $source) {
        $baseline = $catalog['baselines'][$name] ?? null;
        $out[$name] = ['ref' => $source['ref'], 'revision' => $source['revision'],
            'checkout_head_matches_ref' => $source['checkout_head_matches_ref'], 'catalog_baseline' => $baseline,
            'worktree_clean' => $source['worktree_clean'],
            'catalog_revision_changed' => $baseline !== $source['revision']];
    }
    return $out;
}

function find_files(array $source): array
{
    return array_values(array_filter(explode("\0", find_git($source['path'],
        ['ls-tree', '-rz', '--name-only', $source['revision']]))));
}

/** Only first-party source/docs; dependencies, fixtures and private configuration stay outside discovery. */
function find_allowed(string $repo, string $path, bool $symbols = false): bool
{
    if (preg_match('~(^|/)(vendor|node_modules|tests|fixtures|\.next|dist|build|[^/]*\.test\.[^/]+|[^/]*\.spec\.[^/]+)(/|$)~i', $path)
        || preg_match('~(^|/)\.~', $path) || str_contains($path, '.lock')) {
        return false;
    }
    $roots = $repo === 'umbrella' ? '~^(scripts/|docs/|bcc-global-library/|AGENTS\.md$|CLAUDE\.md$|README\.md$)~'
        : '~^(src/|app/|includes/|migrations/|assets/|docs/|scripts/|[A-Za-z0-9_][A-Za-z0-9_.-]*\.(php|ts|md)$)~';
    return preg_match($roots, $path) === 1
        && preg_match($symbols ? '/\.(php|ts|tsx)$/i' : '/\.(php|ts|tsx|js|mjs|css|md|sh)$/i', $path) === 1;
}

/** Ignore pagination/tracking, preserve the tabs and directory kinds that select a feature. */
function find_ui_key(string $value): ?string
{
    if (!str_starts_with($value, '/') && preg_match('~^https?://~i', $value) !== 1) {
        return null;
    }
    $parts = parse_url($value);
    if ($parts === false) {
        return null;
    }
    $path = rtrim((string) ($parts['path'] ?? '/'), '/');
    $path = $path === '' ? '/' : $path;
    $params = [];
    parse_str((string) ($parts['query'] ?? ''), $params);
    $semantic = [];
    foreach (['tab', 'kind'] as $key) {
        if (is_string($params[$key] ?? null)) {
            $semantic[$key] = $params[$key];
        }
    }
    return strtolower($path . ($semantic === [] ? '' : '?' . http_build_query($semantic)));
}

function find_ui_matches(string $template, string $query): bool
{
    $parts = preg_split('/(\[[^\]]+\])/', $template, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return false;
    }
    $pattern = '';
    foreach ($parts as $part) {
        $pattern .= str_starts_with($part, '[') ? '[^/?#]+' : preg_quote($part, '~');
    }
    return preg_match('~^' . $pattern . '$~D', $query) === 1;
}

function find_feature_matches(array $features, string $query): array
{
    $q = strtolower(trim($query));
    $ui = find_ui_key($query);
    $exact = [];
    $partial = [];
    foreach ($features as $feature) {
        $terms = array_merge([$feature['id'], $feature['title']], $feature['aliases'], $feature['ui']);
        if (in_array($q, array_map('strtolower', $terms), true)
            || ($ui !== null && count(array_filter($feature['ui'], static function ($template) use ($ui): bool {
                $key = find_ui_key($template);
                return $key !== null && find_ui_matches($key, $ui);
            })) > 0)) {
            $exact[] = $feature;
            continue;
        }
        $haystack = strtolower(implode(' ', $terms));
        $words = preg_split('/[\s_-]+/', $q, -1, PREG_SPLIT_NO_EMPTY);
        if ($words !== [] && count(array_filter($words, static fn ($word) => str_contains($haystack, $word))) === count($words)) {
            $partial[] = $feature;
        }
    }
    return $exact !== [] ? $exact : $partial;
}

function find_validate(array $features, array $sources): array
{
    $trees = [];
    $missing = [];
    foreach ($features as $feature) {
        foreach (array_merge($feature['docs'], $feature['entrypoints']) as $target) {
            [$repo, $path] = find_target($target);
            if (!isset($trees[$repo])) {
                $trees[$repo] = array_fill_keys(find_files($sources[$repo]), true);
            }
            if (!isset($trees[$repo][$path])) {
                $missing[] = ['feature' => $feature['id'], 'target' => $target, 'kind' => 'target-not-found'];
            }
        }
    }
    return $missing;
}

/** Impact reads checkout files, so its inputs require a separate provenance check. */
function find_followups(array $features, array $sources): array
{
    $ready = true;
    foreach ($sources as $source) {
        $ready = $ready && $source['checkout_head_matches_ref'] && $source['worktree_clean']
            && !str_contains($source['path'], "'");
    }
    $root = $ready ? str_replace('\\', '/', $sources['umbrella']['path']) : '<matching umbrella tree>';
    $plugins = $ready ? str_replace('\\', '/', dirname($sources['bcc-core']['path'])) : '<matching plugin trees>';
    $frontend = $ready ? str_replace('\\', '/', $sources['bcc-frontend']['path']) : '<matching frontend tree>';
    $options = " --root '" . $root . "' --plugins-dir '" . $plugins . "' --frontend '" . $frontend . "'";
    foreach ($features as &$feature) {
        $feature['impact'] = array_map(static fn ($command) => $command . $options, $feature['impact']);
    }
    unset($feature);
    return [$features, ['checkout_inputs_ready' => $ready,
        'note' => $ready ? 'Impact commands read the separately checked clean source checkouts. Re-check before running.'
            : 'Impact reads checkout files, not Git blobs. Replace placeholders with matching clean worktrees or snapshots before running; finder provenance does not apply to impact results.']];
}

/** Reuse impact's declaration parsers; do not classify text mentions as definitions. */
function find_declarations(string $repo, string $path, string $source): array
{
    $out = [];
    if (str_ends_with($path, '.php')) {
        $file = it_php_file('', $repo, $path, $source);
        foreach ($file['classes'] as $class) {
            if ($class['fqcn'] === null) {
                continue;
            }
            $out[] = ['symbol' => $class['fqcn'], 'kind' => 'class', 'line' => $class['start']];
            foreach ($class['methods'] as $name => $method) {
                $out[] = ['symbol' => $class['fqcn'] . '::' . $name, 'kind' => 'method', 'line' => $method['start']];
            }
        }
        foreach ($file['functions'] as $name => $function) {
            $out[] = ['symbol' => ($file['ns'] === '' ? '' : $file['ns'] . '\\') . $name,
                'kind' => 'function', 'line' => $function['start']];
        }
        return $out;
    }
    $tokens = TsLexer::tokens($source);
    foreach (it_ts_decls($tokens) as $decl) {
        if (!in_array($decl['kind'], ['export', 'local'], true)) {
            continue;
        }
        $i = $decl['tok'];
        while (isset($tokens[$i]) && in_array($tokens[$i]['v'], ['export', 'default', 'async', 'declare', 'abstract'], true)) {
            $i++;
        }
        $kind = $tokens[$i]['v'] ?? '';
        if (!in_array($kind, ['function', 'class', 'interface', 'type', 'enum', 'const', 'let', 'var'], true)) {
            continue;
        }
        $i++;
        if (($tokens[$i]['v'] ?? '') === '*') {
            $i++;
        }
        if (($tokens[$i]['k'] ?? '') === 'id') {
            $out[] = ['symbol' => $tokens[$i]['v'], 'kind' => $kind, 'line' => $decl['line']];
        }
    }
    return $out;
}

function find_symbol_matches(array $sources, string $query): array
{
    $needle = (string) preg_replace('/^.*::/', '', $query);
    $needle = (string) preg_replace('/^.*\\\\/', '', $needle);
    if ($needle === '') {
        throw new InvalidArgumentException('symbol name is empty');
    }
    $results = [];
    $scanned = 0;
    $partial = false;
    foreach ($sources as $repo => $source) {
        // Git grep selects candidate blobs cheaply; definitions still come from parsers.
        $args = ['grep', '-I', '-l', '-z', '-i', '-F', '-e', $needle, $source['revision'], '--',
            '*.php', '*.ts', '*.tsx', ':(exclude)vendor/**', ':(exclude)node_modules/**',
            ':(exclude).claude/**', ':(exclude)tests/**', ':(exclude)scripts/tests/**'];
        $paths = array_filter(explode("\0", find_git($source['path'], $args, [0, 1])));
        foreach ($paths as $qualified) {
            $path = substr($qualified, strlen($source['revision']) + 1);
            if (!find_allowed($repo, $path, true)) {
                continue;
            }
            if ($scanned >= FIND_MAX_FILES) {
                $partial = true;
                continue;
            }
            $scanned++;
            $blob = find_git($source['path'], ['show', $source['revision'] . ':' . $path]);
            foreach (find_declarations($repo, $path, $blob) as $definition) {
                $name = strtolower($definition['symbol']);
                $q = strtolower(ltrim($query, '\\'));
                if (str_contains($name, $q)) {
                    $results[] = ['target' => $repo . ':' . $path] + $definition;
                }
            }
        }
    }
    return ['matches' => $results, 'candidate_files_parsed' => $scanned, 'partial' => $partial];
}

function find_main(array $argv): int
{
    if (in_array($argv[1] ?? '', ['--help', '-h'], true)) {
        echo find_usage() . "\n";
        return 0;
    }
    $opts = find_options($argv);
    $command = $opts['command'];
    if (!in_array($command, ['features', 'feature', 'file', 'symbol', 'check'], true)
        || (in_array($command, ['feature', 'file', 'symbol'], true) && $opts['query'] === '')) {
        throw new InvalidArgumentException(find_usage());
    }
    $catalog = find_catalog($opts['catalog']);
    $report = ['command' => $command, 'query' => $opts['query'], 'catalog' => ['version' => $catalog['version'],
        'sha256' => hash_file('sha256', $opts['catalog'])], 'sources' => [], 'matches' => [], 'unresolved' => []];
    $report['tool'] = ['revision' => trim(find_git(dirname(__DIR__, 2), ['rev-parse', '--verify', 'HEAD^{commit}'])),
        'script_sha256' => hash_file('sha256', __FILE__)];
    $code = 0;
    if ($command === 'features') {
        $report['validation'] = 'catalog-only; source paths not checked';
        $report['matches'] = array_map(static fn ($f) => ['id' => $f['id'], 'title' => $f['title']], $catalog['features']);
    } else {
        $sources = find_sources($opts, isset($opts['repo']) && in_array($command, ['file', 'symbol'], true)
            ? [$opts['repo']] : FIND_REPOS);
        $report['sources'] = find_provenance($sources, $catalog);
        if ($command === 'feature' || $command === 'check') {
            $features = $command === 'check' ? $catalog['features'] : find_feature_matches($catalog['features'], $opts['query']);
            $report['unresolved'] = find_validate($features, $sources);
            if ($command === 'feature') {
                [$features, $report['relationship_lookup']] = find_followups($features, $sources);
            }
            $report['matches'] = $command === 'check'
                ? array_map(static fn ($f) => ['id' => $f['id'], 'title' => $f['title']], $features) : $features;
            $report['validation'] = 'tracked file existence at selected revisions; anchors and behavior not checked';
            $code = $features === [] || $report['unresolved'] !== [] ? 1 : 0;
        } elseif ($command === 'file') {
            foreach ($sources as $name => $source) {
                foreach (find_files($source) as $path) {
                    if (find_allowed($name, $path) && str_contains(strtolower($name . ':' . $path), strtolower($opts['query']))) {
                        $report['matches'][] = ['target' => $name . ':' . $path];
                    }
                }
            }
            $code = $report['matches'] === [] ? 1 : 0;
        } else {
            $symbols = find_symbol_matches($sources, $opts['query']);
            $report['matches'] = $symbols['matches'];
            $report['coverage'] = ['candidate_files_parsed' => $symbols['candidate_files_parsed'],
                'max_candidate_files' => FIND_MAX_FILES, 'partial' => $symbols['partial'],
                'scope' => 'PHP declarations and TS top-level named declarations; no callers, runtime imports or re-exports'];
            $code = $symbols['partial'] ? 2 : ($report['matches'] === [] ? 1 : 0);
        }
    }
    $report['total_matches'] = count($report['matches']);
    $report['ambiguous'] = $command !== 'features' && $command !== 'check' && $report['total_matches'] > 1;
    $report['truncated'] = !in_array($command, ['features', 'check'], true) && $report['total_matches'] > $opts['limit'];
    if ($report['truncated']) {
        $report['matches'] = array_slice($report['matches'], 0, $opts['limit']);
    }
    if (isset($opts['json'])) {
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    } else {
        echo 'Code finder: ' . $command . ($opts['query'] === '' ? '' : ' ' . $opts['query']) . "\n";
        echo 'Finder revision ' . substr($report['tool']['revision'], 0, 8)
            . '; catalog sha256 ' . substr((string) $report['catalog']['sha256'], 0, 12) . "\n";
        foreach ($report['sources'] as $name => $source) {
            echo $name . ' ' . $source['ref'] . '@' . substr($source['revision'], 0, 8)
                . ($source['catalog_revision_changed'] ? ' (revision changed since catalog baseline)' : '')
                . ($source['checkout_head_matches_ref'] ? '' : ' (checkout head differs; Git objects used)') . "\n";
        }
        foreach ($report['matches'] as $match) {
            if (isset($match['id'])) {
                echo "\n" . $match['id'] . ' - ' . $match['title'] . "\n";
                foreach (['ui', 'entrypoints', 'docs', 'impact'] as $key) {
                    foreach ($match[$key] ?? [] as $item) {
                        echo '  ' . $key . ': ' . $item . "\n";
                    }
                }
            } else {
                echo $match['target'] . (isset($match['line']) ? ':' . $match['line'] . ' ' . $match['kind'] . ' ' . $match['symbol'] : '') . "\n";
            }
        }
        foreach ($report['unresolved'] as $issue) {
            echo 'UNRESOLVED ' . $issue['feature'] . ': ' . $issue['target'] . "\n";
        }
        if (isset($report['relationship_lookup'])) {
            echo $report['relationship_lookup']['note'] . "\n";
        }
        echo 'matches=' . $report['total_matches'] . ($report['truncated'] ? ' (output limited; narrow query or raise --limit)' : '')
            . ($report['ambiguous'] ? ' (multiple leads; no automatic choice)' : '') . "\n";
        echo ($report['validation'] ?? 'Locations only; verify relevant code and use the impact map for relationships.') . "\n";
        if (($report['coverage']['partial'] ?? false) === true) {
            echo "PARTIAL: candidate-file cap reached; narrow the query or select --repo.\n";
        }
    }
    return $code;
}

try {
    exit(find_main($argv));
} catch (Throwable $error) {
    fwrite(STDERR, 'bcc-find: ' . $error->getMessage() . "\n");
    exit(2);
}
