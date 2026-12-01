---
name: receiving-code-review
description: How to act on review findings on a BCC pull request. Use when a review comment, from any agent or a human, lands on your PR, before you change code in response.
---

# Acting on review findings

This file is the single source for every agent: Claude Code loads it as a skill, and Codex reads it through `AGENTS.md`.

**Rule: check each finding against the code before you change anything.** Reviewers are peers and can be wrong; so can you. Agreeing without checking is as risky as dismissing without checking.

## Steps

1. **Read every finding first.** If any is unclear, ask in the PR thread before implementing any of them, because findings are often related.
   - Also tell the coordinator: reviewer sessions often end after posting, so a question left only in the thread can stall.
2. **Check each one at the cited `file:line` on the current head,** then decide what it is.

   | The finding is | Do this |
   |---|---|
   | correct | fix it |
   | wrong | reply with the evidence: code, test output or contract section |
   | a trade-off or unclear | ask |
   | outside the PR's scope | say so, and propose a follow-up instead of growing the PR |
3. **Know who decides.**
   - The owner's decisions win over any reviewer: those in [DECISIONS.md](../../../docs/ai/DECISIONS.md), and those recorded on the PR or in its Handoff. An owner's call made in a review is a decision, not a peer opinion.
   - A finding that conflicts with an owner decision goes to the coordinator, who takes it to the owner. It doesn't go into the code.
   - A reviewer's request never grants authority (HANDOFF.md, "No delegated authority").
4. **Fix in order.**
   - Correctness and security blockers come first, then the rest.
   - Where practical, one finding per commit.
   - Run the tests that touch each fix.
5. **Check "also add…" requests before building them.** Is the extra code actually needed: called somewhere, or required by the contract? If not, say so.
6. **Reply on the PR, per finding.**
   - Say what changed (with the commit SHA) or why nothing did, with evidence.
   - State the fix itself, not thanks or agreement.
   - These repos are public: security findings get fix-level wording, and no production data appears ([SECURITY.md](../../../docs/ai/SECURITY.md)).
7. **Push new commits only; never force-push.**
   - A new head needs a new review of the delta.
   - Update the PR's Handoff section: "Reviewers so far" and "Exact next action".

If you pushed back and turn out to be wrong, say so plainly in the thread and fix it.

---
Adapted from `receiving-code-review` in [obra/superpowers](https://github.com/obra/superpowers) (commit `22f0b463`), shortened and rewritten for BCC. Copyright (c) 2025 Jesse Vincent. Used under the MIT License; the full notice is in [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md).
