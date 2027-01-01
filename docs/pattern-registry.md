# Pattern Registry

Canonical locations for shared logic. **Search this file before writing
new code** — see §11 of CLAUDE.md (Cross-Codebase Reuse Rule).

Append to this registry whenever a new piece of shared logic is
promoted to a Support/, ValueObject/, or library location. The entry
should point at exactly one source-of-truth class or method per concept.

## Reputation

- **Trust-score formula (canonical PHP entry point)** →
  `BCC\Trust\Core\Services\TrustScoreService::compute` (pure function; clamps
  to [0, 100]) and `::formulaSql` (the same expression as a SQL fragment).
  Per §A4 — single source of trust logic.
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/TrustScoreService.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/TrustScoreService.php))
- **Trust-score read facade** →
  `BCC\Trust\Core\Services\TrustScoreService::getForPage` /
  `::getForPages`. Prefers `bcc_page_read_model`; falls back to live
  computation via `ScoreRepository`. Use this from anywhere that needs
  a page's trust score — never re-compute the formula at the call site.
- **Tier mapping** (`reputation_tier` ↔ `card_tier` ↔ display label) →
  `BCC\Trust\Core\Support\ReputationTierMap`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/ReputationTierMap.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/ReputationTierMap.php))
- **Score calculation** (page-level expected total) →
  `BCC\Trust\Core\ValueObjects\PageScore::computeExpectedTotal` (delegates
  to `TrustScoreService::compute`)
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/ValueObjects/PageScore.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/ValueObjects/PageScore.php))
- **Trust graph + ring detection** →
  `BCC\Trust\Core\Security\TrustGraph` — PageRank trust propagation,
  vote-ring detection (`detectVoteRings`), and endorsement-ring detection
  (`detectEndorsementRings`). Cron-driven via `bcc_trust_daily_graph_update`
  ([CronService.php:584](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CronService.php#L584)).
  Tunables: `bcc_trust_graph_edge_chunk`, `bcc_trust_graph_max_chunks`
  filters; `BCC_TRUST_GRAPH_*` / `BCC_TRUST_RING_*` defines.
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Security/TrustGraph.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Security/TrustGraph.php))
- **Wallet-verification read facade** →
  `BCC\Trust\Core\Application\WalletVerificationReadService`. Routes wallet
  identity lookups through `WalletLinkReadInterface` (cross-plugin
  contract) and non-wallet verifications (GitHub, X) through
  `VerificationRepository`. Concrete-only — no public interface; consumers
  are `FeatureAccessService` and `VoteEligibilityChecker`.
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Application/WalletVerificationReadService.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Application/WalletVerificationReadService.php))

## Wallets

- **Address shortening** (display form `cosmos…q3kf`) →
  `BCC\Trust\Core\Support\WalletAddressValidator::shorten`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/WalletAddressValidator.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/WalletAddressValidator.php))
- **Privacy rules** (full `address` is own-profile only; `address_short`
  always present) → `BCC\Trust\Core\Services\UserViewService::resolveWallets`
  with the egress safety net `enforceWalletPrivacyAtEgress`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/UserViewService.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/UserViewService.php))
- **Signature primitives, one implementation each** (bcc-core, pure PHP:
  GMP + OpenSSL, no Composer dependency). Every wallet verifier uses
  these; do not add a second secp256k1 or bech32 implementation.
  - secp256k1 → `BCC\Core\Crypto\Secp256k1`: `verifySha256()` (OpenSSL),
    `verifyDigest()` (pure GMP, for a digest the caller computed, e.g.
    Keccak-256), `recoverPublicKey()` (Ethereum ecrecover),
    `decompress()`, `isCanonicalLowS()` (low-S is required everywhere)
    ([Secp256k1.php](../app/public/wp-content/plugins/bcc-core/src/Crypto/Secp256k1.php))
  - bech32 → `BCC\Core\Crypto\Bech32`: `encode()` and a STRICT
    `decode()` (checksum, case, charset, length, padding)
    ([Bech32.php](../app/public/wp-content/plugins/bcc-core/src/Crypto/Bech32.php)).
    It is the only Bech32 implementation: bcc-trust's lenient
    `Onchain\Support\Bech32` was removed (simontx1983/bcc-trust#906), and
    every Cosmos address caller there decodes through this one.
  - Cosmos address from a key → `BCC\Core\Crypto\CosmosAddress::bytesFromPubKey()`
    (RIPEMD-160(SHA-256), or Keccak-256 for the Ethermint chains in
    `ETHERMINT_HRPS`: Injective)
    ([CosmosAddress.php](../app/public/wp-content/plugins/bcc-core/src/Crypto/CosmosAddress.php))
- **Cosmos transaction proof** (the validator self-send claim, design A1) →
  `BCC\Core\Crypto\Cosmos\CosmosTxVerifier::verifySelfSend(txRaw, hash,
  chainId, accountNumber, valoper)`, returning a `CosmosTxVerdict` (`ok`, or
  one `REASON_*` code; on success the memo, addresses, amount, sign mode and
  sequence from the verified bytes)
  ([CosmosTxVerifier.php](../app/public/wp-content/plugins/bcc-core/src/Crypto/Cosmos/CosmosTxVerifier.php)).
  Pure: no WordPress, network or database.
  - What it checks: sha256(bytes) is the submitted hash; strict protobuf
    decoding (`ProtoReader`: unknown or duplicate fields refused).
  - Signature: verified LOCALLY, for `SIGN_MODE_DIRECT` and
    `LEGACY_AMINO_JSON` only.
  - Shape: one signer, one signature, one `MsgSend`, no extension
    options, no fee payer or granter.
  - Addresses: the key's address == from == to == the operator account.
  - ⚠ An endpoint proves INCLUSION only. Who signed is proved here, over the
    hash-matching bytes; never take messages, memo or signer from an
    endpoint's JSON. The chain id is the caller's pinned config.
- **The validator memo claim's challenge** (design A2) →
  `BCC\Core\Wallet\ValidatorMemoChallenge`
  ([ValidatorMemoChallenge.php](../app/public/wp-content/plugins/bcc-core/src/Wallet/ValidatorMemoChallenge.php)):
  - the memo (`memo()`, `memoMatches()`: byte for byte, ASCII):
    `BCC: claim validator page <valoper> on <host>. Code <code>`. It names
    NO member. Which member a challenge is for lives only server-side, on
    the challenge, and only that member may reserve or consume it;
  - the 8-symbol code, unique among live challenges (a collision is drawn
    again);
  - the 30-minute inclusion window (`blockTimeInWindow()`);
  - `issue()`, `reserve()` (one hash per challenge), `withdraw()` and
    `consumeInTransaction()`;
  - `findLiveByCode()`: the challenge a (valoper, code) pair names while it
    is live and unreserved, for the operator-facing code lookup (design
    A5). Null alike for every other case; compared with `hash_equals()`.

  The limits are named constants on the class:
  - per member: 3 live, 5 issued per hour, one live per (member, valoper);
  - per valoper: no refusal at normal levels, a `crowded_valoper` signal at
    5 members, and a 50-live backstop for newcomers only.

  The memo must never be built anywhere else.
- **A challenge consumed inside the caller's transaction** →
  `ChallengeRepository::consumeInTransaction()`. It refuses outside a
  transaction, deletes exactly one row, and the caller's rollback restores
  the challenge.
  - Its sibling `update()` is a compare-and-set in its own transaction,
    refused inside one.
  - It takes an acceptance check that runs on the locked row BEFORE the
    delete, so a refused caller deletes nothing.
  - Both decide "am I in a transaction?" with
    `ChallengeRepository::transactionState()`: a SAVEPOINT / RELEASE probe
    with a unique savepoint name.
    - Error 1305 means outside. It is read by error NUMBER from the
      connection, never by message alone: a server in another language
      (`lc_messages`) words it differently.
    - Any other failure means unknown: it is refused and counted as
      `wallet_challenge/tx_probe_unknown`.
  - ⚠ Never use `INFORMATION_SCHEMA.INNODB_TRX` for this. On MySQL 8 it is
    cached for ~100 ms and does not list a transaction until it touches
    InnoDB.
  ([ChallengeRepository.php](../app/public/wp-content/plugins/bcc-core/src/Wallet/ChallengeRepository.php))

## Profile + account (V2 Phase 2 / 2.5)

- **Self-edit endpoint** (bio + avatar + cover + cover position) →
  `BCC\Trust\Core\REST\MyProfileEndpoint`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyProfileEndpoint.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyProfileEndpoint.php))
- **Profile-fields catalogue** (admin-configured PeepSo profile fields,
  per-field value + visibility) →
  `BCC\Trust\Core\REST\MyProfileFieldsEndpoint`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyProfileFieldsEndpoint.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyProfileFieldsEndpoint.php)).
  Delegates to `PeepSoField::save` / `save_acc` so PeepSo's search index
  and profile-completeness counter stay coherent. Do NOT bypass
  PeepSoField for direct user_meta writes — you'll desync those surfaces.
- **Profile-wide visibility** (`usr_profile_acc` in `peepso_users`) +
  post-on-wall default + hide-birthday-year →
  `BCC\Trust\Core\REST\MyProfilePrefsEndpoint`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyProfilePrefsEndpoint.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyProfilePrefsEndpoint.php)).
  Reads through `PeepSoUser::get_profile_accessibility`, writes that one
  column through `UserSyncRepository::writeProfileAccess()`. PeepSo's
  user-search joins on it. Do NOT save a setting with PeepSo's
  `update_peepso_user()`: it writes the whole row as it was read.
- **Account changes** (email + password + delete) →
  `BCC\Trust\Core\REST\MyAccountEndpoint`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyAccountEndpoint.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyAccountEndpoint.php)).
  Every route re-verifies `current_password`; no session-elevation flag.
  Account deletion is gated by PeepSo's `site_registration_allowdelete`
  option.
- **Avatar / cover storage** is owned by PeepSo; we wrap the public
  methods on `\PeepSoUser` (`move_avatar_file` + `finalize_move_avatar_file`,
  `move_cover_file`, `delete_avatar`, `delete_cover_photo`). Do NOT
  reimplement image processing — PeepSo handles resize, multi-size,
  hash-named storage.
- **Cover photo URL resolver** →
  `BCC\Trust\Core\Services\UserViewService::resolveCoverPhotoUrl`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/UserViewService.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/UserViewService.php))
- **Cover position** (crop x/y) reads/writes
  `peepso_cover_position_x` + `peepso_cover_position_y` user_meta;
  resolver `UserViewService::resolveCoverPhotoPosition` defaults to
  `{x: 50, y: 50}` when not set.
- **Bio storage** is `wp_users.description`; sanitize with
  `sanitize_textarea_field`, cap at 500 chars (matches PeepSo's typical).

## Messaging preferences (V2 Phase 2)

- **Self-edit endpoint** →
  `BCC\Trust\Core\REST\MyMessagesPrefsEndpoint`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyMessagesPrefsEndpoint.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/MyMessagesPrefsEndpoint.php))
- **Storage**: PeepSo's `peepso_chat_enabled` + `peepso_chat_friends_only`
  user_meta keys, read by
  [peepso-messages/classes/chatmodel.php](../app/public/wp-content/plugins/peepso-messages/classes/chatmodel.php)
  to gate direct-message delivery. Do NOT invent parallel keys —
  PeepSo's chat surfaces won't read them.

## PeepSo email pipeline (silenced)

- **PeepSo's mail queue cron** (`peepso_mailqueue_send_event`) is
  unscheduled at runtime by [bcc-trust.php](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php) §"PeepSo email
  pipeline — silenced". BCC's `DigestService` + `NotificationDispatcher`
  are the canonical email surfaces; PeepSo's parallel pipeline reads
  `peepso_email_intensity` / `peepso_notifications` keys our settings
  don't write, which would have caused double emails / opt-out drift.
- If a future requirement reinstates PeepSo emails, also wire our
  `/settings/notifications` writes to mirror to those keys.

## Cards

- **Crest building** (`background_kind` / `background_value` / `image_url`
  per spec §2.9) → `BCC\Trust\Core\Services\CardViewService::buildCrest`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CardViewService.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CardViewService.php))
- **Permission shape** (`{allowed, unlock_hint, reason_code}`) →
  `CardViewService::allow()` / `CardViewService::deny()` (same file)
- **Words kept for staff in a handle or display name** →
  `BCC\Trust\Core\Support\ReservedWords`: `inHandle()` through
  `HandleService::validate()`, `inName()` through
  `AuthSupport::sanitizePublicDisplayName()` and `PATCH /me/profile`.
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/ReservedWords.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/ReservedWords.php))
- **List-hydration batch prefetch (member cards)** →
  `BCC\Trust\Core\Support\MemberSummaryPrefetcher::primeFor($userIds)` —
  keyed bundle consumed by `UserViewService::getSummary(..., $prefetched)`
  with graceful per-user fallback. Any endpoint hydrating N member
  summaries MUST route through this, never loop `getSummary` bare.
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/MemberSummaryPrefetcher.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/MemberSummaryPrefetcher.php))
- **The validator pages behind a whole public address** (operator address, on
  Solana the vote account too) →
  `BCC\Trust\Onchain\Repositories\ValidatorAddressRepository::pageIdsFor()`
  ([ValidatorAddressRepository.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/ValidatorAddressRepository.php)).
  It reads the validator table and the page's mark only, never wallet links,
  claims or members.
- **List-hydration batch prefetch (page cards: validator / project /
  creator)** → `BCC\Trust\Core\Support\PageCardPrefetcher::primeFor($pageIds,
  $viewerId)` — same bundle/fallback contract as MemberSummaryPrefetcher;
  consumed by `CardViewService::getPageCardForList`. Any endpoint hydrating
  N page cards MUST route through this, never loop `getCard` bare.
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/PageCardPrefetcher.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/PageCardPrefetcher.php))
- **SECRET pages (`peepso_page_privacy = 2`)** → bcc-core
  `BCC\Core\Repositories\PeepSoPagePrivacy`. Any list or search of
  `peepso-page` posts puts `PeepSoPagePrivacy::notSecretSql('p.ID')` in its
  WHERE (NOT EXISTS: any secret row hides the page, never a duplicate row;
  hidden from everyone). Any read of ONE page by id asks
  `BCC\Trust\Core\Support\PageAccess::viewerMaySee($post, $viewerId)` /
  `viewerMaySeeId($pageId, $viewerId)` (author, site admin, then
  `PeepSoPagePrivacy::isVisibleTo`: members and invitees) and, on false,
  answers exactly as for a page that does not exist. A list shown to ONE
  viewer (their watchlist, a feed page's page labels) asks
  `PageAccess::visibleAmong($pageIds, $viewerId)` instead: the same verdict
  per page, with one batched read rather than one per page. A paginated list
  read in SQL (a member's reviews or disputes, as another viewer sees them)
  finds its secret pages with `NOT (notSecretSql(…))`, asks
  `PageAccess::hiddenAmong($pageIds, $viewerId)` for the ones this viewer may
  not see, and leaves those out of BOTH the count and the page
  (`page_id NOT IN (…)`), so the totals agree; a failed read or more than
  `PageAccess::HIDDEN_LIST_CAP` secret pages fails closed. A page-OWNERSHIP
  count or owner list (rows of `peepso_page_members`) puts
  `PeepSoPageRepository::listablePageSql('pm.pm_page_id')` in its WHERE:
  published and not secret, for every viewer. Never hand-roll a
  `LEFT JOIN … peepso_page_privacy … <> 2`: that form lets a two-row page
  through.
  ([bcc-core/src/Repositories/PeepSoPagePrivacy.php](../app/public/wp-content/plugins/bcc-core/src/Repositories/PeepSoPagePrivacy.php),
  [bcc-trust/app/Domain/Core/Support/PageAccess.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/PageAccess.php))

## Feed

- **Feed composition** (ranking, scope filtering, hydration) →
  `BCC\Trust\Core\Services\Feed\FeedRankingService`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/Feed/FeedRankingService.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/Feed/FeedRankingService.php))
