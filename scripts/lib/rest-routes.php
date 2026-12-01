<?php
/**
 * Shared REST-route parsers for the umbrella scripts.
 *
 * Used by:
 *   - scripts/contract-parity-guard.php  contract §4 vs register_rest_route() parity
 *   - scripts/impact/bcc-impact.php      the on-request impact map
 *
 * Moved unchanged from contract-parity-guard.php, so the impact map reads
 * routes exactly the way the guard compares them. The guard depends on every
 * function here: keep scripts/tests/guards-fail-closed.test.sh green.
 *
 * Additions for the impact map, which the guard does not read:
 *   - each route config also carries `callback` and `permission_callback`
 *     (source text, whitespace collapsed) and `line`;
 *   - each route carries `class`, the class declared above the call site;
 *   - the file walkers take an optional $skipDotDirs flag. It defaults to
 *     false, so the guard walks exactly the same files as before.
 */

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| CONTRACT PARSER — extract declared endpoints from api-contract-v1.md
|--------------------------------------------------------------------------
| Endpoint declarations look like:
|   #### `GET /bcc/v1/auth/wallet-nonce`
|   #### `POST /bcc/v1/wallets/{id}`
|   #### `GET /bcc/v1/users/:handle`
|   #### `GET /bcc/v1/users/mention-search` (v1.5)      ← suffix tolerated
|
| Path params come in two styles: `{name}` and `:name`. Both are normalized
| to `:name` for comparison.
*/

/**
 * @return list<array{method: string, path: string, raw: string, lineno: int}>
 */
function parse_contract_endpoints(string $path): array {
    $contents = (string) file_get_contents($path);
    $lines    = explode("\n", $contents);
    $found    = [];

    // Match: #### `METHOD /path` (path may contain `{x}`, `:x`, or literal segments)
    // The trailing backtick must close before optional descriptive text (e.g. "(v1.5)").
    //
    // An optional section-label may precede the backtick — the §J.* endpoints are
    // headed `#### §J.5 \`GET /bcc/v1/me/reliability\``. The `(?:[^`]*\s+)?` group
    // consumes such a label (anything up to the opening backtick) so those headers
    // are recognized as real documentation, not false-flagged as undocumented.
    $pattern = '/^####\s+(?:[^`]*\s+)?`(GET|POST|PUT|PATCH|DELETE)\s+(\/\S+?)`/';

    // A header may document several verbs. Once METHOD+path matching became
    // strict, reading only the first one turned these into false
    // "undocumented" findings:
    //   #### `POST /bcc/v1/feed/:id/stoke` · `DELETE /bcc/v1/feed/:id/stoke`
    //   #### `GET /bcc/v1/me/profile-prefs` and `PATCH`
    // So after the leading `METHOD /path`, every further backticked token on
    // the line is read too. A `METHOD /path` token adds that pair. A bare
    // `METHOD` token inherits the path of the nearest preceding token.
    $tokenPattern = '/`(GET|POST|PUT|PATCH|DELETE)(?:\s+(\/\S+?))?`/';

    foreach ($lines as $idx => $line) {
        if (preg_match($pattern, $line) !== 1) {
            continue;
        }
        preg_match_all($tokenPattern, $line, $tokens, PREG_SET_ORDER);
        $lastRaw = null;
        foreach ($tokens as $tok) {
            $rawPath = isset($tok[2]) && $tok[2] !== '' ? $tok[2] : $lastRaw;
            if ($rawPath === null) {
                continue;
            }
            $lastRaw = $rawPath;
            $found[] = [
                'method' => strtoupper($tok[1]),
                'path'   => normalize_path($rawPath),
                'raw'    => $rawPath,
                'lineno' => $idx + 1,
            ];
        }
    }
    return $found;
}

/**
 * Normalize a path to canonical comparison form. Both contract styles
 * ({name} and :name) and the code's regex form (?P<name>regex) collapse
 * to `:name`.
 */
function normalize_path(string $path): string {
    // (?P<name>regex) → :name
    $out = preg_replace('/\(\?P<([A-Za-z_][A-Za-z0-9_]*)>[^)]*\)/', ':$1', $path);
    // {name} → :name
    $out = preg_replace('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', ':$1', (string) $out);
    // Trim trailing slash so "/foo/" and "/foo" match.
    return rtrim((string) $out, '/');
}

