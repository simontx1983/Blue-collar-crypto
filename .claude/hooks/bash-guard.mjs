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
import { join } from 'node:path';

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
      cur = (cur ?? '') + src.slice(i + 1, j);
      i = j + 1;
    } else if (c === '"') {
      let j = i + 1;
      let s = '';
      while (j < n && src[j] !== '"') {
        if (src[j] === '\\' && j + 1 < n && '"\\$`\n'.includes(src[j + 1])) { s += src[j + 1]; j += 2; }
        else { s += src[j]; j += 1; }
      }
      if (j >= n) throw new Error('unbalanced double quote');
      cur = (cur ?? '') + s;
      i = j + 1;
    } else if (c === '\\') {
      if (i + 1 < n && src[i + 1] !== '\n') cur = (cur ?? '') + src[i + 1];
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

function ghViolations(allArgs) {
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
    const expansion = args.slice(2).filter((a) => !a.startsWith('-'))[1];
    if (typeof expansion === 'string') {
      const inner = expansion.startsWith('!') ? evaluate(expansion.slice(1)) : evaluate(`gh ${expansion}`);
      for (const iv of inner.violations) v.push(`\`gh alias set\` hides: ${iv}`);
    }
  }
  if (args[0] === 'api') {
    let method = null;
    let hasBody = false;
    let endpoint = null;
    const values = [];                                // -f/-F/--input values, for the GraphQL check
    const take = (flag, val) => {
      if (['-X', '--method'].includes(flag)) method = String(val ?? '').replace(/^=/, '').toUpperCase();
      if (['-f', '--raw-field', '-F', '--field', '--input'].includes(flag)) { hasBody = true; values.push(String(val ?? '')); }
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
      // GraphQL mutations do the same writes; check the query text, including
      // query=@file and --input files when they can be read.
      let unreadable = null;
      const texts = values.map((x) => {
        const m = x.match(/^(?:[A-Za-z_][A-Za-z0-9_]*=)?@(.+)$/) || (x !== '-' && x.match(/^([^=]*[\\/.][^=]*)$/));
        if (!m) return x;
        const text = readMaybeMsysPath(m[1]);
        if (text === null) { unreadable = m[1]; return x; }
        return text;
      });
      if (texts.some((t) => PROTECTED_MUTATIONS.test(t))) {
        v.push('`gh api graphql` mutation approves a deployment or changes environment, branch or ruleset protection, which is the owner\'s alone');
      } else if (unreadable !== null) {
        // Fail closed: a query we can't read could be any mutation.
        v.push(`\`gh api graphql\` reads its query from ${unreadable}, which this hook cannot read to check it; pass the query inline instead`);
      }
    }
  }
  return v;
}

