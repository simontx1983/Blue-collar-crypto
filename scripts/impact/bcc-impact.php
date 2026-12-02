<?php
/**
 * bcc-impact: an on-request impact map for coding agents.
 *
 * Answers, from the source trees alone:
 *   - which frontend API client functions call a REST route, and which
 *     route a client function calls;
 *   - a route's contract §4 entry, its register_rest_route() site, handler
 *     callback and permission_callback;
 *   - which WordPress hooks cross plugin boundaries;
 *   - every link it could NOT resolve, by kind (`unresolved`).
 *
 * It runs only when invoked and writes nothing. No index or cache is kept.
 * See scripts/impact/README.md for the commands and what each kind means.
 *
 *   php scripts/impact/bcc-impact.php summary
 *   php scripts/impact/bcc-impact.php route "GET /bcc/v1/hashtags/trending"
 *   php scripts/impact/bcc-impact.php client getTrendingHashtags
 *   php scripts/impact/bcc-impact.php hooks [--all]
 *   php scripts/impact/bcc-impact.php hook bcc_user_suspension_changed
 *   php scripts/impact/bcc-impact.php unresolved [--kind client-unmatched]
 *   ... add --json for machine-readable output
 *
 * Exit: 0 answered; 1 the route/client/hook asked for was not found;
 *       2 usage error, a missing input tree, or a parse that found nothing.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run from CLI.\n");
    exit(2);
}

// A PHP notice must never land in the output, least of all inside --json.
ini_set('display_errors', 'stderr');

require_once __DIR__ . '/../lib/rest-routes.php';
require_once __DIR__ . '/ts-clients.php';
require_once __DIR__ . '/tests-map.php';

const IMPACT_PLUGINS = ['bcc-core', 'bcc-search', 'bcc-trust'];
const IMPACT_FIRE = ['do_action', 'do_action_ref_array', 'apply_filters', 'apply_filters_ref_array'];
const IMPACT_LISTEN = ['add_action', 'add_filter'];

/** Frontend callers are looked for here only; see the README for callers elsewhere. */
const IMPACT_CLIENT_SCOPE = 'src/lib/api';

/** kind => what it means. Informational kinds are expected and not defects by themselves. */
const IMPACT_KINDS = [
    'client-no-path'         => 'frontend call whose path has no literal segment (built only from parameters or calls it cannot follow)',
    'client-unmatched'       => 'frontend path that matches no registered route',
    'client-method-mismatch' => 'frontend path that matches a route, but not with the HTTP method it sends',
    'client-method-unknown'  => 'frontend call whose HTTP method is not a readable literal',
    'client-ambiguous'       => 'frontend path that several routes match, depending on the value of a placeholder',
    'client-order-dependent' => 'frontend path that several routes match; WordPress serves the first registered, and they (or another registration of one of their paths) are in different files',
    'client-truncated'       => 'frontend path with more alternatives than the evaluator keeps; only the first ' . TS_MAX_ALTERNATIVES . ' were matched',
    'client-external'        => 'informational: frontend fetch() to a URL outside /wp-json/',
    'route-unresolved'       => 'register_rest_route() site whose namespace, path or methods could not be read',
    'route-no-client'        => 'informational: registered route with no caller in bcc-frontend/' . IMPACT_CLIENT_SCOPE . ' (it may be called from elsewhere, server-to-server, admin or cron)',
    'route-undocumented'     => 'informational: registered route with no contract §4 entry (contract-parity-guard.php enforces, with its allowlist)',
    'contract-unregistered'  => 'informational: contract §4 entry with no register_rest_route() (contract-parity-guard.php enforces)',
    'hook-dynamic'           => 'hook call whose name is not a literal or a resolvable constant',
    'hook-external'          => 'informational: hook listened to but never fired by a bcc plugin (WordPress, PeepSo or another plugin)',
];

/*
|--------------------------------------------------------------------------
| CLI
|--------------------------------------------------------------------------
*/

function impact_usage(): string
{
    return <<<TXT
usage: php scripts/impact/bcc-impact.php <command> [args] [options]

commands:
  summary                     coverage counts
  route "<METHOD> <path>"     contract entry, registration, handler and frontend callers
                              (method optional; path may omit /bcc/v1)
  client <function>           the routes a frontend client function calls
  hooks [--all]               hooks fired in one bcc plugin and listened to in another
                              (--all: every hook with a literal name)
  hook <name>                 every fire and listen site of one hook
  unresolved [--kind <kind>]  every link that could not be resolved, by kind
  tests <target>... [--files-from <file>] [--diff <repo>:<file>]...
                              candidate tests for a change, grouped by repo and tier
                              (run-now, worth-running, indirect), with reasons and
                              commands. A target is a file (repo:path, e.g.
                              bcc-core:src/Repositories/X.php, or repo:path:12-40,55 for
                              its changed lines), Class::method, a class, function, TS
                              export, "METHOD /path" or a hook name.
                              --files-from: one target per line. --diff: a unified diff
                              of one repo (git diff, gh pr diff; - for stdin), read as
                              its changed files and lines. Suggestions only: CI runs
                              every suite in full; nothing is skipped.

options:
  --json                      machine-readable output
  --root <dir>                umbrella root (default: this checkout)
  --plugins-dir <dir>         default <root>/app/public/wp-content/plugins
  --frontend <dir>            default <root>/bcc-frontend
  --contract <file>           default <root>/docs/api-contract-v1.md

TXT;
}

/**
 * @param list<string> $argv
 * @return array{cmd: string, args: list<string>, opts: array<string, string|bool|list<string>>}
 */
function impact_parse_argv(array $argv): array
{
    $valued = ['root', 'plugins-dir', 'frontend', 'contract', 'kind', 'files-from'];
    $flags = ['json', 'all', 'cross-plugin', 'help'];
    $args = [];
    $opts = [];
    for ($i = 1; $i < count($argv); $i++) {
        $a = $argv[$i];
        if ($a === '-h') {
            $a = '--help';
        }
        if (strpos($a, '--') !== 0) {
            $args[] = $a;
            continue;
        }
        $name = substr($a, 2);
        $value = null;
        if (strpos($name, '=') !== false) {
            [$name, $value] = explode('=', $name, 2);
        }
        if (in_array($name, $flags, true) && $value === null) {
            $opts[$name] = true;
        } elseif ($name === 'diff') {
            $value ??= $argv[++$i] ?? null;
            if ($value === null || $value === '') {
                impact_fail('--diff needs a value');
            }
            $opts['diff'] = array_merge((array) ($opts['diff'] ?? []), [$value]);
        } elseif (in_array($name, $valued, true)) {
            $value ??= $argv[++$i] ?? null;
            if ($value === null || $value === '') {
                impact_fail("--{$name} needs a value");
            }
            $opts[$name] = $value;
        } else {
            impact_fail("unknown option: {$a}");
        }
    }
    return ['cmd' => (string) array_shift($args), 'args' => $args, 'opts' => $opts];
}

/** @return never */
function impact_fail(string $message, bool $usage = true): void
{
    fwrite(STDERR, "bcc-impact: {$message}\n" . ($usage ? "\n" . impact_usage() : ''));
    exit(2);
}

/*
|--------------------------------------------------------------------------
| INPUTS (fail closed: never answer over nothing)
|--------------------------------------------------------------------------
*/

/**
 * @param array<string, string|bool> $opts
 * @return array<string, mixed>
 */
function impact_inputs(array $opts, bool $needFrontend): array
{
    $root = realpath((string) ($opts['root'] ?? dirname(__DIR__, 2)));
    if ($root === false) {
        impact_fail('root not found: ' . ($opts['root'] ?? ''), false);
    }
    $root = str_replace('\\', '/', $root);
    $pluginsDir = (string) ($opts['plugins-dir'] ?? $root . '/app/public/wp-content/plugins');
    $plugins = [];
    $missing = [];
    foreach (IMPACT_PLUGINS as $p) {
        $dir = realpath($pluginsDir . '/' . $p);
        if ($dir === false || !is_dir($dir)) {
            $missing[] = $pluginsDir . '/' . $p;
        } else {
            $plugins[$p] = str_replace('\\', '/', $dir);
        }
    }
    if ($missing !== []) {
        impact_fail("missing plugin tree(s):\n  " . implode("\n  ", $missing)
            . "\nCheck out bcc-core, bcc-search and bcc-trust there, or pass --plugins-dir.", false);
    }
    // An existing but empty plugin directory would silently drop that
    // plugin's routes and hooks (e.g. every cross-plugin hook): fail closed.
    $empty = [];
    foreach ($plugins as $p => $dir) {
        $files = 0;
        foreach (iterate_plugin_php_files([$dir], true) as $_) {
            $files++;
            break;
        }
        if ($files === 0) {
            $empty[] = $dir;
        }
    }
    if ($empty !== []) {
        impact_fail("plugin tree(s) with no PHP files (outside tests/, vendor/ and dot-directories):\n  "
            . implode("\n  ", $empty), false);
    }
    $in = ['root' => $root, 'plugins' => $plugins, 'contract' => null, 'api' => null];
    if ($needFrontend) {
        $contract = (string) ($opts['contract'] ?? $root . '/docs/api-contract-v1.md');
        if (!is_readable($contract)) {
            impact_fail("missing contract: {$contract} (pass --contract)", false);
        }
        $frontend = (string) ($opts['frontend'] ?? $root . '/bcc-frontend');
        $api = realpath($frontend . '/src/lib/api');
        if ($api === false || !is_dir($api)) {
            impact_fail("missing frontend API client dir: {$frontend}/src/lib/api (check out bcc-frontend, or pass --frontend)", false);
        }
        $in['contract'] = str_replace('\\', '/', (string) realpath($contract));
        $in['api'] = str_replace('\\', '/', $api);
        $in['frontend'] = str_replace('\\', '/', (string) realpath($frontend));
    }
    return $in;
}

