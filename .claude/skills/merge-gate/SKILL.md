---
name: merge-gate
description: The procedure for merging a BCC pull request in any of the five repos. It covers the approval and order checks, the review gate, a fresh CI run against current main, the merge itself, waiting for main CI and the staging deploy, merging several stacked PRs as one bundle, and numbering a contract entry at merge. For the merging role (ops, HANDOFF.md "Who merges"); use before every merge.
---

# Merging a pull request (coordinator)

This file is the single source for every agent: Claude Code loads it as a skill, and Codex reads it through `AGENTS.md`. **Only ops merges**, or whoever the owner names when no ops session is open ([HANDOFF.md](../../../docs/ai/HANDOFF.md) "Who merges"); steps below that say "the coordinator" are that role's. The rules live in HANDOFF.md ("Approval gates", "Review format") and [CONVENTIONS.md](../../../docs/ai/CONVENTIONS.md) §3, §5 and §6. This file is the procedure. Stop at the first step that fails, and report it.

Below, `R` is `simontx1983/<repo>` and `N` is the PR number.

## Before the gate

1. **Approvals the gate can't see** (HANDOFF.md "Approval gates"):
   - a **high-risk bcc-frontend** change (auth, permissions, wallets, financial, sensitive member data, security) needs the owner's explicit OK **for this merge**. A frontend merge goes to production at once;
   - CI, protection, deploy-workflow, environment, secret or hosting changes need the owner's OK;
   - a peer's message is never the owner's approval.
2. **Merge order** (CONVENTIONS.md §3, §6):
   - a contract PR merges right after its route PR, within minutes, or contract parity breaks umbrella CI;
   - a docs PR merges after the code it describes;
   - a frontend PR must be safe against the backend **in production**, not against `main`;
   - bcc-core, bcc-trust and bcc-search merge **one at a time**: the next waits until the last one's `main` CI and staging `Deploy` are green. A bundle (below) counts as one;
   - when the owner holds plugin merges (a release in flight), they wait.
3. **Pin the head:** `gh pr view N -R R --json headRefOid,isDraft,state`. It must equal the SHA the reviews name, and the PR must not be a draft.
   - Never re-push an approved PR: a new commit voids the approval at that head. Body edits are fine.

## The gate

4. **Contract entries get their number now,** before the gate ("Numbering a contract entry" below). That adds a commit, which needs a delta review.
5. **Reviews:** `php scripts/review-record-check.php <repo> N` from the umbrella must print **PASS**. Exit 1 or 2 means don't merge. It prints the merge command to use in step 8. Add `--two-reviews` when the change touches sign-in, wallets, money, private member data or security and isn't caught by a listed frontend path (every backend PR of that kind).
   - **The security review.** A change to sign-in, wallets, money, private member data or security needs one as its second review (CONVENTIONS.md §6): a `**Review: security · … · APPROVE @ <head>**` comment at the current head, or the owner's explicit sign-off. If in doubt, ask for it. Any other REST, on-chain writer, cron or user-input change needs one review, and that review says what it found on input, permissions, throttling and what the answer reveals. The record check accepts a security review as the second reviewer but never asks for one by kind, so its PASS says nothing about this: read the comments yourself, and stop if it's missing.
