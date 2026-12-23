# Decisions: what was decided, when, and why

This page is a decision log assembled on 2026-11-25. It draws on:
- repo docs and PRs;
- code docblocks;
- the project owner's rulings, which until now lived only in private agent memory and planning files.

**How to use it.**
- Before you change behaviour in one of these areas, read the row. If you think a decision should change, raise it with the project owner. **Do not reverse a decision on your own**, even if it looks like an improvement.
- "Owner ruling" means a decision the project owner made. The date is when it was recorded.
- To record a new decision, see "Adding a decision" at the bottom.

## Architecture

| # | Decision | Date | Why | Source |
|---|---|---|---|---|
| A1 | Headless: Next.js is the only renderer. No user-facing UI in PHP. Old FSE/Gutenberg block code is dead and gets deleted | 2026-05-15 | One renderer. The owner also noted that dead block code produced false matches in duplicate scans | owner ruling; backend rule §8 ([CONVENTIONS.md](CONVENTIONS.md)) |
| A2 | Split domains: the apex domain is the Vercel app; WordPress lives on the `cms.` subdomain; www redirects to the apex | 2026-08-19 | Headless split; the public site is not WordPress | [`domain-cutover-runbook.md`](../domain-cutover-runbook.md), [`hosting.md`](../hosting.md) |
| A3 | The three predecessor plugins merged into **one** `bcc-trust`, with bounded contexts | 2026-04 | They were already coupled through service calls, shared transactions and cron ordering; merging removed contract drift | `bcc-trust:MIGRATED-FROM.md` |
| A4 | Core never depends on trust. Cross-plugin access goes through allowlisted contracts, with fail-closed null objects | 2026-05 | No load-order fatals, and no hijacking of services | `bcc-core:src/ServiceLocator.php` |
| A5 | Contract first: `docs/api-contract-v1.md` is the API. A contract break is P0. Docs change in the same change set | 2026-05-13 | The frontend and other clients depend on it | [`api-contract-v1.md`](../api-contract-v1.md), contract-parity guard |
| A6 | Clients branch on error **codes**, never on message text | 2026-05-13 | Messages are copy and may change | contract §1 |
| A7 | **Admin has two surfaces:** wp-admin is the infrastructure cockpit, Next.js `/admin/*` is the daily operations centre. Never a third | 2026-05-27 (locked) | Configuration and repair vs daily workflow | [ARCHITECTURE.md](ARCHITECTURE.md) §3.9 |
| A8 | One capability gate (`manage_options`); no role-based gates in v1. Step-up re-authentication for sensitive staff actions is not a role gate | 2026-05-27 (reason updated 2026-12-02) | A very small operator team; design for current reality | owner ruling |
| A9 | PeepSo is tolerated and replaceable: it sits behind repositories, adapters and the core writers, and services never call PeepSo classes | 2026-07-31 | Keeps the cost of replacing it low | owner ruling; GOLDEN_PATHS law §II.6 |
| A10 | The PeepSo version is pinned, and core updates are blocked until add-ons match | 2026-11-11 | A core/add-on mismatch silently unregistered add-ons in production | owner ruling; `PeepSoVersionLock` |
| A11 | Fail closed on reads everywhere a decision depends on the answer | 2026-08 → 11 (doctrine) | `null` read as `[]` caused silent leaks and silent no-op workers | [DATABASE.md](DATABASE.md) |
| A12 | Throttle fails closed without a backend; the wp_options fallback was removed | 2026 | Missing infrastructure must not disable abuse protection; the fallback amplified writes | `bcc-core:src/Security/Throttle.php` |
| A13 | No edge caching of BCC REST or of any credentialed request | 2026-08-06 / 08-20 | Edge entries were not varied on Origin, so browsers got the wrong CORS responses for days | `bcc-trust:app/Infrastructure/EdgeCache.php` |
| A14 | The schema version is a normalised content hash, not a hand-bumped constant | 2026 (F-151a, private tracker) | A forgotten bump silently never installs; a hash can only cause an extra, idempotent pass | `bcc-trust:includes/database/compute-schema-version.php` |
| A15 | Health comes from one place: every degradation subsystem registers in the bcc-core map and is documented in pattern-registry | 2026-05-13 | One source of truth for alerting | `subsystem-count-guard.php` |
| A16 | Hosting: shared hosting first. The first scaling step is a persistent object cache (configuration, not code) | 2026-06-18 | Upgrade on a concrete load trigger | owner ruling; [`capacity-model.md`](../capacity-model.md) |
| A17 | Never sweep option prefixes; name exact keys | 2026-11-11 | A sweep's "orphaned prefix" premise was false after the plugin merge | `bcc-core:bcc-core.php` comment |
| A18 | Edge, schema and cron guards register at boot, not inside REST route registration | 2026 | Hooks added during REST registration never fire under cron or non-REST requests | `bcc-trust:bcc-trust.php` comments |
| A19 | After a monitoring surface ships, calibrate its existing signals before adding new ones; the calibration window has no fixed length | 2026-12-10 | Establish how existing signals behave before expanding monitoring | owner ruling |
| A20 | PeepSo's own pages on the cms address close to administrators too. wp-admin stays (A7). The staff tasks that only worked there get built in our app (P29, P30, S17, S18). An exception to the feature pause of 2026-12-17 | 2026-12-23 | Owner's rationale not recorded. It completes A1: the app is the only front end | owner ruling; bcc-trust#1073. [PLANNED] |

