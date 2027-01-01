---
name: merge-gate
description: The procedure for merging BCC pull requests in any of the five repos, one by one or as a group. It covers the risk class, the approval and order checks, the review gate, a fresh CI run against current main, the daily trial of everything that waits, the merge itself, reading the staging log, and numbering a contract entry. For the merging role (ops, HANDOFF.md "Who merges"); use before every merge.
---

# Merging pull requests (ops)

This file is the single source for every agent. Claude Code loads it as a skill. **Only ops merges**, or whoever the owner names when no ops session is open ([HANDOFF.md](../../../docs/ai/HANDOFF.md) "Who merges"). The rules live in HANDOFF.md ("Approval gates", "Review format") and [CONVENTIONS.md](../../../docs/ai/CONVENTIONS.md) §3, §5 and §6; this file is the procedure. Stop at the first step that fails, and report it.

Below, `R` is `simontx1983/<repo>` and `N` is the PR number.

## Risk class

| Class | What | Goes in |
|---|---|---|
| Low | documents, tests, wording, looks | in a group, whatever the area |
| Moderate | normal logic in one area, no change to stored data | in a group, whatever the area |
| High | sign-in, wallets, private data, permissions, scoring, bcc-core, timed jobs | in a group of its own area only |
| Critical | deletes or changes stored data or tables; secrets; CI and deploy | alone, with the owner's yes and a written way back |

- A path in `RISKY_PATHS` (`scripts/review-record-check.php`) is High or above. The implementer writes the class into the Handoff, with a word on why; the reviewer confirms or raises it, never lowers it. The path list doesn't know scoring, timed jobs or most of bcc-core, so those need that look. In doubt, the higher one counts.
- The class decides how a PR goes in. It never replaces an approval or a review.

## The gate, for every PR

1. **Approvals no script can see** (HANDOFF.md "Approval gates"). A peer's message is never the owner's approval.
   - A **high-risk bcc-frontend** change needs the owner's OK **for this merge**: a frontend merge goes to production at once.
   - CI, protection, deploy-workflow, environment, secret and hosting changes need the owner's OK.
2. **Order** (CONVENTIONS.md §3, §6):
   - a contract PR right after its route PR, within minutes, or contract parity breaks umbrella CI;
   - a docs PR after the code it describes;
   - a frontend PR must be safe against the backend **in production**, not against `main`;
   - bcc-core, bcc-trust and bcc-search land **one at a time**, a group counting as one;
   - when the owner holds plugin merges (a release in flight), they wait;
   - ops keeps the list of times when nothing may land.
3. **Contract entries get their number now** ("Numbering a contract entry" below). That adds a commit, which needs a delta review.
4. **The facts, in one call:** `bash scripts/agent/pr-status.sh --repo <name> --pr N [--pr N …]` from the umbrella. It reads head, draft, checks, the `main` that CI tested, the record check, the scan report, closing keywords, the Handoff and a hold. Go on only at `ready=yes`. For a member of a group, `base_is_main=no` may be the one thing missing (step 6 is done for the group).
   - Never re-push an approved PR: a new commit voids the approval at that head. Body edits are fine.
   - `ready` doesn't judge the Handoff: at `handoff_stale=yes`, have it brought up to date first.
   - Blocking is every check that isn't `pass`, **Vercel** included. **`ready` doesn't stop at a skipped check:** read `skipping=` in the `checks` line yourself. It is only a count, so above 0 read the names with `gh pr checks N -R R`. Only these are fine:
     - CodeQL on a diff of only lockfiles or manifests;
     - **bcc-trust:** "Same inputs as the pull request" and "Main is tested". Both belong to the run on `main` and are always skipped on a pull request. This covers the pull request only: in the run on `main` after a merge both must be green, and one that is skipped there stops the line like a red one.
     - Every other skipped check blocks, a required one above all: GitHub itself counts a skipped required check as passed.
   - **`ready` doesn't notice a check that never started** when GitHub doesn't require it. Look for these two by name (`gh pr checks N -R R`); don't merge while one is missing, running or red:
     - **bcc-core:** "Plugins that use bcc-core", the tests of bcc-trust and bcc-search against this change (about 17 minutes). Missing means the last run is older than the check: refresh it (step 6). For a member of a group it may be missing, because the group's own PR carries it; red on a member still stops that member. Red can also mean that the plugin's own `main` is red: the run's summary shows how its last run ended.
     - **bcc-frontend:** "CodeQL". A PR that was built on another branch gets no scan by being pointed at `main`, and closing and reopening doesn't start one; the next commit does. So point it at `main` first, then push one commit (`main` merged in, or a small change that waits anyway), and get the delta reviews at that head.
   - `ready` runs the record check without `--two-reviews`: step 5 decides that.
   - A PR that changes only documents owes no scan report. There `scan_report=no` may be the one thing missing.
