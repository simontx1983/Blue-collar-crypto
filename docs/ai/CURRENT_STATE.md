# Current state

**Snapshot: 2027-01-01, about 21:45 UTC.** Update this page whenever a workstream starts, finishes or changes hands, and change the date when you do.

**Feature pause (owner, 2026-12-17):** until 14 February 2027 only fixes, safety work and one alert feature, "Tell me when my validator changes". Two exceptions (owner): the Articles page (2026-12-22, [DECISIONS.md](DECISIONS.md) P26), and the staff tools in the app (2026-12-23, A20, P29, P30).

## Start here

1. Read [README](README.md), [HANDOFF](HANDOFF.md) and [CONVENTIONS](CONVENTIONS.md), then this page.
2. One review per change; a second only for sign-in, wallets, money, private member data or security ([DECISIONS.md](DECISIONS.md) R18).
3. Read "Rules that changed this week" below, then [`merge-gate`](../../.claude/skills/merge-gate/SKILL.md) if you merge.
4. No new work of your own: this team finishes what is open. Something new that you find is a note for the coordinator.
5. One pass per page: scan the whole page, list every fix, then one PR.
6. Delete your own finished worktrees with `scripts/agent/retire-worktree.py` (a dry run, then `--apply`).
7. The private notes are in the gitignored handoffs folder (`.claude/handoffs/`), on one PC only. They hold a paper per area, and what this page leaves out.

## Who coordinates

One coordinator ("Leader agent", Claude Code) holds every open workstream: site speed, security, plugin releases, Articles, disputes and the platform audit. This team goes on until the project owner starts a fresh one. Record a change of hands here ([HANDOFF.md](HANDOFF.md) "Roles").

| Job | Does |
|---|---|
| Leader (coordinator) | file claims, order of the line, names each PR to ops, one question at a time to the owner |
| Ops | the only one who merges; contract numbers, staging log, releases |
| Review agent | independent reviews, risk classes |
| Security reviewer | the second review where one is owed; never the author |
| Code quality | joining plugin branches for a release, the disputes, the weekly efficiency report |
| Frontend | the website's pull requests and their order |
| Server and wallet builders | plugin pull requests in their own area, with their contract entries |
| QA | the walk on staging before a release, tries by hand |
| Errors and CI | Sentry, test runs, the test machines |
| Validator and NFT texts | introductions and staking guides, each fact-checked before it goes live |

Role definitions: [ENGINEERING_TEAM.md](ENGINEERING_TEAM.md). Nobody merges, deploys or approves for somebody else.

## Where `main` is

The API contract is at v1.397.

| Repo | main tip |
|---|---|
| umbrella | `286f1f8c`, before this page |
| bcc-core | `2db69ad7` |
| bcc-search | `f1db35c4` |
| bcc-trust | `2ad1e615` |
| bcc-frontend | `723eb4f5` |

**All four are live since 1 January 2027**, so at this moment `main` is what people use. That can change with the next merge:

- **Website:** a merge to `main` goes live at once.
- **Plugins:** a merge reaches staging only. What is merged but not released yet is not recorded in this public repo. It is in the handoff notes; ask ops. The release procedure is in [DEPLOYMENT.md](DEPLOYMENT.md).
- **Nothing lands on a plugin's `main` without the coordinator's word.** Ops merges what the coordinator has named, and nothing else.
- **Staging frontend:** the existing Vercel custom environment `staging`. No automatic Git branch mapping is confirmed; verify the pinned deployment SHA and hostname mapping before testing.

## Rules that changed this week

| Rule | Where |
|---|---|
| Every PR has a risk class (Low, Moderate, High, Critical). Finished Low and Moderate PRs go in together as a group of unchanged, approved heads, also from different areas; High ones only with others of their own area. Critical ones go alone | [`merge-gate`](../../.claude/skills/merge-gate/SKILL.md); [DECISIONS.md](DECISIONS.md) R20, R23 |
| All waiting plugin PRs are tried together on the newest `main` once a day | the same |
| No wait after each plugin landing on staging, before launch. Ops reads the staging log once per batch, and always before a production release. Critical PRs keep their full wait before and after | R22 |
| A bcc-core pull request also runs the tests of bcc-trust and bcc-search | [ci-topology.md](../ci-topology.md) |
| bcc-trust's `main` doesn't repeat a run on the same inputs | [DEPLOYMENT.md](DEPLOYMENT.md) |
| The review check asks for a second reviewer by itself when a PR touches a risky path, in every repo | [HANDOFF.md](HANDOFF.md) "Review format" |
| `retire-worktree.py --open-pr` removes a folder whose PR is still open, if GitHub has exactly the same version | [CONVENTIONS.md](CONVENTIONS.md) §8 |
| Claude Code is the only coding agent | R21 |

