# Active TODO

Open engineering items that are too small for a roadmap row. The current view of
what is being worked on is [ai/ROADMAP.md](ai/ROADMAP.md) and
[ai/CURRENT_STATE.md](ai/CURRENT_STATE.md).

## Backend

- [ ] **Dead code:** `VoteService::{getPageVoteStats, getUserVotes, getUserVoteSummary, getSuspiciousVotesForPage}`; `AttestationService::{getViewerCanDisputeProfile, viewerIsTrustedPlus}`; the `bcc_onchain_refresh_page` handler; the render helpers in `includes/block-helpers.php`. Search every repo for callers before deleting.
- [ ] **Orphan tables in development databases:** fresh installs drop them through `drop-legacy-orphans.php`; drop them from older development databases too.
- [ ] **`app/Infrastructure/`** holds one class. Decide: move it, or keep the folder.
- [ ] **NFT indexer backfill:** the EVM walker only moves forward from where it first starts, so holdings from before that are not indexed. A one-time backfill when NFT depth matters.

## Performance

- [ ] **Load test of the current hosting plan,** by the method in [capacity-model.md](capacity-model.md).

## Parked / elsewhere

- **Demand-gated** (public API, native mobile, i18n, "Backer", more NFT chains) and **engagement polish**: [v2-roadmap.md](v2-roadmap.md).
- **Trust attestation Phase 1.5+:** [trust-attestation-phase-1-plan.md](archive/trust-attestation-phase-1-plan.md).
- **Accepted debt** (REST namespace shim, `bcc_project_*` table prefix, shared error copy): [stabilization-plan-2026-05-13.md](archive/stabilization-plan-2026-05-13.md) (frozen).

## Rules for this file

- One line per item; link the source if detail is needed.
- Delete an item when it ships. The pull request is the record.
- No measurements, server details or names.