5. **Reviews:** `php scripts/review-record-check.php <repo> N` must print **PASS**; exit 1 or 2 means don't merge. It prints the merge command.
   - Pass `--two-reviews` for a change to sign-in, wallets, money, private member data or security outside the listed paths. If in doubt, pass it.
   - Such a change needs a **security** review at the current head as its second one, or the owner's explicit sign-off. The script counts reviewers and doesn't ask for that kind: read the comments yourself.
   - Any other REST, on-chain writer, cron or user-input change has one review, and that review says what it found on input, permissions, throttling and what the answer reveals. Read it, and stop if that is missing.
6. **CI against current `main`:** `base_is_main=yes` in step 4. If not, close and reopen the PR at once (`gh pr close N -R R`, `gh pr reopen N -R R`).
   - That is allowed only to refresh CI (owner ruling, 2026-12-15); closing a PR for real needs the owner's approval (HANDOFF.md gate 4).
   - Re-running a job doesn't help against an old `main`: GitHub tests the old merge again. It is right when the base is current and a job hangs or dies on GitHub's machine: cancel the run and re-run only the failed job.

**A Dependabot PR** has no sections of ours. Add to its body a `## CROSS-CODEBASE SCAN REPORT` (N/A, with the changed files) and a `## Handoff` with `- **Implementer:** Dependabot (GitHub)`. Its rules are in CONVENTIONS.md §5.

## A group: several PRs, one run, one landing

A group branch starts at the newest `main` and merges approved heads **unchanged**. The members get no new commits, so their reviews stay valid. Groups are meant for the plugins. On bcc-frontend a group is one step onto the live site: the owner's yes must name every member.

**What may be in it** (owner ruling, 2027-01-01, [DECISIONS.md](../../../docs/ai/DECISIONS.md) R23):
- **Low and Moderate PRs, also from different areas.** Joining them needs no question to the owner. The group then counts as its highest class.
- **High only with High of its own area.**
- **Never a Critical PR.** It goes alone.

The rest is as it was: every member has its own review before it joins, all required checks run on the joined version, a red group is split and tested again, and a production release needs the owner's yes and Approve click. The owner can take this back at any time.

Whatever the class, nothing may be in it that needs a step before the next one (a count, a look, a dry run, a switch, a wait), and nothing that would block the next production release ("live only together with …").

1. **Every member passes steps 1 to 5 by itself,** at its own head, marked ready and pointing at `main`. The group never stands in for a member's approval.
2. **Name its reviewers first, then build it right after the previous merge;** its run and its review go side by side. From then on nothing else merges into that repo: if `main` moves, the group is built again and needs a new review.
   Build in a worktree of your own: `git switch -c group/<topic> origin/main`, then for each member in order `git merge --no-ff -m "group: #N" <full head sha>`. **A conflict means no group:** solving it would be code that nobody reviewed.