## Product

| # | Decision | Date | Why | Source |
|---|---|---|---|---|
| P1 | **Never about price**: no floor, volume, sales, listing or balance data is stored. The only exception is a marketplace research link (exact canonical URL, domain allowlist, no account data in the URL) | 2026-09-02 | Community, not market | owner ruling |
| P2 | The Trust Score is the one canonical number. Public views use prose, not numbers | 2026-07-08 | Avoids a scoreboard and confusion about which number matters | owner ruling |
| P3 | Trust is one global score, with Hall-scoped *context*, not a score per Hall | 2026-07-31 | Owner ruling (rationale not recorded beyond "simplicity") | owner ruling |
| P4 | No streaks and no cadence nudges | 2026-07-28 | Anti-viral constitution | [`cadence-pressure-policy.md`](../cadence-pressure-policy.md) |
| P5 | Execution mode: no structural redesign or new surfaces unless the owner reopens scope. Ship the smallest version | 2026-05-27 | Ship rather than re-debate | owner ruling |
| P6 | Unused code is deleted outright (no shims, no tombstones) together with its docs; dead planning docs move to `docs/archive/` | 2026-05 / 06 | It was a fresh install with no users | owner ruling. [UNKNOWN] The owner may revisit this now that there are live users; ask before deleting anything with live data behind it |
| P7 | The deferred "Phase D" cleanup (renames, REST namespace consolidation, table-prefix migration) is forbidden until the owner opens it | 2026-05-09 | High risk | owner ruling |
| P8 | Information architecture "option A": Home · Explore · Members · Communities · Messages · Watching. Disputes, Standing and Settings live inside the profile | 2026-11-24 | Outcome of the 2026-11 site-structure audit | owner ruling; `bcc-frontend:src/lib/route-moves.ts` |
| P9 | One look everywhere: one list template, one detail layout (compact identity header "B"), one card component with per-kind stats | 2026-11-24 | Outcome of the same audit | owner ruling; FE#430 |
| P10 | Vocabulary: "Operator" means only the runner of a claimed page; people are "members"; backing is "Vouches"; the top tier is "Elite" | 2026-11-23/24 | IA audit | owner ruling |
| P11 | Wire names are frozen when display labels change (e.g. `stand_behind`) | 2026-07-28 | Renames would reset stored preferences and break clients | contract v1.56 |
| P12 | "Local" was renamed "Hall". Halls are created by an admin, never automatically | 2026-07-24, amended 2026-11 | Union-hall metaphor; a public group should exist only when someone decided it should | glossary; contract v1.260/261 |
| P13 | Admins can create **topic** Halls; there is one mixed Halls list (All / Chain / Topic); a topic Hall can be a member's primary Hall | 2026-11-24 | Reverses a 2026-07-31 deferral | owner ruling; trust#898/#904 |
| P14 | Onboarding shows only the BCC Hall, and entering it writes no membership; the explicit Join is on the Hall page. A skippable "Secure your account" step shows when the member has no recovery email (`has_recovery_email === false`). The chain chips stay: they re-rank the suggested validators and set the member's home chain | 2026-09-03; amended 2026-11-12 and 2026-12-02 | Consent; no auto-join. Keeping the working chain chips replaces the 2026-09 plan to remove the chain picker | owner ruling; `bcc-frontend:src/components/onboarding/SecureAccountStep.tsx` |
| P15 | Locked controls are explained (server `unlock_hint`), never silently hidden. Members are told when their standing limits their reach | 2026-11-24 | "No silent shadowbans" | owner ruling |
| P16 | The Terms of Service say BCC is a social platform, not financial, investment, tax or legal advice, and that a high trust rating is not an endorsement or a sign of a good investment. Members learn of a legal change through one official post on the Floor | 2026-12-02 | Consistent with P1; a trust rating must not read as advice | owner ruling |
| P17 | Keep the rounded corner tokens (10 / 16 / 24 px). The frontend doctrine was updated to match, replacing its tighter-corner guidance | 2026-12-02 | Outcome of the 2026-12-02 design audit, after comparing both | owner ruling |
| P18 | The weekly digest reaches each member at most once a week; an admin "run now" counts as that week's digest | 2026-12-02 | No duplicate emails | owner ruling. [PLANNED] Not built yet (bcc-trust #946) |
| P19 | The landing page's activity ledger shows only real, privacy-safe recent activity and hides itself when there is too little. It never shows verification, claim or join timing (S2), and a member who chose "hide me from member search" never appears in it by name; an unreadable setting counts as hidden | 2026-12-02 | No made-up activity; it honours S2 and S5 | owner ruling; contract §4.36. [PLANNED] In part: the endpoint is in; the landing page still shows sample events |
| P20 | A blog post whose publish fails part-way goes back to draft, never to the trash | 2026-12-02 | The author's text is kept | owner ruling |
| P21 | Reopen presentation scope for the existing WordPress admin dashboard: improve the full admin UI/UX while retaining the two admin surfaces in A7 | 2026-12-10 | Make the existing tools clearer, consistent and easier to use | owner request; core#209 and trust#987. [VERIFIED] Implemented on main using the existing Paper brand for WordPress chrome, safe native screens and existing BCC workflows; no new administration surface or business rules |
| P22 | Clearly labeled sponsored placements may add exposure; payment cannot change Trust Scores, tiers, badges, verification, or organic ranking. Behavioral targeting and tracking are not designed yet; before either launches, define the data use and update the Privacy and Cookie Policies to explain it and any available controls | 2026-12-12 | Paid visibility is separate from earned reputation; data practices need a separate design and disclosure review before launch | owner ruling; simontx1983/bcc-frontend#575 |
| P23 | Every page looks the same: one header, menu and page frame for signed-in and signed-out visitors. Only the front page and the sign-in pages differ | 2026-12-16 | Visitors should never think they left the site | owner ruling. [PLANNED] for the remaining public pages |
| P24 | An Education entry in the menu leads to one page that helps people find every guide | 2026-12-16 | New guide pages need a place where people can find them | owner ruling; simontx1983/bcc-frontend#631 |
| P25 | Members' blogs are called Articles wherever members read it, and a member's list is at `/u/:handle/articles` (old addresses forward for good). The category "Guide" is shown as "How-to". Internal names stay (P11): `kind=blog`, `blog_excerpt`, `show_blogs_on_profile`, the stored category `guide` | 2026-12-22 | Owner's rationale not recorded. Team's reason: one word everywhere, and staff guides already live under Education | owner ruling; simontx1983/bcc-frontend#677. [PLANNED] |
| P26 | One public Articles page lists every member's articles, newest first, the same for everyone; no trending. It is an exception to the feature pause of 2026-12-17. Menu: after Communities, before Education; on phones inside Menu. This adds to P8. The owner approved the look and wording of the Articles page and of the article's own page | 2026-12-22 | Owner's reason for the exception: most of it is already built on the backend, and this makes it discoverable. Team's reason for the page: articles could only be found by opening one author's profile | owner ruling; bcc-trust#1071 (merged), simontx1983/bcc-frontend#677 and #679. [PLANNED] for the pages |
| P27 | A member can publish 5 new articles a day. Only first publications count, not drafts, edits or publishing again. The site explains the limit | 2026-12-22 | Approved as part of the Articles plan; owner's rationale not recorded. Team's reason: keeps one member from filling the list | owner ruling. [PLANNED] |
| P28 | The article editor gets an upload button for pictures. Pictures uploaded to BCC show in the article; a picture on another website is shown as a link, in announcements too | 2026-12-22 | Owner's rationale not recorded. Team's reason: other websites don't learn who reads a page | owner ruling for the upload button; outside pictures show as links: the coordinator's reading of that answer, told to the owner on 2026-12-22. [PLANNED] |
| P29 | The new staff tools (edit a community, change a member's role, remove, ban, lift a ban, take something off a member's profile, pin a post) are for site administrators only. Community owners and moderators get nothing new and keep what they can do today. An exception to the feature pause of 2026-12-17 | 2026-12-23 | Owner's rationale not recorded | owner ruling; bcc-core#240 (the write doors for communities and members). [PLANNED] |
| P30 | Staff can pin one post per community. It is built last of the staff tools. An exception to the feature pause of 2026-12-17 | 2026-12-23 | Owner's rationale not recorded. It is a new feature: a pin on PeepSo's own pages never showed in the app | owner ruling. [PLANNED] |