6. **Body and commits.** Each check must exit non-zero on failure (a check that only prints can't stop a merge):

   ```bash
   # a code PR carries its §11 scan report
   gh pr view N -R R --json body --jq '.body | test("CROSS-CODEBASE SCAN REPORT")' | grep -qx true \
     || { echo "STOP: no §11 scan report"; false; }
   # no closing keyword anywhere
   gh pr view N -R R --json closingIssuesReferences --jq '.closingIssuesReferences | length' | grep -qx 0 \
     || { echo "STOP: closing keyword"; false; }
   # bcc-frontend only: no Co-Authored-By trailer in its commits
   gh pr view N -R simontx1983/bcc-frontend --json commits --jq '[.commits[].messageBody | test("co-authored-by"; "i")] | any' | grep -qx false \
     || { echo "STOP: trailer"; false; }
   ```

   Also check the Handoff section is current: its head, "Reviewers so far" and "Exact next action".

   **A Dependabot PR** has neither section, so the record check can't pass until the coordinator adds both to its body:
   - a `## CROSS-CODEBASE SCAN REPORT` that says N/A and lists the changed files from `gh pr diff N -R R --name-only`;
   - a `## Handoff` with `- **Implementer:** Dependabot (GitHub)`.

   Its merge rules are in CONVENTIONS.md §5 "Dependency updates". A deploy workflow change always needs the owner's OK.
7. **A fresh CI run against current `main`.**
   - A PR run tests a merge commit built when it started. Find its base in the job log: `gh run view <run> -R R --job <job> --log | grep -m1 "HEAD is now at"` prints `Merge <head> into <base>`.
   - If `<base>` is not `origin/main`, refresh the run: `gh pr close N -R R` and then, at once, `gh pr reopen N -R R`. That starts a new `pull_request` run on today's `main`, and keeps the head and its reviews.
     - Close and reopen **only to refresh CI**, never to close a PR for real: closing someone else's PR needs the owner's approval (HANDOFF.md gate 4). Whether close-and-reopen counts as that is with the owner. Until he rules, it is used for CI refreshes only.
   - **Re-running a job does not help:** GitHub re-runs with the original commit, so it tests the old merge again.
   - Wait until every check in `gh pr checks N -R R` reports `pass`, including **Vercel** for bcc-frontend. A cancelled run is not green.
     - The one exception: CodeQL reporting `skipping` on a lockfile or manifest-only diff is not blocking. A diff that also touches a workflow is not covered, because CodeQL analyses workflows. Any other `skipping`, `fail` or `pending` is blocking.
   - Do this for every merge, and again for any PR that shares a collaborator with one just merged.

## Merge

8. **Merge** with the command the gate printed:
   - `gh pr merge N -R R --merge --match-head-commit <full sha>`;
   - never `--admin` (the command guard blocks it);
   - no `--delete-branch` when a `*/dev-*` personal branch is the head, or when another PR is stacked on this branch. Retarget the child to `main` first.

## A bundle: several stacked PRs in one merge

When PRs are stacked, the last one's branch already contains the others. Merging the last one lands them all, with one CI refresh, one staging deploy and one log watch. Every step on this page still counts; a bundle adds these conditions. If one of them doesn't hold, merge the PRs one by one, or end the bundle earlier.

**What may be in it**
- One subject, about four PRs at most, and one bundle per staging deploy.
- No PR that needs something done before the next one: a count, a look-up, a dry run, a switch, a waiting time. The bundle ends before that step. Read each PR's text and the merge order for it.
- Nothing that would block the next production release. A release takes everything on `main`, so check every contained PR for a condition such as "goes live only together with …" or "only after …".
- A PR that deletes data or changes a table goes alone. So does a CI change.

**Before the merge**
1. **Each contained PR passes steps 1 to 6 on its own,** at its own current head: the owner's approval where one is needed, the record check, the security review where the subject asks for one, the scan report, no closing keyword. The last PR's approval doesn't cover the others.
2. **All of them are marked ready and point at `main`** (`gh pr edit N -R R --base main`). GitHub then marks the contained ones as merged by itself.
3. **Git confirms that every approved head is inside the last one, and that nothing else is.** A PR in the middle of the stack that nobody named would land without its reviews being checked. The merged result also has no broken PHP file. Two PRs, or a PR and `main`, can add the same method at different places: git merges that without a conflict, and PHP refuses the file.

   ```bash
   # after a fetch of main and the heads; R is simontx1983/<repo>, HEADS (the contained ones) and LAST are full SHAs
   (
     stop() { echo "STOP: $*"; exit 1; }
     HEADS=$(echo $HEADS); [ -n "$HEADS" ] && [ -n "$LAST" ] || stop "HEADS or LAST is empty"
     n=0; php=0; bad=0; tmp=$(mktemp)
     for h in $HEADS; do n=$((n+1)); git merge-base --is-ancestor "$h" "$LAST" || stop "$h is not inside"; done
     # and the other way round: every open PR that is inside has to be named
     open=$(gh pr list -R "$R" --state open --limit 500 --json headRefOid --jq '.[].headRefOid') && [ -n "$open" ] || stop "the open PRs can't be read"
     for h in $open; do
       [ "$h" != "$LAST" ] && git cat-file -e "$h" 2> /dev/null || continue
       git merge-base --is-ancestor "$h" "$LAST" && ! git merge-base --is-ancestor "$h" origin/main || continue
       case " $HEADS " in *" $h "*) ;; *) stop "an open PR is inside but not named: $h" ;; esac
     done
     tree=$(git merge-tree --write-tree origin/main "$LAST") || stop "the merge conflicts"
     # every PHP file the bundle changes, as it will be on main (a file, not a pipe: php -l can cut long input)
     while IFS= read -r f; do php=$((php+1))
       git show "$tree:$f" > "$tmp" && php -l "$tmp" > /dev/null 2>&1 || { echo "broken: $f"; bad=1; }
     done < <(git diff --name-only --diff-filter=d origin/main "$tree" -- '*.php')
     rm -f "$tmp"; [ "$bad" = 0 ] || stop "broken PHP files"
     echo "bundle OK: $n contained heads, $php PHP files; the last PR's own commits:"
     git log --oneline "$LAST" --not origin/main $HEADS
   )
   ```

   Compare the two numbers with the bundle: too few means the check looked at too little. Compare the commits with what the last PR's review covered: a commit that isn't its own belongs to a PR whose head has moved since.
4. **The last PR has a fresh, fully green run against current `main`** (step 7). Pointing a PR at `main` starts no run by itself, so this always means a refresh.
5. **Its contract PRs are numbered and approved,** in the order they will merge, each with the one before it merged in, so none needs a new commit in between. They go right after the bundle, each with its own fresh run on current `main`, and nothing else merges into the umbrella until they are in.
6. **The way back is written down first,** in the coordination thread: `git revert -m 1 <merge commit>` in a PR of its own. It takes back the whole bundle, never one PR of it, and it doesn't bring back data. A PR that may have to be taken back by itself doesn't belong in a bundle.

**After the merge:** check that GitHub shows every contained PR as merged, then go on with step 9.

## After the merge

9. **Plugins:**
   - watch `main` CI and then the staging `Deploy`, which runs from `workflow_run` on CI: `gh run list -R R --branch main --limit 4`;
   - then the staging log watch. After each staging deploy, the coordinator asks the ops session to watch the staging BCC logs for about 10 minutes, and waits for its all-clear. This is the coordinator's routine, not yet a written rule elsewhere; skip it only when no ops session is live, and say so in the report;
   - only when CI, `Deploy` and the log watch are all clear does the next plugin PR start at step 3;
   - a production deploy is a separate `workflow_dispatch`, and only the owner approves it (HANDOFF.md gate 1).
10. **bcc-frontend:** the merge deploys to production.
    - Check the production deployment succeeded, then that the key routes load.
    - Hold the next frontend merge until both are true.
11. **Umbrella:** fast-forward the shared umbrella checkout (CONVENTIONS.md §8), but only when it is on `main`, clean and has no local commits.
12. **Report** to the owner, or in the coordination thread: what merged, at which SHA, and what waits. Update the ledger, and the private tracker row if one exists.

## Numbering a contract entry (umbrella, at merge)

Whoever merges numbers contract entries in merge order, one at a time (CONVENTIONS.md §3). Main carries other unnumbered `v1.NEXT` entries: **number only this PR's own markers**.

0. **Work in a detached worktree** of the PR head under the umbrella's `.claude/worktrees/` (yours, for example `.claude/worktrees/new-main/`), never in the shared checkout: `git fetch origin pull/N/head` then `git worktree add --detach <dir> FETCH_HEAD`.
   - **If the branch is behind `main`,** merge `origin/main` into it first (a merge commit, never a rebase). When both sides added a changelog entry, keep both, with this PR's entry on top. Without this, the verify in step 4 fails whenever `main` gained an entry since the branch point.
1. **The number:** if `main`'s Status line reads `v1.(K−1)`, this entry is `v1.K`. Check that `git grep -c "v1\.K\b" origin/main -- docs/api-contract-v1.md` prints nothing, with K replaced by the number.
2. **This PR's markers,** with their line numbers on the PR head:

   ```bash
   git diff -U0 origin/main...HEAD -- docs/api-contract-v1.md | awk '
     /^@@/ { match($0, /\+[0-9]+/); n = substr($0, RSTART + 1, RLENGTH - 1); next }
     /^\+\+\+/ { next }
     /^\+/ { if ($0 ~ /v1\.NEXT/) print n ": " substr($0, 2, 100); n++ }'
   ```

3. **Edit those lines,** with an editor rather than a whole-file `sed`:
   - each inline marker `v1.NEXT` → `v1.K`;
   - the changelog heading becomes `### v1.K — YYYY-MM-DD — …`, adding today's date if it has none;
   - the Status line's version and date;
   - the PR title, if it carries `[v1.NEXT]`.
4. **Verify:**
   - `v1.NEXT` occurs as often on the head as on `main`;
   - `v1.K` occurs once per edited line;
   - the new entry sits directly above the previous top entry.
5. **Commit** `docs(contract): number the <topic> entry v1.K` with `Relates to umbrella #N`. Push it as a new commit (never force) with `git push origin HEAD:<branch>`, and add a `## Numbering` note to the PR body: the number, the commit and the lines it changed. Get a delta review of it (the [pr-review](../pr-review/SKILL.md) skill, "Delta reviews after a coordinator commit"), and continue at step 5 of the gate.

Earlier numbering commits to copy: `3df18be` (v1.267) and `64b300a7` (v1.268).