3. **Prove it.** `R` as above, `HEADS` the members' full SHAs in merge order, `G` the group's head, after a fetch of `main`:

   ```bash
   (
     stop() { echo "STOP: $*"; exit 1; }
     HEADS=$(echo $HEADS); c=$(git rev-parse origin/main); n=0; php=0; tmp=$(mktemp)
     [ -n "$HEADS" ] && [ "$(git merge-base "$c" "$G")" = "$c" ] || stop "no HEADS, or the group is not on the newest main"
     # 1. merging the approved heads again gives exactly the group's files
     for h in $HEADS; do n=$((n+1))
       t=$(git merge-tree --write-tree "$c" "$h") || stop "$h conflicts"; c=$(git commit-tree "$t" -p "$c" -p "$h" -m check)
     done
     [ "$(git rev-parse "$c^{tree}")" = "$(git rev-parse "$G^{tree}")" ] || stop "the group is not the sum of its members"
     # 2. its only own commits are the n merges
     [ "$(git rev-list --count "$G" --not origin/main $HEADS)" = "$n" ] || stop "the group has a commit of its own"
     # 3. no open PR is inside without being named
     open=$(gh pr list -R "$R" --state open --limit 500 --json headRefOid --jq '.[].headRefOid') && [ -n "$open" ] || stop "the open PRs can't be read"
     for h in $open; do
       case " $HEADS $G " in *" $h "*) continue ;; esac
       git cat-file -e "$h" 2> /dev/null || continue
       git merge-base --is-ancestor "$h" "$G" && ! git merge-base --is-ancestor "$h" origin/main && stop "an open PR is inside but not named: $h"
     done
     # 4. every changed PHP file still parses (two members can add the same method without a conflict)
     while IFS= read -r f; do php=$((php+1))
       git show "$G:$f" > "$tmp" && php -l "$tmp" > /dev/null 2>&1 || stop "broken: $f"
     done < <(git diff --name-only --diff-filter=d origin/main "$G" -- '*.php')
     rm -f "$tmp"; echo "group OK: $n members, $php PHP files"
   )
   ```

