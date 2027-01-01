# Roadmap

**Snapshot: 2027-01-01** (status and finished items brought up to date; the rest not re-planned since 2026-11-25). Work in flight is in [CURRENT_STATE.md](CURRENT_STATE.md).

**Feature pause (owner, 2026-12-17):** until 14 February 2027 only fixes, safety work and one alert feature, "Tell me when my validator changes". Two exceptions (owner): the Articles page ([DECISIONS.md](DECISIONS.md) P26) and the staff tools in the app (A20, P29, P30).

This page replaces [`docs/v2-roadmap.md`](../v2-roadmap.md) (status "as of 2026-07-19") as the current view. That page is stale, but it keeps its historical detail and is linked below. Small open engineering items are in [`docs/TODO.md`](../TODO.md).

The next plugin release and its gates are tracked privately by the maintainers. Security and hardening work is tracked privately too, so it does not appear on this page.

**Labels used on this page:**
- **[IN PROGRESS: PR]**: open work.
- **[PLANNED]**: decided, not started.
- **[IDEA]**: not decided; needs the project owner.

Nothing here is a commitment until the project owner prioritises it.

## Near term

Removed as finished: Topic Halls cards and archive, the Halls admin screen, card cover photos, the verification badge, the shared detail layout, profile redesign PR4, the "findings unavailable" state and the subsystem-count guard direction.

| Item | Status | Notes |
|---|---|---|
| Phone bottom bar; member card backs | [PLANNED] | On hold until the owner's Figma drawing. The Explore and Communities layout is done (FE#658) |
| Site speed and server calls | [IN PROGRESS] | The website's latest step is live (FE#760). Coordinator: [CURRENT_STATE.md](CURRENT_STATE.md#who-coordinates) |
| Articles: filter by category and chain | [PLANNED] | The page itself is live ([DECISIONS.md](DECISIONS.md) P25 to P28) |
| Sitemap: announcements and `updated_at` | [IN PROGRESS: trust#981, umbrella#512, FE#569] | All three have conflicts; one job for one agent |
| Disputes: members vote, staff confirm | [IN PROGRESS: trust#1162 with its stack, FE#718, #742, #743, #759] | One landing, after the changes to reviews and scores ([CURRENT_STATE.md](CURRENT_STATE.md#the-order-of-the-plugin-line)) |
| More project facts (website, chain, category, start date, an owner form) | [PLANNED] | Backend work first |
| Validator teams: management screens and delegated tools | [PLANNED] | Team routes (trust#990, #991) and the read-only and member screens (FE#581, #588) are merged. The earlier drafts (FE#395, #576; trust#992, #993, #995) were closed on 2026-12-29: a new build starts from today's `main` |
| Validator self-send (memo) claim, end to end | [PLANNED] | Building blocks merged (core#183, #184; trust#874). Rulings in [DECISIONS.md](DECISIONS.md) W3–W5. The design doc lags the rulings, so confirm with the owner first |
| Explained 72-hour locks for new owners | [PLANNED] | Tied to the self-send claim |
| Reposts frontend | [IN PROGRESS: FE#326, draft] | The server parts are on `main` (trust#747, #1006, #1015); waits for the owner's go. The feed has changed since, so the screens are a new build |
| My Groups home tab | [IN PROGRESS: FE#330, draft] | The server part is on `main` (`GET /feed?scope=groups`); waits for the owner's go. The feed has changed since, so the screen is a new build |
| Mobile wallet connect, later stages | [IDEA] | "Open in wallet app" is merged (FE#401) |
| Solana validator vote-account use | [IN PROGRESS: trust#1281, umbrella#729] | Approved; lands alone, with a release of its own |
| Dependency updates | [IN PROGRESS] | Those that change CI need the owner's yes |

## Product ideas (spec first, owner decides)

- **Ambassador programme** [IDEA]: mentors evolve into ambassadors. Members apply with their socials, staff approve, and ambassadors get a badge, a featured slot, early access and a capped trust credit. **Never money or tokens.**
- **Manual validator ↔ member linking with team roles** [IN PROGRESS, partly]. Staff link, revoke and cancel for a single owner, and validator teams, have shipped. Delegated tools are still open (see above).
- **All daily moderation in `/admin/*`** [IN PROGRESS, partly]. The Admin navigation group, validator admin and the Halls admin API have shipped. The server side of the staff tools for communities is merged (core#240, trust#1069); the first screen, appointing an owner for a community that has none, is merged (FE#681).
- **Sponsorship records in wp-admin** [PLANNED, post-launch].
- **The "Signals" tab returning** [IDEA].

## Deferred to v2

Open rows from `docs/v2-roadmap.md`. They are gated on demand or staffing.

- **Engagement:**
  - sound on "heavy" celebrations;
  - a streak-freeze mechanic (check it against the cadence-pressure policy first);
  - a network percentile on other members' profiles;
  - per-category highlight muting.
- **Curation:** an admin-curated featured row.
- **Chains:** Injective NFT support; Polkadot, NEAR and THORChain NFT support.
- **Platform:** a public API, a native mobile app, i18n, and the "Backer" concept.

## Debt and hygiene

Open themes ([`TODO.md`](../TODO.md) has the small items):
- leftover dead code and orphan development tables, plus a decision on collapsing the `Infrastructure` directory;
- a one-shot backfill for the NFT indexer;
- log noise: a spurious "missing table" line, and a migration warning that claims work it did not do;
- the doc drift listed in [CURRENT_STATE.md](CURRENT_STATE.md);
- a public vulnerability-reporting policy [IDEA] (see [SECURITY.md](SECURITY.md)).