**Approved once, not a standing rule (owner, 2027-01-01):** the release of 1 January also held High and Critical changes of several areas. The rule in the table (R20, R23) stays as it is.

## The release of 1 January 2027

The open pull requests were joined per area, tested together on staging and released on one day: bcc-core#289, bcc-search#75, bcc-trust#1312, the website FE#925 and the contract text umbrella#745 (v1.397). Each of them lists its members.

**What is new for members:**

- **Disputes:** whoever owns a page can dispute a downvote on it, and every member one on their own profile. Members vote in the dispute room, and our staff confirm every result. A Caution review and a dispute vote need a minimum of points earned on BCC; the page says so before the press.
- **Reviews:** the question before a review is removed names everything that goes with it: the text, the comments and the owner's answer. A review with an open dispute is locked; deleting it ends the dispute. Nobody can vouch for or back a page they own.
- **Home and feed:** repost and quote a post; "My Groups" takes the place of the Signals tab; an announcement shows its title and summary.
- **Comments and messages:** a comment can be reported; a conversation has Report and Block; a message is saved with every word that was typed.
- **Validators:** the list finds a validator by its whole address; a search result names its chain, and pages that share a name are one row; a NEAR validator that is listed but does no work says so. An operator can add YouTube and links of their own, and hears about comments under an announcement.
- **Communities:** a link opens a community by every address it can have; a delegator community's owner follows the operator of its page; what can't be read says "try again" and no longer looks empty.
- **Wallets:** every wallet request has the same time limit, and a member with several Polkadot accounts chooses one.
- **Terms and Privacy Policy:** both carry the date 1 January 2027.

**For staff:** site administrators can edit a member's community, hear about a new report in the bell, and can put the wallet claiming of a validator on hold.

## Open pull requests

**By group; GitHub has the full list:** `gh pr list -R simontx1983/<repo> -L 200`, and each PR's Handoff section for its state.

### Already on `main`, still shown as open

The release holds every commit of these. They stay open only because their base is another branch. **Don't build on them and don't merge them;** the coordinator has them closed once the owner has said yes. Their branches stay.

| Repo | PRs |
|---|---|
| bcc-core | #259, #260, #261, #263, #268, #279 |
| bcc-trust | #1107 to #1109, #1128, #1130 to #1132, #1146 to #1150, #1154, #1155, #1157, #1162 to #1164, #1183, #1248, #1254 |
| bcc-search | #64 |
| umbrella | #619, #620, #635, #637, #638, #644, #645, #647, #650, #655, #656, #709, #712, #713 |
| bcc-frontend | #742, #743, #759 |

### Really open

All of them wait until the coordinator names them to ops. "Off" means: built so that nothing changes until it is switched on.

| What | PRs |
|---|---|
| Post view counts, off | core#291; trust#1313; umbrella#743; FE#926. FE#486 is the older version |
| Posts from others on a member's profile, off | trust#1314; FE#930 |
| Reports: a validator page's operator can be reported from the page; three more reasons | trust#1311, #1316, #1318 (one stack); FE#935 |
| Sign-up: one box for "18 or older" and the Terms, and one question for earlier members, off | trust#1315; umbrella#744; FE#932, #933. Older versions: trust#913, #914; umbrella#435, #437; FE#440, #921 |
| An end date for some stored data and for our own log files, off | core#292; trust#1317 |
| A form to ask for a picture to be removed, off | core#293; trust#1319 |
| More posts load only on a press of "Load more" | FE#931 |
| The suspension notice says where to write if it is a mistake | FE#934 |
| Copyright and privacy texts | umbrella#433, #436; FE#439 |
| Checks and libraries | core#281, #290; FE#851, #927 |
| Replaced by FE#923 and FE#920, which are live | FE#326, #330 |

### Branches without a pull request

Some pieces are stored as branches without a PR; see the handoff notes. **A stored branch says nothing about tests or reviews.**

## Waiting on the owner

Questions go through the coordinator, one at a time, with options to click.