/*
|--------------------------------------------------------------------------
| CODE PARSER — extract register_rest_route() calls from PHP
|--------------------------------------------------------------------------
| Token-walk to find:
|   register_rest_route('namespace', '/path', [...])
|   register_rest_route(self::NAMESPACE, self::ROUTE, [...])
|   register_rest_route(self::NS, '/users/(?P<slug>' . OtherClass::HANDLE_PATTERN . ')/groups', [...])
|
| Class constants in the same file are resolved via a same-file
| `const NAME = '...'` lookup. Cross-file class constants (`OtherClass::CONST`)
| are resolved via a one-pass-walk-of-all-files map built up front.
| Anything still unresolved emits a warning.
*/

/**
 * Yield every in-scope PHP file under `$pluginRoots`, skipping vendored
 * dependencies. Shared by parse_php_routes() and
 * collect_all_class_constants() so both walk exactly the same file set.
 *
 * $skipDotDirs (impact map only) also skips directories whose name starts
 * with a dot. A local plugin checkout can hold PHP files under `.git/`
 * (e.g. PHPStan caches of nested worktrees), which are not plugin code.
 *
 * @param list<string> $pluginRoots
 * @return iterable<string>
 */
function iterate_plugin_php_files(array $pluginRoots, bool $skipDotDirs = false): iterable {
    foreach ($pluginRoots as $root) {
        if (!is_dir($root)) {
            continue;
        }
        $iter = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
                static function ($current) use ($skipDotDirs) {
                    if ($skipDotDirs && $current->isDir() && strpos((string) $current->getFilename(), '.') === 0) {
                        return false;
                    }
                    $path = (string) $current->getPathname();
                    if (strpos($path, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR) !== false) {
                        return false;
                    }
                    if (strpos($path, DIRECTORY_SEPARATOR . 'node_modules' . DIRECTORY_SEPARATOR) !== false) {
                        return false;
                    }
                    // Test code is never a production route surface. Test
                    // stubs may even *define* a fake register_rest_route()
                    // (fake-at-FQN), which would otherwise register as an
                    // unresolvable "site." Only real endpoints ship routes.
                    if (strpos($path, DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR) !== false) {
                        return false;
                    }
                    return true;
                }
            )
        );
        foreach ($iter as $f) {
            $fpath = (string) $f->getPathname();
            if (substr($fpath, -4) !== '.php') {
                continue;
            }
            yield $fpath;
        }
    }
}

/**
 * @param list<string> $pluginRoots
 * @param array<string, array<string, string>> $crossFileConstants  ClassName => [CONST => value]
 * @return list<array{file: string, lineno: int, namespace: string, path: string, methods: list<string>, unresolved: bool}>
 */
function parse_php_routes(array $pluginRoots, array $crossFileConstants, bool $skipDotDirs = false): array {
    $routes = [];
    foreach (iterate_plugin_php_files($pluginRoots, $skipDotDirs) as $fpath) {
        foreach (extract_routes_from_file($fpath, $crossFileConstants) as $r) {
            $routes[] = $r;
        }
    }
    return $routes;
}

/**
 * One-pass walk of every plugin PHP file collecting `ClassName::CONST = 'literal'`
 * declarations. Used to resolve cross-file constant references in
 * `register_rest_route()` paths (e.g. `OtherEndpoint::HANDLE_PATTERN`).
 *
 * @param list<string> $pluginRoots
 * @return array<string, array<string, string>>  ClassName => [CONST => value]
 */
function collect_all_class_constants(array $pluginRoots, bool $skipDotDirs = false): array {
    $map = [];
    foreach (iterate_plugin_php_files($pluginRoots, $skipDotDirs) as $fpath) {
        foreach (extract_class_constants_from_file($fpath) as $className => $constMap) {
            if (!isset($map[$className])) {
                $map[$className] = [];
            }
            // Last writer wins on duplicate ClassName across files; rare in
            // practice (different namespaces would normally use different
            // short names too).
            foreach ($constMap as $name => $value) {
                $map[$className][$name] = $value;
            }
        }
    }
    return $map;
}

/**
 * Extract `ClassName => [CONST => value]` from a single file. Tracks
 * class scope via brace counting after the `class X` declaration, so
 * top-level `const` statements outside classes (rare) are ignored.
 *
 * @return array<string, array<string, string>>
 */