/** Path relative to the root, with forward slashes. */
function impact_rel(string $path, string $root): string
{
    $path = str_replace('\\', '/', $path);
    $prefix = rtrim($root, '/') . '/';
    return strncasecmp($path, $prefix, strlen($prefix)) === 0 ? substr($path, strlen($prefix)) : $path;
}

/** @param array<string, string> $plugins */
function impact_plugin_of(string $path, array $plugins): string
{
    $path = str_replace('\\', '/', $path);
    foreach ($plugins as $name => $dir) {
        if (strncasecmp($path, $dir . '/', strlen($dir) + 1) === 0) {
            return $name;
        }
    }
    return '?';
}

/*
|--------------------------------------------------------------------------
| ROUTES
|--------------------------------------------------------------------------
| An endpoint is one METHOD + path, keyed like the guard: "GET /bcc/v1/x/:id".
| Several register_rest_route() sites may register the same key.
*/

/**
 * Split a registered route path into segments on depth-0 slashes.
 * Each: text, lit (no regex syntax), re (anchored, case-insensitive like
 * WordPress), span (can match across a slash, e.g. `.+`).
 *
 * @return list<array{text: string, lit: bool, re: ?string, span: bool}>
 */
function impact_route_segments(string $path): array
{
    $segs = [];
    $cur = '';
    $depth = 0;
    $class = false;
    $len = strlen($path);
    for ($i = 0; $i < $len; $i++) {
        $c = $path[$i];
        if ($c === '\\' && $i + 1 < $len) {
            $cur .= $c . $path[++$i];
            continue;
        }
        if ($class) {
            $class = $c !== ']';
        } elseif ($c === '[') {
            $class = true;
        } elseif ($c === '(') {
            $depth++;
        } elseif ($c === ')') {
            $depth--;
        } elseif ($c === '/' && $depth === 0) {
            $segs[] = $cur;
            $cur = '';
            continue;
        }
        $cur .= $c;
    }
    $segs[] = $cur;
    $out = [];
    foreach ($segs as $s) {
        if ($s === '') {
            continue;
        }
        $lit = preg_match('/[()\[\]\\\\*+?{}^$|]/', $s) !== 1;
        $re = '@^' . str_replace('@', '\\@', $s) . '$@i';
        if (!$lit && @preg_match($re, '') === false) {
            $re = null; // unreadable regex: matches anything, like a parameter
        }
        $span = !$lit && $re !== null && preg_match($re, 'a/b') === 1;
        $out[] = ['text' => $s, 'lit' => $lit, 're' => $lit ? null : $re, 'span' => $span];
    }
    return $out;
}

/**
 * @param array<string, string> $plugins
 * @return array{endpoints: array<string, array<string, mixed>>, unresolved: list<array<string, mixed>>, sites: int}
 */
function impact_routes(array $plugins, string $root): array
{
    $roots = array_values($plugins);
    $consts = collect_all_class_constants($roots, true);
    $endpoints = [];
    $unresolved = [];
    $raw = parse_php_routes($roots, $consts, true);
    foreach ($raw as $r) {
        $file = impact_rel($r['file'], $root);
        $plugin = impact_plugin_of($r['file'], $plugins);
        if ($r['unresolved']) {
            $unresolved[] = ['kind' => 'route-unresolved', 'file' => $file, 'line' => $r['lineno'],
                'subject' => "namespace={$r['namespace']} path={$r['path']}",
                'detail' => $r['methods_unresolved'] ? 'methods unreadable' : 'namespace or path unreadable'];
            continue;
        }
        $full = rtrim('/' . $r['namespace'] . normalize_path($r['path']), '/');
        $wpPath = '/' . trim($r['namespace'], '/') . '/' . trim($r['path'], '/');
        foreach ($r['configs'] as $c) {
            foreach ($c['methods'] as $m) {
                $key = $m . ' ' . $full;
                $endpoints[$key] ??= ['key' => $key, 'method' => $m, 'path' => $full,
                    'segments' => [], 'registrations' => [],
                    'contract' => [], 'clients' => [], 'possible_clients' => []];
                // One key, several registrations (e.g. `feed/(?P<id>\d+)` and a
                // shortcode regex): each regex is a way the key can match.
                $segs = impact_route_segments(rtrim($wpPath, '/'));
                $set = array_search($segs, $endpoints[$key]['segments'], true);
                if ($set === false) {
                    $endpoints[$key]['segments'][] = $segs;
                    $set = count($endpoints[$key]['segments']) - 1;
                }
                $endpoints[$key]['registrations'][] = [
                    'segment_set' => (int) $set, 'route_string' => $wpPath,
                    'plugin' => $plugin, 'file' => $file, 'line' => $r['lineno'],
                    'config_line' => $c['line'] ?? $r['lineno'], 'class' => $r['class'] ?? null,
                    'callback' => $c['callback'] ?? null, 'permission_callback' => $c['permission_callback'] ?? null,
                    'editable_triple' => $c['triple'],
                ];
            }
        }
    }
    // WordPress keys routes by their full route string, and a later
    // registration of the same string, whatever its method, merges into the
    // first one's slot. So a route's place in the matching order is the
    // first registration of its exact string: its `slot_line` within a file.
    // That order is global, so every registration of the string, in any file
    // and for any method, is kept as `string_sites`: when they span files,
    // the order between files is unknown.
    $slots = [];
    $stringSites = [];
    foreach ($endpoints as $key => $ep) {
        foreach ($ep['registrations'] as $reg) {
            $k = $reg['file'] . "\0" . $reg['route_string'];
            $slots[$k] = min($slots[$k] ?? PHP_INT_MAX, (int) $reg['line']);
            $stringSites[$reg['route_string']][] = ['route' => (string) $key, 'file' => $reg['file'], 'line' => (int) $reg['line']];
        }
    }
    foreach ($endpoints as &$ep) {
        foreach ($ep['registrations'] as &$reg) {
            $reg['slot_line'] = $slots[$reg['file'] . "\0" . $reg['route_string']];
            $reg['string_sites'] = array_map(static fn ($s) => $s + ['slot_line' => $slots[$s['file'] . "\0" . $reg['route_string']]],
                $stringSites[$reg['route_string']]);
        }
        unset($reg);
    }
    unset($ep);
    ksort($endpoints);
    return ['endpoints' => $endpoints, 'unresolved' => $unresolved, 'sites' => count($raw)];
}

/**
 * Attach contract §4 entries to endpoints. A POST/PUT/PATCH verb of an
 * EDITABLE-triple config, and a `*` registration, are documented by any
 * documented verb of the set, as in contract-parity-guard.php.
 *
 * @param array<string, array<string, mixed>> $endpoints
 * @return list<array<string, mixed>> contract entries with no registration
 */
function impact_join_contract(array &$endpoints, string $contractFile, string $root): array
{
    $byKey = [];
    foreach (parse_contract_endpoints($contractFile) as $e) {
        $byKey[$e['method'] . ' ' . $e['path']][] = $e + ['file' => impact_rel($contractFile, $root)];
    }
    foreach ($endpoints as $key => &$ep) {
        $ep['contract'] = $byKey[$key] ?? [];
        if ($ep['contract'] !== []) {
            continue;
        }
        $triple = true;
        foreach ($ep['registrations'] as $reg) {
            $triple = $triple && $reg['editable_triple'];
        }
        $siblings = $ep['method'] === '*' ? ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']
            : ($triple && in_array($ep['method'], ['POST', 'PUT', 'PATCH'], true) ? ['POST', 'PUT', 'PATCH'] : []);
        foreach ($siblings as $m) {
            foreach ($byKey[$m . ' ' . $ep['path']] ?? [] as $e) {
                $ep['contract'][] = $e + ['via' => $m];
            }
        }
    }
    unset($ep);
    $unregistered = [];
    foreach ($byKey as $key => $entries) {
        [, $path] = explode(' ', $key, 2);
        if (!isset($endpoints[$key]) && !isset($endpoints['* ' . $path])) {
            foreach ($entries as $e) {
                $unregistered[] = $e;
            }
        }
    }
    return $unregistered;
}

