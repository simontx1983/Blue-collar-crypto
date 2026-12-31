# Current state

**Snapshot: 2026-12-31, about 16:00 UTC.** Update this page whenever a workstream starts, finishes or changes hands, and change the date when you do.

> **DRAFT for the handoff on 1 January 2027.** It describes the state after the plugin release of 31 December. Places marked **[GAP]** are filled once that release is done, and again when the combined candidate stands on staging.

**Feature pause (owner, 2026-12-17):** until 14 February 2027 only fixes, safety work and one alert feature, "Tell me when my validator changes". Two exceptions (owner): the Articles page (2026-12-22, [DECISIONS.md](DECISIONS.md) P26), and the staff tools in the app (2026-12-23, A20, P29, P30).

## Start here

1. Read [README](README.md), [HANDOFF](HANDOFF.md) and [CONVENTIONS](CONVENTIONS.md), then this page.
2. One review per change; a second only for sign-in, wallets, money, private member data or security ([DECISIONS.md](DECISIONS.md) R18).
3. Read "Rules that changed this week" below, then [`merge-gate`](../../.claude/skills/merge-gate/SKILL.md) if you merge.
4. Finish before you start: 193 pull requests are open at the snapshot, and most of them are reviewed and only wait for their turn. Take new work only when the coordinator gives it to you.
5. One pass per page: scan the whole page, list every fix, then one PR.
6. Delete your own finished worktrees with `scripts/agent/retire-worktree.py` (a dry run, then `--apply`).
7. The private notes are in the gitignored handoffs folder (`.claude/handoffs/`), on one PC only. They hold the exact order of the line, each agent's list of what is left, and everything this page calls "private item, see the handoff notes".

## Who coordinates

One coordinator ("Leader agent", Claude Code) holds every open workstream until the handoff: site speed, security, plugin releases, Articles, disputes and the platform audit. **[GAP: the new coordinator, and when they took over.]** After that, record a change of hands here ([HANDOFF.md](HANDOFF.md) "Roles").

| Job | Does |
|---|---|
| Leader (coordinator) | file claims, order of the line, names each PR to ops, one question at a time to the owner |
| Ops | the only one who merges; contract numbers, staging log, releases |
| Review agent | independent reviews, risk classes |
| Security reviewer | the second review where one is owed; never the author |
| Code quality | the order of the waiting work, the combined candidate, the joined contract text, the weekly efficiency report |
| Frontend | the website's pull requests and their order |
| Server and wallet builders | plugin pull requests in their own area, with their contract entries |
| QA | the walk on staging before a release, tries by hand |
| Errors and CI | Sentry, test runs, the test machines |
| Validator and NFT texts | introductions and staking guides, each fact-checked before it goes live |

Role definitions: [ENGINEERING_TEAM.md](ENGINEERING_TEAM.md). Nobody merges, deploys or approves for somebody else.

## Where `main` is

Source tips, not deployment records. The API contract is at v1.386.

| Repo | main tip |
|---|---|
| umbrella | `2802ffcb` **[GAP: after the release]** |
| bcc-core | `262558e5` |
| bcc-search | `dfd70377` |
| bcc-trust | `ba86c193` **[GAP: after the release]** |
| bcc-frontend | `303bb66f` **[GAP: after the release]** |

- **Website:** a merge to `main` goes live at once, so its `main` is what visitors see.
- **Plugins:** a merge reaches staging only. **What is in production, and what is merged but not released yet, is deliberately not recorded in this public repo.** It is in the handoff notes; ask ops. The release procedure is in [DEPLOYMENT.md](DEPLOYMENT.md).
- Security and hardening work is not listed on this page.
- **Staging frontend:** the existing Vercel custom environment `staging`. No automatic Git branch mapping is confirmed; verify the pinned deployment SHA and hostname mapping before testing.

## Rules that changed this week