function extract_class_constants_from_file(string $fpath): array {
    $src = (string) file_get_contents($fpath);
    if (strpos($src, 'class ') === false) {
        return [];
    }
    $tokens = token_get_all($src);
    $n = count($tokens);

    $identifierTokens = [
        T_STRING, T_NAMESPACE, T_CLASS, T_INTERFACE, T_TRAIT, T_FUNCTION,
        T_PRINT, T_ECHO, T_LIST, T_ARRAY,
    ];

    $result = [];
    $i = 0;
    while ($i < $n) {
        $t = $tokens[$i];
        if (is_array($t) && $t[0] === T_CLASS) {
            // Class declaration: T_CLASS, ws, T_STRING (name), ..., {
            $j = skip_ws($tokens, $i + 1, $n);
            if ($j >= $n || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
                $i++;
                continue;
            }
            $className = $tokens[$j][1];
            // Find the opening brace of the class body.
            $k = $j + 1;
            while ($k < $n && $tokens[$k] !== '{') {
                $k++;
            }
            if ($k >= $n) {
                $i++;
                continue;
            }
            // Walk class body, collecting depth-1 const declarations.
            $depth = 1;
            $k++;
            while ($k < $n && $depth > 0) {
                $tt = $tokens[$k];
                if ($tt === '{') {
                    $depth++;
                } elseif ($tt === '}') {
                    $depth--;
                } elseif (is_array($tt) && $tt[0] === T_CONST && $depth === 1) {
                    $m = skip_ws($tokens, $k + 1, $n);
                    if ($m < $n && is_array($tokens[$m]) && in_array($tokens[$m][0], $identifierTokens, true)) {
                        $constName = $tokens[$m][1];
                        $p = skip_ws($tokens, $m + 1, $n);
                        if ($p < $n && $tokens[$p] === '=') {
                            $q = skip_ws($tokens, $p + 1, $n);
                            if ($q < $n && is_array($tokens[$q]) && $tokens[$q][0] === T_CONSTANT_ENCAPSED_STRING) {
                                $result[$className][$constName] = trim($tokens[$q][1], "'\"");
                            }
                        }
                    }
                }
                $k++;
            }
            $i = $k;
            continue;
        }
        $i++;
    }
    return $result;
}

/**
 * @param array<string, array<string, string>> $crossFileConstants
 * @return list<array{file: string, lineno: int, namespace: string, path: string, methods: list<string>, unresolved: bool}>
 */
function extract_routes_from_file(string $fpath, array $crossFileConstants): array {
    $src = (string) file_get_contents($fpath);
    if (strpos($src, 'register_rest_route') === false) {
        return [];
    }

    $tokens = token_get_all($src);
    $constants = same_file_string_constants($tokens);

    $found = [];
    $n = count($tokens);
    $i = 0;
    // Impact map only (the guard never reads `class`): the named class whose
    // body encloses the call site, or null outside any class body.
    $class = null;
    $pendingClass = null;
    $classDepth = null;
    $depth = 0;
    while ($i < $n) {
        $t = $tokens[$i];
        if (is_array($t) && $t[0] === T_CLASS) {
            $c = skip_ws($tokens, $i + 1, $n);
            if ($c < $n && is_array($tokens[$c]) && $tokens[$c][0] === T_STRING) {
                $pendingClass = $tokens[$c][1];
            }
        }
        if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            if ($pendingClass !== null && $t === '{') {
                $class = $pendingClass;
                $classDepth = $depth;
                $pendingClass = null;
            }
        } elseif ($t === '}') {
            if ($classDepth !== null && $depth === $classDepth) {
                $class = null;
                $classDepth = null;
            }
            $depth--;
        }
        if (is_array($t) && $t[0] === T_STRING && $t[1] === 'register_rest_route') {
            $j = skip_ws($tokens, $i + 1, $n);
            if ($j < $n && $tokens[$j] === '(') {
                $args = parse_call_args($tokens, $j + 1, $n);
                if (count($args) >= 2) {
                    $namespace = resolve_string_arg($args[0], $constants, $crossFileConstants);
                    $path      = resolve_string_arg($args[1], $constants, $crossFileConstants);
                    // '*' ONLY when the third argument is genuinely absent.
                    // A present argument whose methods can't be read is
                    // unresolved, never a wildcard.
                    $configs = isset($args[2])
                        ? resolve_methods_arg($args[2], $constants, $crossFileConstants)
                        : [['methods' => ['*'], 'triple' => false]];
                    $methods = [];
                    foreach ($configs ?? [] as $c) {
                        foreach ($c['methods'] as $m) {
                            $methods[] = $m;
                        }
                    }
                    $unresolved = ($namespace === null) || ($path === null) || ($configs === null);
                    $found[] = [
                        'file'       => $fpath,
                        'lineno'     => is_array($t) ? (int) $t[2] : 0,
                        'namespace'  => (string) ($namespace ?? '?'),
                        'path'       => (string) ($path ?? '?'),
                        'methods'    => array_values(array_unique($methods)),
                        'configs'    => $configs ?? [],
                        'methods_unresolved' => $configs === null,
                        'unresolved' => $unresolved,
                        'class'      => $class,
                    ];
                }
            }
        }
        $i++;
    }
    return $found;
}