/*
|--------------------------------------------------------------------------
| MATCHING a frontend path to routes
|--------------------------------------------------------------------------
| WordPress (WP_REST_Server::match_request_to_handler) serves the FIRST
| route, in registration order, whose regex matches the path and that has a
| handler for the method. There is no "most specific route" rule: bcc-trust
| registers `users/mention-search` before `users/(?P<handle>…)` because the
| handle regex accepts `mention-search`.
|
| Segment by segment, a frontend literal must satisfy the route segment (its
| regex, for a parameter); a frontend placeholder fits any segment. Then:
|   1. the method filters, as in WordPress;
|   2. at a PLACEHOLDER position only, a parameter route beats a literal one.
|      This is a heuristic, not WordPress: the frontend builds that value,
|      so it is taken not to be the literal (`feed/${id}` is
|      `feed/(?P<id>…)`, not `feed/hot`). Losers are shown as `outranked`;
|   3. routes left that have the same segment at every placeholder position
|      all match the same request, so REGISTRATION ORDER decides. A route
|      takes the place of the first call that registers its exact path,
|      whatever the method (WordPress merges later handlers into that slot).
|      Within one file the earlier slot wins (a file is taken to register top
|      to bottom). Across files, including another file that registers one
|      of those paths for another method, the order depends on load order,
|      so the call is `client-order-dependent`, with every registration site;
|   4. routes left that differ at a placeholder position depend on the
|      value, so the call is AMBIGUOUS (`sitemap/${section}` against three
|      literal routes, or two parameter routes with different regexes).
*/

/**
 * Frontend path segments: ['kind' => lit|par|mix, 'text' => display, 're' => for mix].
 *
 * @param list<array{0: string, 1: string}> $pieces
 * @return list<array{kind: string, text: string, re: ?string}>
 */
function impact_fe_segments(array $pieces): array
{
    $segs = [[]];
    foreach ($pieces as [$kind, $text]) {
        if ($kind === 'par') {
            $segs[count($segs) - 1][] = ['par', $text];
            continue;
        }
        $chunks = explode('/', $text);
        foreach ($chunks as $idx => $chunk) {
            if ($idx > 0) {
                $segs[] = [];
            }
            if ($chunk !== '') {
                $segs[count($segs) - 1][] = ['lit', $chunk];
            }
        }
    }
    $out = [];
    foreach ($segs as $seg) {
        if ($seg === []) {
            continue;
        }
        $lits = array_filter($seg, static fn ($p) => $p[0] === 'lit');
        $display = ts_render($seg);
        if (count($lits) === count($seg)) {
            $out[] = ['kind' => 'lit', 'text' => $display, 're' => null];
        } elseif (count($seg) === 1) {
            $out[] = ['kind' => 'par', 'text' => $display, 're' => null];
        } else {
            $re = '';
            foreach ($seg as [$k, $t]) {
                $re .= $k === 'lit' ? preg_quote($t, '@') : '.*';
            }
            $out[] = ['kind' => 'mix', 'text' => $display, 're' => '@^' . $re . '$@i'];
        }
    }
    return $out;
}

/**
 * Fit of frontend segments to one route: null if it cannot match; else, per
 * frontend position, a score and the route segment there (its `shape`).
 * A frontend literal scores 1 against an equal literal or a parameter whose
 * regex accepts it: both match, and WordPress then goes by registration
 * order, not by segment kind. A frontend placeholder scores 1 against a
 * parameter, 0 against a literal (the step-2 heuristic). A spanning last
 * parameter (`(?P<p>.+)`) takes every remaining frontend segment, each
 * scored 1, so vectors always have one entry per frontend segment.
 *
 * $strict (route lookups): a placeholder fits only a route parameter.
 *
 * @param list<array{kind: string, text: string, re: ?string}> $fe
 * @param list<array{text: string, lit: bool, re: ?string, span: bool}> $route
 * @return array{score: list<int>, shape: list<string>}|null
 */
function impact_fit(array $fe, array $route, bool $strict = false): ?array
{
    $nf = count($fe);
    $nr = count($route);
    $span = $nr > 0 && $route[$nr - 1]['span'] && $nf > $nr;
    if ($nf !== $nr && !$span) {
        return null;
    }
    $score = [];
    $shape = [];
    foreach ($fe as $i => $f) {
        $r = $route[min($i, $nr - 1)];
        $shape[] = $r['text'];
        if ($span && $i >= $nr - 1) {
            if ($i === $nr - 1) {
                $tail = array_slice($fe, $nr - 1);
                $literal = array_filter($tail, static fn ($t) => $t['kind'] !== 'lit') === [];
                if ($literal && $r['re'] !== null && preg_match($r['re'], implode('/', array_column($tail, 'text'))) !== 1) {
                    return null;
                }
            }
            $score[] = 1;
            continue;
        }
        if ($f['kind'] === 'lit') {
            if ($r['lit']) {
                if (strcasecmp($f['text'], $r['text']) !== 0) {
                    return null;
                }
                $score[] = 1;
            } else {
                if ($r['re'] !== null && preg_match($r['re'], $f['text']) !== 1) {
                    return null;
                }
                $score[] = 1;
            }
            continue;
        }
        if ($strict && $r['lit']) {
            return null;
        }
        if ($f['kind'] === 'mix' && $r['lit'] && preg_match((string) $f['re'], $r['text']) !== 1) {
            return null;
        }
        $score[] = $r['lit'] ? 0 : 1;
    }
    return ['score' => $score, 'shape' => $shape];
}

/**
 * Keep the candidates no other candidate beats on $positions (all when
 * null): A beats B when A scores at least as high at each and higher at one.
 *
 * @param array<string, list<int>> $scores key => score vector
 * @param list<int>|null $positions
 * @return list<string>
 */
function impact_best(array $scores, ?array $positions = null): array
{
    $keep = [];
    foreach ($scores as $a => $sa) {
        foreach ($scores as $b => $sb) {
            if ($a === $b) {
                continue;
            }
            $ge = true;
            $gt = false;
            foreach ($positions ?? array_keys($sb) as $i) {
                $va = $sa[$i] ?? 0;
                $vb = $sb[$i] ?? 0;
                $ge = $ge && $vb >= $va;
                $gt = $gt || $vb > $va;
            }
            if ($ge && $gt) {
                continue 2;
            }
        }
        $keep[] = (string) $a;
    }
    return $keep;
}

/**
 * Every endpoint the frontend path fits (any method): its best score, shape,
 * and the indexes of the segment sets (registration regexes) that fit.
 *
 * @param array<string, array<string, mixed>> $endpoints
 * @param list<array{kind: string, text: string, re: ?string}> $fe
 * @return array<string, array{score: list<int>, shape: list<string>, sets: list<int>}>
 */
function impact_fits(array $endpoints, array $fe, bool $strict = false): array
{
    $out = [];
    foreach ($endpoints as $key => $ep) {
        foreach ($ep['segments'] as $idx => $segments) {
            $fit = impact_fit($fe, $segments, $strict);
            if ($fit === null) {
                continue;
            }
            $sets = array_merge($out[$key]['sets'] ?? [], [$idx]);
            if (!isset($out[$key]) || array_sum($fit['score']) > array_sum($out[$key]['score'])) {
                $out[$key] = $fit;
            }
            $out[$key]['sets'] = $sets;
        }
    }
    return $out;
}

/**
 * Registration sites of the routes in $keys whose regex fits, in WordPress's
 * matching order within a file: by `slot_line`, the first registration of
 * the site's exact route string in that file, whatever its method. Every
 * other registration of those route strings (any method, any file) is
 * listed too, because it can hold the slot. `first` is the route WordPress
 * serves when all of them are in one file (read top to bottom); null when
 * they span files, whose load order is unknown.
 *
 * @param array<string, array<string, mixed>> $endpoints
 * @param array<string, array{score: list<int>, shape: list<string>, sets: list<int>}> $fits
 * @param list<string> $keys
 * @return array{first: ?string, sites: list<array{route: string, file: string, line: int, slot_line: int}>}
 */
