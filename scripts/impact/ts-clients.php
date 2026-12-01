<?php
/**
 * Frontend half of the impact map: the API client functions in
 * bcc-frontend/src/lib/api/*.ts, and the REST path and HTTP method of every
 * fetch they make.
 *
 * A PHP script has no TypeScript parser, so this is a small lexer plus an
 * evaluator for the expression shapes the client modules use to build
 * paths. It never guesses. A value it cannot follow becomes a `{name}`
 * placeholder; the caller reports a path with no literal segment as
 * unresolved, never as a match.
 *
 * Followed: string and template literals; `+`; `a ? b : c` (both branches
 * kept, so one call can have several paths); `a || b`, `a ?? b`, `a && b`;
 * parentheses; `as T`, `!`, `await`; `const` bindings in the function;
 * parameters; module-level constants; and calls to functions of the same
 * module, whose `return` expressions are evaluated with the call's
 * arguments. `encodeURIComponent(x)` and `String(x)` are placeholders.
 * A `let` that is reassigned, a member expression and an imported function
 * are placeholders too.
 *
 * Fetch helpers are listed in TS_FETCH_HELPERS. A same-module function that
 * calls one (directly or through another) is a wrapper: a call to it is
 * followed into it with the caller's arguments.
 */

declare(strict_types=1);

/**
 * name => [namespace (null: read /wp-json/<ns>/ from the URL), path arg,
 *          options arg (null: none), fixed method (null: from options)]
 * Update this when bcc-frontend adds a fetch helper.
 */
const TS_FETCH_HELPERS = [
    'bccFetch'                 => ['bcc/v1', 0, 1, null],
    'bccFetchAsClient'         => ['bcc/v1', 0, 1, null],
    'bccFetchWithSession'      => ['bcc/v1', 1, 2, null],
    'bccSearchFetchAsClient'   => ['bcc/v1', 0, null, 'GET'],
    'bccTrustFetch'            => ['bcc-trust/v1', 0, 1, null],
    'bccTrustFetchWithSession' => ['bcc-trust/v1', 1, 2, null],
    'fetch'                    => [null, 0, 1, null],
];

/** Value-preserving wrappers: their result is the (unknown) argument. */
const TS_VALUE_WRAPPERS = ['encodeURIComponent', 'encodeURI', 'String', 'Number', 'parseInt'];

const TS_MAX_ALTERNATIVES = 32;
const TS_MAX_DEPTH = 6;

/** Set when a value had more than TS_MAX_ALTERNATIVES alternatives and some were dropped. */
final class TsLimit
{
    public static bool $hit = false;
}

/*
|--------------------------------------------------------------------------
| LEXER
|--------------------------------------------------------------------------
| Token: ['k' => id|str|num|tpl|re|p, 'v' => text, 'l' => line]
| A template token also has 'parts': list of ['lit' => string] or
| ['expr' => tokens, 'src' => string].
*/

final class TsLexer
{
    private const PUNCT = ['...', '===', '!==', '=>', '==', '!=', '&&', '||', '??', '?.',
        '++', '--', '+=', '-=', '*=', '/=', '%=', '&=', '|=', '^='];
    private const REGEX_AFTER_WORDS = ['return', 'typeof', 'case', 'do', 'else', 'in', 'of',
        'new', 'delete', 'void', 'throw', 'instanceof', 'yield', 'await'];

    private string $s;
    private int $n;
    private int $i = 0;
    private int $line = 1;

    private function __construct(string $src)
    {
        $this->s = $src;
        $this->n = strlen($src);
    }

    /** @return list<array<string, mixed>> */
    public static function tokens(string $src): array
    {
        return (new self($src))->lex(false);
    }

    /** @return list<array<string, mixed>> */
    private function lex(bool $untilBrace): array
    {
        $out = [];
        $depth = 0;
        while ($this->i < $this->n) {
            $c = $this->s[$this->i];
            $next = $this->i + 1 < $this->n ? $this->s[$this->i + 1] : '';
            if ($c === "\n") {
                $this->line++;
                $this->i++;
                continue;
            }
            if (ctype_space($c)) {
                $this->i++;
                continue;
            }
            if ($c === '/' && $next === '/') {
                $e = strpos($this->s, "\n", $this->i);
                $this->i = $e === false ? $this->n : $e;
                continue;
            }
            if ($c === '/' && $next === '*') {
                $e = strpos($this->s, '*/', $this->i + 2);
                $e = $e === false ? $this->n : $e + 2;
                $this->line += substr_count($this->s, "\n", $this->i, $e - $this->i);
                $this->i = $e;
                continue;
            }
            $line = $this->line;
            if ($c === '"' || $c === "'") {
                $out[] = ['k' => 'str', 'v' => $this->quoted($c), 'l' => $line];
                continue;
            }
            if ($c === '`') {
                $out[] = ['k' => 'tpl', 'v' => '`', 'l' => $line, 'parts' => $this->template()];
                continue;
            }
            if (preg_match('/[A-Za-z_$]/', $c) === 1) {
                preg_match('/[A-Za-z0-9_$]+/A', $this->s, $m, 0, $this->i);
                $out[] = ['k' => 'id', 'v' => $m[0], 'l' => $line];
                $this->i += strlen($m[0]);
                continue;
            }
            if (ctype_digit($c)) {
                preg_match('/[0-9][0-9A-Za-z_.]*/A', $this->s, $m, 0, $this->i);
                $out[] = ['k' => 'num', 'v' => $m[0], 'l' => $line];
                $this->i += strlen($m[0]);
                continue;
            }
            if ($c === '/' && $this->regexAllowed($out)) {
                $re = $this->regex();
                if ($re !== null) {
                    $out[] = ['k' => 're', 'v' => $re, 'l' => $line];
                    continue;
                }
            }
            if ($untilBrace) {
                if ($c === '{') {
                    $depth++;
                } elseif ($c === '}') {
                    if ($depth === 0) {
                        $this->i++;
                        return $out;
                    }
                    $depth--;
                }
            }
            $p = $c;
            foreach (self::PUNCT as $cand) {
                if (substr_compare($this->s, $cand, $this->i, strlen($cand)) === 0) {
                    $p = $cand;
                    break;
                }
            }
            $out[] = ['k' => 'p', 'v' => $p, 'l' => $line];
            $this->i += strlen($p);
        }
        return $out;
    }