function skip_ws(array $tokens, int $i, int $n): int {
    while ($i < $n && is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
        $i++;
    }
    return $i;
}

/**
 * Parse comma-separated argument expressions inside (...). Returns each
 * arg as a sub-array of tokens (whitespace/comments preserved within;
 * caller decides how to interpret).
 *
 * @return list<list<mixed>>
 */
function parse_call_args(array $tokens, int $i, int $n): array {
    $args = [];
    $current = [];
    $depth = 1; // we've consumed the opening (
    while ($i < $n && $depth > 0) {
        $t = $tokens[$i];
        if ($t === '(' || $t === '[' || $t === '{') {
            $depth++;
            $current[] = $t;
        } elseif ($t === ')' || $t === ']' || $t === '}') {
            $depth--;
            if ($depth === 0) {
                if ($current !== []) {
                    $args[] = $current;
                }
                return $args;
            }
            $current[] = $t;
        } elseif ($depth === 1 && $t === ',') {
            $args[] = $current;
            $current = [];
        } else {
            $current[] = $t;
        }
        $i++;
    }
    return $args;
}

/**
 * Walk tokens once to extract `const NAME = 'literal';` and
 * `private/public/protected const NAME = 'literal';` declarations.
 *
 * @return array<string, string>
 */
function same_file_string_constants(array $tokens): array {
    // Constant names can be PHP reserved words (e.g. `NAMESPACE`), in
    // which case the tokenizer returns T_NAMESPACE / T_CLASS / etc.
    // instead of T_STRING. Treat any of these as a valid identifier.
    $identifierTokens = [
        T_STRING, T_NAMESPACE, T_CLASS, T_INTERFACE, T_TRAIT, T_FUNCTION,
        T_PRINT, T_ECHO, T_LIST, T_ARRAY,
    ];

    $consts = [];
    $n = count($tokens);
    $i = 0;
    while ($i < $n) {
        $t = $tokens[$i];
        if (is_array($t) && $t[0] === T_CONST) {
            // const NAME = 'value';
            $j = skip_ws($tokens, $i + 1, $n);
            if ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], $identifierTokens, true)) {
                $name = $tokens[$j][1];
                $k = skip_ws($tokens, $j + 1, $n);
                if ($k < $n && $tokens[$k] === '=') {
                    $m = skip_ws($tokens, $k + 1, $n);
                    if ($m < $n && is_array($tokens[$m]) && $tokens[$m][0] === T_CONSTANT_ENCAPSED_STRING) {
                        $consts[$name] = trim($tokens[$m][1], "'\"");
                    }
                }
            }
        }
        $i++;
    }
    return $consts;
}

/**
 * Resolve an argument expression to a string, handling:
 *   - 'literal'
 *   - self::CONST       (same-file constant)
 *   - OtherClass::CONST (cross-file class constant, via $crossFileConstants)
 *   - 'a' . 'b' . self::CONST . OtherClass::CONST . 'c'  (concatenation)
 *
 * Returns null when any sub-part can't be resolved (e.g. a $variable
 * or a constant the parser couldn't find). Partial resolution is
 * intentionally NOT done — a half-resolved path is worse than an
 * honest "unresolved".
 *
 * @param list<mixed> $argTokens
 * @param array<string, string> $constants  same-file `const NAME = '...'` declarations
 * @param array<string, array<string, string>> $crossFileConstants  ClassName => [CONST => value]
 */