## Trust and reputation

| # | Decision | Date | Why | Source |
|---|---|---|---|---|
| T1 | Members are trust subjects through a member self-page ("Architecture A"); the legacy reputation table is retired | 2026-06-23/24 | Members without pages were stuck at Neutral | owner ruling |
| T2 | Attestations (vouch, stand_behind) move the score; content reactions are cosmetic and feed only a capped contribution bonus | 2026-07-08 | Keeps social signals out of trust | owner ruling |
| T3 | Trust is not per-post; per-post vouching was retired on purpose. Post analytics keep reach, engagement and trust as three separate systems, never blended | 2026-11-12 | Owner ruling. [UNKNOWN] No fuller rationale is recorded | owner ruling |
| T4 | Only Trusted and Elite members can downvote; contribution alone cannot reach Trusted | 2026-06-24 | Anti-brigading | owner ruling |
| T5 | Ring, sybil and shared-device signals are log-only, with dampeners at 1.00 | 2026-11-11 | There is no data to calibrate on yet (cold start) | owner ruling; `docs/proposal-*.md` |
| T6 | Rank is earned (Apprentice / Journeyman / Veteran), can fall, and has no celebration on demotion | v1.59 | Replaces the level-derived rank (rank redesign) | contract §4.8 |
| T7 | Disputes are decided by an open community vote on the poll engine (dual quorum, 60% weighted majority, a day-7 minimum, inconclusive at day 90), not a five-member panel | 2026-08-04 (v1.60) | Owner decision "D-7" in the rank redesign. [UNKNOWN] The changelog records the rules, not the reason | contract changelog v1.60 |
| T8 | A hidden review stops counting while hidden; review replies never count toward contribution | 2026-11-11/12 | Owner ruling (rationale not recorded) | owner ruling |
| T9 | Do not tune trust and rank constants until real distributions exist | 2026-07-31 | Cold start | owner ruling |