- **Activity row → contract item normalizer** (PeepSo activity →
  `FeedItem` per spec §3.3) → `BCC\Core\Feed\FeedItemNormalizer`
  ([app/public/wp-content/plugins/bcc-core/src/Feed/FeedItemNormalizer.php](../app/public/wp-content/plugins/bcc-core/src/Feed/FeedItemNormalizer.php))
- **Read-side activity query** (paginated batch fetch) →
  `BCC\Core\Feed\ActivityFeedService`
  ([app/public/wp-content/plugins/bcc-core/src/Feed/ActivityFeedService.php](../app/public/wp-content/plugins/bcc-core/src/Feed/ActivityFeedService.php))

- **Post view counts** (`POST /posts/views`, several posts per request; off by
  default, option `bcc_post_views_enabled`) →
  `BCC\Trust\Core\Services\PostViewRecorder` decides what counts,
  `BCC\Trust\Core\Repositories\PostReachRepository::incrementViews()` writes
  one statement for all of them. ⛔ Totals only: never a code, hash or record of
  a reader
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/PostViewRecorder.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/PostViewRecorder.php))
- **"May this reader see this post?"** →
  `BCC\Trust\Core\Services\FeedItemReportVisibility`: `canSee()` for a row you
  hold, `visibleRows()` for several act ids. Both go through the same private
  `decide()`. Underneath, `BCC\Core\Repositories\PeepSoActivityRepository::getById()`
  and `getByIds()` (at most 100) share one set of filters, the audience included
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/FeedItemReportVisibility.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/FeedItemReportVisibility.php))

## Search

Search is split into a **canonical engine** (the `bcc-search` plugin) and a
**§A2 view-model adapter** (in `bcc-trust`). The frontend speaks only to
the adapter; nothing in `bcc-frontend/` calls `bcc-search` routes directly.
This keeps ranking / throttling / caching / query-quality / LKG / circuit-
breaker centralized in one plugin while honoring §A2 (no reputation-tier
or permalink semantics on the wire to the headless app).

- **Canonical search engine** (FULLTEXT + trust enrichment + cache + rate
  limit + LKG + circuit breaker + query-quality gate) →
  `BCC\Search\Controllers\SearchController` at `GET /bcc/v1/search`
  ([app/public/wp-content/plugins/bcc-search/app/Controllers/SearchController.php](../app/public/wp-content/plugins/bcc-search/app/Controllers/SearchController.php)).
  Returns flat `category_slug` (legacy page_type) + `tier` (reputation
  tier) + WordPress permalinks. Not safe for the headless frontend on its
  own — those identifiers are ineligible per §A2 / §C1.
- **Frontend-safe semantic adapter** (maps reputation_tier → `card_tier`,
  category_slug → `card_kind`, WP permalink → headless route prefix
  `/v/`/`/p/`/`/c/`) → `BCC\Trust\Core\REST\CardsSearchEndpoint` at
  `GET /bcc/v1/cards/search`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/CardsSearchEndpoint.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/CardsSearchEndpoint.php)).
  Calls the engine via `rest_do_request('/bcc/v1/search')` — in-process,
  no HTTP round-trip, the engine's throttle/cache/breaker still run.
- **Frontend consumer** → `getSearchSuggestions` →
  [bcc-frontend/src/lib/api/cards-search-endpoints.ts](../bcc-frontend/src/lib/api/cards-search-endpoints.ts).
  Returns `SearchSuggestionsResponse` (a `SearchSuggestion[]` shape that's
  intentionally smaller than the full Card view-model). The frontend never
  imports anything that knows the wrapper exists — it just sees one
  contract and one endpoint.

**Dormant collaborators** (built, not yet wired):

- `BCC\Search\Controllers\UserSearchController` at `GET /bcc/v1/search/users`
- `BCC\Search\Controllers\GroupSearchController` at `GET /bcc/v1/search/groups`

These verticals exist for the future multi-vertical autocomplete (People /
Groups / Pages sections) but are not consumed by any current frontend
surface. **When that UX lands, the orchestration MUST happen inside the
canonical `/bcc/v1/search` path** (let it fan out to user/group services
internally and return one normalized envelope) — do NOT have the frontend
call all three endpoints in parallel. Frontend search is a single
contract, regardless of how many backends back it.

## REST envelope

- **Response wrapping** (`{data, _meta}` success / `{error: {code, message,
  status, data?}}` error) → `BCC\Trust\Core\REST\Envelope`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/Envelope.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/Envelope.php))
- **Endpoint helpers** (`ApiResponse::ok()` / `ApiResponse::error()`) →
  `BCC\Trust\Core\Support\ApiResponse`

## Validator team member API

- **Lifecycle and permissions** → `BCC\Trust\Onchain\Services\ValidatorTeamService`
  and `PageClaimRolePolicy`. Reuse their live role decisions, locks, password
  confirmation and complete permission-grid validation; a team membership
  never becomes an owner claim.
- **Private team DTOs and capabilities** →
  `BCC\Trust\Core\Services\ValidatorTeamReadService`; safe page/user
  references reuse `PageAccess`, `PublicIdentity` and the canonical
  `Core\Support\Permission` triples. Recovery is a required
  available/unavailable/not-applicable union, not an empty-list fallback.
- **Bounded own-team/invitation lists** →
  `BCC\Trust\Onchain\Repositories\ValidatorTeamReadRepository`; advance
  the supplied raw membership cursor even when privacy filters an entire page.
- **Member transport** → `BCC\Trust\Core\REST\ValidatorTeamEndpoint`,
  registered in `Core\Plugin`. JSON credentials remain private; a committed
  mutation with unavailable readback returns `committed: true` and requires
  a refresh before another write. The thirteen method/path pairs and shapes
  are documented in [the contract §4.37](api-contract-v1.md#437-validator-teams--private-member-management-v1277).
  Source dependency: bcc-trust#991; keep its contract merge immediately after
  the route merge. This entry does not add delegated-tool or Inbox contracts.

## Maps & lookups

- **Card-kind ↔ peepso-page type** → `BCC\Trust\Core\Support\PageTypeMap`
- **How many pages of a kind a member owns, and who owns one** →
  `BCC\Core\Repositories\PeepSoPageRepository` (`getOwnedPageTypeCountsForUsers()`,
  `getUserIdsOwningPagesOfType()`): by the stored `_bcc_page_type`, never by a
  PeepSo page category
- **Card-kind → URL prefix** → `BCC\Trust\Core\Support\CardUrlMap`
- **Rank slug → display label** → `BCC\Trust\Core\Support\RankCatalog`
  (label/description strings live in `bcc-trust/includes/config/ranks.php`;
  slugs stay class constants — `bcc_last_seen_rank` persists one per user)

## Sidecar tables for third-party-owned data

When BCC needs to attach metadata to a row owned by another plugin
(PeepSo, primarily) and that plugin's table has no native column for
the field, the canonical answer is a **BCC-owned sidecar table**
keyed by the third-party row's id. PeepSo updates can't clobber it;
the sidecar repository owns its own `$wpdb` access; the source-of-
truth ownership check still goes through the third-party reader.

**Pattern shape:**

- New table `bcc_<thing>_<noun>` declared in
  `BCC\Trust\Core\Database\TableRegistry` (one accessor per table) and
  installed via `wp-content/plugins/bcc-trust/includes/database/schema-*.php`
  (one file per table; `bcc_trust_create_<thing>_table()` function;
  `dbDelta`; logger).
- PK = the third-party row id (no autoincrement) — 1:1 mapping; cascading
  deletes on the parent row remove exactly one sidecar row.
- BCC-side denormalised fields (e.g. cached `owner_id`) are advisory;
  the write endpoint always re-checks against the third-party source-of-
  truth before upsert.
- Repository at `app/Domain/<Domain>/Repositories/<Thing><Noun>Repository`:
  `findManyBy<Pk>Ids(int[]): array<int, T>` (bounded `IN()` + `LIMIT`),
  `upsert()` (`INSERT … ON DUPLICATE KEY UPDATE`), `delete()`. Generation-
  counter cache invalidation on every write per §5.

**Canonical instances:**

- `bcc_watch_meta` (legacy name `bcc_pull_meta` — renamed in the 2026-06-28
  watch-vocabulary collapse) — sidecar for `peepso_follower` (BCC card pulls per §C2)
  → [WatchMetaRepository](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Repositories/WatchMetaRepository.php)
- `bcc_photo_alts` — sidecar for `peepso_photos` (author-supplied alt
  text per §3.3.9 / §4.18, v1.5 a11y)
  → [PhotoAltRepository](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Repositories/PhotoAltRepository.php),
  [PhotoAltEndpoint](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/REST/PhotoAltEndpoint.php),
  [schema-photo-alts.php](../app/public/wp-content/plugins/bcc-trust/includes/database/schema-photo-alts.php)

**When to use vs not:**

- Use a sidecar when the metadata is **BCC-owned semantics** that
  PeepSo doesn't model (alt text, pull-tier-at-time, batch ids) AND
  the third-party row id is stable.
- Don't use a sidecar to denormalise data the third-party already
  owns — read it through the third-party reader. The single-graph
  rule still applies: PeepSo rows go through PeepSo readers/writers.

## Multi-chain validator-operator profiles

Validator pages remain separate public identities because each page has
its own chain, validator record, trust activity, and community. Shared
operator-authored branding is stored once per verified operator account
in `wp_bcc_operator_profiles`; optional rows in
`wp_bcc_operator_profile_overrides` customize one page without changing
the other chains. `null` means inherit the shared value; an empty string
means intentionally suppress that field on the selected page.

Every page write re-resolves `ValidatorPageOperatorAuthority` against the
current verified operator claim. A denormalized user id in the override
row is never authorization. Public cards expose the effective profile
only when the page resolves to exactly one verified operator; ambiguous
and unclaimed pages fail closed. The profile is BCC-owned data and must
not be stored in `wp_users.description` or PeepSo profile fields.

Addresses an operator types (the fixed ones and their own links) are
accepted or refused in one place, `OperatorLinkRules`; reuse it for any
other link an operator may set.

Canonical implementation: `OperatorProfileRepository`,
`OperatorProfileEndpoint`, `OperatorLinkRules`, and `schema-operator-profiles.php` in the
bcc-trust Onchain domain. `PageCardPrefetcher` batches profile reads for
directory cards; the single-card path uses the same repository resolver.

## Cross-plugin contracts

- **ServiceLocator** (13 interfaces in `bcc-core/src/Contracts/*`,
  cross-plugin AND intra-plugin DI seam) →
  `BCC\Core\ServiceLocator`
  ([app/public/wp-content/plugins/bcc-core/src/ServiceLocator.php](../app/public/wp-content/plugins/bcc-core/src/ServiceLocator.php))
- **Domain-seam map** (which Domain owns what; canonical interface
  seams; known intra-plugin direct-call shortcuts; maintenance rule
  for new cross-Domain calls) → [docs/domain-seams.md](domain-seams.md).
  When the audit's "alarm bell" question fires (*which Domain actually
  owns this behavior?*), the answer lives there. Append to §3 of that
  doc whenever a new cross-Domain call lands.

## Groups (cross-kind: NFT / Hall / system / user)

- **Group identity** (type / source / verification / privacy / gate)
  → `BCC\Trust\Core\ValueObjects\GroupContext` resolved via
  `BCC\Trust\Core\Services\GroupContextResolver`. **Canonical shape
  for any BCC code that reasons about a group; do not read
  `peepso-group` post meta directly.**
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/ValueObjects/GroupContext.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/ValueObjects/GroupContext.php),
  [app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/GroupContextResolver.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/GroupContextResolver.php))
- **Verification badge copy** (server-authoritative — frontend renders
  `label` verbatim) → `BCC\Trust\Core\ValueObjects\GroupVerification::onChain()`
  emits `{kind: 'on_chain', label: 'On-Chain Verified'}`. The label
  must NOT be abbreviated to "Verified" alone.
- **Activity heat** (post counts → `cold` / `warm` / `hot` bucket) →
  `BCC\Trust\Core\Services\GroupActivityHeatService`. Thresholds
  filterable via `bcc_group_heat_thresholds`.