function resolve_string_arg(array $argTokens, array $constants, array $crossFileConstants = []): ?string {
    $parts      = [];
    $unresolved = false;
    $n          = count($argTokens);
    $i          = 0;

    while ($i < $n) {
        $t = $argTokens[$i];

        // Skip trivia.
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $i++;
            continue;
        }
        // Skip concatenation operator.
        if ($t === '.') {
            $i++;
            continue;
        }
        // String literal.
        if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
            $parts[] = trim($t[1], "'\"");
            $i++;
            continue;
        }
        // self / static / ClassName (followed by :: CONST).
        // T_STATIC is the token for `static`; T_STRING covers `self`,
        // class names, and most other identifiers; reserved-word constant
        // names like NAMESPACE come back as T_NAMESPACE etc.
        $identifierTokens = [
            T_STRING, T_NAMESPACE, T_CLASS, T_INTERFACE, T_TRAIT, T_FUNCTION,
            T_PRINT, T_ECHO, T_LIST, T_ARRAY, T_STATIC,
        ];
        if (is_array($t) && in_array($t[0], $identifierTokens, true)) {
            // Look ahead for ::IDENT.
            $j = $i + 1;
            while ($j < $n && is_array($argTokens[$j]) && in_array($argTokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $j++;
            }
            if ($j < $n && is_array($argTokens[$j]) && $argTokens[$j][0] === T_DOUBLE_COLON) {
                $k = $j + 1;
                while ($k < $n && is_array($argTokens[$k]) && in_array($argTokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $k++;
                }
                if ($k < $n && is_array($argTokens[$k]) && in_array($argTokens[$k][0], $identifierTokens, true)) {
                    $qualifier = $t[1];           // e.g. 'self', 'static', or a class name
                    $constName = $argTokens[$k][1];
                    $resolved  = null;

                    if ($qualifier === 'self' || $qualifier === 'static') {
                        // Same-file lookup.
                        $resolved = $constants[$constName] ?? null;
                    } else {
                        // Cross-file class lookup. Fall back to same-file
                        // if the explicit class match misses — covers the
                        // edge case where someone writes `ThisClass::FOO`
                        // referring to the current file's class.
                        $resolved = $crossFileConstants[$qualifier][$constName]
                            ?? $constants[$constName]
                            ?? null;
                    }

                    if ($resolved !== null) {
                        $parts[] = $resolved;
                    } else {
                        $unresolved = true;
                    }
                    $i = $k + 1;
                    continue;
                }
            }
            // Bare identifier not followed by :: — could itself be a const lookup.
            if (isset($constants[$t[1]])) {
                $parts[] = $constants[$t[1]];
            } else {
                $unresolved = true;
            }
            $i++;
            continue;
        }
        // Variable / function call / anything else — bail.
        if (is_array($t) && $t[0] === T_VARIABLE) {
            $unresolved = true;
            $i++;
            continue;
        }
        // Unknown token shape (e.g. `[`, `]`, `(` inside the arg) — bail.
        $unresolved = true;
        $i++;
    }

    if ($unresolved || $parts === []) {
        return null;
    }
    return implode('', $parts);
}

/**
 * Resolve the third register_rest_route() argument into its route configs.
 *
 * Returns one entry per `'methods' => …` occurrence, i.e. per route config,
 * with that config's method list and whether it is exactly the EDITABLE
 * triple {POST, PUT, PATCH}. A triple config has one handler, so
 * documenting any one of its verbs documents the config. The flag is
 * per-config: a separate POST config on the same path is NOT covered by
 * a sibling triple.
 *
 * Returns NULL (unresolved) when the argument is present but its methods
 * cannot be read: no `'methods'` key at all (a variable or helper-built
 * config), or any occurrence whose value the parser doesn't understand.
 * An unresolved method set must never degrade into a wildcard that
 * matches every documented verb.
 *
 * @param list<mixed> $argTokens
 * @param array<string, string> $constants
 * @param array<string, array<string, string>> $crossFileConstants
 * @return list<array{methods: list<string>, triple: bool, callback: ?string, permission_callback: ?string, line: int}>|null
 */