- Closing the pull requests that are already on `main`.
- Everything people will see, before it goes live.
- The approval of each production deploy.
- The copyright and privacy texts: yes or no.
- Every change of the checks (core#281, #290; FE#851): each goes alone and with the owner's yes.
- The owner's Figma drawing of the phone bottom bar and of the member card backs. That work is on hold until then.

## Known, not started

- The first browser test of a whole journey on the website; the owner has said yes.
- Articles, second build: filter by category and chain ([DECISIONS.md](DECISIONS.md) P25 to P28).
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

## Shipped 2026-12-24 → 2027-01-01 (merged to `main`)

Source changes only; a selection, without the release of 1 January (above). The contract text of the combined candidate is umbrella#735.

| Area | What | PRs |
|---|---|---|
| Articles | The whole article on its own page; a draft is kept while you type; at most 5 new articles a day; Post or Article is chosen at the top; footnotes keep to their article; the Articles tab respects blocks | trust#1111, #1119, #1129; FE#679, #685, #746, #795, #853, #884; umbrella#622 |
| Mentions | "Deleted member" where the account is gone; a mention carries the handle | trust#1112, #1114; FE#728, #735; umbrella#623, #625 |
| Feed and posts | A view counts only for a reader who may see the post; Following can take the posts of watched pages; photo posts follow the default audience; captions and posts keep what was typed; a text sent again carries the same mark; the recent line on an empty feed follows the viewer rules; one press of "send" stores one text; a text keeps its backslashes; trending hashtags count only posts a signed-out visitor sees | core#256, #275, #286, #284; trust#1115, #1124, #1282, #1290, #1194, #1100; FE#730, #750, #776, #828, #872; umbrella#626, #631, #730, #612 |
| Messages | A message reads as it was typed; a member's profile opens from a conversation; the list follows the badge; a page of a conversation counts only messages that exist | trust#1278; FE#803, #825, #827, #843, #907; umbrella#727; core#245 |
| Notifications | A bell opens what it is about and keeps its whole sentence; announcement text comes back as typed; a bell's text never breaks off inside a character | trust#1097, #1125, #1218, #1258; FE#796; umbrella#611, #632, #687, #717; core#247 |
| Profiles | Watch, Vouch and Back in view, the rest in a menu, About as a tab; the bio has a switch of its own; a chosen name and a removed picture show at once; the note at "Pages you run" says what the switch does to posts | trust#1187, #1241, #1262; FE#748, #802, #812, #819, #840, #857, #888; umbrella#703, #719 |
| Validator pages | A page shows its own picture and link; its verified operator decides about the picture; reviews once it is claimed; every validator gets a page; an About tab; an operator can edit and archive an announcement; a claim offers the way by hand when the check on the chain keeps failing; an owner can add the wallet proof on their own page; a Solana validator is recognised by its vote account; a page stays with its owner until the last valid claim ends; own stake is 0 when the chain says so | trust#1152, #1195, #1198, #1201, #1207, #1212, #1216, #1281, #1299; FE#777, #804, #875, #880, #856, #895, #915; umbrella#673, #676, #679, #682, #670, #729 |
| Watching and bonus | Watching a page is only the page; the on-chain bonus is on every page a member owns ([DECISIONS.md](DECISIONS.md) W22) | trust#1180, #1199, #1220; umbrella#662, #675, #681, #689 |
| Validator teams | A team ends with its last owner | trust#1205; umbrella#678 |
| Communities | Staff can appoint an owner for a community that has none; a refused join says why; what could not be read, a Halls list and the 30-day wait included, says "try again"; the groundwork for staff settings refuses a secret community; group names and member counts for a list of any length; a post says whether the reader may take part; an NFT owner list under another name is read | core#249, #251, #252, #257, #277; trust#1267, #1127, #1126, #1202, #1297, #1300; FE#681, #744, #794, #858, #865; umbrella#722, #633, #737 |
| Introductions and guides | Introductions on validator, NFT collection and Hall pages; the guide "What is staking?"; four guides on crypto wallets; "Read more" on introductions; a known problem always stands in the visible text | FE#766, #771, #773, #792, #793, #798, #799, #801, #805, #811, #814, #816, #829, #874, #878, #893, #894, #896, #898, #899, #900, #886, #904, #906, #909, #910 to #912, #914, #916, #918, #924 |
| Account | A member reads their own email address in Settings; the last sign-up step names what is taken; clearer sign-in messages; a goodbye after deleting an account; a disconnected X or GitHub account can go to another member; "admin" and "support" are kept for staff; a change is only sent while the shown member is still signed in; a password is counted and compared as WordPress stores it; the Polkadot account a member picks is the one that signs; own privacy pages say when settings can't be read or saved | trust#1251, #1257, #1268, #1292, #1245, #1092; FE#820, #821, #823, #826, #838, #860, #863, #864, #870, #879, #883, #887, #897, #902; umbrella#710, #714, #724, #731, #610 |
| Scores, vouches and reviews | A vouch grows with its giver's account and stops while they are suspended; Vouch, Back and Review say why before the press; the repair buttons use the normal recalculation, and page repair covers every owned page; deleting a disputed review says first that the dispute ends; the same bonus written twice counts as written | trust#1203, #1236, #1252, #1265, #1294; FE#905 |
| Comments | A site administrator can delete a comment they can read; a comment hidden by moderation leaves the thread and its counts | trust#1137, #1141 |
| Regular jobs | A failed or skipped run of thirteen jobs is no longer recorded as a success, and System Health shows a failed one until its next good run; the NFT indexer skips ahead only on an answer the database gave; a group of requests says for each address how it ended | core#265, #276; trust#1160, #1161, #1167, #1168, #1255 |
| Validator's chain | The plugins share one way to read the chain name of a validator page | core#262; umbrella#651 |
| Suspended members | Every form says why; own privacy settings stay open; a suspended member can read their own wallets, connections and security activity | trust#1185, #1226; FE#768, #797; umbrella#664 |
| Feedback | A place to tell the team what works and what doesn't | trust#1242, #1243; FE#831; umbrella#704, #705 |
| Staff screens | Simpler Users screen; report filters as menus; several NFT collections added from one list; each refused admin password has its reason; NFT Discovery shows how many pieces a collection has and has its own words for two answers of a chain; the chain refresh says when its details really come; one rule for addresses in the audit log; a deleted account's content can't be handed to another account | trust#1176, #1178, #1166, #1181, #1190, #1206, #1234, #1298, #1301; FE#734, #741, #817, #839 |
| Search | The member search finds every name; fewer requests while someone types; the statistics keep only short, ordinary words; a failed read is recorded without the search text; a community's link uses its address as WordPress stores it; a whole address that somebody searches for stays out of the page's own address | search#63, #65, #69, #72, #73, #71; FE#739, #785, #903; umbrella#697; trust#1291 |
| Look and access | Readable words on the accent colour and in small text; the keyboard keeps its place; what has focus is never hidden; in the light design a page is light from the first moment | FE#757, #758, #780, #841, #842, #866, #890, #892, #901 |
| Speed | One read behind a page and its title; requests for one address at the same moment share one read; a guest's right column comes with the page; fewer requests in the first seconds of a page | FE#733, #745, #813, #818, #824, #869, #885, #889, #760; trust#1143 |
| Badges | The badge answer also carries a celebration that hasn't been shown yet | trust#1171; umbrella#659 |
| Tests and tooling | PHP 8.5 and a faster test database in bcc-trust's CI; the plugins' tests on every bcc-core PR; the live code of bcc-core runs without notices on newer PHP versions; the unit tests of bcc-trust run in four parts | core#285, #258, #274; trust#1184, #1191, #1225, #1279, #1283, #1289, #1293, #1296, #1144, #1175, #1263; umbrella#671, #674, #700, #716, #725, #728, #732, #733; FE#908, #913, #917 |

**Earlier:** the tables for 15 to 24 December are in [the page as it stood on 24 December](https://github.com/simontx1983/Blue-collar-crypto/blob/2802ffcbe5cc4c472e771f11494fa5eaaf66315f/docs/ai/CURRENT_STATE.md). For everything else, see the merged PRs in each repo (`gh pr list --state merged`) and the contract changelog.

## Known doc drift

Fix these opportunistically in small, separate PRs. Checked again on 2026-12-31 where a search could answer it.

**API contract** (`docs/api-contract-v1.md`):
- The safety-net `_meta` contents still differ; see [ARCHITECTURE.md](ARCHITECTURE.md) §5.
- §1.3 names `X-Request-Id` as canonical and `X-BCC-Request-Id` as an inbound compatibility alias. bcc-core now prefers `X-Request-Id` when a request carries both (core#207), but §1.3 does not yet say what happens when both headers arrive.
- §4.20 (attestations) still says that its routes "ship as Phase 1 lands", but the code exists.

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
- `operator-runbook.md` says "Restore Redis"; staging and production use LiteSpeed Cache's object cache (Memcached).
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
- `bcc-search:app/Support/CacheGeneration.php`: a comment says production runs the Redis drop-in.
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
