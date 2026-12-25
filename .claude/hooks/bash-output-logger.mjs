#!/usr/bin/env node
// bash-output-logger.mjs: Claude Code PostToolUse hook for the Bash and PowerShell tools.
//
// A long command result is re-sent to the model with every later call in the
// session, so a 20K-character test log costs its size many times over. This
// hook keeps the COMPLETE output in a log file outside every repository and
// hands the model a bounded view of it: the first lines, one marker that says
// how much was left out and where the whole output is, the last lines. Short
// results pass through untouched.
//
// Rule: if stdout + stderr together are at most BCC_OUTPUT_HOOK_MAX characters
// (default 3000) nothing changes. Otherwise:
//   1. the full output is written to
//        ${BCC_AGENT_LOG_DIR:-~/.agent-logs}/<repo name>/<UTC time>-<pid>-hook.log
//      through the SAME credential masking as scripts/run-logged.sh
//      (`bash scripts/run-logged.sh --mask`), so there is one list of secret
//      shapes in the repo;
//   2. the tool result the model sees becomes: first HEAD lines, a marker line,
//      last TAIL lines (defaults 20 and 40; each shown line cut at 400 chars),
//      and stderr the same way. Every other field of the tool result is kept.
//
// What never changes: a result of another tool; a result that is an error
// string; an image result; a command already wrapped by scripts/run-logged.sh
// (it is bounded already); and, when the log cannot be written or masked, the
// original output (evidence is never dropped to save tokens). The hook always
// exits 0: the command has already run, so there is nothing to block.
//
// Off switch for one session: BCC_OUTPUT_HOOK=0 in that session's environment.
//
// Wiring (NOT applied by this file; see docs/ai/CONVENTIONS.md §9 once it is):
//   PostToolUse, matcher "Bash|PowerShell", command
//     node "$CLAUDE_PROJECT_DIR/.claude/hooks/bash-output-logger.mjs", timeout 10
//
// Manual and test use: pipe a PostToolUse JSON document to stdin.
// Codex has no hook system; it uses scripts/run-logged.sh directly.

import { readFileSync, writeFileSync, mkdirSync, existsSync, unlinkSync, statSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { homedir } from 'node:os';
import { join, dirname, basename, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HEAD = intEnv('BCC_OUTPUT_HOOK_HEAD', 20);
const TAIL = intEnv('BCC_OUTPUT_HOOK_TAIL', 40);
const MAX = intEnv('BCC_OUTPUT_HOOK_MAX', 3000);
const LINE_CAP = 400;          // a shown line longer than this is cut; the log has it whole
const REPLACEMENT_CAP = 8000;  // the hook's whole stdout must stay under the 10,000-char hook cap

function intEnv(name, fallback) {
  const v = Number.parseInt(process.env[name] ?? '', 10);
  return Number.isFinite(v) && v >= 0 ? v : fallback;
}

function readInput() {
  try {
    return JSON.parse(readFileSync(0, 'utf8') || '{}');
  } catch {
    return null;
  }
}

/** Git Bash on Windows, plain bash elsewhere. */
function bashCommand() {
  if (process.platform !== 'win32') return 'bash';
  const fromEnv = process.env.CLAUDE_CODE_GIT_BASH_PATH;
  if (fromEnv && existsSync(fromEnv)) return fromEnv;
  const usual = 'C:\\Program Files\\Git\\bin\\bash.exe';
  return existsSync(usual) ? usual : 'bash';
}

/** scripts/run-logged.sh of the checkout this hook file lives in. */
function runLoggedPath() {
  const here = dirname(fileURLToPath(import.meta.url));           // <checkout>/.claude/hooks
  const fromHook = resolve(here, '..', '..', 'scripts', 'run-logged.sh');
  if (existsSync(fromHook)) return fromHook;
  const root = process.env.CLAUDE_PROJECT_DIR;
  return root ? join(root, 'scripts', 'run-logged.sh') : fromHook;
}

function repoName(cwd) {
  const r = spawnSync('git', ['rev-parse', '--show-toplevel'], { cwd, encoding: 'utf8', timeout: 3000 });
  const top = r.status === 0 ? r.stdout.trim() : '';
  const name = basename(top !== '' ? top : (cwd || 'no-repo'));
  return name.replace(/[^A-Za-z0-9._-]/g, '-') || 'no-repo';
}

/** Writes the full output, masked, and returns the log path; null when that is not possible. */
function writeLog(cwd, toolName, command, resp) {
  const dir = join(process.env.BCC_AGENT_LOG_DIR || join(homedir(), '.agent-logs'), repoName(cwd));
  const stamp = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}Z$/, 'Z');
  const log = join(dir, `${stamp}-${process.pid}-hook.log`);
  const raw = `${log}.partial`;
  try {
    mkdirSync(dir, { recursive: true });
    if (!statSync(dir).isDirectory()) return null;
    const body = [
      `=== bash-output-logger: tool=${toolName} cwd=${cwd} at=${stamp}`,
      `=== command: ${command}`,
      '=== stdout',
      resp.stdout,
      '=== stderr',
      resp.stderr,
      `=== interrupted: ${resp.interrupted === true}`,
      '',
    ].join('\n');
    writeFileSync(raw, body, 'utf8');
    const m = spawnSync(bashCommand(), [runLoggedPath(), '--mask', raw, log], { encoding: 'utf8', timeout: 8000 });
    if (m.status !== 0 || !existsSync(log)) {
      // never leave unmasked output under any name
      try { unlinkSync(raw); } catch { /* already gone */ }
      try { unlinkSync(log); } catch { /* not written */ }
      return null;
    }
    unlinkSync(raw);
    return log;
  } catch {
    try { unlinkSync(raw); } catch { /* nothing to remove */ }
    return null;
  }
}