function resolve_methods_arg(array $argTokens, array $constants, array $crossFileConstants = []): ?array {
    $configs = [];
    // Walk the entire third-arg token stream collecting EVERY
    // `'methods' => XYZ` occurrence. Multi-config routes pass an array
    // of route configs each with their own `methods` key; a single-
    // config route has just one. Union the results.
    $tokenStream = $argTokens;
    $n = count($tokenStream);
    $i = 0;

    while ($i < $n) {
        $t = $tokenStream[$i];
        if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING && trim($t[1], "'\"") === 'methods') {
            // Skip whitespace + '=>' + collect value tokens.
            $j = $i + 1;
            while ($j < $n) {
                if (is_array($tokenStream[$j]) && in_array($tokenStream[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $j++;
                    continue;
                }
                if (is_array($tokenStream[$j]) && $tokenStream[$j][0] === T_DOUBLE_ARROW) {
                    $j++;
                    continue;
                }
                break;
            }
            // Collect value tokens until next comma at depth 0.
            $value = [];
            $depth = 0;
            while ($j < $n) {
                $tt = $tokenStream[$j];
                if ($tt === '[' || $tt === '(' || $tt === '{') $depth++;
                elseif ($tt === ']' || $tt === ')' || $tt === '}') { if ($depth === 0) break; $depth--; }
                elseif ($depth === 0 && $tt === ',') break;
                $value[] = $tt;
                $j++;
            }
            $occurrence = interpret_methods_value($value, $constants, $crossFileConstants);
            if ($occurrence === null) {
                return null;
            }
            $sorted = $occurrence;
            sort($sorted);
            // callback / permission_callback / line are read by the impact
            // map only; the guard compares `methods` and `triple`.
            $configs[] = [
                'methods' => $occurrence,
                'triple'  => $sorted === ['PATCH', 'POST', 'PUT'],
            ] + route_config_details($tokenStream, $i);
            $i = $j;
            continue;
        }
        $i++;
    }

    return $configs === [] ? null : $configs;
}

/**
 * Impact map only. For the route config whose `'methods'` key is at
 * $keyIndex: its `callback` and `permission_callback` as written, and the
 * line of that `'methods'` key. A key the config doesn't have is null.
 *
 * @param list<mixed> $tokens
 * @return array{callback: ?string, permission_callback: ?string, line: int}
 */
function route_config_details(array $tokens, int $keyIndex): array {
    $out = ['callback' => null, 'permission_callback' => null, 'line' => (int) $tokens[$keyIndex][2]];
    $isOpen = static function ($t): bool {
        return $t === '[' || $t === '(' || $t === '{'
            || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
    };
    $isClose = static function ($t): bool {
        return $t === ']' || $t === ')' || $t === '}';
    };

    // The config array holding the key: the nearest unclosed bracket to its left.
    $start = -1;
    $depth = 0;
    for ($k = $keyIndex - 1; $k >= 0; $k--) {
        if ($isClose($tokens[$k])) {
            $depth++;
        } elseif ($isOpen($tokens[$k])) {
            if ($depth === 0) {
                $start = $k;
                break;
            }
            $depth--;
        }
    }

    // Its own keys only (depth 0 inside it), never those of nested `args`.
    $n = count($tokens);
    $depth = 0;
    for ($k = $start + 1; $k < $n; $k++) {
        $t = $tokens[$k];
        if ($isOpen($t)) {
            $depth++;
            continue;
        }
        if ($isClose($t)) {
            if ($depth === 0) {
                break;
            }
            $depth--;
            continue;
        }
        if ($depth !== 0 || !is_array($t) || $t[0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }
        $key = trim($t[1], "'\"");
        $arrow = skip_ws($tokens, $k + 1, $n);
        if (($key !== 'callback' && $key !== 'permission_callback')
            || $arrow >= $n || !is_array($tokens[$arrow]) || $tokens[$arrow][0] !== T_DOUBLE_ARROW) {
            continue;
        }
        $value = [];
        $d = 0;
        for ($m = $arrow + 1; $m < $n; $m++) {
            $tt = $tokens[$m];
            if ($isOpen($tt)) {
                $d++;
            } elseif ($isClose($tt)) {
                if ($d === 0) {
                    break;
                }
                $d--;
            } elseif ($d === 0 && $tt === ',') {
                break;
            }
            $value[] = $tt;
        }
        $out[$key] = render_php_expression($value);
        $k = $m - 1;
    }
    return $out;
}

/**
 * Source text of an expression: comments dropped, whitespace collapsed, a
 * closure body elided to `{ ... }`, capped at 200 characters.
 *
 * @param list<mixed> $tokens
 */
function render_php_expression(array $tokens): string {
    $s = '';
    foreach ($tokens as $t) {
        if (is_array($t)) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                continue;
            }
            $s .= $t[0] === T_WHITESPACE ? ' ' : $t[1];
            continue;
        }
        if ($t === '{' && preg_match('/\b(?:function|fn)\b[^{]*$/', $s) === 1) {
            $s .= '{ ... }';
            break;
        }
        $s .= $t;
    }
    $s = trim((string) preg_replace('/\s+/', ' ', $s));
    return strlen($s) > 200 ? substr($s, 0, 197) . '...' : $s;
}