function impact_registration_order(array $endpoints, array $fits, array $keys): array
{
    $sites = [];
    $first = [];
    foreach ($keys as $k) {
        foreach ($endpoints[$k]['registrations'] as $r) {
            if (!in_array($r['segment_set'], $fits[$k]['sets'], true)) {
                continue;
            }
            $site = ['route' => $k, 'file' => $r['file'], 'line' => (int) $r['line'], 'slot_line' => (int) $r['slot_line']];
            $first[] = $site;
            $sites["{$site['file']}\0{$site['line']}\0{$k}"] = $site;
            // A registration of the same route string in another file (any
            // method) may hold the slot first: it makes the order unknown.
            foreach ($r['string_sites'] as $s) {
                if ($s['file'] !== $site['file']) {
                    $sites["{$s['file']}\0{$s['line']}\0{$s['route']}"] = $s;
                }
            }
        }
    }
    $sort = static fn ($a, $b) => [$a['file'], $a['slot_line'], $a['line'], $a['route']]
        <=> [$b['file'], $b['slot_line'], $b['line'], $b['route']];
    $sites = array_values($sites);
    usort($sites, $sort);
    usort($first, $sort);
    $oneFile = count(array_unique(array_column($sites, 'file'))) === 1;
    return ['first' => $oneFile ? $first[0]['route'] : null, 'sites' => $sites];
}

/**
 * One registration site as text, with the line that sets its matching order
 * when an earlier call registered the same route string.
 *
 * @param array{route: string, file: string, line: int, slot_line: int} $s
 */
function impact_site_text(array $s, bool $withRoute = true): string
{
    $text = ($withRoute ? "{$s['route']} at " : '') . "{$s['file']}:{$s['line']}";
    return $s['slot_line'] !== $s['line'] ? "{$text} (its path is first registered at :{$s['slot_line']})" : $text;
}

/**
 * Resolve one frontend path for one method (null: unreadable method).
 * `outranked`: routes set aside at a placeholder position (step 2 above).
 * `order`: set when registration order decided, or would decide.
 *
 * @param array<string, array<string, mixed>> $endpoints
 * @param list<array{kind: string, text: string, re: ?string}> $fe
 * @return array{status: string, routes: list<string>, outranked: list<string>, order: ?array<string, mixed>}
 */
function impact_resolve(array $endpoints, array $fe, ?string $method): array
{
    $none = ['outranked' => [], 'order' => null];
    $fits = impact_fits($endpoints, $fe);
    if ($fits === []) {
        return ['status' => 'client-unmatched', 'routes' => []] + $none;
    }
    if ($method === null) {
        return ['status' => 'client-method-unknown', 'routes' => array_keys($fits)] + $none;
    }
    $same = array_filter($fits, static fn ($k) => $endpoints[$k]['method'] === $method
        || $endpoints[$k]['method'] === '*', ARRAY_FILTER_USE_KEY);
    if ($same === []) {
        return ['status' => 'client-method-mismatch', 'routes' => array_keys($fits)] + $none;
    }
    $placeholders = array_keys(array_filter($fe, static fn ($s) => $s['kind'] !== 'lit'));
    $kept = impact_best(array_map(static fn ($f) => $f['score'], $same), $placeholders);
    $outranked = array_values(array_diff(array_keys($same), $kept));
    if (count($kept) === 1) {
        return ['status' => 'mapped', 'routes' => $kept, 'outranked' => $outranked, 'order' => null];
    }
    $shapes = [];
    foreach ($kept as $k) {
        $shapes[implode("\0", array_intersect_key($same[$k]['shape'], array_flip($placeholders)))] = true;
    }
    if (count($shapes) > 1) {
        return ['status' => 'client-ambiguous', 'routes' => $kept, 'outranked' => $outranked, 'order' => null];
    }
    $order = impact_registration_order($endpoints, $same, $kept);
    if ($order['first'] === null) {
        return ['status' => 'client-order-dependent', 'routes' => $kept, 'outranked' => $outranked, 'order' => $order];
    }
    return ['status' => 'mapped', 'routes' => [$order['first']], 'outranked' => $outranked, 'order' => $order];
}

/**
 * Frontend path of one alternative: query and fragment cut, `/wp-json/<ns>/`
 * honoured, the helper's namespace prefixed otherwise.
 *
 * @param array<string, mixed> $call
 * @param list<array{0: string, 1: string}> $alt
 * @return array{status: string, path: string, segments: list<array{kind: string, text: string, re: ?string}>}
 */
function impact_fe_path(array $call, array $alt): array
{
    $pieces = [];
    foreach ($alt as [$kind, $text]) {
        if ($kind === 'lit' && preg_match('/[?#]/', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $pieces[] = ['lit', substr($text, 0, (int) $m[0][1])];
            break;
        }
        $pieces[] = [$kind, $text];
    }
    $wp = null;
    foreach ($pieces as $i => [$kind, $text]) {
        if ($kind === 'lit' && ($p = strpos($text, 'wp-json/')) !== false) {
            $wp = $i;
            $pieces = array_merge([['lit', '/' . substr($text, $p + 8)]], array_slice($pieces, $i + 1));
            break;
        }
    }
    if ($wp === null) {
        if ($call['raw']) {
            return ['status' => 'client-external', 'path' => ts_render($pieces), 'segments' => []];
        }
        $pieces = array_merge([['lit', '/' . $call['namespace'] . '/']], $pieces);
    }
    $segments = impact_fe_segments($pieces);
    $path = '/' . implode('/', array_column($segments, 'text'));
    $hasLiteral = false;
    foreach (array_slice($segments, 2) as $s) {
        $hasLiteral = $hasLiteral || $s['kind'] !== 'par';
    }
    $nsLiteral = count($segments) >= 2 && $segments[0]['kind'] === 'lit' && $segments[1]['kind'] === 'lit';
    return ['status' => ($hasLiteral && $nsLiteral) ? 'ok' : 'client-no-path', 'path' => $path, 'segments' => $segments];
}

/**
 * Resolve every client call and link callers onto endpoints.
 *
 * @param list<array<string, mixed>> $functions
 * @param array<string, array<string, mixed>> $endpoints
 * @return list<array<string, mixed>> functions with 'status' and per-call 'resolutions'
 */
function impact_link_clients(array $functions, array &$endpoints): array
{
    // A function is as resolved as its worst call:
    // mapped < ambiguous or order-dependent < anything unresolved.
    $rank = static fn (string $s): int => $s === 'mapped' ? 0
        : (in_array($s, ['client-ambiguous', 'client-order-dependent'], true) ? 1 : 2);
    foreach ($functions as &$fn) {
        $worst = 'mapped';
        foreach ($fn['calls'] as &$call) {
            $call['resolutions'] = [];
            $seen = [];
            foreach ($call['paths'] as $alt) {
                $fp = impact_fe_path($call, $alt);
                foreach ($call['methods'] ?? [null] as $method) {
                    $sig = $fp['path'] . ' ' . ($method ?? '?');
                    if (isset($seen[$sig])) {
                        continue;
                    }
                    $seen[$sig] = true;
                    $res = $fp['status'] === 'ok'
                        ? impact_resolve($endpoints, $fp['segments'], $method)
                        : ['status' => $fp['status'], 'routes' => [], 'outranked' => [], 'order' => null];
                    $call['resolutions'][] = ['method' => $method, 'path' => $fp['path']] + $res;
                    if ($rank($res['status']) > $rank($worst)) {
                        $worst = $res['status'];
                    }
                    $ref = ['function' => $fn['name'], 'file' => $fn['file'], 'line' => $fn['line'],
                        'call_line' => $call['line'], 'helper' => $call['helper'], 'path' => $fp['path'],
                        'status' => $res['status'], 'by_registration_order' => $res['order'] !== null];
                    if ($res['status'] === 'mapped') {
                        $endpoints[$res['routes'][0]]['clients'][] = $ref;
                    } elseif (in_array($res['status'], ['client-ambiguous', 'client-order-dependent'], true)) {
                        foreach ($res['routes'] as $k) {
                            $endpoints[$k]['possible_clients'][] = $ref;
                        }
                    }
                }
            }
            if ($call['truncated'] ?? false) {
                $worst = 'client-truncated';
            }
        }
        unset($call);
        $fn['status'] = $worst;
    }
    unset($fn);
    return $functions;
}

/*
|--------------------------------------------------------------------------
| HOOKS
|--------------------------------------------------------------------------
*/

/**
 * Every do_action / apply_filters (and *_ref_array) and add_action /
 * add_filter call in the plugins, by token walk. A name is a string
 * literal, or class constants and literals joined with `.` that resolve
 * exactly; anything else is dynamic.
 *
 * @param array<string, string> $plugins
 * @return array{hooks: array<string, array{fires: list<array<string, mixed>>, listens: list<array<string, mixed>>}>, dynamic: list<array<string, mixed>>, files: int}
 */
function impact_hooks(array $plugins, string $root): array
{
    $roots = array_values($plugins);
    $cross = collect_all_class_constants($roots, true);
    $names = array_merge(IMPACT_FIRE, IMPACT_LISTEN);
    $skipBefore = [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW];
    if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
        $skipBefore[] = T_NULLSAFE_OBJECT_OPERATOR;
    }
    $nameTokens = [T_STRING];
    if (defined('T_NAME_FULLY_QUALIFIED')) {
        $nameTokens[] = T_NAME_FULLY_QUALIFIED;
    }
    $hooks = [];
    $dynamic = [];
    $files = 0;
    foreach (iterate_plugin_php_files($roots, true) as $path) {
        $files++;
        $src = (string) file_get_contents($path);
        // No trailing \b: it would reject do_action_ref_array / apply_filters_ref_array.
        if (preg_match('/\b(?:do_action|apply_filters|add_action|add_filter)/', $src) !== 1) {
            continue;
        }
        $tokens = token_get_all($src);
        $consts = same_file_string_constants($tokens);
        $n = count($tokens);
        $prev = null;
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $before = $prev;
            $prev = $t;
            if (!is_array($t) || !in_array($t[0], $nameTokens, true)) {
                continue;
            }
            $fn = ltrim($t[1], '\\');
            if (!in_array($fn, $names, true) || (is_array($before) && in_array($before[0], $skipBefore, true))) {
                continue;
            }
            $j = skip_ws($tokens, $i + 1, $n);
            if ($j >= $n || $tokens[$j] !== '(') {
                continue;
            }
            $args = parse_call_args($tokens, $j + 1, $n);
            if ($args === []) {
                continue;
            }
            $site = [
                'plugin' => impact_plugin_of($path, $plugins), 'file' => impact_rel($path, $root),
                'line' => (int) $t[2], 'call' => $fn,
                'type' => strpos($fn, 'filter') !== false ? 'filter' : 'action',
                'role' => in_array($fn, IMPACT_FIRE, true) ? 'fire' : 'listen',
            ];
            if (in_array($fn, IMPACT_LISTEN, true)) {
                $site['callback'] = isset($args[1]) ? render_php_expression($args[1]) : null;
            }
            $name = resolve_string_arg(impact_short_class_names($args[0]), $consts, $cross);
            if ($name === null) {
                $dynamic[] = $site + ['kind' => 'hook-dynamic', 'name_expr' => render_php_expression($args[0]),
                    'pattern' => impact_hook_pattern($args[0])];
                continue;
            }
            $solid = array_values(array_filter($args[0],
                static fn ($x) => !(is_array($x) && in_array($x[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))));
            $literal = count($solid) === 1 && is_array($solid[0]) && $solid[0][0] === T_CONSTANT_ENCAPSED_STRING;
            $site['name_from'] = $literal ? 'literal' : 'constant';
            $hooks[$name] ??= ['fires' => [], 'listens' => []];
            $hooks[$name][$site['role'] === 'fire' ? 'fires' : 'listens'][] = $site;
        }
    }
    ksort($hooks);
    return ['hooks' => $hooks, 'dynamic' => $dynamic, 'files' => $files];
}