function cut(line) {
  return line.length > LINE_CAP ? `${line.slice(0, LINE_CAP)} …[${line.length - LINE_CAP} chars of this line cut]` : line;
}

/** Head + marker + tail of one stream; the text itself when nothing has to be left out. */
function bounded(text, label, logPath, head, tail) {
  if (text === '') return text;
  const trailing = text.endsWith('\n') ? '\n' : '';
  const lines = (trailing !== '' ? text.slice(0, -1) : text).split('\n');
  let keptHead;
  let keptTail;
  if (lines.length <= head + tail) {
    keptHead = lines;
    keptTail = [];
  } else {
    keptHead = lines.slice(0, head);
    keptTail = lines.slice(lines.length - tail);
  }
  const visible = (l) => Math.min(l.length, LINE_CAP);
  const shownChars = [...keptHead, ...keptTail].reduce((n, l) => n + visible(l), 0);
  const omittedLines = lines.length - keptHead.length - keptTail.length;
  const omittedChars = Math.max(0, text.length - trailing.length - shownChars - (lines.length - omittedLines - 1));
  if (omittedLines === 0 && omittedChars === 0) return text;
  const marker = `… [bash-output-logger: ${omittedLines} ${label} lines / ${omittedChars} chars not shown; the complete masked output is in ${logPath} (a local file: open it to verify, quote its lines, never its path, in a PR)]`;
  return [...keptHead.map(cut), marker, ...keptTail.map(cut)].join('\n') + trailing;
}

function main() {
  if (process.env.BCC_OUTPUT_HOOK === '0') return;
  const input = readInput();
  if (!input || typeof input !== 'object') return;
  if (input.tool_name !== 'Bash' && input.tool_name !== 'PowerShell') return;
  const resp = input.tool_response;
  if (!resp || typeof resp !== 'object' || typeof resp.stdout !== 'string') return;   // an error string, or not Bash-shaped
  if (resp.isImage === true) return;
  const stderr = typeof resp.stderr === 'string' ? resp.stderr : '';
  const command = String(input.tool_input?.command ?? '');
  if (/scripts\/run-logged\.sh/.test(command)) return;                                 // bounded already
  if (resp.stdout.length + stderr.length <= MAX) return;

  const cwd = typeof input.cwd === 'string' && input.cwd !== '' ? input.cwd : process.cwd();
  const logPath = writeLog(cwd, input.tool_name, command, { stdout: resp.stdout, stderr, interrupted: resp.interrupted });
  if (logPath === null) {
    process.stderr.write('bash-output-logger: could not write the log; output left unchanged\n');
    return;
  }

  // stderr gets fewer lines: it is usually the short part, and the two together must fit the cap
  let head = HEAD;
  let tail = TAIL;
  let out;
  for (;;) {
    out = {
      ...resp,
      stdout: bounded(resp.stdout, 'stdout', logPath, head, tail),
      stderr: bounded(stderr, 'stderr', logPath, Math.min(head, 5), Math.min(tail, 20)),
    };
    const size = JSON.stringify(out).length;
    if (size <= REPLACEMENT_CAP || (head <= 2 && tail <= 4)) break;
    head = Math.max(2, Math.floor(head / 2));
    tail = Math.max(4, Math.floor(tail / 2));
  }
  if (out.stdout === resp.stdout && out.stderr === stderr) {
    try { unlinkSync(logPath); } catch { /* keep going */ }   // over the threshold but every line fits: nothing to replace
    return;
  }
  process.stdout.write(JSON.stringify({
    hookSpecificOutput: { hookEventName: 'PostToolUse', updatedToolOutput: out },
  }));
}

try {
  main();
} catch (err) {
  process.stderr.write(`bash-output-logger: internal error, output left unchanged (${String(err?.message ?? err).slice(0, 120)})\n`);
}
process.exit(0);
