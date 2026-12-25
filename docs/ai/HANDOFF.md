# Handoff and collaboration: how agents share and continue work

This is the protocol that lets **any** agent continue another's work without the project owner reconstructing the conversation. That covers Claude Code, OpenAI Codex, or whichever provider is available. BCC's engineering knowledge belongs to the project, not to an AI provider: it lives in GitHub and in these docs.

## Principle: state lives in GitHub and in `docs/ai/`, not in a session

An agent's chat history, private memory and machine-local notes are invisible to the next agent.
- Claude's memory directory and `.claude/handoffs/` are machine-local (the latter is gitignored).
- Codex sessions share no history with Claude, and Claude shares none with Codex.

So anything another agent needs must be in one of these places:

| What | Where |
|---|---|
| Code and its progress | a pushed branch and a PR (draft if unfinished) |
| What was done, what's next, decisions, blockers | the PR description's **Handoff** section (template below) |
| Reviews | PR review comments in the standard format (below) |
| Decisions the project owner made | [DECISIONS.md](DECISIONS.md), plus the canonical doc (contract, policy) |
| Cross-cutting workstream status and who coordinates it | [CURRENT_STATE.md](CURRENT_STATE.md) |
| Claude Code or any agent starting or resuming work | [CURRENT_STATE.md "Start here"](CURRENT_STATE.md#start-here), then the live source PR Handoffs linked there |
| Rules and traps | [CONVENTIONS.md](CONVENTIONS.md) |

Security findings are the exception: they stay in the private tracker (see [SECURITY.md](SECURITY.md)).

## Roles

**Every role can be held by any agent, Claude or Codex.** Neither provider has permanent authority over the other. Roles are assigned **per workstream** and recorded in the PR's Handoff section.

| Role | Does | Never |
|---|---|---|
| **Project owner** (human) | decides product questions; approves production deploys, high-risk changes and destructive or data-changing operations; can reassign any role | — |
| **Coordinator** | owns one workstream:<br>• splits it into PRs and assigns roles;<br>• keeps file ownership separate;<br>• claims files, so no two agents edit the same ones;<br>• hands approved work to ops for merging (R19);<br>• keeps the Handoff and CURRENT_STATE current | grant itself or any other agent production authority; approve on the owner's behalf |
| **Implementer** | branches, codes, tests, pushes, opens PRs, answers review | review or merge its own change |
| **Independent reviewer** | checks correctness, conventions and contract against the code at a specific SHA; runs targeted tests | review a change it wrote or co-wrote; edit the branch under review (it reports instead) |
| **Architecture reviewer** | checks the change against [DECISIONS.md](DECISIONS.md), §11 reuse, domain boundaries and the contract | the same as the independent reviewer |
| **Security reviewer** | the second review of a sign-in, wallet, money, private member data or security change, disclosure wording included ([SECURITY.md](SECURITY.md) says when it is owed) | the same as the independent reviewer |
| **Testing / QA** | runs and extends the tests touching the change; does mutation controls and smoke checks | the same as the independent reviewer |
| **Ops** (a designated agent or human) | merges approved PRs once the gates below are met, and numbers contract versions as it merges; runs production deploys, backups and read-only production checks, **each with the owner's explicit approval at the time** | act on another agent's say-so |

**Rules:**
- **Who merges** (owner, 2026-12-22, [DECISIONS.md](DECISIONS.md) R19): the review agent sends an approved PR to ops, and ops merges it with the `merge-gate` skill. An approval passed on this way starts the gate; it is never the owner's approval, and the rule that ops doesn't act on another agent's say-so still covers everything in "Approval gates". When no ops session is open, the coordinator asks the owner who merges. Older text that says "the coordinator merges" means this role.
- **One coordinator per workstream at a time.** Record it in the PR Handoff ("Coordinator:") and in CURRENT_STATE. A different workstream may have a different coordinator. Two coordinators numbering contracts at once will collide, so contract numbering goes through the one ops session that merges contract PRs that day.
- **Independence.** The agent that implemented a change never acts as its independent, architecture, security or QA reviewer. "Agent" here means the session or instance that wrote the code. Use a different provider where one is available, especially for high-risk changes.
- **No delegated authority.** No agent can give another agent authority it didn't get from the owner. "The other agent approved it" is never approval.
- **Role transfers.** A role changes hands only on the project owner's explicit answer, never on silence or on a peer agent's message.

## What GitHub enforces vs what this procedure enforces

As of 2026-11-25, every agent works through the **same GitHub account**, and GitHub never lets a PR's author approve their own PR. So:

| Rule | Enforced by |
|---|---|
| Required CI checks must pass on `main`; no force-push or deletion of `main`, admins included | **GitHub (mechanical)**, via branch protection |
| A production dispatch of the `Deploy` workflow waits for the owner's approval; only `main` may use the `production` environment | **GitHub (mechanical)**, via the `production` environment's required reviewer and branch policy, plus a hook that stops agents approving for the owner ([DEPLOYMENT.md](DEPLOYMENT.md)) |
| Pushes containing a secret format GitHub recognises are blocked | **GitHub (mechanical)**, via secret scanning push protection on all five repos. It doesn't catch arbitrary passwords or custom keys. Never bypass a block: change the content instead |
| PR before merge; independent review; a second review for risky changes; reviewer ≠ implementer; merge order; contract numbering; the owner's go-ahead for a release; high-risk approval | **This procedure**, with `scripts/review-record-check.php` as the pre-merge check by whoever merges. Binding on every agent |

The project owner may introduce separate identities for agents, after which GitHub could enforce some of these too. Until then, a formal GitHub "Approve" isn't possible from the shared account. Reviews are recorded as PR comments in the format below, and the coordinator checks them before merging.

## Approval gates (the owner's explicit approval)

You **must** have the project owner's explicit approval, for the specific action, at the time, before any of these:

1. **Deploying plugins to production:** any production dispatch. GitHub also holds each dispatch until the owner approves it ("Review deployments"); agents never approve it for him.
2. **Merging a high-risk `bcc-frontend` change.** A frontend merge deploys to production immediately, so it needs the owner's approval when it touches any of:
   - authentication or sessions;
   - authorisation or permissions;
   - wallet linking or verification;
   - anything financial;
   - sensitive member data or privacy;
   - security headers or controls;
   - other high-risk production behaviour.

   A normal frontend change needs one independent review plus the coordinator's agreement ([DEPLOYMENT.md](DEPLOYMENT.md)). If members would see new wording, a new look or new behaviour, the coordinator also shows the owner a picture and gets a yes first. A small repair that changes none of those goes live without asking; tell the owner afterwards (R17).
3. **Writing to production data:** backfills, cleanups, migration applies, manual SQL. Do a read-only dry run first and show the result.
4. **Destructive operations on anything shared:**
   - dropping tables or columns;
   - deleting branches (**never** `*/dev-*` personal branches);
   - force-pushing;
   - rewriting history;
   - closing someone else's PR;
   - removing worktrees you didn't create.
5. **Changing configuration:** CI, branch protection or rulesets, deploy workflows or environments, secrets, or hosting.
   - Standing exception (owner, 2026-12-01): a Dependabot PR that changes only the version reference of an action already in use may be merged after an independent review. Deploy workflows are excluded and always need the owner's OK. See [CONVENTIONS.md §5 "Dependency updates"](CONVENTIONS.md#dependency-updates).
6. **Product decisions:**
   - anything in [PROJECT.md](PROJECT.md) "Open product questions";
   - anything that reverses [DECISIONS.md](DECISIONS.md);
   - new analytics events;
   - new public data fields about members.
7. **Widening access:** a writable database tool, a new credential for any tool, new permissions for an agent.

**Never bypass a refusal.** If a permission prompt, a tool or a sandbox refuses an action, stop and ask the owner. Never get it done by switching agents, sessions, tools, accounts or credentials.

## Accessing the shared docs from any environment

The umbrella repo `simontx1983/Blue-collar-crypto` is canonical for cross-project rules: <https://github.com/simontx1983/Blue-collar-crypto/tree/main/docs/ai>. How you reach it depends on the environment:

| Environment | How to reach `docs/ai/` |
|---|---|
| The full local tree (umbrella with the nested repos) | `<umbrella root>/docs/ai/`. From a plugin repo that's `../../../../../docs/ai/`; from `bcc-frontend/` it's `../docs/ai/` |
| A worktree under the umbrella's `.claude/worktrees/<name>/` | the umbrella root is three levels up: `../../../docs/ai/`. Or read the main checkout's copy, which is the same on `main` |
| A standalone clone of one nested repo, or a cloud environment | clone the umbrella read-only (`git clone --depth 1 https://github.com/simontx1983/Blue-collar-crypto.git`), or read the files on GitHub (`gh api repos/simontx1983/Blue-collar-crypto/contents/docs/ai/<FILE>.md -H "Accept: application/vnd.github.raw"`) |

**If you can't reach the shared docs** (no network, no access), **stop and get the context first**: ask the owner or the coordinator, or have it provided. Do not implement from guesses.

## Starting work

1. **Read.** [`AGENTS.md`](../../AGENTS.md) (or [`CLAUDE.md`](../../CLAUDE.md)), then [CURRENT_STATE.md](CURRENT_STATE.md), then the docs for your area ([README.md](README.md) "Reading order"). In a nested repo, also read that repo's own `AGENTS.md`.
2. **Check nobody else owns it.**
   - Look at open PRs in the affected repos (`gh pr list -R simontx1983/<repo>`) and at CURRENT_STATE.
   - If a workstream covers it, work through its coordinator.
3. **Isolate.**
   - One branch per change, off a fresh `origin/main`, in its own worktree under the **umbrella's** `.claude/worktrees/`. For example: `git -C <repo> fetch origin && git -C <repo> worktree add <umbrella>/.claude/worktrees/<short-name> -b <type>/<topic> origin/main`.
   - Never switch branches in the shared checkouts (the plugin directories, `bcc-frontend/`, the umbrella root). Never commit on `main`.
4. **Scan first.** Do the §11 duplicate scan ([CONVENTIONS.md](CONVENTIONS.md) §0) and put the report in the PR.
5. **Claim it.** Open a **draft PR early** with a filled-in Handoff section. That claims the work and tells other agents it's taken.

## While working

- **Commit and push often.** Unpushed work on one machine can be lost.
- **One pass per page.** Scan the whole page first and list everything that needs to change, then fix it in one PR with one review round and one question to the owner. Don't send a string of one-line PRs (R16).
- **Tests:** run the tests that touch your change plus the static checks ([CONVENTIONS.md](CONVENTIONS.md) §7). CI runs the full suites.
- **Contract:** if you change a REST response, update the contract (`v1.NEXT`) and `bcc-frontend/src/lib/api/types.ts` in the same change set.
- **Docs:** if your change makes something in `docs/ai/` wrong, fix it in the same PR. If the owner made a decision, add it to [DECISIONS.md](DECISIONS.md).

### Context budget (the 300K rule)

Every call re-sends the whole context, so a long-lived window costs more per
step the longer it runs; measured over 2026-12-01 to 12-09, the calls made at
300K tokens or more were under half of all calls and carried most of the
cache-read volume.

- **At about 300K context, stop and rotate.** Check with `/context`. Write the
  Handoff section and your ledger line, then continue in a fresh session (or
  `/clear` after `/rename`). State lives in GitHub and `docs/ai/`, not in the
  window, so nothing is lost.
- **Long-lived windows (coordinator, reviewers, ops) set the threshold once per
  session:** `/autocompact 300k`. A launcher can set it instead with
  `CLAUDE_CODE_AUTO_COMPACT_WINDOW=300000` in that session's environment (the
  value is a token count, at least 100000). Applying it to a window is the
  owner's call, through the coordinator.