| Rule | Where |
|---|---|
| Every PR has a risk class (Low, Moderate, High, Critical). Finished PRs of one subject and one class go in together as a group of unchanged, approved heads. Critical ones go alone | [`merge-gate`](../../.claude/skills/merge-gate/SKILL.md); [DECISIONS.md](DECISIONS.md) R20 |
| All waiting plugin PRs are tried together on the newest `main` once a day | the same |
| No wait after each plugin landing on staging, before launch. Ops reads the staging log once per batch, and always before a production release. Critical PRs keep their full wait before and after | R22 |
| A bcc-core pull request also runs the tests of bcc-trust and bcc-search | [ci-topology.md](../ci-topology.md) |
| bcc-trust's `main` doesn't repeat a run on the same inputs | [DEPLOYMENT.md](DEPLOYMENT.md) |
| The review check asks for a second reviewer by itself when a PR touches a risky path, in every repo | [HANDOFF.md](HANDOFF.md) "Review format" |
| `retire-worktree.py --open-pr` removes a folder whose PR is still open, if GitHub has exactly the same version | [CONVENTIONS.md](CONVENTIONS.md) §8 |
| Claude Code is the only coding agent | R21 |

**Approved once, not a standing rule (owner, 2026-12-31):** one combined release candidate across areas, as a trial on staging. Production needs its own yes.

## The order of the plugin line

bcc-core, bcc-trust and bcc-search land one at a time, a group counting as one. Core goes first when a release holds both.

| Step | What | State |
|---|---|---|
| 1 | The plugin release of 31 December | **[GAP: done]** |
| 2 | One private item, alone | see the handoff notes |
| 3 | The combined candidate: 39 approved PRs (bcc-trust 26, bcc-core 12, bcc-search 1), one landing per plugin and one joined contract PR. Full tests on the joined code, two reviews, a day on staging | **[GAP: stands on staging since …; asked for production on …]** |
| 4 | trust#1281 with umbrella#729 (a Solana validator is recognised by its vote account), alone and with a release of its own | approved; FE#895 must be live first |
| 5 | A second group: the communities and Halls row, then what is left of the smaller groups | needs the owner's word, or goes in groups by area |
| 6 | The PRs that need the newest `main` merged in after step 5 | see the table below |
| 7 | Critical PRs, one by one | each with the owner's yes |
| 8 | The disputes, in one landing and one release | the website's warning goes live two days before |

The members, their heads and the conditions of each step are in the handoff notes. **Between a cut and a clean release nothing else lands on that plugin,** because a release takes the tip of `main`.

## Open pull requests

At the snapshot: bcc-trust 88, umbrella 49, bcc-frontend 29, bcc-core 23, bcc-search 4, not counting the pull request of this page. **[GAP: numbers after the release.]** "Draft" mostly means "waits for its turn". Security and hardening work is not listed, so the table is not complete. The live state is on GitHub: `gh pr list -R simontx1983/<repo> -L 200`, and each PR's Handoff section.

### Plugins and their contracts

Contract PRs go in right after the plugin change they describe.

