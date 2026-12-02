#!/usr/bin/env node
// bash-guard.mjs: Claude Code PreToolUse hook for the Bash and PowerShell tools.
// (On Windows, Claude can run shell commands through either tool, so both are matched.
// A PowerShell tool command is read with PowerShell's quoting rules.)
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
//     Invoke-RestMethod/-WebRequest                     secrets or variables)
//
// Commands the shell runs on the way are checked the same way: command substitutions
// ($(…), `…`, and the expansions in an unquoted heredoc), PowerShell ( ), $( ) and
// { } blocks, eval, Invoke-Expression, bash/sh -c, cmd /c, powershell/pwsh -Command or
// -EncodedCommand, gh alias set, and scripts/run-logged.sh. Runner options are
// parsed before checking the command they wrap. Nesting deeper than 8
// levels, or a command that expands into too many commands to check, is blocked.
//
// REPORTS ONLY (never blocks): a test/lint/type-check command piped into
// `tail`/`head` without `pipefail`. That pipeline reports tail's exit status,
// not the test's. One JSON line per occurrence goes to
// ${BCC_AGENT_LOG_DIR:-~/.agent-logs}/hook-reports/masked-exit-code.jsonl
// (tool names only, never the command text). Use scripts/run-logged.sh instead.
//
// Matching is on shell-parsed words, not raw text: a quoted commit message or
// a quoted heredoc body that merely mentions `--no-verify` is not a flag and is allowed.
// If the command can't be parsed (for example unbalanced quotes) or the hook hits an
// internal error, it blocks only commands shaped like the ones it guards (git commit,
// push, …; gh api, alias, pr merge; the GitHub API; an encoded PowerShell command)
// and allows the rest.
//
// NOT CHECKED (the rule still binds; agents never approve a deployment by any route):
// python -c, node -e, xargs, find -exec, Start-Process, PowerShell splatting, a curl or
// wget URL held in a variable, a signed-in browser; the OUTPUT of a substitution run as
// a command (eval "$(…)", bash -c "$(… | base64 -d)", source <(…)); brace expansion
// (environment{s,}); word splitting of a variable's value (X="DELETE …"; gh api -X $X);
// the values of positional parameters. A `gh api` endpoint built from variables is checked
// on its literal parts. Unverifiable writes to protected paths are blocked,
// including Actions writes whose operation is unresolved. Windows PowerShell's
// `curl`/`wget` aliases are read as Invoke-WebRequest only in a PowerShell
// command or next to -Uri, so from Bash,
// `curl -Me Delete <url>` is read as real curl (which it is there).
//
// Manual and test use:  node .claude/hooks/bash-guard.mjs --check '<command>'
//                       node .claude/hooks/bash-guard.mjs --check-powershell '<command>'
// Codex has no hook system. The same rules bind it through AGENTS.md, and CI
// branch protection is the shared backstop.