/**
 * Interpret the value side of `'methods' => XYZ`.
 *
 * Understands: a string literal ('GET' or 'POST, PUT, PATCH'), an array of
 * those, `WP_REST_Server::CONST` (with or without a leading backslash), and
 * a class constant (`self::X` / `static::X` from this file, `Other::X` from
 * the cross-file map) whose value is a method string.
 *
 * Returns NULL for anything else (a variable, a function call, an unknown
 * constant, an unrecognised verb, or nothing at all), so the caller can
 * mark the site unresolved instead of guessing.
 *
 * @param list<mixed> $tokens
 * @param array<string, string> $constants
 * @param array<string, array<string, string>> $crossFileConstants
 * @return list<string>|null
 */
function interpret_methods_value(array $tokens, array $constants = [], array $crossFileConstants = []): ?array {
    $verbs = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    $classTokens = [T_STRING, T_STATIC];
    if (defined('T_NAME_FULLY_QUALIFIED')) {
        $classTokens[] = T_NAME_FULLY_QUALIFIED;
        $classTokens[] = T_NAME_QUALIFIED;
    }

    $methods = [];
    $addLiteral = static function (string $literal) use (&$methods, $verbs): bool {
        foreach (explode(',', $literal) as $m) {
            $m = strtoupper(trim($m));
            if ($m === '') {
                continue;
            }
            if (!in_array($m, $verbs, true)) {
                return false;
            }
            $methods[] = $m;
        }
        return true;
    };

    $n = count($tokens);
    $i = 0;
    while ($i < $n) {
        $t = $tokens[$i];

        // Structural tokens of an array literal: [ ] ( ) , array
        if (in_array($t, ['[', ']', '(', ')', ','], true)
            || (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_ARRAY], true))) {
            $i++;
            continue;
        }

        if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
            if (!$addLiteral(trim($t[1], "'\""))) {
                return null;
            }
            $i++;
            continue;
        }

        // Qualifier :: CONST
        if (is_array($t) && in_array($t[0], $classTokens, true)) {
            $j = skip_ws($tokens, $i + 1, $n);
            $k = ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_DOUBLE_COLON)
                ? skip_ws($tokens, $j + 1, $n)
                : $n;
            if ($k >= $n || !is_array($tokens[$k]) || $tokens[$k][0] !== T_STRING) {
                return null;
            }
            $qualifier = ltrim($t[1], '\\');
            $constName = $tokens[$k][1];

            if ($qualifier === 'WP_REST_Server') {
                $mapped = wp_rest_method_constant_to_methods($constName);
                if ($mapped === []) {
                    return null;
                }
                foreach ($mapped as $m) {
                    $methods[] = $m;
                }
            } else {
                $short = substr((string) strrchr('\\' . $qualifier, '\\'), 1);
                $value = ($qualifier === 'self' || $qualifier === 'static')
                    ? ($constants[$constName] ?? null)
                    : ($crossFileConstants[$short][$constName] ?? null);
                if ($value === null || !$addLiteral($value)) {
                    return null;
                }
            }
            $i = $k + 1;
            continue;
        }

        // Variable, function call, bare identifier, anything else.
        return null;
    }

    return $methods === [] ? null : array_values(array_unique($methods));
}

/**
 * @return list<string>
 */
function wp_rest_method_constant_to_methods(string $token): array {
    switch ($token) {
        case 'READABLE':  return ['GET'];
        case 'CREATABLE': return ['POST'];
        case 'EDITABLE':  return ['POST', 'PUT', 'PATCH'];
        case 'DELETABLE': return ['DELETE'];
        case 'ALLMETHODS': return ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    }
    return [];
}