- A compaction summary must keep the Handoff fields: PR numbers with printed
  head SHAs, the exact next action, decisions by whom and when, open questions,
  worktrees and branches, test results as printed. The read-only
  `session-state` hook (`.claude/hooks/session-state.mjs`) says so to the
  compactor and hands the fresh session its ledger line, the coordinator and
  prod lines and the HOLD marker, so they are not re-read by hand; wiring it
  is a settings change and needs the owner's approval.

## The Handoff section (every PR; update it every time you stop)

Use **printed** SHAs (`git rev-parse --short HEAD`), never ones from memory.

```markdown
## Handoff
- **Goal:** <one sentence; link the issue, decision or contract §>
- **PR / branch / head:** #<n> · `<branch>` @ `<sha>`
- **Coordinator:** <agent + provider, e.g. "Codex session (OpenAI)" / "Claude Code session (Anthropic)" / owner>
- **Implementer:** <agent + provider>   **Reviewers so far:** <agent + provider, verdict, sha>
- **Done:** <bullets>
- **Remaining:** <bullets>
- **Exact next action:** <one concrete step someone can start immediately>
- **Tests run locally:** <commands + result>   **CI on head:** <green / red: job / pending>
- **Decisions (by whom, when):** <owner-approved items with date; anything assumed is marked ASSUMPTION>
- **Dependencies / merge & deploy order:** <"merge right after umbrella#N", "deploy after core#M is released", "frontend must tolerate absent field X">
- **Blockers / open questions:** <what, and who must answer>
```

