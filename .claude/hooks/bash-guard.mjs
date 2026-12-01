#!/usr/bin/env node
// bash-guard.mjs: Claude Code PreToolUse hook for the Bash and PowerShell tools.
// (On Windows, Claude can run shell commands through either tool, so both are matched.
// git/gh arguments look the same in PowerShell; PowerShell-only syntax is never blocked.)
//
// BLOCKS (exit 2, reason on stderr) commands that bypass required verification:
//   - git commit/merge/rebase/cherry-pick/revert/am/pull with --no-verify,
//     `git commit -n`, `-c core.hooksPath=...`        (skips git hooks)
//   - any git command with --no-gpg-sign               (skips signing)
//   - git push --force / -f / --force-with-lease / --mirror / +refspec
//                                                      (rewrites a pushed branch;
//                                                       voids reviews at that head)
//   - gh pr merge --admin                              (skips branch protection)
//   - gh api writes to branch protection or rulesets   (changes repo protection)
//   - gh api writes to pending_deployments or to       (approves a production
//     environments, the matching GraphQL mutations,     deploy for the owner, or
//     and the same writes through curl, wget,           changes its protection,
//     Invoke-RestMethod/-WebRequest, cmd /c,            secrets or variables)
//     powershell/pwsh -Command|-EncodedCommand and
//     gh alias set
//     (python -c / node -e and a signed-in browser stay procedural:
//      agents never approve a deployment by any route)
//
// REPORTS ONLY (never blocks): a test/lint/type-check command piped into
// `tail`/`head` without `pipefail`. That pipeline reports tail's exit status,
// not the test's. One JSON line per occurrence goes to
// ${BCC_AGENT_LOG_DIR:-~/.agent-logs}/hook-reports/masked-exit-code.jsonl
// (tool names only, never the command text). Use scripts/run-logged.sh instead.
//
// Matching is on shell-parsed words, not raw text: a quoted commit message or
// a heredoc body that merely mentions `--no-verify` is not a flag and is allowed.
// If the command cannot be parsed (for example unbalanced quotes), the hook
// allows it: the shell would reject it anyway.
//
// Manual and test use:  node .claude/hooks/bash-guard.mjs --check '<command>'
// Codex has no hook system. The same rules bind it through AGENTS.md, and CI
// branch protection is the shared backstop.

