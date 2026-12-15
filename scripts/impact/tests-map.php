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
 * An optional source string lets Git-object readers reuse this parser without a disk snapshot.
 *
 * @return array<string, mixed>
 */
function it_php_file(string $abs, string $repo, string $rel, ?string $source = null): array
{
    $src = $source ?? (string) file_get_contents($abs);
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
    $class = null;      // index into $f['classes'] of the innermost open class body
    $classDepth = null;
    $classStack = [];   // [index, depth] of every open class body, innermost last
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
                $classStack[] = [$class, $depth];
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
                array_pop($classStack);
                [$class, $classDepth] = $classStack === [] ? [null, null] : $classStack[count($classStack) - 1];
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
        // `[$this, 'm']`: a callable, an instance call of m.
        if ($type === T_VARIABLE && $t[1] === '$this' && $next === ',') {
            $str = $sig[$i + 2] ?? null;
            if (is_array($str) && $str[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/^[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]$/', $str[1], $cm) === 1
                && in_array($sig[$i + 3] ?? null, [']', ')'], true)) {
                $f['icalls'][strtolower($cm[1])][] = $line;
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
            // `X::NAME` (not a call, not ::class, not ::$prop): a constant.
            $const = is_array($member) && $member[0] === T_STRING && $call === null ? $member[1] : null;
            if ($fq !== null) {
                $f['refs'][] = ['fqcn' => $fq, 'kind' => 'static', 'member' => $call, 'const' => $const, 'line' => $line];
                // `[X::class, 'm']`: a callable, a call of X::m.
                $str = $sig[$i + 4] ?? null;
                if (is_array($member) && $member[0] === T_CLASS && ($sig[$i + 3] ?? null) === ','
                    && is_array($str) && $str[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/^[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]$/', $str[1], $cm) === 1) {
                    $f['refs'][] = ['fqcn' => $fq, 'kind' => 'static', 'member' => $cm[1], 'const' => null, 'line' => $line];
                }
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

/** The method, or else the function, that encloses $line. */
function it_php_scope(array $f, int $line): ?string
{
    $c = it_php_context($f, $line);
    return $c['method'] ?? $c['function'];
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
        $modules[$rel] = ['rel' => $rel, 'abs' => $abs, 'imports' => [], 'mocks' => [], 'exports' => [], 'type_exports' => [], 'dynamic' => []];
    }
    foreach ($modules as $rel => &$m) {
        if (substr($rel, -5) === '.json') {
            continue;
        }
        $code = (string) file_get_contents($m['abs']);
        $m['src'] = $code;
        $toks = TsLexer::tokens($code);
        it_ts_scan($m, $toks, $modules);
        $m['decls'] = it_ts_decls($toks);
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
        // Type-only: `import type …` / `export type …`, or braces whose items
        // are all `type X` with no runtime default import beside them. Only
        // types cross such an edge: tsc checks it, vitest never runs it.
        $stmtType = $k > $i + 1;
        $typeOnly = $stmtType;
        $runtimeDefault = false;
        $imported = [];
        $exported = [];
        $j = $k;
        if (ts_is($toks[$j] ?? null, 'id') && $t['v'] === 'import') {
            $j++; // a default import name
            $runtimeDefault = !$stmtType;
            if (ts_is($toks[$j] ?? null, 'p', ',')) {
                $j++;
            }
        }
        if (ts_is($toks[$j] ?? null, 'p', '{')) {
            $close = ts_match($toks, $j);
            $items = 0;
            $typed = 0;
            foreach (ts_split(array_slice($toks, $j + 1, $close - $j - 1), ',') as $item) {
                $ids = array_values(array_filter($item, static fn ($x) => $x['k'] === 'id' && $x['v'] !== 'type'));
                if ($ids === []) {
                    continue;
                }
                $items++;
                $typed += ts_is($item[0] ?? null, 'id', 'type') ? 1 : 0;
                $imported[] = $ids[0]['v'];
                $exported[] = (count($ids) >= 3 && $ids[1]['v'] === 'as') ? $ids[2]['v'] : $ids[0]['v'];
            }
            $typeOnly = $stmtType || (!$runtimeDefault && $items > 0 && $typed === $items);
            $j = $close + 1;
        } else {
            $typeOnly = $stmtType && !$runtimeDefault;
        }
        while ($j < $n && $j < $k + 400 && $toks[$j]['k'] !== 'str' && !ts_is($toks[$j], 'p', ';')) {
            $j++;
        }
        if (!isset($toks[$j]) || $toks[$j]['k'] !== 'str') {
            continue;
        }
        $spec = (string) $toks[$j]['v'];
        $m['imports'][] = ['spec' => $spec, 'target' => it_ts_resolve($m['rel'], $spec, $modules),
            'names' => $whole ? null : array_values(array_unique($imported)), 'line' => $t['l'],
            'type_only' => $typeOnly];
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
            // `export interface X` / `export type X =`: a name with no
            // run-time value (unless the module also exports a value X).
            if ($toks[$j]['v'] === 'interface' || $toks[$j]['v'] === 'type') {
                $m['type_exports'][$toks[$k]['v']] ??= true;
            } else {
                $m['type_exports'][$toks[$k]['v']] = false;
            }
        }
    }
}

/**
 * True when an import edge carries only types: `import type`, or named
 * imports that all name the target's type-only exports.
 *
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $edge
 */
function it_ts_types_only(array $ctx, array $edge, string $target): bool
{
    if ($edge['type_only']) {
        return true;
    }
    if ($edge['names'] === null || $edge['names'] === []) {
        return false;
    }
    $types = $ctx['ts'][$target]['type_exports'] ?? [];
    foreach ($edge['names'] as $name) {
        if (($types[$name] ?? false) !== true) {
            return false;
        }
    }
    return true;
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
    // `change`: added while reading the targets, so it is the change itself.
    $ctx['reach'][$kind][$key] = ['why' => $why, 'change' => (bool) ($ctx['in_target'] ?? false)] + $extra;
    return true;
}

/**
 * it_reach_add for items an approximate instance call can reach: 'approx'
 * stays true only while every way in is approximate.
 *
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $extra
 */
function it_reach_firm(array &$ctx, string $kind, string $key, string $why, bool $approx, array $extra = []): void
{
    if (!isset($ctx['reach'][$kind][$key])) {
        $ctx['reach'][$kind][$key] = ['why' => $why, 'approx' => $approx, 'change' => (bool) ($ctx['in_target'] ?? false)] + $extra;
    } elseif (!$approx && ($ctx['reach'][$kind][$key]['approx'] ?? false)) {
        $ctx['reach'][$kind][$key]['approx'] = false;
        $ctx['reach'][$kind][$key]['why'] = $why;
    }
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
        'reach' => ['classes' => [], 'methods' => [], 'consts' => [], 'functions' => [], 'routes' => [], 'hooks' => [],
            'ts' => [], 'files' => []],
        'targets' => [], 'unresolved' => [], 'candidates' => [], 'changed_tests' => [],
    ];
    // class => the traits it uses: `self::m()` in a class that uses trait T
    // may be T's m().
    $ctx['traits_of'] = [];
    foreach ($ctx['php'] as $f) {
        foreach ($f['refs'] as $r) {
            if ($r['kind'] === 'trait') {
                $cls = it_php_context($f, (int) $r['line'])['class'];
                if ($cls !== null) {
                    $ctx['traits_of'][strtolower($cls)][strtolower((string) $r['fqcn'])] = (string) $r['fqcn'];
                }
            }
        }
    }
    $ctx['in_target'] = true;
    foreach ($targets as $target) {
        $ok = it_target($ctx, trim($target));
        $ctx['targets'][] = ['target' => $target, 'resolved' => $ok];
        if (!$ok) {
            $ctx['unresolved'][] = ['kind' => 'target-not-found', 'subject' => $target,
                'detail' => 'not a known file, PHP class/method/function, TS export, route or hook'];
        }
    }
    $ctx['in_target'] = false;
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
        // Its strongest match is what the loaders inherit; a comment in a
        // support file says nothing about the tests that load it.
        $order = ['map' => 0, 'mock' => 1, 'fixture' => 2, 'mention-path' => 3, 'map-approximate' => 4, 'mention-text' => 5, 'mention-comment' => 6];
        // Ranked as it_report() ranks a test reason: tier first, then source.
        $tierRank = array_flip(IT_TIERS);
        usort($c['reasons'], static fn ($a, $b) => [$tierRank[it_tier($a)], $order[$a['source']] ?? 9]
            <=> [$tierRank[it_tier($b)], $order[$b['source']] ?? 9]);
        if ($c['reasons'][0]['source'] === 'mention-comment') {
            continue;
        }
        $first = $c['reasons'][0];
        // phpunit loads a suite's bootstrap for every test in the suite: a
        // match there is a note, not a reason to name each test.
        $suites = $ctx['suites'] ??= it_php_suites($ctx['repos']);
        $bootOf = array_values(array_filter($suites[$c['repo']] ?? [], static fn ($s) => $s['bootstrap'] === $c['rel']));
        if ($bootOf !== []) {
            $ctx['unresolved'][] = ['kind' => 'suite-bootstrap', 'subject' => "{$c['repo']}:{$c['rel']}",
                'detail' => "the bootstrap of the " . implode(', ', array_column($bootOf, 'script'))
                    . " suite matched ({$first['text']}): it loads for every test in the suite, which CI runs in full"];
            continue;
        }
        // A test loads a support file by requiring it, by a quoted path to
        // it, or by using a class it declares; the bare name in prose is not
        // enough.
        $stem = basename($c['rel'], '.php');
        // Only a namespaced class that this one support file declares: stub
        // files re-declare global stand-ins (`WP_REST_Request`) that many
        // tests use without loading this particular file.
        // Stand-ins for real plugin classes (the same name in a source file)
        // do not count either: tests using the real class do not load this.
        // Built once per run: namespaced classes by the test files that
        // declare them, and the ones a source file declares.
        if (!isset($ctx['support_classes'])) {
            $ctx['support_classes'] = ['by' => [], 'src' => []];
            foreach ($ctx['php'] as $sf) {
                foreach ($sf['classes'] as $cl) {
                    if ($cl['fqcn'] === null || strpos((string) $cl['fqcn'], '\\') === false) {
                        continue;
                    }
                    if (!$sf['test']) {
                        $ctx['support_classes']['src'][strtolower((string) $cl['fqcn'])] = true;
                    } else {
                        $ctx['support_classes']['by'][$sf['repo']][strtolower((string) $cl['fqcn'])][$sf['rel']] = true;
                    }
                }
            }
        }
        $inSource = $ctx['support_classes']['src'];
        $declared = [];
        foreach ($ctx['support_classes']['by'][$c['repo']] ?? [] as $fq => $files) {
            if (count($files) === 1 && isset($files[$c['rel']]) && !isset($inSource[$fq])) {
                $declared[$fq] = true;
            }
        }
        $byPath = '/(?:\b(?:require|include)(?:_once)?\b[^;\n]*' . preg_quote($stem, '/') . '|[\'"][^\'"\n]*' . preg_quote($stem, '/') . '\.php[\'"])/';
        $loaders = [];
        foreach ($ctx['php'] as $f) {
            if (!$f['test'] || $f['repo'] !== $c['repo'] || substr($f['rel'], -8) !== 'Test.php') {
                continue;
            }
            $line = null;
            // In code, not in a comment ("we used to require x here").
            if (preg_match_all($byPath, (string) $f['src'], $pms, PREG_OFFSET_CAPTURE) > 0) {
                $srcLines = explode("\n", (string) $f['src']);
                foreach ($pms[0] as [, $offset]) {
                    $at = substr_count((string) $f['src'], "\n", 0, (int) $offset) + 1;
                    if (preg_match('~^\s*(//|#|\*|/\*)~', $srcLines[$at - 1] ?? '') !== 1) {
                        $line = $at;
                        break;
                    }
                }
            }
            if ($line === null) {
                foreach ($f['refs'] as $r) {
                    if (isset($declared[strtolower((string) $r['fqcn'])])) {
                        $line = (int) $r['line'];
                        break;
                    }
                }
            }
            if ($line !== null) {
                $loaders[] = [$f['rel'], $line];
            }
        }
        foreach ($loaders as [$rel, $line]) {
            it_candidate($ctx, $c['repo'], $rel, $first['source'],
                "loads support file {$c['rel']}, which matched: {$first['text']}", "{$c['repo']}:{$rel}:{$line}",
                ['hop' => $first['hop'], 'approx' => $first['approx'], 'change' => $first['change'], 'named' => $first['named']]);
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
    // repo:path, or repo:path:LINES with the changed lines (`12-40,55`; `-`
    // when none of them is code), as --diff writes them.
    // `~name@line,...`: declarations the change deleted (from --diff), and
    // where they were.
    if (preg_match('/^(bcc-core|bcc-search|bcc-trust|bcc-frontend):(.+?)(?::(-|\d+(?:-\d+)?(?:,\d+(?:-\d+)?)*))?(?:~((?:\*|!?[A-Za-z_$\\\\][\w$\\\\]*)@\d+(?:,(?:\*|!?[A-Za-z_$\\\\][\w$\\\\]*)@\d+)*))?$/', $target, $m) === 1) {
        $deleted = [];
        foreach (isset($m[4]) && $m[4] !== '' ? explode(',', $m[4]) : [] as $d) {
            [$name, $at] = explode('@', $d, 2);
            $deleted[] = [$name, (int) $at];
        }
        return it_target_file($ctx, $m[1], ltrim(str_replace('\\', '/', $m[2]), '/'),
            isset($m[3]) && $m[3] !== '' ? it_parse_lines($m[3]) : null, $deleted);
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
 * A file target: everything it declares, or, with $ranges (changed lines),
 * only the declarations those lines fall in.
 *
 * $deleted: declarations the change removed, [name, line where they were];
 * they are reached as changed too, so the tests that still call them (and
 * will fail) are run-now.
 *
 * @param array<string, mixed> $ctx
 * @param list<array{int, int}>|null $ranges
 * @param list<array{string, int}> $deleted
 */
function it_target_file(array &$ctx, string $repo, string $rel, ?array $ranges = null, array $deleted = []): bool
{
    $abs = $ctx['repos'][$repo]['abs'] . '/' . $rel;
    if (!is_file($abs)) {
        return in_array('*', array_column($deleted, 0), true) ? it_target_deleted_file($ctx, $repo, $rel, $deleted) : false;
    }
    it_reach_add($ctx, 'files', "{$repo}:{$rel}", 'target');
    if (it_is_test($repo, $rel)) {
        $ctx['changed_tests'][] = "{$repo}:{$rel}";
        it_candidate($ctx, $repo, $rel, 'map', 'is a changed test file itself', "{$repo}:{$rel}", ['change' => true]);
        return true;
    }
    $src = (string) file_get_contents($abs);
    $lines = $ranges === null ? null : it_code_lines($src, $ranges);
    if ($lines === [] && $deleted === []) {
        $ctx['target_notes'][] = "{$repo}:{$rel}: no changed line is code (only comments, blank lines or moved imports); its name is still searched";
        return true;
    }
    if ($repo !== 'bcc-frontend' && substr($rel, -4) === '.php') {
        foreach ($ctx['php'] as $f) {
            if ($f['repo'] !== $repo || $f['rel'] !== $rel) {
                continue;
            }
            $sel = $lines === null ? null : it_php_narrow($f, $lines, preg_split('/\R/', $src) ?: []);
            if ($sel === null || $sel['whole']) {
                if ($sel !== null) {
                    $ctx['target_notes'][] = "{$repo}:{$rel}: a changed line is outside any class or function (line {$sel['whole_line']}): the whole file";
                }
                foreach ($f['classes'] as $c) {
                    if ($c['fqcn'] !== null) {
                        it_reach_add($ctx, 'classes', $c['fqcn'], "declared in {$repo}:{$rel}:{$c['start']}");
                    }
                }
                foreach ($f['functions'] as $name => $r) {
                    it_reach_add($ctx, 'functions', strtolower($name), "declared in {$repo}:{$rel}:{$r['start']}");
                }
                it_reach_file_routes_hooks($ctx, $f, null);
                continue;
            }
            $what = [];
            $gone = [];
            $nLines = substr_count($src, "\n") + 1;
            foreach ($deleted as [$name, $at]) {
                $where = it_php_context($f, min(max(1, $at), $nLines));
                if ($where['class'] === null) {
                    $sel['functions'][$name] ??= $at;
                    $gone[] = "{$name}()";
                } elseif (preg_match('/^[A-Z][A-Z0-9_]*$/', $name) === 1) {
                    $sel['consts']["{$where['class']}::{$name}"] ??= $at;
                    $gone[] = it_short($where['class']) . "::{$name}";
                } else {
                    $sel['methods']["{$where['class']}::{$name}"] ??= [$name, $at];
                    $gone[] = it_short($where['class']) . "::{$name}()";
                }
            }
            if ($gone !== []) {
                $ctx['target_notes'][] = "{$repo}:{$rel}: deleted declaration(s), still reached so their callers' tests run: " . implode(', ', $gone);
            }
            foreach ($sel['consts'] as $key => $line) {
                it_reach_add($ctx, 'consts', $key, "changed at {$repo}:{$rel}:{$line}");
                $what[] = it_short($key) . ' (constant)';
            }
            foreach ($sel['classes'] as $fqcn => $line) {
                it_reach_add($ctx, 'classes', $fqcn, "class-level line changed at {$repo}:{$rel}:{$line}");
                $what[] = it_short($fqcn) . ' (class-level)';
            }
            foreach ($sel['methods'] as $key => [$meth, $line]) {
                it_reach_add($ctx, 'methods', $key, "changed at {$repo}:{$rel}:{$line}");
                it_reach_file_routes_hooks($ctx, $f, $meth, false, false, true);
                $what[] = it_short($key) . '()';
            }
            // A changed method also changes the methods of its class that
            // call it (`$this->m()`, `self::m()`), transitively: tests call
            // the public entry point, not the private helper.
            $callers = [];
            foreach (it_php_inclass_callers($f, array_keys($sel['methods']), array_keys($sel['consts'])) as $key => [$meth, $line, $callee]) {
                it_reach_add($ctx, 'methods', $key, "calls changed {$callee}() at {$repo}:{$rel}:{$line}");
                it_reach_file_routes_hooks($ctx, $f, $meth);
                $callers[] = "{$meth}()";
            }
            if ($callers !== []) {
                $what[] = 'and the methods of its class that call them: ' . implode(', ', $callers);
            }
            foreach ($sel['functions'] as $name => $line) {
                it_reach_add($ctx, 'functions', strtolower($name), "changed at {$repo}:{$rel}:{$line}");
                it_reach_file_routes_hooks($ctx, $f, $name, false, false, true);
                $what[] = "{$name}()";
            }
            if (($sel['unused_imports'] ?? []) !== []) {
                $ctx['target_notes'][] = "{$repo}:{$rel}: a changed import (line " . implode(', ', $sel['unused_imports'])
                    . ') is used by nothing in the file';
            }
            if ($what !== []) {
                $ctx['target_notes'][] = "{$repo}:{$rel}: narrowed by its changed lines to " . implode(', ', $what);
            }
        }
        return true;
    }
    if ($repo === 'bcc-frontend' && isset($ctx['ts'][$rel])) {
        $symbols = $lines === null ? null : it_ts_narrow($ctx['ts'][$rel], $lines);
        $goneTypes = [];
        if ($deleted !== [] && $symbols !== null) {
            // A deleted export is still reached: its importers break. A
            // deleted type export is only named: no test runs types.
            $all = array_column($deleted, 0);
            $goneTypes = array_map(static fn ($n) => substr($n, 1), array_values(array_filter($all, static fn ($n) => $n[0] === '!')));
            $gone = array_values(array_filter($all, static fn ($n) => $n[0] !== '!'));
            if ($gone !== []) {
                $symbols = array_values(array_unique(array_merge($symbols, $gone)));
                $ctx['target_notes'][] = "{$repo}:{$rel}: deleted export(s), still reached so their importers' tests run: " . implode(', ', $gone);
            }
        }
        if ($symbols === [] && $goneTypes !== []) {
            $ctx['target_notes'][] = "{$repo}:{$rel}: only type-only export(s) " . implode(', ', $goneTypes)
                . ' deleted: no test runs types (tsc checks them); its name is still searched';
            return true;
        }
        if ($symbols === []) {
            $ctx['target_notes'][] = "{$repo}:{$rel}: only imports changed, and they are type-only or used by no export; its name is still searched";
            return true;
        }
        if ($symbols !== null) {
            $types = $ctx['ts'][$rel]['type_exports'];
            $runtime = array_values(array_filter($symbols, static fn ($s) => ($types[$s] ?? false) !== true));
            if ($runtime === []) {
                $ctx['target_notes'][] = "{$repo}:{$rel}: only type-only export(s) " . implode(', ', array_merge($symbols, array_map(static fn ($t) => "{$t} (deleted)", $goneTypes)))
                    . ' changed: no test runs types (tsc checks them); its name is still searched';
                return true;
            }
            $symbols = $runtime;
        }
        if ($lines !== null) {
            $ctx['target_notes'][] = "{$repo}:{$rel}: " . ($symbols === null
                ? 'a changed line is outside any export (a local helper or module code): the whole module'
                : 'narrowed by its changed lines to export(s) ' . implode(', ', $symbols));
        }
        it_ts_seed($ctx, $rel, $symbols, $symbols === null ? 'target' : 'target: changed export(s) ' . implode(', ', $symbols));
        // A client module reaches the routes it calls: for copied contract
        // fixtures and route-path mentions, not for the backend handlers.
        foreach ($ctx['model']['functions'] as $fn) {
            if ($fn['file'] !== $ctx['repos']['bcc-frontend']['rel'] . '/' . $rel
                || ($symbols !== null && !in_array($fn['name'], $symbols, true))) {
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
 * A file the change deleted (`--diff`, `+++ /dev/null`): it is gone from the
 * tree, but the tests that use it are certain to break. Its classes and
 * functions (harvested from its `-` lines) are reached as changed; a deleted
 * TS module is reached by its path, so its importers and mocks match.
 *
 * @param array<string, mixed> $ctx
 * @param list<array{string, int}> $deleted
 */
function it_target_deleted_file(array &$ctx, string $repo, string $rel, array $deleted): bool
{
    it_reach_add($ctx, 'files', "{$repo}:{$rel}", 'target');
    $names = array_values(array_filter(array_column($deleted, 0), static fn ($n) => $n !== '*'));
    if ($repo === 'bcc-frontend') {
        $ctx['deleted_ts'][$rel] = true;
        $ctx['reach']['ts'][$rel] = ['why' => 'deleted module', 'hop' => 0, 'symbols' => null, 'via' => null,
            'approx' => false, 'change' => true];
        $ctx['target_notes'][] = "{$repo}:{$rel}: deleted; its importers and mocks are matched by path";
        return true;
    }
    $what = [];
    foreach ($names as $name) {
        $short = (string) substr((string) strrchr('\\' . $name, '\\'), 1);
        if (preg_match('/^[A-Z]/', $short) === 1) {
            it_reach_add($ctx, 'classes', ltrim($name, '\\'), "deleted with {$repo}:{$rel}");
            $what[] = $short;
        } else {
            it_reach_add($ctx, 'functions', strtolower($short), "deleted with {$repo}:{$rel}");
            $what[] = "{$short}()";
        }
    }
    $ctx['target_notes'][] = "{$repo}:{$rel}: deleted" . ($what === [] ? '; no class or function found on its - lines'
        : '; still reached so the tests that use them run: ' . implode(', ', $what));
    return true;
}

/**
 * `12-40,55` → [[12, 40], [55, 55]]; `-` → [].
 *
 * @return list<array{int, int}>
 */
function it_parse_lines(string $spec): array
{
    if ($spec === '-') {
        return [];
    }
    $out = [];
    foreach (explode(',', $spec) as $part) {
        [$a, $b] = array_pad(explode('-', $part, 2), 2, null);
        $out[] = [(int) $a, (int) ($b ?? $a)];
    }
    return $out;
}

/**
 * A line that can change behaviour: not blank, a comment, lone brackets,
 * `<?php`, or a type-only import (`import type …`, `export type … from`).
 * Imports (`use`, `import … from`) and trait `use` lines are code: they
 * rebind a name or add methods. Shared with the --diff reader.
 */
function it_code_line(string $line): bool
{
    $t = trim($line);
    return $t !== ''
        && preg_match('~^(//|/\*|\*|#(?!\[))~', $t) !== 1
        && preg_match('/^[{}()\[\];,]+$/', $t) !== 1
        && preg_match('/^(<\?php|\?>|import\s+type\s|export\s+type\s*\{[^}]*\}\s*from\s)/', $t) !== 1;
}

/** An `import`/`use` line, whose moved copies (a reorder) are not a change. */
function it_import_line(string $line): bool
{
    return preg_match('/^\s*(use\s+[A-Za-z\\\\]|import\s)/', $line) === 1;
}

/**
 * The code lines among $ranges in $src, sorted.
 *
 * @param list<array{int, int}> $ranges
 * @return list<int>
 */
function it_code_lines(string $src, array $ranges): array
{
    $all = preg_split('/\R/', $src) ?: [];
    $out = [];
    foreach ($ranges as [$a, $b]) {
        for ($l = max(1, $a); $l <= min($b, count($all)); $l++) {
            if (it_code_line($all[$l - 1])) {
                $out[$l] = $l;
            }
        }
    }
    ksort($out);
    return array_values($out);
}

/**
 * Which declarations of $f the changed $lines fall in. `whole` when a line
 * is outside every class and function (top-level code).
 *
 * @param array<string, mixed> $f
 * @param list<int> $lines
 * @return array{whole: bool, whole_line: int, classes: array<string, int>, methods: array<string, array{string, int}>, functions: array<string, int>}
 */
function it_php_narrow(array $f, array $lines, array $text = []): array
{
    $out = ['whole' => false, 'whole_line' => 0, 'classes' => [], 'methods' => [], 'consts' => [], 'functions' => []];
    foreach ($lines as $l) {
        $c = it_php_context($f, $l);
        if ($c['class'] !== null && $c['method'] !== null) {
            $out['methods']["{$c['class']}::{$c['method']}"] ??= [$c['method'], $l];
        } elseif ($c['class'] !== null && ($const = it_php_const_at($text, $l)) !== null) {
            $out['consts']["{$c['class']}::{$const}"] ??= $l;
        } elseif ($c['class'] !== null) {
            $out['classes'][$c['class']] ??= $l;
        } elseif ($c['function'] !== null) {
            $out['functions'][$c['function']] ??= $l;
        } elseif (($names = it_php_import_names($text[$l - 1] ?? '')) !== null) {
            // A changed import reaches what uses the imported name.
            $users = 0;
            foreach ($f['refs'] as $r) {
                if ($r['kind'] === 'import' || !it_php_names_match($names, (string) $r['fqcn'])) {
                    continue;
                }
                $users++;
                $u = it_php_context($f, (int) $r['line']);
                if ($u['class'] !== null && $u['method'] !== null) {
                    $out['methods']["{$u['class']}::{$u['method']}"] ??= [$u['method'], $l];
                } elseif ($u['class'] !== null) {
                    $out['classes'][$u['class']] ??= $l;
                } elseif ($u['function'] !== null) {
                    $out['functions'][$u['function']] ??= $l;
                } elseif (!$out['whole']) {
                    $out['whole'] = true;
                    $out['whole_line'] = $l;
                }
            }
            if ($users === 0) {
                $out['unused_imports'][] = $l;
            }
        } elseif (!$out['whole']) {
            $out['whole'] = true;
            $out['whole_line'] = $l;
        }
    }
    return $out;
}

/**
 * The fully qualified names a file-level `use` line imports (group use
 * included), or null when the line is not a class import (a function or
 * const import is code of the whole file).
 *
 * @return list<string>|null
 */
function it_php_import_names(string $line): ?array
{
    if (preg_match('/^\s*use\s+(?!function\b|const\b)([^;]+);/', $line, $m) !== 1) {
        return null;
    }
    $body = trim($m[1]);
    $prefix = '';
    if (preg_match('/^([^{]*)\{([^}]*)\}$/', $body, $g) === 1) {
        $prefix = rtrim(trim($g[1]), '\\') . '\\';
        $body = $g[2];
    }
    $names = [];
    foreach (explode(',', $body) as $item) {
        $item = trim((string) preg_replace('/\s+as\s+\w+$/i', '', trim($item)));
        if ($item !== '') {
            $names[] = ltrim($prefix . $item, '\\');
        }
    }
    return $names === [] ? null : $names;
}

/** @param list<string> $names */
function it_php_names_match(array $names, string $fqcn): bool
{
    foreach ($names as $n) {
        if (strcasecmp($fqcn, $n) === 0 || stripos($fqcn, $n . '\\') === 0) {
            return true;
        }
    }
    return false;
}

/**
 * The constant whose declaration holds class-level line $l: the line
 * itself declares it, or it is inside a multi-line value (`const MAP = [`).
 *
 * @param list<string> $text
 */
function it_php_const_at(array $text, int $l): ?string
{
    for ($k = $l; $k >= 1 && $k > $l - 200; $k--) {
        $t = trim($text[$k - 1] ?? '');
        if (preg_match('/^(?:(?:public|protected|private|final)\s+)*const\s+(?:[A-Za-z_\\\\|?]+\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=/', $t, $m) === 1) {
            return $m[1];
        }
        if ($k < $l && $t !== '' && in_array(substr($t, -1), [';', '{', '}'], true)) {
            return null; // the end of an earlier statement: not inside a constant
        }
    }
    return null;
}

/**
 * Methods of the same class that call any of $changed (`Fqcn::m` keys)
 * through `$this->m()`/`->m()` or `self::`/`static::`/`Class::m()`,
 * transitively: key => [method, line of the call, the method it calls].
 *
 * @param array<string, mixed> $f
 * @param list<string> $changed
 * @return array<string, array{string, int, string}>
 */
function it_php_inclass_callers(array $f, array $changed, array $consts = []): array
{
    $classes = [];
    foreach ($f['classes'] as $c) {
        if ($c['fqcn'] !== null) {
            $classes[strtolower($c['fqcn'])] = $c;
        }
    }
    $seen = array_fill_keys(array_map('strtolower', $changed), true);
    $queue = $changed;
    $out = [];
    // A changed constant changes the methods that read it (`self::NAME`).
    foreach ($consts as $ck) {
        [$cls, $name] = explode('::', $ck, 2);
        foreach ($f['refs'] as $r) {
            if (($r['const'] ?? null) !== $name || strcasecmp($r['fqcn'], $cls) !== 0) {
                continue;
            }
            $at = it_php_context($f, (int) $r['line']);
            if ($at['method'] === null || $at['class'] === null || strcasecmp($at['class'], $cls) !== 0) {
                continue;
            }
            $key = "{$at['class']}::{$at['method']}";
            if (!isset($seen[strtolower($key)])) {
                $seen[strtolower($key)] = true;
                $out[$key] = [$at['method'], (int) $r['line'], $name];
                $queue[] = $key;
            }
        }
    }
    while ($queue !== []) {
        [$cls, $m] = explode('::', (string) array_shift($queue), 2);
        $c = $classes[strtolower($cls)] ?? null;
        if ($c === null) {
            continue;
        }
        $lines = $f['icalls'][strtolower($m)] ?? [];
        foreach ($f['refs'] as $r) {
            if ($r['kind'] === 'static' && $r['member'] !== null && strcasecmp($r['member'], $m) === 0 && strcasecmp($r['fqcn'], $cls) === 0) {
                $lines[] = $r['line'];
            }
        }
        foreach ($lines as $line) {
            $at = it_php_context($f, (int) $line);
            if ($at['method'] === null || $at['class'] === null || strcasecmp($at['class'], $cls) !== 0) {
                continue;
            }
            $key = "{$at['class']}::{$at['method']}";
            if (isset($seen[strtolower($key)])) {
                continue;
            }
            $seen[strtolower($key)] = true;
            $out[$key] = [$at['method'], (int) $line, $m];
            $queue[] = $key;
        }
    }
    return $out;
}

/**
 * The exports a module's changed $lines fall in: [] when only imports
 * changed, null when a line is in a local helper or other module code (the
 * whole module, then).
 *
 * @param array<string, mixed> $mod
 * @param list<int> $lines
 * @return list<string>|null
 */
function it_ts_narrow(array $mod, array $lines): ?array
{
    $decls = $mod['decls'] ?? [];
    $symbols = [];
    $toks = null;
    foreach ($lines as $l) {
        $idx = null;
        foreach ($decls as $k => $d) {
            if ($d['line'] > $l) {
                break;
            }
            $idx = $k;
        }
        if ($idx === null) {
            return null;
        }
        if ($decls[$idx]['kind'] === 'import') {
            // An import rebinds names: reach the statements that use them.
            $toks ??= TsLexer::tokens((string) ($mod['src'] ?? ''));
            $b = it_ts_import_bindings($toks, (int) $decls[$idx]['tok']);
            if ($b['type_only']) {
                continue; // no run-time effect
            }
            if ($b['names'] === []) {
                return null; // a side-effect import: the whole module
            }
            foreach ($decls as $k => $d) {
                if ($d['kind'] === 'import') {
                    continue;
                }
                $endTok = isset($decls[$k + 1]) ? (int) $decls[$k + 1]['tok'] : count($toks);
                $uses = false;
                for ($q = (int) $d['tok']; $q < $endTok && !$uses; $q++) {
                    $uses = $toks[$q]['k'] === 'id' && in_array($toks[$q]['v'], $b['names'], true);
                }
                if (!$uses) {
                    continue;
                }
                if ($d['kind'] !== 'export') {
                    return null; // used by a local helper or module code
                }
                $end = $decls[$k + 1]['line'] ?? PHP_INT_MAX;
                foreach ($mod['exports'] as $name => $line) {
                    if ($line >= $d['line'] && $line < $end) {
                        $symbols[] = (string) $name;
                    }
                }
            }
            continue;
        }
        if ($decls[$idx]['kind'] !== 'export') {
            return null;
        }
        $end = $decls[$idx + 1]['line'] ?? PHP_INT_MAX;
        $names = [];
        foreach ($mod['exports'] as $name => $line) {
            if ($line >= $decls[$idx]['line'] && $line < $end) {
                $names[] = (string) $name;
            }
        }
        if ($names === []) {
            return null; // `export default <expression>` and the like
        }
        array_push($symbols, ...$names);
    }
    return array_values(array_unique($symbols));
}

/**
 * Statements at the top level of a module, by first line: `import`,
 * `export`, `local` (a declaration not exported) or `stmt` (other code).
 *
 * @param list<array<string, mixed>> $toks
 * @return list<array{line: int, kind: string}>
 */
function it_ts_decls(array $toks): array
{
    $decls = [];
    $depth = 0;
    $start = true;
    foreach ($toks as $i => $t) {
        if ($t['k'] === 'p') {
            if (in_array($t['v'], ['{', '(', '['], true)) {
                $depth++;
            } elseif (in_array($t['v'], ['}', ')', ']'], true)) {
                $depth = max(0, $depth - 1);
                $start = $start || ($depth === 0 && $t['v'] === '}');
            } elseif ($t['v'] === ';' && $depth === 0) {
                $start = true;
            }
            continue;
        }
        if ($depth !== 0) {
            continue;
        }
        if (!$start) {
            continue;
        }
        $start = false;
        $v = $t['k'] === 'id' ? (string) $t['v'] : '';
        if (in_array($v, ['from', 'as', 'satisfies', 'else', 'catch', 'finally', 'while'], true)
            || ts_is($toks[$i - 1] ?? null, 'p', '.')) {
            continue; // `} from "x"`, `} as const`, `}).catch(`: the same statement
        }
        $kind = 'stmt';
        if ($v === 'import' && !ts_is($toks[$i + 1] ?? null, 'p', '(')) {
            $kind = 'import';
        } elseif ($v === 'export') {
            $kind = 'export';
        } elseif (in_array($v, ['function', 'const', 'let', 'var', 'class', 'interface', 'type', 'enum', 'async', 'abstract', 'declare'], true)) {
            $kind = 'local';
        }
        $decls[] = ['line' => (int) $t['l'], 'kind' => $kind, 'tok' => $i];
    }
    return $decls;
}

/**
 * The local names an `import` statement starting at token $i binds, and
 * whether it is type-only (`import type …`).
 *
 * @param list<array<string, mixed>> $toks
 * @return array{names: list<string>, type_only: bool}
 */
function it_ts_import_bindings(array $toks, int $i): array
{
    $names = [];
    $typeOnly = ts_is($toks[$i + 1] ?? null, 'id', 'type') && !ts_is($toks[$i + 2] ?? null, 'p', ',')
        && !ts_is($toks[$i + 2] ?? null, 'id', 'from');
    for ($k = $i + 1; isset($toks[$k]) && $toks[$k]['k'] !== 'str' && !ts_is($toks[$k], 'id', 'from'); $k++) {
        $t = $toks[$k];
        if ($t['k'] !== 'id' || in_array($t['v'], ['type', 'as'], true)) {
            continue;
        }
        if (ts_is($toks[$k + 1] ?? null, 'id', 'as')) {
            continue; // `a as b`: b is the local name
        }
        $names[] = (string) $t['v'];
    }
    return ['names' => array_values(array_unique($names)), 'type_only' => $typeOnly];
}

/**
 * The name a diff line declares: a PHP method, function or class constant,
 * or a run-time TS export (types are left out: no test runs them).
 */
function it_decl_name(string $path, string $line): ?string
{
    if (substr($path, -4) === '.php') {
        if (preg_match('/^\s*(?:(?:public|protected|private|static|final|abstract)\s+)*function\s+&?\s*([A-Za-z_]\w*)\s*\(/', $line, $m) === 1
            || preg_match('/^\s*(?:(?:public|protected|private|final)\s+)*const\s+(?:[\w\\\\|?]+\s+)?([A-Za-z_]\w*)\s*=/', $line, $m) === 1) {
            return $m[1];
        }
        return null;
    }
    if (preg_match('/\.(tsx?|jsx?|mjs)$/', $path) === 1) {
        if (preg_match('/^\s*export\s+(?:default\s+)?(?:declare\s+)?(?:async\s+)?(?:function\*?|const|let|var|class|abstract\s+class|enum)\s+([A-Za-z_$][\w$]*)/', $line, $m) === 1) {
            return $m[1];
        }
        // A type export: marked `!`, so a deleted one is named but no test
        // is reached through it (no test runs types).
        if (preg_match('/^\s*export\s+(?:declare\s+)?(?:type|interface)\s+([A-Za-z_$][\w$]*)/', $line, $m) === 1) {
            return '!' . $m[1];
        }
    }
    return null;
}

/**
 * Targets from a unified diff of one repo (`git diff`, `gh pr diff`): each
 * changed file as repo:path:LINES, the code lines on the new side. A deleted
 * code line counts at the nearest code lines before and after it in its
 * hunk (the new-side line that follows a deletion is often blank or a `}`).
 * A deleted file is returned as repo:path, which then resolves to nothing
 * and is reported.
 *
 * @return list<string>
 */
function it_diff_targets(string $repo, string $diff): array
{
    $files = [];
    $cur = null;
    $old = null;
    $line = 0;
    $hunk = [];   // the current hunk's new-side lines: [line, is code]
    $dels = [];   // deletion points in the current hunk: [index into $hunk where the next new line goes, block]
    $block = 0;   // runs of consecutive `-` lines
    $inDel = false;
    $declBlocks = [];  // blocks that delete a declaration: reached by name, not by their neighbours
    $flush = static function () use (&$files, &$cur, &$hunk, &$dels, &$declBlocks): void {
        foreach ($dels as [$at, $blk]) {
            if (isset($declBlocks[$blk])) {
                continue;
            }
            $found = false;
            for ($k = $at - 1; $k >= 0; $k--) {
                if ($hunk[$k][1]) {
                    $files[$cur]['lines'][$hunk[$k][0]] = true;
                    $found = true;
                    break;
                }
            }
            for ($k = $at; $k < count($hunk); $k++) {
                if ($hunk[$k][1]) {
                    $files[$cur]['lines'][$hunk[$k][0]] = true;
                    $found = true;
                    break;
                }
            }
            if (!$found && $hunk !== []) {
                $files[$cur]['lines'][$hunk[min($at, count($hunk) - 1)][0]] = true;
            }
        }
        $hunk = [];
        $dels = [];
    };
    // Import lines both added and removed in a file were only moved.
    $moved = [];
    $pf = null;
    foreach (preg_split('/\R/', $diff) ?: [] as $l) {
        if (strncmp($l, '+++ ', 4) === 0) {
            $pf = (string) preg_replace('#^b/#', '', trim(substr($l, 4)));
        } elseif ($pf !== null && strncmp($l, '--- ', 4) !== 0 && $l !== '' && ($l[0] === '+' || $l[0] === '-') && it_import_line(substr($l, 1))) {
            $moved[$pf][trim(substr($l, 1))][$l[0]] = true;
        }
    }
    foreach ($moved as $pf => $lines) {
        $moved[$pf] = array_filter($lines, static fn ($sides) => isset($sides['+'], $sides['-']));
    }
    $isMoved = static fn (?string $file, string $content): bool => $file !== null && isset($moved[$file][trim($content)]);
    foreach (preg_split('/\R/', $diff) ?: [] as $l) {
        if (strncmp($l, '--- ', 4) === 0) {
            if ($cur !== null) {
                $flush();
            }
            $old = preg_replace('#^a/#', '', trim(substr($l, 4)));
            continue;
        }
        if (strncmp($l, '+++ ', 4) === 0) {
            $path = trim(substr($l, 4));
            $cur = $path === '/dev/null' ? (string) $old : (string) preg_replace('#^b/#', '', $path);
            $files[$cur] ??= ['deleted' => $path === '/dev/null', 'lines' => []];
            continue;
        }
        if ($cur === null) {
            continue;
        }
        if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $l, $m) === 1) {
            $flush();
            $line = (int) $m[1];
            continue;
        }
        if ($l === '' || $l[0] === '\\') {
            continue;
        }
        if ($l[0] !== '-') {
            $inDel = false;
        }
        if ($l[0] === '-' && $files[$cur]['deleted']) {
            // A deleted file: its namespace, classes and top-level functions.
            $t = substr($l, 1);
            if (preg_match('/^\s*namespace\s+([\w\\\\]+)\s*[;{]/', $t, $m) === 1) {
                $files[$cur]['ns'] = $m[1];
            } elseif (preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_]\w*)/', $t, $m) === 1) {
                $files[$cur]['gone'][] = (($files[$cur]['ns'] ?? '') !== '' ? $files[$cur]['ns'] . '\\' : '') . $m[1];
            } elseif (preg_match('/^function\s+&?\s*([A-Za-z_]\w*)\s*\(/', $t, $m) === 1) {
                $files[$cur]['gone'][] = $m[1];
            }
        }
        if (($l[0] === '+' || $l[0] === '-') && ($decl = it_decl_name((string) $cur, substr($l, 1))) !== null) {
            $files[$cur][$l[0] === '+' ? 'added_decl' : 'deleted_decl'][$decl] ??= $line;
        }
        if ($l[0] === '+') {
            $code = it_code_line(substr($l, 1)) && !$isMoved($cur, substr($l, 1));
            if ($code) {
                $files[$cur]['lines'][$line] = true;
            }
            $hunk[] = [$line, $code];
            $line++;
        } elseif ($l[0] === '-') {
            if (!$inDel) {
                $block++;
                $inDel = true;
            }
            if (it_decl_name((string) $cur, substr($l, 1)) !== null && !$files[$cur]['deleted']) {
                $declBlocks[$block] = true;
            }
            if (it_code_line(substr($l, 1)) && !$isMoved($cur, substr($l, 1))) {
                $dels[] = [count($hunk), $block];
            }
            continue;
        } elseif ($l[0] === ' ') {
            $hunk[] = [$line, it_code_line(substr($l, 1))];
            $line++;
        }
    }
    if ($cur !== null) {
        $flush();
    }
    $out = [];
    foreach ($files as $path => $f) {
        if ($f['deleted']) {
            // `*@0`: the whole file is gone; its declarations follow.
            $out[] = "{$repo}:{$path}~" . implode(',', array_map(static fn ($n) => "{$n}@0", array_merge(['*'], $f['gone'] ?? [])));
            continue;
        }
        $ls = array_keys($f['lines']);
        sort($ls);
        $ranges = [];
        foreach ($ls as $n) {
            if ($ranges !== [] && $ranges[count($ranges) - 1][1] === $n - 1) {
                $ranges[count($ranges) - 1][1] = $n;
            } else {
                $ranges[] = [$n, $n];
            }
        }
        // Declarations only on '-' lines were deleted (not just edited).
        $gone = array_diff_key($f['deleted_decl'] ?? [], $f['added_decl'] ?? []);
        $out[] = "{$repo}:{$path}:" . ($ranges === [] ? '-'
            : implode(',', array_map(static fn ($r) => $r[0] === $r[1] ? (string) $r[0] : "{$r[0]}-{$r[1]}", $ranges)))
            . ($gone === [] ? '' : '~' . implode(',', array_map(static fn ($n, $at) => "{$n}@{$at}", array_keys($gone), $gone)));
    }
    return $out;
}

/**
 * Routes registered and hooks fired or listened to in $f (only those inside
 * $method, when given; only fired ones when $firesOnly: a method that uses
 * the change and also wires listeners does not change those hooks).
 *
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $f
 */
function it_reach_file_routes_hooks(array &$ctx, array $f, ?string $method, bool $firesOnly = false, bool $approx = false, bool $sites = false): void
{
    $fileRel = $ctx['repos'][$f['repo']]['rel'] . '/' . $f['rel'];
    foreach ($ctx['model']['endpoints'] as $key => $ep) {
        foreach ($ep['registrations'] as $reg) {
            if ($reg['file'] !== $fileRel) {
                continue;
            }
            // $sites: also a route registered inside $method (its registration changed).
            if ($method !== null && it_callback_method((string) $reg['callback']) !== $method
                && !($sites && it_php_scope($f, (int) $reg['line']) === $method)) {
                continue;
            }
            it_reach_firm($ctx, 'routes', (string) $key, "registered at {$f['repo']}:{$f['rel']}:{$reg['line']}", $approx);
        }
    }
    foreach ($ctx['model']['hooks'] as $name => $h) {
        foreach (array_merge($h['fires'], $firesOnly ? [] : $h['listens']) as $s) {
            if ($s['file'] !== $fileRel) {
                continue;
            }
            // A listen site whose callback is $method counts too: the changed
            // listener changes what the hook does.
            if ($method !== null && it_php_scope($f, (int) $s['line']) !== $method
                && !(($s['role'] ?? '') === 'listen' && it_callback_method((string) ($s['callback'] ?? '')) === $method)) {
                continue;
            }
            it_reach_firm($ctx, 'hooks', (string) $name, "{$s['call']} at {$f['repo']}:{$f['rel']}:{$s['line']}", $approx);
        }
    }
    foreach ($ctx['model']['hook_dynamic'] as $d) {
        if ($d['file'] === $fileRel && ($method === null || it_php_scope($f, (int) $d['line']) === $method)) {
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
    $callers = [];
    $expanded = [];
    foreach ($ctx['php'] as $f) {
        if ($f['test']) {
            continue;
        }
        $hits = it_php_hits($f, $classes, $methods, $functions, $ctx['reach']['consts'], $ctx['traits_of']);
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
            // The same calling method or function, reached the same way, is
            // expanded once: its other references add nothing.
            if ($c['method'] !== null || $c['function'] !== null) {
                $memo = "{$f['repo']}:{$f['rel']}|{$c['class']}::" . ($c['method'] ?? $c['function']) . '|' . ($hit['approximate'] ? 'a' : 'f');
                if (isset($expanded[$memo])) {
                    continue;
                }
                $expanded[$memo] = true;
            }
            if ($c['method'] !== null && $c['class'] !== null) {
                // The calling method, and the methods of its class that call
                // it: worth-running callers. Their own callers are not
                // followed (listed as php-caller-not-followed).
                $key = "{$c['class']}::{$c['method']}";
                if (!isset($ctx['reach']['methods'][$key])) {
                    $callers[$key] = true;
                }
                it_reach_firm($ctx, 'methods', $key, "calls {$hit['what']} at {$where}", $hit['approximate'], ['leaf' => true]);
                foreach (it_php_inclass_callers($f, [$key]) as $k2 => [$m2, $l2, $callee]) {
                    if (!isset($ctx['reach']['methods'][$k2])) {
                        $callers[$k2] = true;
                    }
                    it_reach_firm($ctx, 'methods', $k2, "calls {$callee}() at {$f['repo']}:{$f['rel']}:{$l2}", $hit['approximate'], ['leaf' => true]);
                    it_reach_file_routes_hooks($ctx, $f, $m2, true, $hit['approximate']);
                }
            } elseif ($c['class'] === null && $c['function'] !== null) {
                // A calling function: a worth-running caller too.
                $fk = strtolower($c['function']);
                if (!isset($ctx['reach']['functions'][$fk])) {
                    $callers["fn:{$fk}"] = true;
                }
                it_reach_firm($ctx, 'functions', $fk, "calls {$hit['what']} at {$where}", $hit['approximate'], ['leaf' => true]);
                it_reach_file_routes_hooks($ctx, $f, $c['function'], true, $hit['approximate']);
            } elseif ($c['class'] === null) {
                // Top-level code: what runs it (an include, a bootstrap) is
                // not followed.
                $ctx['unresolved'][] = ['kind' => 'php-caller-not-followed', 'subject' => "top-level code at {$where}",
                    'detail' => "calls {$hit['what']} outside any function or method: what runs it is not followed"];
            }
            if ($c['method'] !== null) {
                $before = it_reach_sig($ctx);
                it_reach_file_routes_hooks($ctx, $f, $c['method'], true, $hit['approximate']);
                if (it_reach_sig($ctx) !== $before) {
                    // New or newly firm: the handler's file is searched by
                    // name, and an approximate way in stays marked.
                    $fk = "{$f['repo']}:{$f['rel']}";
                    $wasFirm = ($ctx['reach']['files'][$fk]['mention'] ?? false) && !($ctx['reach']['files'][$fk]['approx'] ?? false);
                    $ctx['reach']['files'][$fk]['mention'] = true;
                    $ctx['reach']['files'][$fk]['approx'] = !$wasFirm && $hit['approximate'];
                    if ($c['class'] !== null) {
                        it_reach_firm($ctx, 'methods', "{$c['class']}::{$c['method']}", "{$hit['what']} at {$where}", $hit['approximate'], ['leaf' => true]);
                    }
                }
            }
        }
    }
    // Callers of those callers are not followed: list the ones that have any.
    if ($callers === []) {
        return;
    }
    $next = array_intersect_key($ctx['reach']['methods'], $callers);
    $nextFn = [];
    foreach (array_keys($callers) as $ck) {
        if (strncmp((string) $ck, 'fn:', 3) === 0) {
            $nextFn[substr((string) $ck, 3)] = $ctx['reach']['functions'][substr((string) $ck, 3)] ?? [];
        }
    }
    $sites = [];
    foreach ($ctx['php'] as $f) {
        if ($f['test']) {
            continue;
        }
        foreach (it_php_hits($f, [], $next, $nextFn, [], $ctx['traits_of']) as $hit) {
            $at = it_php_context($f, (int) $hit['line']);
            $key = (string) $hit['item'][1];
            if ($at['class'] !== null && strcasecmp((string) $at['class'], (string) strstr($key, '::', true)) === 0) {
                continue; // in-class: already followed
            }
            $sites[$key][] = "{$f['repo']}:{$f['rel']}:{$hit['line']}";
        }
    }
    ksort($sites);
    foreach ($sites as $key => $list) {
        $ctx['unresolved'][] = ['kind' => 'php-caller-not-followed', 'subject' => "{$key}()",
            'detail' => "reached as a caller of the change; " . count($list) . " site(s) call it in turn, not followed (first: {$list[0]})"];
    }
}

/**
 * How many routes and hooks are reached, and how many of them firmly.
 *
 * @param array<string, mixed> $ctx
 * @return array{int, int}
 */
function it_reach_sig(array $ctx): array
{
    $firm = 0;
    foreach (['routes', 'hooks'] as $kind) {
        foreach ($ctx['reach'][$kind] as $r) {
            $firm += ($r['approx'] ?? false) ? 0 : 1;
        }
    }
    return [count($ctx['reach']['routes']) + count($ctx['reach']['hooks']), $firm];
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
 * @return list<array{what: string, line: int, approximate: bool, kind: string, item: array{string, string}}>
 */
function it_php_hits(array $f, array $classes, array $methods, array $functions, array $consts = [], array $traitsOf = []): array
{
    $hits = [];
    $constKeys = [];
    foreach (array_keys($consts) as $k) {
        [$cls, $name] = explode('::', (string) $k, 2);
        $constKeys[strtolower($cls)][$name] = (string) $k;
    }
    $lc = static fn (string $s): string => strtolower($s);
    $classKeys = [];
    foreach (array_keys($classes) as $ck) {
        $classKeys[$lc((string) $ck)] = (string) $ck;
    }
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
                . " ({$r['kind']})", 'line' => $r['line'], 'approximate' => false, 'kind' => $r['kind'],
                'item' => ['classes', $classKeys[$fq]]];
        } elseif ($r['member'] !== null && isset($methodsByClass[$fq][$lc($r['member'])])) {
            $hits[] = ['what' => it_short($r['fqcn']) . "::{$r['member']}() (static call)", 'line' => $r['line'],
                'approximate' => false, 'kind' => 'static', 'item' => ['methods', $className[$fq] . '::' . $methodsByClass[$fq][$lc($r['member'])]]];
        } elseif (($r['const'] ?? null) !== null && isset($constKeys[$fq][$r['const']])) {
            $hits[] = ['what' => it_short($r['fqcn']) . "::{$r['const']} (constant)", 'line' => $r['line'],
                'approximate' => false, 'kind' => 'constant', 'item' => ['consts', $constKeys[$fq][$r['const']]]];
        } elseif ($r['member'] !== null) {
            // `self::m()` / `C::m()` where C uses a trait that declares m.
            foreach ($traitsOf[$fq] ?? [] as $tl => $trait) {
                if (isset($methodsByClass[$tl][$lc($r['member'])])) {
                    $hits[] = ['what' => it_short($r['fqcn']) . "::{$r['member']}() (static call; trait " . it_short($trait) . ')', 'line' => $r['line'],
                        'approximate' => false, 'kind' => 'static', 'item' => ['methods', $className[$tl] . '::' . $methodsByClass[$tl][$lc($r['member'])]]];
                    break;
                }
            }
        }
    }
    foreach ($methodsByClass as $cls => $ms) {
        if (!isset($referenced[$cls])) {
            continue;
        }
        foreach ($ms as $lower => $meth) {
            foreach ($f['icalls'][$lower] ?? [] as $line) {
                $hits[] = ['what' => "->{$meth}() (instance call; the file references " . it_short($className[$cls]) . ')',
                    'line' => $line, 'approximate' => true, 'kind' => 'instance', 'item' => ['methods', "{$className[$cls]}::{$meth}"]];
            }
        }
    }
    foreach ($functions as $name => $_) {
        foreach ($f['fcalls'][$name] ?? [] as $line) {
            $hits[] = ['what' => "{$name}() (function call)", 'line' => $line, 'approximate' => false, 'kind' => 'function',
                'item' => ['functions', (string) $name]];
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
        $approx = (bool) ($node['approx'] ?? false);
        foreach ($ep['registrations'] as $reg) {
            $meth = it_callback_method((string) $reg['callback']);
            $cls = it_class_fqcn_in($ctx, (string) $reg['file'], (string) $reg['class']);
            if ($meth !== null && $cls !== null) {
                it_reach_firm($ctx, 'methods', "{$cls}::{$meth}", "handler of {$key} ({$reg['file']}:{$reg['line']})", $approx, ['leaf' => true]);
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
            it_ts_seed($ctx, $split[1], [$c['function']], "{$c['function']} calls {$key}{$tag} ({$split[1]}:{$c['line']})", $approx);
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
    foreach ($ctx['reach']['hooks'] as $name => $node) {
        $h = $ctx['model']['hooks'][$name] ?? null;
        if ($h === null) {
            continue;
        }
        $approx = (bool) ($node['approx'] ?? false);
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
                    it_reach_firm($ctx, 'methods', "{$c['class']}::{$meth}",
                        "{$s['call']}('{$name}') at {$split[0]}:{$split[1]}:{$s['line']}", $approx, ['leaf' => true]);
                }
            }
        }
    }
}

/**
 * @param array<string, mixed> $ctx
 * @param list<string>|null $symbols
 */
function it_ts_seed(array &$ctx, string $rel, ?array $symbols, string $why, bool $approx = false): void
{
    if (!isset($ctx['ts'][$rel])) {
        return;
    }
    $cur = $ctx['reach']['ts'][$rel] ?? null;
    if ($cur === null) {
        $ctx['reach']['ts'][$rel] = ['why' => $why, 'hop' => 0, 'symbols' => $symbols, 'via' => null, 'approx' => $approx,
            'change' => (bool) ($ctx['in_target'] ?? false)];
        return;
    }
    if ($cur['symbols'] !== null) {
        $ctx['reach']['ts'][$rel]['symbols'] = $symbols === null ? null : array_values(array_unique(array_merge($cur['symbols'], $symbols)));
    }
    if (!$approx && ($cur['approx'] ?? false)) {
        $ctx['reach']['ts'][$rel]['approx'] = false;
        $ctx['reach']['ts'][$rel]['why'] = $why;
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
    $gone = $ctx['deleted_ts'] ?? [];
    foreach ($ctx['ts'] as $rel => $m) {
        foreach ($m['imports'] as $imp) {
            // An import of a deleted module no longer resolves: match its path.
            $target = $imp['target'] ?? ($gone !== [] ? it_ts_resolve($rel, (string) $imp['spec'], $gone) : null);
            if ($target !== null) {
                $importers[$target][] = ['from' => $rel, 'names' => $imp['names'], 'line' => $imp['line'],
                    'type_only' => $imp['type_only'] ?? false];
            }
        }
    }
    $ctx['ts_importers'] = $importers;
    $frontier = array_keys($ctx['reach']['ts']);
    $typeOnly = [];
    for ($hop = 1; $hop <= IT_TS_HOPS && $frontier !== []; $hop++) {
        $next = [];
        foreach ($frontier as $rel) {
            $node = $ctx['reach']['ts'][$rel];
            foreach ($importers[$rel] ?? [] as $edge) {
                if (it_ts_types_only($ctx, $edge, $rel)) {
                    $typeOnly[$rel] = ($typeOnly[$rel] ?? 0) + 1;
                    continue; // only types cross: tsc checks it, no test runs it
                }
                if ($node['hop'] === 0 && $node['symbols'] !== null && $edge['names'] !== null
                    && array_intersect($edge['names'], $node['symbols']) === []) {
                    continue;
                }
                $approx = (bool) ($node['approx'] ?? false);
                if (it_is_test('bcc-frontend', $edge['from'])) {
                    it_candidate($ctx, 'bcc-frontend', $edge['from'], 'map',
                        "imports {$rel}" . ($node['hop'] > 0 ? " (hop {$hop}: {$node['why']})" : " (hop {$hop}; {$node['why']})"),
                        "bcc-frontend:{$edge['from']}:{$edge['line']}",
                        ['hop' => $hop, 'approx' => $approx, 'change' => (bool) ($node['change'] ?? false)]);
                    continue;
                }
                $seen = $ctx['reach']['ts'][$edge['from']] ?? null;
                if ($seen === null) {
                    $ctx['reach']['ts'][$edge['from']] = ['why' => "imports {$rel} at {$edge['from']}:{$edge['line']}",
                        'hop' => $hop, 'symbols' => null, 'via' => $rel, 'approx' => $approx];
                    $next[] = $edge['from'];
                } elseif ($seen['hop'] === $hop && ($seen['approx'] ?? false) && !$approx) {
                    // Reached at the same hop by a firm way in too.
                    $ctx['reach']['ts'][$edge['from']]['approx'] = false;
                    $ctx['reach']['ts'][$edge['from']]['why'] = "imports {$rel} at {$edge['from']}:{$edge['line']}";
                    $ctx['reach']['ts'][$edge['from']]['via'] = $rel;
                }
            }
        }
        $frontier = $next;
    }
    foreach ($typeOnly as $rel => $count) {
        $ctx['unresolved'][] = ['kind' => 'ts-type-only', 'subject' => "bcc-frontend:{$rel}",
            'detail' => "{$count} importer(s) import only its types (`import type`, or names it exports only as types): not followed (tsc checks them; vitest does not run types)"];
    }
    foreach ($frontier as $rel) {
        // Tests one hop past the cap are still candidates (indirect); only
        // non-test importers stop here.
        foreach ($importers[$rel] ?? [] as $edge) {
            if (!it_ts_types_only($ctx, $edge, $rel) && it_is_test('bcc-frontend', $edge['from'])) {
                it_candidate($ctx, 'bcc-frontend', $edge['from'], 'map',
                    "imports {$rel} (hop " . (IT_TS_HOPS + 1) . ": {$ctx['reach']['ts'][$rel]['why']})",
                    "bcc-frontend:{$edge['from']}:{$edge['line']}",
                    ['hop' => IT_TS_HOPS + 1, 'approx' => (bool) ($ctx['reach']['ts'][$rel]['approx'] ?? false)]);
            }
        }
        $further = array_filter($importers[$rel] ?? [], static fn ($e) => !it_is_test('bcc-frontend', $e['from']) && !it_ts_types_only($ctx, $e, $rel));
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
/**
 * $ev, the evidence behind the reason: `hop` (TS import or mock distance),
 * `approx` (reached through an approximate instance call), `change` (the
 * matched item is the change itself, not something reached from it),
 * `named` (the matched text is a hook or method name, so its use in code
 * is a reference: `do_action('x')`, `new ReflectionMethod(C::class, 'm')`).
 *
 * @param array<string, mixed> $ctx
 * @param array{hop?: ?int, approx?: bool, change?: bool, named?: bool} $ev
 */
function it_candidate(array &$ctx, string $repo, string $rel, string $source, string $text, string $at, array $ev = []): void
{
    $key = "{$repo}:{$rel}";
    $ctx['candidates'][$key] ??= ['repo' => $repo, 'rel' => $rel, 'reasons' => []];
    $ev = ['hop' => $ev['hop'] ?? null, 'approx' => (bool) ($ev['approx'] ?? false),
        'change' => (bool) ($ev['change'] ?? false), 'named' => (bool) ($ev['named'] ?? false)];
    foreach ($ctx['candidates'][$key]['reasons'] as $i => $r) {
        if ($r['text'] === $text && $r['at'] === $at) {
            $ctx['candidates'][$key]['reasons'][$i]['approx'] = $r['approx'] && $ev['approx'];
            $ctx['candidates'][$key]['reasons'][$i]['change'] = $r['change'] || $ev['change'];
            return;
        }
    }
    $ctx['candidates'][$key]['reasons'][] = ['source' => $source, 'text' => $text, 'at' => $at] + $ev;
}

/** Tiers, strongest first. */
const IT_TIERS = ['run-now', 'worth-running', 'indirect'];

/**
 * - 'run-now': the test names the change itself: references a changed
 *   class, method or function (an instance call by the method's name counts,
 *   in a test that references its class), imports or mocks a changed module,
 *   loads a copied contract fixture of a changed route, source-scans a
 *   changed file, or names a changed hook or method in code (a reflection
 *   string, a callable); or it is a changed test.
 * - 'worth-running': first-hop importers and callers: references a handler
 *   or listener the change reaches, imports a module within 2 hops, mocks a
 *   direct importer, loads a fixture of a reached route, source-scans a
 *   reached file.
 * - 'indirect' (CI covers it): a TS import at hop 3 or 4, a mock further
 *   out, a text-only mention, an approximate instance call, or anything
 *   reached through one.
 *
 * @param array{source: string, hop: ?int, approx: bool, change: bool, named: bool} $reason
 */
function it_tier(array $reason): string
{
    if ($reason['approx']) {
        return 'indirect';
    }
    $hop = $reason['hop'];
    switch ($reason['source']) {
        case 'map':
            if ($hop === null) {
                return $reason['change'] ? 'run-now' : 'worth-running';
            }
            return $hop === 1 && $reason['change'] ? 'run-now' : ($hop <= 2 ? 'worth-running' : 'indirect');
        case 'mock':
            return $hop === 0 && $reason['change'] ? 'run-now' : ($hop <= 1 ? 'worth-running' : 'indirect');
        case 'fixture':
        case 'mention-path':
            return $reason['change'] ? 'run-now' : 'worth-running';
        case 'mention-text':
            return $reason['change'] && $reason['named'] ? 'run-now' : 'indirect';
        case 'map-approximate':
            // `->m()` of a changed method, in a test that references its
            // class: the usual way an instance method is called.
            return $reason['change'] ? 'run-now' : 'indirect';
    }
    return 'indirect';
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
        foreach (it_php_hits($f, $r['classes'], $r['methods'], $r['functions'], $r['consts'], $ctx['traits_of']) as $hit) {
            $item = $hit['item'] === null ? [] : ($r[$hit['item'][0]][$hit['item'][1]] ?? []);
            it_candidate($ctx, $f['repo'], $f['rel'], $hit['approximate'] ? 'map-approximate' : 'map',
                "references {$hit['what']}", "{$f['repo']}:{$f['rel']}:{$hit['line']}",
                ['approx' => (bool) ($item['approx'] ?? false), 'change' => (bool) ($item['change'] ?? false)]);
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
            $mock['target'] ??= ($ctx['deleted_ts'] ?? []) !== [] ? it_ts_resolve($rel, (string) $mock['spec'], $ctx['deleted_ts']) : null;
            if ($mock['target'] !== null && isset($ctx['reach']['ts'][$mock['target']])) {
                $node = $ctx['reach']['ts'][$mock['target']];
                it_candidate($ctx, 'bcc-frontend', $rel, 'mock',
                    "vi.mock(\"{$mock['spec']}\") of a reached module (hop {$node['hop']}: {$node['why']})",
                    "bcc-frontend:{$rel}:{$mock['line']}",
                    ['hop' => (int) $node['hop'], 'approx' => (bool) ($node['approx'] ?? false), 'change' => (bool) ($node['change'] ?? false)]);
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
 * Source 2: test files that mention a reached name as text. Terms:
 *   - PHP class short names (class-level reach), distinctive method names,
 *     and basenames of reached PHP files, searched in PHP tests;
 *   - basenames of reached TS modules up to hop 2, searched in frontend tests;
 *   - route paths with two or more literal segments, searched in both;
 *   - names of hooks a bcc plugin fires, searched in PHP tests.
 * A term must be distinctive: camelCase, or with `-`, `_`, `/`, `.` or a
 * digit. A lower-case word (`fixtures`, `search`) matches everything.
 * A code file is searched by its stem (`RightSidebar`); any other file by
 * its full name (`globals.css`). Each mention is labelled: a quoted path
 * (the test reads the file), a comment, or other text.
 *
 * @param array<string, mixed> $ctx
 */
function it_candidates_mentions(array &$ctx): void
{
    $terms = [];
    $skipped = [];
    // $named: 'hook' or 'method' when the term is a name whose use in code is a reference.
    $add = static function (string $term, string $why, bool $word, string $scope, bool $approx = false, bool $change = false, string $named = '')
        use (&$terms, &$skipped): void {
        $base = strtolower(preg_replace('/\.[A-Za-z0-9]+$/', '', $term) ?? $term);
        $distinctive = preg_match('/[A-Z]/', substr($term, 1)) === 1 || preg_match('/[-_\/.0-9]/', $term) === 1;
        if (strlen($term) < IT_MIN_TERM || in_array($base, IT_GENERIC, true) || !$distinctive) {
            $skipped[$term] = $why;
            return;
        }
        if (isset($terms[$term]) && $terms[$term]['scope'] !== $scope) {
            $terms[$term]['scope'] = 'both';
        }
        if (isset($terms[$term]) && $terms[$term]['approx'] && !$approx) {
            $terms[$term]['approx'] = false;
            $terms[$term]['why'] = $why;
        }
        if (isset($terms[$term]) && !$terms[$term]['change'] && $change) {
            $terms[$term]['change'] = true;
            $terms[$term]['approx'] = $approx;
            $terms[$term]['why'] = $why;
        }
        if (isset($terms[$term])) {
            $terms[$term]['named'] = $terms[$term]['named'] !== '' ? $terms[$term]['named'] : $named;
        }
        $terms[$term] ??= ['why' => $why, 'word' => $word, 'scope' => $scope, 'approx' => $approx, 'change' => $change, 'named' => $named];
    };
    foreach ($ctx['reach']['classes'] as $fqcn => $r) {
        $add(it_short($fqcn), "class {$fqcn}", true, 'php', false, (bool) ($r['change'] ?? false));
    }
    foreach ($ctx['reach']['methods'] as $mk => $r) {
        [, $meth] = explode('::', (string) $mk, 2);
        if (($r['leaf'] ?? false) === false && preg_match('/[A-Z]/', $meth) === 1) {
            $add($meth, "method {$mk}", true, 'php', false, (bool) ($r['change'] ?? false), 'method');
        }
    }
    foreach ($ctx['reach']['consts'] as $ck => $r) {
        [, $name] = explode('::', (string) $ck, 2);
        $add($name, "constant {$ck}", true, 'php', false, (bool) ($r['change'] ?? false), 'constant');
    }
    // A code file by its stem when that is distinctive (`RightSidebar`),
    // else by `dir/file.ext` (`components/listing.tsx`); any other file by
    // its full name (`globals.css`).
    $name = static function (string $path): string {
        if (preg_match('/\.(php|tsx?|jsx?|mjs)$/', $path) !== 1) {
            return basename($path);
        }
        $stem = (string) preg_replace('/\.[A-Za-z0-9]+$/', '', basename($path));
        if (preg_match('/[A-Z]/', substr($stem, 1)) === 1 || preg_match('/[-_0-9]/', $stem) === 1) {
            return $stem;
        }
        return basename(dirname($path)) . '/' . basename($path);
    };
    foreach ($ctx['reach']['files'] as $key => $r) {
        if (($r['mention'] ?? true) === true) {
            [$repo, $path] = explode(':', (string) $key, 2);
            $add($name($path), "file {$key}", true, $repo === 'bcc-frontend' ? 'ts' : 'php', (bool) ($r['approx'] ?? false),
                (bool) ($r['change'] ?? false));
        }
    }
    foreach ($ctx['reach']['ts'] as $rel => $r) {
        if ($r['hop'] <= 2) {
            $add($name((string) $rel), "module bcc-frontend:{$rel} (hop {$r['hop']})", true, 'ts', (bool) ($r['approx'] ?? false),
                $r['hop'] === 0 && (bool) ($r['change'] ?? false));
        }
    }
    foreach ($ctx['reach']['routes'] as $key => $rnode) {
        $path = (string) preg_replace('#^\S+ /[^/]+/[^/]+/#', '', (string) $key);
        $lit = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg[0] === ':') {
                break;
            }
            $lit[] = $seg;
        }
        if (count($lit) >= 2 || (count($lit) === 1 && preg_match('/[-_0-9]/', $lit[0]) === 1)) {
            $add(implode('/', $lit), "route {$key}", false, 'both', (bool) ($rnode['approx'] ?? false), (bool) ($rnode['change'] ?? false));
        } else {
            $skipped[$path] = "route {$key} (a single generic segment)";
        }
    }
    foreach ($ctx['reach']['hooks'] as $hook => $hnode) {
        if (($ctx['model']['hooks'][$hook]['fires'] ?? []) !== []) {
            $add((string) $hook, "hook {$hook}", true, 'php', (bool) ($hnode['approx'] ?? false), (bool) ($hnode['change'] ?? false), 'hook');
        } else {
            $skipped[(string) $hook] = "hook {$hook} (no bcc plugin fires it: a WordPress or PeepSo hook)";
        }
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
    $strength = ['comment' => 1, 'text' => 2, 'path' => 3];
    foreach ($tests as [$repo, $rel, $src]) {
        $stack = $repo === 'bcc-frontend' ? 'ts' : 'php';
        $srcLines = null;
        foreach ($terms as $term => $t) {
            if (($t['scope'] !== 'both' && $t['scope'] !== $stack) || stripos($src, $term) === false) {
                continue;
            }
            $srcLines ??= preg_split('/\R/', $src) ?: [];
            $re = $t['word'] ? '/(?<![A-Za-z0-9_])' . preg_quote((string) $term, '/') . '(?![A-Za-z0-9_])/' : '/' . preg_quote((string) $term, '/') . '/';
            // Every matching line counts, and the strongest label wins: a
            // docblock naming the file above a source scan of it is a scan.
            $best = null;
            foreach ($srcLines as $idx => $line) {
                // Import and mock lines are sources 1 and 3, not text mentions.
                if (preg_match($re, $line) !== 1
                    || ($repo === 'bcc-frontend' && preg_match('/^\s*(import\b|export\b.*\bfrom\b|vi\.(do)?mock\(|\}\s*from\b)/', $line) === 1)
                    || ($repo !== 'bcc-frontend' && preg_match('/^\s*use\s+[A-Za-z\\\\]/', $line) === 1)) {
                    continue;
                }
                $label = it_mention_label($line, (string) $term);
                if ($best === null || $strength[$label] > $strength[$best[0]]) {
                    $best = [$label, $idx + 1];
                    if ($label === 'path') {
                        break;
                    }
                }
            }
            if ($best === null) {
                continue;
            }
            [$label, $lineNo] = $best;
            it_candidate($ctx, $repo, $rel, "mention-{$label}", "mentions \"{$term}\" ({$t['why']}): " . [
                'path' => 'source scan, a quoted path to the file',
                'comment' => 'in a comment only',
                'text' => $t['named'] !== '' ? "names the {$t['named']} in code" : 'text mention',
            ][$label], "{$repo}:{$rel}:{$lineNo}", ['approx' => $t['approx'], 'change' => $t['change'], 'named' => $t['named'] !== '']);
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
                "{$lrepo}:{$lrel}:{$line}", ['approx' => (bool) ($ctx['reach']['routes'][$key]['approx'] ?? false),
                'change' => (bool) ($ctx['reach']['routes'][$key]['change'] ?? false)]);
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
 * @return array<string, list<array{script: string, dirs: list<string>, config: string, bootstrap: ?string}>>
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
            $boot = preg_match('/\bbootstrap="([^"]+)"/', $xml, $bm) === 1 ? (string) preg_replace('#^\./#', '', $bm[1]) : null;
            $out[$repo][] = ['script' => (string) $script, 'dirs' => array_map(static fn ($d) => rtrim($d, '/') . '/', $dm[1]),
                'config' => $config, 'bootstrap' => $boot];
        }
    }
    return $out;
}

/**
 * The class a `--filter` must name for a PHP test file: the one named like
 * the file (PHPUnit's own rule), else the last one ending in `Test`, else
 * the file's basename. Test files often declare stub classes first.
 *
 * @param array<string, mixed> $f
 */
function it_test_class(array $f): string
{
    $base = basename((string) $f['rel'], '.php');
    $suffixed = null;
    foreach ($f['classes'] as $c) {
        $name = (string) ($c['name'] ?? '');
        if (strcasecmp($name, $base) === 0) {
            return $name;
        }
        if (substr($name, -4) === 'Test') {
            $suffixed = $name;
        }
    }
    return $suffixed ?? $base;
}

/**
 * @param array<string, mixed> $ctx
 * @return array<string, mixed>
 */
function it_report(array $ctx): array
{
    $suites = it_php_suites($ctx['repos']);
    $rank = ['map' => 0, 'mock' => 1, 'fixture' => 2, 'mention-path' => 3, 'map-approximate' => 4, 'mention-text' => 5, 'mention-comment' => 6];
    $tierRank = array_flip(IT_TIERS);
    $byRepo = [];
    $weak = [];
    $testClass = [];
    foreach ($ctx['php'] as $f) {
        if ($f['test']) {
            $testClass["{$f['repo']}:{$f['rel']}"] = it_test_class($f);
        }
    }
    foreach ($ctx['candidates'] as $key => $c) {
        // The same reason on several lines is one reason with its lines.
        $merged = [];
        foreach ($c['reasons'] as $r) {
            $k = $r['source'] . "\0" . $r['text'] . "\0" . ($r['approx'] ? 'a' : '') . ($r['change'] ? 'c' : '');
            if (isset($merged[$k])) {
                $merged[$k]['also'][] = (string) preg_replace('/^.*:(\d+)$/', '$1', $r['at']);
            } else {
                $merged[$k] = $r + ['also' => []];
            }
        }
        $c['reasons'] = array_values($merged);
        foreach ($c['reasons'] as $i => $r) {
            $c['reasons'][$i]['tier'] = it_tier($r);
        }
        usort($c['reasons'], static fn ($a, $b) => [$tierRank[$a['tier']], $rank[$a['source']] ?? 9]
            <=> [$tierRank[$b['tier']], $rank[$b['source']] ?? 9]);
        $c['strongest'] = $c['reasons'][0]['source'];
        $c['tier'] = $c['reasons'][0]['tier'];
        if ($c['strongest'] === 'mention-comment') {
            // Named in a comment and nothing else: shown, not a candidate.
            $weak[] = ['test' => $key, 'reason' => $c['reasons'][0]['text'], 'at' => $c['reasons'][0]['at']];
            continue;
        }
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
        usort($list, static fn ($a, $b) => [$tierRank[$a['tier']], ($rank[$a['strongest']] ?? 9), $a['rel']]
            <=> [$tierRank[$b['tier']], ($rank[$b['strongest']] ?? 9), $b['rel']]);
        // Cumulative scopes, one command per suite each: run-now; run-now
        // plus worth-running; all. A scope equal to the one before is left out.
        $counts = array_fill_keys(IT_TIERS, 0);
        foreach ($list as $c) {
            $counts[$c['tier']]++;
        }
        $scopes = [];
        $upTo = [];
        foreach (['run-now' => ['run-now'], 'worth-running' => ['run-now', 'worth-running'], 'all' => IT_TIERS] as $scope => $tiers) {
            $set = array_values(array_filter($list, static fn ($c) => in_array($c['tier'], $tiers, true)));
            if ($set !== [] && count($set) !== count($upTo)) {
                $scopes[$scope] = $set;
                $upTo = $set;
            }
        }
        $commands = [];
        $lastBySuite = [];
        foreach ($scopes as $scope => $set) {
            if ($repo === 'bcc-frontend') {
                $commands[] = ['suite' => 'vitest', 'scope' => $scope, 'count' => count($set),
                    'command' => 'npm test -- ' . implode(' ', array_column($set, 'rel')), 'note' => null];
                continue;
            }
            $bySuite = [];
            foreach ($set as $c) {
                if ($c['suite'] !== null) {
                    $bySuite[$c['suite']][] = $c['class'] ?? basename($c['rel'], '.php');
                }
            }
            foreach ($bySuite as $suite => $classes) {
                $classes = array_values(array_unique($classes));
                if (($lastBySuite[$suite] ?? null) === $classes) {
                    continue; // this suite gains nothing in the wider scope
                }
                $lastBySuite[$suite] = $classes;
                $commands[] = ['suite' => $suite, 'scope' => $scope, 'count' => count($classes),
                    'command' => "composer {$suite} -- --filter '" . implode('|', $classes) . "'",
                    'note' => strpos($suite, 'integration') !== false
                        ? 'needs the throwaway MySQL database and the PHPRC php.ini (gmp, pdo_sqlite, pdo_mysql) from docs/ai/CONVENTIONS.md §7' : null];
            }
        }
        $groups[] = ['repo' => $repo, 'tests' => $list, 'tiers' => $counts, 'commands' => $commands];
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
    usort($weak, static fn ($a, $b) => strcmp($a['test'], $b['test']));
    return ['targets' => $ctx['targets'], 'notes' => $ctx['target_notes'] ?? [], 'groups' => $groups, 'weak' => $weak, 'fixtures' => $ctx['fixtures'],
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
        $ts[] = ['module' => $rel, 'hop' => $node['hop'], 'why' => $node['why'], 'approx' => (bool) ($node['approx'] ?? false),
            'change' => (bool) ($node['change'] ?? false)];
    }
    usort($ts, static fn ($a, $b) => [$a['hop'], $a['module']] <=> [$b['hop'], $b['module']]);
    $flat = static fn (array $set): array => array_map(static fn ($k, $v) => ['item' => (string) $k, 'why' => $v['why'],
        'approx' => (bool) ($v['approx'] ?? false), 'change' => (bool) ($v['change'] ?? false)], array_keys($set), $set);
    return ['php_classes' => $flat($r['classes']), 'php_methods' => $flat($r['methods']), 'php_constants' => $flat($r['consts']),
        'php_functions' => $flat($r['functions']),
        'routes' => $flat($r['routes']), 'hooks' => $flat($r['hooks']), 'ts_modules' => $ts];
}

/**
 * @param array<string, mixed> $rep
 * @return list<string>
 */
function it_text(array $rep): array
{
    $lines = ['Candidate tests for: ' . implode(', ', array_column($rep['targets'], 'target')), $rep['note']];
    foreach ($rep['notes'] as $note) {
        $lines[] = "  note: {$note}";
    }
    $lines[] = '';
    $r = $rep['reached'];
    $lines[] = sprintf('Reached: %d PHP class(es), %d method(s), %d constant(s), %d function(s), %d route(s), %d hook(s), %d TS module(s)',
        count($r['php_classes']), count($r['php_methods']), count($r['php_constants']), count($r['php_functions']), count($r['routes']),
        count($r['hooks']), count($r['ts_modules']));
    foreach ($r['routes'] as $x) {
        $lines[] = "  route  {$x['item']}  <- {$x['why']}" . ($x['approx'] ? ' [approximate]' : '') . ($x['change'] ? ' [changed]' : '');
    }
    foreach ($r['hooks'] as $x) {
        $lines[] = "  hook   {$x['item']}  <- {$x['why']}" . ($x['approx'] ? ' [approximate]' : '') . ($x['change'] ? ' [changed]' : '');
    }
    foreach ($r['ts_modules'] as $x) {
        $lines[] = "  ts     {$x['module']} (hop {$x['hop']})  <- {$x['why']}" . ($x['approx'] ? ' [approximate]' : '') . ($x['change'] ? ' [changed]' : '');
    }
    $lines[] = '';
    if ($rep['groups'] === []) {
        $lines[] = 'No candidate tests found.';
    }
    if ($rep['groups'] !== []) {
        $lines[] = 'run-now: names the change itself (a changed class, method, constant, function, module or hook; a fixture of a changed route; a source scan of a changed file).';
        $lines[] = 'worth-running: first-hop importers and callers (a reached handler or listener, a module within 2 hops, a fixture or source scan of a reached item).';
        $lines[] = 'indirect: CI covers it (a TS import at hop 3-4, a mock further out, a text-only mention, an approximate instance call).';
        $lines[] = '';
    }
    foreach ($rep['groups'] as $g) {
        $n = count($g['tests']);
        $lines[] = "{$g['repo']} ({$n} test" . ($n === 1 ? '' : 's') . ': '
            . implode(', ', array_map(static fn ($t, $k) => "{$k} {$t}", array_keys($g['tiers']), $g['tiers'])) . ')';
        foreach ($g['tests'] as $t) {
            $lines[] = '  ' . str_pad($t['tier'], 14) . $t['rel']
                . ($t['repo'] === 'bcc-frontend' ? '' : '  [' . ($t['suite'] !== null ? "composer {$t['suite']}" : 'in no PHPUnit suite') . ']');
            foreach ($t['reasons'] as $reason) {
                $also = $reason['also'] === [] ? '' : ', also line' . (count($reason['also']) === 1 ? ' ' : 's ')
                    . implode(', ', array_slice($reason['also'], 0, 6)) . (count($reason['also']) > 6 ? ', ...' : '');
                $lines[] = "    - [{$reason['source']}] {$reason['text']}" . ($reason['approx'] ? ' [reached through an approximate instance call]' : '')
                    . "  ({$reason['at']}{$also})";
            }
        }
        foreach ($g['commands'] as $c) {
            $label = ['run-now' => 'run-now', 'worth-running' => 'run-now + worth-running', 'all' => 'all'][$c['scope']];
            $lines[] = "  run {$label} ({$g['repo']} root, {$c['suite']}, {$c['count']}): {$c['command']}" . ($c['note'] !== null ? "\n      {$c['note']}" : '');
        }
        $lines[] = '';
    }
    if ($rep['weak'] !== []) {
        $lines[] = 'Named only in a comment (shown for completeness; not candidates, no command): ' . count($rep['weak']);
        foreach ($rep['weak'] as $w) {
            $lines[] = "  {$w['test']}  ({$w['at']}: {$w['reason']})";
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