- **PeepSo group reads** (membership ledger, member counts, listing,
  activity heat raw counts) →
  `BCC\Core\Repositories\PeepSoGroupRepository`. **All BCC code that
  needs PeepSo group data goes through this repository — do NOT read
  `peepso_group_members` or `peepso_activities` directly.**
  ([app/public/wp-content/plugins/bcc-core/src/Repositories/PeepSoGroupRepository.php](../app/public/wp-content/plugins/bcc-core/src/Repositories/PeepSoGroupRepository.php))
  [VERIFIED — core#216, merged at `c0b600cc`]
  `findPublishedIdentitiesOrUnknown()` supplies published
  native group identity readback for at most 50 raw positive integer IDs,
  checked before deduplication, returning only named `id`, `slug` and `title`
  fields. Confirmed absence or an empty request returns `[]`. Invalid input,
  an unreadable query, or malformed, foreign, duplicate or overflowing result
  rows invalidate the whole batch as `null`. The legacy `findManyByIds()`
  display reader keeps its ABI, member aggregation and `LIMIT 200` through shared SQL.
  Membership and authority checks remain with their existing services.
- **PeepSo group writes** (join / leave + counter sync) →
  `BCC\Core\PeepSo\PeepSoGroupWriter`. Auto-fires
  `peepso_action_group_user_join` / `_delete` and recomputes
  `peepso_group_members_count` so PeepSo's frontend stays in sync.
  Single-graph rule (§E3): never write to `peepso_group_members`
  directly.
  - **Every membership write for one (user, group) pair is
    serialized** (2026-11-12, bcc-core #112): `join()`, `leave()`,
    the eight F-272 doors and the staff doors `setMemberRole()`, `ban()`
    and `liftBan()` below run their read AND write under one advisory
    lock, `PeepSoGroupWriter::memberLockKey()`
    (`bcc_group_member_{groupId}_{userId}`). `peepso_group_members`
    has no unique (user, group) index, so this lock is what stops two
    rows for a pair. Busy lock → the door fails closed (`false` /
    `OUTCOME_UNAVAILABLE`). A caller that takes its own outer lock
    must use a **different** key (MySQL lets a session re-take its own
    lock) and take it **before** it calls a door. Residual: PeepSo's own
    UI/AJAX doors do not take it; the headless frontend does not use
    them.
  - **These five changes to a community itself share one lock**
    (bcc-core #240, #241, #278): `transferOwnership()`, `appointOwner()`,
    `releaseOwner()`, `updatePlainGroup()` and `removeGroupCover()` run their checks AND
    writes under the owner lock, `bcc_group_owner_{groupId}`
    (`PeepSoGroupWriter::withOwnerLock()`). **The order is fixed:** the
    owner lock first, then the per-person locks, lowest user id first. A
    new write to a community, such as a staff tool that takes one
    offline, goes inside `PeepSoGroupWriter`, under this same lock.
    Residual: wp-admin takes no lock. bcc-trust's `AdminHallsService`
    (edit, archive and restore a Hall) doesn't take it yet, and stores
    the whole post. A transfer or an appointment has the lock, but still
    moves `post_author` with `wp_update_post()`, which stores the whole
    post too. A release writes that one field only.
- **Who owns a validator page's delegator group** →
  `DelegatorGroupOwnerAligner` (bcc-trust #1223), called by
  `PageOwnershipAligner` only. The page's verified claims decide:
  `PeepSoGroupWriter::releaseOwner()` takes the group from a former
  operator (they stay an ordinary member, and the group stays without an
  owner), `appointOwner()` gives it to the new one. Don't move the owner
  of such a group anywhere else: staff appointments and transfers refuse
  this kind. `releaseOwner()` doesn't check who is asking or why; the
  caller decides first that this member no longer owns the group.
- **Join requests and invitations** (closed / secret groups, F-272) →
  `PeepSoGroupWriter::requestJoin` / `cancelJoinRequest` /
  `approveJoinRequest` / `denyJoinRequest` / `invite` / `revokeInvite`
  / `acceptInvite` / `declineInvite`, returning `OUTCOME_*`
  (`done` / `conflict` / `refused` / `unavailable`). Bounded pending
  reads: `PeepSoGroupRepository::listPendingMembers` /
  `countPendingMembers` / `listUserPendingInvites` (fail-closed: `null`
  when the read did not run). Gates, authority (owner / manager / site
  admin, never moderators) and notifications live in bcc-trust
  `GroupJoinRequestService`; do not call the doors from anywhere else
  (a structural test enforces it).
  - **⚠ ACCEPTED §C2 / §E3 EXCEPTION (approved 2026-11-12, bcc-core
    #112 review):** these doors write `peepso_group_members` **directly**,
    through `BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository`
    — the only BCC code that may. Reason: PeepSo's API cannot express a
    conditional transition. `member_join()` always inserts a FULL member
    (so "insert, then demote to pending" left a full member behind when
    the second step failed — an approval bypass), and `member_modify()`
    / `member_leave()` write by (user, group) whatever the row's status
    (so a read-then-write could overwrite a ban that landed in between —
    the F-266 class). Each statement names the status it expects in its
    WHERE clause (insert only when the pair has NO row; promote/delete
    only from the expected pending status); 0 affected rows =
    `OUTCOME_CONFLICT`, a failed statement = `OUTCOME_UNAVAILABLE`. The
    writer refreshes `peepso_group_members_count` and fires
    `peepso_action_group_user_join` after a real promotion, as the AJAX
    layer would. The staff doors below and an ownership change are covered
    too. **Do not extend
    this exception** to other writes: anything new goes through PeepSo's
    API.
- **Staff changes to a community and its members** →
  `PeepSoGroupWriter::setMemberRole` / `ban` / `liftBan`, and
  `updatePlainGroup` / `removeGroupCover` for the community itself.
  They return an array: `outcome` (`done` / `unchanged` / `refused` /
  `conflict` / `unavailable` / `unconfirmed`) and `reason`. For the last two
  doors `unavailable` means that nothing was written, and `unconfirmed` that
  part or all of it may be stored. They don't check who is
  asking: the caller checks for a site administrator first
  ([DECISIONS.md](ai/DECISIONS.md) P29). They are for ordinary
  communities only: one with a kind (Hall, holder, delegator, system, or
  a kind they don't know) is `refused` with the reason `not_ordinary`,
  and a kind that can't be read is `unavailable`. The last two doors also
  refuse a **secret** community under the lock (`is_secret`); one whose
  privacy can't be read is `unavailable`. `updatePlainGroup` returns
  `privacy_from`, the privacy read under the lock: record that one.
  - **⚠ THE SAME EXCEPTION, EXTENDED (2026-12-23, bcc-core #240,
    #241):** role, ban and lift ban write `peepso_group_members` directly, through the
    same repository. The reason is the same: `member_modify()` and
    `member_leave()` write whatever the row's status is, so they could
    overwrite a ban or a new owner that landed in between. Each statement
    names the states a row must be in (never `member_owner`) and runs
    under the same per-person lock as `join()` and `leave()`. A role change
    and a ban reach every row of the pair, because there is no unique
    index. A lifted ban deletes the row; it doesn't restore the
    membership, as PeepSo's own unban does. `transferOwnership()` and
    `appointOwner()` change the owner rows the same way
    (`promoteToOwner()`, `demoteOwner()`), each only from the state that
    was checked. So does `releaseOwner()` (bcc-core #278): the member's
    owner and helper rows become ordinary ones unless the group's owner
    field names another living account, and `clearOwnerField()` empties
    that field (`post_author`) only while it names this member.
  - **Name and description** are written directly too, with one statement:
    `PeepSoGroupMembershipWriteRepository::updateGroupText()`. PeepSo's
    `PeepSoGroup::update()` uses `wp_update_post()`, which stores every
    field of the post again as it was read, so it could undo a new owner
    or a new status. The door runs WordPress's save filters on the text
    first, then drops the post cache and fires `edit_post`, `save_post`,
    `wp_insert_post` and `wp_after_insert_post`, with their per-type
    forms, so the group search refreshes. `transition_post_status`,
    `post_updated`, `pre_post_update` and `wp_insert_post_data` don't
    run: don't hang a community listener on those.
  - **Privacy** goes through `PeepSoGroup::update()` and the **cover**
    through `delete_cover_photo()`; both are read back.

### RESOLVED (v1.55) — "Hall-ness" is a meta column, written by the provisioner

**History.** Halls were previously called *Locals*, and the only thing
distinguishing a Local from any other PeepSo group was a
`post_title LIKE 'Local %'` title-prefix convention — no discriminator
column, no lookup table. That was recorded here as accepted V1 debt,
with explicit trigger conditions that would promote it to a real
discriminator: (a) a second, automated creator of the groups entering
the system, (b) a "Communities"-style rename pass dropping the title
prefix from product copy, and (c) a second surface branching on
"is this one?" at runtime.

**Why it's resolved.** The v1.55 Hall rename fired those triggers at
once, and the
provisioner **meta-writes the discriminator**: a group is a Hall iff it
carries `_bcc_group_kind = 'hall'`, with its chain in a `_bcc_chain_tag`
meta FK. There is no `Local NNN` title prefix any more, and no
title-`LIKE` scan — reads filter on `_bcc_group_kind` meta. The
discriminator is a single source of truth written on provision, so the
old failure mode (an admin renaming a group off-prefix and silently
dropping it from the listing) no longer exists.

> **⚠ The "automated second creator" is GONE — the resolution is not.**
> This section used to say Halls were *"auto-provisioned one per active
> chain by a daily `bcc_hall_provision` cron (the automated second
> creator)"*. That sweep is **retired**: it made REGISTERING A CHAIN
> publish a public group within ~24h, with nobody deciding the space
> should exist. A Hall is now an official, **administrator-created**,
> chain-connected public group — created one named chain at a time from
> **Chains ▸ Halls** (`ChainsPage::ACTION_HALL_CREATE`), behind
> `manage_options` + a per-chain nonce + a POST check. Adding a chain
> creates nothing; no cron, activation hook or self-heal can.
>
> The discriminator argument is **unaffected**. Trigger (a) is now
> "an admin action distinct from PeepSo's own group-create UI" rather
> than a cron, and triggers (b) and (c) still hold, so `_bcc_group_kind`
> remains the right answer and the `bcc_locals` / `is_local` question
> stays closed. What changed is WHO creates a Hall, not how one is
> recognised.
>
> Ownership is deterministic and does **not** follow whoever clicked:
> PeepSo's `create()` joins and `member_owner`s `get_current_user_id()`
> regardless of the `owner_id` passed, so the service moves ownership to
> the canonical first administrator through `PeepSoGroupWriter` and
> **proves the membership ledger** before reporting success. A Hall whose
> ownership cannot be reconciled is marked `_bcc_hall_owner_incomplete`,
> audited, and reported as `incomplete` — never as created. This
> deliberately differs from holder groups, where PR 6 made the owner the
> administrator who *requested* the community: that space is about
> someone's collection, a Hall belongs to the platform.

**Consequently the `bcc_locals` / `is_local` question is closed.** No
sidecar table was needed: `_bcc_group_kind` meta already serves as the
enforced-on-write discriminator. `/halls/:slug` and `/groups/:slug`
still resolve to the same `peepso-page` row by shared slug (`post_name`),
and the Hall detail page still composes both view-models in parallel
(see [§4.7 composition note](api-contract-v1.md)).

## Follow terminology ("Watch" vocabulary)

The Floor uses a three-axis vocabulary for what PeepSo calls follow:
**Watch** (verb / CTA), **Watching** (state), **Watcher / Watchers**
(noun). One word family, no seams. The verb / CTA axis was "Keep Tabs"
from the original rebrand until 2026-07-23, when it was unified onto
"Watch" so every axis inflects from a single word (watch / watching /
watchers / "most watched"). The vocabulary is rendered from a single
live surface (the frontend constant below); the former PHP twin is
retired but documented so it isn't accidentally rebuilt off-pattern.

- **PHP — gettext / ngettext overrides** — **RETIRED with the
  `blue-collar-crypto-peepso-integration` plugin** (headless pivot; the
  plugin and its `PeepSoLabelOverrides` no longer exist — no equivalent
  was rebuilt in `bcc-core`, and none is needed: the legacy WP screens
  the overrides styled are not user-facing in the headless architecture).
  If label overrides are ever needed again, rebuild them in
  `bcc-core/src/PeepSo/` using exact-string match (substring replacement
  corrupts generic English uses) across all four flavors: `gettext`,
  `gettext_with_context`, `ngettext`, `ngettext_with_context`.
- **Frontend — display constants** →
  `FOLLOW_COPY` in
  [bcc-frontend/src/lib/copy.ts](../bcc-frontend/src/lib/copy.ts) —
  the **single live surface** for this vocabulary. Components read the
  constant; hardcoding follow strings in components is drift. It still
  exposes a desktop / mobile pair for the active CTA (both `Watching ✓`
  since the Watch unification; the split predates it, from when
  `Keeping Tabs ✓` overflowed the CardFactory `grid-cols-3` button at
  320–375px viewports).
- **API contract** (as of 2026-05-13): `follow_id`, `followers`,
  `following`, `can_follow`, `followed_by_in_network`,
  `follower_count_hidden`, and the `following` feed scope value are
  stable per §9. The Watch / Watching set (`watch_batch`, `watched_at`,
  `card_tier_at_watch`, `bcc_card_watched`) replaced the previous
  `pull_batch` / `pulled_at` / `card_tier_at_pull` / `bcc_card_pulled`
  names under the §1.1.1 additive-deprecation runway — the legacy names
  remain emitted in parallel for one release and then retire.

### Unified Watching vocabulary (post-Tier-1 cohesion, post-2026-05-13 retirement)

**2026-05-13 retirement note:** the previous version of this section
preserved "Binder" as a forever-stable place-noun while the verb
("Keep Tabs" / "Watching") moved to the new vocabulary. That split
left the product with mixed naming — backend / classes / page route
saying "Binder," UI state copy saying "Watching." Per the
2026-05-13 rename, the vocabulary is now fully unified on Watching.
"Binder" is retired as a product noun.

Canonical:

- **Verb axis** = "Watch" (CTA), "Watching" (state), "Watchers" (audience).
- **Place noun** = "Watchlist" — the page where a viewer's watched cards
  live. The previous "Binder" place noun is retired; user-facing copy now
  reads "Your watchlist," "EMPTY WATCHLIST," "Start watching."
- **Past-tense narration** = "Started watching N cards." Category badge
  for the `watch_batch` feed kind is `WATCHED` (unchanged — it already
  used the new vocabulary).
- **"Pull" survives only as legacy storage names** that aren't worth
  migrating today: the `bcc_pull_meta` table, the `bcc_pull_batches`
  table, and column names like `pulled_at` inside those tables. None
  of these names surface in user-facing copy or in API view-model
  field names anymore. They're documented as legacy physical names
  in [`docs/api-contract-v1.md` §4.5.1](api-contract-v1.md) and
  [`docs/database-schema.md`](database-schema.md).

Migration trace:

- The legacy `/me/binder/*` routes, `counts.binder_size`,
  `privacy.binder_hidden`, and the `bcc_card_pulled` event remain
  emitted in parallel during the §1.1.1 additive-deprecation window
  (release N), then removed in release N+1. Do not introduce new
  usages of these legacy names in code.

## NFT-gated holder groups

- **Gate config storage** (post-meta on `peepso-group`: kind / chain
  / contract / min_balance / collection_id) →
  `BCC\Trust\Onchain\Repositories\GatedGroupRepository`
- **Gate enforcement & opt-out** (TTL'd voluntary opt-out, permanent
  on mod removal) →
  `BCC\Trust\Onchain\Services\NftGroupGateService`
- **Provisioning** (admin-approved auto-creation of closed PeepSo
  groups for verified collections) →
  `BCC\Trust\Onchain\Services\GatedGroupProvisioningService`
- **Holdings** (single + batched multi-pair) →
  `BCC\Trust\Onchain\Services\HoldingsService::ownsAny` /
  `HoldingsService::ownsAnyMany`

## Observability

The platform is intentionally resilient — fail-closed throttles, fail-open caches, queue fallbacks, NullService default-deny shims, LKG cache serving, swallowed audit-log writes. Each is a deliberate engineering decision; collectively they create a class of bug where the platform becomes partially incorrect while appearing healthy. The two canonical observability primitives both bucket counters per UTC hour with `wp_cache_add` + `wp_cache_incr` (atomic) and a transient fallback for sites without persistent caching:

- **Cross-plugin degradation counters** — `BCC\Core\Observability\DegradationMetrics`
  ([app/public/wp-content/plugins/bcc-core/src/Observability/DegradationMetrics.php](../app/public/wp-content/plugins/bcc-core/src/Observability/DegradationMetrics.php)).
  Subsystem-keyed counters for silent fallback paths. **Use this from any plugin's fallback / fail-closed / silent-continuation branches** so operators can detect "we were degraded for N minutes last hour" before users notice. API:
  ```php
  DegradationMetrics::record(string $subsystem, string $event = 'activation'): void;
  DegradationMetrics::readEvent(string $subsystem, string $event, int $timestamp): int;
  DegradationMetrics::readSnapshot(string $subsystem, list<string> $events, int $timestamp): array;
  ```
  Subsystem and event names are sanitized to `[a-z0-9_]+` for cache-key portability. Stable string identifiers — renaming resets the rolling counters.

  **Currently wired** (Phases 1 + 1.5 + 1.6 observability initiative, 2026-05-09):

  - `throttle` / 1 event (`activation`) — every transition into rate-limit fail-closed mode (bcc-core `Throttle::markSharedDegraded`).
  - **NullService activations** — every fallback NullObject in `bcc-core/src/NullServices/*` records when bcc-trust isn't bound. 11 of 13 NullServices instrumented (not `NullChainRead`, and not `NullRecalcQueueRead`, which returns null and which the inline health endpoint already detects as `recalcSource: 'unavailable'`):
    - `null_trust_read` / 3 events: `activation` (4 read methods) + `is_suspended` (fail-closed) + `lock_active_vote_for_dispute` (fail-closed). Per-method events because security postures differ. (The `eligible_panelists` event retired with the §D5 panel and `TrustReadServiceInterface::getEligiblePanelistUserIds` — Rank Phase 6.)
    - `null_dispute_adjudication`, `null_score_read`, `null_score_contributor`, `null_page_owner`, `null_wallet_link_read`, `null_wallet_link_write`, `null_wallet_signal_write`, `null_onchain_data_read`, `null_trending_data`, `null_validator_chain_read` — all use a single `activation` event per service. The "is this NullService active?" signal is operationally useful; per-method breakdown is recoverable from logs.
  - `peepso_absence` / 23 events — every BCC writer/repo on the PeepSo boundary contributes a unique event name (the eight F-272 group request/invite doors share one, `group_writer_pending`; added 2026-11-12 with `group_writer_create`, which `createPlainGroup` had recorded since V1.6 without being registered, so /system/health never showed it — a bcc-core test now fails on any recorded event missing from the map). Phase 1.5 (2026-05-09) expanded coverage to all 18 V-11 guards across `bcc-core/src/PeepSo/*` + `bcc-core/src/Repositories/PeepSoMessageRepository`; Rank Phase 7 (2026-08-04) added `group_writer_transfer` (`PeepSoGroupWriter::transferOwnership`, the §21.2 community-custody write), 18 → 19; F-542 (2026-11-24) added `orphan_repair_unconfirmed` and `orphan_repair_abandoned` (`bcc-core/src/PeepSo/OrphanedPostRepair`, the bounded repair behind `PeepSoAddPostGuard::failClosedIfHijacked()`: that path destroys a post it cannot vouch for and cannot read whether the destroy worked, because it is reached BECAUSE a read already failed — `orphan_repair_unconfirmed` is recorded when the destroy could not be confirmed, so a pinned best-effort trash ran and a bounded retry was queued; `orphan_repair_abandoned` when that retry gave up with the post still unconfirmed. An UNREADABLE confirmation counts as unconfirmed and queues, so neither event means "the post is still there" — only that nobody could prove it is gone), 21 → 23. Events: `status_writer_create`, `comment_writer_add`, `gif_writer_create`, `photo_writer_create`, `follow_writer_follow`, `follow_writer_unfollow`, `group_writer_join`, `group_writer_leave`, `group_writer_transfer`, `group_writer_create`, `group_writer_pending`, `notification_writer_send`, `reaction_writer_set`, `reaction_writer_remove`, `message_writer_send_new`, `message_writer_send_in_conversation`, `message_repo_unread_count`, `message_repo_is_participant`, `message_repo_root_conversation_id`, `message_repo_participants`, `message_repo_mark_viewed`, `orphan_repair_unconfirmed`, `orphan_repair_abandoned`. Counter is per-call (not dedup'd) so `/system/health` shows "the comment writer silently no-opped 1247 times in the last hour" not "we logged it once."
  - `search_lkg` / `served`, `search_lkg` / `unavailable_503` — bcc-search breaker-tripped responses (`SearchController::breakerTrippedResponse`).
  - `search_ft_index` / 1 event (`title_only_fallback`) — bcc-search `SearchRepository::searchCandidates` served an FT-eligible query (≥3 chars) via the title-prefix LIKE fallback because the FULLTEXT index is not installed. Content and category-name matching are silently absent for these queries. Sustained activation = the hourly `bcc_search_ensure_ft_index` self-heal isn't landing the index — rebuild from BCC System → Developer → Search Index. (Added 2026-07-19.)
  - `search_trust` / 1 event (`enrichment_unavailable`) — bcc-search `SearchController` served a search or trending result WITHOUT trust enrichment: the score-read service is the NullObject (bcc-trust unbound). (No scores for a set of brand-new pages is NOT degradation — they have no read-model row yet.) Ranking is text-only and the impersonation guard had nothing to compare, so the response carries `system_degraded: true` and is cached only 10 s under its version key, never as LKG. Sustained activation = bcc-trust unbound. (Added 2026-11-11, F-24.)
  - `read_model_fallback` / `legacy_aggregation` — bcc-trust `PageDiscoveryService` taking the legacy-aggregation path because the read model has no data.
  - `contribution_recovery` / 1 event (`user_eval_failed`) — bcc-trust `ContributionRecoveryEvaluator`, the daily "Trust Recovery Through Contribution" sweep over the caution/risky cohort. A per-user failure is isolated (the batch continues) and recorded here; sustained activation = the recovery sweep is silently skipping users, so the cohort stops climbing back even when they contribute. Investigate the evaluator + its read repos.
  - `attestation_synthesis` / 2 events (`event_recompute_failed` + `decay_recompute_failed`) — bcc-trust `AttestationScoreSynthesis` (Slice E), folding vouch/stand_behind attestations into the trust score. `event_recompute_failed` = a per-event recompute (on cast/revoke/reaffirm, priority-25 subscriber) threw; `decay_recompute_failed` = a per-target failure inside the daily `bcc_trust_daily_attestation_decay` sweep. Both isolated (the event/sweep continues). Sustained activation = `attestation_bonus` is going stale, so backing stops moving the score.
  - `elite_eligibility` / 4 events (`event_recompute_failed` + `dispute_recompute_failed` + `tier_celebration_failed` + `schema_unavailable`) — bcc-trust `EliteEligibilityService` (§J.12), the cross-table gate on the top reputation tier (distinct backers / account tenure / clean dispute record). `event_recompute_failed` = the priority-20 attestation subscriber threw; `dispute_recompute_failed` = the `bcc.domain.dispute_resolved` subscriber threw; `tier_celebration_failed` = the promotion notification after a 0→1 flip threw. All isolated. Sustained activation is **fail-open**: an unevaluated page stays grandfathered by `tierSql()`, i.e. still elite — so this is a trust-integrity alarm, not a cosmetic one. Backstopped by the daily `bcc_trust_elite_eligibility_sweep`.
  - `audit_log_swallow` / 4 events (2 read-path + 2 write-path) — silent-catch read paths that are supposed to be reliable, **plus** the WRITE path inside `AuditLogger::log()` itself (the §VIII.30 swallow that the constitution deliberately requires). Sustained activation on any event = the audit subsystem is unhealthy; admins see it via `/system/health` before incident review discovers the gap. Events:
    - `score_mutation_before_snapshot` (Phase 1) — bcc-trust `ScoreMutationLogger::readCurrentScore` silent-catch on the score-mutation hot path (Constitution §VIII.30 alignment: audit-log writes must never break mutations).
    - `discovery_owner_verified_status` (Phase 1.8, 2026-05-11) — bcc-trust `PageDiscoveryService` silent-catch on the verified-badge owner lookup. Degrades to `verified=false`; sustained activation = `UserRepository::getByUserId` is unhealthy on a discovery-page hot path.
    - `log_write_failed` (2026-05-13) — bcc-trust `AuditLogger::log` insert returned false. The §VIII.30 swallow itself: mutation has committed but the audit row was lost. Distinct from the read-path sources so dashboards can segment "audit reads unhealthy" from "audit writes unhealthy" (different remediation: read model drift vs. DB connectivity / table missing).
    - `meta_encode_failed` (2026-09-01) — bcc-trust `AuditLogger` could not JSON-encode the caller's `$meta` after redaction. The base audit row IS still written (accountability is never traded for context), but that row's metadata is NULL. Sustained activation means some caller is passing an unserialisable payload — a metadata bug, not a DB fault, so remediation differs from `log_write_failed`.
  - **`legacy_ajax` — RETIRED 2026-11-11.** Phase 1.7 (2026-05-09) instrumentation of suspected-dead AJAX handlers. The 6 wallet/collection handlers went 2026-05-25; the last 3 (`UserLifecycleService` `trust_sync_user`, `trust_bulk_sync_users`, `trust_init_page_score`, plus the uninstrumented `admin_action_bcc_trust_sync_all_users`) were removed 2026-11-11 on code evidence (no caller anywhere; admin-nonce + `manage_options` only). The counters were 2-hour buckets, so the planned 30-day production window was never actually measurable. The Repair page keeps `admin_post_bcc_trust_sync_users`.
    - The 4 *live* admin-only AJAX handlers (`bcc_chain_refresh`, `bcc_collection_refresh`, `bcc_trust_debug_fraud`, `bcc_trust_debug_votes`) were never part of this cluster — they have confirmed inline-JS callers in admin pages.
  - **`gated_group_provision` / 3 events** (2026-05-26) — `bcc_gated_group_provision` cron sweep failure modes. Failed provisions are retried on the next tick (daily cadence); persistent activation = retry path is not catching up.
    - `peepso_absent` — PeepSoGroup class missing entirely; whole sweep short-circuits at [GatedGroupProvisioningService:42](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/GatedGroupProvisioningService.php#L42). Distinct from the per-writer `peepso_absence` subsystem — this surface is the sweep itself, not a writer call.
    - `no_admin_owner` — no administrator user exists to own auto-provisioned groups; whole sweep short-circuits at [GatedGroupProvisioningService:48](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/GatedGroupProvisioningService.php#L48). Rare; typically only after destructive ops on admin accounts.
    - `group_create_failed` — `new PeepSoGroup` returned a 0-id group OR its constructor threw. PER-COLLECTION event so the counter scales with the size of the failed batch; sustained activation = PeepSo Groups subsystem unhealthy even though the class loaded.

  - **`helius_dedup` / 3 events** (2026-05-26; +2 on 2026-07-20) — `replay_skipped`: Helius webhook replay-protection activations. Recorded inside [`HeliusWebhookEndpoint::handle`](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/REST/HeliusWebhookEndpoint.php) every time `HeliusSeenSignaturesRepository::markSeen` returns `false` (signature already seen). `ingest_failed_unmarked`: a delivery's batch ingest threw and its just-marked signatures were unmarked so Helius can redeliver (recovered, no loss). `unmark_failed`: same ingest failure but the unmark was incomplete — the batch is lost and its resend is refused as a replay (P1, manual replay needed). The dedup itself is **working** — the replay was correctly refused — but sustained nonzero activation is operationally interesting:
    - `replay_skipped` — signature was already processed; bumped alongside the existing `bcc_helius_signature_seen_total` wp_options counter (which drives the admin Helius tile). Distinct surface: the admin tile is for operators inspecting Helius volume; `/system/health` is the canonical degradation surface.
    - **Sustained activation** can be either legitimate (Helius double-sent — appears in their dashboard) or hostile (auth header stolen, attacker replaying known signatures against the endpoint). Operators discover the second case here.

  - **`cron_dispatch` / 1 event** (2026-05-26) — soft enqueue failures on the trust async surface. `wp_schedule_single_event` returning `false` (or AS returning 0) means the worker never fires. Most post-mutation paths recover via a reconciliation sweep (e.g. `DisputeScheduler::doReconcile`, the recurring graph/recalc/stats sweeps). The two events below are the surfaces where loss is **unrecoverable** without manual replay:
    - ~~`endorsement_fraud_analyzer`~~ — RETIRED 2026-11-24 (simontx1983/bcc-core#187). Its only writer, `EndorsementFraudAnalyzer::schedule`, was removed with the Endorse→Attestation cutover (bcc-trust b4a8c6ae), so the counter could never move. Found by bcc-trust's `DegradationMetricsCoreMapTest`.
    - `vote_job_dispatcher` — bcc-trust `VoteJobDispatcher` enqueue failure on EITHER arm: the wp-cron fallback (`wp_schedule_single_event` → `false`) OR the Action Scheduler arm (`enqueueWithLock` → `as_enqueue_async_action` returns 0, added 2026-07-10 / bcc-trust #75). Both strand the composite `bcc_trust_async_post_vote` job, so its sub-tasks (fraud analysis, trust graph, stats refresh) silently drop for that vote.
    - **Sustained nonzero activation** = `wp_options` is unhealthy on the hot mutation path. Treat as incident, not warning.
    - **NOT instrumented** here: `DisputeNotificationService::enqueueAsync` (covered by its existing reconciliation sweep + `Logger::error` in `DisputeController`). The AS arm's *enqueue* failure IS now instrumented (#75) — a `return`-0 creates no action row, so it is invisible in the AS admin UI, unlike an action that runs and then fails.

  - **`post_commit_task` / 1 event** (2026-07-10) — a post-commit trust-processing STEP threw during **execution** and was swallowed (logged, non-fatal). Distinct from `cron_dispatch` (that's the enqueue failing / worker never firing) — here the work ran but a step errored, so this is not a `wp_options` signal:
    - `vote_subtask_failed` — a post-vote fan-out sub-task (fraud / trust-graph / stats) threw in `VoteJobDispatcher::handlePostVote`. Trust-graph + stats recover via their recurring sweeps; fraud analysis has none, so its failure is the one that leaves a stale bonus.
    - (`dispute_backfill_failed` retired — Rank Phase 6, D-7: the §D5 panelist-accuracy backfill that recorded it was deleted, and bcc-core #45 removed it from the canonical map.)

  - **`nft_indexer` / 1 event** (2026-06-11) — `NftEthIndexerWorker` forward-progress stalls. The worker walks confirmed Transfer events over a clamped block range and advances `wp_bcc_chain_checkpoints` only over fully-read blocks. On a partial drain (the per-tick page budget is hit before the range empties) it **safe-advances** the checkpoint to `maxBlockSeen - 1`: Alchemy returns transfers in ascending `(blockNum, logIndex)` order, so every block strictly below the page-boundary block is fully covered. The next tick resumes at the boundary block; the re-read is loss-free because `NftHoldingsRepository::upsertMany` is `INSERT ... ON DUPLICATE KEY UPDATE` with `GREATEST()` on `last_seen_block` / `confirmed_at`. This guarantees monotonic progress whenever the read pages span ≥2 distinct blocks (the common case).
    - `dense_block_stall` — the PATHOLOGICAL edge at [NftEthIndexerWorker](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Workers/NftEthIndexerWorker.php): even the FIRST block of the range carried more transfers than the per-tick page budget (`MAX_PAGES_PER_TICK × ALCHEMY_MAX_COUNT`) can read, so `maxBlockSeen == rangeFrom` and `safeBlock < rangeFrom`. Safe-advance would skip an unread tail of that same block, so the worker holds the checkpoint (no data loss) and bumps this counter. Sustained activation = a chain is wedged on a dense block; an operator must raise the page budget / narrow `BLOCKS_PER_TICK` for that chain or investigate the contract. A single block with >5000 transfers of one tracked contract is near-impossible under block gas limits — a nonzero value is a real incident, not noise.

  - **`validator_messaging` / 5 events** (2026-07-23) — the validator-messaging
    surface in bcc-trust: deterministic operator resolution (UNCLAIMED /
    RESOLVED / AMBIGUOUS), the pre-claim message queue, and the
    first-activation backlog delivery worker.
    - `ambiguous_operator` — the claim resolver found MORE THAN ONE verified
      operator claim on a single validator page. The surface fails closed (no
      routing, no queue accept, generic "unavailable" to clients); this counter
      is how operators find out. Any occurrence is an incident: DB state the
      app-level claim exclusivity should make impossible.
    - `schedule_failed` — AsyncDispatcher enqueue of the backlog delivery job
      soft-failed at first activation. The recurring vmq sweep re-enqueues, so
      loss is recoverable; sustained activation = wp_options / Action Scheduler
      unhealthy on the claim path.
    - `delivery_failed_terminal` — a queued message exhausted MAX_ATTEMPTS and
      parked as `failed_terminal`. The message is durably held, not lost; needs
      manual `wp bcc-trust vmq` recovery. Any occurrence warrants investigation.
    - `lease_reaped` — the sweep returned an expired `processing` lease to
      `retryable` (a delivery worker died mid-row). Self-recovering; sustained
      activation = delivery workers being killed (timeout / OOM) mid-batch.
    - `delivery_context_unsupported` — the delivery worker ran in an execution
      context where PeepSo's Chat writer is not booted
      (`PeepSoMessageWriter::isReady()` is false), canonically **WP-CLI**, where
      PeepSo disables itself. The worker delivered nothing and touched NO row
      (no lease, zero attempts consumed), so the backlog stays recoverable by
      the HTTP Action Scheduler runner. Cooldown-throttled so a frequent CLI
      cron cannot flood. Sustained activation = something is running delivery
      via WP-CLI (`wp cron event run` / `wp action-scheduler run`); queue
      delivery MUST run through the HTTP WP-Cron / Action Scheduler context.

  - **`validator_relationships` / 14 events** (2026-11-24) — bcc-trust's
    validator owner and team relationship writers: `ValidatorRelationshipService`
    (staff link / revoke / cancel), the relationship log writer and its daily
    health check, `PageOwnershipAligner` (the PeepSo ownership move), the weekly
    claim re-verify sweep and the account-deletion purge. Every event means a
    change did not happen, or happened without part of its record. Expected
    steady state zero; bake before alerting, except `log_chain_broken`.
    - `unknown_verification_method` — the weekly re-verify met a claim whose
      verification method it does not know; skipped, never revoked.
    - `log_lock_unavailable` / `claim_lock_unavailable` — a change could not take
      its lock within 5 s and wrote nothing (a retryable 503).
    - `log_append_failed` — a standalone log row (a failed or expired staff
      step-up) was not written.
    - `followup_failed` — a step after a committed change (audit row, bells,
      bonus, read model, align schedule) failed; the change stands.
    - `page_owner_locked` / `page_owner_unknown` / `page_owner_misaligned` — the
      aligner did not move a page's ownership: its page lock was busy, the
      claims could not be read, or the author is someone no claim names
      (reported, never overwritten). The page stays on the retry list.
      The last two also count for the page's delegator group; its second
      look, 20 groups per run, finds the group again.
    - `align_backlog_full` — that retry list reached its cap.
    - `deletion_revoke_failed` — an account deletion purged claims it could not
      revoke through the audited path.
    - `log_chain_broken` — the daily verification found a break; every
      administrator is emailed. Any occurrence needs investigation.
    - `log_verify_incomplete` — the daily walk could not finish (a failed read
      or the row limit); nothing was proven broken.
    - `log_anchor_missing` — the log has rows but its anchor option is gone; the
      next append sets a new one.
    - `directory_owner_unreadable` (2026-12-02) — the staff validator directory
      met a page whose verified owner claim references a record that is gone
      or no longer matches its bindings. That page is listed without an owner
      (`owner_unreadable`) and its owner actions stay unavailable. A record to
      repair, counted per directory read.

  - **`cosmos_tx_proof` / 3 events** (2026-11-24) — bcc-trust's
    `CosmosTxInclusionFetcher`, A3 of the validator memo claim: was a Cosmos
    transaction included, per two independent public node operators per
    chain (`CosmosTxProofEndpoints`)? It proves inclusion only; key control is
    bcc-core's `CosmosTxVerifier`. Each event leaves the claim "not yet"
    (nothing is decided) or the warning email unsent. Expected steady state
    zero; a sustained count on one chain means an operator is serving bad
    data, so replace it in `CosmosTxProofEndpoints`.
    - `endpoint_disagreement` — the operators returned different bytes,
      height, result code or block time for the same hash.
    - `network_mismatch` — a proof node's `/status`, or a block header it
      served, named a network other than the one BCC pins for the chain.
    - `contact_disagreement` — the operators returned different
      `security_contact` values for a validator; no warning email is sent
      and staff are flagged.

  - **`collection_persist` / 3 events** (2026-11-10) — collection-row write
    loss on the single writer, `CollectionPersistBatch::persist()`. bcc-trust
    #219 made the losses COUNTABLE and logged them; #221 is what turns a log
    line into a health signal, because nothing aggregates `bcc-logs/` and the
    Golden Paths surface stayed green while writes were being dropped.
    ⚠ There are exactly **TWO** call sites, not three: `WalletSeedService`
    (wallet seeding, `:140`) and `ChainRefreshService` (the chain-refresh
    cron, `:1112`). #221's issue text also named a "Plugin.php gallery
    refresh" caller — measured on bcc-trust `main`, no such caller exists.
    - `write_failed` — any `failed > 0` in a batch. The other rows in that
      batch did land, so this is PARTIAL loss, not a dead path. A failed row
      never gets its `expires_at` advanced, so the refresh cron re-selects
      it; sustained activation means the retry is not catching up.
    - `batch_total_failure` — `failed === total` with `total > 0`: the wallet
      made NO progress at all. Deliberately separate from `write_failed`
      because "some rows lost" and "nothing written" want different
      responses — the second usually means the table or the connection is
      the problem rather than the data.
    - `watermark_withheld` — ⚠⚠ **declared in the canonical map, NOT WIRED,**
      and recorded here as declared-only rather than attached to a site it
      does not describe. It was specified as "the gallery refresh declined to
      advance `markHoldingsRefreshed()` after a failed batch". No such path
      exists: the only withholding of `markHoldingsRefreshed()` is
      `HoldingsService:1039`, on an INCOMPLETE PROVIDER WALK, which is a
      holdings-read concern and never sees a persist batch. So this event's
      count is taxonomy, and a zero for it is vacuous until it has a writer.
    ⚠ **Bake before alerting.** The expected steady state is zero, but zero
    has never been OBSERVED here over a real window, and this codebase has
    been burned by thresholding a metric whose normal range was never seen.

  **Pending wirings** (subsequent batches): none currently outstanding.
  All previously-pending subsystems shipped 2026-05-26
  (`cron_dispatch` / `helius_dedup` / `gated_group_provision`).

- **Push-event-specific observability** — `BCC\Trust\Core\Support\PushMetrics`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/PushMetrics.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Support/PushMetrics.php)).
  `(outcome, event_type)` × UTC-hour buckets with fixed outcome set: `attempt` / `success` / `tombstone` / `failure`. Reads from `NotificationPrefs::PUSH_TYPES`. **Push-domain-specific by design** — push delivery has unique outcome shapes (a 410 Gone is qualitatively different from a 5xx) that don't generalize. Lives in bcc-trust because push is bcc-trust-owned; cross-plugin observability uses `DegradationMetrics` instead.

- **System-health snapshot extension seam** — `apply_filters('bcc_system_health', [])`
  ([app/public/wp-content/plugins/bcc-core/bcc-core.php](../app/public/wp-content/plugins/bcc-core/bcc-core.php) line 373; producer).
  The single canonical filter for runtime health surfacing. Plugins extend by `add_filter('bcc_system_health', ...)` returning their subsystem's health block. **Do not invent parallel /health endpoints.**

  **Currently registered contributors** (Phase 3 observability initiative, 2026-05-09):

  | Plugin | Block key | Source | Surfaces |
  |---|---|---|---|
  | bcc-core | `throttle` | `Throttle::health()` | `rate_limiter_ready`, `backend` (trust_engine / object_cache / none), `degraded`, `last_success_ts` |
  | bcc-core | `degradation_metrics` | `DegradationMetrics::healthSnapshot()` | `any_active` triage flag + per-subsystem current/previous-hour counts. Currently wired subsystems: `throttle`, `null_trust_read`, the 10 `null_*` NullService activations, `peepso_absence` (23 events), `search_lkg`, `search_trust` (1 event — `enrichment_unavailable`; search served without trust enrichment, tagged `system_degraded`, never cached as LKG), `read_model_fallback`, `audit_log_swallow` (4 events — 2 read-path + 2 write-path as of 2026-09-01), `account_security_mail` (10 events — AccountSecurityMailer wp_mail failures on credential / wallet change / sessions-revoked-all / password-reset-request side-channel emails, and since 2026-12-03 the email to a Solana validator page's node-key owner whom the validator's owner key replaced (`validator_owner_replaced_send_failed`), and since 2026-12-17 the notice that a GitHub, X or Google account was added as a way to sign in (`sign_in_method_added_send_failed`); validator-team owner notifications add `validator_team_changed_send_failed` (core#210 / trust#990); treat sustained activation as P1), `cron_dispatch` (1 event — `vote_job_dispatcher` soft enqueue failure on the unrecoverable trust async surface; `endorsement_fraud_analyzer` retired 2026-11-24 (simontx1983/bcc-core#187): its only writer, the endorsement fraud-analysis enqueue, was removed with the Endorse→Attestation cutover, so the counter could never move; sustained activation = wp_options sick, treat as incident), `post_commit_task` (1 event — `vote_subtask_failed`; swallowed post-commit trust-task *execution* failures, NOT wp_options signals; `dispute_backfill_failed` retired with the §D5 backfill, Rank Phase 6), `helius_dedup` (3 events — `replay_skipped`; Helius webhook signature already seen; sustained activation = double-send or replay attempt. `ingest_failed_unmarked`; a delivery's batch ingest threw and its signatures were unmarked so Helius can redeliver — recovered, no loss. `unmark_failed`; same ingest failure but the unmark was incomplete, so the batch is lost and its resend is refused — P1, manual replay needed), `gated_group_provision` (3 events — `peepso_absent` / `no_admin_owner` / `group_create_failed`; daily cron sweep retry-not-catching-up signal), `contribution_recovery` (1 event — `user_eval_failed`; daily trust-recovery sweep per-user failure), `rank_scoring` (4 events — `tier_snapshot_failed`; the daily tier-day snapshot sweep threw, so the §13.1 trust-window history develops gaps — fail-safe strict (a gap can only delay a promotion, never grant one) but sustained activation means promotions resolve conservatively. `login_write_failed`; a RankLoginListener login-day write threw, so that member's login day may be missing from the time-credit / inactivity clocks. `evidence_ingest_failed`; a Phase 4 rank_events ledger subscriber threw, so that evidence event is missing from the member's ledger — fail-safe strict, sustained activation means silent under-recording. `poll_close_failed`; the hourly Phase 6 meaningful-vote poll-close sweep threw, so due polls stop closing and disputes stall open in `reviewing` — fail-safe strict (no outcome is ever applied early), recovers when the sweep next succeeds), `collection_persist` (3 events — `write_failed`; a `CollectionPersistBatch::persist()` batch lost at least one collection row, so the loss is partial and the row stays eligible for the refresh cron. `batch_total_failure`; `failed === total`, the wallet made no progress at all — usually the table or the connection rather than the data. `watermark_withheld`; ⚠ DECLARED BUT NOT WIRED — the path it names does not exist, see the Observability note above), `moderation_hidden_ids` (5 events — bcc-trust `HiddenActivityRepository` (F-98/F-77), the moderation-hidden list every feed excludes; reads FAIL CLOSED. `exists_read_failed`; a single-row check errored and was answered "hidden". `list_read_failed`; the full-list read errored, never cached. `served_last_good`; the persisted last-known-good list was served, and the paired error log carries `last_good_age_seconds`. `no_last_good`; a failed read with no last-good list, so the request fails rather than show hidden posts. `ceiling_reached`; more than the 50,000-row read ceiling, so the oldest beyond it are NOT excluded. Expected steady state zero, not yet baked), `caution_list` (5 events — bcc-trust's fail-closed reader of the §O4.1 caution/risky shadow-limit list (F-454), which every per-viewer feed, the permalink, the anonymous hot feed and member suggestions EXCLUDE; the same last-good pattern as `moderation_hidden_ids`. `list_read_failed`; the list read errored, never answered as []. `served_last_good`; the persisted last-known-good list, within its 24 h bound, was served, and the paired error log carries its age. `last_good_expired`; a failed read whose last-good list is past the bound, so it counts as no list and the request answers 503. `no_last_good`; a failed read with no last-good list, so the request answers 503 and the hot feed writes no cache. `ceiling_reached`; more caution/risky members than the reader's row ceiling, so the list as read may be missing some of them. Expected steady state zero; it alerts at DegradationAlerter's shared threshold, which is intended), `caution_list_risky_ceiling` (1 event — `risky_fills_ceiling`; the escalation of `caution_list`'s `ceiling_reached`: the list is read risky first, and the risky members alone fill the reader's ceiling. Its own subsystem because alert severity is per subsystem: bcc-trust adds it to the P1 set through the `bcc_degradation_p1_subsystems` filter, while `caution_list` stays P2. Expected steady state zero; F-454), `auth_throttle` (4 events — bcc-trust `AuthSupport::allowIdentityAttempt()` (F-123/F-131), the 300/min route-wide ceilings on the server-side-called sign-in routes. `wallet_login_ceiling`; the `/auth/wallet-login` ceiling tripped. `oauth_login_ceiling`; the `/auth/oauth` ceiling tripped. Either means every identity on that route is refused for the rest of the minute — a flood, or the ceiling set too low. Then bcc-trust's `POST /auth/login` captcha step-up (`LoginStepUp` / `TurnstileVerifier`). `login_failure_spike`; a failed sign-in while more than 50 have failed site-wide in 5 min, which turns the step-up on for everyone, counted per failure so a real wave reaches `DegradationAlerter`. `turnstile_unavailable`; Turnstile siteverify unreachable, non-200, malformed, or rejecting the secret, so the step-up failed open to the login limits. Expected steady state zero for all four), `password_breach_check` (1 event — bcc-trust `BreachedPasswordCheck` (#712), the leaked-password refusal at sign-up, reset and password change. `unavailable`; the Pwned Passwords range lookup failed (a transport error, non-200, empty body or exception), so the password was accepted unchecked, because the check fails open by design. Expected steady state zero; sustained counts mean breached passwords are getting through), `meta_cache` (2 events — bcc-core `MetaCacheGuard` (F-459), the post/user meta cache guard. A post- or user-meta read is VERIFIED before its result is cached, through `ProbesReads`; when the read cannot be trusted, NOTHING is cached, so the next request reads again instead of being served a remembered answer. On a healthy database there is no behaviour change. `post_meta_read`; a post-meta cache read could not be trusted. `user_meta_read`; the same for user meta. ⚠ CONTAINMENT, NOT CLOSURE: the request the failure happened in still reads the meta as absent — what this removes is the PERSISTENCE. Gates that must refuse consume `MetaReadHealth`, F-460 / F-461. Expected steady state zero), `page_privacy` (1 event — bcc-trust `PageAccess::refuseOverCap()` (F-528). `member_list_over_cap`; a member's Reviews or Disputes list, read by anyone else, covers more than `PageAccess::HIDDEN_LIST_CAP` secret pages, so it was refused with 503 rather than checked page by page. Since F-571 (v1.242) also a batch of member cards whose members together cover more than the cap; their reviews and disputes counts then show 0 instead. ⚠ Persistent for that member while they stay over the cap, so any count means real tabs cannot be read; the paired error log names the member. Expected steady state zero), `auth_token` (1 event — bcc-trust `JwtToken`'s token revocation writes. `revoke_write_failed`; a revocation write did not land: the revoke-all version bump (a password or email change, sign out everywhere, a suspension), a sign-out's denylist entry, or a refresh's retired-list entry. The caller answers 503 or logs it and claims nothing. Expected steady state zero; any activation is worth a look), `suspension_check` (1 event — bcc-trust's `SuspendedWriteGate`. `write_refused_unknown`; it could not be read whether the member is suspended or banned, so the write was answered 503 "try again". Counted once per request. Expected steady state zero; a count that stays up means members cannot write), `validator_index` (1 event — bcc-trust's validator index run, F-550. `solana_shared_identity`; a Solana identity named more than one vote account in `getVoteAccounts`, so no new row takes a vote account from it, while a stored one stays. Counted once per identity per run; expected rare), `cosmos_tx_proof` (3 events — bcc-trust `CosmosTxInclusionFetcher`, the validator memo claim's check that a Cosmos transaction was included, asked of two independent public node operators per chain. `endpoint_disagreement` (the operators returned different bytes, height, result code or block time for one hash), `network_mismatch` (a proof node, or a block header it served, named a network other than the pinned one) and `contact_disagreement` (the operators returned different `security_contact` values, so no warning email is sent and staff are flagged). Each leaves the claim "not yet" or the email unsent. Expected steady state zero), `validator_relationships` (14 events — bcc-trust's validator owner and team relationship writers: the staff link / revoke / cancel service, the relationship log writer and its daily health check, the page ownership aligner, the weekly re-verify sweep and the account-deletion purge. `unknown_verification_method`; `log_lock_unavailable` and `claim_lock_unavailable` (no lock within 5 s, nothing written); `log_append_failed`; `followup_failed` (a post-commit step failed, the change stands); `page_owner_locked`, `page_owner_unknown` and `page_owner_misaligned` (the aligner did not move a page's ownership; an author no claim names is never overwritten); `align_backlog_full`; `deletion_revoke_failed`; `log_chain_broken` (the daily verification found a break, every administrator is emailed); `log_verify_incomplete`; `log_anchor_missing`; `directory_owner_unreadable` (the staff validator directory listed a page whose owner record is inconsistent, without an owner). Expected steady state zero; bake before alerting, except `log_chain_broken`), `validator_memo_claim` (2 events — bcc-core `ValidatorMemoChallenge::issue()`, the validator memo claim's challenges (design A2). `crowded_valoper`; a challenge was issued while 5 or more members hold live challenges on the same validator, which looks like a phishing campaign against that operator: the paired warning names the validator, flag for staff. `valoper_backstop`; a new member was refused because 50 challenges are already live on one validator, the denial-of-service backstop. Expected steady state zero for both), `wallet_challenge` (1 event — bcc-core `ChallengeRepository::transactionState()`, the SAVEPOINT / RELEASE probe that `consume()` and `consumeInTransaction()` ask before they run. `tx_probe_unknown`; the probe could not tell whether a transaction is open (any error other than 1305, read by number), so the consume was refused. Expected steady state zero; a sustained count means wallet sign-in and linking are failing, a P1), `db_transaction` (3 events — for bcc-trust's transaction guard (F-599 P3/P4; registered ahead of it): code that starts its own transaction, or must run inside one, will ask the connection first through bcc-core `DB\TransactionState::current()`. `probe_unknown`; the probe could not tell whether a transaction is open, so the write was refused. `nested_start_refused`; code that starts its own transaction was called while one was already open, and refused. `required_missing`; code that must run inside a transaction was called outside one, and refused. The paired error log names the site. Expected steady state zero for all three; F-599), `solana_vote_authority` (2 events — bcc-trust `SolanaVoteAuthorityFetcher`, the Solana owner-key claim (F-591): who controls a validator's vote account (its withdraw authority), asked of two independent RPC endpoints. `disagreement`; the endpoints gave different answers for one vote account, so nothing was decided: the claim is "not now" and the weekly re-verify skips the claim as unknown. `owner_key_changed`; the weekly re-verify found both endpoints agreeing on a withdraw authority other than the wallet that proved an owner-key claim: in enforce mode the claim is ended, the relationship log records the reason and the member is told; in report mode it is audited. Any count needs a look. Bake before alerting: `DegradationAlerter` sums both events against its one shared threshold, so a single `owner_key_changed` raises no alert by itself), `member_erasure` (1 event — bcc-trust's job that removes what a deleted account left behind: `stuck`, counted once per run while an erasure keeps failing or is overdue, so a lasting problem crosses the alert threshold within minutes and a single failed try does not. Registered ahead of the job; expected steady state zero; E-59). The canonical-subsystem map lives in bcc-core/bcc-core.php — new subsystems wired into `DegradationMetrics::record()` should add their `(subsystem, events)` tuple there. |
  | bcc-search | `search` | bcc-search/bcc-search.php | `ft_index_installed` flag + `persistent_cache` prerequisite |
  | bcc-trust | `trust_engine` | `Plugin.php:1743` | `recalc_queue_depth`, `read_model_drift`, `read_model_coverage` |
  | bcc-trust | `cron_status` | `Plugin.php:1743` | per-canonical-cron `next_run_ts` + `in_seconds`. `null` means "not currently scheduled" — alarm signal that a hook fell out of the activation registry. Covers: `bcc_disputes_reconcile_orphans`, `bcc_gated_group_provision`, `bcc_gated_group_reconcile_sweep`, `bcc_nft_eth_indexer_tick`, `bcc_nft_enrichment_tick`, `bcc_helius_dedupe_sweep`, `bcc_trust_daily_graph_update`, `bcc_trust_process_recalculations`. |
  | bcc-trust onchain | `solana_vote_accounts` | `SolanaVoteGate::contributeHealth` | Solana validators with an open case (waiting, suspected, held), how many could not be compared for more than 10 days, how many listed entries are held back under another validator's former address, how many credit histories the last complete run could not read, and since when the brake is on. Numbers only |
  | bcc-trust onchain | `nft_indexer` | `NftIndexerHealthSnapshot::contribute` | NFT indexer state, last successful run, breaker state |

  **Adding a new contributor**: `add_filter('bcc_system_health', function (array $health): array { $health['my_subsystem'] = [...]; return $health; })`. Add the subsystem's row to the table above when the contribution lands. Use a top-level key unique to your subsystem; nested blocks within a key are fine.

The two-counter-class split is intentional and not a §V.17–§V.21 violation — `PushMetrics` and `DegradationMetrics` operate at different layers (push-event taxonomy vs cross-plugin subsystem fallback) and recording into one would not satisfy the other's consumer (admin "Push delivery stats" tab vs unified health envelope).

## WordPress admin presentation

[VERIFIED] Shared administration refresh implemented on main in core#209
and trust#987, at the owner's 2026-12-10 request
([DECISIONS.md P21](ai/DECISIONS.md)). The refresh reuses the existing Paper
brand and retains the wp-admin / Next.js admin split
([ARCHITECTURE.md](ai/ARCHITECTURE.md#39-admin-two-surfaces-locked-2026-05-27)).

- **One owner for the shell and workspace**: `BCC\Core\Admin\AdminTheme`
  (`bcc-core:src/Admin/AdminTheme.php`) scopes shared styling, renders the
  workspace header and registers the Dashboard launchpad. The canonical
  Paper tokens and semantic panel, field, help and table styles live in
  `bcc-core:assets/css/bcc-admin.css`.
- **Navigation comes from WordPress**: `AdminTheme::navigation` reads the
  final registered menu and submenu arrays, applying the existing
  capability checks and `BCC\Core\Admin\AdminMenu::isHidden`. Reuse this
  list for workspace links, tool search and the launchpad; do not maintain
  a parallel list of tool slugs or weaken the destination's access checks.
- **Separate shell and content scopes**: `AdminTheme::bodyClass` adds
  `bcc-admin-shell` for WordPress chrome, `bcc-admin` for BCC pages and
  `bcc-admin-native` only for explicitly allowed native screens. A plugin
  page, editor or media dialog does not inherit native content styling.
- **Progressive presentation only**: ordinary links, forms and explicit
  table regions work without JavaScript. `bcc-core:assets/js/bcc-admin.js`
  filters the existing approved tool links and enhances overflowing tables
  with keyboard access and a scroll hint. These controls do not fetch
  data, decide permissions or change form targets.
- **Reuse across plugins**: existing status markup stays with
  `BCC\Core\Admin\AdminUi`; Trust's `AdminUiCompat` delegates to it.
  `bcc-trust:assets/css/admin-dashboard.css` adapts existing Trust screens
  to the shared tokens and semantic classes instead of defining a second
  palette or component system. Keep configuration, validation and action
  decisions in their existing server-side owners.

## Operational patterns

- **Headless WordPress URL routing** → `BCC\Core\Support\HeadlessOrigin`
  ([src/Support/HeadlessOrigin.php](../app/public/wp-content/plugins/bcc-core/src/Support/HeadlessOrigin.php)).
  `toWordPress()` is the canonical origin rebase for REST and PeepSo media.
  `routePeepSoHealthCheck()` handles only PeepSo's exact AJAX self-test GET,
  using the full configured WordPress base path and preserving the HTTP
  response or error. Its nested request verifies TLS and does not redirect.
- **Production-cron staleness detection** (admin notice + degraded
  banner when `DISABLE_WP_CRON` **is** set AND a critical hook is
  overdue) →
  `BCC\Trust\Core\Services\CronService::systemRequirementsNotice`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CronService.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/CronService.php)).
  Mirrored at [`bcc-trust.php#L2705-L2725`](../app/public/wp-content/plugins/bcc-trust/bcc-trust.php#L2705)
  and [`DisputeScheduler.php#L667-L683`](../app/public/wp-content/plugins/bcc-trust/app/Domain/Disputes/Services/DisputeScheduler.php#L667).
  Pattern: detect `DISABLE_WP_CRON`, check `wp_next_scheduled($hook)
  < time() - $threshold`, render notice with `*/N * * * * curl -s
  {site_url}/wp-cron.php?doing_wp_cron >/dev/null 2>&1`. Threshold
  matches the criticality of the cron (5 min for chain indexing,
  15 min for score recalc, 24 h for daily refresh).
- **System-health endpoint** (cron disabled flag + per-subsystem
  health surfaced to a single response) →
  `bcc-core/bcc-core.php` lines 385–402
  ([app/public/wp-content/plugins/bcc-core/bcc-core.php](../app/public/wp-content/plugins/bcc-core/bcc-core.php#L385-L402)).
  New subsystems extend the response object — do not invent
  parallel health endpoints.
- **Is a transaction open on this connection?** →
  `BCC\Core\DB\TransactionState::current()` (bcc-core
  `src/DB/TransactionState.php`), answering `INSIDE` / `OUTSIDE` /
  `UNKNOWN` from a SAVEPOINT / RELEASE SAVEPOINT probe that works the
  same on MySQL 8 and MariaDB. Code that starts its own transaction
  starts only on `OUTSIDE`; code that must run inside one proceeds only
  on `INSIDE`; `UNKNOWN` is refused by both. Ask the connection, not a
  PHP counter: a transaction opened anywhere else is invisible to a
  counter. Not `INFORMATION_SCHEMA.INNODB_TRX` (cached on MySQL 8, and a
  transaction is not listed until it first touches InnoDB) and not
  `@@in_transaction` (MariaDB only). The probe records no metric; each
  caller records its own (`wallet_challenge`, `db_transaction`).
  `Wallet\ChallengeRepository::transactionState()` asks it for the
  wallet challenge; bcc-trust's direct transactions and
  transaction-required repository methods will ask it (F-599 P3/P4).

## Moderation recovery affordances (durable architectural principle)

> **Undo is a moderation recovery affordance, not a historical
> correctness mechanism.**

That one sentence is load-bearing. It explains every constraint of
the moderation-undo design:

- **Short TTL (~30 s)** — the window is for fat-fingered misclicks,
  not for "I changed my mind yesterday". Anything longer pretends to
  be a rollback system without being one.
- **No state snapshots** — capturing pre-mutation state would imply
  the system can return to it, which it cannot if downstream
  consumers have already read the post-mutation state.
- **No event-replay engine** — the platform does not have temporal
  semantics, and adding them for an undo affordance is the largest
  possible scope blowout for the smallest possible UX win.
- **Stale-state validation is mandatory** — before reversing, the
  server compares current state to the expected post-action state.
  Divergence (another moderator acted; cache flipped; race won by
  someone else) → refuse with `bcc_undo_stale_state`. Reversing
  without this check turns recovery into race-condition stomping.
- **Some actions never support undo** — the test is *"have downstream
  systems already consumed the effect?"*. If yes (trust-score deltas,
  fraud-fingerprint snapshots, dispute verdicts, on-chain writes,
  reputation history, permission caches), the operation only
  *appears* reversible. The inverse action would produce a different
  downstream state, not the prior one. These are permanently outside
  the undo affordance regardless of how minor the action looks.
- **Audit-log durability matters more than rollback perfection** —
  every forward AND reversal lands in `bcc_trust_audit_log`. A loud,
  traceable, slightly-imperfect record beats a clever silent one
  every time.
- **Fail closed under uncertainty** — missing transient, expired
  token, mismatched current state, conflicting concurrent moderation
  → all reject. Failing closed is the correct moderation posture.

Concrete V1 implementation (admin queue: hide / dismiss / restore):
server-issued single-use 30 s transient tokens; explicit inverse
action on undo; one toast at a time on the frontend (replaces, never
stacks); no persistence across page reloads. See
`bcc-trust/app/Domain/Core/Services/ModerationQueueService.php::resolve / ::undo`
and `bcc-frontend/src/components/admin/UndoToast.tsx`.

Explicitly forbidden later evolutions:
- generalised `/admin/undo` endpoint
- undo stack / multi-step recovery
- token persistence across reloads
- automatic retry workers on stale-state rejections
- snapshot or event-sourcing tables
- exposing undo for suspend / unsuspend / score / fraud / dispute /
  on-chain actions

Pressure to grow this surface WILL appear. Resist unless the
moderation model itself fundamentally changes (e.g. a real time-travel
debug surface for incident review). The current model is a recovery
affordance — it is not, and must not become, a generalised rollback
framework.

## Destructive mutation hardening (pattern)

Every destructive Next.js REST mutation (POST / PATCH / DELETE that
changes state) must satisfy four invariants. The set was derived
empirically on 2026-05-13 across the Tier 1A–1D sweep
(commits `08be805` / `1feff92` / `eed5d4f` / `6c78b87` / `25b54d9`
on `bcc-trust` main) plus the observability close-out
(`8106e55` / `f8110eb`) and frontend copy fix (`13deb24`).

**1. Audit-log only on real state transitions.** Call
`BCC\Trust\Core\Security\AuditLogger::log($action, $targetId, $meta,
$targetType, $userId)` AFTER the underlying write commits, but
gate the call on whether the write actually changed state. Idempotent
re-attempts, no-op duplicates, and "writer returned `true` but the
row already existed" cases must not generate audit rows — they
inflate the trail with non-events and pollute admin forensic
queries.

- If the writer's return value distinguishes inserted-vs-no-op
  (e.g. `PeepSoBlockWriter::block` returns `'created' | 'existing' |
  'invalid' | 'error'`), gate on it.
- If the writer collapses both cases to `true` (e.g.
  `PeepSoGroupWriter::join` / `::leave` per its docblock at
  `bcc-core/src/PeepSo/PeepSoGroupWriter.php:46–50` and `:97–104`),
  **pre-check the prior state** via the relevant repository (e.g.
  `PeepSoGroupRepository::getMembershipStatus`) and audit only on
  the transition direction.
- If the operation is gated by a domain `JoinResult` / equivalent
  value object that returns `success=true` for both "did the work"
  AND "would have been a no-op" cases (`JoinResult::CODE_OK` vs
  `JoinResult::CODE_ALREADY_MEMBER` in
  `bcc-trust/app/Domain/Onchain/ValueObjects/JoinResult.php`), gate
  on the specific transition code.

**2. Throttle BEFORE any credential gate.** Call
`BCC\Core\Security\Throttle::allow($action . ':' . $userId, $limit, 60)`
**immediately** after the `get_current_user_id()` zero-check and
**before** any further work — including any current-password check.
The credential gate itself is brute-force-vulnerable without an
upstream rate limit: a session-hijacked attacker could attempt
`verifyCurrentPassword` at machine speed.

Standard buckets (per-user, 60s window):

| Class of operation | `$limit` |
|---|---|
| Common mutation (block, group join/leave, plain settings update) | 10–20 |
| Credential-gated (account email / password change) | 5 |
| Irreversible (account delete) | 3 |

Pattern is established at
`WalletController::rest_unlink_wallet`, `WalletAuthController::walletLink`,
and across all 10 endpoints touched in commit `6c78b87`.

**3. Storage idempotency is the canonical replay defense.** Prefer
storage-layer UNIQUE keys + pre-checks (`WalletRepository::exists`,
`hasUserFlagged`, `hasActiveDisputeForVote`, etc.) that return 409
on duplicate state, OR writer return values that surface
`'existing' | 'created'`. The vote pipeline is the exception that
needs `X-Idempotency-Key` because it carries a time-bounded fraud
signal + an async fan-out; everything else relies on storage
guarantees. Do not add per-route Idempotency-Key handling without
a clear reason that storage-layer guarantees can't satisfy.

**Documented gap: texts a member sends.** Posts, comments and messages are
PeepSo's rows, and the same text sent twice on purpose is allowed, so no
UNIQUE key can tell a repeat from a second text. The canonical answer is
`BCC\Trust\Core\Support\SendOnce` (bcc-trust): the client marks each press
with a `send_id`, and a repeat gets the first answer. A new route that stores
a member's text joins `SendOnce::ROUTES`; it does not get a mechanism of its
own.

**4. Retention has two steps, both in `CronService::dailyCleanup`.**
- After 90 days a row moves from bcc_trust_activity to
  bcc_trust_activity_archive:
  `AuditLogRepository::archiveBatch(5000)`, through
  `UserLifecycleService::archiveActivity`.
- After 12 months (`BCC_TRUST_CLEANUP_ACTIVITY_MONTHS`), counted from
  its own `created_at`, `AuditLogRepository::applyRetention()` deals
  with it in both tables. Records of staff actions, page owners, votes
  and disputes stay, with `ip_address` set to NULL. Every other row is
  deleted for good. Bounded batches; `null` and an error line when a
  statement failed. Where the Privacy page names this number, change
  the two together.

**A new audit action needs a decision: kept or deleted.** Staff actions
start with `admin_` and are kept. Any other action goes either into
`AuditLogRepository::KEPT_ACTIONS` or onto the list of deleted ones in
`AuditLogRetentionListTest`, which fails until it is on one of them. An
action on no list is deleted.

**Never add a DELETE with a limit shorter than the archive's 90 days** —
it would preempt the archive INSERT and the archive table would
silently stay empty (see commit `eed5d4f`'s message for the historical
regression).

### Observability hook

The §VIII.30 swallow inside `AuditLogger::log()` itself emits
`DegradationMetrics::record('audit_log_swallow', 'log_write_failed')`
when its insert returns false. Sustained activation on the
`/system/health` surface = the audit subsystem is dropping rows on
the write path; investigate DB connectivity, table existence, or
write contention before forensic queries surface the gap on incident
review.

### Side-channel security email (credential + identity-bearing changes only)

A fifth invariant applies to a narrower set of routes: any mutation
that changes a credential OR an identity-bearing artifact (email,
password, account deletion, wallet link / unlink) must send a
plain-text security email out-of-band, regardless of whether
in-app or push notifications also fire.

The threat model: an attacker with a live session can suppress
in-app + push signals because they read the same auth context.
The user's email inbox is a separate trust anchor.

Helper:
[`BCC\Trust\Core\Services\AccountSecurityMailer`](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Services/AccountSecurityMailer.php)
exposes five static methods (`emailChanged`, `passwordChanged`,
`accountDeleted`, `walletLinked`, `walletUnlinked`). Call AFTER
the audit-log row lands. Constraints (load-bearing):

- **Never throws.** Caller's mutation has committed.
- **Never retries.** Security emails are time-sensitive; a delayed
  retry from a sweep cron creates a worse confusion than no
  email at all.
- **Plain text only.** No HTML rendering surface.
- **No secrets in body.** No password, no full wallet address.
  Truncate wallets first-6/last-4; mask new email when echoed in
  the old-address canary.
- **Email-change special case.** Send to BOTH old and new
  addresses (independent sends).
- **Account deletion special case.** Capture email + display_name
  BEFORE `wp_delete_user` — caller passes them to the mailer
  explicitly, since by the time the mailer runs `get_userdata`
  returns false.

Failures record
`DegradationMetrics::record('account_security_mail', <event>)` per
the taxonomy registered in bcc-core/bcc-core.php. Sustained
activation here = P1 alert, not warning: the user who was supposed
to receive the canary did not, and the audit_log row is the only
remaining trail.

### What the recipe does NOT cover

- Reads / GET endpoints — those don't change state, so audit + rate
  limit + retention are not required.
- Bulk-admin actions surfaced through wp-admin (separate hardening
  track; see `Admin/ModerationService` patterns).
- The frontend's per-surface `bcc_rate_limited` copy — that's UX
  polish on top of the backend hardening. Components that already
  have a `code → copy` map gain a `bcc_rate_limited` key when their
  route picks up a Throttle (commit `13deb24` is the
  AccountSection example). Other components fall back to
  `err.message` ("Too many requests.") — usable, not broken.

### Explicitly forbidden additions

- Per-route Idempotency-Key handling without a documented
  storage-guarantee gap. For a member's texts use `SendOnce::ROUTES`.
- New rate-limit primitives. `BCC\Core\Security\Throttle::allow` is
  the canonical gate.
- A third audit-log purge beside `archiveBatch` and `applyRetention`.
- Auditing every read path. Audit is for **state transitions**, not
  request volume.

## Confirmation-gated chain indexing (V2 Phase 1)

- **Read facade** — `HoldingsService::getForUser` /
  `HoldingsService::ownsAny` keep V1 signatures; persistent-first
  read with transient fallback is internal. Never expose the
  persistent table to a service that bypasses the facade.
- **Resilience** — reuse `Onchain\Support\OnchainCircuitBreaker`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Support/OnchainCircuitBreaker.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Support/OnchainCircuitBreaker.php))
  per chain — do not invent per-indexer breakers. (Renamed from
  `CircuitBreaker` in V-04 to disambiguate from the generic
  `BCC\Trust\Core\Support\CircuitBreaker`.)
  [VERIFIED — trust#997, merged at Trust `99bfdffb`] Reuse the existing
  `FetcherInterface::last_fetch_error()` seam for validator-list diagnostics.
  Cosmos stores the complete-list rows and bounded diagnostic in the same
  process-cache entry, preserving its no-second-walk failure policy. Optional
  enrichment does not overwrite the index diagnostic; malformed or incomplete
  pages remain excluded, and a successful complete list (including empty)
  carries no error. NEAR shares a process-local network-validator snapshot
  across individual enrichment instances, keyed by chain and configured
  endpoint, retaining bounded errors without repeated enrichment requests.
  Every NEAR full-list call remains fresh; real observations replace the
  snapshot and alone settle provider receipts. Reuse the existing retry and
  breaker policy; neither change adds provider fallback or endpoint changes.
- **Alchemy CU budgeting** — `alchemy_getAssetTransfers` = 120 CU
  flat (verified May 2026). Track per-chain CU/day in
  `wp_bcc_chain_checkpoints.cu_used_today`; circuit-break at
  `BCC_ETH_DAILY_RPC_BUDGET` (default 50 000 CU/day).
- **Helius webhook auth** — Helius does NOT use HMAC. Customer-set
  `Authorization` header is echoed back per delivery; verify with
  `hash_equals($_SERVER['HTTP_AUTHORIZATION'], BCC_HELIUS_WEBHOOK_SECRET)`.
  Replay protection via `tx_signature` LRU dedupe, not timestamp
  drift (no in-payload timestamp to verify).
- **Helius address ceiling** — single shared webhook handles up to
  100 000 addresses. Manage inclusion via `PATCH /v0/webhooks/:id`
  + `helius_managed BOOLEAN` on `wp_bcc_wallet_links`. Do not
  provision per-wallet webhooks.
- **`metadata_status` filter rule (structural)** — `NftHoldingsRepository`
  splits the API: visible reads (`findVisibleForWallet`,
  `countVisibleByContract`, `walletHasAnyForChain`) hard-code
  `metadata_status IN (0, 1)`. Admin/recovery reads
  (`findAllIncludingSpam`, `findByStatus`) are separate methods.
  There is no `?$includeSpam` flag to forget. Bypassing the split
  in a public read path is a P1 bug.

### V2 NFT Scaling Phase 2 — Cosmos CW-721 (read-time, 2026-05-07)

The Cosmos NFT path is INTENTIONALLY ASYMMETRIC with the ETH/SOL
continuous-indexed persistence model. No public WebSocket / event-
stream feed exists for any Cosmos chain in our scope, so the Phase
1a/1b architecture doesn't translate. Cosmos runs read-time +
transient (24h TTL) — same UX as V1 ETH/SOL pre-Phase-1. Asymmetric
internals, symmetric public API: `HoldingsService::getForUser` /
`ownsAny` consumers don't see the difference. **Don't try to force
symmetry by building a Cosmos persistence layer prematurely.**

Active NFT-chain set (CW-721 contracts deployed + public CosmWasm
exposed): **Cosmos Hub, Injective, Kujira, Dungeon**. Other Cosmos
chains seeded for validator/delegation paths but excluded from NFT
work — curated-only posture self-cleans them (no `is_verified`
collections → zero LCD calls per refresh).

Stargaze note (2026-07): the original launch NFT chain was Stargaze;
its L1 halted June 2026 after the Prop-1017 migration and its
collections were re-instantiated on the Cosmos Hub as NEW `cosmos1…`
CW-721 contracts (`cw721_migration`, cw721 v0.19 API). Two operational
consequences: (1) Hub collections are re-curated manually — the
Constellations GraphQL discovery API went partner-only, so there is no
auto-pull; (2) migrated contracts reject the classic `contract_info`
query — `CosmosFetcher::cw721CollectionInfoQuery` falls back to
`get_collection_info_and_extension`. Each migrated contract answers a
`stargaze_address` smart query with its old `stars1…` address if an
old→new mapping is ever needed.

Crypto.org is permanently out-of-scope at the protocol level until
a future chain upgrade enables CosmWasm (`/cosmwasm/wasm/v1/code`
returns 501 Not Implemented as of 2026-05-07).

- **Curated-collection scope reader** —
  `BCC\Trust\Onchain\Repositories\CollectionRepository::listVerifiedByChain(int $chainId, int $limit)`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/CollectionRepository.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/CollectionRepository.php)).
  Sibling of `listVerified` — same JOIN + columns, scoped to one
  chain, ordered by `unique_holders DESC` so the cap (default 30
  via `BCC_COSMOS_HOLDINGS_CONTRACT_CAP` env) prefers popular
  collections.
- **Generic CosmWasm smart-query helper** —
  `CosmosFetcher::wasmSmartQuery(string $contract, array $queryArr)`.
  Threads through the existing `lcdGet` so it inherits `ApiRetry` +
  per-chain `CircuitBreaker`. Wire format mirrors
  `BlockchainQueryService::isCosmosNftHolder` (different domain;
  do NOT call from the fetcher — that path bypasses the breaker).
- **CW-721-specific helpers** —
  `CosmosFetcher::cw721Tokens(contract, owner, startAfter, limit)`,
  `cw721NftInfo(contract, tokenId)`. Prefixed so future
  `cw20Balance` / `cw404Tokens` read clearly alongside.
- **Public CW-721 admin probe** —
  `CosmosFetcher::testCw721ContractInfo(string $contract)`. Used by
  the admin "Test CW-721" button on `VerifyCollectionsPage`
  (extends the existing `handlePost` multi-action dispatcher with a
  `testquery_<id>` action — no new admin page).
- **Cache-key readability rule (locked)** — Cosmos transient cache
  keys are explicit + readable for debugging:
  - `cw721_tokens_<chain_id>_<contract>_<wallet>_<startAfterOrEmpty>` (24h)
  - `cw721_nft_info_<chain_id>_<contract>_<token_id>` (7 days; metadata is static)
  Reuses the existing wp_cache group `bcc_onchain` — do NOT register
  parallel groups (`bcc_nft`, `nft_metadata`, etc.).
- **Read-time + transient cache** — Phase 2 plugs into
  `HoldingsService` at the per-wallet `count_holdings` /
  `list_holdings` seam; inherits the V1 24h transient + truncation +
  per-wallet-page cap. `HoldingsService` itself is contract-stable —
  Phase 2 does not edit it.

### V2 Phase 1c — landed canonical classes (2026-05-06)

- **NFT enrichment scheduler** →
  `BCC\Trust\Onchain\Services\NftEnrichmentService`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/NftEnrichmentService.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/NftEnrichmentService.php)).
  ⚠ **NO LONGER CRON-DRIVEN — the `bcc_nft_enrichment_tick` schedule was
  retired 2026-09-03 (PR 7.1).** Per-chain dispatch via `FetcherFactory`
  is unchanged and `runForChain()` is still callable, but only from an
  explicit administrator action. ⛔ **The "or an administrator-created
    discovery run" half of that sentence no longer applies**: the discovery run
    was frozen on 2026-09-18 (bcc-trust #261) and then DELETED —
    `DiscoveryRunService`, the only thing that created runs, went with the
    other 25 scanner classes in S8 — so nothing reaches `runForChain()` that
    way and nothing can. `runAllChains()`
  has no caller at all. The remaining live route is an explicit admin action.
  The five-minute loop selected every active chain and contacted providers
  with nobody behind it; see `docs/cron-registry.md` for the full entry.
  Future metadata retry belongs to an operator action, not a new cron.
- **Per-chain metadata fetchers** →
  `EvmFetcher::fetchMetadataForToken` (Alchemy `getNFTMetadata`),
  `SolanaFetcher::fetchMetadataForMint` (Helius `getAsset` DAS).
  Two live callers, neither a scanner entry point and neither frozen:
  `NftEnrichmentService` (the retained enrichment path) and
  `NftPieceViewModelBuilder` (serving the piece REST endpoint).
  ⚠ **They are NOT wired into manual Add Collection.** Manual intake does no
  provider validation and no metadata retrieval on EVM or Solana; those rows
  are accepted as entered. Only Cosmos probes there, via the bounded CW-721
  `contract_info` query.
- **Generation-counter cache invalidation** →
  `NftHoldingsRepository::bumpWalletGeneration` /
  `getWalletGeneration`. Every write path
  (`upsertMany`, `deleteByWalletAndToken`, `markStatus`,
  `applyEnrichment`) bumps; read-side consumers in `HoldingsService`
  key per-request transients on the post-bump value.
- **Per-chain advisory lock on the indexer worker** →
  `BCC\Core\DB\AdvisoryLock::acquire('bcc_nft_indexer_chain_<id>', 0)`
  wrapped around `NftEthIndexerWorker::runForChain`. Non-blocking;
  contended ticks silently skip. Prevents CU double-spend across
  wp-cron + admin "Run now" + future Helius-triggered runs.
- **Read-path swap (HoldingsService)** —
  per-wallet-per-chain decision: persistent path requires
  (a) chain checkpoint state == `healthy`,
  (b) `walletHasAnyEnriched` returns true (non-NULL `enriched_at`
  on at least one visible row),
  (c) caller did not pass `$force = true`.
  Any failure → V1 transient fallback. The `meta.indexer_state` +
  server-pre-formatted `meta.indexer_state_label` block reports
  per-chain status to the frontend (per §S, label rendered verbatim).
- **`IndexerState` shared embed type** — documented in
  `docs/api-contract-v1.md` §3.6. New endpoints that surface
  user-scoped holdings reads MUST forward this block from
  `HoldingsService` rather than reconstruct it locally.

### V2 Phase 1a — landed canonical classes (2026-05-06)

- **Persistent NFT-holdings repository** →
  `BCC\Trust\Onchain\Repositories\NftHoldingsRepository`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/NftHoldingsRepository.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/NftHoldingsRepository.php))
- **Per-chain progress checkpoints** →
  `BCC\Trust\Onchain\Repositories\ChainCheckpointRepository`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/ChainCheckpointRepository.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/ChainCheckpointRepository.php))
- **NFT spam allow/deny rules** →
  `BCC\Trust\Onchain\Repositories\NftSpamContractRepository`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/NftSpamContractRepository.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/NftSpamContractRepository.php))
- **Helius signature replay-protection LRU** →
  `BCC\Trust\Onchain\Repositories\HeliusSeenSignaturesRepository`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/HeliusSeenSignaturesRepository.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Repositories/HeliusSeenSignaturesRepository.php))
- **Spam filter (write-path)** →
  `BCC\Trust\Onchain\Services\NftSpamFilter`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/NftSpamFilter.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/NftSpamFilter.php))
- **Indexer write-side orchestrator** →
  `BCC\Trust\Onchain\Services\NftHoldingsIndexer`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/NftHoldingsIndexer.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/NftHoldingsIndexer.php))
- **Cron worker (every-minute, N=12 confs)** →
  `BCC\Trust\Onchain\Workers\NftEthIndexerWorker`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Workers/NftEthIndexerWorker.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Workers/NftEthIndexerWorker.php))