/**
 * `\Ns\Cls::CONST` is one PHP 8 name token, which resolve_string_arg()
 * does not read. The constants map is keyed by short class name, so hand
 * it the short name.
 *
 * @param list<mixed> $toks
 * @return list<mixed>
 */
function impact_short_class_names(array $toks): array
{
    $qualified = array_filter([defined('T_NAME_FULLY_QUALIFIED') ? T_NAME_FULLY_QUALIFIED : null,
        defined('T_NAME_QUALIFIED') ? T_NAME_QUALIFIED : null]);
    foreach ($toks as $i => $t) {
        if (is_array($t) && in_array($t[0], $qualified, true)) {
            $toks[$i] = [T_STRING, substr((string) strrchr('\\' . $t[1], '\\'), 1), $t[2]];
        }
    }
    return $toks;
}

/**
 * A regex for the names a dynamic hook expression can produce, from its
 * literal parts (`'bcc_' . $kind . '_changed'` → /^bcc_.*_changed$/).
 * Null when it has under four literal characters.
 *
 * @param list<mixed> $toks
 */
function impact_hook_pattern(array $toks): ?string
{
    $re = '';
    $lits = 0;
    foreach ($toks as $t) {
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        if ($t === '.' || $t === '"') {
            continue;
        }
        if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            $lit = $t[0] === T_CONSTANT_ENCAPSED_STRING ? trim($t[1], "'\"") : $t[1];
            $re .= preg_quote($lit, '/');
            $lits += strlen($lit);
            continue;
        }
        if (substr($re, -2) !== '.*') {
            $re .= '.*';
        }
    }
    return $lits >= 4 ? '/^' . $re . '$/' : null;
}

/**
 * Fired in one bcc plugin and listened to in a different one.
 *
 * @param array{fires: list<array<string, mixed>>, listens: list<array<string, mixed>>} $hook
 */
function impact_is_cross(array $hook): bool
{
    foreach ($hook['fires'] as $f) {
        foreach ($hook['listens'] as $l) {
            if ($f['plugin'] !== $l['plugin']) {
                return true;
            }
        }
    }
    return false;
}

/*
|--------------------------------------------------------------------------
| MODEL
|--------------------------------------------------------------------------
*/

/**
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function impact_model(array $in, bool $withRoutes): array
{
    $model = ['inputs' => $in, 'unresolved' => []];
    $h = impact_hooks($in['plugins'], $in['root']);
    if ($h['files'] === 0) {
        impact_fail('found no PHP files in the plugin trees', false);
    }
    $model['hooks'] = $h['hooks'];
    $model['hook_dynamic'] = $h['dynamic'];
    $model['php_files'] = $h['files'];
    if (!$withRoutes) {
        return $model;
    }

    $routes = impact_routes($in['plugins'], $in['root']);
    $endpoints = $routes['endpoints'];
    if ($endpoints === []) {
        impact_fail('parsed 0 register_rest_route() endpoints from the plugin trees', false);
    }
    $unregistered = impact_join_contract($endpoints, $in['contract'], $in['root']);
    $contractCount = count(parse_contract_endpoints($in['contract']));
    if ($contractCount === 0) {
        impact_fail('parsed 0 `#### `METHOD /path`` endpoints from the contract', false);
    }
    $scan = ts_scan_clients($in['api'], static fn (string $p) => impact_rel($p, $in['root']));
    if ($scan['functions'] === []) {
        impact_fail("found no client functions in {$in['api']}", false);
    }
    $functions = impact_link_clients($scan['functions'], $endpoints);

    $u = $routes['unresolved'];
    foreach ($functions as $fn) {
        foreach ($fn['calls'] as $call) {
            if ($call['truncated'] ?? false) {
                $u[] = ['kind' => 'client-truncated', 'file' => $fn['file'], 'line' => $call['line'],
                    'subject' => $fn['name'], 'detail' => "as written: {$call['written']}"];
            }
            foreach ($call['resolutions'] as $res) {
                if ($res['status'] === 'mapped') {
                    continue;
                }
                $detail = $res['routes'] === [] ? "as written: {$call['written']}" : 'routes: ' . implode(', ', $res['routes']);
                if ($res['order'] !== null) {
                    $detail .= '; registered at ' . implode(', ', array_map(
                        static fn ($s) => impact_site_text($s, false), $res['order']['sites']));
                }
                $u[] = ['kind' => $res['status'], 'file' => $fn['file'], 'line' => $call['line'],
                    'subject' => $fn['name'] . ': ' . ($res['method'] ?? '?') . ' ' . $res['path'], 'detail' => $detail];
            }
        }
    }
    foreach ($scan['loose'] as $l) {
        $u[] = ['kind' => 'client-no-path', 'file' => $l['file'], 'line' => $l['line'],
            'subject' => 'fetch helper call outside any function', 'detail' => 'not attributed to a client function'];
    }
    foreach ($scan['unreached'] as $l) {
        $u[] = ['kind' => 'client-no-path', 'file' => $l['file'], 'line' => $l['line'],
            'subject' => $l['name'] . ' (not exported)', 'detail' => 'fetches, but no exported function calls it'];
    }
    foreach ($endpoints as $key => $ep) {
        $reg = $ep['registrations'][0];
        if (!impact_has_client($endpoints, (string) $key)) {
            $u[] = ['kind' => 'route-no-client', 'file' => $reg['file'], 'line' => $reg['line'],
                'subject' => $key, 'detail' => (string) $reg['callback']];
        }
        if ($ep['contract'] === []) {
            $u[] = ['kind' => 'route-undocumented', 'file' => $reg['file'], 'line' => $reg['line'],
                'subject' => $key, 'detail' => (string) $reg['callback']];
        }
    }
    foreach ($unregistered as $e) {
        $u[] = ['kind' => 'contract-unregistered', 'file' => $e['file'], 'line' => $e['lineno'],
            'subject' => $e['method'] . ' ' . $e['raw'], 'detail' => 'no register_rest_route() for ' . $e['method'] . ' ' . $e['path']];
    }
    $model['endpoints'] = $endpoints;
    $model['contract_unregistered'] = $unregistered;
    $model['functions'] = $functions;
    $model['client_files'] = $scan['files'];
    $model['contract_count'] = $contractCount;
    $model['route_sites'] = $routes['sites'];
    $model['unresolved'] = array_merge($u, impact_hook_unresolved($model));
    return $model;
}

/**
 * A frontend call (definite or ambiguous) reaches the endpoint. A verb of an
 * EDITABLE-triple registration counts as called when any verb of the triple
 * is: one handler serves all three.
 *
 * @param array<string, array<string, mixed>> $endpoints
 */
