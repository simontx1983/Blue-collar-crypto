<?php
/**
 * The `tests` command of the impact map: candidate tests for a change,
 * grouped by repo, each with the reasons it matched (file:line evidence)
 * and the exact command to run it from that repo's root.
 *
 * Four sources:
 *   1. map relationships: PHP references (imports, static calls, `new`;
 *      instance calls by method name are "approximate"), route → handler →
 *      frontend client, hook fire → listeners, and TS importers up to
 *      IT_TS_HOPS hops;
 *   2. text mentions in test files (source scans): symbol names, file
 *      basenames, route paths and hook names;
 *   3. path-based mocks: `vi.mock("<path>")` of a reached module;
 *   4. copied contract fixtures: every `*.contract.json` whose `contract`
 *      names a reached route, and the tests that load each copy.
 *
 * It suggests; it never skips. CI still runs every suite in full. It reads
 * the trees each time and writes nothing.
 */

declare(strict_types=1);

const IT_TS_HOPS = 3;
const IT_TS_EXT = ['ts', 'tsx', 'js', 'jsx', 'mjs', 'json'];
const IT_MIN_TERM = 6;
/** Names too generic to search for as text. They are reported, not searched. */
const IT_GENERIC = ['index', 'types', 'client', 'utils', 'helpers', 'constants', 'config', 'plugin', 'layout',
    'loading', 'errors', 'route', 'routes', 'register', 'bootstrap', 'handle', 'render', 'execute', 'default',
    'readme', 'changelog', 'package', 'composer', 'endpoint', 'service', 'repository', 'controller',
    'bcc-core', 'bcc-search', 'bcc-trust', 'bcc-frontend'];

/*
|--------------------------------------------------------------------------
| FILES AND REPOS
|--------------------------------------------------------------------------
*/

/**
 * Files under $dir with one of $exts (lower case), skipping vendor/,
 * node_modules/ and dot-directories. Absolute, forward slashes, sorted.
 *
 * @param list<string> $exts
 * @return list<string>
 */
function it_walk(string $dir, array $exts): array
{
    $out = [];
    $iter = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        static function ($cur): bool {
            $name = (string) $cur->getFilename();
            return !$cur->isDir() || ($name[0] !== '.' && $name !== 'vendor' && $name !== 'node_modules');
        }
    ));
    foreach ($iter as $f) {
        if ($f->isFile() && in_array(strtolower((string) $f->getExtension()), $exts, true)) {
            $out[] = str_replace('\\', '/', (string) $f->getPathname());
        }
    }
    sort($out);
    return $out;
}

/**
 * name => ['abs' => dir, 'rel' => dir relative to the umbrella root]
 *
 * @param array<string, mixed> $in
 * @return array<string, array{abs: string, rel: string}>
 */
function it_repos(array $in): array
{
    $repos = [];
    foreach ($in['plugins'] as $name => $dir) {
        $repos[$name] = ['abs' => $dir, 'rel' => impact_rel($dir, $in['root'])];
    }
    $repos['bcc-frontend'] = ['abs' => $in['frontend'], 'rel' => impact_rel($in['frontend'], $in['root'])];
    return $repos;
}

/**
 * [repo, path within the repo] for a root-relative (or absolute) path.
 *
 * @param array<string, array{abs: string, rel: string}> $repos
 * @return array{0: string, 1: string}|null
 */
function it_split(string $path, array $repos): ?array
{
    $path = str_replace('\\', '/', $path);
    foreach ($repos as $name => $r) {
        foreach ([$r['rel'], $r['abs']] as $prefix) {
            if (strncasecmp($path, $prefix . '/', strlen($prefix) + 1) === 0) {
                return [$name, substr($path, strlen($prefix) + 1)];
            }
        }
    }
    return null;
}

function it_is_test(string $repo, string $rel): bool
{
    if ($repo === 'bcc-frontend') {
        return preg_match('/\.(test|spec)\.(ts|tsx)$/', $rel) === 1;
    }
    return strncmp($rel, 'tests/', 6) === 0;
}

/*
|--------------------------------------------------------------------------
| PHP INDEX: declarations and references, every plugin, tests included
|--------------------------------------------------------------------------
*/

/**
 * @param array<string, array{abs: string, rel: string}> $repos
 * @return list<array<string, mixed>>
 */
function it_php_index(array $repos): array
{
    $files = [];
    foreach ($repos as $repo => $r) {
        if ($repo === 'bcc-frontend') {
            continue;
        }
        foreach (it_walk($r['abs'], ['php']) as $abs) {
            $rel = substr($abs, strlen($r['abs']) + 1);
            $files[] = it_php_file($abs, $repo, $rel);
        }
    }
    return $files;
}

/**
 * Namespace, imports, classes (with method line ranges), functions, and
 * references: `use` imports, static access (`X::m()`, `X::class`), `new X`,
 * instance calls `->m()` and function calls, each with its line.
 *
 * @return array<string, mixed>
 */
