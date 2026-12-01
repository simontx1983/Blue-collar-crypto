---
name: systematic-debugging
description: Root-cause-first debugging for the BCC repos. Use when a test fails, CI is red, behaviour is unexpected, or a fix did not work, before proposing or making a fix.
---

# Systematic debugging

This file is the single source for every agent: Claude Code loads it as a skill, and Codex reads it through `AGENTS.md`.

**Rule: find the cause before you change code.** A fix you can't explain is a guess, and a guess that passes a test is the worst kind.

## Steps

1. **Reproduce and read.**
   - Read the whole error, stack trace and failing assertion; note the `file:line`.
   - Reproduce with the smallest command (one test file or filter) and keep the full output: `bash <umbrella>/scripts/run-logged.sh <label> -- <cmd>` (the script lives only in the umbrella repo).
   - Ask what changed: `git log -p` and `git diff origin/main...` on the files involved.
   - For a failure that only happens in CI, compare the environment before suspecting the code: PHP extensions, `PHPRC`, the sibling `bcc-core` checkout, Node version.
2. **Trace to the origin.** Follow the bad value backwards to where it first goes wrong, and fix it there, not where it surfaces.
   - Callers: the language server's references (Claude Code). Codex has no language server, so use ast-grep or `rg`.
   - Hook wiring and REST routes: `.claude/skills/ast-grep/SKILL.md`.
   - Across repos the cause may be a stale sibling plugin, the contract, or a server emitter that a frontend fixture doesn't match.
3. **Compare with something that works.** Find a working sibling (a similar endpoint, test or repository) and list every difference, however small.
4. **One hypothesis at a time.**
   - Write it down as "X fails because Y".
   - Change one thing to test it. If the hypothesis is wrong, undo that change before trying the next one.
     - Undo by hand, or commit first and revert by SHA. `git checkout -- <file>` also wipes your other uncommitted work.
5. **Fix behind a test.**
   - Where practical, first write a regression test that fails for the bug's reason ([CONVENTIONS.md](../../../docs/ai/CONVENTIONS.md) §7).
   - Then make the smallest fix at the origin, and run the tests that touch it.

## Stop and rethink when

- **Three fixes have failed, or each fix makes a new failure appear somewhere else.** The design is the question now. Write down what you know and raise it with the coordinator before a fourth attempt.
- **You are about to add a sleep, a retry or a wider `catch` to make a test pass.** Wait on the actual condition instead, or find the race.
- **A test passes alone but fails in the suite**, or the other way round. Suspect test pollution; in BCC it is often a stub file defining functions or classes for every file loaded after it.
  - Run the file alone, then together with the one or two files that run before it.
  - If that doesn't reproduce it, stop: report what you found and let CI's full run be the search. Full suites stay in CI ([CONVENTIONS.md](../../../docs/ai/CONVENTIONS.md) §7, local test scope).
- **The same symptom keeps coming back.** Check the known traps first: [CONVENTIONS.md](../../../docs/ai/CONVENTIONS.md) §7, §8 and §10. Several known BCC failures look like code bugs but aren't (a stale `bcc-core` sibling, `PHPRC` for integration tests, regenerated `vendor/` autoloads).

## Report

State:
- the cause, with `file:line`;
- the evidence: the command and its output;
- the fix;
- the test that demonstrates it;
- what you did not verify.

---
Adapted from `systematic-debugging` in [obra/superpowers](https://github.com/obra/superpowers) (commit `22f0b463`), shortened and rewritten for BCC. Copyright (c) 2025 Jesse Vincent. Used under the MIT License; the full notice is in [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md).