function impact_has_client(array $endpoints, string $key): bool
{
    $ep = $endpoints[$key];
    if ($ep['clients'] !== [] || $ep['possible_clients'] !== []) {
        return true;
    }
    $triple = in_array($ep['method'], ['POST', 'PUT', 'PATCH'], true);
    foreach ($ep['registrations'] as $reg) {
        $triple = $triple && $reg['editable_triple'];
    }
    foreach ($triple ? ['POST', 'PUT', 'PATCH'] : [] as $m) {
        $sib = $endpoints[$m . ' ' . $ep['path']] ?? null;
        if ($sib !== null && ($sib['clients'] !== [] || $sib['possible_clients'] !== [])) {
            return true;
        }
    }
    return false;
}

/**
 * @param array<string, mixed> $model
 * @return list<array<string, mixed>>
 */
function impact_hook_unresolved(array $model): array
{
    $u = [];
    foreach ($model['hook_dynamic'] as $d) {
        $u[] = ['kind' => 'hook-dynamic', 'file' => $d['file'], 'line' => $d['line'],
            'subject' => "{$d['call']}({$d['name_expr']})", 'detail' => $d['plugin']];
    }
    foreach ($model['hooks'] as $name => $h) {
        if ($h['fires'] !== [] || $h['listens'] === []) {
            continue;
        }
        $maybe = [];
        foreach ($model['hook_dynamic'] as $d) {
            if ($d['role'] === 'fire' && $d['pattern'] !== null && preg_match($d['pattern'], $name) === 1) {
                $maybe[] = "{$d['file']}:{$d['line']}";
            }
        }
        $l = $h['listens'][0];
        $u[] = ['kind' => 'hook-external', 'file' => $l['file'], 'line' => $l['line'], 'subject' => $name,
            'detail' => count($h['listens']) . ' listener(s)'
                . ($maybe === [] ? '' : '; a dynamic fire site may produce it: ' . implode(', ', $maybe))];
    }
    return $u;
}

/*
|--------------------------------------------------------------------------
| COMMANDS
|--------------------------------------------------------------------------
| Each returns [exit code, data for --json, text lines].
*/

/**
 * @param array<string, mixed> $model
 * @return array{0: int, 1: mixed, 2: list<string>}
 */
function impact_cmd_summary(array $model): array
{
    $fnCounts = ['mapped' => 0, 'ambiguous' => 0, 'order_dependent' => 0, 'unresolved' => 0];
    foreach ($model['functions'] as $fn) {
        $fnCounts[match ($fn['status']) {
            'mapped' => 'mapped',
            'client-ambiguous' => 'ambiguous',
            'client-order-dependent' => 'order_dependent',
            default => 'unresolved',
        }]++;
    }
    $withClient = 0;
    foreach (array_keys($model['endpoints']) as $key) {
        $withClient += impact_has_client($model['endpoints'], (string) $key) ? 1 : 0;
    }
    $kinds = array_fill_keys(array_keys(IMPACT_KINDS), 0);
    foreach ($model['unresolved'] as $u) {
        $kinds[$u['kind']]++;
    }
    $fired = $listened = $fireSites = $listenSites = $cross = 0;
    foreach ($model['hooks'] as $h) {
        $fired += $h['fires'] !== [] ? 1 : 0;
        $listened += $h['listens'] !== [] ? 1 : 0;
        $fireSites += count($h['fires']);
        $listenSites += count($h['listens']);
        $cross += impact_is_cross($h) ? 1 : 0;
    }
    $data = [
        'root' => $model['inputs']['root'],
        'client_functions' => ['total' => count($model['functions'])] + $fnCounts,
        'client_modules' => $model['client_files'],
        'endpoints' => ['total' => count($model['endpoints']), 'with_client' => $withClient,
            'without_client' => count($model['endpoints']) - $withClient, 'register_rest_route_sites' => $model['route_sites']],
        'contract_endpoints' => $model['contract_count'],
        'hooks' => ['fired' => $fired, 'fire_sites' => $fireSites, 'listened' => $listened,
            'listen_sites' => $listenSites, 'cross_plugin' => $cross, 'dynamic_sites' => count($model['hook_dynamic'])],
        'php_files' => $model['php_files'],
        'unresolved' => $kinds,
    ];
    $c = $data['client_functions'];
    $e = $data['endpoints'];
    $h = $data['hooks'];
    $lines = [
        "bcc impact map, root {$data['root']}",
        "",
        "Frontend client functions in bcc-frontend/" . IMPACT_CLIENT_SCOPE . ": {$c['total']} (in {$data['client_modules']} modules)",
        "  mapped exactly (every call resolves to one route):  {$c['mapped']}",
        "  ambiguous (the route depends on a value):           {$c['ambiguous']}",
        "  order-dependent (registered in different files):    {$c['order_dependent']}",
        "  unresolved (a call has no route, see below):        {$c['unresolved']}",
        "REST endpoints registered (METHOD + path): {$e['total']} from {$e['register_rest_route_sites']} register_rest_route() sites",
        "  with a caller in " . IMPACT_CLIENT_SCOPE . ": {$e['with_client']}",
        "  without:                {$e['without_client']} (informational; callers outside " . IMPACT_CLIENT_SCOPE . " are not seen)",
        "Contract §4 endpoints: {$data['contract_endpoints']}",
        "Hooks ({$data['php_files']} PHP files): {$h['fired']} fired ({$h['fire_sites']} sites), {$h['listened']} listened ({$h['listen_sites']} sites)",
        "  cross-plugin: {$h['cross_plugin']}   dynamic sites: {$h['dynamic_sites']}",
        "",
        "Unresolved, by kind (`unresolved --kind <kind>` lists them):",
    ];
    foreach ($kinds as $k => $count) {
        $lines[] = sprintf('  %-23s %4d  %s', $k, $count, IMPACT_KINDS[$k]);
    }
    return [0, $data, $lines];
}

/**
 * Parse "GET /bcc/v1/x", "/x", "x/{id}" into [method|null, normalised full path].
 *
 * @param array<string, array<string, mixed>> $endpoints
 * @return array{0: ?string, 1: string}
 */
function impact_parse_route_query(string $q, array $endpoints): array
{
    $q = trim($q);
    $method = null;
    if (preg_match('/^(GET|POST|PUT|PATCH|DELETE|\*)\s+(.+)$/i', $q, $m) === 1) {
        $method = strtoupper($m[1]);
        $q = trim($m[2]);
    }
    $q = '/' . ltrim((string) preg_replace('#^/?wp-json/#', '', $q), '/');
    $known = false;
    foreach ($endpoints as $ep) {
        $segs = explode('/', $ep['path']);
        $ns = '/' . $segs[1] . '/' . ($segs[2] ?? '');
        $known = $known || strpos($q . '/', $ns . '/') === 0;
    }
    if (!$known) {
        $q = '/bcc/v1' . $q;
    }
    return [$method, rtrim(normalize_path($q), '/')];
}

/**
 * @param array<string, mixed> $model
 * @return array{0: int, 1: mixed, 2: list<string>}
 */