function it_php_file(string $abs, string $repo, string $rel): array
{
    $src = (string) file_get_contents($abs);
    $tokens = token_get_all($src);
    $nameTypes = [T_STRING];
    foreach (['T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE'] as $c) {
        if (defined($c)) {
            $nameTypes[] = constant($c);
        }
    }
    $classTypes = [T_CLASS, T_INTERFACE, T_TRAIT];
    if (defined('T_ENUM')) {
        $classTypes[] = constant('T_ENUM');
    }
    $objOps = [T_OBJECT_OPERATOR];
    if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
        $objOps[] = constant('T_NULLSAFE_OBJECT_OPERATOR');
    }
    $sig = [];
    foreach ($tokens as $t) {
        if (!is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_INLINE_HTML], true)) {
            $sig[] = $t;
        }
    }
    $f = ['repo' => $repo, 'rel' => $rel, 'test' => it_is_test($repo, $rel), 'ns' => '', 'uses' => [],
        'classes' => [], 'functions' => [], 'refs' => [], 'icalls' => [], 'fcalls' => [], 'src' => null];
    if ($f['test']) {
        $f['src'] = $src; // kept for text mentions; source files are not searched as text
    }
    $line = 1;
    $depth = 0;
    $class = null;      // index into $f['classes'] of the open class body
    $classDepth = null;
    $fn = null;         // [name, depth] of the open named function/method body
    $pendingClass = false;
    $pendingFn = null;
    $n = count($sig);
    $resolve = static function (string $name) use (&$f, &$class): ?string {
        $lower = strtolower($name);
        if ($lower === 'self' || $lower === 'static') {
            return $class !== null ? $f['classes'][$class]['fqcn'] : null;
        }
        if ($lower === 'parent') {
            return null;
        }
        if ($name[0] === '\\') {
            return ltrim($name, '\\');
        }
        $first = strtok($name, '\\');
        if (isset($f['uses'][strtolower((string) $first)])) {
            $rest = substr($name, strlen((string) $first));
            return $f['uses'][strtolower((string) $first)] . $rest;
        }
        return $f['ns'] !== '' ? $f['ns'] . '\\' . $name : $name;
    };
    for ($i = 0; $i < $n; $i++) {
        $t = $sig[$i];
        if (is_array($t)) {
            $line = $t[2];
        }
        $prev = $sig[$i - 1] ?? null;
        $next = $sig[$i + 1] ?? null;
        $type = is_array($t) ? $t[0] : null;
        if ($t === '{' || $type === T_CURLY_OPEN || $type === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            if ($pendingClass !== false && $t === '{') {
                $f['classes'][] = ['name' => $pendingClass, 'fqcn' => $pendingClass === null ? null
                    : ($f['ns'] !== '' ? $f['ns'] . '\\' . $pendingClass : $pendingClass),
                    'start' => $line, 'end' => $line, 'methods' => []];
                $class = count($f['classes']) - 1;
                $classDepth = $depth;
                $pendingClass = false;
            } elseif ($pendingFn !== null && $t === '{') {
                $fn = [$pendingFn[0], $depth, $pendingFn[1]];
                $pendingFn = null;
            }
            continue;
        }
        if ($t === '}') {
            if ($fn !== null && $depth === $fn[1]) {
                if ($class !== null && $fn[2]) {
                    $f['classes'][$class]['methods'][$fn[0]]['end'] = $line;
                } else {
                    $f['functions'][$fn[0]]['end'] = $line;
                }
                $fn = null;
            }
            if ($class !== null && $depth === $classDepth) {
                $f['classes'][$class]['end'] = $line;
                $class = null;
                $classDepth = null;
            }
            $depth--;
            continue;
        }
        if ($t === ';' && $pendingFn !== null) {
            $pendingFn = null; // abstract or interface method: no body
            continue;
        }
        if ($type === T_NAMESPACE && is_array($next) && in_array($next[0], $nameTypes, true)) {
            $f['ns'] = ltrim($next[1], '\\');
            $i++;
            continue;
        }
        if ($type === T_USE) {
            if ($prev === ')') {
                continue; // a closure's `use (...)`
            }
            if ($class === null && $fn === null) {
                $i = it_php_use($sig, $i + 1, $f, $nameTypes);
            } elseif ($class !== null && $fn === null) {
                // trait use inside a class body
                for ($j = $i + 1; $j < $n && $sig[$j] !== ';' && $sig[$j] !== '{'; $j++) {
                    if (is_array($sig[$j]) && in_array($sig[$j][0], $nameTypes, true)) {
                        $fq = $resolve($sig[$j][1]);
                        if ($fq !== null) {
                            $f['refs'][] = ['fqcn' => $fq, 'kind' => 'trait', 'member' => null, 'line' => $sig[$j][2]];
                        }
                    }
                }
            }
            continue;
        }
        if ($type !== null && in_array($type, $classTypes, true)) {
            if (is_array($prev) && $prev[0] === T_DOUBLE_COLON) {
                continue; // X::class, handled with the static access
            }
            if (is_array($prev) && $prev[0] === T_NEW) {
                $pendingClass = null; // anonymous class
                continue;
            }
            if (is_array($next) && $next[0] === T_STRING) {
                $pendingClass = $next[1];
                $i++;
            }
            continue;
        }
        if ($type === T_FUNCTION) {
            $k = $i + 1;
            if (($sig[$k] ?? null) === '&') {
                $k++;
            }
            if (is_array($sig[$k] ?? null) && $sig[$k][0] === T_STRING && $fn === null) {
                $name = $sig[$k][1];
                $isMethod = $class !== null;
                if ($isMethod) {
                    $f['classes'][$class]['methods'][$name] = ['start' => $line, 'end' => $line];
                } else {
                    $f['functions'][$name] = ['start' => $line, 'end' => $line];
                }
                $pendingFn = [$name, $isMethod];
                $i = $k;
            }
            continue;
        }
        $isName = $type !== null && (in_array($type, $nameTypes, true) || $type === T_STATIC);
        if (!$isName) {
            continue;
        }
        $text = $t[1];
        if (is_array($next) && $next[0] === T_DOUBLE_COLON) {
            $fq = $resolve($text);
            $member = $sig[$i + 2] ?? null;
            $call = null;
            if (is_array($member) && $member[0] === T_STRING && ($sig[$i + 3] ?? null) === '(') {
                $call = $member[1];
            }
            if ($fq !== null) {
                $f['refs'][] = ['fqcn' => $fq, 'kind' => 'static', 'member' => $call, 'line' => $line];
            }
            continue;
        }
        if ($type === T_STATIC) {
            continue;
        }
        if (is_array($prev) && $prev[0] === T_NEW) {
            $fq = $resolve($text);
            if ($fq !== null) {
                $f['refs'][] = ['fqcn' => $fq, 'kind' => 'new', 'member' => null, 'line' => $line];
            }
            continue;
        }
        if ($next !== '(') {
            continue;
        }
        if (is_array($prev) && in_array($prev[0], $objOps, true)) {
            $f['icalls'][strtolower($text)][] = $line; // method => lines, kept compact
            continue;
        }
        if (is_array($prev) && in_array($prev[0], [T_FUNCTION, T_DOUBLE_COLON, T_NEW, T_CONST], true)) {
            continue;
        }
        $short = strtolower((string) substr((string) strrchr('\\' . $text, '\\'), 1));
        $f['fcalls'][$short][] = $line;
    }
    return $f;
}

/**
 * One top-level `use` statement starting at $i: records aliases and import
 * references. `use function` / `use const` are skipped. Returns the index of
 * the closing `;`.
 *
 * @param list<mixed> $sig
 * @param array<string, mixed> $f
 * @param list<int> $nameTypes
 */
function it_php_use(array $sig, int $i, array &$f, array $nameTypes): int
{
    $n = count($sig);
    if (is_array($sig[$i] ?? null) && in_array($sig[$i][0], [T_FUNCTION, T_CONST], true)) {
        while ($i < $n && $sig[$i] !== ';') {
            $i++;
        }
        return $i;
    }
    $prefix = '';
    $current = null;
    $line = 0;
    $add = static function (?string $name, ?string $alias, int $line) use (&$f, &$prefix): void {
        if ($name === null) {
            return;
        }
        $fq = ltrim($prefix . $name, '\\');
        $key = strtolower($alias ?? (string) substr((string) strrchr('\\' . $fq, '\\'), 1));
        $f['uses'][$key] = $fq;
        $f['refs'][] = ['fqcn' => $fq, 'kind' => 'import', 'member' => null, 'line' => $line];
    };
    $alias = null;
    for (; $i < $n && $sig[$i] !== ';'; $i++) {
        $t = $sig[$i];
        if (is_array($t) && in_array($t[0], $nameTypes, true)) {
            if (($sig[$i - 1][0] ?? null) === T_AS) {
                $alias = $t[1];
            } else {
                $current = $t[1];
                $line = $t[2];
            }
        } elseif ($t === '{') {
            $prefix = rtrim((string) $current, '\\') . '\\';
            $current = null;
        } elseif ($t === ',' || $t === '}') {
            $add($current, $alias, $line);
            $current = null;
            $alias = null;
        }
    }
    $add($current, $alias, $line);
    return $i;
}

/**
 * "Class::method" (or "Class", or a function name) enclosing $line in $f.
 *
 * @param array<string, mixed> $f
 * @return array{class: ?string, method: ?string, function: ?string}
 */
function it_php_context(array $f, int $line): array
{
    foreach ($f['classes'] as $c) {
        if ($line >= $c['start'] && $line <= $c['end']) {
            foreach ($c['methods'] as $m => $r) {
                if ($line >= $r['start'] && $line <= $r['end']) {
                    return ['class' => $c['fqcn'], 'method' => $m, 'function' => null];
                }
            }
            return ['class' => $c['fqcn'], 'method' => null, 'function' => null];
        }
    }
    foreach ($f['functions'] as $name => $r) {
        if ($line >= $r['start'] && $line <= $r['end']) {
            return ['class' => null, 'method' => null, 'function' => $name];
        }
    }
    return ['class' => null, 'method' => null, 'function' => null];
}

function it_short(string $fqcn): string
{
    return (string) substr((string) strrchr('\\' . $fqcn, '\\'), 1);
}

/*
|--------------------------------------------------------------------------
| TS INDEX: imports, re-exports, exports and vi.mock, from the lexer
|--------------------------------------------------------------------------
*/

/**
 * @return array{modules: array<string, array<string, mixed>>}
 */
function it_ts_index(string $frontendAbs, string $frontendRel): array
{
    $modules = [];
    $src = $frontendAbs . '/src';
    if (!is_dir($src)) {
        return ['modules' => []];
    }
    foreach (it_walk($src, IT_TS_EXT) as $abs) {
        $rel = substr($abs, strlen($frontendAbs) + 1);
        $modules[$rel] = ['rel' => $rel, 'abs' => $abs, 'imports' => [], 'mocks' => [], 'exports' => [], 'dynamic' => []];
    }
    foreach ($modules as $rel => &$m) {
        if (substr($rel, -5) === '.json') {
            continue;
        }
        $code = (string) file_get_contents($m['abs']);
        $m['src'] = $code;
        it_ts_scan($m, TsLexer::tokens($code), $modules);
    }
    unset($m);
    return ['modules' => $modules];
}

/**
 * @param array<string, mixed> $m
 * @param list<array<string, mixed>> $toks
 * @param array<string, array<string, mixed>> $modules
 */