- **Health endpoint contributor** →
  `BCC\Trust\Onchain\Services\NftIndexerHealthSnapshot`
  ([app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/NftIndexerHealthSnapshot.php](../app/public/wp-content/plugins/bcc-trust/app/Domain/Onchain/Services/NftIndexerHealthSnapshot.php))
  — hooks `bcc_system_health` filter; do not invent
  `/health/indexer`.

---

## Same-name-different-class index (pattern-registry stabilization)

The platform intentionally ships two-with-the-same-name across plugin
boundaries in a few load-bearing places. They compile cleanly because
namespaces differ; the IDE-autocomplete trap is the real risk. This
table records each pair so future agents see the collision *before*
landing on the wrong import. **Do not collapse these pairs without an
explicit decision** — see the Stabilization Cleanup Plan §6.1 (renaming
duplicate-class pairs is a Phase D / post-MVP item, not stabilization
work).

| Short name | FQCN A | FQCN B | Relationship |
|---|---|---|---|
| ~~`LockRepository`~~ | ~~`BCC\Trust\Onchain\Repositories\LockRepository`~~ (was a no-op extension-point alias; deleted) | `BCC\PeepSo\Repositories\LockRepository` (advisory-lock primary, `wp_options` UNIQUE-KEY fallback when AdvisoryLock unavailable) | **RESOLVED.** V-02 of the Constitutional Violation Scan. The Onchain alias was deleted; its 7 callers now call `BCC\Core\DB\AdvisoryLock::` (which they were always ultimately calling through the alias). The short name `LockRepository` now belongs solely to peepso-integration. |
| ~~`PeepSoPageRepository`~~ | `BCC\Core\Repositories\PeepSoPageRepository` (page ownership per kind of page; reads `peepso_page_members` and the page's stored `_bcc_page_type`) | `BCC\PeepSo\Repositories\PeepSoCategoryRepository` (shadow-CPT category-relation reads on `peepso_page_categories` only — *renamed from PeepSoPageRepository*) | **RESOLVED.** V-03 of the Constitutional Violation Scan. peepso-integration's class was renamed to `PeepSoCategoryRepository` to match its single-table responsibility. The short name `PeepSoPageRepository` now belongs solely to bcc-core. No autocomplete collision remains. |
| ~~`CircuitBreaker`~~ | `BCC\Trust\Core\Support\CircuitBreaker` (transient-backed, named-key, generic external dependencies — keeps the short name) | `BCC\Trust\Onchain\Support\OnchainCircuitBreaker` (`wp_cache`-backed with transient fallback, per-chain int-keyed, 6h TTL, HALF-OPEN probe-lock state machine, atomic DB counter, stale-chain detection, rate-limited corruption logging — *renamed from CircuitBreaker*) | **RESOLVED.** V-04 of the Constitutional Violation Scan. The Onchain class was renamed to `OnchainCircuitBreaker` to remove the autocomplete trap. The two breakers stay separate by design — they are NOT API-compatible (Core: string-keyed `allow/recordSuccess/recordFailure`; Onchain: int-keyed `isOpen/recordSuccess/recordFailure/releaseProbe/getAllStatus/getStaleChains`) and Onchain's hardening must NOT be ported into Core's HTTP-endpoint path. |

## REST namespace file-pattern rule

Endpoint registration follows a deterministic file-pattern split. New
work should keep the rule even though the dual-namespace situation is
itself transitional debt (see Stabilization Cleanup Plan §3 — V-07 +
V-29).

- `*Endpoint.php` files register under `/bcc/v1/*`.
- `*Controller.php` files register under `/bcc-trust/v1/*`.

The frontend mirrors this: `bcc-frontend/src/lib/api/client.ts` for
`/bcc/v1`, `bcc-trust-client.ts` for `/bcc-trust/v1`. (The backend-side
NAMING.md that once codified this rule was retired with the
`blue-collar-crypto-peepso-integration` plugin — this section is now the
canonical statement.) Collapsing the namespaces is a Phase D / post-MVP
candidate; do not attempt during active migration.

## Scan-correction notes (recorded for future stabilization passes)

- **`FeedRankingService` is not duplicated.** Only one file exists, at
  `BCC\Trust\Core\Services\Feed\FeedRankingService` (above, "Feed"
  section). The bcc-core Feed directory contains
  `ActivityFeedService`, `FeedItemNormalizer`, and `ReactionGrammarMap`
  — not a second `FeedRankingService`. Earlier audits flagged this as
  a duplicate pair (V-05); verification on 2026-05-09 found only the
  bcc-trust copy. No annotation required.
- **`LockRepository` collision shape** (RESOLVED 2026-05-10 — V-02):
  the Onchain alias was a no-op `extends \BCC\Core\DB\AdvisoryLock`
  with no added behaviour. It has been deleted; all 7 Onchain callers
  now call `\BCC\Core\DB\AdvisoryLock::` directly. The short name
  `LockRepository` now belongs solely to
  `BCC\PeepSo\Repositories\LockRepository` (the real implementation
  with `tryAcquire` + `wp_options` fallback). Recorded here so a
  future agent reading the older audit verbatim does not act on the
  out-of-date "two LockRepositories" framing.
- **V-27 (`UserStatusController` vs `bcc-trust/v1/user/status` route)
  is a false positive.** The controller is not a duplicate handler —
  it is the *extracted-handler class* wired by `TrustRestController`
  (`POST /bcc-trust/v1/device-fingerprint` and
  `GET /bcc-trust/v1/user/status` register at
  [TrustRestController.php:135](../app/public/wp-content/plugins/bcc-trust/app/Domain/Core/Controllers/TrustRestController.php#L135)
  + :141 with callbacks `[UserStatusController::class, 'store_fingerprint']`
  and `[UserStatusController::class, 'get_user_status']`). Standard
  `*Controller.php` → `/bcc-trust/v1/*` mapping per the file-pattern
  rule above.
- **V-26 retired in Phase C.** `OptionsHelper::parse_options_string`
  was removed on 2026-05-09 after grep across all bcc-* plugins and
  bcc-frontend confirmed zero callers. (The class shell that was kept
  for classmap continuity is now gone too — it lived in the since-retired
  `blue-collar-crypto-peepso-integration` plugin.) Don't reinstate the
  old `key1:value1,key2:value2` parser without a current consumer.

## V-30 frontend inventory addendum (Phase C §5.7 — 2026-05-09)

**Result: §IV.12 verification gap closed.** A read-only sweep across
all 50 hooks (`bcc-frontend/src/hooks/*.ts`) and all 99 components
(`bcc-frontend/src/components/**/*.tsx`) — 149 files total — found
**zero violations** of the four §IV.12 anti-patterns:

| Anti-pattern | Tool | Result | Notes |
|---|---|---|---|
| `as any` cast | `rg "\bas\s+any\b"` across hooks + components | **0 hits** | The codebase is cleanly typed at the boundary. |
| Raw `fetch()` outside the API client | `rg "\bfetch\s*\("` across hooks + components | **0 hits** | All HTTP traffic flows through `lib/api/client.ts` + `bcc-trust-client.ts` adapters. |
| Hooks not using React Query | `rg "useQuery\|useMutation\|useInfiniteQuery"` | **49/50 hooks** use TanStack Query | The 1 outlier is `usePrefersReducedMotion.ts`, which deliberately uses `useState`/`useEffect` to listen to `matchMedia('(prefers-reduced-motion: reduce)')` — a media-query helper, not a server-state hook. Constitutionally correct. |
| Business logic in components | sampling of components flagged for `Math.` / date math | **0 violations sampled** | `Math.max/min/round` usage clamps display values for CSS (e.g., `LivingHeader.tsx:182` `Math.max(0, Math.min(100, Math.round(raw)))` for a progress-bar `width: %`, with the inline comment "The percent number is presentation-only (CSS width)"). No trust-score / tier / fraud-signal recomputation observed. |

### Hook return-shape verification

All hooks fall into one of three canonical patterns, each `{data,
isLoading, error}`-compatible (a superset is fine):

1. **`useQuery` wrappers** — return the React Query result unchanged
   (e.g., [useFeed.ts](../bcc-frontend/src/hooks/useFeed.ts) returns
   `useInfiniteQuery(...)` directly; [useAttestations.ts](../bcc-frontend/src/hooks/useAttestations.ts)
   returns `useMutation(...)` directly). 47 of 50 hooks.
2. **Composed multi-mutation results** — explicitly typed return
   objects that bundle React Query mutations with browser-API state
   (e.g., [usePushSubscription.ts](../bcc-frontend/src/hooks/usePushSubscription.ts)
   returns `{isSupported, isReady, browserSubscribed, enable, disable}`
   where `enable`/`disable` are full `UseMutationResult` objects). 2
   hooks (`usePushSubscription`, plus mutation-triple bundles in
   `useComments.ts` / `useHighlights.ts` / etc. that follow the same
   composition principle).
3. **Pure browser helper** — 1 hook (`usePrefersReducedMotion`).

### Hook inventory by area

| Area | Hooks |
|---|---|
| Auth / Account | `useAccount`, `useUpdateHandle`, `useUpdateProfile`, `useOAuthConnections` |
| Feed / Posts | `useFeed`, `useGroupFeed`, `useCreatePost`, `useReactions`, `useComments`, `useHighlights`, `useReportContent`, `useSetPhotoAlt`, `useUserActivity` |
| Watching | `useWatching`, `useWatch` (legacy `useBinder`, `useBinderPull` retired 2026-05-13) |
| Communities / Groups | `useGroup`, `useGroupMembers`, `useMyGroups`, `useHolderGroups`, `useHallsPrimary` |
| Disputes / Attestations | `useDisputes`, `useCastAttestation`, `useRevokeAttestation` |
| Messaging | `useConversations`, `useConversation`, `useStartConversation`, `useReplyInConversation`, `useMarkConversationRead`, `useUnreadMessageCount` |
| Notifications / Push | `useNotifications`, `useNotificationPrefs`, `usePushSubscription` |
| Onboarding / Discovery | `useOnboardingSuggestions`, `useCompleteOnboarding`, `useDirectory`, `useMembers`, `useMentionSearch`, `useGlobalSearch` |
| Settings / Privacy | `useMyPrivacy`, `useMessagesPrefs`, `useProfileFields`, `useProfilePrefs`, `useBlocks` |
| NFT / Wallets / Galleries | `useNftSelections`, `useWallets`, `useCreatorGallery`, `useUserBlog` |
| Admin | `useAdminReports` |
| Integrations | `useGiphyIntegration`, `useGiphySearch` |
| Browser preferences | `usePrefersReducedMotion` |

### Component inventory by area

| Area | Component count | Notes |
|---|---|---|
| Admin | 1 | `ModerationQueue` — §K1 Phase C admin moderation surface. |
| Auth / Wallet | 3 | `WalletAuthButton`, `WalletSignupPrompt`, `EligibleCommunitiesModal`. |
| Watching | 3 | `WatchingGrid`, `WatchingHeader`, `WatchingTile` (renamed from `BinderGrid`/`BinderHeader`/`BinderTile` 2026-05-13). |
| Blog | 1 | `UserBlogList`. |
| Cards | 1 | `CardFactory` (presentation only). |
| Celebration | 2 | `CelebrationGate`, `CelebrationToast`. |
| Claim | 2 | `ClaimCallout`, `ClaimFlow`. |
| Communities | 3 | `CommunityCover`, `FlippableNftCard`, `JoinPlainGroupButton`. |
| Composer | 3 | `Composer`, `GifPicker`, `MentionPopover`. |
| Creator / NFT | 4 | `CreatorGallery`, `NftPieceDetail`, `NftPickerModal`, `NftShowcaseSettings`. |
| Directory | 2 | `DirectoryGrid`, `DirectoryFilters`. |
| Disputes | 5 | `DisputeCallout`, `DisputeDetail`, `DisputesRoom`, `MyDisputesList`, `OpenDisputeModal`. (`PanelQueue`, `PanelVoteModal` retired with the §D5 panel — Rank Phase 6.) |
| Entity | 3 | `EntityProfile`, `ChainTabs`, `LockedStreamPanel`. |
| Feed | 7 | `FeedView`, `FeedItemCard`, `FeedTabs`, `CommentDrawer`, `HighlightStrip`, `ReactionRail`, `ReportButton`. |
| Groups | 11 | `GroupActionButton`, `GroupAboutPanel`, `GroupCard`, `GroupDetailShell`, `GroupFeedSection`, `GroupGatedNotice`, `GroupMembersStrip`, `GroupMembershipStrip`, `GroupTabs`, `HeatBadge`, `VerificationBadge`. |
| Landing | 2 | `FloorBriefing`, `FloorIntro`. |
| Layout | 4 | `FileRail`, `PageHero`, `SiteHeader`, `SiteFooter` (+ `UnderConstructionPage`). |
| Halls / Members | 3 | `HallMembershipControls`, `FlippableMemberCard`, `MembersGrid`. |
| Messages | 4 | `ConversationList`, `MessageComposer`, `MessagesBadge`, `ThreadView`. |
| Notifications | 1 | `NotificationBell`. |
| Onboarding | 1 | `OnboardingWizard`. |
| Profile | 11 | `LivingHeader`, `LiveShift`, `ShiftLog`, `MemberHeroCard`, `MemberIdentity`, `MemberBio`, `ProfileTabs`, `RankChip`, `SectionHead`, `StatsStrip`, `GoodStandingRibbon` + 5 panels under `panels/` (`ActivityPanel`, `ComingSoonPanel`, `DisputesPanel`, `GroupsPanel`, `ReviewsPanel`). |
| Review | 1 | `ReviewCallout`. |
| Search | 1 | `GlobalSearch`. |
| Settings | 13 | `SettingsNav`, `BlocksList`, `CommunitiesList`, `ConnectionsSection`, `IdentitySettingsForm`, `MessagesPrefsForm`, `NotificationPrefsForm`, `PrivacySettingsForm`, `WalletsSection` + 4 under `settings/profile/` (`AccountSection`, `ProfileFieldsList`, `ProfileHero`, `ProfilePrefsSection`). |
| System | 1 | `FingerprintReporter`. |
| UI primitives | 1 | `FlipCard`. |

### Conclusion

The Stabilization Plan §V-30 listed 57 UNKNOWN components + 41 UNKNOWN
hooks because the original inventory ran out of read budget before
classifying them. Phase C verified all 149 files are constitutionally
clean against §IV.12. **No Phase D candidates emerged from this
sweep** — the frontend boundary is structurally sound. The Stabilization
Plan §1.6 / §5.7 are **closed**.

If a future feature lands a hook returning a non-canonical shape, an
`as any` cast, a raw `fetch()`, or trust-score recomputation in a
component, those become Phase D follow-ups at that point — but none
exist today.

## NextAuth token-refresh path: a sign-in renews itself while in use

The BCC bearer lives seven days, and the server exchanges it until 24 hours
after its end (`JwtToken::REFRESH_GRACE_SECONDS`). The website renews it on
its own, so a member who uses the site stays signed in.

**How the sign-in stands** is decided on our server, on every session read
(`signInStanding()` in `bcc-frontend/src/lib/auth.ts`), and sent along as
`session.bccSignIn`:

| `bccSignIn` | When | What the browser does |
|---|---|---|
| `live` | younger than a day | uses the token |
| `renew-soon` | a day old or more | uses it, and renews it in the background |
| `renew-now` | ended less than 24 hours ago | renews first, then sends the call |
| `over` | later than that, or no token | ends the session with a notice (not on sign-in pages or pages opened from an email) |

In `renew-now` and `over`, `session.bccToken` is empty. An ended token that
can still be renewed is in `session.bccEndedToken`; it goes to the renewal
and the sign-out, never to another route.

**Canonical pieces. Reuse them; don't read the token or call the renewal in
a new way:**
- `bearerForRequest()` (`lib/api/client.ts`): the one place where a browser
  call gets its token. All three API clients use it. It throws rather than
  send a member's call as a guest's.
- `renewOnce()` (`lib/auth/sign-in-renewal.ts`): one renewal for all calls
  and tabs, with pauses after a try without an answer.
- `withSessionLock()` (`lib/auth/session-lock.ts`): whoever writes the
  session on purpose takes this lock first. It is not reentrant. Across tabs
  it works where the browser has Web Locks, else within one tab.
- `updateSessionBearer()` (`lib/auth/session-update.ts`): puts a new token in
  the session (renewal, new password, email change, removing a wallet).

**No answer is not a refusal.** Offline, 429 and server faults never sign
anybody out; only a definite refusal, or `over`, does.

There is still no separate refresh token: the bearer itself is exchanged. It
stays inside the NextAuth session, never in localStorage.

## Phase B inventory addendum (V-18 / V-25 / V-27 — 2026-05-09)

Phase B of the Stabilization Cleanup Plan (§5.8) classified the five
V-18 UNKNOWN-purpose PHP files plus the V-25 integrations endpoint pair.
**All six are alive.** No transitional or dead files in the set. The
earlier inventory's UNKNOWN status was a time-budget artifact, not
actual ambiguity.

| File | Status | Role |
|---|---|---|
| `BCC\Trust\Core\Services\TrustScoreService` | **alive (locked-canonical)** | THE single canonical entry point for the trust-score formula. §A4 anchor. PageScore::computeExpectedTotal delegates here. Do **not** add a parallel compute path. Listed above under "Reputation". |
| `BCC\Trust\Core\Security\TrustGraph` | alive | Canonical PageRank + ring detector behind `bcc_trust_daily_graph_update` cron. Listed above under "Reputation". |
| `BCC\Trust\Core\Application\WalletVerificationReadService` | alive | Wallet-verification read facade. Concrete-only (no interface). Consumers: `FeatureAccessService`, `VoteEligibilityChecker`. Listed above under "Reputation". |
| `BCC\Trust\Core\Controllers\UserStatusController` | alive | Extracted-handler class for `POST /bcc-trust/v1/device-fingerprint` and `GET /bcc-trust/v1/user/status`, wired by `TrustRestController` (V-27 false positive — see scan-correction note above). |
| `BCC\Trust\Core\Support\PushMetrics` | alive | V2 Phase 1 §P1.F push-delivery observability counters (per-(outcome, event_type) hourly buckets). Consumers: `PushDispatcher`, admin "Push delivery stats" tab. |
| `BCC\Trust\Core\REST\IntegrationsEndpoint` | alive | `GET /bcc/v1/integrations/giphy` — surfaces PeepSo Giphy admin config to FE. Consumed by `bcc-frontend/src/lib/api/integrations-endpoints.ts::getGiphyIntegration` → `useGiphyIntegration` hook. v1.5 GIF picker (`Phase 1c`). |

Each file received a `@status` PHPDoc tag in its class header on
2026-05-09. The tag is informational only — no automation reads it.

---

This file will be updated over time as new canonical logic is introduced.