    private function quoted(string $q): string
    {
        $v = '';
        $this->i++;
        while ($this->i < $this->n) {
            $c = $this->s[$this->i];
            if ($c === '\\' && $this->i + 1 < $this->n) {
                $v .= $this->s[$this->i + 1];
                $this->i += 2;
                continue;
            }
            $this->i++;
            if ($c === $q || $c === "\n") {
                break;
            }
            $v .= $c;
        }
        return $v;
    }

    /** @return list<array<string, mixed>> */
    private function template(): array
    {
        $parts = [];
        $lit = '';
        $this->i++;
        while ($this->i < $this->n) {
            $c = $this->s[$this->i];
            if ($c === '\\' && $this->i + 1 < $this->n) {
                $lit .= $this->s[$this->i + 1];
                $this->i += 2;
                continue;
            }
            if ($c === '`') {
                $this->i++;
                break;
            }
            if ($c === '$' && $this->i + 1 < $this->n && $this->s[$this->i + 1] === '{') {
                if ($lit !== '') {
                    $parts[] = ['lit' => $lit];
                    $lit = '';
                }
                $this->i += 2;
                $from = $this->i;
                $toks = $this->lex(true);
                $parts[] = ['expr' => $toks, 'src' => substr($this->s, $from, $this->i - 1 - $from)];
                continue;
            }
            if ($c === "\n") {
                $this->line++;
            }
            $lit .= $c;
            $this->i++;
        }
        if ($lit !== '') {
            $parts[] = ['lit' => $lit];
        }
        return $parts;
    }

    /** @param list<array<string, mixed>> $out */
    private function regexAllowed(array $out): bool
    {
        $last = $out[count($out) - 1] ?? null;
        if ($last === null) {
            return true;
        }
        if ($last['k'] === 'id') {
            return in_array($last['v'], self::REGEX_AFTER_WORDS, true);
        }
        if ($last['k'] === 'p') {
            return !in_array($last['v'], [')', ']', '++', '--'], true);
        }
        return false;
    }

    private function regex(): ?string
    {
        $j = $this->i + 1;
        $inClass = false;
        while ($j < $this->n) {
            $c = $this->s[$j];
            if ($c === "\n") {
                return null;
            }
            if ($c === '\\') {
                $j += 2;
                continue;
            }
            if ($c === '[') {
                $inClass = true;
            } elseif ($c === ']') {
                $inClass = false;
            } elseif ($c === '/' && !$inClass) {
                break;
            }
            $j++;
        }
        $j++;
        while ($j < $this->n && ctype_alpha($this->s[$j])) {
            $j++;
        }
        $re = substr($this->s, $this->i, $j - $this->i);
        $this->i = $j;
        return $re;
    }
}

/*
|--------------------------------------------------------------------------
| TOKEN HELPERS
|--------------------------------------------------------------------------
*/

/** @param array<string, mixed>|null $t */
function ts_is(?array $t, string $kind, ?string $value = null): bool
{
    return $t !== null && $t['k'] === $kind && ($value === null || $t['v'] === $value);
}

/** @param array<string, mixed> $t */
function ts_opens(array $t): bool
{
    return $t['k'] === 'p' && in_array($t['v'], ['(', '[', '{'], true);
}

/** @param array<string, mixed> $t */
function ts_closes(array $t): bool
{
    return $t['k'] === 'p' && in_array($t['v'], [')', ']', '}'], true);
}

/**
 * Index of the bracket that closes the one at $i (or count($toks)).
 *
 * @param list<array<string, mixed>> $toks
 */
function ts_match(array $toks, int $i): int
{
    $depth = 0;
    $n = count($toks);
    for ($j = $i; $j < $n; $j++) {
        if (ts_opens($toks[$j])) {
            $depth++;
        } elseif (ts_closes($toks[$j])) {
            $depth--;
            if ($depth === 0) {
                return $j;
            }
        }
    }
    return $n;
}

/**
 * Skip a TypeScript type starting at $i, stopping at a depth-0 token in
 * $stops. Angle brackets count as nesting here.
 *
 * @param list<array<string, mixed>> $toks
 * @param list<string> $stops
 */
function ts_skip_type(array $toks, int $i, array $stops): int
{
    $depth = 0;
    $n = count($toks);
    for (; $i < $n; $i++) {
        $t = $toks[$i];
        if ($depth === 0 && $t['k'] === 'p' && in_array($t['v'], $stops, true)) {
            return $i;
        }
        if (ts_opens($t) || ts_is($t, 'p', '<')) {
            $depth++;
        } elseif (ts_closes($t) || ts_is($t, 'p', '>')) {
            $depth--;
        }
    }
    return $n;
}

const TS_STATEMENT_WORDS = ['const', 'let', 'var', 'return', 'if', 'for', 'while', 'switch',
    'try', 'throw', 'export', 'import', 'function'];

/**
 * End of the expression starting at $i: a depth-0 `;` (or `,` when
 * $commaEnds), a bracket closing an outer one, or, for a statement without
 * a semicolon, a statement keyword that starts a new line.
 *
 * @param list<array<string, mixed>> $toks
 */
function ts_statement_end(array $toks, int $i, int $limit, bool $commaEnds): int
{
    $depth = 0;
    for ($start = $i; $i < $limit; $i++) {
        $t = $toks[$i];
        if (ts_opens($t)) {
            $depth++;
        } elseif (ts_closes($t)) {
            if ($depth === 0) {
                return $i;
            }
            $depth--;
        } elseif ($depth === 0) {
            if (ts_is($t, 'p', ';') || ($commaEnds && ts_is($t, 'p', ','))) {
                return $i;
            }
            if ($i > $start && $t['k'] === 'id' && in_array($t['v'], TS_STATEMENT_WORDS, true)
                && $t['l'] > $toks[$i - 1]['l']) {
                return $i;
            }
        }
    }
    return $limit;
}

/**
 * Strip parentheses that wrap the whole run.
 *
 * @param list<array<string, mixed>> $toks
 * @return list<array<string, mixed>>
 */