function impact_cmd_route(array $model, string $query): array
{
    $endpoints = $model['endpoints'];
    [$method, $path] = impact_parse_route_query($query, $endpoints);
    $methodOk = static fn (array $ep): bool => $method === null || $ep['method'] === $method || $ep['method'] === '*';
    $how = 'exact';
    $fits = [];
    $keys = array_keys(array_filter($endpoints, static fn ($ep) => $ep['path'] === $path && $methodOk($ep)));
    if ($keys === []) {
        $how = 'same path, different parameter names';
        $shape = static fn (string $p) => (string) preg_replace('/:[A-Za-z_][A-Za-z0-9_]*/', ':', $p);
        $keys = array_keys(array_filter($endpoints, static fn ($ep) => $shape($ep['path']) === $shape($path) && $methodOk($ep)));
    }
    if ($keys === []) {
        $how = 'pattern';
        $pieces = [];
        foreach (explode('/', ltrim($path, '/')) as $idx => $seg) {
            if ($idx > 0) {
                $pieces[] = ['lit', '/'];
            }
            $pieces[] = $seg !== '' && $seg[0] === ':' ? ['par', substr($seg, 1)] : ['lit', $seg];
        }
        // A query parameter fits only a route parameter (strict), so every fit
        // matches the same requests: WordPress picks by registration order.
        $fits = array_filter(impact_fits($endpoints, impact_fe_segments($pieces), true),
            static fn ($k) => $methodOk($endpoints[$k]), ARRAY_FILTER_USE_KEY);
        $keys = array_keys($fits);
    }
    $orderNote = [];
    if ($how === 'pattern' && count($keys) > 1) {
        $order = impact_registration_order($endpoints, $fits, $keys);
        $sites = implode('; ', array_map(static fn ($s) => impact_site_text($s), $order['sites']));
        $orderNote = [$order['first'] !== null
            ? "Several routes match; WordPress serves the first registered (one file, read top to bottom): {$order['first']}. Sites: {$sites}"
            : "Several routes match; WordPress serves whichever registers first, and they register in different files: {$sites}", ''];
    }
    $contractOnly = [];
    foreach ($model['contract_unregistered'] as $e) {
        if ($e['path'] === $path && ($method === null || $e['method'] === $method)) {
            $contractOnly[] = ['file' => $e['file'], 'line' => $e['lineno'], 'heading' => $e['method'] . ' ' . $e['raw']];
        }
    }
    $label = ($method ?? '*') . ' ' . $path;
    if ($keys === []) {
        $near = impact_near_routes($endpoints, $path);
        $lines = ["No registered route matches {$label}."];
        foreach ($contractOnly as $c) {
            $lines[] = "  contract entry with no registration: {$c['file']}:{$c['line']}  `{$c['heading']}`";
        }
        if ($near !== []) {
            $lines[] = 'Routes under the same prefix:';
            foreach ($near as $k) {
                $lines[] = '  ' . $k;
            }
        }
        return [1, ['query' => $label, 'match' => 'none', 'routes' => [], 'contract_only' => $contractOnly, 'near' => $near], $lines];
    }
    $lines = [];
    if ($how !== 'exact') {
        $lines[] = "No route is registered exactly as {$label}; matched by {$how}:";
        $lines[] = '';
    }
    $lines = array_merge($lines, $orderNote);
    $data = ['query' => $label, 'match' => $how, 'order_note' => $orderNote[0] ?? null, 'routes' => []];
    foreach ($keys as $k) {
        $ep = $endpoints[$k];
        $data['routes'][] = impact_endpoint_view($ep);
        $lines = array_merge($lines, impact_endpoint_text($ep), ['']);
    }
    return [0, $data, $lines];
}

/**
 * @param array<string, array<string, mixed>> $endpoints
 * @return list<string>
 */
function impact_near_routes(array $endpoints, string $path): array
{
    $want = explode('/', trim($path, '/'));
    $best = 3; // namespace (2 segments) + at least one more
    $near = [];
    foreach ($endpoints as $k => $ep) {
        $have = explode('/', trim($ep['path'], '/'));
        $common = 0;
        while (isset($want[$common], $have[$common]) && $want[$common] === $have[$common]) {
            $common++;
        }
        if ($common > $best) {
            $best = $common;
            $near = [];
        }
        if ($common === $best) {
            $near[] = (string) $k;
        }
    }
    return array_slice($near, 0, 20);
}

/**
 * @param array<string, mixed> $ep
 * @return array<string, mixed>
 */
function impact_endpoint_view(array $ep): array
{
    return [
        'route' => $ep['key'],
        'contract' => array_map(static fn ($c) => ['file' => $c['file'], 'line' => $c['lineno'],
            'heading' => $c['method'] . ' ' . $c['raw'], 'via' => $c['via'] ?? null], $ep['contract']),
        'registrations' => array_map(static function ($r) {
            unset($r['editable_triple'], $r['segment_set'], $r['string_sites']);
            return $r;
        }, $ep['registrations']),
        'client_scope' => 'bcc-frontend/' . IMPACT_CLIENT_SCOPE,
        'clients' => $ep['clients'],
        'possible_clients' => $ep['possible_clients'],
    ];
}

/**
 * @param array<string, mixed> $ep
 * @return list<string>
 */
function impact_endpoint_text(array $ep): array
{
    $lines = [$ep['key']];
    if ($ep['contract'] === []) {
        $lines[] = '  contract:   none (no §4 heading for this METHOD + path)';
    }
    foreach ($ep['contract'] as $c) {
        $via = isset($c['via']) ? "  (documented as {$c['via']}; same handler set)" : '';
        $lines[] = "  contract:   {$c['file']}:{$c['lineno']}  `{$c['method']} {$c['raw']}`{$via}";
    }
    foreach ($ep['registrations'] as $r) {
        $lines[] = "  registered: {$r['plugin']}  {$r['file']}:{$r['line']}" . ($r['class'] !== null ? "  class {$r['class']}" : '');
        $lines[] = '    callback:            ' . ($r['callback'] ?? '(none)') . "  (config at :{$r['config_line']})";
        $lines[] = '    permission_callback: ' . ($r['permission_callback'] ?? '(none)');
    }
    $lines[] = '  frontend callers (' . IMPACT_CLIENT_SCOPE . ' only): ' . count($ep['clients']);
    foreach ($ep['clients'] as $c) {
        $lines[] = "    {$c['function']}  {$c['file']}:{$c['line']}  (call :{$c['call_line']} {$c['helper']})"
            . ($c['by_registration_order'] ? '  [by registration order]' : '');
    }
    if ($ep['possible_clients'] !== []) {
        $lines[] = '  frontend calls that may hit it (ambiguous or order-dependent): ' . count($ep['possible_clients']);
        foreach ($ep['possible_clients'] as $c) {
            $lines[] = "    {$c['function']}  {$c['file']}:{$c['call_line']}  {$c['path']}  [{$c['status']}]";
        }
    }
    return $lines;
}

/**
 * @param array<string, mixed> $model
 * @return array{0: int, 1: mixed, 2: list<string>}
 */
function impact_cmd_client(array $model, string $name): array
{
    $hits = array_values(array_filter($model['functions'], static fn ($f) => $f['name'] === $name));
    if ($hits === []) {
        $similar = [];
        foreach ($model['functions'] as $f) {
            if (stripos($f['name'], $name) !== false || levenshtein(strtolower($f['name']), strtolower($name)) <= 3) {
                $similar[] = $f['name'];
            }
        }
        $lines = ["No client function named {$name} in the API modules."];
        if ($similar !== []) {
            $lines[] = 'Similar: ' . implode(', ', array_slice(array_unique($similar), 0, 15));
        }
        return [1, ['function' => $name, 'found' => false, 'similar' => $similar], $lines];
    }
    $lines = [];
    $data = [];
    foreach ($hits as $f) {
        $lines[] = "{$f['name']}  {$f['file']}:{$f['line']}  [" . ($f['status'] === 'mapped' ? 'mapped' : $f['status']) . ']';
        $view = ['function' => $f['name'], 'file' => $f['file'], 'line' => $f['line'], 'status' => $f['status'], 'calls' => []];
        foreach ($f['calls'] as $call) {
            $via = $call['via'] === [] ? '' : ' via ' . implode(' > ', $call['via']);
            $lines[] = "  call :{$call['line']} {$call['helper']}{$via}  as written: {$call['written']}";
            $callView = ['line' => $call['line'], 'helper' => $call['helper'], 'via' => $call['via'],
                'written' => $call['written'], 'resolutions' => []];
            foreach ($call['resolutions'] as $res) {
                $lines[] = '    ' . ($res['method'] ?? '?') . " {$res['path']}  ->  "
                    . ($res['status'] === 'mapped' ? $res['routes'][0] : "[{$res['status']}]"
                        . ($res['routes'] === [] ? '' : ' ' . implode(', ', $res['routes'])));
                if (($res['outranked'] ?? []) !== []) {
                    $lines[] = '       outranked (a placeholder is taken as a parameter value, not this literal): '
                        . implode(', ', $res['outranked']);
                }
                if (($res['order'] ?? null) !== null) {
                    $sites = implode('; ', array_map(static fn ($s) => impact_site_text($s), $res['order']['sites']));
                    $lines[] = $res['order']['first'] !== null
                        ? "       registration order decides (one file, read top to bottom; WordPress serves the first match): {$sites}"
                        : "       WordPress serves whichever registers first, and they register in different files: {$sites}";
                }
                if ($call['truncated'] ?? false) {
                    $lines[] = '       [client-truncated] more than ' . TS_MAX_ALTERNATIVES . ' path alternatives; the rest were not matched';
                }
                if ($res['status'] === 'mapped') {
                    $ep = $model['endpoints'][$res['routes'][0]];
                    foreach ($ep['registrations'] as $r) {
                        $lines[] = "       registered {$r['plugin']} {$r['file']}:{$r['line']}  callback " . ($r['callback'] ?? '(none)');
                    }
                    foreach ($ep['contract'] as $c) {
                        $lines[] = "       contract   {$c['file']}:{$c['lineno']}";
                    }
                }
                $callView['resolutions'][] = $res;
            }
            $view['calls'][] = $callView;
        }
        $data[] = $view;
    }
    return [0, $data, $lines];
}