// Read a file named on the command line. On Windows a Git Bash path
// (/c/Users/..., /tmp/...) is not a path Node can open, so try its Windows forms.
function readMaybeMsysPath(p) {
  const candidates = [p];
  if (process.platform === 'win32') {
    const drive = p.match(/^\/([A-Za-z])\/(.*)$/);
    if (drive) candidates.push(`${drive[1]}:/${drive[2]}`);
    if (p.startsWith('/tmp/')) candidates.push(join(tmpdir(), p.slice(5)));
  }
  for (const c of candidates) {
    try { return readFileSync(c, 'utf8'); } catch { /* try the next form */ }
  }
  return null;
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
function httpViolations(prog, args) {
  let method = null;
  let hasBody = false;
  const urls = [];
  for (let k = 0; k < args.length; k += 1) {
    const a = args[k];
    const lower = a.toLowerCase();
    if (prog === 'curl' && (a === '-X' || a === '--request')) { method = String(args[k + 1] ?? '').toUpperCase(); k += 1; continue; }
    if (prog === 'curl' && /^-X./.test(a)) { method = a.slice(2).toUpperCase(); continue; }
    if (prog === 'curl' && /^--request=/.test(a)) { method = a.slice(10).toUpperCase(); continue; }
    if (prog === 'curl' && /^(-d|--data(-raw|-binary|-urlencode)?|-F|--form|--json|-T|--upload-file)(=|$)/.test(a)) { hasBody = true; if (!a.includes('=') && !/^-[dFT].+/.test(a)) k += 1; continue; }
    if (prog === 'curl' && /^-[dFT]./.test(a)) { hasBody = true; continue; }
    if (prog === 'wget' && /^--method=/.test(a)) { method = a.slice(9).toUpperCase(); continue; }
    if (prog === 'wget' && /^--(post-data|post-file|body-data|body-file)/.test(a)) { hasBody = true; continue; }
    if (prog !== 'curl' && prog !== 'wget' && lower === '-method') { method = String(args[k + 1] ?? '').toUpperCase(); k += 1; continue; }
    if (prog !== 'curl' && prog !== 'wget' && (lower === '-body' || lower === '-infile')) { hasBody = true; k += 1; continue; }
    if (prog !== 'curl' && prog !== 'wget' && lower === '-uri') { urls.push(String(args[k + 1] ?? '')); k += 1; continue; }
    if (/api\.github\.com/i.test(a)) urls.push(a);
  }
  const effective = method ?? (hasBody ? 'POST' : 'GET');
  const v = [];
  for (const u of urls) {
    const path = u.replace(/^['"]|['"]$/g, '').replace(/^https?:\/\/api\.github\.com/i, '');
    if (!/api\.github\.com/i.test(u)) continue;
    v.push(...protectedWrite(`${prog} ${effective} ${u}`, path, effective));
  }
  return v;
}

const TESTISH = /\b(phpunit|vitest|jest|phpstan|pytest|tsc|eslint|next (build|lint)|npm (run )?test|npm run (lint|typecheck|build)|composer (run )?(test|phpstan)|run-tests?|arch-guardrails|phpstan-local)\b/;

export function evaluate(command) {
  let cmds;
  try { cmds = splitCommands(stripHeredocs(command)); } catch { return { violations: [], reports: [] }; }
  const violations = [];
  const reports = [];
  // A GraphQL mutation can arrive on stdin (a heredoc, which the splitter
  // strips): look at the raw text whenever it calls the GraphQL API.
  if (/(\bapi\s+graphql\b|api\.github\.com\/graphql)/i.test(command) && PROTECTED_MUTATIONS.test(command)) {
    violations.push('a GitHub GraphQL mutation that approves a deployment or changes environment, branch or ruleset protection is the owner\'s alone');
  }
  cmds.forEach((c, idx) => {
    const nc = normalize(c.words);
    if (!nc) return;
    if (nc.prog === 'git') violations.push(...gitViolations(nc.args));
    if (nc.prog === 'gh') violations.push(...ghViolations(nc.args));
    if (HTTP_CLIENTS.has(nc.prog)) violations.push(...httpViolations(nc.prog, nc.args));
    // cmd /c "…", powershell/pwsh -Command "…" | -c "…" | -EncodedCommand <base64 UTF-16LE>
    const wrapped = [];
    if (nc.prog === 'cmd') {
      const ci = nc.args.findIndex((a) => /^\/[ck]$/i.test(a));
      if (ci >= 0) wrapped.push(nc.args.slice(ci + 1).join(' '));
    }
    if (nc.prog === 'powershell' || nc.prog === 'pwsh') {
      for (let k = 0; k < nc.args.length; k += 1) {
        const a = nc.args[k].toLowerCase();
        if (['-command', '-c'].includes(a)) { wrapped.push(nc.args.slice(k + 1).join(' ')); break; }
        if (['-encodedcommand', '-enc', '-e', '-ec'].includes(a) && nc.args[k + 1]) {
          try { wrapped.push(Buffer.from(nc.args[k + 1], 'base64').toString('utf16le')); } catch { /* not base64 */ }
          break;
        }
      }
    }
    for (const w of wrapped) {
      const inner = evaluate(w);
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
      if (inner?.prog === 'gh') violations.push(...ghViolations(inner.args));
    }
    if (['bash', 'sh', 'zsh'].includes(nc.prog)) {
      // -c, or a combined short-flag cluster containing c (-lc, -ec, -xc).
      const ci = nc.args.findIndex((a) => /^-[A-Za-z]*c[A-Za-z]*$/.test(a));
      if (ci >= 0 && typeof nc.args[ci + 1] === 'string') {
        const inner = evaluate(nc.args[ci + 1]);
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
  if (process.argv[2] === '--check') {
    command = process.argv[3] ?? '';
  } else {
    try {
      const input = JSON.parse(readFileSync(0, 'utf8') || '{}');
      command = String(input?.tool_input?.command ?? '');
    } catch {
      process.exit(0); // unreadable hook input: never block every command
    }
  }
  const { violations, reports } = evaluate(command);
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