## Privacy and safety

| # | Decision | Date | Why | Source |
|---|---|---|---|---|
| S1 | The wallet privacy policy is **binding**: no other user sees an address (in any form), a balance, holdings or history | 2026-07-23 | Prevents correlating wallets with people | [`wallet-privacy-policy.md`](../wallet-privacy-policy.md) |
| S2 | No public dates for wallet verification, claims, group or team joins, or X/GitHub account verification; join date shows as month only; the public label comes from `kind`, never `method` | 2026-11-24; X/GitHub added 2026-12-02 | Timing is profiling data | owner ruling |
| S3 | Profile privacy uses PeepSo's levels (Public / Members / Only me). Admins are exempt (except level-30 albums); stray values round to the stricter level; there is no friends feature | 2026-11-10/11 | Reuse the existing gate | owner ruling |
| S4 | A suspended profile answers with the generic `profile_private` 403. Suspended members may sign in read-only and may change only their password | 2026-11-11/12 | No disclosure of suspension | owner ruling |
| S5 | Member search matches display names and handles only, never login names; a handle may not equal the login; there is one server-side `hide_from_search` | 2026-11-11/12 | Login names never leak | owner ruling |
| S6 | Blocking removes follows both ways, and unblocking doesn't restore them; invites and requests between a blocked pair are silently refused | 2026-11-11/12 | Owner ruling (rationale not recorded beyond "safety") | owner ruling |
| S7 | Moderation flags are the member's and admins' to see, and are not part of the public profile | 2026-11-24 | Owner ruling (rationale not recorded publicly) | owner ruling |
| S8 | Analytics: one wrapper module, consent before the SDK starts, no autocapture or recording, query strings stripped, country-level geo only; PostHog is not a source of truth | 2026-11-11 | Privacy | `bcc-frontend:src/lib/analytics/` |
| S9 | Login hardening: a captcha step-up (Turnstile) after repeated failures, breached passwords refused, an 8-character minimum | 2026-11-11 → 17 | Owner ruling | owner ruling |
| S10 | DMs are open to all signed-in members (blocks still apply); people you can't message stay in the picker, greyed out, with no reason given | 2026-11-11/12 | The friends feature was removed | owner ruling |
| S11 | Raw secrets are never viewable or editable in admin; admin shows status, rotation date and a masked value | 2026-05-27 | Limits the damage from a compromised admin session | `bcc-core` `ApiKeysPage` |
| S12 | SEO: member profiles are indexable; the sitemap covers everything public and excludes hidden, private, suspended and placeholder or email-shaped handles; eligibility is a fail-closed backend flag; the WordPress SEO plugin was removed | 2026-11-20 | Discoverability without leaks | trust#838, FE#402, FE#434 |
| S13 | A member who switched Blogs off on their profile has no articles on the Articles page, in the sitemap or in search engines. A direct link shows the title and short excerpt only; there the switch doesn't apply to the author and site admins. The words beside the switch say so | 2026-12-22 | Owner's rationale not recorded. The switch used to cover the profile only | owner ruling; bcc-trust#1071 (the list, merged), bcc-trust#1066 (the article's own page). [PLANNED] for the rest |
| S14 | Members who asked to stay out of search engines are listed on the Articles page, for signed-out visitors too. Their profile and article pages stay out of search engines and the sitemap | 2026-12-22 | Owner's rationale not recorded. Team's reason: that choice is about search engines, not about BCC | owner ruling; bcc-trust#1071 |
| S15 | While a member is suspended, their posts leave the feeds. Their comments under other people's posts stay, and so do their reviews and announcements on a validator page. Comments and reactions under the suspended member's own post follow the post; a reaction made before can still be taken back | 2026-12-22 | Owner's rationale not recorded | owner ruling, except the last sentence, which is the coordinator's decision; bcc-trust#1062, bcc-trust#1072 (the last sentence) |
| S16 | Administrators see a secret community in the list of communities without an owner, by name and marked secret, only while it has no owner, and can appoint a member. Its posts and member list stay closed to them, and the site hides it from them again as soon as it has an owner | 2026-12-22 | Otherwise nobody could give such a community an owner again | owner ruling; contract §4.34.1. [PLANNED] bcc-trust#1069 |
| S17 | Staff can change a community's privacy only to a stricter level: open, then closed, then secret, never back | 2026-12-23 | Owner's rationale not recorded. Team's reason: members wrote their posts for members only. In an open community anyone signed in can join and read them, and the member list is public | owner ruling; bcc-core#240 (the write door refuses it). [PLANNED] |
| S18 | On another member's profile, the new staff tool only removes: a picture, a cover or an About answer, for example. It never writes for the member. Staff give a reason, and the member is told | 2026-12-23 | Owner's rationale not recorded. Team's reason: nobody should find words on their profile that they didn't write | owner ruling. [PLANNED] |
| S19 | While a community is not published, its posts, articles and photos are hidden. Their author still sees their own articles on their own Blog tab and their own photos in their own albums; every other post is hidden from everybody, its author included. That holds for every community: open, closed or secret, and also for posts its members shared with everyone. Publishing it again brings them back. Nobody can join the community meanwhile | 2026-12-22; posts shared with everyone 2026-12-23 | Owner's rationale not recorded | owner rulings (two), except the last sentence, which is the coordinator's decision; contract §4.7. bcc-core#239; [PLANNED] bcc-core#242, bcc-trust#1076, bcc-trust#1077 |