/**
 * @param array<string, mixed> $hook
 * @return list<string>
 */
function impact_hook_text(string $name, array $hook): array
{
    $type = ($hook['fires'][0] ?? $hook['listens'][0])['type'];
    $lines = ["{$name}  ({$type}" . (impact_is_cross($hook) ? ', cross-plugin' : '')
        . ($hook['fires'] === [] ? ', external: no bcc plugin fires it' : '') . ')'];
    foreach ($hook['fires'] as $s) {
        $lines[] = sprintf('  fired     %-10s %s:%d  %s', $s['plugin'], $s['file'], $s['line'], $s['call']);
    }
    foreach ($hook['listens'] as $s) {
        $lines[] = sprintf('  listened  %-10s %s:%d  %s  %s', $s['plugin'], $s['file'], $s['line'], $s['call'], (string) $s['callback']);
    }
    return $lines;
}

/**
 * @param array<string, mixed> $model
 * @return array{0: int, 1: mixed, 2: list<string>}
 */
function impact_cmd_hooks(array $model, bool $all): array
{
    $data = [];
    $lines = [];
    foreach ($model['hooks'] as $name => $h) {
        if (!$all && !impact_is_cross($h)) {
            continue;
        }
        $data[$name] = $h + ['cross_plugin' => impact_is_cross($h)];
        $lines = array_merge($lines, impact_hook_text((string) $name, $h), ['']);
    }
    array_unshift($lines, ($all ? 'Hooks with a literal or constant name: ' : 'Hooks fired in one bcc plugin and listened to in another: ')
        . count($data), '');
    $lines[] = count($model['hook_dynamic']) . ' hook call(s) with a dynamic name are not joined: `unresolved --kind hook-dynamic`.';
    return [0, $data, $lines];
}

/**
 * @param array<string, mixed> $model
 * @return array{0: int, 1: mixed, 2: list<string>}
 */
function impact_cmd_hook(array $model, string $name): array
{
    $hook = $model['hooks'][$name] ?? null;
    $dyn = array_values(array_filter($model['hook_dynamic'],
        static fn ($d) => $d['pattern'] !== null && preg_match($d['pattern'], $name) === 1));
    if ($hook === null) {
        $lines = ["No do_action/apply_filters/add_action/add_filter call names {$name} literally."];
        foreach ($dyn as $d) {
            $lines[] = "  a dynamic site may: {$d['file']}:{$d['line']}  {$d['call']}({$d['name_expr']})";
        }
        return [1, ['hook' => $name, 'found' => false, 'maybe_dynamic' => $dyn], $lines];
    }
    $lines = impact_hook_text($name, $hook);
    foreach ($dyn as $d) {
        $lines[] = "  dynamic   {$d['plugin']} {$d['file']}:{$d['line']}  {$d['call']}({$d['name_expr']})  may also name it";
    }
    return [0, ['hook' => $name, 'cross_plugin' => impact_is_cross($hook)] + $hook + ['maybe_dynamic' => $dyn], $lines];
}

/**
 * @param array<string, mixed> $model
 * @return array{0: int, 1: mixed, 2: list<string>}
 */
function impact_cmd_unresolved(array $model, ?string $kind): array
{
    if ($kind !== null && !isset(IMPACT_KINDS[$kind])) {
        impact_fail("unknown kind: {$kind} (one of: " . implode(', ', array_keys(IMPACT_KINDS)) . ')');
    }
    $items = array_values(array_filter($model['unresolved'], static fn ($u) => $kind === null || $u['kind'] === $kind));
    usort($items, static fn ($a, $b) => [$a['kind'], $a['file'], $a['line'], $a['subject']] <=> [$b['kind'], $b['file'], $b['line'], $b['subject']]);
    $lines = [];
    $current = null;
    foreach ($items as $u) {
        if ($u['kind'] !== $current) {
            $current = $u['kind'];
            $count = count(array_filter($items, static fn ($x) => $x['kind'] === $current));
            $lines[] = '';
            $lines[] = "{$current} ({$count}): " . IMPACT_KINDS[$current];
        }
        $lines[] = "  {$u['file']}:{$u['line']}  {$u['subject']}" . ($u['detail'] !== '' ? "  | {$u['detail']}" : '');
    }
    if ($items === []) {
        $lines[] = 'Nothing unresolved' . ($kind !== null ? " of kind {$kind}" : '') . '.';
    }
    return [0, $items, $lines];
}

/*
|--------------------------------------------------------------------------
| MAIN
|--------------------------------------------------------------------------
*/

/** @param list<string> $argv */
function impact_main(array $argv): int
{
    $p = impact_parse_argv($argv);
    if (isset($p['opts']['help'])) {
        fwrite(STDOUT, impact_usage());
        return 0;
    }
    $cmd = $p['cmd'];
    $arg = implode(' ', $p['args']);
    $needsArg = ['route', 'client', 'hook'];
    if (!in_array($cmd, ['summary', 'route', 'client', 'hooks', 'hook', 'unresolved', 'tests'], true)) {
        impact_fail($cmd === '' ? 'no command given' : "unknown command: {$cmd}");
    }
    if (in_array($cmd, $needsArg, true) && $arg === '') {
        impact_fail("{$cmd} needs an argument");
    }
    $targets = $p['args'];
    if (isset($p['opts']['files-from'])) {
        $list = @file((string) $p['opts']['files-from'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($list === false) {
            impact_fail("cannot read --files-from {$p['opts']['files-from']}", false);
        }
        $targets = array_merge($targets, array_values(array_filter(array_map('trim', $list), static fn ($l) => $l !== '' && $l[0] !== '#')));
    }
    foreach ((array) ($p['opts']['diff'] ?? []) as $spec) {
        if (preg_match('/^(bcc-core|bcc-search|bcc-trust|bcc-frontend):(.+)$/', (string) $spec, $m) !== 1) {
            impact_fail("--diff needs <repo>:<file>, repo one of bcc-core, bcc-search, bcc-trust, bcc-frontend (got {$spec})");
        }
        $text = $m[2] === '-' ? stream_get_contents(STDIN) : @file_get_contents($m[2]);
        if ($text === false) {
            impact_fail("cannot read --diff {$m[2]}", false);
        }
        $targets = array_merge($targets, it_diff_targets($m[1], (string) $text));
    }
    if ($cmd === 'tests' && $targets === []) {
        impact_fail('tests needs at least one target (or --files-from, or a --diff with changed files)');
    }
    $hooksOnly = in_array($cmd, ['hooks', 'hook'], true);
    $model = impact_model(impact_inputs($p['opts'], !$hooksOnly), !$hooksOnly);
    switch ($cmd) {
        case 'summary':
            [$code, $data, $lines] = impact_cmd_summary($model);
            break;
        case 'route':
            [$code, $data, $lines] = impact_cmd_route($model, $arg);
            break;
        case 'client':
            [$code, $data, $lines] = impact_cmd_client($model, $arg);
            break;
        case 'hooks':
            [$code, $data, $lines] = impact_cmd_hooks($model, isset($p['opts']['all']));
            break;
        case 'hook':
            [$code, $data, $lines] = impact_cmd_hook($model, $arg);
            break;
        case 'tests':
            $data = it_report(it_build($model, $targets));
            $lines = it_text($data);
            $code = in_array(true, array_column($data['targets'], 'resolved'), true) ? 0 : 1;
            break;
        default:
            $kind = isset($p['opts']['kind']) ? (string) $p['opts']['kind'] : null;
            [$code, $data, $lines] = impact_cmd_unresolved($model, $kind);
    }
    if (isset($p['opts']['json'])) {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            impact_fail('could not encode JSON: ' . json_last_error_msg(), false);
        }
        fwrite(STDOUT, $json . "\n");
    } else {
        fwrite(STDOUT, implode("\n", $lines) . "\n");
    }
    return $code;
}

exit(impact_main($argv));