## Review format (PR comment)

All agents share one GitHub account, so a review is a PR comment (`gh pr comment <n> -R simontx1983/<repo> --body-file review.md`) that starts:

```markdown
**Review: <independent | architecture | security | QA> · <agent + provider> · <APPROVE | CHANGES REQUESTED | COMMENT> @ `<full or 8-char head sha>`**
```

The comment then lists the findings (`file:line | severity | problem | fix`), what was verified and how, and what was NOT verified.
- An APPROVE counts only for the SHA it names. A new push needs a new review of the delta.
- Ops checks before merging that the required reviews exist, at the merge SHA, from agents other than the implementer.
  - **Before every merge,** run `php scripts/review-record-check.php <repo> <pr>` from the umbrella. Merge only on PASS, with the `gh pr merge … --match-head-commit <sha>` command it prints. Exit 1 or 2 means don't merge.
  - **Only reviews posted on the PR count.** A review passed between sessions, in chat or in a handoff note counts once it is posted on the PR as a new comment whose **first line** is the header above. A preface line or a blockquote doesn't count.
  - **Posting a review:**
    - **Post it as a PR comment** (`gh pr comment`), from the shared account. Comments by accounts without write access are ignored.
      - A header posted as a GitHub PR review (`gh pr review`) fails the check whatever its verdict.
      - To fix that, post the review as a comment, then prefix the PR review's body with `Superseded:` (`gh api -X PUT repos/<owner>/<repo>/pulls/<n>/reviews/<id> -f body=…`). A submitted PR review can't be deleted.
    - Each reviewing session uses its own name in the header (e.g. `Claude subagent reviewer-2 (Anthropic)`); two reviews under one name count as one reviewer.
    - **Never edit a posted review, not even to fix a typo.** Post a new one instead.
      - An edited review fails the check, whatever it says, until its first line is prefixed with `Superseded:` (or it is deleted).
      - So does a review edited into something that is no longer a header (strikethrough, a quote, a prefix word). `Superseded:` is the only way to withdraw one.
      - Don't put task-list checkboxes in a review comment: ticking one is an edit.
      - Hiding a review on GitHub (Hide → Outdated) also counts as superseding it.
      - Only the review's author, or the coordinator on the author's word, supersedes or hides it. The check lists every superseded or hidden header it skipped.
    - **A first line that looks like a review header but doesn't match the format fails the check.** Looks like means:
      - `Review: <kind>`, `Review (<kind>)` or `<kind> review`;
      - in bold (even `**Review**:`), italic, HTML bold, plain or as a heading, optionally after an emoji;
      - followed by a separator (`·`, `|` or a dash), an upper-case verdict or `@ <sha>`.

      A correct review posted later under the same name and kind supersedes the bad one. One whose last `@ <sha>` is an older head is stale. Otherwise mark it `Superseded:`.

      Prose such as `Review: independent reviewer asked …` or `**Review response:**` is not a header. Don't start other comments with a header shape (e.g. `Review: independent · waiting …`): they block like a malformed review.
  - **One `independent` approval is the rule, in every repo** (R18). A change to sign-in, wallets, money, private member data or security needs a second approving reviewer under a different name: an `independent` or a `security` review. Architecture and QA reviews are extra.
    - The check asks for the second one by itself when a bcc-frontend PR touches a risky path (`FRONTEND_RISKY_PATHS` in the script), or when that PR's file list can't be read.
    - Everywhere else, including a backend PR, the coordinator passes `--two-reviews`.
    - A dependency update gets one review; the coordinator passes `--two-reviews` for one that changes sign-in, such as a next-auth update.
  - **The check reads the implementer from the Handoff section's `**Implementer:**` list item.** It must appear once, and not as the template placeholder.
  - **It can't tell whether a change is high-risk.** The owner's approval for those is still checked by hand ("Approval gates"), and so is the need for a second review outside the listed frontend paths.