## Wallets, validators and NFTs

| # | Decision | Date | Why | Source |
|---|---|---|---|---|
| W1 | One implementation per crypto primitive (secp256k1, bech32, Cosmos address derivation) in bcc-core | 2026-11 | One parser means one definition of what an address is | pattern-registry "Wallets" |
| W2 | Claims re-verify weekly, and a badge goes when ownership goes; an UNKNOWN answer never revokes; a renounced creator (zero address) keeps the badge | 2026-11-11/12 | Accuracy without false revocations | `ClaimReverifySweepService` |
| W3 | The self-send memo claim: the memo carries a code, never a handle; the claim is live at once; the on-chain security contact is emailed, with an undo link, for every new owner whatever the proof method; 72-hour explained locks, which stay on until staff review the claim when a validator has no usable security contact (staff can revert such a claim until then); at most 4 owners (the first owner plus up to 3 co-owners), all shown publicly as soon as they are added; a co-owner who becomes the primary owner sees only message threads started after they joined as an owner | 2026-11-24; amended 2026-12-02 | Lets validators claim without a browser wallet, while protecting them | owner ruling. [PLANNED] Not built yet |
| W4 | Solana validator claims: route A (owner-key signature, "Wallet Verified") supersedes route B (identity-key CLI signature, "Node Key Verified"). An owner-key proof replaces a node-key owner, who is notified; this holds under the co-owner rule too, while proofs with the same kind of key follow W3. Staff approval is the fallback | 2026-11-23; re-confirmed 2026-12-02 | Some validators can't sign in a browser. [UNKNOWN] The 2026-12-02 re-confirmation recorded no further reason | owner ruling |
| W5 | A **member's** self-send proves access only; trust weight, bonuses, downvotes and owner claims need a signature | 2026-11-24 | A self-send is weaker proof | owner ruling |
| W6 | Delegator groups are opt-in by the operator, who sets the minimum delegation; no vouch, back or report on unclaimed pages | 2026-11-05/11 | Consent; nothing to attest to yet | owner ruling |
| W7 | Automatic chain-wide NFT discovery is stopped; collections are curated. Stargaze and Kujira are retired, Polkadot NFTs deferred | 2026-07 → 11; scope clarified 2026-12-11 | Dead chains; no usable indexer; avoid unreviewed public content | [`cosmwasm-discovery.md`](../cosmwasm-discovery.md); W11 retains the existing wallet and indexer feeds |
| W8 | The V1 (wallet ownership) and V2 (confirmation-gated indexer) NFT paths stay separate | 2026-05-13 | Different trust requirements | pattern-registry |
| W9 | Cosmos NFT data is read at request time with a cache, not continuously indexed | 2026 | There is no public event stream; "don't force symmetry" | glossary §7 |
| W10 | The wp-admin NFT community setup starts with chain and contract address at the top of the page. An admin can check the collection name and image, then confirm creation of its holder community in the same flow | 2026-12-10 | The owner requested fewer steps for adding a curated community; admin confirmation still approves creation | owner ruling; trust#986; [FEATURES.md](FEATURES.md#nft-discovery-and-holder-groups). [VERIFIED] Implemented on main |
| W11 | Existing wallet and indexer feeds supply NFT candidates for admin review. Approve verifies the collection and creates its holder community in the same action. Hide retains the collection in the existing Hidden tab for later approval; repeated ingestion reuses its canonical identity. A hidden pending request cannot create a community. Feeds never auto-approve, and retired chain-wide scanners stay retired | 2026-12-11 | The owner requested one approval step and reversible hiding, then selected the existing discovery feeds | owner ruling: "Use existing discovery feeds"; trust#988; [FEATURES.md](FEATURES.md#nft-discovery-and-holder-groups). [VERIFIED] Implemented on main |
| W12 | Complete validator team/invite/permission management and working delegated publishing, editing and messaging. Reuse the existing administrator/representative policy; ownership and its code-only powers remain owner-only. Team roles remain distinct from W3 co-owners. Backend contracts, private identity/attribution and owner safeguards must be ready before the screens are released | 2026-12-12 | The owner selected completion of the missing backend and screens, then explicitly included working delegated tools | owner ruling; FE#395, core#210, trust#990 and their follow-ups. [PLANNED] |
| W13 | New validator conversations use a separate validator inbox for the owner and authorized team members. Existing personal direct messages stay private and are not migrated into that inbox | 2026-12-12 | The owner selected a separate validator inbox when completing delegated messaging | owner ruling; validator-team completion. [PLANNED] |
| W14 | Authorized team members may edit the default delegator notice setting for validator announcements. Default is off; each announcement has an explicit choice, recipient preferences are respected, and security emails remain enabled | 2026-12-12 | The owner selected page-level announcement settings when completing delegated tools | owner ruling; validator-team completion. [PLANNED] |
| W17 | Everything public about a validator's failures is shown, in the same way for every validator. Accuracy is the only limit: an unknown or unreadable figure is shown as unknown, never as a failure and never as a clean record | 2026-12-16 | The site informs members; it doesn't protect validators | owner ruling |
| W18 | Wherever members can read it, "Locked out" replaces "Jailed". Wire names stay the same (P11). An inactive or locked-out validator shows no rank | 2026-12-16 | Plain words; a rank means nothing for a validator outside the active set | owner ruling; rank: contract v1.296 |

