# Engineering team: standing roles and how they work together

A standing set of agent roles that keeps BCC reliable, fast and maintainable. The definitions live in [`.claude/agents/`](../../.claude/agents/). They are **configuration, not running processes**: nothing monitors the platform between sessions unless a scheduled job is named here. Today there is none.

## Roles

| Role | Definition | Finding prefix | Owns |
|---|---|---|---|
| Lead (coordinator) | the main session | – | **file claims: no two agents edit the same files**; backlog, assignment, reports to the owner |
| Code quality and architecture | `code-quality-auditor` | CQ | duplication, dead code, boundaries, contract drift |
| Performance and scalability | `performance-engineer` | PF | browser to database, baselines, before/after figures |
| QA and integration | `qa-engineer` | QA | whether real journeys work; confirms fixes |
| Errors and reliability | `reliability-engineer` | RL | Sentry, error causes, monitoring gaps |
| Cloudflare and infrastructure | `infrastructure-engineer` | IN | DNS, edge, caching layers, hosting limits |
| Independent review | `independent-reviewer` | – | challenges findings and changes; passes approved work to ops |
| Ops | a session the owner opens | – | merges approved work and runs releases, each with the approvals in [HANDOFF.md](HANDOFF.md) |

Building is done by `backend-implementer` and `frontend-implementer`. The rules in [HANDOFF.md](HANDOFF.md) (roles, approval gates, review format) apply, including who merges (R19).

## Rules for every role

1. **Start from what is known.** Read the backlog and the newest audit first. Re-check a serious old claim; don't rediscover it.
2. **Read code at `origin/main`** (`git show`, `git grep <pattern> origin/main`). The shared checkouts are often far behind.
3. **Audits are read-only.** No edits outside your own report, no commits, no messages on PRs (except the reviewer's own review comment).
4. **Live site:** only the signed-out GETs a visitor could make, about one a second. Never a load test, a form, a sign-up or an `Authorization` header. Go gently on staging too.
5. **No secrets or member data** in output, reports or commands. Read setting *names*, never values.
6. **Edit only the files the lead has claimed for you.** Need another one? Ask first. The lead checks the claims, every open PR and the live worktrees before granting it.
7. **One heavy local job at a time**, agreed with the lead.
8. **A zero result needs a positive control.** Show that the search can find something before you call code dead or a problem absent.
9. **"It's fine" is a valid finding** when you can show it. Don't invent work.
10. Never bypass a refusal. Report it to the lead.

## Finding format

`ID · title`, then: description · evidence (`file:line` at a named SHA, command output, or URL and time) · root cause, or **HYPOTHESIS** · user impact · severity · fix · expected benefit · effort (S under a day, M days, L weeks) · dependencies · owner role · approvals needed · how to verify. Mark each one **CONFIRMED**, **SUSPECTED** or **OPTIONAL**.

| Severity | Meaning |
|---|---|
| P0 | Critical, immediate attention |
| P1 | Serious, fix before broader onboarding |
| P2 | Meaningful improvement |
| P3 | Lower-priority maintenance |
| P4 | Future consideration |

## Flow

1. The lead writes one brief per role, with files that are off limits.
2. Roles investigate in parallel and write one report each. They message each other directly when their work overlaps.
3. `independent-reviewer` tries to disprove every P0 and P1 before it reaches the owner.
4. The lead merges duplicates into the backlog and ranks it.
5. Each fix: file claim, confirm the problem, take a baseline, smallest fix, targeted tests, draft PR.
6. The lead sends the PR to the review agent. Once approved, the review agent sends it to ops with the PR number and head SHA. That starts the merge gate; it is never the owner's approval. A contract number added by ops is a new commit, so it goes back for a delta review before the merge (R19).
7. A role that didn't build the fix re-checks the original problem, and the lead releases the claim.

**The backlog and the audit reports are private** (`.claude/handoffs/engineering-team/`, gitignored), because this repo is public and findings can include security detail. Work in flight still goes in [CURRENT_STATE.md](CURRENT_STATE.md).