import { readFileSync, mkdirSync, appendFileSync, statSync, renameSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { join, resolve, isAbsolute } from 'node:path';

// ---------- parsing ----------

export function stripHeredocs(src) {
  const out = [];
  const pending = [];
  for (const line of src.split(/\r?\n/)) {
    if (pending.length) {
      const d = pending[0];
      if ((d.dash ? line.replace(/^\t+/, '') : line) === d.word) pending.shift();
      continue;
    }
    out.push(line);
    // <<EOF, <<-EOF, <<'EOF', <<"EOF", <<\EOF; delimiters may contain hyphens.
    const re = /<<(-?)\s*\\?(['"]?)([A-Za-z_][A-Za-z0-9_-]*)\2/g;
    let m;
    while ((m = re.exec(line))) {
      if (m.index > 0 && line[m.index - 1] === '<') continue; // here-string <<<
      pending.push({ dash: m[1] === '-', word: m[3] });
    }
  }
  return out.join('\n');
}

// A `$` or backtick the shell will NOT expand (single-quoted or escaped) is kept
// as a private-use mark, so "is this a shell expansion?" can be answered later.
// Restore the real characters before handing a string to another shell
// (bash -c '…', cmd /c, PowerShell, a gh alias), which does expand them.
const LIT_DOLLAR = '';
const LIT_TICK = '';
function literalMarks(s) { return s.replace(/\$/g, LIT_DOLLAR).replace(/`/g, LIT_TICK); }
function realChars(s) { return String(s).replace(//g, '$').replace(//g, '`'); }

// The heredoc bodies, each with the line that opened it, so a body can be
// checked as the stdin of the command on that line (e.g. `gh api graphql --input -`).
export function collectHeredocs(src) {
  const docs = [];
  const pending = [];
  for (const line of src.split(/\r?\n/)) {
    if (pending.length) {
      const d = pending[0];
      if ((d.dash ? line.replace(/^\t+/, '') : line) === d.word) { docs.push({ opener: d.opener, body: d.body.join('\n') }); pending.shift(); continue; }
      d.body.push(line);
      continue;
    }
    const re = /<<(-?)\s*\\?(['"]?)([A-Za-z_][A-Za-z0-9_-]*)\2/g;
    let m;
    while ((m = re.exec(line))) {
      if (m.index > 0 && line[m.index - 1] === '<') continue; // here-string <<<
      pending.push({ dash: m[1] === '-', word: m[3], opener: line, body: [] });
    }
  }
  return docs;
}

export function splitCommands(src) {
  const cmds = [];
  let words = [];
  let cur = null;
  let piped = false;
  const pushWord = () => { if (cur !== null) { words.push(cur); cur = null; } };
  const endCmd = (nextPiped) => {
    pushWord();
    if (words.length) cmds.push({ words, piped });
    words = [];
    piped = nextPiped;
  };
  const n = src.length;
  let i = 0;
  while (i < n) {
    const c = src[i];
    if (c === "'") {
      const j = src.indexOf("'", i + 1);
      if (j < 0) throw new Error('unbalanced single quote');
      cur = (cur ?? '') + literalMarks(src.slice(i + 1, j));  // single quotes: nothing expands
      i = j + 1;
    } else if (c === '"') {
      let j = i + 1;
      let s = '';
      while (j < n && src[j] !== '"') {
        if (src[j] === '\\' && j + 1 < n && '"\\$`\n'.includes(src[j + 1])) { s += literalMarks(src[j + 1]); j += 2; }
        else { s += src[j]; j += 1; }
      }
      if (j >= n) throw new Error('unbalanced double quote');
      cur = (cur ?? '') + s;
      i = j + 1;
    } else if (c === '\\') {
      if (i + 1 < n && src[i + 1] !== '\n') cur = (cur ?? '') + literalMarks(src[i + 1]);
      i += 2;
    } else if (c === '#' && cur === null) {
      const j = src.indexOf('\n', i);
      i = j < 0 ? n : j;
    } else if (c === ' ' || c === '\t' || c === '\r') {
      pushWord(); i += 1;
    } else if (c === '\n' || c === ';' || c === '(' || c === ')' || c === '`') {
      endCmd(false); i += 1;
    } else if (c === '$' && src[i + 1] === '(') {
      endCmd(false); i += 2;
    } else if (c === '|') {
      if (src[i + 1] === '|') { endCmd(false); i += 2; } else { endCmd(true); i += src[i + 1] === '&' ? 2 : 1; }
    } else if (c === '&') {
      if (src[i - 1] === '>' || src[i + 1] === '>') { cur = (cur ?? '') + c; i += 1; }   // 2>&1, &>
      else if (src[i + 1] === '&') { endCmd(false); i += 2; }
      else { endCmd(false); i += 1; }
    } else {
      cur = (cur ?? '') + c; i += 1;
    }
  }
  endCmd(false);
  return cmds;
}

const PREFIX_WORDS = new Set(['{', '}', '!', 'then', 'do', 'else', 'elif', 'if', 'while', 'until',
  'time', 'command', 'builtin', 'exec', 'nohup', 'sudo']);

function normalize(words) {
  let k = 0;
  for (;;) {
    const w = words[k];
    if (w === undefined) break;
    if (PREFIX_WORDS.has(w) || /^[A-Za-z_][A-Za-z0-9_]*=/.test(w)) { k += 1; continue; }
    if (w === 'env') {                              // env [-i] [-u NAME] [NAME=v]... cmd
      k += 1;
      while (k < words.length && (words[k].startsWith('-') || /^[A-Za-z_][A-Za-z0-9_]*=/.test(words[k]))) {
        k += (words[k] === '-u' || words[k] === '--unset' || words[k] === '-C' || words[k] === '--chdir') ? 2 : 1;
      }
      continue;
    }
    if (w === 'timeout') {                          // timeout [opts] DURATION cmd
      k += 1;
      while (k < words.length && words[k].startsWith('-')) k += (words[k] === '-s' || words[k] === '-k' || words[k] === '--signal' || words[k] === '--kill-after') ? 2 : 1;
      k += 1;                                       // the duration
      continue;
    }
    if (w === 'nice') {                             // nice [-n N] cmd
      k += 1;
      if (words[k] === '-n') k += 2; else if (/^-n?\d+$/.test(words[k] ?? '')) k += 1;
      continue;
    }
    break;
  }
  const rest = words.slice(k);
  if (!rest.length) return null;
  const prog = rest[0].replace(/\\/g, '/').split('/').pop().toLowerCase().replace(/\.exe$/, '');
  return { prog, args: rest.slice(1) };
}

// ---------- rules ----------

const GIT_GLOBAL_WITH_VALUE = new Set(['-C', '--git-dir', '--work-tree', '--namespace', '--exec-path', '--super-prefix']);
const HOOKED_SUBCOMMANDS = new Set(['commit', 'merge', 'rebase', 'cherry-pick', 'revert', 'am', 'pull']);
const COMMIT_SHORT_WITH_VALUE = new Set(['m', 'F', 'C', 'c', 't']);
const COMMIT_SHORT_OPTIONAL_ATTACHED = new Set(['S', 'u']);
const COMMIT_LONG_WITH_VALUE = new Set(['--message', '--file', '--reuse-message', '--reedit-message', '--template',
  '--author', '--date', '--fixup', '--squash', '--cleanup', '--trailer', '--pathspec-from-file']);
const PUSH_LONG_WITH_VALUE = new Set(['--repo', '--receive-pack', '--exec', '--push-option']);

// git accepts any unambiguous abbreviation of a long option (`--no-veri`,
// `--force-w`, `--mirr`). Treat a long option of 6+ characters that is a
// prefix of a banned one as that option. An ambiguous prefix makes git fail
// anyway, so blocking it costs nothing.
function longAs(token, banned) {
  const name = token.split('=')[0];
  if (!name.startsWith('--')) return null;
  for (const b of banned) {
    if (name === b || (name.length >= 6 && b.startsWith(name))) return b;
  }
  return null;
}

function gitViolations(args) {
  const v = [];
  let i = 0;
  while (i < args.length && args[i].startsWith('-')) {
    const a = args[i];
    if (a === '-c') {
      if (/^core\.hookspath=/i.test(args[i + 1] ?? '')) v.push('`git -c core.hooksPath=...` replaces the git hooks');
      i += 2; continue;
    }
    if (/^--config-env=core\.hookspath=/i.test(a)) { v.push('`--config-env=core.hooksPath` replaces the git hooks'); i += 1; continue; }
    i += GIT_GLOBAL_WITH_VALUE.has(a) ? 2 : 1;
  }
  const sub = args[i];
  const rest = args.slice(i + 1);
  if (!sub) return v;

  if (sub === 'config') {                           // setting core.hooksPath (not reading or unsetting it)
    const at = rest.findIndex((a) => /^core\.hookspath$/i.test(a));
    const unset = rest.some((a) => /^--unset(-all)?$/.test(a));
    const isGet = rest.some((a) => /^--get(-all|-regexp)?$/.test(a));
    if (at >= 0 && !unset && !isGet && rest[at + 1] !== undefined) v.push('`git config core.hooksPath <dir>` replaces the git hooks');
    return v;
  }

  const valueFree = [];
  for (let k = 0; k < rest.length; k += 1) {
    const a = rest[k];
    if (a === '--') break;
    if (sub === 'commit') {
      if (a.startsWith('--')) {
        if (COMMIT_LONG_WITH_VALUE.has(a)) k += 1;
        valueFree.push(longAs(a, ['--no-verify', '--no-gpg-sign']) ?? a);
        continue;
      }
      if (a.startsWith('-') && a.length > 1) {
        for (let p = 1; p < a.length; p += 1) {
          const ch = a[p];
          if (ch === 'n') { v.push('`git commit -n` skips the git hooks'); break; }
          if (COMMIT_SHORT_WITH_VALUE.has(ch)) { if (p === a.length - 1) k += 1; break; }
          if (COMMIT_SHORT_OPTIONAL_ATTACHED.has(ch)) break;
        }
        continue;
      }
      continue;
    }
    if (sub === 'push') {
      const forced = a.startsWith('--') ? longAs(a, ['--force', '--force-with-lease', '--mirror']) : null;
      if (forced) {
        v.push(`\`git push ${forced}\` rewrites a pushed branch and voids reviews at that head`);
      } else if (a.startsWith('--')) {
        if (PUSH_LONG_WITH_VALUE.has(a)) k += 1;
        valueFree.push(longAs(a, ['--no-verify', '--no-gpg-sign']) ?? a);
      } else if (a.startsWith('-') && a.length > 1) {
        for (let p = 1; p < a.length; p += 1) {
          if (a[p] === 'f') { v.push('`git push -f` rewrites a pushed branch and voids reviews at that head'); break; }
          if (a[p] === 'o') { if (p === a.length - 1) k += 1; break; }
        }
      } else if (a.startsWith('+')) {
        v.push(`\`git push ... ${a}\` (a + refspec) force-pushes that branch`);
      }
      valueFree.push(a);
      continue;
    }
    valueFree.push(a.startsWith('--') ? (longAs(a, ['--no-verify', '--no-gpg-sign']) ?? a) : a);
  }
  if (valueFree.includes('--no-verify') && (HOOKED_SUBCOMMANDS.has(sub) || sub === 'push')) {
    v.push(`\`git ${sub} --no-verify\` skips the git hooks`);
  }
  if (valueFree.includes('--no-gpg-sign')) v.push(`\`git ${sub} --no-gpg-sign\` skips commit signing`);
  return v;
}

const GH_API_WITH_VALUE = new Set(['-X', '--method', '-f', '--raw-field', '-F', '--field', '-H', '--header', '--input',
  '-q', '--jq', '-t', '--template', '--hostname', '--cache', '-p', '--preview']);

function ghViolations(allArgs, ctx = { cwd: process.cwd(), heredocs: [] }) {
  const v = [];
  // gh accepts -R/--repo before the subcommand: `gh -R owner/repo pr merge ...`.
  let s = 0;
  while (s < allArgs.length && allArgs[s].startsWith('-')) s += (allArgs[s] === '-R' || allArgs[s] === '--repo') ? 2 : 1;
  const args = allArgs.slice(s);
  const admin = allArgs.some((a) => a === '--admin' || (a.startsWith('--admin=') && !/^--admin=(false|0)$/i.test(a)));
  if (args[0] === 'pr' && args[1] === 'merge' && admin) {
    v.push('`gh pr merge --admin` skips branch protection (required checks and reviews)');
  }
  if (args[0] === 'alias' && args[1] === 'set') {
    // `gh alias set NAME 'api -X POST …'` (or a `!shell` expansion) hides the call behind a name.
    const positional = args.slice(2).filter((a) => a === '-' || !a.startsWith('-'));
    let expansion = positional[1];
    if (expansion === '-') {                          // `gh alias set NAME -` reads the expansion from stdin
      const docs = stdinFor(ctx, /\bgh\b[^\n|;&]*\balias\s+set\b/);
      if (docs === null) { v.push('`gh alias set NAME -` reads its expansion from stdin, which this hook cannot see; pass it as an argument instead'); expansion = undefined; }
      else expansion = docs.trim();
    }
    if (typeof expansion === 'string') {
      expansion = realChars(expansion);
      const inner = expansion.startsWith('!') ? evaluate(expansion.slice(1), { cwd: ctx.cwd }) : evaluate(`gh ${expansion}`, { cwd: ctx.cwd });
      for (const iv of inner.violations) v.push(`\`gh alias set\` hides: ${iv}`);
    }
  }
  if (args[0] === 'api') {
    let method = null;
    let hasBody = false;
    let endpoint = null;
    const sources = [];                               // where a GraphQL query comes from
    const take = (flag, val) => {
      const s = String(val ?? '');
      if (['-X', '--method'].includes(flag)) method = s.replace(/^=/, '').toUpperCase();
      if (['-f', '--raw-field', '-F', '--field'].includes(flag)) {
        hasBody = true;
        const eq = s.indexOf('=');
        if (eq > 0 && s.slice(0, eq) === 'query') {  // other fields are GraphQL variables, not the operation
          const q = s.slice(eq + 1);
          const typed = flag === '-F' || flag === '--field';
          if (typed && q === '@-') sources.push({ src: 'stdin' });
          else if (typed && q.startsWith('@')) sources.push({ src: 'file', val: q.slice(1) });
          else sources.push({ src: 'text', val: q });
        }
      }
      if (flag === '--input') { hasBody = true; sources.push(s === '-' ? { src: 'stdin' } : { src: 'file', val: s }); }
    };
    for (let k = 1; k < args.length; k += 1) {
      const a = args[k];
      if (a.startsWith('--')) {
        const [flag, attached] = a.includes('=') ? [a.slice(0, a.indexOf('=')), a.slice(a.indexOf('=') + 1)] : [a, null];
        if (GH_API_WITH_VALUE.has(flag)) {
          const val = attached ?? args[k + 1];
          if (attached === null) k += 1;
          take(flag, val);
        }
        continue;
      }
      if (a.startsWith('-') && a.length > 1) {
        // Short flags as gh's parser (pflag) reads them: boolean flags may be
        // clustered (-iX POST, -iXPOST) and a value-taking flag takes the rest
        // of the token, with or without "=" (-fstate=approved, -X=PUT).
        for (let p = 1; p < a.length; p += 1) {
          const flag = `-${a[p]}`;
          if (GH_API_WITH_VALUE.has(flag)) {
            const restOfToken = a.slice(p + 1);
            const val = restOfToken !== '' ? restOfToken.replace(/^=/, '') : args[k + 1];
            if (restOfToken === '') k += 1;
            take(flag, val);
            break;
          }
        }
        continue;
      }
      if (endpoint === null) endpoint = a;
    }
    const effective = method ?? (hasBody ? 'POST' : 'GET');
    if (endpoint) v.push(...protectedWrite(`gh api ${effective} ${endpoint}`, endpoint, effective));
    if (endpoint === 'graphql' || /\/graphql(\?|$)/.test(endpoint ?? '')) {
      v.push(...graphqlViolations('gh api graphql', sources, ctx, /\bgh\b[^\n|;&]*\bapi\b[^\n|;&]*\bgraphql\b/));
    }
  }
  return v;
}

// The heredoc bodies that feed the command (matched by `re`, which names the
// command itself, on the line that opened them), joined; null when there are
// none. A heredoc opened by another command on another line is not its stdin.
function stdinFor(ctx, re) {
  const bodies = (ctx.heredocs ?? []).filter((d) => re.test(d.opener)).map((d) => d.body);
  return bodies.length ? bodies.join('\n') : null;
}

// GraphQL mutations do the same writes as the REST paths. Check the query
// text wherever it comes from; fail closed when the hook can't see it
// (a pipe or redirect, an unreadable file, a shell expansion).
function graphqlViolations(label, sources, ctx, stdinRe) {
  const texts = [];
  let unseen = null;
  for (const s of sources) {
    // /dev/stdin and friends are stdin, not a file: reading them here would see the hook's own (empty) input.
    const isStdin = s.src === 'stdin' || (s.src === 'file' && /^(\/dev\/stdin|\/dev\/fd\/0|\/proc\/self\/fd\/0)$/.test(s.val));
    if (isStdin) {
      const body = stdinFor(ctx, stdinRe);
      if (body === null) unseen = 'stdin (a pipe or redirect)'; else texts.push(body);
    } else if (s.src === 'file') {
      const text = readMaybeMsysPath(realChars(s.val), ctx.cwd);
      if (text === null) unseen = s.val; else texts.push(text);
    } else {
      if (/\$\(|`|\$\{?[A-Za-z_]/.test(s.val)) unseen = 'a shell expansion';
      texts.push(s.val);
    }
  }
  if (texts.some((t) => PROTECTED_MUTATIONS.test(t))) {
    return [`\`${label}\` mutation approves a deployment or changes environment, branch or ruleset protection, which is the owner's alone`];
  }
  if (unseen !== null) {
    return [`\`${label}\` sends a query from ${unseen}, which this hook cannot read to check it; pass the query inline instead`];
  }
  return [];
}

// Resolve a `cd` target or a file argument. On Windows a Git Bash path
// (/c/Users/..., /tmp/...) is not a path Node can open, so try its Windows forms;
// a relative path is relative to the command's working directory.
function msysForms(p) {
  const forms = [p];
  if (process.platform === 'win32') {
    const drive = p.match(/^\/([A-Za-z])(\/(.*))?$/);
    if (drive) forms.push(`${drive[1]}:/${drive[3] ?? ''}`);
    if (p === '/tmp' || p.startsWith('/tmp/')) forms.push(join(tmpdir(), p.slice(5)));
  }
  return forms;
}
function readMaybeMsysPath(p, cwd = process.cwd()) {
  const candidates = isAbsolute(p) || /^\/[A-Za-z](\/|$)/.test(p) || p.startsWith('/') ? msysForms(p) : [resolve(cwd, p)];
  for (const c of candidates) {
    try { return readFileSync(c, 'utf8'); } catch { /* try the next form */ }
  }
  return null;
}
function resolveCwd(cwd, p) {
  if (!(isAbsolute(p) || p.startsWith('/'))) return resolve(cwd, p);
  const forms = msysForms(p);
  return forms[forms.length - 1];
}

// Writes that are the owner's alone. All agents share the owner's GitHub
// account, so the API would let an agent click "Approve" on a production
// deploy, or loosen protection, for him. Reads stay allowed.
const PROTECTED_MUTATIONS = /\b(approveDeployments|rejectDeployments|(create|update|delete)Environment|(create|update|delete)BranchProtectionRule|(create|update|delete)RepositoryRuleset)\b/;
function protectedWrite(label, path, method) {
  const v = [];
  if (method === 'GET' || method === 'HEAD') return v;
  if (/(branches\/[^?\s]+\/protection|\/rulesets(\/|$|\?))/.test(path)) {
    v.push(`\`${label}\` changes repository protection settings`);
  }
  // Production deploys wait for the owner's approval (the `production`
  // environment's required reviewer).
  if (/(actions\/runs\/[^/?\s]+\/pending_deployments|(^|\/)environments(\/|$|\?))/.test(path)) {
    v.push(`\`${label}\` approves a deployment or changes an environment's protection, secrets or variables, which is the owner's alone`);
  }
  return v;
}

// curl / wget / Invoke-RestMethod / Invoke-WebRequest against the GitHub API.
const HTTP_CLIENTS = new Set(['curl', 'wget', 'invoke-restmethod', 'irm', 'invoke-webrequest', 'iwr']);
// curl short options that take a value (the rest of the token, or the next word).
const CURL_SHORT_WITH_VALUE = new Set('HuoAbcCeEKmrwxyYzDQU'.split(''));
const prefixOf = (name, full, min) => name.length >= min && full.startsWith(name);
function bodySource(val) {                          // curl/wget/PowerShell body: @- stdin, @file, or text
  const s = String(val ?? '');
  if (s === '@-' || s === '-') return { src: 'stdin' };
  if (s.startsWith('@')) return { src: 'file', val: s.slice(1) };
  return { src: 'text', val: s };
}
function httpViolations(prog, args, ctx = { cwd: process.cwd(), heredocs: [] }) {
  let method = null;
  let hasBody = false;
  const urls = [];
  const bodies = [];
  const isPs = prog !== 'curl' && prog !== 'wget';
  for (let k = 0; k < args.length; k += 1) {
    const a = args[k];
    // PowerShell parameters, abbreviated or with ":" (-Me Delete, -Method:Delete). They apply to
    // Invoke-RestMethod/-WebRequest and to Windows PowerShell's curl/wget aliases of Invoke-WebRequest.
    const ps = a.match(/^-([A-Za-z]{2,})(?::(.*))?$/);
    // For real curl/wget a short word is an option cluster (-in, -inf, -sS), not -InFile;
    // only a long name (4+ letters), -Uri, or a "-Name:value" is read as a PowerShell parameter.
    if (ps && (isPs || ps[1].length >= 4 || ps[1].toLowerCase() === 'uri' || ps[2] !== undefined)) {
      const name = ps[1].toLowerCase();
      const val = () => {
        const x = ps[2] !== undefined ? ps[2] : args[++k];
        if (/api\.github\.com/i.test(String(x ?? '')) && !prefixOf(name, 'uri', 2)) urls.push(String(x)); // never lose a URL
        return x;
      };
      if (prefixOf(name, 'method', 2) || prefixOf(name, 'custommethod', 2)) { method = String(val() ?? '').toUpperCase(); continue; }
      if (prefixOf(name, 'body', 2)) { hasBody = true; bodies.push(bodySource(val())); continue; }
      if (prefixOf(name, 'infile', 2)) { hasBody = true; bodies.push({ src: 'file', val: String(val() ?? '') }); continue; }
      if (prefixOf(name, 'uri', 2)) { urls.push(String(val() ?? '')); continue; }
      if (isPs) continue;
    }
    if (prog === 'curl' && a.startsWith('--')) {
      const eq = a.indexOf('=');
      const flag = eq > 0 ? a.slice(0, eq) : a;
      const val = () => (eq > 0 ? a.slice(eq + 1) : args[++k]);
      if (flag === '--request') { method = String(val() ?? '').toUpperCase(); continue; }
      if (flag === '--get') { method = 'GET'; continue; }
      if (flag === '--head') { method = 'HEAD'; continue; }
      if (/^--(data(-raw|-binary|-urlencode|-ascii)?|json|form|form-string|upload-file)$/.test(flag)) { hasBody = true; bodies.push(bodySource(val())); continue; }
      if (flag === '--url') { urls.push(String(val() ?? '')); continue; }
      if (/^--(header|user|output|user-agent|cookie|cookie-jar|referer|config|max-time|retry|connect-timeout|cert|key|proxy|write-out|resolve|cacert)$/.test(flag) && eq < 0) k += 1;
      continue;
    }
    if (prog === 'curl' && /^-[A-Za-z]/.test(a)) {
      // Clusters: -sSX DELETE, -sXPUT, -sd @body.
      for (let q = 1; q < a.length; q += 1) {
        const ch = a[q];
        const rest = a.slice(q + 1);
        const val = () => (rest !== '' ? rest : args[++k]);
        if (ch === 'X') { method = String(val() ?? '').toUpperCase(); break; }
        if (ch === 'd' || ch === 'F' || ch === 'T') { hasBody = true; bodies.push(bodySource(val())); break; }
        if (ch === 'G') { method = 'GET'; continue; }
        if (ch === 'I') { method = 'HEAD'; continue; }
        if (CURL_SHORT_WITH_VALUE.has(ch)) { val(); break; }
      }
      continue;
    }
    if (prog === 'wget') {
      if (a === '--method') { method = String(args[++k] ?? '').toUpperCase(); continue; }
      if (/^--method=/.test(a)) { method = a.slice(9).toUpperCase(); continue; }
      const wb = a.match(/^--(post|body)-(data|file)(?:=(.*))?$/);
      if (wb) {
        hasBody = true;
        const v0 = wb[3] !== undefined ? wb[3] : args[++k];
        bodies.push(wb[2] === 'file' ? { src: 'file', val: String(v0 ?? '') } : { src: 'text', val: String(v0 ?? '') });
        continue;
      }
    }
    if (/api\.github\.com/i.test(a)) urls.push(a);
  }
  const effective = method ?? (hasBody ? 'POST' : 'GET');
  const v = [];
  for (const u of urls) {
    const clean = u.replace(/^['"]|['"]$/g, '');
    if (!/^(https?:\/\/)?api\.github\.com/i.test(clean)) continue;
    const path = clean.replace(/^(https?:\/\/)?api\.github\.com/i, '');
    v.push(...protectedWrite(`${prog} ${effective} ${u}`, path, effective));
    if (/^\/graphql(\?|$)/.test(path) && effective !== 'GET' && effective !== 'HEAD') {
      v.push(...graphqlViolations(`${prog} ${u}`, bodies, ctx, /\b(curl|wget|irm|iwr|invoke-restmethod|invoke-webrequest)\b[^\n|;&]*graphql/i));
    }
  }
  return v;
}

const TESTISH = /\b(phpunit|vitest|jest|phpstan|pytest|tsc|eslint|next (build|lint)|npm (run )?test|npm run (lint|typecheck|build)|composer (run )?(test|phpstan)|run-tests?|arch-guardrails|phpstan-local)\b/;

export function evaluate(command, opts = {}) {
  let cmds;
  try { cmds = splitCommands(stripHeredocs(command)); } catch { return { violations: [], reports: [] }; }
  const violations = [];
  const reports = [];
  // Heredoc bodies are checked only as the stdin of the command that reads
  // them (see stdinFor), never as part of the command line: a commit message
  // or a grep that merely mentions a mutation is not a mutation.
  const heredocs = collectHeredocs(command);
  let cwd = opts.cwd ?? process.cwd();
  cmds.forEach((c, idx) => {
    const nc = normalize(c.words);
    if (!nc) return;
    if (nc.prog === 'cd' && typeof nc.args[0] === 'string' && !nc.args[0].startsWith('-')) { cwd = resolveCwd(cwd, nc.args[0]); return; }
    const ctx = { cwd, heredocs };
    if (nc.prog === 'git') violations.push(...gitViolations(nc.args));
    if (nc.prog === 'gh') violations.push(...ghViolations(nc.args, ctx));
    if (HTTP_CLIENTS.has(nc.prog)) violations.push(...httpViolations(nc.prog, nc.args, ctx));
    // cmd /c "…", powershell/pwsh -Command|-c|-Com… "…", -EncodedCommand <base64 UTF-16LE>,
    // and Windows PowerShell's bare string (powershell "…" means -Command).
    const wrapped = [];
    if (nc.prog === 'cmd') {
      const ci = nc.args.findIndex((a) => /^\/[ck]$/i.test(a));
      if (ci >= 0) wrapped.push(nc.args.slice(ci + 1).join(' '));
    }
    if (nc.prog === 'powershell' || nc.prog === 'pwsh') {
      // Check every place a command could start, rather than trusting one reading of the
      // host's parameters: after -Command (or any prefix of it), Windows PowerShell's bare
      // string, and a decoded -EncodedCommand. Misreading a parameter's value then can't
      // hide the real command. (pwsh's bare argument is a script file: not inspected.)
      for (let k = 0; k < nc.args.length; k += 1) {
        const raw = nc.args[k];
        if (!raw.startsWith('-')) {
          if (nc.prog === 'powershell') wrapped.push(nc.args.slice(k).join(' '));
          continue;
        }
        const name = raw.slice(1).split(':')[0].toLowerCase();
        if (name !== '' && 'command'.startsWith(name)) { wrapped.push(nc.args.slice(k + 1).join(' ')); continue; }
        if (name === 'e' || name === 'ec' || (name.length >= 2 && 'encodedcommand'.startsWith(name))) {
          if (nc.args[k + 1]) { try { wrapped.push(Buffer.from(nc.args[k + 1], 'base64').toString('utf16le')); } catch { /* not base64 */ } }
        }
      }
    }
    for (const w of wrapped) {
      const inner = evaluate(realChars(w), { cwd });
      violations.push(...inner.violations);
      reports.push(...inner.reports);
    }
    // A command wrapped by scripts/run-logged.sh (`bash scripts/run-logged.sh <label> -- <cmd...>`).
    const viaRunner = nc.prog === 'run-logged.sh'
      || (['bash', 'sh'].includes(nc.prog) && /(^|[\\/])run-logged\.sh$/.test(nc.args[0] ?? ''));
    if (viaRunner) {
      const dd = nc.args.indexOf('--');
      const inner = dd >= 0 ? normalize(nc.args.slice(dd + 1)) : null;
      if (inner?.prog === 'git') violations.push(...gitViolations(inner.args));
      if (inner?.prog === 'gh') violations.push(...ghViolations(inner.args, ctx));
      if (inner && HTTP_CLIENTS.has(inner.prog)) violations.push(...httpViolations(inner.prog, inner.args, ctx));
    }
    if (['bash', 'sh', 'zsh'].includes(nc.prog)) {
      // -c, or a combined short-flag cluster containing c (-lc, -ec, -xc).
      const ci = nc.args.findIndex((a) => /^-[A-Za-z]*c[A-Za-z]*$/.test(a));
      if (ci >= 0 && typeof nc.args[ci + 1] === 'string') {
        const inner = evaluate(realChars(nc.args[ci + 1]), { cwd });
        violations.push(...inner.violations);
        reports.push(...inner.reports);
      }
    }
    if (c.piped && (nc.prog === 'tail' || nc.prog === 'head') && idx > 0 && !/pipefail/.test(command)) {
      const prev = cmds[idx - 1].words.join(' ');
      const m = prev.match(TESTISH);
      if (m) reports.push({ rule: 'masked-exit-code', tools: `${m[1].split(' ')[0]}|${nc.prog}` });
    }
  });
  return { violations, reports };
}

// ---------- hook entry ----------

function record(reports) {
  if (!reports.length) return;
  try {
    const dir = join(process.env.BCC_AGENT_LOG_DIR || join(homedir(), '.agent-logs'), 'hook-reports');
    mkdirSync(dir, { recursive: true });
    const file = join(dir, 'masked-exit-code.jsonl');
    try { if (statSync(file).size > 1_000_000) renameSync(file, `${file}.1`); } catch { /* no file yet */ }
    for (const r of reports) {
      appendFileSync(file, JSON.stringify({ ts: new Date().toISOString(), ...r }) + '\n');
    }
  } catch { /* reporting must never break a command */ }
}

function main() {
  let command = '';
  let cwd = process.cwd();
  if (process.argv[2] === '--check') {
    command = process.argv[3] ?? '';
  } else {
    try {
      const input = JSON.parse(readFileSync(0, 'utf8') || '{}');
      command = String(input?.tool_input?.command ?? '');
      if (typeof input?.cwd === 'string' && input.cwd !== '') cwd = input.cwd;  // the session's working directory
    } catch {
      process.exit(0); // unreadable hook input: never block every command
    }
  }
  let result;
  try {
    result = evaluate(command, { cwd });
  } catch (err) {
    // An internal error must not let a risky command through unchecked (exit 1 would be
    // non-blocking), nor block every ordinary command: fail closed only when the command
    // touches something this hook exists to guard.
    if (/(pending_deployments|environments|protection|rulesets|graphql|--no-verify|--admin|push|hookspath|no-gpg-sign)/i.test(command)) {
      process.stderr.write(`bash-guard: blocked, could not check this command (${String(err?.message ?? err).slice(0, 120)}). Ask the owner or simplify the command.\n`);
      process.exit(2);
    }
    process.stderr.write(`bash-guard: internal error, command allowed (${String(err?.message ?? err).slice(0, 120)})\n`);
    process.exit(0);
  }
  const { violations, reports } = result;
  if (process.argv[2] !== '--check') record(reports);
  if (violations.length) {
    process.stderr.write(
      `bash-guard: blocked. ${violations.join('; ')}.\n`
      + 'This bypasses required verification (docs/ai/CONVENTIONS.md). If it is genuinely needed, '
      + 'stop and ask the owner. Do not work around it with another tool, session or credential.\n');
    process.exit(2);
  }
  if (process.argv[2] === '--check' && reports.length) process.stdout.write(`report: ${reports.map((r) => r.rule).join(',')}\n`);
  process.exit(0);
}

main();