function it_ts_scan(array &$m, array $toks, array $modules): void
{
    $n = count($toks);
    for ($i = 0; $i < $n; $i++) {
        $t = $toks[$i];
        if ($t['k'] !== 'id') {
            continue;
        }
        $prevDot = ts_is($toks[$i - 1] ?? null, 'p', '.');
        // import(...) / require(...) / vi.mock(...)
        $isCall = ts_is($toks[$i + 1] ?? null, 'p', '(');
        if ($isCall && !$prevDot && ($t['v'] === 'import' || $t['v'] === 'require')
            || $isCall && $prevDot && in_array($t['v'], ['mock', 'doMock'], true) && ts_is($toks[$i - 2] ?? null, 'id', 'vi')) {
            $arg = $toks[$i + 2] ?? null;
            $kind = in_array($t['v'], ['mock', 'doMock'], true) ? 'mock' : 'import';
            if ($arg !== null && $arg['k'] === 'str') {
                $target = it_ts_resolve($m['rel'], (string) $arg['v'], $modules);
                $entry = ['spec' => $arg['v'], 'target' => $target, 'names' => null, 'line' => $t['l']];
                $m[$kind === 'mock' ? 'mocks' : 'imports'][] = $entry;
            } elseif ($arg !== null) {
                $m['dynamic'][] = ['call' => ($kind === 'mock' ? 'vi.mock' : $t['v']), 'line' => $t['l']];
            }
            continue;
        }
        if ($prevDot) {
            continue;
        }
        if ($t['v'] !== 'import' && $t['v'] !== 'export') {
            continue;
        }
        $k = $i + 1;
        if (ts_is($toks[$k] ?? null, 'id', 'type')) {
            $k++;
        }
        $first = $toks[$k] ?? null;
        if ($t['v'] === 'export' && !ts_is($first, 'p', '{') && !ts_is($first, 'p', '*')) {
            it_ts_export($m, $toks, $i); // a declaration, not a re-export
            continue;
        }
        // `import X`, `import X, { a }`, `import * as ns`, `import { a as b }`,
        // `import "x"`, `export { a as b } from`, `export * from`.
        $whole = $first !== null && ($first['k'] === 'str' || ts_is($first, 'p', '*')
            || ($t['v'] === 'import' && $first['k'] === 'id'));
        $imported = [];
        $exported = [];
        $j = $k;
        if (ts_is($toks[$j] ?? null, 'id') && $t['v'] === 'import') {
            $j++; // a default import name
            if (ts_is($toks[$j] ?? null, 'p', ',')) {
                $j++;
            }
        }
        if (ts_is($toks[$j] ?? null, 'p', '{')) {
            $close = ts_match($toks, $j);
            foreach (ts_split(array_slice($toks, $j + 1, $close - $j - 1), ',') as $item) {
                $ids = array_values(array_filter($item, static fn ($x) => $x['k'] === 'id' && $x['v'] !== 'type'));
                if ($ids === []) {
                    continue;
                }
                $imported[] = $ids[0]['v'];
                $exported[] = (count($ids) >= 3 && $ids[1]['v'] === 'as') ? $ids[2]['v'] : $ids[0]['v'];
            }
            $j = $close + 1;
        }
        while ($j < $n && $j < $k + 400 && $toks[$j]['k'] !== 'str' && !ts_is($toks[$j], 'p', ';')) {
            $j++;
        }
        if (!isset($toks[$j]) || $toks[$j]['k'] !== 'str') {
            continue;
        }
        $spec = (string) $toks[$j]['v'];
        $m['imports'][] = ['spec' => $spec, 'target' => it_ts_resolve($m['rel'], $spec, $modules),
            'names' => $whole ? null : array_values(array_unique($imported)), 'line' => $t['l']];
        if ($t['v'] === 'export') {
            foreach ($exported as $name) {
                $m['exports'][$name] = $t['l'];
            }
        }
        $i = $j;
    }
}

/**
 * Names a non-re-export `export` statement at $i declares.
 *
 * @param array<string, mixed> $m
 * @param list<array<string, mixed>> $toks
 */
function it_ts_export(array &$m, array $toks, int $i): void
{
    $j = $i + 1;
    while (isset($toks[$j]) && $toks[$j]['k'] === 'id' && in_array($toks[$j]['v'], ['default', 'async', 'declare', 'abstract'], true)) {
        $j++;
    }
    if (ts_is($toks[$j] ?? null, 'p', '{')) {
        for ($k = $j + 1; isset($toks[$k]) && !ts_is($toks[$k], 'p', '}'); $k++) {
            if ($toks[$k]['k'] === 'id' && $toks[$k]['v'] !== 'as' && $toks[$k]['v'] !== 'type'
                && (ts_is($toks[$k + 1] ?? null, 'p', ',') || ts_is($toks[$k + 1] ?? null, 'p', '}'))) {
                $m['exports'][$toks[$k]['v']] = $toks[$k]['l'];
            }
        }
        return;
    }
    if (isset($toks[$j]) && $toks[$j]['k'] === 'id' && in_array($toks[$j]['v'], ['function', 'const', 'let', 'var', 'class', 'interface', 'type', 'enum'], true)) {
        $k = $j + 1;
        if (ts_is($toks[$k] ?? null, 'p', '*')) {
            $k++;
        }
        if (isset($toks[$k]) && $toks[$k]['k'] === 'id') {
            $m['exports'][$toks[$k]['v']] = $toks[$k]['l'];
        }
    }
}

/**
 * Module path (frontend-relative) a specifier resolves to, or null for a
 * package or an unknown file.
 *
 * @param array<string, array<string, mixed>> $modules
 */
function it_ts_resolve(string $fromRel, string $spec, array $modules): ?string
{
    if (strncmp($spec, '@/', 2) === 0) {
        $base = 'src/' . substr($spec, 2);
    } elseif (strncmp($spec, './', 2) === 0 || strncmp($spec, '../', 3) === 0) {
        $base = dirname($fromRel) . '/' . $spec;
    } else {
        return null;
    }
    $parts = [];
    foreach (explode('/', str_replace('\\', '/', $base)) as $p) {
        if ($p === '..') {
            array_pop($parts);
        } elseif ($p !== '.' && $p !== '') {
            $parts[] = $p;
        }
    }
    $base = implode('/', $parts);
    foreach (['', '.ts', '.tsx', '.js', '.jsx', '.mjs', '/index.ts', '/index.tsx', '/index.js'] as $suffix) {
        if (isset($modules[$base . $suffix])) {
            return $base . $suffix;
        }
    }
    return null;
}

/*
|--------------------------------------------------------------------------
| REACH: what a change touches
|--------------------------------------------------------------------------
| Reached items carry a `why` with file:line evidence. Expansion:
|   targets → declared PHP classes/methods/functions, routes, hooks, TS
|   modules; PHP references to them in source files (one level) → routes
|   whose handler holds the reference, hooks fired inside it; routes →
|   handler and frontend clients; hooks → the other side's sites; TS
|   modules → importers, up to IT_TS_HOPS hops.
*/

/**
 * @param array<string, mixed> $ctx
 */
function it_reach_add(array &$ctx, string $kind, string $key, string $why, array $extra = []): bool
{
    if (isset($ctx['reach'][$kind][$key])) {
        return false;
    }
    $ctx['reach'][$kind][$key] = ['why' => $why] + $extra;
    return true;
}

/**
 * @param array<string, mixed> $model
 * @param list<string> $targets
 * @return array<string, mixed>
 */
function it_build(array $model, array $targets): array
{
    // The index holds every plugin's declarations and references: raise a
    // low limit (PHP's default is 128M) for this command only.
    $limit = (string) ini_get('memory_limit');
    if ($limit !== '-1' && (int) $limit > 0 && (int) $limit < 512 && preg_match('/^\d+M$/i', $limit) === 1) {
        ini_set('memory_limit', '512M');
    }
    $in = $model['inputs'];
    $repos = it_repos($in);
    $ctx = [
        'model' => $model, 'repos' => $repos,
        'php' => it_php_index($repos),
        'ts' => it_ts_index($in['frontend'], $repos['bcc-frontend']['rel'])['modules'],
        'reach' => ['classes' => [], 'methods' => [], 'functions' => [], 'routes' => [], 'hooks' => [],
            'ts' => [], 'files' => []],
        'targets' => [], 'unresolved' => [], 'candidates' => [], 'changed_tests' => [],
    ];
    foreach ($targets as $target) {
        $ok = it_target($ctx, trim($target));
        $ctx['targets'][] = ['target' => $target, 'resolved' => $ok];
        if (!$ok) {
            $ctx['unresolved'][] = ['kind' => 'target-not-found', 'subject' => $target,
                'detail' => 'not a known file, PHP class/method/function, TS export, route or hook'];
        }
    }
    it_expand_php($ctx);
    it_expand_routes($ctx);
    it_expand_hooks($ctx);
    it_expand_ts($ctx);
    it_candidates_php($ctx);
    it_candidates_ts($ctx);
    it_candidates_mentions($ctx);
    it_candidates_fixtures($ctx);
    it_support_files($ctx);
    return $ctx;
}