function ts_unparen(array $toks): array
{
    while (count($toks) > 2 && ts_is($toks[0], 'p', '(') && ts_match($toks, 0) === count($toks) - 1) {
        $toks = array_slice($toks, 1, -1);
    }
    return $toks;
}

/**
 * Split a token run on a depth-0 punctuator.
 *
 * @param list<array<string, mixed>> $toks
 * @return list<list<array<string, mixed>>>
 */
function ts_split(array $toks, string $sep): array
{
    $out = [];
    $cur = [];
    $depth = 0;
    foreach ($toks as $t) {
        if (ts_opens($t)) {
            $depth++;
        } elseif (ts_closes($t)) {
            $depth--;
        } elseif ($depth === 0 && ts_is($t, 'p', $sep)) {
            $out[] = $cur;
            $cur = [];
            continue;
        }
        $cur[] = $t;
    }
    $out[] = $cur;
    return $out;
}

/**
 * Compact source text of a token run, for labels and "as written" output.
 *
 * @param list<array<string, mixed>> $toks
 */
function ts_text(array $toks): string
{
    $s = '';
    foreach ($toks as $t) {
        if ($t['k'] === 'str') {
            $s .= '"' . $t['v'] . '"';
        } elseif ($t['k'] === 'tpl') {
            $s .= '`';
            foreach ($t['parts'] as $part) {
                $s .= isset($part['lit']) ? $part['lit'] : '${' . trim((string) $part['src']) . '}';
            }
            $s .= '`';
        } else {
            $sep = ($s !== '' && $t['k'] === 'id' && preg_match('/[A-Za-z0-9_$]$/', $s) === 1) ? ' ' : '';
            $s .= $sep . $t['v'];
        }
    }
    return $s;
}

/*
|--------------------------------------------------------------------------
| VALUES
|--------------------------------------------------------------------------
| A value is a list of alternatives; an alternative is a list of pieces,
| ['lit', text] or ['par', label]. Adjacent literals are merged.
*/

/** @return list<list<array{0: string, 1: string}>> */
function ts_lit(string $s): array
{
    return [[['lit', $s]]];
}

/** @return list<list<array{0: string, 1: string}>> */
function ts_par(string $label): array
{
    $label = trim((string) preg_replace('/[\s\/{}]+/', ' ', $label));
    if (strlen($label) > 40) {
        $label = substr($label, 0, 37) . '...';
    }
    return [[['par', $label === '' ? '?' : $label]]];
}

/**
 * @param list<array{0: string, 1: string}> $alt
 */
function ts_render(array $alt): string
{
    $s = '';
    foreach ($alt as [$kind, $text]) {
        $s .= $kind === 'lit' ? $text : '{' . $text . '}';
    }
    return $s;
}

/**
 * @param list<list<array{0: string, 1: string}>> $alts
 * @return list<list<array{0: string, 1: string}>>
 */
function ts_dedupe(array $alts): array
{
    $out = [];
    foreach ($alts as $alt) {
        $merged = [];
        foreach ($alt as $piece) {
            $last = count($merged) - 1;
            if ($piece[0] === 'lit' && $last >= 0 && $merged[$last][0] === 'lit') {
                $merged[$last][1] .= $piece[1];
            } elseif ($piece[0] !== 'lit' || $piece[1] !== '') {
                $merged[] = $piece;
            }
        }
        $out[ts_render($merged) . "\0" . count($merged)] = $merged;
    }
    if (count($out) > TS_MAX_ALTERNATIVES) {
        TsLimit::$hit = true;
    }
    return array_slice(array_values($out), 0, TS_MAX_ALTERNATIVES);
}

/**
 * True once an alternative's query string or fragment has started: nothing
 * appended after it can change the path.
 *
 * @param list<array{0: string, 1: string}> $alt
 */
function ts_query_started(array $alt): bool
{
    foreach ($alt as [$kind, $text]) {
        if ($kind === 'lit' && strpbrk($text, '?#') !== false) {
            return true;
        }
    }
    return false;
}

/**
 * @param list<list<list<array{0: string, 1: string}>>> $values
 * @return list<list<array{0: string, 1: string}>>
 */
function ts_concat(array $values): array
{
    $acc = [[]];
    foreach ($values as $alts) {
        $next = [];
        foreach ($acc as $prefix) {
            if (ts_query_started($prefix)) {
                $next[] = $prefix;
                continue;
            }
            foreach ($alts as $alt) {
                if (count($next) >= TS_MAX_ALTERNATIVES) {
                    TsLimit::$hit = true;
                    break 2;
                }
                $next[] = array_merge($prefix, $alt);
            }
        }
        $acc = ts_dedupe($next);
    }
    return $acc;
}

/*
|--------------------------------------------------------------------------
| MODULE
|--------------------------------------------------------------------------
*/

final class TsModule
{
    public string $file;
    /** @var list<array<string, mixed>> */
    public array $tokens;
    /** @var array<string, array<string, mixed>> name => function record */
    public array $functions = [];
    /** @var array<string, list<array<string, mixed>>> name => initializer tokens */
    public array $consts = [];
    /** @var list<int> lines of fetch-helper calls outside any function */
    public array $looseCalls = [];
    /** @var array<string, bool> names of functions that (transitively) call a fetch helper */
    public array $fetchers = [];

    public function __construct(string $file, string $src)
    {
        $this->file = $file;
        $this->tokens = TsLexer::tokens($src);
        $this->parseTopLevel();
        $this->findFetchers();
    }