import { readFileSync, mkdirSync, appendFileSync, statSync, renameSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { join, resolve, isAbsolute } from 'node:path';

// ---------- parsing ----------

// The quoting rules that matter here.
//   bash:        the Bash tool, bash/sh -c, eval, gh alias.
//   arith:       inside $(( )) and (( )), where `<<` is a shift, not a heredoc.
//   powershell:  the PowerShell tool and powershell -Command: the backtick escapes, a
//                backslash is a plain character, ( ) and $( ) and { } run commands,
//                @'…'@ / @"…"@ are here-strings, and there are no heredocs.
//   cmd:         text handed to cmd /c: ^ escapes, and single quotes are plain characters.
const BASH = { posix: true, squote: true, backslash: true, tick: 'subst', caret: false, heredocs: true, dollarParen: true, ps: false, comments: true };
const SYNTAX = {
  bash: BASH,
  arith: { ...BASH, heredocs: false },
  powershell: { posix: false, squote: true, backslash: false, tick: 'escape', caret: false, heredocs: false, dollarParen: true, ps: true, comments: true },
  cmd: { posix: false, squote: false, backslash: false, tick: 'plain', caret: true, heredocs: false, dollarParen: false, ps: false, comments: false },
};
const MAX_PARSE_NESTING = 64;   // a stack guard; the checking depth limit (MAX_DEPTH) is lower

export class ParseError extends Error {}
class TooDeep extends Error {}  // nesting past MAX_PARSE_NESTING: blocked like MAX_DEPTH, whatever it holds

// A `$` or backtick the shell will NOT expand (single-quoted or escaped) is kept
// as a private-use mark, so "is this a shell expansion?" can be answered later.
// Restore the real characters before handing a string to another shell
// (bash -c '…', cmd /c, PowerShell, a gh alias), which does expand them.
const LIT_DOLLAR = '\uE000';
const LIT_TICK = '\uE001';
function literalMarks(s) { return s.replace(/\$/g, LIT_DOLLAR).replace(/`/g, LIT_TICK); }
function realChars(s) { return String(s).replace(/\uE000/g, '$').replace(/\uE001/g, '`'); }

// Split shell text into simple commands, the way the shell reads it. Returns
//   { cmds, subs, end, syntax }
//   cmds: [{ words, piped, heredocs: [{ body, quoted }], stdinRedirect }]
//   subs: [{ at, parsed }]: command substitutions and subexpressions anywhere in the
//         text, which the shell runs too; `at` is the index of the command they sit in.
//   end:  with stop === ')', the index of the `)` that closed the `$(`.
// Each heredoc belongs to the command whose `<<` opened it; its body is read after the
// end of that line, as the shell reads it.
function scan(src, start, syntax, stop, level) {
  if (level > MAX_PARSE_NESTING) throw new TooDeep('nested too deeply to parse');
  const syn = SYNTAX[syntax];
  const cmds = [];
  const subs = [];
  let words = [];
  let cur = null;
  let piped = false;
  let docs = [];
  let redirect = false;
  let dropNext = false;           // the word after <<< is stdin text, not an argument
  let parens = 0;
  const pending = [];             // heredocs whose bodies start after the next newline
  // case WORD in PATTERN) …;; esac: a pattern's `)` ends the pattern, not a $( ) or a group.
  let caseLevel = 0;
  let caseStage = 0;              // 1: saw `case`, the subject comes next; 2: `in` comes next
  let inPattern = false;          // reading a pattern: its words are not a command
  let curQuoted = false;          // the current word has quoted or escaped parts: never a keyword
  const pushWord = () => {
    if (cur === null) return;
    const w = cur;
    const keyword = !curQuoted;   // "esac", 'esac' and \esac are plain words to the shell
    cur = null;
    curQuoted = false;
    if (dropNext) { dropNext = false; return; }
    if (inPattern) {                                  // a case pattern, or the esac that closes the case
      if (keyword && w === 'esac') { caseLevel -= 1; inPattern = false; }
      return;
    }
    const lead = words.every((x) => PREFIX_WORDS.has(x));
    words.push(w);
    if (!syn.posix) return;
    if (caseStage === 2) {
      caseStage = 0;
      if (keyword && w === 'in') { caseLevel += 1; endCmd(false); inPattern = true; }
    } else if (caseStage === 1) caseStage = 2;
    else if (keyword && lead && w === 'case') caseStage = 1;
    else if (keyword && lead && w === 'esac' && caseLevel > 0) { caseLevel -= 1; words.pop(); }
  };
  const endCmd = (nextPiped) => {
    pushWord();
    if (words.length) cmds.push({ words, piped, heredocs: docs, stdinRedirect: redirect });
    words = []; docs = []; redirect = false; dropNext = false;
    piped = nextPiped;
  };
  const add = (s) => { cur = (cur ?? '') + s; };
  const addQuoted = (s) => { add(s); curQuoted = true; };
  const sub = (parsed) => subs.push({ at: cmds.length, parsed });
  const n = src.length;
  let i = start;
  while (i < n) {
    const c = src[i];
    const c1 = src[i + 1];
    if (c === "'" && syn.squote) {
      const j = src.indexOf("'", i + 1);
      if (j < 0) throw new ParseError('unbalanced single quote');
      addQuoted(literalMarks(src.slice(i + 1, j)));    // single quotes: nothing expands
      i = j + 1;
    } else if (c === '$' && c1 === "'" && syn.posix) {           // $'…': backslash escapes, no expansion
      let j = i + 2;
      let s = '';
      while (j < n && src[j] !== "'") {
        if (src[j] === '\\') { s += src[j + 1] ?? ''; j += 2; } else { s += src[j]; j += 1; }
      }
      if (j >= n) throw new ParseError("unbalanced $' quote");
      addQuoted(literalMarks(s));
      i = j + 1;
    } else if (c === '"') {
      const r = dquote(src, i + 1, syntax, '"', sub, level);
      addQuoted(r.text);
      i = r.end + 1;
    } else if (c === '@' && syn.ps && (c1 === "'" || c1 === '"') && /^[ \t]*\r?\n/.test(src.slice(i + 2, i + 66))) {
      // A PowerShell here-string: @' (literal) or @" (expanding), closed by '@ / "@ at a line start.
      const nl = src.indexOf('\n', i + 2);
      const close = src.indexOf(`\n${c1}@`, nl);
      if (close < 0) throw new ParseError('unterminated here-string');
      const body = src.slice(nl + 1, close).replace(/\r$/, '');
      addQuoted(c1 === '"' ? dquote(body, 0, syntax, null, sub, level).text : literalMarks(body));
      i = close + 3;
    } else if (c === '<' && c1 === '#' && syn.ps) {               // <# block comment #>
      const e = src.indexOf('#>', i + 2);
      if (e < 0) throw new ParseError('unterminated block comment');
      i = e + 2;
    } else if (c === '\\' && syn.backslash) {
      if (c1 === '\r' && src[i + 2] === '\n') i += 3;             // line continuation
      else { if (c1 !== undefined && c1 !== '\n') addQuoted(literalMarks(c1)); i += 2; }
    } else if (c === '`' && syn.tick === 'escape') {              // PowerShell's escape character
      if (c1 === '\r' && src[i + 2] === '\n') i += 3;
      else { if (c1 !== undefined && c1 !== '\n') addQuoted(literalMarks(c1)); i += 2; }
    } else if (c === '^' && syn.caret) {                          // cmd's escape character
      if (c1 === '\r' && src[i + 2] === '\n') i += 3;
      else { if (c1 !== undefined && c1 !== '\n') addQuoted(c1); i += 2; }
    } else if (c === '`' && syn.tick === 'subst') {               // `…` runs its command
      const e = closeTick(src, i);
      if (e < 0) throw new ParseError('unbalanced backtick');
      sub(scan(unescapeTick(src.slice(i + 1, e)), 0, syntax, null, level + 1));
      add(src.slice(i, e + 1));
      i = e + 1;
    } else if (c === '$' && c1 === '[' && syn.posix) {            // $[ … ]: old-style arithmetic
      const e = closeBracket(src, i + 1);
      if (e < 0) throw new ParseError('unclosed $[');
      sub(scan(src.slice(i + 2, e), 0, 'arith', null, level + 1));
      add(src.slice(i, e + 1));
      i = e + 1;
    } else if (syn.posix && (c === '$' ? c1 === '(' && src[i + 2] === '('
      : c === '(' && c1 === '(' && cur === null && words.every((w) => w === 'for' || PREFIX_WORDS.has(w)))) {
      // Arithmetic, $(( … )) or (( … )) (also `for ((…))`, `if ((…))`): read it with heredocs off.
      const open = c === '$' ? i + 1 : i;
      const e = closeArith(src, open);
      if (e < 0) throw new ParseError('unclosed arithmetic');
      sub(scan(src.slice(open + 2, e - 1), 0, 'arith', null, level + 1));
      if (c === '$') add(src.slice(i, e + 1));
      i = e + 1;
    } else if (c === '$' && c1 === '(' && syn.dollarParen) {      // $(…) runs its commands
      const r = scan(src, i + 2, syntax, ')', level + 1);
      sub(r);
      add(src.slice(i, r.end + 1));
      i = r.end + 1;
    } else if (c === '(' && syn.ps) {                             // a PowerShell ( ) or @( ) subexpression
      const r = scan(src, i + 1, syntax, ')', level + 1);
      sub(r);
      add(`$${src.slice(i, r.end + 1)}`);                         // marked as an expansion
      i = r.end + 1;
    } else if (c === '$' && c1 === '{' && syn.ps) {               // ${name}
      const e = src.indexOf('}', i);
      if (e < 0) throw new ParseError('unclosed ${');
      add(src.slice(i, e + 1));
      i = e + 1;
    } else if ((c === '{' || c === '}') && syn.ps) {              // a script block runs its commands
      endCmd(false); i += 1;
    } else if (c === '#' && cur === null && syn.comments) {
      const j = src.indexOf('\n', i);
      i = j < 0 ? n : j;
    } else if (c === ' ' || c === '\t' || c === '\r') {
      pushWord(); i += 1;
    } else if (c === '\n') {
      endCmd(false); i += 1;
      if (pending.length) i = readBodies(src, i, pending, sub, level);
    } else if (c === ';') {
      pushWord();                                                 // the word before decides whether a case is open
      if (caseLevel > 0 && (c1 === ';' || c1 === '&')) {        // ;; ;& ;;& end a case item
        endCmd(false); i += c1 === ';' && src[i + 2] === '&' ? 3 : 2; inPattern = true;
      } else { endCmd(false); i += 1; }
    } else if (c === '(') {
      pushWord();                                                 // `in(a)`: the `in` comes first
      if (inPattern) i += 1;                                      // case's optional `(pattern)`
      else { endCmd(false); parens += 1; i += 1; }                // a subshell or group (bash, cmd)
    } else if (c === ')') {
      pushWord();                                                 // this may be the esac closing a case
      if (inPattern) { inPattern = false; i += 1; }              // the end of a case pattern
      else if (stop === ')' && parens === 0) { endCmd(false); return { cmds, subs, end: i, syntax }; }
      else { endCmd(false); parens = Math.max(0, parens - 1); i += 1; }
    } else if (c === '|') {
      if (c1 === '|') { endCmd(false); i += 2; } else { endCmd(true); i += c1 === '&' ? 2 : 1; }
    } else if (c === '&') {
      if (src[i - 1] === '>' || c1 === '>') { add(c); i += 1; }  // 2>&1, &>
      else if (c1 === '&') { endCmd(false); i += 2; }
      else { endCmd(false); i += 1; }
    } else if (c === '<' && c1 === '<' && syn.heredocs) {
      if (src[i + 2] === '<') {                                   // <<< here-string: stdin text
        pushWord(); redirect = true; dropNext = true; i += 3;
      } else {
        const h = readDelimiter(src, i + 2);
        pushWord();
        docs.push(h.doc); pending.push(h.doc);
        i = h.end;
      }
    } else if (c === '<') {
      if (c1 !== '(') redirect = true;                            // < file (not <(…))
      add(c); i += 1;
    } else {
      add(c); i += 1;
    }
  }
  if (stop === ')') throw new ParseError('unclosed $(');
  endCmd(false);
  return { cmds, subs, end: n, syntax };
}

// The inside of "…" (term '"'), or of a PowerShell @"…"@ body (term null): returns
// the word text and the index of the closing quote. $(…) and `…` inside still run.
function dquote(src, pos, syntax, term, sub, level) {
  const syn = SYNTAX[syntax];
  const n = src.length;
  let j = pos;
  let s = '';
  while (j < n && (term === null || src[j] !== term)) {
    const ch = src[j];
    const ch1 = src[j + 1];
    if (ch === '\\' && syn.backslash && ch1 !== undefined && '"\\$`\n'.includes(ch1)) { s += literalMarks(ch1); j += 2; }
    else if (ch === '`' && syn.tick === 'escape' && ch1 !== undefined) { s += literalMarks(ch1); j += 2; }
    else if (ch === '`' && syn.tick === 'subst') {
      const e = closeTick(src, j);
      if (e < 0) throw new ParseError('unbalanced backtick');
      sub(scan(unescapeTick(src.slice(j + 1, e)), 0, syntax, null, level + 1));
      s += src.slice(j, e + 1);
      j = e + 1;
    } else if (ch === '$' && ch1 === '(' && src[j + 2] === '(' && syn.posix) {
      const e = closeArith(src, j + 1);
      if (e < 0) throw new ParseError('unclosed arithmetic');
      sub(scan(src.slice(j + 3, e - 1), 0, 'arith', null, level + 1));
      s += src.slice(j, e + 1);
      j = e + 1;
    } else if (ch === '$' && ch1 === '(' && syn.dollarParen) {
      const r = scan(src, j + 2, syntax, ')', level + 1);
      sub(r);
      s += src.slice(j, r.end + 1);
      j = r.end + 1;
    } else { s += ch; j += 1; }
  }
  if (term !== null && j >= n) throw new ParseError('unbalanced double quote');
  return { text: s, end: j };
}

function closeTick(src, open) {                     // index of the backtick closing the one at `open`
  for (let j = open + 1; j < src.length; j += 1) {
    if (src[j] === '\\') { j += 1; continue; }
    if (src[j] === '`') return j;
  }
  return -1;
}
function unescapeTick(s) { return s.replace(/\\([\\`$])/g, '$1'); }
function closeBracket(src, open) {                  // index of the `]` closing the `[` at `open`
  let depth = 0;
  for (let j = open; j < src.length; j += 1) {
    if (src[j] === '[') depth += 1;
    else if (src[j] === ']') { depth -= 1; if (depth === 0) return j; }
  }
  return -1;
}
function closeArith(src, open) {                    // index of the `)` closing the `((` at `open`
  let depth = 0;
  for (let j = open; j < src.length; j += 1) {
    if (src[j] === '(') depth += 1;
    else if (src[j] === ')') { depth -= 1; if (depth === 0) return j; }
  }
  return -1;
}

// <<WORD, <<-WORD, <<'WORD', <<"WORD", <<\WORD, or a partly quoted W"OR"D. Any
// quoting means the body is literal; otherwise the shell expands it.
function readDelimiter(src, j) {
  const dash = src[j] === '-';
  if (dash) j += 1;
  while (src[j] === ' ' || src[j] === '\t') j += 1;
  let word = '';
  let quoted = false;
  while (j < src.length && !' \t\r\n;&|<>()'.includes(src[j])) {
    const ch = src[j];
    if (ch === "'" || ch === '"') {
      const e = src.indexOf(ch, j + 1);
      if (e < 0) throw new ParseError('unbalanced quote in a heredoc delimiter');
      word += src.slice(j + 1, e); quoted = true; j = e + 1;
    } else if (ch === '\\') {
      word += src[j + 1] ?? ''; quoted = true; j += 2;
    } else {
      word += ch; j += 1;
    }
  }
  if (word === '') throw new ParseError('heredoc without a delimiter');
  return { doc: { word, dash, quoted, body: '' }, end: j };
}

// Heredoc bodies, in order, from the line after their opener. With an unquoted
// delimiter the shell expands $(…) and `…` in the body, so those commands run too.
// A missing delimiter ends the body at the end of input, as bash does.
function readBodies(src, i, pending, sub, level) {
  while (pending.length) {
    const d = pending.shift();
    const lines = [];
    while (i < src.length) {
      let e = src.indexOf('\n', i);
      if (e < 0) e = src.length;
      const raw = src.slice(i, e).replace(/\r$/, '');
      const line = d.dash ? raw.replace(/^\t+/, '') : raw;
      i = e + 1;
      if (line === d.word) break;
      lines.push(line);
    }
    d.body = lines.join('\n');
    if (!d.quoted) expansionsIn(d.body, sub, level);
  }
  return Math.min(i, src.length);
}
function expansionsIn(text, sub, level) {
  for (let k = 0; k < text.length; k += 1) {
    const ch = text[k];
    if (ch === '\\') { k += 1; continue; }
    if (ch === '$' && text[k + 1] === '(') {
      const r = scan(text, k + 2, 'bash', ')', level + 1);
      sub(r);
      k = r.end;
    } else if (ch === '`') {
      const e = closeTick(text, k);
      if (e < 0) throw new ParseError('unbalanced backtick');
      sub(scan(unescapeTick(text.slice(k + 1, e)), 0, 'bash', null, level + 1));
      k = e;
    }
  }
}

// What a command reads on stdin: its own (last) heredoc, or a heredoc that a plain
// `cat` passes down a pipe. Anything else is unseen: a pipe from another command, a
// `<` redirect or here-string, or the terminal. For an unquoted heredoc, `body` is the
// text with its escapes removed, and `expands` says the shell fills parts of it in.
function stdinOf(cmds, idx) {
  const c = cmds[idx];
  if (c.stdinRedirect) return { unseen: 'from a redirect' };
  if (c.heredocs.length) return heredocInput(c.heredocs[c.heredocs.length - 1]);
  if (c.piped) {
    const p = cmds[idx - 1];
    const pn = p ? normalize(p.words) : null;
    if (pn && pn.prog === 'cat' && p.heredocs.length && !p.stdinRedirect && pn.args.every((a) => a === '-')) {
      return heredocInput(p.heredocs[p.heredocs.length - 1]);
    }
    return { unseen: 'from a pipe' };
  }
  return { unseen: 'from stdin' };
}
function heredocInput(d) {
  if (d.quoted) return { body: d.body, expands: false };
  const body = d.body.replace(/\\[\\$`]/g, '');
  return { body, expands: EXPANSION.test(body) };
}
// Text the shell fills in: $(…), `…`, $NAME, ${…}, a positional $1 / $@ / $*, or cmd's %NAME%.
const EXPANSION = /\$\(|`|\$\{?[A-Za-z_0-9@*#]|%[A-Za-z_][A-Za-z0-9_]*%/;

// Can the hook still read a GraphQL query that has shell expansions in it? A command
// substitution, or a variable before the first `{` (where the operation type goes),
// could make it anything. A plain $variable inside a literal read query, such as a PR
// number in a loop, can't turn it into a mutation, so that query is checked as written.
// (A deliberately injected second, named operation is out of reach: the rule still binds.)
// A JSON request body is judged by its "query" string.
function queryUnseen(text) {
  if (!EXPANSION.test(text)) return null;
  if (/\$\(|`/.test(text)) return 'a command substitution';
  const field = text.match(/"query"\s*:\s*"/);
  const q = field ? text.slice(field.index + field[0].length) : text;
  const brace = q.indexOf('{');
  if (brace < 0 || EXPANSION.test(q.slice(0, brace))) return 'a shell variable where the operation type goes';
  // `mutation` as an operation keyword: at the start, or after a closing brace (a second operation).
  if (/(^|\})\s*mutation\b/i.test(q)) return 'a mutation written with shell variables';
  return null;
}

const PREFIX_WORDS = new Set(['{', '}', '!', 'then', 'do', 'else', 'elif', 'if', 'while', 'until',
  'time', 'command', 'builtin', 'exec', 'nohup']);
// Commands that run the rest of their arguments as a command, with their options that take a
// value: short letters, and long options when the value is the next word (not `--opt=value`).
const RUNNERS = {
  sudo: { short: 'ugCDhprtTU', long: ['--user', '--group', '--chdir', '--prompt', '--host', '--role', '--type', '--other-user', '--close-from', '--command-timeout'] },
  doas: { short: 'uC', long: [] },
  watch: { short: 'n', long: ['--interval'] },
  stdbuf: { short: 'ioe', long: ['--input', '--output', '--error'] },
  caffeinate: { short: 'tw', long: [] },
  coproc: { short: '', long: [] },
};

function normalize(words) {
  let k = 0;
  for (;;) {
    const w = words[k];
    if (w === undefined) break;
    if (PREFIX_WORDS.has(w) || /^[A-Za-z_][A-Za-z0-9_]*=/.test(w)) { k += 1; continue; }
    if (w === 'function') { k += 2; continue; }     // function NAME { …; }: the body is a command
    if (Object.hasOwn(RUNNERS, w)) {
      const runner = RUNNERS[w];
      k += 1;
      while (k < words.length && words[k].startsWith('-')) {
        if (words[k] === '--') { k += 1; break; }
        const opt = words[k];
        // The first short option that takes a value owns the rest of the
        // token. It consumes the next word only when it ends the cluster.
        const shortValueAt = opt.startsWith('--') ? -1 : [...opt].findIndex((flag) => runner.short.includes(flag));
        const takesValue = runner.long.includes(opt) || shortValueAt === opt.length - 1;
        k += takesValue ? 2 : 1;
      }
      // `watch 'cmd args'` hands a single string to sh -c.
      if (w === 'watch' && k === words.length - 1 && /\s/.test(words[k])) return { prog: 'sh', args: ['-c', words[k]], exe: false };
      continue;
    }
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
  const base = rest[0].replace(/\\/g, '/').split('/').pop();
  return { prog: base.toLowerCase().replace(/\.exe$/, ''), args: rest.slice(1), exe: /\.exe$/i.test(base) };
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

function ghViolations(allArgs, ctx) {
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
      if (ctx.stdin?.body === undefined || ctx.stdin.expands) {
        const where = ctx.stdin?.body === undefined ? (ctx.stdin?.unseen ?? 'from stdin') : "from an unquoted heredoc the shell fills in (quote its delimiter: <<'EOF')";
        v.push(`\`gh alias set NAME -\` reads its expansion ${where}, which this hook cannot see; pass it as an argument instead`);
        expansion = undefined;
      } else expansion = ctx.stdin.body.trim();
    }
    if (typeof expansion === 'string') {
      expansion = realChars(expansion);
      const inner = expansion.startsWith('!') ? nestedEvaluate(ctx, expansion.slice(1), 'bash') : nestedEvaluate(ctx, `gh ${expansion}`, 'bash');
      for (const iv of inner.violations) v.push(`\`gh alias set\` hides: ${iv}`);
    }
  }
  if (args[0] === 'api') {
    let method = null;
    let hasBody = false;
    let endpoint = null;
    const sources = [];                               // where a GraphQL query comes from
    const take = (flag, val) => {
      const str = String(val ?? '');
      if (['-X', '--method'].includes(flag)) method = str.replace(/^=/, '').toUpperCase();
      if (['-f', '--raw-field', '-F', '--field'].includes(flag)) {
        hasBody = true;
        const eq = str.indexOf('=');
        if (eq > 0 && str.slice(0, eq) === 'query') {  // other fields are GraphQL variables, not the operation
          const q = str.slice(eq + 1);
          const typed = flag === '-F' || flag === '--field';
          if (typed && q === '@-') sources.push({ src: 'stdin' });
          else if (typed && q.startsWith('@')) sources.push({ src: 'file', val: q.slice(1) });
          else sources.push({ src: 'text', val: q });
        }
      }
      if (flag === '--input') { hasBody = true; sources.push(str === '-' ? { src: 'stdin' } : { src: 'file', val: str }); }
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
    if (endpoint && effective !== 'GET' && effective !== 'HEAD' && endpointUnchecked(endpoint, effective)) {
      v.push(`\`gh api ${effective} ${endpoint}\` writes to an endpoint the shell fills in, which this hook cannot check; write the endpoint out`);
    }
    if (endpoint === 'graphql' || /\/graphql(\?|$)/.test(endpoint ?? '')) {
      v.push(...graphqlViolations('gh api graphql', sources, ctx));
    }
  }
  return v;
}

// Collections whose items are never protected settings: a variable naming an item in
// one (pulls/$n, git/refs/heads/$b) can't point a write at a protected endpoint.
const SAFE_PARENTS = new Set(['pulls', 'issues', 'comments', 'reviews', 'requested_reviewers', 'labels', 'milestones',
  'releases', 'git', 'refs', 'heads', 'tags', 'statuses', 'check-runs', 'check-suites', 'assignees', 'contents', 'commits']);
const ACTIONS_ITEM_PARENTS = new Set(['runs', 'jobs', 'artifacts', 'caches', 'workflows']);
// What can follow environments/<name> or branches/<b>/protection: a variable repo followed by
// one of these could be writing an environment's secrets, variables or branch rules, or a
// branch's protection.
const BRANCH_PROTECTION_PARTS = ['required_status_checks', 'required_pull_request_reviews', 'required_signatures',
  'enforce_admins', 'restrictions', 'required_linear_history', 'allow_force_pushes', 'allow_deletions',
  'block_creations', 'required_conversation_resolution', 'lock_branch'];
const ENV_CHILDREN = new Set(['secrets', 'variables', 'deployment-branch-policies', 'deployment_protection_rules',
  ...BRANCH_PROTECTION_PARTS, 'contexts', 'apps', 'teams', 'users']);
// A write whose endpoint has a shell variable where a protected path could go.
function endpointUnchecked(endpoint, method) {
  const segs = endpoint.split('?')[0].split('/').filter((x) => x !== '');
  return segs.some((seg, k) => {
    if (!EXPANSION.test(seg)) return false;
    const parent = segs[k - 1];
    if (SAFE_PARENTS.has(parent)) return false;
    if (ACTIONS_ITEM_PARENTS.has(parent)) {
      // protectedWrite already checks literal protected segments. Keep item
      // deletions and require other writes to name a literal operation.
      const child = segs[k + 1];
      return method !== 'DELETE' && (child === undefined || EXPANSION.test(child));
    }
    // repos/<owner>/<repo>/…: a variable owner or repo is fine when a literal part follows
    // that is not something an environment has.
    if (segs[0] === 'repos' && (k === 1 || k === 2)) {
      const after = segs.slice(k + 1);
      return !(after.some((x) => !EXPANSION.test(x)) && !after.some((x) => ENV_CHILDREN.has(x)));
    }
    return true;
  });
}

// GraphQL mutations do the same writes as the REST paths. Check the query
// text wherever it comes from; fail closed when the hook can't see it
// (a pipe or redirect, an unreadable file, a command substitution).
function graphqlViolations(label, sources, ctx) {
  const texts = [];
  let unseen = null;
  for (const s of sources) {
    // /dev/stdin and friends are stdin, not a file: reading them here would see the hook's own (empty) input.
    const isStdin = s.src === 'stdin' || (s.src === 'file' && /^(\/dev\/stdin|\/dev\/fd\/0|\/proc\/self\/fd\/0)$/.test(s.val));
    if (isStdin) {
      if (ctx.stdin?.body === undefined) { unseen = ctx.stdin?.unseen ?? 'from stdin'; continue; }
      const u = ctx.stdin.expands ? queryUnseen(ctx.stdin.body) : null;
      if (u) unseen = `from an unquoted heredoc holding ${u}; quote its delimiter: <<'EOF'`;
      texts.push(ctx.stdin.body);
    } else if (s.src === 'file') {
      const text = readMaybeMsysPath(realChars(s.val), ctx.cwd);
      if (text === null) unseen = `from ${s.val}, which it cannot read`; else texts.push(text);
    } else {
      const u = queryUnseen(s.val);
      if (u) unseen = `it holds ${u}`;
      texts.push(s.val);
    }
  }
  if (texts.some((t) => PROTECTED_MUTATIONS.test(t))) {
    return [`\`${label}\` mutation approves a deployment or changes environment, branch or ruleset protection, which is the owner's alone`];
  }
  if (unseen !== null) {
    return [`\`${label}\` sends a query this hook cannot check (${unseen}); pass the query inline instead`];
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
const PROTECTION_SEGMENT = /(^|\/)(protection|rulesets)(\/|$|\?)/;
const PROTECTED_MUTATIONS = /\b(approveDeployments|rejectDeployments|(create|update|delete)Environment|(create|update|delete)BranchProtectionRule|(create|update|delete)RepositoryRuleset)\b/;
function protectedWrite(label, path, method) {
  const v = [];
  if (method === 'GET' || method === 'HEAD') return v;
  // Matched as path segments anywhere, so a variable earlier in the path can't hide them.
  if (PROTECTION_SEGMENT.test(path)) {
    v.push(`\`${label}\` changes repository protection settings`);
  }
  // Production deploys wait for the owner's approval (the `production`
  // environment's required reviewer).
  if (/(^|\/)(pending_deployments|environments)(\/|$|\?)/.test(path)) {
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
function httpViolations(prog, args, ctx, exe) {
  const readings = [];
  if (prog === 'curl' || prog === 'wget') {
    readings.push('native');
    // Windows PowerShell's curl and wget are aliases of Invoke-WebRequest (curl.exe is the
    // real one), and only Invoke-WebRequest has -Uri: then check that reading too.
    if ((ctx.syntax === 'powershell' && !exe) || args.some((a) => /^-uri?(:|$)/i.test(a))) readings.push('ps');
  } else {
    readings.push('ps');
  }
  return readings.flatMap((r) => httpReading(prog, args, ctx, r));
}
function httpReading(prog, args, ctx, mode) {
  let method = null;
  let hasBody = false;
  const urls = [];
  const bodies = [];
  for (let k = 0; k < args.length; k += 1) {
    const a = args[k];
    if (mode === 'ps') {
      // PowerShell parameters, abbreviated or with ":" (-Me Delete, -Method:Delete, -Ur …).
      const ps = a.match(/^-([A-Za-z]+)(?::(.*))?$/);
      if (ps) {
        const name = ps[1].toLowerCase();
        const val = () => {
          const x = ps[2] !== undefined ? ps[2] : args[++k];
          if (/api\.github\.com/i.test(String(x ?? '')) && !prefixOf(name, 'uri', 2)) urls.push(String(x)); // never lose a URL
          return x;
        };
        if (prefixOf(name, 'method', 2) || prefixOf(name, 'custommethod', 2)) method = String(val() ?? '').toUpperCase();
        else if (prefixOf(name, 'body', 2)) { hasBody = true; bodies.push(bodySource(val())); }
        else if (prefixOf(name, 'infile', 2)) { hasBody = true; bodies.push({ src: 'file', val: String(val() ?? '') }); }
        else if (prefixOf(name, 'uri', 2)) urls.push(String(val() ?? ''));
        continue;
      }
      if (/api\.github\.com/i.test(a)) urls.push(a);                 // the positional -Uri
      continue;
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
      // Clusters: -sSX DELETE, -sXPUT, -sd @body, -inf.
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
      v.push(...graphqlViolations(`${prog} ${u}`, bodies, ctx));
    }
  }
  return v;
}

// ---------- evaluation ----------

const TESTISH = /\b(phpunit|vitest|jest|phpstan|pytest|tsc|eslint|next (build|lint)|npm (run )?test|npm run (lint|typecheck|build)|composer (run )?(test|phpstan)|run-tests?|arch-guardrails|phpstan-local)\b/;
const CD_PROGS = new Set(['cd', 'chdir', 'pushd', 'set-location', 'sl', 'push-location']);
const MAX_DEPTH = 8;
const MAX_EVALS = 2000;
const MAX_CHARS = 20_000_000;
const TOO_DEEP = `commands nested more than ${MAX_DEPTH} levels deep (shells, wrappers or substitutions inside each other) are too deep for this hook to check`;
const TOO_BIG = 'this command expands into more nested commands than this hook can check';

// Check one command string. opts: { cwd, syntax ('bash' | 'powershell' | 'cmd'), depth, state }.
// Nested strings (bash -c, powershell -Command, …) come back through here one level deeper;
// results are memoised, so trying several readings of one command stays cheap.
export function evaluate(command, opts = {}) {
  const state = opts.state ?? { memo: new Map(), evals: 0, chars: 0 };
  const depth = opts.depth ?? 0;
  const syntax = opts.syntax ?? 'bash';
  const cwd = opts.cwd ?? process.cwd();
  if (depth > MAX_DEPTH) return { violations: [TOO_DEEP], reports: [] };
  const key = `${syntax}\0${depth}\0${cwd}\0${command}`;
  const seen = state.memo.get(key);
  if (seen) return seen;
  state.evals += 1;
  state.chars += command.length;
  if (state.evals > MAX_EVALS || state.chars > MAX_CHARS) return { violations: [TOO_BIG], reports: [] };
  const out = { violations: [], reports: [] };
  let parsed;
  try { parsed = scan(command, 0, syntax, null, 0); } catch (err) {
    if (err instanceof TooDeep) return { violations: [TOO_DEEP], reports: [] };
    throw err;
  }
  checkParsed(parsed, { command, cwd, syntax, depth, state }, out);
  const reports = [...new Map(out.reports.map((r) => [JSON.stringify(r), r])).values()];
  const result = { violations: [...new Set(out.violations)], reports };
  state.memo.set(key, result);
  return result;
}

function nestedEvaluate(ctx, text, syntax) {
  return evaluate(realChars(text), { cwd: ctx.cwd, syntax, depth: ctx.depth + 1, state: ctx.state });
}

// Shell variables set earlier in the same command text (`EP=repos/…; gh api -X DELETE "$EP"`,
// PowerShell `$ep = '…'`) are filled in before checking. Only a command made of nothing but
// assignments sets them: in `X=1 cmd $X` the shell expands $X before the assignment applies.
// A value with its own expansion ($(…), $OTHER) makes the variable unknown again: `$N` then
// stays a plain variable (N=$(gh pr list …) feeding a read query is fine), not a substitution.
const VAR_REF = /\$\{([A-Za-z_][A-Za-z0-9_]*)\}|\$([A-Za-z_][A-Za-z0-9_]*)/g;
function substitute(words, vars, syntax) {
  if (!vars.size) return words;
  return words.map((w) => w.replace(VAR_REF, (m, a, b) => {
    const key = syntax === 'powershell' ? (a ?? b).toLowerCase() : (a ?? b);
    return vars.has(key) ? vars.get(key) : m;
  }));
}
function recordAssignments(words, vars, syntax) {
  const set = (name, value) => { if (EXPANSION.test(value)) vars.delete(name); else vars.set(name, value); };
  if (syntax === 'powershell') {
    if (words.length !== 3 || words[1] !== '=' || !/^\$[A-Za-z_][A-Za-z0-9_]*$/.test(words[0])) return false;
    set(words[0].slice(1).toLowerCase(), words[2]);
    return true;
  }
  const ws = ['export', 'local', 'readonly', 'declare'].includes(words[0]) ? words.slice(1) : words;
  if (!ws.length || !ws.every((w) => /^[A-Za-z_][A-Za-z0-9_]*=/.test(w))) return false;
  for (const w of ws) set(w.slice(0, w.indexOf('=')), w.slice(w.indexOf('=') + 1));
  return true;
}

function checkParsed(parsed, env, out) {
  let cwd = env.cwd;
  const vars = new Map(env.vars ?? []);
  let p = 0;
  // Substitutions run as part of the command they sit in, so check them in that order (and
  // cwd); they run in a subshell, which sees the variables set so far.
  const subsUpTo = (idx) => {
    while (p < parsed.subs.length && parsed.subs[p].at <= idx) {
      const s = parsed.subs[p++];
      if (env.depth + 1 > MAX_DEPTH) { out.violations.push(TOO_DEEP); continue; }
      const syntax = s.parsed.syntax === 'arith' ? 'bash' : s.parsed.syntax;
      checkParsed(s.parsed, { ...env, cwd, syntax, depth: env.depth + 1, vars }, out);
    }
  };
  parsed.cmds.forEach((c, idx) => {
    subsUpTo(idx);
    const words = substitute(c.words, vars, env.syntax);
    if (recordAssignments(words, vars, env.syntax)) return;
    const nc = normalize(words);
    if (!nc) return;
    if (CD_PROGS.has(nc.prog)) {
      const target = nc.args.find((a) => !a.startsWith('-'));
      if (typeof target === 'string') cwd = resolveCwd(cwd, realChars(target));
      return;
    }
    checkWords(words, { ...env, cwd, stdin: stdinOf(parsed.cmds, idx) }, out);
    if (c.piped && (nc.prog === 'tail' || nc.prog === 'head') && idx > 0 && !/pipefail/.test(env.command)) {
      const prev = parsed.cmds[idx - 1].words.join(' ');
      const m = prev.match(TESTISH);
      if (m) out.reports.push({ rule: 'masked-exit-code', tools: `${m[1].split(' ')[0]}|${nc.prog}` });
    }
  });
  subsUpTo(Infinity);
}

// One simple command. ctx: { cwd, stdin, syntax, depth, state, command }.
function checkWords(words, ctx, out) {
  const nc = normalize(words);
  if (!nc) return;
  const v = out.violations;
  const nested = (text, syntax) => {
    const r = nestedEvaluate(ctx, text, syntax);
    v.push(...r.violations);
    out.reports.push(...r.reports);
  };
  if (nc.prog === 'git') v.push(...gitViolations(nc.args));
  if (nc.prog === 'gh') v.push(...ghViolations(nc.args, ctx));
  if (HTTP_CLIENTS.has(nc.prog)) v.push(...httpViolations(nc.prog, nc.args, ctx, nc.exe));
  if (nc.prog === 'cmd') {                          // cmd /c "…", cmd /k "…"
    const ci = nc.args.findIndex((a) => /^\/[ck]$/i.test(a));
    if (ci >= 0) nested(nc.args.slice(ci + 1).join(' '), 'cmd');
  }
  if (nc.prog === 'powershell' || nc.prog === 'pwsh') {
    // Check every place a command could start, rather than trusting one reading of the
    // host's parameters: after -Command (or any prefix of it), Windows PowerShell's bare
    // string, and a decoded -EncodedCommand. Misreading a parameter's value then can't
    // hide the real command. (pwsh's bare argument is a script file: not inspected.)
    // Duplicates are dropped here, and evaluate() memoises the rest.
    const candidates = new Set();
    for (let k = 0; k < nc.args.length; k += 1) {
      const raw = nc.args[k];
      if (!raw.startsWith('-')) {
        if (nc.prog === 'powershell') candidates.add(nc.args.slice(k).join(' '));
        continue;
      }
      const name = raw.slice(1).split(':')[0].toLowerCase();
      if (name !== '' && 'command'.startsWith(name)) { candidates.add(nc.args.slice(k + 1).join(' ')); continue; }
      if (name === 'e' || name === 'ec' || (name.length >= 2 && 'encodedcommand'.startsWith(name))) {
        if (nc.args[k + 1]) { try { candidates.add(Buffer.from(nc.args[k + 1], 'base64').toString('utf16le')); } catch { /* not base64 */ } }
      }
    }
    for (const text of candidates) nested(text, 'powershell');
  }
  if (['bash', 'sh', 'zsh'].includes(nc.prog)) {
    // -c, or a combined short-flag cluster containing c (-lc, -ec, -xc).
    const ci = nc.args.findIndex((a) => /^-[A-Za-z]*c[A-Za-z]*$/.test(a));
    if (ci >= 0 && typeof nc.args[ci + 1] === 'string') nested(nc.args[ci + 1], 'bash');
  }
  if (nc.prog === 'eval') nested(nc.args.join(' '), 'bash');
  if (nc.prog === 'iex' || nc.prog === 'invoke-expression') {
    const text = nc.args.filter((a) => !(a.length > 1 && a.startsWith('-') && 'command'.startsWith(a.slice(1).split(':')[0].toLowerCase())));
    nested(text.join(' '), 'powershell');
  }
  // A command wrapped by scripts/run-logged.sh (`bash scripts/run-logged.sh <label> -- <cmd...>`).
  const viaRunner = nc.prog === 'run-logged.sh'
    || (['bash', 'sh'].includes(nc.prog) && /(^|[\\/])run-logged\.sh$/.test(nc.args[0] ?? ''));
  if (viaRunner) {
    const dd = nc.args.indexOf('--');
    if (dd >= 0) checkWords(nc.args.slice(dd + 1), ctx, out);
  }
}

// ---------- hook entry ----------

// After a parse failure or an internal error, block only commands shaped like the
// ones this hook guards, and allow the rest rather than block every command.
const GUARDED_SHAPES = [
  /\bgit(\.exe)?\b[^\n;&|]*\b(commit|merge|rebase|cherry-pick|revert|am|pull|push|config)\b/i,
  /\bgit(\.exe)?\b[^\n;&|]*\s(-c\s|--config-env|--no-verify|--no-gpg-sign)/i,
  /\bgh(\.exe)?\b[^\n;&|]*\b(api|alias|merge)\b/i,
  /api\.github\.com/i,
  /\b(powershell|pwsh)(\.exe)?\b[^\n;&|]*\s-e(c|n[a-z]*)?\b/i,
];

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
  let syntax = 'bash';
  const check = process.argv[2] === '--check' || process.argv[2] === '--check-powershell';
  if (check) {
    command = process.argv[3] ?? '';
    if (process.argv[2] === '--check-powershell') syntax = 'powershell';
  } else {
    try {
      const input = JSON.parse(readFileSync(0, 'utf8') || '{}');
      command = String(input?.tool_input?.command ?? '');
      if (typeof input?.cwd === 'string' && input.cwd !== '') cwd = input.cwd;  // the session's working directory
      if (input?.tool_name === 'PowerShell') syntax = 'powershell';
    } catch {
      process.exit(0); // unreadable hook input: never block every command
    }
  }
  let result;
  try {
    if (process.env.BASH_GUARD_TEST_THROW === '1') throw new Error('simulated internal error (test)');
    result = evaluate(command, { cwd, syntax });
  } catch (err) {
    // A risky command must not get through unchecked (exit 1 would not block), and an
    // ordinary one should not be blocked by the hook's own failure.
    const why = err instanceof ParseError ? `could not parse it: ${err.message}` : `internal error: ${String(err?.message ?? err).slice(0, 120)}`;
    if (GUARDED_SHAPES.some((re) => re.test(command))) {
      process.stderr.write(`bash-guard: blocked, could not check this command (${why}). Simplify the command, or ask the owner.\n`);
      process.exit(2);
    }
    process.stderr.write(`bash-guard: command allowed unchecked (${why})\n`);
    process.exit(0);
  }
  const { violations, reports } = result;
  if (!check) record(reports);
  if (violations.length) {
    process.stderr.write(
      `bash-guard: blocked. ${violations.join('; ')}.\n`
      + 'This bypasses required verification (docs/ai/CONVENTIONS.md). If it is genuinely needed, '
      + 'stop and ask the owner. Do not work around it with another tool, session or credential.\n');
    process.exit(2);
  }
  if (check && reports.length) process.stdout.write(`report: ${reports.map((r) => r.rule).join(',')}\n`);
  process.exit(0);
}

main();