/**
 * A PHP file under tests/ that is not a `*Test.php` (a stub, a fake, a
 * helper) is not a test: its matches go to the tests that load it by name.
 *
 * @param array<string, mixed> $ctx
 */
function it_support_files(array &$ctx): void
{
    foreach ($ctx['candidates'] as $key => $c) {
        if ($c['repo'] === 'bcc-frontend' || substr($c['rel'], -8) === 'Test.php') {
            continue;
        }
        unset($ctx['candidates'][$key]);
        $stem = basename($c['rel'], '.php');
        $loaders = [];
        foreach ($ctx['php'] as $f) {
            if ($f['test'] && $f['repo'] === $c['repo'] && substr($f['rel'], -8) === 'Test.php'
                && strpos((string) $f['src'], $stem) !== false) {
                $loaders[] = [$f['rel'], it_first_line((string) $f['src'], $stem)];
            }
        }
        $first = $c['reasons'][0];
        foreach ($loaders as [$rel, $line]) {
            it_candidate($ctx, $c['repo'], $rel, $first['source'],
                "loads support file {$c['rel']}, which matched: {$first['text']}", "{$c['repo']}:{$rel}:{$line}");
        }
        if ($loaders === []) {
            $ctx['unresolved'][] = ['kind' => 'support-file-unloaded', 'subject' => "{$c['repo']}:{$c['rel']}",
                'detail' => "a test support file matched ({$first['text']}), but no test names it"];
        }
    }
}

/**
 * @param array<string, mixed> $ctx
 */
function it_target(array &$ctx, string $target): bool
{
    if ($target === '') {
        return false;
    }
    // repo:path
    if (preg_match('/^(bcc-core|bcc-search|bcc-trust|bcc-frontend):(.+)$/', $target, $m) === 1) {
        return it_target_file($ctx, $m[1], ltrim(str_replace('\\', '/', $m[2]), '/'));
    }
    // METHOD /path
    if (preg_match('/^(GET|POST|PUT|PATCH|DELETE)\s+\S+$/i', $target) === 1) {
        [$method, $path] = impact_parse_route_query($target, $ctx['model']['endpoints']);
        $found = false;
        foreach ($ctx['model']['endpoints'] as $key => $ep) {
            if ($ep['path'] === $path && ($ep['method'] === $method || $ep['method'] === '*')) {
                $found = it_reach_add($ctx, 'routes', (string) $key, 'target') || $found;
            }
        }
        return $found;
    }
    $found = false;
    // Class::method
    if (strpos($target, '::') !== false) {
        [$cls, $meth] = explode('::', $target, 2);
        foreach (it_classes_named($ctx, $cls) as [$fqcn, $f, $c]) {
            if (isset($c['methods'][$meth])) {
                $found = true;
                it_reach_add($ctx, 'methods', "{$fqcn}::{$meth}", 'target');
                // The method name is searched as text, not its file's name.
                it_reach_add($ctx, 'files', "{$f['repo']}:{$f['rel']}", "declares {$target}", ['mention' => false]);
                it_reach_file_routes_hooks($ctx, $f, $meth);
            }
        }
        return $found;
    }
    foreach (it_classes_named($ctx, $target) as [$fqcn, $f, $c]) {
        $found = true;
        it_reach_add($ctx, 'classes', $fqcn, 'target');
        it_reach_add($ctx, 'files', "{$f['repo']}:{$f['rel']}", "declares {$target}");
    }
    foreach ($ctx['php'] as $f) {
        if (!$f['test'] && isset($f['functions'][$target])) {
            $found = true;
            it_reach_add($ctx, 'functions', strtolower($target), "target ({$f['repo']}:{$f['rel']})");
        }
    }
    foreach ($ctx['ts'] as $rel => $mod) {
        if (isset($mod['exports'][$target]) && !it_is_test('bcc-frontend', $rel)) {
            $found = true;
            it_ts_seed($ctx, $rel, [$target], "target: export {$target}");
        }
    }
    if (isset($ctx['model']['hooks'][$target])) {
        $found = true;
        it_reach_add($ctx, 'hooks', $target, 'target');
    }
    return $found;
}

/**
 * @param array<string, mixed> $ctx
 * @return list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
 */
function it_classes_named(array $ctx, string $name): array
{
    $name = ltrim($name, '\\');
    $out = [];
    foreach ($ctx['php'] as $f) {
        if ($f['test']) {
            continue;
        }
        foreach ($f['classes'] as $c) {
            if ($c['fqcn'] !== null && (strcasecmp($c['fqcn'], $name) === 0 || strcasecmp((string) $c['name'], $name) === 0)) {
                $out[] = [$c['fqcn'], $f, $c];
            }
        }
    }
    return $out;
}

/**
 * @param array<string, mixed> $ctx
 */
function it_target_file(array &$ctx, string $repo, string $rel): bool
{
    $abs = $ctx['repos'][$repo]['abs'] . '/' . $rel;
    if (!is_file($abs)) {
        return false;
    }
    it_reach_add($ctx, 'files', "{$repo}:{$rel}", 'target');
    if (it_is_test($repo, $rel)) {
        $ctx['changed_tests'][] = "{$repo}:{$rel}";
        it_candidate($ctx, $repo, $rel, 'map', 'is a changed test file itself', "{$repo}:{$rel}");
        return true;
    }
    if ($repo !== 'bcc-frontend' && substr($rel, -4) === '.php') {
        foreach ($ctx['php'] as $f) {
            if ($f['repo'] === $repo && $f['rel'] === $rel) {
                foreach ($f['classes'] as $c) {
                    if ($c['fqcn'] !== null) {
                        it_reach_add($ctx, 'classes', $c['fqcn'], "declared in {$repo}:{$rel}:{$c['start']}");
                    }
                }
                foreach ($f['functions'] as $name => $r) {
                    it_reach_add($ctx, 'functions', strtolower($name), "declared in {$repo}:{$rel}:{$r['start']}");
                }
                it_reach_file_routes_hooks($ctx, $f, null);
            }
        }
        return true;
    }
    if ($repo === 'bcc-frontend' && isset($ctx['ts'][$rel])) {
        it_ts_seed($ctx, $rel, null, 'target');
        // A client module reaches the routes it calls: for copied contract
        // fixtures and route-path mentions, not for the backend handlers.
        foreach ($ctx['model']['functions'] as $fn) {
            if ($fn['file'] !== $ctx['repos']['bcc-frontend']['rel'] . '/' . $rel) {
                continue;
            }
            foreach ($fn['calls'] as $call) {
                foreach ($call['resolutions'] as $res) {
                    foreach ($res['routes'] as $key) {
                        it_reach_add($ctx, 'routes', (string) $key, "called by {$fn['name']} ({$repo}:{$rel}:{$fn['line']})", ['from_client' => true]);
                    }
                }
            }
        }
        return true;
    }
    return true; // another file type: still searched for by name in tests
}

/**
 * Routes registered and hooks fired or listened to in $f (only those inside
 * $method, when given).
 *
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $f
 */
function it_reach_file_routes_hooks(array &$ctx, array $f, ?string $method): void
{
    $fileRel = $ctx['repos'][$f['repo']]['rel'] . '/' . $f['rel'];
    foreach ($ctx['model']['endpoints'] as $key => $ep) {
        foreach ($ep['registrations'] as $reg) {
            if ($reg['file'] !== $fileRel) {
                continue;
            }
            if ($method !== null && it_callback_method((string) $reg['callback']) !== $method) {
                continue;
            }
            it_reach_add($ctx, 'routes', (string) $key, "registered at {$f['repo']}:{$f['rel']}:{$reg['line']}");
        }
    }
    foreach ($ctx['model']['hooks'] as $name => $h) {
        foreach (array_merge($h['fires'], $h['listens']) as $s) {
            if ($s['file'] !== $fileRel) {
                continue;
            }
            if ($method !== null) {
                $c = it_php_context($f, (int) $s['line']);
                if ($c['method'] !== $method) {
                    continue;
                }
            }
            it_reach_add($ctx, 'hooks', (string) $name, "{$s['call']} at {$f['repo']}:{$f['rel']}:{$s['line']}");
        }
    }
    foreach ($ctx['model']['hook_dynamic'] as $d) {
        if ($d['file'] === $fileRel && ($method === null || it_php_context($f, (int) $d['line'])['method'] === $method)) {
            $ctx['unresolved'][] = ['kind' => 'hook-dynamic', 'subject' => "{$d['call']}({$d['name_expr']})",
                'detail' => "{$f['repo']}:{$f['rel']}:{$d['line']}: its listeners or fire sites cannot be joined"];
        }
    }
}