## Process

| # | Decision | Date | Why | Source |
|---|---|---|---|---|
| R1 | Releases are batched, with no version bump per feature; the `Version:` header and the `BCC_*_VERSION` constant change together | 2026-05-27 | Each bump prompted every consumer site | [`deploy-runbook.md`](../deploy-runbook.md) |
| R2 | Deploys are driven by commits: staging auto-deploys on green main; production deploys only by manual dispatch asserting `expected_sha`; Git Updater is retired | 2026-07-15 | Unbumped merges were invisible to Git Updater | [`deploy-runbook.md`](../deploy-runbook.md) |
| R3 | Every production step needs the project owner's explicit approval, and only the designated ops role executes it | 2026-11-18 | Owner ruling | owner ruling; procedure in [HANDOFF.md](HANDOFF.md) |
| R4 | A merge needs a reviewer's approval **and** the coordinator's agreement (who merges: see R19); frontend PRs need two approvals (the count: see R18) and must be safe against the backend **currently in production** | 2026-11-19 | Green CI alone isn't enough; a frontend merge goes live immediately | [CONVENTIONS.md](CONVENTIONS.md) |
| R5 | All five repos are public. Security-fix text describes the fix, not the attack, until the fix is in production | 2026-11-19/20 | A public PR is a disclosure channel | [SECURITY.md](SECURITY.md) |
| R6 | (Revised by R12 for `AGENTS.md`.) Plugin-level `CLAUDE.md` files are local-only (gitignored) in bcc-trust; `bcc-frontend/CLAUDE.md` and the umbrella root `CLAUDE.md` are tracked | 2026-07-08 (agreement), landed 2026-07-15 | The engineers kept divergent local agent instructions (owner-confirmed) | `bcc-trust:.gitignore`. Older notes said bcc-frontend's was local-only too; it is tracked, and edits to it need the project owner's OK |
| R7 | Local test scope: run the tests touching the change plus static checks; full suites run in CI; one heavy run at a time | 2026-11-24 | A shared development PC was overloaded by parallel agents | [CONVENTIONS.md](CONVENTIONS.md) "Testing" |
| R8 | **AI-provider independence.** Claude Code and OpenAI Codex work under the same standards. Either can hold any role (coordinator, implementer, independent, architecture or security reviewer, QA). Neither has permanent authority over the other. One coordinator per workstream. Knowledge, decisions and progress live in GitHub | 2026-11-25 | Development must continue whichever AI provider is available. The knowledge belongs to BCC, not to a vendor | owner ruling; [HANDOFF.md](HANDOFF.md) |
| R9 | An implementing agent never acts as its own independent reviewer. Two AI reviews from the same GitHub account are not two independent GitHub approvals | 2026-11-25 | Real independence | owner ruling |
| R10 | High-risk `bcc-frontend` changes need the owner's explicit approval before merging, which is deployment for the frontend. High-risk means auth, authorisation, wallet verification, anything financial, sensitive member data, security, or other high-risk production behaviour. Normal frontend merges keep the two-review + coordinator flow (the count: see R18) | 2026-11-25 | A frontend merge deploys immediately | owner ruling; [DEPLOYMENT.md](DEPLOYMENT.md) |
| R11 | No agent may grant production authority to another; denied permissions are never bypassed by switching agents, sessions, tools or credentials | 2026-11-25 | Authority comes only from the owner | owner ruling |
| R12 | Tracked `AGENTS.md` files in all four nested repos (bcc-core, bcc-trust, bcc-search, bcc-frontend). This deliberately revises R6 for agent entry points; plugin `CLAUDE.md` files may stay local-only | 2026-11-25 | An agent rooted in a nested repo (or a standalone or cloud clone) must still find the shared rules | owner ruling |
| R13 | Prefer project or repository attribution over personal attribution in docs. When a GitHub username is needed, it is `simontx1983` | 2026-11-25 | The docs must not depend on one maintainer's identity | owner ruling |
| R14 | Dependency automation: Dependabot security alerts stay on in every repo. Automatic security-update PRs are off for the PHP plugins, whose `vendor/` is committed (a lock-file-only PR ships nothing). A Dependabot PR that only changes the version of a GitHub Action already in use may merge after one independent review; one that touches a deploy workflow, or any other workflow that reads production secrets, needs the project owner's approval. CodeQL default setup is enabled per repo; which repos is decided case by case | 2026-12-01 | Automation that ships nothing only adds review load; deploy workflows are high-risk (R3) | owner ruling; [CONVENTIONS.md](CONVENTIONS.md), [HANDOFF.md](HANDOFF.md) gate 5 |
| R15 | Every agent deletes the worktrees it opened as the last step of each job, and closes its own replaced PRs | 2026-12-16 | Hundreds of old worktrees had piled up, and nobody could say what they still held | owner ruling; [CONVENTIONS.md](CONVENTIONS.md) §8 |
| R16 | One pass per page: scan the whole page, list every fix, then one PR, one review round and one question to the owner | 2026-12-16 | Strings of one-line PRs cost a full review and test round each | owner ruling; [HANDOFF.md](HANDOFF.md) |
| R17 | Small frontend repairs with no new wording, look or behaviour go live after the required reviews (R18) and green tests without asking the owner, who is told afterwards. Anything members would see needs the owner's yes first. R10 is unchanged | 2026-12-16 | The owner's attention goes to what members see | owner ruling; [HANDOFF.md](HANDOFF.md) |
| R18 | Every change gets one review; only sign-in, wallets, money, private member data and security changes get a second one. This replaces "two reviews for every bcc-frontend PR". The owner's approval gates are unchanged | 2026-12-16 | Second reviews are kept for the areas where a mistake costs most | owner ruling; [HANDOFF.md](HANDOFF.md) |
| R19 | The coordinator's main job is that no two agents edit the same files. Finished work goes to the review agent, and the review agent passes approved work to ops, who merges it and runs releases. When no ops session is open, the coordinator asks the owner. The review counts (R18), the merge gate and the owner's approval gates are unchanged | 2026-12-22 | Several agents work in parallel; one clear line from build to release | owner ruling; [ENGINEERING_TEAM.md](ENGINEERING_TEAM.md) |