    /*
    | Top level: function declarations, `const NAME = …` (arrow or function
    | expression → function; anything else → constant), with `export`.
    */
    private function parseTopLevel(): void
    {
        $toks = $this->tokens;
        $n = count($toks);
        $covered = [];
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if (ts_opens($t)) {
                $i = ts_match($toks, $i);
                continue;
            }
            if ($t['k'] !== 'id') {
                continue;
            }
            $exported = false;
            $j = $i;
            if ($t['v'] === 'export') {
                $exported = true;
                $j++;
                if (ts_is($toks[$j] ?? null, 'id', 'default')) {
                    $j++;
                }
            }
            if (ts_is($toks[$j] ?? null, 'id', 'async')) {
                $j++;
            }
            $kw = $toks[$j]['v'] ?? '';
            if (($toks[$j]['k'] ?? '') !== 'id') {
                continue;
            }
            if ($kw === 'function' && ts_is($toks[$j + 1] ?? null, 'id')) {
                $fn = $this->parseFunction($j + 2, $toks[$j + 1]['v'], $exported, $toks[$j + 1]['l']);
                if ($fn !== null) {
                    $this->functions[$fn['name']] = $fn;
                    $covered[] = $fn['body'];
                    $i = $fn['end'];
                }
                continue;
            }
            if (in_array($kw, ['const', 'let', 'var'], true) && ts_is($toks[$j + 1] ?? null, 'id')) {
                $name = $toks[$j + 1]['v'];
                $eq = ts_skip_type($toks, $j + 2, ['=', ';']);
                if (!ts_is($toks[$eq] ?? null, 'p', '=')) {
                    continue;
                }
                $end = ts_statement_end($toks, $eq + 1, $n, false);
                $init = array_slice($toks, $eq + 1, $end - $eq - 1);
                $fn = $this->functionFromExpression($init, $eq + 1, $name, $exported, $toks[$j + 1]['l']);
                if ($fn !== null) {
                    $this->functions[$name] = $fn;
                    $covered[] = $fn['body'];
                } else {
                    $this->consts[$name] = $init;
                }
                $i = $end;
            }
        }
        $this->recordLooseCalls($covered);
    }

    /**
     * `(params) [: Type] { body }` starting at the `(` (or `<` of type params).
     *
     * @return array<string, mixed>|null
     */
    private function parseFunction(int $i, string $name, bool $exported, int $line): ?array
    {
        $toks = $this->tokens;
        if (ts_is($toks[$i] ?? null, 'p', '<')) {
            $i = ts_skip_type($toks, $i, ['(']);
        }
        if (!ts_is($toks[$i] ?? null, 'p', '(')) {
            return null;
        }
        $close = ts_match($toks, $i);
        $params = $this->parseParams(array_slice($toks, $i + 1, $close - $i - 1));
        $k = $close + 1;
        if (ts_is($toks[$k] ?? null, 'p', ':')) {
            $k = $this->skipReturnType($k + 1);
        }
        if (!ts_is($toks[$k] ?? null, 'p', '{')) {
            return null;
        }
        $end = ts_match($toks, $k);
        return ['name' => $name, 'exported' => $exported, 'line' => $line, 'params' => $params,
            'body' => [$k + 1, $end], 'expr' => false, 'end' => $end];
    }

    /** A return type ends at the first depth-0 `{` that follows a complete type. */
    private function skipReturnType(int $i): int
    {
        $toks = $this->tokens;
        $n = count($toks);
        $depth = 0;
        $prev = null;
        for (; $i < $n; $i++) {
            $t = $toks[$i];
            if ($depth === 0 && ts_is($t, 'p', '{') && $prev !== null
                && ($prev['k'] !== 'p' || in_array($prev['v'], ['>', ']', ')', '}'], true))) {
                return $i;
            }
            if (ts_opens($t) || ts_is($t, 'p', '<')) {
                $depth++;
            } elseif (ts_closes($t) || ts_is($t, 'p', '>')) {
                $depth--;
            }
            $prev = $t;
        }
        return $n;
    }

    /**
     * An arrow function or function expression as a `const` initializer.
     *
     * @param list<array<string, mixed>> $init
     * @return array<string, mixed>|null
     */
    private function functionFromExpression(array $init, int $offset, string $name, bool $exported, int $line): ?array
    {
        $k = 0;
        if (ts_is($init[$k] ?? null, 'id', 'async')) {
            $k++;
        }
        if (ts_is($init[$k] ?? null, 'id', 'function')) {
            $k++;
            if (ts_is($init[$k] ?? null, 'id')) {
                $k++;
            }
            return $this->parseFunction($offset + $k, $name, $exported, $line);
        }
        if (ts_is($init[$k] ?? null, 'p', '<')) {
            $k = ts_skip_type($init, $k, ['(']);
        }
        if (ts_is($init[$k] ?? null, 'id') && ts_is($init[$k + 1] ?? null, 'p', '=>')) {
            $params = [['name' => $init[$k]['v'], 'default' => null]];
            $arrow = $k + 1;
        } elseif (ts_is($init[$k] ?? null, 'p', '(')) {
            $close = ts_match($init, $k);
            $params = $this->parseParams(array_slice($init, $k + 1, $close - $k - 1));
            $arrow = ts_skip_type($init, $close + 1, ['=>', ';']);
            if (!ts_is($init[$arrow] ?? null, 'p', '=>')) {
                return null;
            }
        } else {
            return null;
        }
        $b = $arrow + 1;
        if (ts_is($init[$b] ?? null, 'p', '{')) {
            $end = ts_match($init, $b);
            return ['name' => $name, 'exported' => $exported, 'line' => $line, 'params' => $params,
                'body' => [$offset + $b + 1, $offset + $end], 'expr' => false, 'end' => $offset + $end];
        }
        return ['name' => $name, 'exported' => $exported, 'line' => $line, 'params' => $params,
            'body' => [$offset + $b, $offset + count($init)], 'expr' => true, 'end' => $offset + count($init)];
    }

    /**
     * @param list<array<string, mixed>> $toks
     * @return list<array{name: ?string, default: ?list<array<string, mixed>>}>
     */
    private function parseParams(array $toks): array
    {
        $out = [];
        if ($toks === []) {
            return $out;
        }
        foreach (ts_split($toks, ',') as $p) {
            if ($p === []) {
                continue;
            }
            if (ts_is($p[0], 'p', '...')) {
                array_shift($p);
            }
            $name = ($p[0]['k'] ?? '') === 'id' ? $p[0]['v'] : null;
            $default = null;
            $eq = ts_skip_type($p, 1, ['=']);
            if ($eq < count($p)) {
                $default = array_slice($p, $eq + 1);
            }
            $out[] = ['name' => $name, 'default' => $default];
        }
        return $out;
    }

    /** @param list<array{0: int, 1: int}> $covered */
    private function recordLooseCalls(array $covered): void
    {
        foreach ($this->helperCallIndexes(0, count($this->tokens)) as $idx) {
            $inside = false;
            foreach ($covered as [$a, $b]) {
                if ($idx >= $a && $idx < $b) {
                    $inside = true;
                    break;
                }
            }
            if (!$inside) {
                $this->looseCalls[] = (int) $this->tokens[$idx]['l'];
            }
        }
    }

    /**
     * Indexes of `name(` / `name<T>(` calls to a fetch helper (or to one of
     * $extra) in [$a, $b): not a member call, not a declaration.
     *
     * @param array<string, bool> $extra
     * @return list<int>
     */
    public function helperCallIndexes(int $a, int $b, array $extra = []): array
    {
        $out = [];
        for ($i = $a; $i < $b; $i++) {
            $t = $this->tokens[$i];
            if ($t['k'] !== 'id' || (!isset(TS_FETCH_HELPERS[$t['v']]) && !isset($extra[$t['v']]))) {
                continue;
            }
            $prev = $this->tokens[$i - 1] ?? null;
            if (ts_is($prev, 'p', '.') || ts_is($prev, 'p', '?.') || ts_is($prev, 'id', 'function')) {
                continue;
            }
            if ($this->callParen($i) !== null) {
                $out[] = $i;
            }
        }
        return $out;
    }

    /** Index of the `(` that opens a call of the name at $i, skipping `<T>`. */
    public function callParen(int $i): ?int
    {
        $k = $i + 1;
        if (ts_is($this->tokens[$k] ?? null, 'p', '<')) {
            $k = ts_skip_type($this->tokens, $k + 1, ['>']) + 1;
        }
        return ts_is($this->tokens[$k] ?? null, 'p', '(') ? $k : null;
    }

    /**
     * @return list<list<array<string, mixed>>>
     */
    public function callArgs(int $paren): array
    {
        $close = ts_match($this->tokens, $paren);
        $inner = array_slice($this->tokens, $paren + 1, $close - $paren - 1);
        if ($inner === []) {
            return [];
        }
        $args = ts_split($inner, ',');
        if (end($args) === []) {
            array_pop($args);
        }
        return $args;
    }

    /**
     * Mark the wrappers $fn calls, transitively, as reached.
     *
     * @param array<string, mixed> $fn
     * @param array<string, bool> $reached
     */
    public function markReached(array $fn, array &$reached): void
    {
        foreach ($this->helperCallIndexes($fn['body'][0], $fn['body'][1], $this->fetchers) as $idx) {
            $name = $this->tokens[$idx]['v'];
            if (isset($this->fetchers[$name]) && !isset($reached[$name])) {
                $reached[$name] = true;
                $this->markReached($this->functions[$name], $reached);
            }
        }
    }

    /** Functions that call a fetch helper, directly or through each other. */
    private function findFetchers(): void
    {
        do {
            $changed = false;
            foreach ($this->functions as $name => $fn) {
                if (isset($this->fetchers[$name]) || isset(TS_FETCH_HELPERS[$name])) {
                    continue;
                }
                if ($this->helperCallIndexes($fn['body'][0], $fn['body'][1], $this->fetchers) !== []) {
                    $this->fetchers[$name] = true;
                    $changed = true;
                }
            }
        } while ($changed);
    }

    /*
    | EVALUATION
    | ctx: fn (function record or null), pos (token index of the use),
    | bind (param name => [tokens, ctx]), depth, seen (function names).
    */

    /** @return array<string, mixed> */
    public function ctx(?array $fn, int $pos): array
    {
        return ['fn' => $fn, 'pos' => $pos, 'bind' => [], 'depth' => 0, 'seen' => []];
    }

    /**
     * @param list<array<string, mixed>> $toks
     * @param array<string, mixed> $ctx
     * @return list<list<array{0: string, 1: string}>>
     */
    public function evaluate(array $toks, array $ctx): array
    {
        if ($ctx['depth'] > TS_MAX_DEPTH * 4) {
            return ts_par(ts_text($toks));
        }
        $ctx['depth']++;
        while ($toks !== [] && (ts_is($toks[0], 'id', 'await') || ts_is($toks[0], 'id', 'void'))) {
            array_shift($toks);
        }
        while ($toks !== [] && ts_is($toks[count($toks) - 1], 'p', '!')) {
            array_pop($toks);
        }
        if ($toks === []) {
            return ts_par('?');
        }
        // `x as T` / `x satisfies T`
        $depth = 0;
        foreach ($toks as $k => $t) {
            if (ts_opens($t)) {
                $depth++;
            } elseif (ts_closes($t)) {
                $depth--;
            } elseif ($depth === 0 && $k > 0 && $t['k'] === 'id' && in_array($t['v'], ['as', 'satisfies'], true)) {
                return $this->evaluate(array_slice($toks, 0, $k), $ctx);
            }
        }
        // c ? a : b
        $q = $this->findTernary($toks);
        if ($q !== null) {
            [$qi, $ci] = $q;
            return ts_dedupe(array_merge(
                $this->evaluate(array_slice($toks, $qi + 1, $ci - $qi - 1), $ctx),
                $this->evaluate(array_slice($toks, $ci + 1), $ctx)
            ));
        }
        foreach (['||', '??'] as $op) {
            $parts = ts_split($toks, $op);
            if (count($parts) > 1) {
                $alts = [];
                foreach ($parts as $p) {
                    $alts = array_merge($alts, $this->evaluate($p, $ctx));
                }
                return ts_dedupe($alts);
            }
        }
        $parts = ts_split($toks, '&&');
        if (count($parts) > 1) {
            return ts_dedupe(array_merge($this->evaluate(end($parts), $ctx), ts_lit('')));
        }
        $parts = ts_split($toks, '+');
        if (count($parts) > 1 && !in_array([], $parts, true)) {
            $values = [];
            foreach ($parts as $p) {
                $values[] = $this->evaluate($p, $ctx);
            }
            return ts_concat($values);
        }
        return $this->primary($toks, $ctx);
    }

    /**
     * @param list<array<string, mixed>> $toks
     * @return array{0: int, 1: int}|null
     */
    private function findTernary(array $toks): ?array
    {
        $depth = 0;
        $q = null;
        $nest = 0;
        foreach ($toks as $k => $t) {
            if (ts_opens($t)) {
                $depth++;
            } elseif (ts_closes($t)) {
                $depth--;
            } elseif ($depth === 0 && ts_is($t, 'p', '?')) {
                if ($q === null) {
                    $q = $k;
                } else {
                    $nest++;
                }
            } elseif ($depth === 0 && $q !== null && ts_is($t, 'p', ':')) {
                if ($nest === 0) {
                    return [$q, $k];
                }
                $nest--;
            }
        }
        return null;
    }

    /**
     * @param list<array<string, mixed>> $toks
     * @param array<string, mixed> $ctx
     * @return list<list<array{0: string, 1: string}>>
     */
    private function primary(array $toks, array $ctx): array
    {
        $n = count($toks);
        $first = $toks[0];
        if (ts_is($first, 'p', '(') && ts_match($toks, 0) === $n - 1) {
            return $this->evaluate(array_slice($toks, 1, $n - 2), $ctx);
        }
        if ($n === 1) {
            switch ($first['k']) {
                case 'str':
                case 'num':
                    return ts_lit((string) $first['v']);
                case 'tpl':
                    $values = [];
                    foreach ($first['parts'] as $part) {
                        $values[] = isset($part['lit']) ? ts_lit($part['lit']) : $this->evaluate($part['expr'], $ctx);
                    }
                    return ts_concat($values);
                case 'id':
                    return $this->identifier($first['v'], $ctx);
            }
            return ts_par(ts_text($toks));
        }
        // name(args) or name<T>(args), nothing after
        if ($first['k'] === 'id') {
            $k = 1;
            if (ts_is($toks[1], 'p', '<')) {
                $k = ts_skip_type($toks, 2, ['>']) + 1;
            }
            if (ts_is($toks[$k] ?? null, 'p', '(') && ts_match($toks, $k) === $n - 1) {
                $inner = array_slice($toks, $k + 1, $n - $k - 2);
                $args = $inner === [] ? [] : ts_split($inner, ',');
                if (in_array($first['v'], TS_VALUE_WRAPPERS, true)) {
                    $arg = $args[0] ?? [];
                    // encodeURIComponent(String(id)) → {id}
                    while (count($arg) > 3 && ts_is($arg[0], 'id') && in_array($arg[0]['v'], TS_VALUE_WRAPPERS, true)
                        && ts_is($arg[1], 'p', '(') && ts_match($arg, 1) === count($arg) - 1) {
                        $arg = ts_split(array_slice($arg, 2, -1), ',')[0];
                    }
                    return ts_par(count($arg) === 1 && $arg[0]['k'] === 'id' ? $arg[0]['v'] : ts_text($arg));
                }
                return $this->callFunction($first['v'], $args, $ctx);
            }
        }
        return ts_par(ts_text($toks));
    }

    /**
     * @param array<string, mixed> $ctx
     * @return list<list<array{0: string, 1: string}>>
     */
    private function identifier(string $name, array $ctx): array
    {
        if (isset($ctx['bind'][$name])) {
            [$toks, $bctx] = $ctx['bind'][$name];
            return $toks === null ? ts_par($name) : $this->evaluate($toks, $bctx);
        }
        $fn = $ctx['fn'];
        if ($fn !== null) {
            $binding = $this->localBinding($fn, $name, (int) $ctx['pos']);
            if ($binding !== null) {
                [$init, $pos] = $binding;
                if ($init === null) {
                    return ts_par($name);
                }
                $inner = $ctx;
                $inner['pos'] = $pos;
                $value = $this->evaluate($init, $inner);
                // An unknown value reads better under the variable's name.
                return (count($value) === 1 && count($value[0]) === 1 && $value[0][0][0] === 'par')
                    ? ts_par($name) : $value;
            }
            foreach ($fn['params'] as $p) {
                if ($p['name'] === $name) {
                    return ts_par($name);
                }
            }
        }
        if (isset($this->consts[$name]) && !in_array('const:' . $name, $ctx['seen'], true)) {
            $inner = $this->ctx(null, 0);
            $inner['depth'] = $ctx['depth'];
            $inner['seen'] = array_merge($ctx['seen'], ['const:' . $name]);
            return $this->evaluate($this->consts[$name], $inner);
        }
        return ts_par($name);
    }

    /**
     * The last `const|let|var NAME = …` in $fn before $pos: [initializer, position].
     * A destructured name, or a `let` assigned again anywhere in the
     * function, has a null initializer (unknown).
     *
     * @param array<string, mixed> $fn
     * @return array{0: ?list<array<string, mixed>>, 1: int}|null
     */
    private function localBinding(array $fn, string $name, int $pos): ?array
    {
        [$a, $b] = $fn['body'];
        $toks = $this->tokens;
        $found = null;
        $isLet = false;
        $reassigned = false;
        for ($i = $a; $i < $b; $i++) {
            $t = $toks[$i];
            if ($t['k'] === 'id' && $t['v'] === $name
                && in_array($toks[$i + 1]['v'] ?? '', ['=', '+='], true)
                && !in_array($toks[$i - 1]['v'] ?? '', ['const', 'let', 'var', '.'], true)) {
                $reassigned = true;
            }
            if ($i >= $pos || $t['k'] !== 'id' || !in_array($t['v'], ['const', 'let', 'var'], true)) {
                continue;
            }
            $next = $toks[$i + 1] ?? null;
            if (ts_is($next, 'id', $name)) {
                $eq = ts_skip_type($toks, $i + 2, ['=', ';', ',']);
                if (!ts_is($toks[$eq] ?? null, 'p', '=')) {
                    $found = [null, $i];
                    continue;
                }
                $end = ts_statement_end($toks, $eq + 1, $b, true);
                $found = [array_slice($toks, $eq + 1, $end - $eq - 1), $i];
                $isLet = $t['v'] !== 'const';
            } elseif ($next !== null && ($next['v'] === '{' || $next['v'] === '[')) {
                $close = ts_match($toks, $i + 1);
                for ($k = $i + 2; $k < $close; $k++) {
                    if (ts_is($toks[$k], 'id', $name)) {
                        $found = [null, $i];
                    }
                }
            }
        }
        if ($found !== null && $isLet && $reassigned) {
            return [null, $found[1]];
        }
        return $found;
    }

    /**
     * Evaluate a same-module function's `return` expressions with its
     * parameters bound to the call's arguments.
     *
     * @param list<list<array<string, mixed>>> $args
     * @param array<string, mixed> $ctx
     * @return list<list<array{0: string, 1: string}>>
     */
    private function callFunction(string $name, array $args, array $ctx): array
    {
        $fn = $this->functions[$name] ?? null;
        if ($fn === null || in_array($name, $ctx['seen'], true) || count($ctx['seen']) >= TS_MAX_DEPTH) {
            return ts_par($name . '()');
        }
        $callee = $this->bindCall($fn, $args, $ctx);
        $alts = [];
        foreach ($this->returns($fn) as [$expr, $pos]) {
            $callee['pos'] = $pos;
            $alts = array_merge($alts, $this->evaluate($expr, $callee));
        }
        return $alts === [] ? ts_par($name . '()') : ts_dedupe($alts);
    }

    /**
     * @param array<string, mixed> $fn
     * @param list<list<array<string, mixed>>> $args
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function bindCall(array $fn, array $args, array $ctx): array
    {
        $callee = $this->ctx($fn, 0);
        $callee['depth'] = $ctx['depth'];
        $callee['seen'] = array_merge($ctx['seen'], [$fn['name']]);
        foreach ($fn['params'] as $idx => $p) {
            if ($p['name'] === null) {
                continue;
            }
            if (isset($args[$idx]) && $args[$idx] !== []) {
                $callee['bind'][$p['name']] = [$args[$idx], $ctx];
            } elseif ($p['default'] !== null) {
                $callee['bind'][$p['name']] = [$p['default'], $callee];
            } else {
                $callee['bind'][$p['name']] = [null, $ctx];
            }
        }
        return $callee;
    }

    /**
     * `return` expressions of $fn itself (not of functions nested in it).
     *
     * @param array<string, mixed> $fn
     * @return list<array{0: list<array<string, mixed>>, 1: int}>
     */
    public function returns(array $fn): array
    {
        [$a, $b] = $fn['body'];
        if ($fn['expr']) {
            return [[array_slice($this->tokens, $a, $b - $a), $a]];
        }
        $toks = $this->tokens;
        $nested = $this->nestedFunctionRanges($a, $b);
        $out = [];
        for ($i = $a; $i < $b; $i++) {
            if (!ts_is($toks[$i], 'id', 'return')) {
                continue;
            }
            foreach ($nested as [$x, $y]) {
                if ($i > $x && $i < $y) {
                    continue 2;
                }
            }
            $end = ts_statement_end($toks, $i + 1, $b, false);
            $out[] = [array_slice($toks, $i + 1, $end - $i - 1), $i];
        }
        return $out;
    }

    /** @return list<array{0: int, 1: int}> */
    private function nestedFunctionRanges(int $a, int $b): array
    {
        $toks = $this->tokens;
        $out = [];
        for ($i = $a; $i < $b; $i++) {
            if (ts_is($toks[$i], 'id', 'function')) {
                $k = $i + 1;
                while ($k < $b && !ts_is($toks[$k], 'p', '{')) {
                    $k++;
                }
                $out[] = [$k, ts_match($toks, $k)];
            } elseif (ts_is($toks[$i], 'p', '=>') && ts_is($toks[$i + 1] ?? null, 'p', '{')) {
                $out[] = [$i + 1, ts_match($toks, $i + 1)];
            }
        }
        return $out;
    }

    /**
     * HTTP methods the options argument of a fetch call can carry.
     * Null when it cannot be read (a variable, a parameter, an unknown spread).
     *
     * @param list<array<string, mixed>>|null $toks
     * @param array<string, mixed> $ctx
     * @return list<string>|null
     */
    public function methods(?array $toks, array $ctx): ?array
    {
        if ($toks === null || $toks === []) {
            return ['GET'];
        }
        $toks = ts_unparen($toks);
        $q = $this->findTernary($toks);
        if ($q !== null) {
            $a = $this->methods(array_slice($toks, $q[0] + 1, $q[1] - $q[0] - 1), $ctx);
            $b = $this->methods(array_slice($toks, $q[1] + 1), $ctx);
            return ($a === null || $b === null) ? null : array_values(array_unique(array_merge($a, $b)));
        }
        $set = $this->methodsSet($toks, $ctx);
        if ($set === null) {
            return null;
        }
        return $set === [] ? ['GET'] : $set;
    }

    /**
     * Methods an options object sets explicitly: [] when it sets none, null
     * when that cannot be read (not an object we can see, an unreadable
     * `method` value, or a spread of something unknown).
     *
     * @param list<array<string, mixed>> $toks
     * @param array<string, mixed> $ctx
     * @return list<string>|null
     */
    private function methodsSet(array $toks, array $ctx): ?array
    {
        $toks = ts_unparen($toks);
        $q = $this->findTernary($toks);
        if ($q !== null) {
            $a = $this->methodsSet(array_slice($toks, $q[0] + 1, $q[1] - $q[0] - 1), $ctx);
            $b = $this->methodsSet(array_slice($toks, $q[1] + 1), $ctx);
            return ($a === null || $b === null) ? null : array_values(array_unique(array_merge($a, $b)));
        }
        $object = $this->objectLiteral($toks, $ctx);
        if ($object === null) {
            return null;
        }
        [$inner, $octx] = $object;
        $found = [];
        $unknownSpread = false;
        foreach (ts_split($inner, ',') as $prop) {
            if ($prop === []) {
                continue;
            }
            if (ts_is($prop[0], 'p', '...')) {
                $sub = $this->methodsSet(array_slice($prop, 1), $octx);
                if ($sub === null) {
                    $unknownSpread = true;
                } else {
                    $found = array_merge($found, $sub);
                }
                continue;
            }
            if (!ts_is($prop[0], 'id', 'method') && !ts_is($prop[0], 'str', 'method')) {
                continue;
            }
            $value = count($prop) === 1 ? [$prop[0]] : array_slice($prop, 2);
            foreach ($this->evaluate($value, $octx) as $alt) {
                $verb = (count($alt) === 1 && $alt[0][0] === 'lit') ? strtoupper($alt[0][1]) : '';
                if (!in_array($verb, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                    return null;
                }
                $found[] = $verb;
            }
        }
        if ($found === [] && $unknownSpread) {
            return null;
        }
        return array_values(array_unique($found));
    }

    /**
     * The inside of an object literal the tokens evaluate to, following
     * `const` bindings and bound parameters.
     *
     * @param list<array<string, mixed>> $toks
     * @param array<string, mixed> $ctx
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}|null
     */
    private function objectLiteral(array $toks, array $ctx): ?array
    {
        $n = count($toks);
        if ($n >= 2 && ts_is($toks[0], 'p', '{') && ts_match($toks, 0) === $n - 1) {
            return [array_slice($toks, 1, $n - 2), $ctx];
        }
        if ($n !== 1 || $toks[0]['k'] !== 'id') {
            return null;
        }
        $name = $toks[0]['v'];
        if (isset($ctx['bind'][$name])) {
            [$bt, $bctx] = $ctx['bind'][$name];
            return $bt === null ? null : $this->objectLiteral($bt, $bctx);
        }
        if ($ctx['fn'] !== null) {
            $binding = $this->localBinding($ctx['fn'], $name, (int) $ctx['pos']);
            if ($binding !== null) {
                return $binding[0] === null ? null : $this->objectLiteral($binding[0], $ctx);
            }
        }
        return null;
    }
}