/** 'trending' from `[$instance, 'trending']`, `[self::class, 'trending']`, `'fn'`. */
function it_callback_method(string $callback): ?string
{
    if (preg_match("/,\s*'([A-Za-z_][A-Za-z0-9_]*)'\s*\]$/", $callback, $m) === 1) {
        return $m[1];
    }
    if (preg_match("/^'([A-Za-z_][A-Za-z0-9_]*)'$/", $callback, $m) === 1) {
        return $m[1];
    }
    return null;
}

/**
 * One level of PHP references from source files to reached classes,
 * methods and functions. A reference inside a route handler or a method
 * that fires a hook reaches that route or hook.
 *
 * @param array<string, mixed> $ctx
 */
function it_expand_php(array &$ctx): void
{
    $classes = $ctx['reach']['classes'];
    $methods = $ctx['reach']['methods'];
    $functions = $ctx['reach']['functions'];
    foreach ($ctx['php'] as $f) {
        if ($f['test']) {
            continue;
        }
        $hits = it_php_hits($f, $classes, $methods, $functions);
        foreach ($hits as $hit) {
            $where = "{$f['repo']}:{$f['rel']}:{$hit['line']}";
            if (isset($ctx['reach']['files']["{$f['repo']}:{$f['rel']}"]) && $ctx['reach']['files']["{$f['repo']}:{$f['rel']}"]['why'] === 'target') {
                continue; // a target's own internal references
            }
            if ($hit['approximate']) {
                $ctx['unresolved'][] = ['kind' => 'php-instance-call', 'subject' => $hit['what'],
                    'detail' => "{$where}: matched by method name in a file that references the class (approximate)"];
            }
            // A referencing file's name is searched as text only when the
            // reference reaches a route or a hook (it is a handler); other
            // users of the change count through direct references only.
            it_reach_add($ctx, 'files', "{$f['repo']}:{$f['rel']}", "{$hit['what']} at {$where}", ['mention' => false]);
            $c = it_php_context($f, $hit['line']);
            if ($c['method'] !== null) {
                $before = count($ctx['reach']['routes']) + count($ctx['reach']['hooks']);
                it_reach_file_routes_hooks($ctx, $f, $c['method']);
                if (count($ctx['reach']['routes']) + count($ctx['reach']['hooks']) > $before) {
                    $ctx['reach']['files']["{$f['repo']}:{$f['rel']}"]['mention'] = true;
                    if ($c['class'] !== null) {
                        it_reach_add($ctx, 'methods', "{$c['class']}::{$c['method']}", "{$hit['what']} at {$where}", ['leaf' => true]);
                    }
                }
            }
        }
    }
}

/**
 * References in $f to the reached sets: class-level (import, `new`,
 * static access), method-level (static calls; instance calls by name in a
 * file that references the class, approximate) and function calls.
 *
 * @param array<string, mixed> $f
 * @param array<string, mixed> $classes
 * @param array<string, mixed> $methods
 * @param array<string, mixed> $functions
 * @return list<array{what: string, line: int, approximate: bool, kind: string}>
 */
function it_php_hits(array $f, array $classes, array $methods, array $functions): array
{
    $hits = [];
    $lc = static fn (string $s): string => strtolower($s);
    $classKeys = array_change_key_case(array_fill_keys(array_keys($classes), true));
    $methodsByClass = [];
    $className = [];
    foreach (array_keys($methods) as $mk) {
        [$cls, $meth] = explode('::', (string) $mk, 2);
        $methodsByClass[$lc($cls)][$lc($meth)] = $meth;
        $className[$lc($cls)] = $cls;
    }
    $referenced = [];
    foreach ($f['refs'] as $r) {
        $fq = $lc($r['fqcn']);
        $referenced[$fq] = true;
        if (isset($classKeys[$fq])) {
            $hits[] = ['what' => it_short($r['fqcn']) . ($r['member'] !== null ? "::{$r['member']}()" : '')
                . " ({$r['kind']})", 'line' => $r['line'], 'approximate' => false, 'kind' => $r['kind']];
        } elseif ($r['member'] !== null && isset($methodsByClass[$fq][$lc($r['member'])])) {
            $hits[] = ['what' => it_short($r['fqcn']) . "::{$r['member']}() (static call)", 'line' => $r['line'],
                'approximate' => false, 'kind' => 'static'];
        }
    }
    foreach ($methodsByClass as $cls => $ms) {
        if (!isset($referenced[$cls])) {
            continue;
        }
        foreach ($ms as $lower => $meth) {
            foreach ($f['icalls'][$lower] ?? [] as $line) {
                $hits[] = ['what' => "->{$meth}() (instance call; the file references " . it_short($className[$cls]) . ')',
                    'line' => $line, 'approximate' => true, 'kind' => 'instance'];
            }
        }
    }
    foreach ($functions as $name => $_) {
        foreach ($f['fcalls'][$name] ?? [] as $line) {
            $hits[] = ['what' => "{$name}() (function call)", 'line' => $line, 'approximate' => false, 'kind' => 'function'];
        }
    }
    return $hits;
}

/**
 * Routes → handler methods and frontend clients (whose modules seed the TS walk).
 *
 * @param array<string, mixed> $ctx
 */
function it_expand_routes(array &$ctx): void
{
    foreach ($ctx['reach']['routes'] as $key => $node) {
        $ep = $ctx['model']['endpoints'][$key] ?? null;
        if ($ep === null || ($node['from_client'] ?? false)) {
            continue;
        }
        foreach ($ep['registrations'] as $reg) {
            $meth = it_callback_method((string) $reg['callback']);
            $cls = it_class_fqcn_in($ctx, (string) $reg['file'], (string) $reg['class']);
            if ($meth !== null && $cls !== null) {
                it_reach_add($ctx, 'methods', "{$cls}::{$meth}", "handler of {$key} ({$reg['file']}:{$reg['line']})", ['leaf' => true]);
            }
            $split = it_split((string) $reg['file'], $ctx['repos']);
            if ($split !== null) {
                it_reach_add($ctx, 'files', "{$split[0]}:{$split[1]}", "registers {$key}");
            }
        }
        foreach (array_merge($ep['clients'], $ep['possible_clients']) as $c) {
            $split = it_split((string) $c['file'], $ctx['repos']);
            if ($split === null) {
                continue;
            }
            $tag = ($c['status'] ?? 'mapped') === 'mapped' ? '' : " [{$c['status']}]";
            it_ts_seed($ctx, $split[1], [$c['function']], "{$c['function']} calls {$key}{$tag} ({$split[1]}:{$c['line']})");
        }
        if ($ep['clients'] === [] && $ep['possible_clients'] === []) {
            $ctx['unresolved'][] = ['kind' => 'route-no-client', 'subject' => (string) $key,
                'detail' => 'no caller in bcc-frontend/' . IMPACT_CLIENT_SCOPE . ' (callers elsewhere are not seen)'];
        }
    }
}

/**
 * @param array<string, mixed> $ctx
 */
function it_class_fqcn_in(array $ctx, string $rootRelFile, string $short): ?string
{
    $split = it_split($rootRelFile, $ctx['repos']);
    foreach ($ctx['php'] as $f) {
        if ($split !== null && $f['repo'] === $split[0] && $f['rel'] === $split[1]) {
            foreach ($f['classes'] as $c) {
                if ($c['name'] === $short) {
                    return $c['fqcn'];
                }
            }
        }
    }
    return null;
}

/**
 * Hooks → the sites on the other side: a fired hook reaches its listeners'
 * callbacks, a listened hook reaches its fire sites' enclosing methods.
 *
 * @param array<string, mixed> $ctx
 */
