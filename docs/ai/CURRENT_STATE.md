# Current state

**Snapshot: 2026-12-24, about 09:00 UTC** (repo tips, work in flight, the newest "Shipped" table and the open pull requests; the rest dates from 18 to 22 December). Update this page whenever a workstream starts, finishes or changes hands, and change the date when you do.

**Feature pause (owner, 2026-12-17):** until 14 February 2027 only fixes, safety work and one alert feature, "Tell me when my validator changes". Two exceptions (owner): the Articles page (2026-12-22, [DECISIONS.md](DECISIONS.md) P26), and the staff tools in the app (2026-12-23, A20, P29, P30).

## Start here

1. Read [README](README.md), [HANDOFF](HANDOFF.md) and [CONVENTIONS](CONVENTIONS.md), then this page.
2. One review per change; a second only for sign-in, wallets, money, private member data or security ([DECISIONS.md](DECISIONS.md) R18).
3. Ask the owner or the ops role for release status and holds. This page never says what is in production.
4. One pass per page: scan the whole page, list every fix, then one PR.
5. Delete your own finished worktrees with `scripts/agent/retire-worktree.py` (a dry run, then `--apply`).

## Who coordinates

The team that wrote the first 18 December snapshot has finished its work. Its coordinator, "main agent 3", closes after the Explore and Communities change (FE#658). The open PRs from earlier work are listed below.

Site speed (fewer server calls, capacity), security, plugin releases and the platform engineering audit: coordinated by "Leader agent" (Claude Code, Anthropic), from 22 December, taking over from main agent 5.

Any other workstream has no coordinator. New sessions coordinate fresh from these docs, and whoever takes a workstream records it here ([HANDOFF.md](HANDOFF.md) "Roles").

## Where `main` is

Source tips, not deployment records. The API contract is at v1.332.

| Repo | main tip |
|---|---|
| umbrella | `4334ff8f` |
| bcc-core | `a788378a` |
| bcc-search | `97d8dca9` |
| bcc-trust | `85eae728` |
| bcc-frontend | `59403413` |

**What is deployed to production for the plugins, and what the next release contains, is deliberately not recorded in this public repo.** Security and hardening work is not listed here either. The maintainers track both privately; ask the project owner or the ops role. The general release procedure is in [DEPLOYMENT.md](DEPLOYMENT.md).

**Staging frontend:** the frontend's staging target is the existing Vercel custom environment `staging`. No automatic Git branch mapping is confirmed; verify the pinned deployment SHA and hostname mapping before testing.

**Staging:** see the local private notes (`.claude/handoffs/readiness-assessment-2026-12-17/`, not in the repo).

## In flight

- Site speed (fewer server calls, capacity) and security: Leader agent's workstream (see "Who coordinates"). Ask it which files its agents hold before you start nearby work.
- Platform engineering audit, read-only, across all five repos. Roles and rules: [ENGINEERING_TEAM.md](ENGINEERING_TEAM.md). Findings are kept privately; fixes arrive as ordinary PRs.
- Articles: one page for all members' articles, a readable article page, and Blogs renamed to Articles ([DECISIONS.md](DECISIONS.md) P25 to P28, S13, S14). Coordinated by Leader agent.
  - Merged: the list route, an article's full text on its own page, and the website's Articles page with the new name and picture upload in the editor (FE#677).
  - Open: the whole article on the website (FE#679), a draft that is kept while you type (FE#685), and at most 5 new articles a day (trust#1111, umbrella#622).
  - After that: the sitemap. Category and chain filters are a later build.
- Disputes: members vote and staff confirm every result ([DECISIONS.md](DECISIONS.md) T11). The backend (trust#1106 to #1109) and its contract (umbrella#618 to #620) are approved drafts and wait for trust#1097. The website part is FE#718.
- Mentions: "Deleted member" where a mentioned account no longer exists (trust#1112, umbrella#623), then the member's handle in the mention itself (trust#1114, umbrella#625; website FE#728).

## Decided on 18 December (owner)

- Photo files are removed at delete time (the owner chose "right away"). This covers a photo post, a comment photo, an account, a page image and a blog cover. It also adds `wp bcc-core clean-orphans`, which by default only counts and deletes only with `--apply`. Done: core#227, trust#1045. `clean-orphans` finds the members' folder when run from the command line: core#228.
- Explore holds every group BCC creates, and Communities every group members create. Explore's tabs, in order: Chain Halls (first, the page Explore opens on), Validators (now `/explore/validators`), Validators Communities (delegator groups), Projects, and NFT Collections (views Collections and Groups, the NFT holder groups). On phones the tabs are one menu button that shows the current tab. Communities lists member-made groups, and its "My communities" tab lists every group the member has joined (secret groups excepted, by contract). Old links forward to the new places. Done: FE#658.
- Project and creator card backs show REPUTATION and OWNER rows. Done: FE#656.
- Chains are shown by their proper names. Done: FE#656, #657.
- Card flip fixes. Done: FE#652, #654, #655.
- The "Confirm your email" card in Settings. Done: FE#653.
- Test projects: done.
- Faster trust CI (splitting the jobs) was declined. Don't propose it again unless the owner raises it.
- Releases start when the owner is ready. Ops does all its checks, then asks him "ready to click?" before each dispatch (core, search, trust). The backup stays a full one, and his Approve click and every other step stay as they are. The rule is in [DEPLOYMENT.md](DEPLOYMENT.md) "Release checklist".

## Waiting on the owner

Each needs the owner's own yes.

- His Figma drawing of the phone bottom bar and of the member card backs. That work is on hold until then.
- The Polkadot key steps (local `.claude/handoffs/release-2026-12-18/POLKADOT-KEY-STEPS.md`).
- FE#486 (post view counts).
- The rest of the readiness assessment list (local `.claude/handoffs/readiness-assessment-2026-12-17/`).

## For the new team

- **Site speed and server calls.** Coordinated by Leader agent (see "Who coordinates"). Earlier notes are in the local private folder `.claude/handoffs/readiness-assessment-2026-12-17/`.
- **After the Explore change (FE#658):**
  - Group pages stay at `/communities/<slug>`, so the site nav marks Communities on every BCC group's page (Halls, NFT holder and delegator groups), while its back link names the Explore list.
  - The old `/communities?tab=…` redirects are temporary (307). Make them permanent (308) once the layout settles.
  - The Communities lede ("Communities started by members around shared interests.") also sits above "My communities", which now lists BCC groups too. The wording is the owner's call.
  - Some comments and test mocks still call the validator list `/explore` or say "Communities ▸ Halls".
  - bcc-trust's Halls link (`CardUrlMap::HALLS_LIST_URL`) still goes through the old `/communities?tab=halls` redirect; it could point straight at `/explore`.
  - "My communities" never lists secret groups (by contract), so a member who is only in secret groups reads "You haven't joined anything yet."
- **More project facts** (website, chain, category, start date, and a form for the owner) need backend work.
- **Halls:** the server should send a chain label in Hall and group payloads.
- **NFT card backs:** the server doesn't send the Holders and Supply figures.
- **Group card fronts** show "—" for Posts (7d) and Active.
- **Small frontend follow-ups:**
  - Confirm-email card: a test for a wrong code then a right one; a fence while a send is in flight; a sentence for one unmapped error (it needs the owner's wording); reuse of the session-lost notice; the stale session address.
  - A test that Bitcoin isn't in the community chain catalog.
  - The Hall tile's fallback uppercases names.
  - Firefox shows a one-frame flash when a card flip reverses.
- **Older list:**
  - Solana pages owned by a program should not be claimable.
  - The "Access denied" wording.
  - Outdated comments (see "Known doc drift" below).
  - A member who mistyped their email and has no wallet can't correct it.
  - Dependency warnings on bcc-frontend.
  - Drop the frontend's description decodes that the plain-text API change (trust#1041) made unneeded. Ask ops first whether it is live.
  - Creator pages are built to show floor price and volume, against "Never about price" ([DECISIONS.md](DECISIONS.md) P1). None are live.

## Dated checks

- **20 December, after 20:30 UTC:** the day-3 check (local `.claude/handoffs/release-2026-12-17/DAY-3-CHECK.md`). It needs the owner's yes for server access.
- **12 January 2027:** after the Cronos upgrade, re-check the words on `/staking/cronos-pos`.

The uptime check due on 18 December is done and healthy: most active Cosmos-type validators show uptime again. The NEAR staking page check (FE#640) on 18 December is done too: most NEAR validator pages show a commission, the sampled figures match each validator's own record, and the live texts match the approved ones.

## Shipped 2026-12-18 → 12-24 (merged to `main`)

Source changes only; feature work, not hardening.

| Area | What | PRs |
|---|---|---|
| Articles | One public page lists every member's articles, and Blogs are called Articles; the full text on an article's own page; text comes back as typed; pictures in the text go with the article; an article keeps its feed id | core#232, #233; trust#1061, #1065, #1066, #1071, #1078, #1091; FE#677, #680; umbrella#590, #593–#595, #602, #609 |
| Communities | A community that is not published is hidden with its posts, articles and photos, and nobody can join it; staff can appoint an owner where there is none, and the new owner is told; the server side of the staff tools | core#235, #239–#242; trust#979, #1069, #1076, #1077, #1079; umbrella#510, #596, #600, #601, #603 |
| Communities (website) | Start a community says its rules first; joining an NFT holder group leads to the wallet step; one card and one page per NFT collection | FE#689, #695, #696 |
| Suspended members | Their posts leave the feeds and take no comments or reactions while the suspension lasts | trust#1062, #1072; umbrella#591, #599 |
| Deleted accounts | Mentions and export files are removed too; their messages show as deleted; their handles stay taken | core#231, #234, #236, #238; trust#1068, #1082; FE#684; umbrella#592, #597, #606 |
| Reviews and vouches | A review of a member follows the rule a vouch does, and the site says why one is refused; a saved vouch shows; every review and dispute on a profile can be reached | trust#1080; FE#682, #688, #690; umbrella#604 |
| Validators | No figures that no longer hold, and no commission while the status reads unknown; failed reads are counted per hour | trust#1056, #1098, #1103; umbrella#615 |
| Feed | Captions are plain text; a mention shows the member's name while you write; Home keeps the posts you loaded for ten minutes; the text field grows with the text | trust#1057; FE#678, #701, #702, #706, #709, #715, #725, #726; umbrella#587 |
| Information pages | A public contact page, links to the official accounts, how a validator page and a member account differ, and how our team can link a page by hand | FE#697, #708, #711, #714, #716 |
| Sign-up and settings | An email typed before the wallet step is kept; clearer sign-up messages; every privacy switch saves on its own; dates and times are right in every time zone | FE#354, #683, #687, #699, #700, #707, #720 |
| Messages and notifications | Older messages can be read; a notification is a link; Messages opens each page at its top | FE#673, #686, #713, #723 |
| Look and feel | The site's own windows for confirmations; first-visit repairs; no zoom into fields on iPhones; bigger small buttons; the header on tablets; the Watching page; the analytics question on phones | FE#593, #691–#694, #698, #703–#705, #710, #712, #717, #719, #721, #722, #729 |
| Site speed | Fewer server calls from the page frame, profiles, announcements and Home; signed-out copies are never more than two windows old; short caches for member counts and other shared lists | core#230; trust#1047, #1051–#1053, #1055; FE#659–#667, #672; umbrella#580, #582, #583 |
| Front end | PeepSo's own pages on the cms address are closed to administrators too | trust#1073 |
| Photos | Photo ids are sent as text | trust#1060; FE#676; umbrella#591 |
| Health and tooling | The new Sentry organization; nine unused routes and five unused profile links removed; the wallet link lookup reads in parts; lock names carry the site, and the rank snapshot uses the shared lock; more time for the MySQL test job; the standing engineering team; a steadier script test | core#254; trust#1004, #1009, #1074, #1105, #1110; FE#668; umbrella#542, #586, #589, #621 |

## Shipped 2026-12-17 → 12-18 (merged to `main`)

Source changes only; feature work, not hardening.

| Area | What | PRs |
|---|---|---|
| GitHub sign-in | Sign in and sign up with GitHub; a notice email when a sign-in method is added, and its outcome logged | trust#1036, #1043; core#222; FE#644; umbrella#570 |
| Photos | Uploaded photos, avatars and covers are stored upright, without embedded metadata or location; `wp bcc-core clean-images` for pictures stored before; phone photos are shrunk in the browser; picture files are removed when their photo, comment, account, page image or blog cover is deleted; `wp bcc-core clean-orphans` for files left before | core#223, #225–#228; trust#1040, #1045; FE#646 |
| Email confirmation | The API says whether a member's email is confirmed; the welcome mail goes only to a new sign-up; the "Confirm your email" card; a code box after an X sign-up | trust#1042, #1044; FE#648, #653; umbrella#573 |
| Plain text | Member-typed text leaves the API, and the mail greeting, as typed | trust#1041, #1043; umbrella#572, #574 |
| Validators | Explore lists validators active on their network first; a stopped network has no self-stake for the floor or sort, and its claim is refused | trust#1035, #1038; umbrella#569, #571 |
| Cards | Readable on a phone; a blank validator back says so; flip fixes; project and creator backs gain REPUTATION and OWNER rows; every Hall chain has its proper name | FE#643, #652, #654–#657 |
| Website | Solana and NEAR staking pages; one pass over the validator page; site tidy (one corner rule, buttons, chips, rows, dark state boxes); onboarding starts with two cards | FE#640, #645–#647, #649–#651 |
| Deploys | A deploy whose connection never opens tries again on a fresh runner; the runbook says how to read such a run | core#224; search#62; trust#1039; umbrella#575 |

## Shipped 2026-12-15 → 12-17 (merged to `main`)

Source changes only; feature work, not hardening.

| Area | What | PRs |
|---|---|---|
| Validator figures | Each chain's own signing window; Solana sends none; the site dropped the old uptime figure | trust#1013, #1018; FE#605; umbrella#552, #557 |
| Validator figures | Honest status and rank: "Locked out", delisted validators stop reading active, no rank for inactive ones, every due validator gets read | trust#1017, #1022, #1024–#1026, #1028; FE#616, #622, #625; umbrella#556, #560 |
| NEAR and Solana | NEAR commissions and a new public RPC server; Solana published names and logos, with a staff take-down | trust#1020, #1030, #1031, #1034; umbrella#564 |
| Stopped networks | Stargaze and Kujira show no current figures and are left out of search; their Halls send no validator count | trust#1032; FE#600, #636; umbrella#565 |
| Validator pages | Chain name on every card, page facts and an indexable flag, active validators lead Explore, page titles follow the validator's name | trust#1011, #1019, #1029, #1033; umbrella#549, #558, #563 |
| Validator pages (website) | Blocks signed or produced, in words true for each chain; operators write a description for their pages; the claim box names the operator and the private group; stopped-network pages say so and ask search engines to skip them; the post search rule and the search-switch words | FE#639, #628, #611, #637, #618 |
| Operators | Fleet rows and summary; staff can hide a profile, and a suspension hides it | trust#1016, #1027; FE#590, #612; umbrella#555, #562 |
| Validator teams | Invite bell and email, read-only roster and "my teams", the member's own side | trust#1007; FE#581, #583, #588; umbrella#546 |
| Providers | Cosmos validator-list diagnostics and NEAR snapshot reuse | trust#997 |
| Search engines | Server-rendered Explore and floor posts, old addresses forward, titles and descriptions, empty and opted-out pages kept out | trust#1021; FE#584, #595–#599, #601, #604, #610, #615; umbrella#559 |
| Education | Guides section, staking pages (Cosmos Hub, Osmosis, Akash, Cronos POS, Polkadot, Injective), unstaking times, choosing a validator, introductions on validator pages | FE#608, #614, #619, #621, #626, #629–#631 |
| Look and feel | One site frame, a member profile and front page pass, theme panels, buttons, form fields, phone widths | FE#577, #579, #585, #589, #594, #603, #606, #607, #609, #617, #620, #623, #624, #627, #634, #635, #641, #642 |
| Cards and reviews | Score and tier from the start; no Vouch on unowned pages; removing a review erases its text | trust#1012; FE#586, #587, #591, #613; umbrella#551 |
| Feed | Reposts and quotes (read side), `can_repost` and `can_quote`, blog counting | trust#1006, #1015; core#218, #220; umbrella#544, #554 |
| Halls and search | Join and leave refusals say why; member and group search cache and accents; Hall descriptions and POL | trust#977, #984, #1023; FE#565; search#59–#61; umbrella#509, #515, #547 |
| Accounts and notices | GitHub and X linking returns to our own page; settings lists; digest opt-in; no repeat dispute emails; staff bell when an owner claim ends | trust#983, #985, #1003, #1014; FE#578, #580, #582, #592; umbrella#516, #553 |
| Health and tooling | Send-failure and read-model health checks, cron registry, the safe worktree tool, one review by default | core#217, #219, #221; trust#1005, #1008; umbrella#566, #567 |

## Open pull requests

State at the snapshot. The work named under "In flight" is not repeated here, and security and hardening work is not listed. Check `gh pr list -R simontx1983/<repo>` and each PR's comments for the live state.

| PRs | What | State |
|---|---|---|
| trust#1115, umbrella#626 | A post view counts only for a reader who may see the post | approved |
| trust#1102, umbrella#614 | A block counts in both directions in comment threads and reactions ([DECISIONS.md](DECISIONS.md) S20) | approved; merges before trust#1112 |
| trust#1100, umbrella#612 | Trending counts only posts a signed-out visitor sees | draft; the bcc-core part (core#248) is merged |
| trust#1104, umbrella#616 | An NFT community carries only the collection's name ([DECISIONS.md](DECISIONS.md) P32) | draft |
| trust#1097, umbrella#611 | Announcement text comes back as typed, and a bell keeps its whole sentence | draft; the dispute PRs wait for it |
| FE#681 | Staff screen: appoint an owner for a community that has none | draft |
| FE#724 | The website's type for a profile's links holds only the two that are pages | approved |
| FE#727 | Sentences on the website that were wrong or out of date | approved; waits for the owner's go |
| FE#730 | Your own new post stays in every post list when you press Load more | draft |
| trust#981, umbrella#512, FE#569 | Sitemap: announcements section and `updated_at` | approved; contract, then backend; frontend after the release |
| umbrella#511 | Plain group join: documented refusals | approved |
| FE#486 | Post view counts and author stats | approved; waits for the owner's launch date |
| trust#992, #993, #995; FE#395, #576; umbrella#534 | Validator teams: delegated tools and management screens | drafts; #995 has conflicts |
| trust#913, #914; FE#440; umbrella#435, #437 | Signup age eligibility | drafts |
| FE#438, #439; umbrella#433, #436 | Copyright links and privacy disclosures | drafts |
| FE#441 | Sentry 11 upgrade with telemetry privacy kept | draft |
| FE#326, #330 | Reposts, My Groups tab | drafts; each waits on a backend |
| FE#304 | Dependency update (Dependabot) | needs review |
| umbrella#518, #519 | Agent hooks (output logger, session state) | changes requested |
| umbrella#520, #521 | Agent scripts (`wait-ci.sh`, `show-at-main.sh`) | needs review |
| umbrella#491 | Directory navigation staging trial record | draft |

## Not started

**Website**
- Make the card front pick its chain the way the tab and card back do; today it can leave "Blocks produced" off.
- When the first claim is verified, check on the live site that staff can hide and show an operator's description.
- Add tests for the own-profile vouches line, a blank roster load, the handle's full stop and the touch-screen move buttons.
- Change the findings that still read "On file <date>".
- Replace "group" in the community pages outside the profile.
- `/for-validators`: "After you claim" lists only announcements, and the wallet step names only Cosmos and Polkadot. Check both against what works today, one pass.
- Drop UNCLAIMED from the top strip of a stopped, unclaimed validator page.
- Message button on list cards of stopped validators (needs a flag on list cards).
- Name the sign-in bot check provider in the Privacy Policy. Changing it moves the policy's date, so it needs the owner's yes.
- Validator-team slices C and D; button cleanup PRs 2 to 5 (check first what the site tidy, FE#647 and #650, already did).

**Backend**
- Make "Locked out" clear for a validator removed from its chain.
- Give operators who linked a wallet before their page existed a page.
- Order the dispute-notice migration after the schema step: it can run before its column exists and logs one error line before it succeeds on the next run.

**Ideas and checks**
- IndexNow; vote accounts on Solana pages (a question for the owner).
- NFT collection pages in Explore, without prices: after 14 February 2027.
- Many old local worktrees remain. Five of the frontend builder's could not be removed because a program still held them; retry after the old windows close. Removing any worktree that is not yours needs the owner's yes.

## Earlier (to 2026-12-14)

This includes the Cosmos validator-list diagnostics and NEAR snapshot reuse (trust#997), the PeepSo self-test target (core#217) and the sponsored-placement wording on the homepage and Who We Are page (FE#575). For the rest, see the merged PRs in each repo (`gh pr list --state merged`) and the contract changelog.

## Known doc drift

Fix these opportunistically in small, separate PRs. The PR that added this page fixed only the items in the last list.

**API contract** (`docs/api-contract-v1.md`):
- The safety-net `_meta` contents still differ; see [ARCHITECTURE.md](ARCHITECTURE.md) §5.
- §1.3 names `X-Request-Id` as canonical and `X-BCC-Request-Id` as an inbound compatibility alias. bcc-core now prefers `X-Request-Id` when a request carries both (core#207), but §1.3 does not yet say what happens when both headers arrive.
- §4.20 (attestations) and §4.32 (announcements) still carry "planned / not shipped" banners, but the code exists.

**Glossary** (`docs/glossary.md`):
- The Rank row cites the retired `RankService::LEVEL_TO_RANK` and a test path that no longer exists.
- Disputes are described as "panel of 5".
- A claim is described as "a wallet signature"; since v1.258 the claim request takes no signature.

**Other umbrella docs:**
- The docs-staleness guard reports about 30 stale symbol citations (renamed or removed classes and methods) across `api-contract-v1.md`, `trust-attestation-layer.md`, `TODO.md`, `domain-seams.md`, `cron-registry.md`, `database-schema.md` and `v2-roadmap.md`. Check each surrounding sentence, not just the symbol. A sweep is queued.
- `domain-seams.md`: stale line counts, and a link to the deleted `DisputeParticipationService.php`.
- `cron-registry.md`: stale line references.
- `database-schema.md`:
  - its header says the drift guard is "being added", but it has been armed since 2026-07-23;
  - its scanner-tables note conflicts with `bcc-trust:docs/scanner-schema-drop-runbook.md`.
- `proposal-cohort-overlap-dampener.md`, `proposal-fan-in-coordination.md`, `proposal-reciprocity-attestation-dampener.md`: they say "unmerged", but they merged on 2026-10-13 at multiplier 1.00.
- `v2-roadmap.md` (as of 2026-07-19) and `TODO.md` (2026-08-06) are stale; see [ROADMAP.md](ROADMAP.md).
- `rollback-procedure.md` and `testnet-deploy-checklist.md`: "production frozen pre-launch" is historical.
- `environment.md`:
  - it says CI runs trust and search on PHP 8.2 (CI pins 8.3);
  - its staging REST cache claim conflicts with `testnet-deploy-checklist.md` and with the staging cache probe.
- `dev-setup.md`: its local PHP version conflicts with `environment.md`.
- `deploy-runbook.md`: omits the deploy variable that bcc-search's production deploy requires.
- `domain-cutover-runbook.md`: its historical frontend `staging` branch reference is stale; no current staging branch is known or confirmed.
- Release order: no public doc stated core → search → trust as a rule before [DEPLOYMENT.md](DEPLOYMENT.md), and `environment.md` gives a different *activation* order.
- `validator-baseline-recovery.md` exists twice: a short version in the umbrella, and a long one in bcc-trust's `docs/` that the code cites. Neither links the other.
- `.claude/AGENTS.md`: its worked examples use paths that don't exist.
- `AGENTS.md` ("Checks to run before pushing") still says never run `composer dump-autoload`, without the two exceptions [CONVENTIONS.md](CONVENTIONS.md) §7 names.
- [CONVENTIONS.md](CONVENTIONS.md) §7 says the umbrella guards exit 2 when the plugin trees are missing; `scripts/dead-file-scan.php` exits 1 on its setup checks.

**Code comments:**
- `bcc-core:src/DB/DB.php`: the docblock still mentions the removed table-name filter.
- `bcc-trust:bcc-trust.php`: the schema-version docblock says `md5_file()`, but the hash is now normalised.
- `bcc-frontend:next.config.ts`: a Sentry comment says the app "runs on Local-by-Flywheel".
- `bcc-frontend:.github/workflows/ci.yml`: cites `knip.json`, but the file is `knip.jsonc`.

**bcc-frontend docs:**
- `README.md` lists only "Credentials + Wallet" auth providers; there are also Google and X.
- It places OG images under `app/api/`, but they are colocated `opengraph-image.tsx` files.

**Repo hygiene:**
- `bcc-core` has no README and no tracked agent instructions.
- An open PR title still carries an obsolete hold label (FE#330), and some merged PR titles still say "[HELD]".
- `bcc-trust` `tests/golden/cards.json` predates `score_state` and `handle_is_machine_made`. `scripts/verify-golden.sh` needs a live WordPress and is not in CI, and the CI staleness guard only checks that pinned fields are still emitted, so an added field is invisible to it. Re-capture both fields from a local seeded site.
- Some frontend surfaces shipped before their backend field: the card cover photo (FE#411) and the Hall Validators stat (FE#423/#425). [UNKNOWN] Confirm they degrade gracefully while the field is absent.

**Fixed by the PR that added `docs/ai/`:**
- Root `CLAUDE.md`:
  - it omitted the `code-cleanup`, `peepso-write-guard` and `ux-review` skills and the `sentry` MCP server;
  - it presented `/security-review` as a project skill (it is a built-in command);
  - it pointed at the untracked `bcc-trust/CLAUDE.md` as the only home of §1–§9.
- `README.md`: its "tracks only" list.
- `docs/dev-setup.md` §6: the "intentionally no architecture map" note.
- `.gitignore`: its comment said "four bcc-* plugins".