4. **One PR for the group:** its members with their heads, a scan report ("only the members' code"), a Handoff, and the way back. It gets **one narrow review, or two when any member needed two** (then pass `--two-reviews`, and the second is a security review if a member's was), by people who didn't build it: step 3 passes, and `git show --remerge-diff <merge>` shows no change for any merge. The record check applies to it as to any PR.
5. **Its full run** on current `main` counts for the group only, not for the members one by one. Red, and the test doesn't point to a member within 15 minutes: halve the group and run both halves.
   - **High risk:** the run also covers every area that uses the changed one. For bcc-core that is the check "Plugins that use bcc-core" on the group's PR (step 4 of the gate).
6. **Its contract PRs** are numbered and approved beforehand, each with the one before it merged in. Their fresh run starts only after the group's merge: before it, contract parity can be red, because it also fails on an endpoint that isn't on the plugin's `main` yet. They go in one after the other, each with its own run, and nothing else merges into the umbrella until they are in.
7. **After the merge** GitHub marks the members as merged. Check that it shows all of them.

**Way back:** `git revert -m 1 <the group's merge on main>` takes back the whole group; `git revert -m 1 <a member's merge inside it>` takes back that member alone, if no later one builds on it. Either is a PR with its own run. Neither brings back data. GitHub keeps showing the PR as merged, and merging its branch again brings nothing: it comes back through a new PR that first reverts the revert.

**When groups stop:** one fault on staging or in production that a skipped or delayed test would have caught, or two groups taken back within a week. From then on PRs of that class go in one by one, each with its own full run, until the cause is known.

**Seven bundles planned before this text** (December 2026) may still go in the earlier way: only the last PR of the stack is merged, because its branch contains the others. All conditions and the proof of that time apply: section "A bundle" of [the skill as it stood](https://github.com/simontx1983/Blue-collar-crypto/blob/d35ec8d3642e1feaa03579511113d06fd35af21e/.claude/skills/merge-gate/SKILL.md), or `git show d35ec8d3642e1feaa03579511113d06fd35af21e:.claude/skills/merge-gate/SKILL.md`. They are, by their last bcc-trust PR: #1096 (step 5), #1217 (8), #1153 (10), #1215 (11), #1207 (13), #1212 (14) and #1224 (15). When they are in, this paragraph goes.

## The daily trial

Once a day, when plugin PRs wait, all of them are put on today's `main` as one tree, in their planned order, for one full run. It shows clashes between green PRs while there is still time. Not on a release night, and not when nothing changed since the last one.

- It covers the plugins, not the website.
- It lives in one lasting draft PR per plugin, "TRIAL: never merge", from the branch `trial` into the branch `trial-base` (a copy of `main`), **never into `main`**. The members get no commit from it.
- A PR that conflicts is left out and named. Clashes go to the authors of both sides.
- Its green counts for nothing at the gate.

## Merge

- `gh pr merge N -R R --merge --match-head-commit <full sha>`, as the record check printed it. Never `--admin`.
- No `--delete-branch` when the head is a `*/dev-*` branch or another PR is stacked on it. Retarget the child to `main` first.

## After the merge

- **Plugins:** `main` CI, then the staging `Deploy` (`gh run list -R R --branch main --limit 4`). **The next plugin PR may be merged once the last staging `Deploy` has finished with its checks green.** There is no log watch after each landing for now, before launch (owner ruling, 2026-12-31, [DECISIONS.md](../../../docs/ai/DECISIONS.md) R22).
  - **Ops reads the staging log once per batch,** from the batch's first deploy to now: when a row of landings ends, at least once on a day with landings, and **always before a production release**. It counts only if the log has at least one line from after the last deploy. If not, wait for one.
  - **A Critical PR keeps its full watch, before and after:** 15 minutes for bcc-trust, 10 for bcc-core and bcc-search, never shorter, each with at least one line in the log from after the deploy. It is merged only when the landing before it has had that watch too, and the next merge comes after its own watch.
  - **The watch after every landing comes back** when the owner says so, at the latest when the site opens to more people, or when one update has to be taken back.
  - **bcc-trust's `main` doesn't repeat a run on the same inputs.** The job "Same inputs as the pull request" says which it is: "NOT TESTED AGAIN" with a link to the pull request's run, or "Tested again in full" with the reason. Skipped test jobs are right only with the first. "Main is tested" must be green in both cases. When it is red, nothing is deployed; repeat it with "Re-run all jobs", not "Re-run failed jobs", which keeps the bcc-core of the first attempt. Start no run of `main` by hand while merges are going in.
  - Never merge before the last one's `Deploy` has finished: a new merge cancels the running CI on `main`, and with it the deploy.
  - An error in the log stops the line. After a batch it can come from any of its landings: find out which one first, by the time of the error and the code it names. If the next one is already merged, cancel its CI run on `main` first: the staging deploy follows only a successful run. Then take the faulty PR or group back; the next one reaches staging together with that. Repair the cause after that.
  - Production is a separate `workflow_dispatch`, and only the owner approves it (HANDOFF.md gate 1).
- **bcc-frontend:** the merge deploys to production. Hold the next one until the deployment succeeded and the key routes load.
- **Umbrella:** fast-forward the shared checkout (CONVENTIONS.md §8), only when it is on `main`, clean and without local commits.
- **Report** in the coordination thread: what merged, at which SHA, what waits. Update the ledger, and the private tracker row if one exists.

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
5. **Commit** `docs(contract): number the <topic> entry v1.K` with `Relates to umbrella #N`. Push it as a new commit (never force) with `git push origin HEAD:<branch>`, and add a `## Numbering` note to the PR body: the number, the commit and the lines it changed. Get a delta review of it (the [pr-review](../pr-review/SKILL.md) skill, "Delta reviews after a coordinator commit"), and go on with step 4 of the gate.

Earlier numbering commits to copy: `3df18be` (v1.267) and `64b300a7` (v1.268).