function it_expand_hooks(array &$ctx): void
{
    foreach (array_keys($ctx['reach']['hooks']) as $name) {
        $h = $ctx['model']['hooks'][$name] ?? null;
        if ($h === null) {
            continue;
        }
        foreach (array_merge($h['fires'], $h['listens']) as $s) {
            $split = it_split((string) $s['file'], $ctx['repos']);
            if ($split === null) {
                continue;
            }
            it_reach_add($ctx, 'files', "{$split[0]}:{$split[1]}", "{$s['call']}('{$name}') at {$split[0]}:{$split[1]}:{$s['line']}");
            foreach ($ctx['php'] as $f) {
                if ($f['repo'] !== $split[0] || $f['rel'] !== $split[1]) {
                    continue;
                }
                $c = it_php_context($f, (int) $s['line']);
                $meth = $s['role'] === 'listen' ? it_callback_method((string) ($s['callback'] ?? '')) : $c['method'];
                if ($meth !== null && $c['class'] !== null) {
                    it_reach_add($ctx, 'methods', "{$c['class']}::{$meth}",
                        "{$s['call']}('{$name}') at {$split[0]}:{$split[1]}:{$s['line']}", ['leaf' => true]);
                }
            }
        }
    }
}

/**
 * @param array<string, mixed> $ctx
 * @param list<string>|null $symbols
 */
function it_ts_seed(array &$ctx, string $rel, ?array $symbols, string $why): void
{
    if (!isset($ctx['ts'][$rel])) {
        return;
    }
    $cur = $ctx['reach']['ts'][$rel] ?? null;
    if ($cur === null) {
        $ctx['reach']['ts'][$rel] = ['why' => $why, 'hop' => 0, 'symbols' => $symbols, 'via' => null];
    } elseif ($cur['symbols'] !== null) {
        $ctx['reach']['ts'][$rel]['symbols'] = $symbols === null ? null : array_values(array_unique(array_merge($cur['symbols'], $symbols)));
    }
}

/**
 * Importers of reached modules, breadth first, up to IT_TS_HOPS hops. At
 * hop 1 from a symbol-seeded module, a named import must name one of the
 * symbols. Test files are leaves: they become candidates.
 *
 * @param array<string, mixed> $ctx
 */
function it_expand_ts(array &$ctx): void
{
    $importers = [];
    foreach ($ctx['ts'] as $rel => $m) {
        foreach ($m['imports'] as $imp) {
            if ($imp['target'] !== null) {
                $importers[$imp['target']][] = ['from' => $rel, 'names' => $imp['names'], 'line' => $imp['line']];
            }
        }
    }
    $ctx['ts_importers'] = $importers;
    $frontier = array_keys($ctx['reach']['ts']);
    for ($hop = 1; $hop <= IT_TS_HOPS && $frontier !== []; $hop++) {
        $next = [];
        foreach ($frontier as $rel) {
            $node = $ctx['reach']['ts'][$rel];
            foreach ($importers[$rel] ?? [] as $edge) {
                if ($node['hop'] === 0 && $node['symbols'] !== null && $edge['names'] !== null
                    && array_intersect($edge['names'], $node['symbols']) === []) {
                    continue;
                }
                if (it_is_test('bcc-frontend', $edge['from'])) {
                    it_candidate($ctx, 'bcc-frontend', $edge['from'], 'map',
                        "imports {$rel}" . ($node['hop'] > 0 ? " (hop {$hop}: {$node['why']})" : " (hop {$hop}; {$node['why']})"),
                        "bcc-frontend:{$edge['from']}:{$edge['line']}");
                    continue;
                }
                if (!isset($ctx['reach']['ts'][$edge['from']])) {
                    $ctx['reach']['ts'][$edge['from']] = ['why' => "imports {$rel} at {$edge['from']}:{$edge['line']}",
                        'hop' => $hop, 'symbols' => null, 'via' => $rel];
                    $next[] = $edge['from'];
                }
            }
        }
        $frontier = $next;
    }
    foreach ($frontier as $rel) {
        $further = array_filter($importers[$rel] ?? [], static fn ($e) => !it_is_test('bcc-frontend', $e['from']));
        if ($further !== []) {
            $ctx['unresolved'][] = ['kind' => 'ts-hop-cap', 'subject' => "bcc-frontend:{$rel}",
                'detail' => count($further) . ' importer(s) beyond hop ' . IT_TS_HOPS . ' not followed'];
        }
    }
    foreach ($ctx['reach']['ts'] as $rel => $_) {
        foreach ($ctx['ts'][$rel]['dynamic'] ?? [] as $d) {
            $ctx['unresolved'][] = ['kind' => 'ts-dynamic', 'subject' => "{$d['call']}(<non-literal>)",
                'detail' => "bcc-frontend:{$rel}:{$d['line']}: the module it loads is unknown"];
        }
    }
}

/*
|--------------------------------------------------------------------------
| CANDIDATES
|--------------------------------------------------------------------------
*/

/**
 * @param array<string, mixed> $ctx
 */
function it_candidate(array &$ctx, string $repo, string $rel, string $source, string $text, string $at): void
{
    $key = "{$repo}:{$rel}";
    $ctx['candidates'][$key] ??= ['repo' => $repo, 'rel' => $rel, 'reasons' => []];
    foreach ($ctx['candidates'][$key]['reasons'] as $r) {
        if ($r['text'] === $text && $r['at'] === $at) {
            return;
        }
    }
    $ctx['candidates'][$key]['reasons'][] = ['source' => $source, 'text' => $text, 'at' => $at];
}

/**
 * Source 1, PHP: test files referencing reached classes, methods or functions.
 *
 * @param array<string, mixed> $ctx
 */
function it_candidates_php(array &$ctx): void
{
    $r = $ctx['reach'];
    foreach ($ctx['php'] as $f) {
        if (!$f['test']) {
            continue;
        }
        foreach (it_php_hits($f, $r['classes'], $r['methods'], $r['functions']) as $hit) {
            it_candidate($ctx, $f['repo'], $f['rel'], $hit['approximate'] ? 'map-approximate' : 'map',
                "references {$hit['what']}", "{$f['repo']}:{$f['rel']}:{$hit['line']}");
        }
    }
}

/**
 * Source 3: frontend tests that vi.mock a reached module.
 *
 * @param array<string, mixed> $ctx
 */
function it_candidates_ts(array &$ctx): void
{
    foreach ($ctx['ts'] as $rel => $m) {
        if (!it_is_test('bcc-frontend', $rel)) {
            continue;
        }
        foreach ($m['mocks'] as $mock) {
            if ($mock['target'] !== null && isset($ctx['reach']['ts'][$mock['target']])) {
                $node = $ctx['reach']['ts'][$mock['target']];
                it_candidate($ctx, 'bcc-frontend', $rel, 'mock',
                    "vi.mock(\"{$mock['spec']}\") of a reached module (hop {$node['hop']}: {$node['why']})",
                    "bcc-frontend:{$rel}:{$mock['line']}");
            }
        }
        foreach ($m['dynamic'] as $d) {
            if ($d['call'] === 'vi.mock') {
                $ctx['unresolved'][] = ['kind' => 'ts-dynamic', 'subject' => 'vi.mock(<non-literal>)',
                    'detail' => "bcc-frontend:{$rel}:{$d['line']}: the mocked module is unknown"];
            }
        }
    }
}

/**
 * Source 2: test files that mention a reached name as text. Terms: PHP
 * class short names (class-level reach), method names (method-level reach,
 * when distinctive), basenames of reached files and TS modules, route
 * paths and hook names. Each mention is labelled: a quoted path (the test
 * reads the file), a comment, or other text.
 *
 * @param array<string, mixed> $ctx
 */