## Superseded: do not re-introduce

| Was | Now | Since |
|---|---|---|
| Five-member dispute panel (`BCC_DISPUTES_PANEL_SIZE`) | community poll vote | v1.60 |
| Rarity tiers (legendary…) | Risky / Caution / Neutral / Trusted / Elite | v1.57 |
| Level-derived rank (`RankService::LEVEL_TO_RANK`) | earned rank in `bcc_trust_rank_state` | v1.59 |
| Automatic Hall provisioning cron | admin-created chain and topic Halls | 2026-11 |
| "Locals" | Halls | 2026-07-24 |
| Automatic NFT discovery, scanner, enrichment tick | curated collections | 2026-08 → 11 |
| `bcc_trust_endorsements` table, `endorsement_bonus` | attestations (vouch) | 2026-07 |
| Signature in the page-claim request | a claim uses an already verified linked wallet | contract v1.258 |
| a second Bech32 implementation in bcc-trust | core's `BCC\Core\Crypto\Bech32` only | 2026-11 |
| Git Updater deploys | commit-driven deploy workflow | 2026-07-15 |
| Edge-cached REST | REST and credentialed requests excluded at the edge | 2026-08-06 |
| PeepSo friends | removed; DMs open to members | 2026-11-11 |
| WordPress SEO plugin, core WP sitemaps | app sitemap from `PublicProfileIndex` | 2026-11-20 |
| Per-post vouching | attestations on people and entities only | 2026-11-12 |
| Email/password NextAuth Credentials provider | browser posts to `/auth/login`, then `signIn("bcc-verified")` | F-132 (private tracker) |
| Raw-byte md5 schema stamp | normalised token hash | F-151a (private tracker) |
| The 2026-09 plan to remove the onboarding chain picker | working chain chips that re-rank suggested validators and set the home chain (P14) | 2026-12-02 |

## Adding a decision

When the project owner rules on something, the agent that received the ruling does this:
1. Adds a row here (number, decision, date, why, source PR or doc) in the same PR that implements it, or in a docs PR straight away.
2. If the ruling reverses an older row, moves that row to "Superseded" and says so in the PR description.
3. Updates the canonical doc too, if one exists: the contract, a policy doc or pattern-registry.

Decisions made in chat or in private memory and recorded nowhere else are invisible to other agents.
