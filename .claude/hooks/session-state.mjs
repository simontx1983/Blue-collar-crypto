#!/usr/bin/env node
// session-state.mjs: Claude Code SessionStart and PreCompact hook. Read-only.
//
// After a compaction, a resume or a fresh start, an agent re-reads the shared
// ledger, the coordinator's line, the prod release line and the hold marker
// through cat/sed, and each read re-enters the context on every later call.
// This hook hands the same facts over once, as hook context, so the agent does
// not have to go and fetch them.
//
// SessionStart (any source; the wiring chooses startup|resume|compact):
//   prints hookSpecificOutput.additionalContext, at most 10,000 chars:
//     - the HOLD marker (BCC_HOLD_FILE, default <project>/.claude/state/HOLD):
//       its first non-empty line, or "present", or "none";
//     - the caller's own ledger line from LEDGERS.md, when BCC_AGENT_NAME names
//       it (the hook never guesses an identity: without the variable it says so);
//     - the ledger's top bullets (freeze state, who coordinates);
//     - the first bullet of MEMORY.md "## Prod" and of "## Coordination".
//   The own ledger line is kept whole first; the other blocks are cut to fit.
//   Memory folder: BCC_MEMORY_DIR, default ~/.claude/projects/<slug>/memory
//   where <slug> is the project dir with every non-alphanumeric char as "-".
//
// PreCompact: prints plain text, which Claude Code uses as instructions for
//   the compaction summary: the Handoff fields the summary must keep.
//
// Never blocks, never writes, always exits 0; on any error it prints nothing.
// Off switch for one session: BCC_STATE_HOOK=0.
//
// Wiring (NOT applied by this file):
//   SessionStart, matcher "startup|resume|compact", and PreCompact (no matcher):
//     node "$CLAUDE_PROJECT_DIR/.claude/hooks/session-state.mjs", timeout 10
//
// Manual and test use: pipe a SessionStart or PreCompact JSON document to stdin.