function it_candidates_mentions(array &$ctx): void
{
    $terms = [];
    $skipped = [];
    $add = static function (string $term, string $why, bool $word) use (&$terms, &$skipped): void {
        $base = strtolower(preg_replace('/\.[A-Za-z0-9]+$/', '', $term) ?? $term);
        if (strlen($term) < IT_MIN_TERM || in_array($base, IT_GENERIC, true)) {
            $skipped[$term] = $why;
            return;
        }
        $terms[$term] ??= ['why' => $why, 'word' => $word];
    };
    foreach ($ctx['reach']['classes'] as $fqcn => $r) {
        $add(it_short($fqcn), "class {$fqcn}", true);
    }
    foreach ($ctx['reach']['methods'] as $mk => $r) {
        [$cls, $meth] = explode('::', (string) $mk, 2);
        if (($r['leaf'] ?? false) === false && preg_match('/[A-Z]/', $meth) === 1) {
            $add($meth, "method {$mk}", true);
        }
    }
    // Basenames without the extension: a test may name `RightSidebar` or read
    // `…/RightSidebar.tsx`.
    $stem = static fn (string $path): string => (string) preg_replace('/\.[A-Za-z0-9]+$/', '', basename($path));
    foreach ($ctx['reach']['files'] as $key => $r) {
        if (($r['mention'] ?? true) === true) {
            $add($stem((string) preg_replace('/^[^:]+:/', '', (string) $key)), "file {$key}", true);
        }
    }
    foreach ($ctx['reach']['ts'] as $rel => $r) {
        $add($stem((string) $rel), "module bcc-frontend:{$rel} (hop {$r['hop']})", true);
    }
    foreach (array_keys($ctx['reach']['routes']) as $key) {
        $path = (string) preg_replace('#^\S+ /[^/]+/[^/]+/#', '', (string) $key);
        $lit = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg[0] === ':') {
                break;
            }
            $lit[] = $seg;
        }
        if (count($lit) >= 2 || (count($lit) === 1 && count(explode('/', $path)) === 1)) {
            $add(implode('/', $lit), "route {$key}", false);
        } else {
            $skipped[$path] = "route {$key} (no literal part to search for)";
        }
    }
    foreach (array_keys($ctx['reach']['hooks']) as $name) {
        $add((string) $name, "hook {$name}", true);
    }
    $ctx['mention_terms'] = $terms;
    foreach ($skipped as $term => $why) {
        $ctx['unresolved'][] = ['kind' => 'mention-not-searched', 'subject' => $term, 'detail' => "{$why}: too short or too generic to search for as text"];
    }
    if ($terms === []) {
        return;
    }
    $tests = [];
    foreach ($ctx['php'] as $f) {
        if ($f['test']) {
            $tests[] = [$f['repo'], $f['rel'], $f['src']];
        }
    }
    foreach ($ctx['ts'] as $rel => $m) {
        if (it_is_test('bcc-frontend', $rel)) {
            $tests[] = ['bcc-frontend', $rel, (string) ($m['src'] ?? '')];
        }
    }
    foreach ($tests as [$repo, $rel, $src]) {
        foreach ($terms as $term => $t) {
            if (stripos($src, $term) === false) {
                continue;
            }
            $re = $t['word'] ? '/(?<![A-Za-z0-9_])' . preg_quote((string) $term, '/') . '(?![A-Za-z0-9_])/' : '/' . preg_quote((string) $term, '/') . '/';
            foreach (preg_split('/\R/', $src) ?: [] as $idx => $line) {
                // Import and mock lines are sources 1 and 3, not text mentions.
                if (preg_match($re, $line) !== 1
                    || ($repo === 'bcc-frontend' && preg_match('/^\s*(import\b|export\b.*\bfrom\b|vi\.(do)?mock\(|\}\s*from\b)/', $line) === 1)
                    || ($repo !== 'bcc-frontend' && preg_match('/^\s*use\s+[A-Za-z\\\\]/', $line) === 1)) {
                    continue;
                }
                $label = it_mention_label($line, (string) $term);
                it_candidate($ctx, $repo, $rel, "mention-{$label}", "mentions \"{$term}\" ({$t['why']}): " . [
                    'path' => 'source scan, a quoted path to the file',
                    'comment' => 'in a comment only',
                    'text' => 'text mention',
                ][$label], "{$repo}:{$rel}:" . ($idx + 1));
                break;
            }
        }
    }
}

/**
 * 'comment' for a comment line; 'path' when the term sits in a quoted string
 * that looks like a file path (has a `/` or the term plus an extension);
 * 'text' otherwise.
 */
function it_mention_label(string $line, string $term): string
{
    if (preg_match('#^\s*(\*|//|/\*|\#)#', $line) === 1) {
        return 'comment';
    }
    preg_match_all('/(["\'`])((?:\\\\.|(?!\1).)*)\1/', $line, $m);
    foreach ($m[2] as $str) {
        if (stripos($str, $term) !== false
            && (strpos($str, '/') !== false || preg_match('/' . preg_quote($term, '/') . '\.[A-Za-z]{2,4}/i', $str) === 1)) {
            return 'path';
        }
    }
    return 'text';
}

/**
 * Source 4: every `*.contract.json` in any repo whose `contract` names a
 * reached route, and the tests that load each copy (by import or by name).
 *
 * @param array<string, mixed> $ctx
 */
function it_candidates_fixtures(array &$ctx): void
{
    $ctx['fixtures'] = [];
    $all = [];
    foreach ($ctx['repos'] as $repo => $r) {
        foreach (it_walk($r['abs'], ['json']) as $abs) {
            if (substr($abs, -14) === '.contract.json') {
                $all[] = [$repo, substr($abs, strlen($r['abs']) + 1), $abs];
            }
        }
    }
    foreach ($all as [$repo, $rel, $abs]) {
        $json = json_decode((string) file_get_contents($abs), true);
        $contract = is_array($json) && is_string($json['contract'] ?? null) ? $json['contract'] : null;
        if ($contract === null) {
            $ctx['unresolved'][] = ['kind' => 'fixture-unreadable', 'subject' => "{$repo}:{$rel}", 'detail' => 'no readable "contract" field'];
            continue;
        }
        [$method, $path] = impact_parse_route_query($contract, $ctx['model']['endpoints']);
        $key = ($method ?? 'GET') . ' ' . $path;
        if (!isset($ctx['model']['endpoints'][$key])) {
            $ctx['unresolved'][] = ['kind' => 'fixture-no-route', 'subject' => "{$repo}:{$rel}",
                'detail' => "its contract \"{$contract}\" matches no registered route"];
            continue;
        }
        if (!isset($ctx['reach']['routes'][$key])) {
            continue;
        }
        // A copy is loaded by tests in its own repo: by import or by name.
        $loaders = [];
        $name = basename($rel);
        foreach ($ctx['php'] as $f) {
            if ($f['test'] && $f['repo'] === $repo && strpos($f['src'], $name) !== false) {
                $loaders[] = [$f['repo'], $f['rel'], it_first_line($f['src'], $name)];
            }
        }
        foreach ($ctx['ts'] as $trel => $m) {
            if ($repo !== 'bcc-frontend' || !it_is_test('bcc-frontend', $trel)) {
                continue;
            }
            $hit = null;
            foreach ($m['imports'] as $imp) {
                if ($repo === 'bcc-frontend' && $imp['target'] === $rel) {
                    $hit = $imp['line'];
                }
            }
            if ($hit === null && strpos((string) ($m['src'] ?? ''), $name) !== false) {
                $hit = it_first_line((string) $m['src'], $name);
            }
            if ($hit !== null) {
                $loaders[] = ['bcc-frontend', $trel, $hit];
            }
        }
        $ctx['fixtures'][] = ['repo' => $repo, 'rel' => $rel, 'contract' => $contract, 'route' => $key,
            'loaders' => array_map(static fn ($l) => "{$l[0]}:{$l[1]}:{$l[2]}", $loaders)];
        if ($loaders === []) {
            $ctx['unresolved'][] = ['kind' => 'fixture-unloaded', 'subject' => "{$repo}:{$rel}", 'detail' => 'no test in its repo loads it'];
        }
        foreach ($loaders as [$lrepo, $lrel, $line]) {
            it_candidate($ctx, $lrepo, $lrel, 'fixture', "loads the copied contract fixture {$repo}:{$rel} (contract: {$contract})",
                "{$lrepo}:{$lrel}:{$line}");
        }
    }
}

function it_first_line(string $src, string $needle): int
{
    $pos = strpos($src, $needle);
    return $pos === false ? 0 : substr_count($src, "\n", 0, $pos) + 1;
}

/*
|--------------------------------------------------------------------------
| COMMANDS AND OUTPUT
|--------------------------------------------------------------------------
*/

/**
 * Which composer script runs a PHP test file: from the scripts that call
 * phpunit and the <directory> entries of the configs they use.
 *
 * @param array<string, array{abs: string, rel: string}> $repos
 * @return array<string, list<array{script: string, dirs: list<string>, config: string}>>
 */
function it_php_suites(array $repos): array
{
    $out = [];
    foreach ($repos as $repo => $r) {
        if ($repo === 'bcc-frontend') {
            continue;
        }
        $composer = json_decode((string) @file_get_contents($r['abs'] . '/composer.json'), true);
        foreach ((array) ($composer['scripts'] ?? []) as $script => $cmd) {
            $cmd = is_array($cmd) ? implode(' ', $cmd) : (string) $cmd;
            if (strpos($cmd, 'phpunit') === false) {
                continue;
            }
            $config = preg_match('/(?:-c|--configuration)\s+(\S+)/', $cmd, $m) === 1 ? $m[1]
                : (is_file($r['abs'] . '/phpunit.xml') ? 'phpunit.xml' : 'phpunit.xml.dist');
            $xml = (string) @file_get_contents($r['abs'] . '/' . $config);
            preg_match_all('#<directory[^>]*>\s*([^<]+?)\s*</directory>#', (string) (preg_replace('#<source>.*?</source>|<coverage>.*?</coverage>#s', '', $xml)), $dm);
            $out[$repo][] = ['script' => (string) $script, 'dirs' => array_map(static fn ($d) => rtrim($d, '/') . '/', $dm[1]), 'config' => $config];
        }
    }
    return $out;
}

