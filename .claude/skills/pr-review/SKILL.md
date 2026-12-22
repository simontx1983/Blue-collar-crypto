---
name: pr-review
description: How to review a BCC pull request and record the review so the merge gate counts it. Use when asked to review a PR in any of the five repos (a full review or a delta since an earlier approval), before posting any review comment.
---

# Reviewing a pull request

This file is the single source for every agent: Claude Code loads it as a skill, and Codex reads it through `AGENTS.md`. The rules it applies live in [HANDOFF.md](../../../docs/ai/HANDOFF.md) ("Review format", "Approval gates") and [CONVENTIONS.md](../../../docs/ai/CONVENTIONS.md) (§1, §2, §3, §4, §6). This file is the procedure.

**A review counts only when it is posted on the PR, as a comment whose first line is the header, at the PR's current head.** A review relayed in chat or a handoff note counts for nothing until it is posted.

## Steps

1. **Check you may review it.**
   - You are not the implementer: read the Handoff section's `**Implementer:**` line.
   - Post under your own session name. Two reviews under one name count as one reviewer.
2. **Pin the head.** `gh pr view <N> -R simontx1983/<repo> --json headRefOid,isDraft,state,mergeable,files`.
   - Review that SHA and name it in the header. If the head moves while you work, review the new delta too.
   - Quote SHAs only from command output.
3. **Choose full or delta.**
   - **Full:** `git diff $(git merge-base origin/main <head>) <head>`.
   - **Delta,** when someone already approved an older head: `git diff <approved> <head>`.
     - A merge of `main`: `git show --remerge-diff <merge>` shows how conflicts were resolved. Also compare the PR's own `+`/`-` lines before and after (`git diff <base>...<old>` against `git diff <base>...<new>`); only the context should differ.
     - If the delta touches more than its commit message says, widen to a full review.
4. **Read the change against the rules.**
   - **Backend:** §1–§9, or run the `arch-guardrails-reviewer` subagent.
   - **Frontend:** §2 (no business logic, typed client, no `as any`, reduced motion, memoized feed cards, keyboard), or run the `frontend-reviewer` subagent.
   - **REST or view-model shapes:** `/api-contract-guard`; builder, contract and `types.ts` move together (§3).
   - **REST, on-chain writer, cron or user input:** check input, permissions, throttling and what the answer reveals, and say in the review what you found. Outside sign-in, wallets, money, private member data and security this is the only review it gets.
   - **Check claims against the real code.** Grep the server builder, not a test fixture. A hand-made fixture can agree with a bug.
   - **Tests must be able to fail.** Ask which line each test would catch if reverted. Watch for file-level stubs that leak into other suites (they need separate processes). A test that only calls a method directly can't see how WordPress wires it.
5. **Check that CI tested this head on current `main`.**
   - `gh pr checks <N> -R simontx1983/<repo>`: every required check green, including **Vercel** on bcc-frontend (`next build` runs only there).
   - A PR run tests a merge commit built when it started. Find its base in the job log: `gh run view <run> -R simontx1983/<repo> --job <job> --log | grep -m1 "HEAD is now at"` prints `Merge <head> into <base>`. The run's `pull_requests[].base.sha` field can name a different commit, so use the log.
   - If `<base>` is not `git rev-parse origin/main`, the green is stale. Say so in the review and name what `main` changed since (`git diff --stat <base> origin/main`). Check overlap with the PR's files and `git merge-tree --write-tree origin/main <head>`. The merger refreshes it ([merge-gate](../merge-gate/SKILL.md)).
6. **Copy changes: run the wording guard on the branch, yourself.**
   - The guard's default scope is the shared `bcc-frontend` checkout. Run plainly from a branch worktree, it never reads the branch. A "PASS" in a PR body counts only if it names how the guard was pointed at the branch.
   - Point it at a checkout of the PR head. A detached worktree needs no `node_modules` for this. Then read the file count it prints:

     ```bash
     # from an umbrella checkout at origin/main
     BCC_FRONTEND_DIR=<frontend worktree at the PR head> bash scripts/cadence-pressure-guard.sh
     ```

   - Without a worktree, apply its patterns to the PR's added lines, with a positive control:

     ```bash
     eval "$(sed -n '/^PATTERNS=(/,/^)/p' scripts/cadence-pressure-guard.sh)"
     git -C bcc-frontend diff origin/main...<head> -- src | grep -E '^\+[^+]' > added.txt
     for p in "${PATTERNS[@]}"; do grep -nIEi -- "$p" added.txt; done   # expect nothing
     # cadence-pressure-guard:allow — positive control for the guard's own pattern
     printf '+ you should vouch\n' | grep -cIEi -- "${PATTERNS[5]}"      # control: 1
     ```

   - The patterns also cover `aria-*`, screen-reader text and test strings.
7. **Check public wording.** All five repos are public ([SECURITY.md](../../../docs/ai/SECURITY.md)): describe a security fix, not the attack; cite `F-NNN (private tracker)`; no production counts or ids, server addresses, account users, ports or key material. This applies to your review too.
8. **Write the review** to a file. The first line is exactly:

   ```markdown
   **Review: independent · <your session name> (<provider>) · APPROVE @ `<head sha>`**
   ```

   (`independent | architecture | security | QA`; `APPROVE | CHANGES REQUESTED | COMMENT`.) Then:
   - **Findings:** `file:line | severity | problem | fix`, or "no blocking findings";
   - **Verified:** what you checked and how (commands, line numbers);
   - **CI:** the run, its result, and the base it tested;
   - **Not verified:** what you did not run, and why;
   - **Still owed:** what is not yours to give. That covers the owner's approval for a high-risk change (HANDOFF.md gate 2: auth, permissions, wallets, financial, sensitive member data, security) and the second (security) review of a sign-in, wallet, money, private member data or security change.
9. **Post it as a comment:** `gh pr comment <N> -R simontx1983/<repo> --body-file review.md`.
   - Never `gh pr review`.
   - Never edit a posted review, even for a typo: post a new one. An edited review fails the gate.
   - No task-list checkboxes: ticking one is an edit.
10. **Run the gate and report.** `php scripts/review-record-check.php <repo> <N>` from the umbrella. Send the coordinator the verdict, the comment URL, and anything stale or still owed. A FAIL that only lacks the second reviewer of a risky change is expected.
11. **Delete the review worktree** you created once its PR is merged or closed, from the umbrella root: `python scripts/agent/retire-worktree.py "<worktree>"` (a dry run), then the same with `--apply`. Never a plain `git worktree remove`: it follows junctions and deletes their targets (CONVENTIONS.md §8). If the tool refuses, report why and leave the folder.

## Delta reviews after a coordinator commit

A coordinator's numbering commit (`v1.NEXT` → `v1.N`) or a merge of `main` still needs a delta review. For numbering, check:
- the commit changes only the PR's own markers: `v1.NEXT` occurs as often at the new head as on `main`, and `v1.N` does not occur on `main`;
- `v1.N` is the next free number: `main`'s Status line is `v1.(N−1)`;
- the entry sits directly above the previous top entry, with today's date.