| Group | PRs | Waits for |
|---|---|---|
| Landing on 31 December: a disconnected X or GitHub account can go to another member; the recent line on an empty feed; the name a validator is shown under | trust#1268, #1290; umbrella#670, #724, #730 | **[GAP: merged]** |
| Communities and Halls: reads that failed say so, one visibility rule, names and texts | core#251, #257, #260, #261, #263, #268, #277; trust#1126, #1127, #1131, #1154, #1157, #1164, #1183, #1221; umbrella#633, #634, #638, #649 | trust#1154 owes a repair; core#260 goes live only together with it |
| A community opens by every address it can have | trust#1253; search#71; umbrella#712; FE#844 | the row above |
| A delegator group's owner follows the page | core#278; trust#1223; umbrella#692 | changes requested on trust#1223 |
| Reviews: a removed review takes its comments along; deleting its card deletes the review | trust#1250, #1254; umbrella#709, #713; FE#845 | Critical, one by one |
| Scores: a vouch grows with its giver's account; repair buttons and page repair | trust#1203, #1236, #1252; umbrella#711 | in the candidate |
| Disputes: members vote, staff confirm ([DECISIONS.md](DECISIONS.md) T11) | trust#1106 to #1109, #1128, #1130, #1132, #1146 to #1148, #1155, #1162; umbrella#618 to #620, #635, #637, #644, #645, #650, #655; FE#718, #742, #743, #759 | the reviews row and the scores row; one stack, trust#1162 holds the others |
| After the disputes: no vouch for an own page, "Well regarded" | trust#1139, #1163; umbrella#640, #656 | trust#1162 |
| Comments: helpful marks, reports, hiding, deleting by staff | trust#1137, #1141, #1149, #1150; umbrella#639, #646, #647 | #1137 and #1141 in the candidate; #1149 owes a test repair, #1150 follows it |
| What others see of a member | trust#1092, #1100, #1129, #1143; umbrella#610, #612, #636 | #1100, #1129 and #1143 in the candidate; #1092 needs a fresh run |
| Account and refusals: a reason for each | trust#1166, #1226, #1265; umbrella#657, #693, #720 | in the candidate; umbrella#720 also holds #709 and #713 |
| Messages, bells and texts | core#245, #247, #252, #258, #284, #287; trust#1194; umbrella#669 | in the candidate, except core#287 |
| A post on another member's profile | core#259 | a doubled test helper has to go first |
| NFT holdings and names | trust#1104, #1170, #1181, #1182, #1202, #1206, #1255; umbrella#616, #663 | #1181, #1206 and #1255 in the candidate; #1182 an answer; #1104 Critical |
| Validators: figures, names and the hourly run | trust#1133 to #1135, #1151, #1192, #1216, #1227, #1234 | mostly behind trust#1281 |
| Search: a failed read is reported; a result names its chain | trust#1156, #1291; core#262; search#64; umbrella#651, #652; FE#761 | #1291 its test repair and two reviews; the others core#262 |
| Scheduled jobs say when they failed or were skipped | core#265; trust#1160, #1161, #1167, #1168 | in the candidate |
| Points from other networks | trust#1120, #1121, #1123 | the owner's answer |
| How long the log is kept; stored addresses | core#270; trust#1189; umbrella#668; FE#778 | last, alone |
| PHP versions, tests and tools | core#274, #276, #279, #281; search#68, #70; trust#1144, #1175, #1240, #1263; umbrella#702 | CI changes alone and with the owner's yes |
| Sitemap: announcements and `updated_at` | trust#981; umbrella#512; FE#569 | all three have conflicts; one job for one agent |
| Plain group join: documented refusals | umbrella#511 | `main` merged in and one review |
| Sign-up age check; copyright and privacy texts | trust#913, #914; umbrella#433, #435 to #437; FE#439, #440 | the owner: yes or no. The code is old, a yes means building it new |

One to close once trust#1252 is merged, with the owner's yes: trust#1142 with umbrella#641.

### Website

| PRs | What | Waits for |
|---|---|---|
| FE#888, #895, #856, #886, #900 | "Pages you run" note; the way by hand for a claim; editing and archiving an announcement; "Read more" on introductions; 39 Solana introductions | their turn **[GAP: which are live]** |
| FE#899 | Four guides on crypto wallets | the last fact check, one review |
| FE#852 | Report and Block in a conversation | a try with two test accounts |
| FE#820, #821, #835 | Polkadot accounts and one time limit for wallet requests | the owner's go-live |
| FE#749 | A page to stop messages | the owner's go-live |
| FE#760 | Fewer requests in the first seconds of a page | the release of 31 December, then `main` merged in |
| FE#228 | The password sign-in builds its session from one route | one real password sign-in on a local site |
| FE#868 | Dependency update (Dependabot) | one review |
| FE#851 | The website's tests in four parts | parked: no gain shown in busy hours |
| FE#326, #330 | Reposts; My Groups on Home | the owner's go; the server parts are on `main`, the screens have to be built again |
| FE#486 | Post view counts | the owner's launch day |

### Branches without a pull request

About 25 finished pieces are on GitHub as plain branches. **A pushed branch is storage: it says nothing about tests or reviews.** Each gets its draft PR at its turn; owner, head and PR text are in the agents' lists in the handoff notes. A few pieces are private items and exist only there.

## Waiting on the owner

Questions go through the coordinator, one at a time, with options to click.

- Production for the combined candidate, asked after its day on staging.
- Go-live of FE#820 and #821, then #835; FE#749; FE#845.
- trust#1182 (the weekly creator check counts all of a member's wallets), trust#1120 to #1123 (points from other networks).
- One yes for the four updates of a test tool: trust#1240, core#281, search#70, umbrella#702.
- The disputes as one landing: it needs a line in the merge-gate.
- The sign-up age check, reposts, My Groups, and the day view counts start.
- The owner's Figma drawing of the phone bottom bar and of the member card backs. That work is on hold until then.
- Private items: see the handoff notes.

## First jobs for the new team