/*
|--------------------------------------------------------------------------
| CLIENT FUNCTIONS
|--------------------------------------------------------------------------
*/

/**
 * Every exported client function in $apiDir with its fetch calls.
 *
 * A call: line, helper, via (wrapper chain), written (path argument as
 * written), namespace (null: from the URL), raw (true for a bare fetch()),
 * paths (alternatives, see VALUES), methods (null: unreadable).
 *
 * Also returns the loose ends: fetch-helper calls outside any function, and
 * module functions that call a fetch helper but no exported function reaches.
 *
 * @return array{functions: list<array<string, mixed>>, loose: list<array<string, mixed>>, unreached: list<array<string, mixed>>, files: int}
 */
function ts_scan_clients(string $apiDir, callable $rel): array
{
    $files = glob(rtrim($apiDir, '/\\') . '/*.ts') ?: [];
    sort($files);
    $functions = [];
    $loose = [];
    $unreached = [];
    $count = 0;
    foreach ($files as $path) {
        // glob() also returns directories named like a module.
        if (!is_file($path) || substr($path, -8) === '.test.ts' || substr($path, -5) === '.d.ts') {
            continue;
        }
        $count++;
        $mod = new TsModule($rel($path), (string) file_get_contents($path));
        foreach ($mod->looseCalls as $line) {
            $loose[] = ['file' => $mod->file, 'line' => $line];
        }
        $reached = [];
        foreach ($mod->functions as $name => $fn) {
            if (isset(TS_FETCH_HELPERS[$name])) {
                // A helper's own internals (e.g. a retry loop) are not client calls.
                $mod->markReached($fn, $reached);
                continue;
            }
            if (!$fn['exported']) {
                continue;
            }
            $calls = ts_function_calls($mod, $fn, $mod->ctx($fn, 0), [], $reached);
            if ($calls === []) {
                continue;
            }
            $functions[] = ['name' => $name, 'file' => $mod->file, 'line' => $fn['line'], 'calls' => $calls];
        }
        foreach (array_keys($mod->fetchers) as $name) {
            $fn = $mod->functions[$name];
            if (!$fn['exported'] && !isset($reached[$name])) {
                $unreached[] = ['name' => $name, 'file' => $mod->file, 'line' => $fn['line']];
            }
        }
    }
    return ['functions' => $functions, 'loose' => $loose, 'unreached' => $unreached, 'files' => $count];
}

