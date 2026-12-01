#!/usr/bin/env node
// bash-guard.mjs: Claude Code PreToolUse hook for the Bash tool.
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

import { readFileSync, mkdirSync, appendFileSync } from 'node:fs';
import { homedir } from 'node:os';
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
    const re = /<<(-?)\s*(['"]?)([A-Za-z_][A-Za-z0-9_]*)\2/g;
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
  'time', 'command', 'builtin', 'exec', 'nohup', 'sudo', 'env']);

function normalize(words) {
  let k = 0;
  while (k < words.length && (PREFIX_WORDS.has(words[k]) || /^[A-Za-z_][A-Za-z0-9_]*=/.test(words[k]))) k += 1;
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

  const valueFree = [];
  for (let k = 0; k < rest.length; k += 1) {
    const a = rest[k];
    if (a === '--') break;
    if (sub === 'commit') {
      if (a.startsWith('--')) { if (COMMIT_LONG_WITH_VALUE.has(a) ) k += 1; valueFree.push(a); continue; }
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
      if (a === '--force' || a === '--mirror' || /^--force-with-lease(=|$)/.test(a)) {
        v.push(`\`git push ${a.split('=')[0]}\` rewrites a pushed branch and voids reviews at that head`);
      } else if (a.startsWith('--')) {
        if (PUSH_LONG_WITH_VALUE.has(a)) k += 1;
        valueFree.push(a);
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
    valueFree.push(a);
  }
  if (valueFree.includes('--no-verify') && (HOOKED_SUBCOMMANDS.has(sub) || sub === 'push')) {
    v.push(`\`git ${sub} --no-verify\` skips the git hooks`);
  }
  if (valueFree.includes('--no-gpg-sign')) v.push(`\`git ${sub} --no-gpg-sign\` skips commit signing`);
  return v;
}

const GH_API_WITH_VALUE = new Set(['-X', '--method', '-f', '--raw-field', '-F', '--field', '-H', '--header', '--input',
  '-q', '--jq', '-t', '--template', '--hostname', '--cache', '-p', '--preview']);

function ghViolations(args) {
  const v = [];
  if (args[0] === 'pr' && args[1] === 'merge' && args.includes('--admin')) {
    v.push('`gh pr merge --admin` skips branch protection (required checks and reviews)');
  }
  if (args[0] === 'api') {
    let method = null;
    let hasBody = false;
    let endpoint = null;
    for (let k = 1; k < args.length; k += 1) {
      const a = args[k];
      const [flag, attached] = a.startsWith('--') && a.includes('=') ? [a.slice(0, a.indexOf('=')), a.slice(a.indexOf('=') + 1)] : [a, null];
      if (GH_API_WITH_VALUE.has(flag)) {
        const val = attached ?? args[k + 1];
        if (attached === null) k += 1;
        if (flag === '-X' || flag === '--method') method = String(val ?? '').toUpperCase();
        if (['-f', '--raw-field', '-F', '--field', '--input'].includes(flag)) hasBody = true;
        continue;
      }
      if (/^-X[A-Za-z]+$/.test(a)) { method = a.slice(2).toUpperCase(); continue; }
      if (!a.startsWith('-') && endpoint === null) endpoint = a;
    }
    const effective = method ?? (hasBody ? 'POST' : 'GET');
    if (endpoint && effective !== 'GET' && /(branches\/[^?\s]+\/protection|\/rulesets(\/|$|\?))/.test(endpoint)) {
      v.push(`\`gh api ${effective} ${endpoint}\` changes repository protection settings`);
    }
  }
  return v;
}

const TESTISH = /\b(phpunit|vitest|jest|phpstan|pytest|tsc|eslint|next (build|lint)|npm (run )?test|npm run (lint|typecheck|build)|composer (run )?(test|phpstan)|run-tests?|arch-guardrails|phpstan-local)\b/;

export function evaluate(command) {
  let cmds;
  try { cmds = splitCommands(stripHeredocs(command)); } catch { return { violations: [], reports: [] }; }
  const violations = [];
  const reports = [];
  cmds.forEach((c, idx) => {
    const nc = normalize(c.words);
    if (!nc) return;
    if (nc.prog === 'git') violations.push(...gitViolations(nc.args));
    if (nc.prog === 'gh') violations.push(...ghViolations(nc.args));
    if (['bash', 'sh', 'zsh'].includes(nc.prog)) {
      const ci = nc.args.indexOf('-c');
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
    for (const r of reports) {
      appendFileSync(join(dir, 'masked-exit-code.jsonl'), JSON.stringify({ ts: new Date().toISOString(), ...r }) + '\n');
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