## Handing off (either direction)

**When you stop for any reason** (end of task, end of session, usage limit):
1. Commit and push every branch. Nothing may exist only on the local machine.
2. Fill in the Handoff section on each open PR, especially **Exact next action**.
3. Update [CURRENT_STATE.md](CURRENT_STATE.md) if a workstream's state or coordinator changed. A small docs PR is fine.
4. Stop background runs and any local containers you started.
5. Delete the worktrees you opened whose PR is merged or closed, with `scripts/agent/retire-worktree.py` ([CONVENTIONS.md](CONVENTIONS.md) §8), and leave a clean `git status`. Do this at the end of every job, not only when you stop. Close a PR of yours that another one replaced, with a comment naming the replacement.
6. Tell the owner, or the next coordinator, where things stand. One line plus PR links is enough.

**When you pick work up** (from Claude, from Codex, or from a human):
1. **Check the head.** `gh pr view <n> -R simontx1983/<repo> --json headRefOid,body` must match the Handoff section. If it doesn't, the Handoff is stale: read the commits since.
2. **Read the whole PR first:** description, review comments, the linked contract PR and the decisions. Don't re-ask what's already answered.
3. **Rebuild your local state.** Check out the branch in your own worktree, refresh sibling repos to `origin/main`, and re-run the touching tests.
4. **Continue with new commits.** Never force-push. To update from `main`, merge `origin/main` in.
5. **Respect what was decided.** If you disagree with an owner-approved approach, raise it; don't silently redo it.
6. **Take ownership visibly.** Update the Handoff: Implementer or Coordinator is now you.