- The first browser test of a whole journey on the website; the owner has said yes, and a plan is in the handoff notes.
- Articles, second build: filter by category and chain ([DECISIONS.md](DECISIONS.md) P25 to P28). Then the sitemap job in the table above.
- Try by hand what nobody has tried yet, before launch and with the owner: sign-up by email, Google, X and GitHub, claiming a page, a real phone, Safari and Firefox.
- The weekly efficiency report: 4 and 11 January.
- **More project facts** (website, chain, category, start date, and a form for the owner) need backend work.
- bcc-trust's Halls link (`CardUrlMap::HALLS_LIST_URL`) still goes through the old `/communities?tab=halls` address.
- Findings on a profile still read "On file <date>".

Older small items that nobody has checked again are in [the page as it stood on 24 December](https://github.com/simontx1983/Blue-collar-crypto/blob/2802ffcbe5cc4c472e771f11494fa5eaaf66315f/docs/ai/CURRENT_STATE.md), under "For the new team" and "Not started". Check each against the code before you build it.

## Dated checks

- **4 and 11 January 2027:** the weekly efficiency report.
- **12 January 2027:** after the Cronos upgrade, re-check the words on `/staking/cronos-pos`.
- **25 January, 24 February and 26 March 2027:** what the NFT and Hall introductions changed in search results.

## Shipped 2026-12-24 → 12-31 (merged to `main`)

Source changes only; feature work, not hardening. For the plugins, merged does not mean live.

| Area | What | PRs |
|---|---|---|
| Articles | The whole article on its own page; a draft is kept while you type; at most 5 new articles a day; Post or Article is chosen at the top; footnotes keep to their article | trust#1111, #1119; FE#679, #685, #746, #795, #853, #884; umbrella#622 |
| Mentions | "Deleted member" where the account is gone; a mention carries the handle | trust#1112, #1114; FE#728, #735; umbrella#623, #625 |
| Feed and posts | A view counts only for a reader who may see the post; Following can take the posts of watched pages; photo posts follow the default audience; captions and posts keep what was typed; a text sent again carries the same mark | core#256, #275, #286; trust#1115, #1124, #1282; FE#730, #750, #776, #828, #872; umbrella#626, #631 |
| Messages | A message reads as it was typed; a member's profile opens from a conversation; the list follows the badge | trust#1278; FE#803, #825, #827, #843; umbrella#727 |
| Notifications | A bell opens what it is about and keeps its whole sentence; announcement text comes back as typed | trust#1097, #1125, #1218, #1258; FE#796; umbrella#611, #632, #687, #717 |
| Profiles | Watch, Vouch and Back in view, the rest in a menu, About as a tab; the bio has a switch of its own; a chosen name and a removed picture show at once | trust#1187, #1241, #1262; FE#748, #802, #812, #819, #840, #857; umbrella#703, #719 |
| Validator pages | A page shows its own picture and link; its verified operator decides about the picture; reviews once it is claimed; every validator gets a page; an About tab | trust#1152, #1195, #1198, #1201, #1207, #1212; FE#777, #804, #875, #880; umbrella#673, #676, #679, #682 |
| Watching and bonus | Watching a page is only the page; the on-chain bonus is on every page a member owns ([DECISIONS.md](DECISIONS.md) W22) | trust#1180, #1199, #1220; umbrella#662, #675, #681, #689 |
| Validator teams | A team ends with its last owner | trust#1205; umbrella#678 |
| Communities | Staff can appoint an owner for a community that has none; a refused join says why; what could not be read says "try again" | core#249; trust#1267; FE#681, #744, #794, #858, #865; umbrella#722 |
| Introductions and guides | Introductions on validator, NFT collection and Hall pages; the guide "What is staking?" | FE#766, #771, #773, #792, #793, #798, #799, #801, #805, #811, #814, #816, #829, #874, #878, #893, #894, #896, #898 |
| Account | A member reads their own email address in Settings; the last sign-up step names what is taken; clearer sign-in messages; a goodbye after deleting an account | trust#1251, #1257; FE#823, #826, #838, #860, #863, #864, #870, #879, #883, #887; umbrella#710, #714 |
| Suspended members | Every form says why; own privacy settings stay open | trust#1185; FE#768, #797; umbrella#664 |
| Feedback | A place to tell the team what works and what doesn't | trust#1242, #1243; FE#831; umbrella#704, #705 |
| Staff screens | Simpler Users screen; report filters as menus; several NFT collections added from one list | trust#1176, #1178; FE#734, #741, #817, #839 |
| Search | The member search finds every name; fewer requests while someone types | search#63, #65, #69; FE#739, #785; umbrella#697 |
| Look and access | Readable words on the accent colour and in small text; the keyboard keeps its place; what has focus is never hidden | FE#757, #758, #780, #841, #842, #866, #890, #892 |
| Speed | One read behind a page and its title; requests for one address at the same moment share one read; a guest's right column comes with the page | FE#733, #745, #813, #818, #824, #869, #885, #889 |
| Badges | The badge answer also carries a celebration that hasn't been shown yet | trust#1171; umbrella#659 |
| Tests and tooling | PHP 8.5 and a faster test database in bcc-trust's CI; the plugins' tests on every bcc-core PR | core#285; trust#1184, #1191, #1225, #1279, #1283, #1289; umbrella#671, #674, #700, #716, #725, #728, #732, #733 |

**Earlier:** the tables for 15 to 24 December are in [the page as it stood on 24 December](https://github.com/simontx1983/Blue-collar-crypto/blob/2802ffcbe5cc4c472e771f11494fa5eaaf66315f/docs/ai/CURRENT_STATE.md). For everything else, see the merged PRs in each repo (`gh pr list --state merged`) and the contract changelog.

## Known doc drift

Fix these opportunistically in small, separate PRs. Checked again on 2026-12-31 where a search could answer it.

**API contract** (`docs/api-contract-v1.md`):
- The safety-net `_meta` contents still differ; see [ARCHITECTURE.md](ARCHITECTURE.md) §5.
- §1.3 names `X-Request-Id` as canonical and `X-BCC-Request-Id` as an inbound compatibility alias. bcc-core now prefers `X-Request-Id` when a request carries both (core#207), but §1.3 does not yet say what happens when both headers arrive.
- §4.20 (attestations) and §4.32 (announcements) still carry "planned / not shipped" banners, but the code exists.

**Glossary** (`docs/glossary.md`):
- The Rank row cites the retired `RankService::LEVEL_TO_RANK` and a test path that no longer exists.
- Disputes are described as "panel of 5".
- A claim is described as "a wallet signature"; since v1.258 the claim request takes no signature.

**Other umbrella docs:**
- The docs-staleness guard reports about 30 stale symbol citations (renamed or removed classes and methods) across `api-contract-v1.md`, `trust-attestation-layer.md`, `domain-seams.md`, `cron-registry.md`, `database-schema.md` and `v2-roadmap.md`. Check each surrounding sentence, not just the symbol. A sweep is queued.
- `domain-seams.md`: stale line counts.
- `cron-registry.md`: stale line references.
- `database-schema.md`:
  - its header says the drift guard is "being added", but it has been armed since 2026-07-23;
  - its scanner-tables note conflicts with `bcc-trust:docs/scanner-schema-drop-runbook.md`.
- `proposal-cohort-overlap-dampener.md`, `proposal-reciprocity-attestation-dampener.md`: they say "unmerged", but they merged on 2026-10-13 at multiplier 1.00.
- `v2-roadmap.md` (as of 2026-07-19) is stale; see [ROADMAP.md](ROADMAP.md).
- `rollback-procedure.md`: "production frozen pre-launch" is historical.
- `environment.md`: its staging REST cache claim conflicts with `testnet-deploy-checklist.md` and with the staging cache probe.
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
- `README.md` lists only "Credentials + Wallet" auth providers; there are also Google, X and GitHub.
- It places OG images under `app/api/`, but they are colocated `opengraph-image.tsx` files.

**Repo hygiene:**
- `bcc-core` has no README.
- An open PR title still carries an obsolete hold label (FE#330), and some merged PR titles still say "[HELD]".
- `bcc-trust` `tests/golden/cards.json` predates `score_state` and `handle_is_machine_made`. `scripts/verify-golden.sh` needs a live WordPress and is not in CI, and the CI staleness guard only checks that pinned fields are still emitted, so an added field is invisible to it. Re-capture both fields from a local seeded site.
- Some frontend surfaces shipped before their backend field: the card cover photo (FE#411) and the Hall Validators stat (FE#423/#425). [UNKNOWN] Confirm they degrade gracefully while the field is absent.