/**
 * @param array<string, mixed> $ctx
 * @return array<string, mixed>
 */
function it_report(array $ctx): array
{
    $suites = it_php_suites($ctx['repos']);
    $rank = ['map' => 0, 'mock' => 1, 'fixture' => 2, 'mention-path' => 3, 'map-approximate' => 4, 'mention-text' => 5, 'mention-comment' => 6];
    $byRepo = [];
    $testClass = [];
    foreach ($ctx['php'] as $f) {
        if ($f['test']) {
            $testClass["{$f['repo']}:{$f['rel']}"] = $f['classes'][0]['name'] ?? null;
        }
    }
    foreach ($ctx['candidates'] as $key => $c) {
        // The same reason on several lines is one reason with its lines.
        $merged = [];
        foreach ($c['reasons'] as $r) {
            $k = $r['source'] . "\0" . $r['text'];
            if (isset($merged[$k])) {
                $merged[$k]['also'][] = (string) preg_replace('/^.*:(\d+)$/', '$1', $r['at']);
            } else {
                $merged[$k] = $r + ['also' => []];
            }
        }
        $c['reasons'] = array_values($merged);
        usort($c['reasons'], static fn ($a, $b) => ($rank[$a['source']] ?? 9) <=> ($rank[$b['source']] ?? 9));
        $c['strongest'] = $c['reasons'][0]['source'];
        if ($c['repo'] === 'bcc-frontend') {
            $c['suite'] = 'vitest';
            $c['command'] = 'npm test -- ' . $c['rel'];
        } else {
            $c['class'] = $testClass[$key] ?? null;
            $c['suite'] = null;
            foreach ($suites[$c['repo']] ?? [] as $s) {
                foreach ($s['dirs'] as $d) {
                    if (strncmp($c['rel'], $d, strlen($d)) === 0) {
                        $c['suite'] = $s['script'];
                        break 2;
                    }
                }
            }
            $c['command'] = $c['suite'] === null ? null
                : "composer {$c['suite']} -- --filter " . ($c['class'] ?? basename($c['rel'], '.php'));
        }
        $byRepo[$c['repo']][] = $c;
    }
    $order = ['bcc-core', 'bcc-search', 'bcc-trust', 'bcc-frontend'];
    $groups = [];
    foreach ($order as $repo) {
        if (!isset($byRepo[$repo])) {
            continue;
        }
        $list = $byRepo[$repo];
        usort($list, static fn ($a, $b) => [($rank[$a['strongest']] ?? 9), $a['rel']] <=> [($rank[$b['strongest']] ?? 9), $b['rel']]);
        $commands = [];
        if ($repo === 'bcc-frontend') {
            $commands[] = ['suite' => 'vitest', 'command' => 'npm test -- ' . implode(' ', array_column($list, 'rel'))];
        } else {
            $bySuite = [];
            foreach ($list as $c) {
                if ($c['suite'] !== null) {
                    $bySuite[$c['suite']][] = $c['class'] ?? basename($c['rel'], '.php');
                }
            }
            foreach ($bySuite as $suite => $classes) {
                $commands[] = ['suite' => $suite, 'command' => "composer {$suite} -- --filter '" . implode('|', array_unique($classes)) . "'",
                    'note' => strpos($suite, 'integration') !== false
                        ? 'needs the throwaway MySQL database and the PHPRC php.ini (gmp, pdo_sqlite, pdo_mysql) from docs/ai/CONVENTIONS.md §7' : null];
            }
        }
        $groups[] = ['repo' => $repo, 'tests' => $list, 'commands' => $commands];
    }
    $seen = [];
    $unresolved = [];
    foreach ($ctx['unresolved'] as $u) {
        $k = $u['kind'] . "\0" . $u['subject'] . "\0" . $u['detail'];
        if (!isset($seen[$k])) {
            $seen[$k] = true;
            $unresolved[] = $u;
        }
    }
    return ['targets' => $ctx['targets'], 'groups' => $groups, 'fixtures' => $ctx['fixtures'],
        'reached' => it_reach_summary($ctx), 'unresolved' => $unresolved,
        'note' => 'Suggestions only: CI still runs every suite in full, and nothing here is skipped.'];
}

/**
 * @param array<string, mixed> $ctx
 * @return array<string, mixed>
 */
function it_reach_summary(array $ctx): array
{
    $r = $ctx['reach'];
    $ts = [];
    foreach ($r['ts'] as $rel => $node) {
        $ts[] = ['module' => $rel, 'hop' => $node['hop'], 'why' => $node['why']];
    }
    usort($ts, static fn ($a, $b) => [$a['hop'], $a['module']] <=> [$b['hop'], $b['module']]);
    $flat = static fn (array $set): array => array_map(static fn ($k, $v) => ['item' => (string) $k, 'why' => $v['why']], array_keys($set), $set);
    return ['php_classes' => $flat($r['classes']), 'php_methods' => $flat($r['methods']), 'php_functions' => $flat($r['functions']),
        'routes' => $flat($r['routes']), 'hooks' => $flat($r['hooks']), 'ts_modules' => $ts];
}

/**
 * @param array<string, mixed> $rep
 * @return list<string>
 */
function it_text(array $rep): array
{
    $lines = ['Candidate tests for: ' . implode(', ', array_column($rep['targets'], 'target')), $rep['note'], ''];
    $r = $rep['reached'];
    $lines[] = sprintf('Reached: %d PHP class(es), %d method(s), %d function(s), %d route(s), %d hook(s), %d TS module(s)',
        count($r['php_classes']), count($r['php_methods']), count($r['php_functions']), count($r['routes']), count($r['hooks']), count($r['ts_modules']));
    foreach ($r['routes'] as $x) {
        $lines[] = "  route  {$x['item']}  <- {$x['why']}";
    }
    foreach ($r['hooks'] as $x) {
        $lines[] = "  hook   {$x['item']}  <- {$x['why']}";
    }
    foreach ($r['ts_modules'] as $x) {
        $lines[] = "  ts     {$x['module']} (hop {$x['hop']})  <- {$x['why']}";
    }
    $lines[] = '';
    if ($rep['groups'] === []) {
        $lines[] = 'No candidate tests found.';
    }
    foreach ($rep['groups'] as $g) {
        $lines[] = "{$g['repo']} (" . count($g['tests']) . ' test' . (count($g['tests']) === 1 ? '' : 's') . ')';
        foreach ($g['tests'] as $t) {
            $lines[] = "  {$t['rel']}" . ($t['repo'] === 'bcc-frontend' ? '' : '  [' . ($t['suite'] !== null ? "composer {$t['suite']}" : 'in no PHPUnit suite') . ']');
            foreach ($t['reasons'] as $reason) {
                $also = $reason['also'] === [] ? '' : ', also line' . (count($reason['also']) === 1 ? ' ' : 's ')
                    . implode(', ', array_slice($reason['also'], 0, 6)) . (count($reason['also']) > 6 ? ', ...' : '');
                $lines[] = "    - [{$reason['source']}] {$reason['text']}  ({$reason['at']}{$also})";
            }
        }
        foreach ($g['commands'] as $c) {
            $lines[] = "  run ({$g['repo']} root, {$c['suite']}): {$c['command']}" . (($c['note'] ?? null) !== null ? "\n      {$c['note']}" : '');
        }
        $lines[] = '';
    }
    $lines[] = 'Copied contract fixtures for the reached routes:';
    if ($rep['fixtures'] === []) {
        $lines[] = '  no copied contract fixture names a reached route';
    }
    foreach ($rep['fixtures'] as $fx) {
        $lines[] = "  {$fx['repo']}:{$fx['rel']}  (contract: {$fx['contract']})";
        foreach ($fx['loaders'] as $l) {
            $lines[] = "    loaded by {$l}";
        }
    }
    $lines[] = '';
    $lines[] = 'Unresolved (' . count($rep['unresolved']) . '):';
    foreach ($rep['unresolved'] as $u) {
        $lines[] = "  [{$u['kind']}] {$u['subject']}  | {$u['detail']}";
    }
    return $lines;
}