import { readFileSync, readdirSync, existsSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';

const CAP = 10000;

function readInput() {
  try {
    return JSON.parse(readFileSync(0, 'utf8') || '{}');
  } catch {
    return null;
  }
}

function readText(path) {
  try {
    return existsSync(path) ? readFileSync(path, 'utf8') : '';
  } catch {
    return '';
  }
}

function projectDir(input) {
  const fromEnv = process.env.CLAUDE_PROJECT_DIR;
  if (fromEnv) return fromEnv;
  return typeof input.cwd === 'string' && input.cwd !== '' ? input.cwd : process.cwd();
}

function memoryDir(project) {
  if (process.env.BCC_MEMORY_DIR) return process.env.BCC_MEMORY_DIR;
  const projects = join(homedir(), '.claude', 'projects');
  const slug = project.replace(/[^A-Za-z0-9]/g, '-');
  // Claude Code names the folder from the path as it sees it; on Windows the
  // drive letter may differ in case from what a hook receives, so match the
  // folder name case-insensitively when the exact one is absent.
  const exact = join(projects, slug, 'memory');
  if (existsSync(exact)) return exact;
  try {
    const hit = readdirSync(projects).find((d) => d.toLowerCase() === slug.toLowerCase());
    if (hit) return join(projects, hit, 'memory');
  } catch {
    // no projects folder: fall through to the exact path (reads will find nothing)
  }
  return exact;
}

function holdLine(project) {
  const file = process.env.BCC_HOLD_FILE || join(project, '.claude', 'state', 'HOLD');
  if (!existsSync(file)) return 'none';
  const first = readText(file).split(/\r?\n/).map((l) => l.trim()).find((l) => l !== '');
  return first ?? 'present';
}

/** Top-level bullets ("- ...") of a markdown text, each with its indented continuation lines. */
function bullets(text) {
  const out = [];
  for (const line of text.split(/\r?\n/)) {
    if (/^- /.test(line)) out.push(line);
    else if (out.length && /^\s+\S/.test(line)) out[out.length - 1] += '\n' + line;
  }
  return out;
}

/** The bullets under one "## heading" of MEMORY.md. */
function section(text, heading) {
  const re = new RegExp(`^## [^\\n]*${heading}[^\\n]*\\n([\\s\\S]*?)(?=^## |$(?![\\s\\S]))`, 'm');
  const m = text.match(re);
  return m ? bullets(m[1]) : [];
}

function cut(s, max) {
  return s.length > max ? `${s.slice(0, Math.max(0, max - 12))} …[cut]` : s;
}

function sessionStart(input) {
  const project = projectDir(input);
  const mem = memoryDir(project);
  const ledger = readText(join(mem, 'LEDGERS.md'));
  const memory = readText(join(mem, 'MEMORY.md'));
  const name = process.env.BCC_AGENT_NAME || '';
  const source = typeof input.source === 'string' ? input.source : 'unknown';
  const stamp = new Date().toISOString().slice(0, 16) + 'Z';

  const ledgerBullets = bullets(ledger);
  let own = '';
  if (name !== '') {
    own = ledgerBullets.find((b) => b.toLowerCase().startsWith(`- ${name.toLowerCase()}`)) ?? '';
  }
  const ownBlock = name === ''
    ? 'Own ledger line: BCC_AGENT_NAME is not set, so none is shown; learn your name from ListAgents and read only your own line of LEDGERS.md.'
    : own !== ''
      ? `Own ledger line (LEDGERS.md, update it when you stop):\n${own}`
      : `Own ledger line: none found for "${name}" in LEDGERS.md${ledger === '' ? ' (file not found)' : ''}.`;

  const top = ledgerBullets.slice(0, 2);                     // freeze state, coordinator
  const prod = section(memory, 'Prod').slice(0, 1);
  const coord = section(memory, 'Coordination').slice(0, 1);

  const head = `[session-state] source=${source} at=${stamp}\nHOLD: ${holdLine(project)}`;
  const tail = 'Rule: at about 300K context write your Handoff and ledger line and continue in a fresh session (docs/ai/HANDOFF.md, "Context budget").';
  const fixed = head.length + ownBlock.length + tail.length + 8;
  let budget = CAP - fixed;
  const blocks = [];
  for (const [label, items] of [['Ledger top', top], ['Prod (MEMORY.md)', prod], ['Coordination (MEMORY.md)', coord]]) {
    if (!items.length || budget <= 60) continue;
    const text = cut(`${label}:\n${items.join('\n')}`, Math.min(3000, budget));
    blocks.push(text);
    budget -= text.length + 2;
  }
  let out = [head, cut(ownBlock, CAP - head.length - tail.length - 8), ...blocks, tail].join('\n\n');
  if (out.length > CAP) out = out.slice(0, CAP);
  process.stdout.write(JSON.stringify({
    hookSpecificOutput: { hookEventName: 'SessionStart', additionalContext: out },
  }));
}

function preCompact(input) {
  const trigger = typeof input.trigger === 'string' ? input.trigger : 'unknown';
  process.stdout.write([
    `[session-state] compaction (${trigger}): the summary MUST keep, verbatim where it is a quote:`,
    '- every PR number with its branch and its head SHA as last PRINTED by a tool (never from memory), and what each still needs;',
    '- the exact next action, and who owns it;',
    '- decisions by the owner or the coordinator: who, when, their words;',
    '- questions still open to the owner and messages owed to or from peer sessions (by session name);',
    '- worktree paths and branch names in use; files written but not yet committed;',
    '- test results as printed (pass/fail counts), never as "tests pass";',
    '- your own session name and your ledger line as last written.',
    'Drop: tool output already acted on, file contents re-readable from disk, superseded plans.',
    'After compaction do not re-read LEDGERS.md whole; the SessionStart hook hands you your own line.',
    '',
  ].join('\n'));
}

function main() {
  if (process.env.BCC_STATE_HOOK === '0') return;
  const input = readInput();
  if (!input || typeof input !== 'object') return;
  if (input.hook_event_name === 'SessionStart') sessionStart(input);
  else if (input.hook_event_name === 'PreCompact') preCompact(input);
}

try {
  main();
} catch (err) {
  process.stderr.write(`session-state: internal error, nothing injected (${String(err?.message ?? err).slice(0, 120)})\n`);
}
process.exit(0);