/**
 * Fetch calls made by $fn: its own helper calls, and those of the
 * same-module wrappers it calls (followed with its arguments).
 *
 * @param array<string, mixed> $fn
 * @param array<string, mixed> $ctx
 * @param list<string> $via
 * @param array<string, bool> $reached
 * @return list<array<string, mixed>>
 */
function ts_function_calls(TsModule $mod, array $fn, array $ctx, array $via, array &$reached): array
{
    $out = [];
    [$a, $b] = $fn['body'];
    foreach ($mod->helperCallIndexes($a, $b, $mod->fetchers) as $idx) {
        $name = $mod->tokens[$idx]['v'];
        $paren = (int) $mod->callParen($idx);
        $args = $mod->callArgs($paren);
        $callCtx = $ctx;
        $callCtx['pos'] = $idx;
        if (isset($mod->fetchers[$name]) && !isset(TS_FETCH_HELPERS[$name])) {
            $reached[$name] = true;
            if (in_array($name, $via, true) || count($via) >= TS_MAX_DEPTH) {
                continue;
            }
            $wrapper = $mod->functions[$name];
            $inner = ts_function_calls($mod, $wrapper, $mod->bindCall($wrapper, $args, $callCtx),
                array_merge($via, [$name]), $reached);
            foreach ($inner as $call) {
                $call['line'] = (int) $mod->tokens[$idx]['l'];
                $out[] = $call;
            }
            continue;
        }
        [$ns, $pathArg, $optArg, $fixed] = TS_FETCH_HELPERS[$name];
        $pathToks = $args[$pathArg] ?? [];
        TsLimit::$hit = false;
        $paths = $pathToks === [] ? ts_par('?') : $mod->evaluate($pathToks, $callCtx);
        // Read now: an overflowing method expression must not mark the path.
        $truncated = TsLimit::$hit;
        $methods = $fixed !== null ? [$fixed]
            : $mod->methods($optArg === null ? null : ($args[$optArg] ?? null), $callCtx);
        $out[] = [
            'line'      => (int) $mod->tokens[$idx]['l'],
            'helper'    => $name,
            'via'       => $via,
            'written'   => ts_text($pathToks),
            'namespace' => $ns,
            'raw'       => $ns === null,
            'paths'     => $paths,
            'methods'   => $methods,
            'truncated' => $truncated,
        ];
    }
    return $out;
}