This works the same in both directions because it relies only on GitHub and these docs. Neither agent needs the other's memory or chat.

## Claude Code ↔ Codex specifics

- **Instruction files.**
  - Codex reads `AGENTS.md`; Claude Code reads `CLAUDE.md`. In this umbrella repo both are short entry points to the same rules in `docs/ai/`, and each nested repo has its own `AGENTS.md`.
  - A rule must never live only in one of these files: put it in `docs/ai/` and link it.
  - Tool-specific notes may differ between the two: Claude's skills and hooks, Codex's manual checks.
- **Nested repos.**
  - The plugins and `bcc-frontend` are separate git repos. An agent rooted in one of them sees that repo's `AGENTS.md`, which points back here.
  - `bcc-frontend` also has a tracked `CLAUDE.md` with frontend rules.
  - bcc-trust's `CLAUDE.md` is local-only; its §1–§9 rules are in [CONVENTIONS.md](CONVENTIONS.md) §1.
- **Claude-only automation.**
  - `.claude/skills/`, `.claude/agents/`, `.claude/hooks/` and the configured MCP servers run only in Claude Code.
  - An agent without them must run the same checks itself before committing: [CONVENTIONS.md](CONVENTIONS.md) §9 maps each tool to its script or command.
- **Memory.** No agent's private memory is a source of truth. Anything another agent needs goes in `docs/ai/` (by PR) or in the relevant PR's Handoff.
