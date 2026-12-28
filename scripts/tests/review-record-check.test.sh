#!/usr/bin/env bash
#
# Regression harness for scripts/review-record-check.php. Decision rules run
# from --from-json snapshots; the live path runs against a fake gh
# (fixtures/review-record-check/fake-gh.php). No network. The check must PASS
# only when the required reviews are recorded on the PR at its current head,
# by a trusted account, from an agent other than the Handoff's implementer,
# and it must fail closed (exit 2) when it cannot read its input.

set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
CHECK="scripts/review-record-check.php"
tmp="$(mktemp -d)"
pass=0; fail=0
ok()  { pass=$((pass + 1)); }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }

HEAD=0123456789abcdef0123456789abcdef01234567
OLD=fedcba9876543210fedcba9876543210fedcba98
BOM=$'\xef\xbb\xbf'
HANDOFF=$'## Summary\nSee the `**Implementer:**` line below.\n\n## Handoff\n- **Coordinator:** main agent (Anthropic). **Implementer:** Codex email (OpenAI). **Reviewers so far:** none\n- **Done:** things'
A='Claude subagent (Anthropic)'
B='Codex code-review session (OpenAI)'
T1=2026-12-01T01:00:00Z; T2=2026-12-01T02:00:00Z; T3=2026-12-01T03:00:00Z

# snap <name> <repo> <draft> <state> <body> <comment-json-objects...>   (one harmless changed file; see withfiles)
snap() {
  local name="$1" repo="$2" draft="$3" state="$4" body="$5"; shift 5
  local list; list="$(IFS=,; echo "$*")"
  php -r '
    $c = json_decode("[" . $argv[6] . "]", true);
    echo json_encode(["repo" => $argv[1], "number" => 7, "head" => $argv[2],
      "isDraft" => $argv[3] === "true", "state" => $argv[4], "body" => $argv[5], "comments" => $c,
      "files" => ["README.md"]]);
  ' "$repo" "$HEAD" "$draft" "$state" "$body" "$list" > "$tmp/$name.json"
}
# entry <created_at> <body> [association] [updated_at] [source] [last_edited_at|null|ABSENT] [minimized]
entry() {
  php -r '
    $e = ["created_at" => $argv[1], "updated_at" => $argv[4] ?? $argv[1], "login" => "someone",
      "association" => $argv[3] ?? "OWNER", "source" => $argv[5] ?? "comment", "body" => $argv[2]];
    if (isset($argv[6]) && $argv[6] !== "ABSENT") { $e["last_edited_at"] = $argv[6] === "null" ? null : $argv[6]; }
    if (isset($argv[7])) { $e["minimized"] = $argv[7] === "true"; }
    echo json_encode($e, JSON_UNESCAPED_UNICODE);' "$@"
}
hdr() { printf '**Review: %s · %s · %s @ `%s`**' "$1" "$2" "$3" "$4"; }
# rev <created_at> <kind> <who> <verdict> <sha> [association] [updated_at] [source] [last_edited_at] [minimized]
rev() { entry "$1" "$(hdr "$2" "$3" "$4" "$5")"$'\n\nFindings: none.' "${6:-OWNER}" "${7:-$1}" "${8:-comment}" "${9:-ABSENT}" "${10:-false}"; }
run() { php "$CHECK" --from-json "$tmp/$1.json" > "$tmp/$1.out" 2>&1; echo $?; }
OPEN() { snap "$1" "${2:-bcc-trust}" false OPEN "$HANDOFF" "${@:3}"; }
OKA="$(rev $T1 independent "$A" APPROVE "$HEAD")"   # one valid independent approval from A

# --- core PASS and the merge command
OPEN pass bcc-trust "$OKA"
[[ $(run pass) -eq 0 ]] && ok || bad "single independent approval not accepted"
grep -q -- "--match-head-commit $HEAD" "$tmp/pass.out" && ok || bad "merge command missing the checked head"
grep -q 'implementer (Handoff): Codex email (OpenAI)$' "$tmp/pass.out" && ok || bad "implementer not read from the Handoff list item"

# --- SHA matching and older heads
OPEN short bcc-trust "$(rev $T1 independent "$A" APPROVE "${HEAD:0:8}")"
[[ $(run short) -eq 0 ]] && ok || bad "8-char SHA prefix rejected"
OPEN tiny bcc-trust "$(rev $T1 independent "$A" APPROVE "${HEAD:0:6}")"
[[ $(run tiny) -eq 1 ]] && ok || bad "6-char SHA accepted"
OPEN stale bcc-trust "$(rev $T1 independent "$A" APPROVE "$OLD")"
[[ $(run stale) -eq 1 ]] && ok || bad "approval of an older head accepted"
OPEN staleblock bcc-trust "$(rev $T1 independent "$B" 'CHANGES REQUESTED' "$OLD")" "$(rev $T2 independent "$A" APPROVE "$HEAD")"
[[ $(run staleblock) -eq 0 ]] && ok || bad "an older head's CHANGES REQUESTED blocked the new head"
grep -q "$B (independent) requested changes at older head" "$tmp/staleblock.out" && ok || bad "older-head CHANGES REQUESTED not named"
OPEN stalecleared bcc-trust "$(rev $T1 independent "$B" 'CHANGES REQUESTED' "$OLD")" "$(rev $T2 independent "$B" APPROVE "$HEAD")"
[[ $(run stalecleared) -eq 0 ]] && ok || bad "delta approval after an older-head block rejected"
! grep -q 'requested changes at older head' "$tmp/stalecleared.out" && ok || bad "older-head block still reported after the same reviewer approved the head"

# --- implementer: from the Handoff list only; missing, duplicated, placeholder, outside all FAIL
OPEN self bcc-trust "$(rev $T1 independent 'Codex email (OpenAI)' APPROVE "$HEAD")"
[[ $(run self) -eq 1 ]] && ok || bad "implementer's own approval accepted"
snap prose bcc-trust false OPEN 'Summary: the `**Implementer:**` line is parsed.' "$OKA"
[[ $(run prose) -eq 1 ]] && ok || bad "Implementer mentioned only in prose was accepted"
snap dup bcc-trust false OPEN $'## Handoff\n- **Implementer:** X (OpenAI)\n- **Implementer:** Y (Anthropic)' "$OKA"
[[ $(run dup) -eq 1 ]] && ok || bad "duplicated Implementer lines accepted"
snap placeholder bcc-trust false OPEN $'## Handoff\n- **Implementer:** <agent + provider>   **Reviewers so far:** none' "$OKA"
[[ $(run placeholder) -eq 1 ]] && ok || bad "template placeholder accepted as the implementer"
snap before bcc-trust false OPEN $'## Notes\n- **Implementer:** X (OpenAI)\n\n## Handoff\n- **Done:** y' "$OKA"
[[ $(run before) -eq 1 ]] && ok || bad "Implementer line before the Handoff section accepted"
snap after bcc-trust false OPEN $'## Handoff\n- **Done:** y\n\n## Notes\n- **Implementer:** X (OpenAI)' "$OKA"
[[ $(run after) -eq 1 ]] && ok || bad "Implementer line in a section after the Handoff accepted"
snap fenced bcc-trust false OPEN $'## Template\n```markdown\n## Handoff\n- **Implementer:** <agent + provider>\n```\n\n## Handoff\n- **Implementer:** Codex email (OpenAI)' "$OKA"
[[ $(run fenced) -eq 0 ]] && ok || bad "a Handoff template inside a code fence was read as a second Handoff"
snap bombody bcc-trust false OPEN "$BOM$HANDOFF" "$OKA"
[[ $(run bombody) -eq 0 ]] && ok || bad "a PR body starting with a byte-order mark hid the Handoff"

# --- verdict history: CHANGES REQUESTED blocks; later APPROVE clears; COMMENT replaces nothing; order is by time
OPEN changes bcc-trust "$OKA" "$(rev $T2 security "$B" 'CHANGES REQUESTED' "$HEAD")"
[[ $(run changes) -eq 1 ]] && ok || bad "open CHANGES REQUESTED did not block a PR that otherwise passes"
OPEN fixed bcc-trust "$(rev $T1 independent "$A" 'CHANGES REQUESTED' "$HEAD")" "$(rev $T3 independent "$A" APPROVE "$HEAD")"
[[ $(run fixed) -eq 0 ]] && ok || bad "later approval by the same reviewer not accepted"
OPEN unsorted bcc-trust "$(rev $T3 independent "$A" APPROVE "$HEAD")" "$(rev $T1 independent "$A" 'CHANGES REQUESTED' "$HEAD")"
[[ $(run unsorted) -eq 0 ]] && ok || bad "verdicts not ordered by time (newer APPROVE listed first)"
OPEN unsorted2 bcc-trust "$(rev $T1 independent "$A" APPROVE "$HEAD")" "$(rev $T3 independent "$A" 'CHANGES REQUESTED' "$HEAD")"
[[ $(run unsorted2) -eq 1 ]] && ok || bad "newer CHANGES REQUESTED did not win over an older APPROVE"
OPEN commentafterblock bcc-trust "$(rev $T1 independent "$B" APPROVE "$HEAD")" "$(rev $T2 independent "$A" 'CHANGES REQUESTED' "$HEAD")" "$(rev $T3 independent "$A" COMMENT "$HEAD")"
[[ $(run commentafterblock) -eq 1 ]] && ok || bad "a later COMMENT cleared a CHANGES REQUESTED"
OPEN commentafterok bcc-trust "$OKA" "$(rev $T2 independent "$A" COMMENT "$HEAD")"
[[ $(run commentafterok) -eq 0 ]] && ok || bad "a later COMMENT dropped an approval"
OPEN twokinds bcc-trust "$OKA" "$(rev $T2 security "$A" APPROVE "$HEAD")"
[[ $(run twokinds) -eq 0 ]] && ok || bad "a security review overwrote the same agent's independent approval"
OPEN seconly bcc-trust "$(rev $T1 security "$A" APPROVE "$HEAD")"
[[ $(run seconly) -eq 1 ]] && ok || bad "security-only approval accepted as independent"

# --- what counts as a header: the FIRST line only; look-alikes that don't parse block; ordinary replies don't
OPEN line2block bcc-trust "$OKA" "$(entry $T2 $'Relayed from another session:\n'"$(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")")"
[[ $(run line2block) -eq 0 ]] && ok || bad "a header on line 2 (after a preface) was read as a review"
OPEN line2approve bcc-trust "$(entry $T1 $'Relayed from another session:\n'"$(hdr independent "$A" APPROVE "$HEAD")")"
[[ $(run line2approve) -eq 1 ]] && ok || bad "an approval on line 2 (after a preface) was counted"
OPEN quotebeside bcc-trust "$OKA" "$(entry $T2 "> $(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")")"
[[ $(run quotebeside) -eq 0 ]] && ok || bad "a blockquoted copy of a review blocked the merge"
OPEN embedded bcc-trust "$(entry $T1 "**Review note:** see $(hdr independent "$A" APPROVE "$HEAD")")"
[[ $(run embedded) -eq 1 ]] && ok || bad "a header embedded mid-line was counted"
OPEN laterinline bcc-trust "$(entry $T1 "Review: independent (draft) then $(hdr independent "$A" APPROVE "$HEAD")")"
[[ $(run laterinline) -eq 1 ]] && ok || bad "a valid header later in a look-alike first line was counted"
OPEN response bcc-trust "$OKA" "$(entry $T2 '**Review response:** fixed in abc1234')"
[[ $(run response) -eq 0 ]] && ok || bad "an ordinary '**Review response:**' reply blocked the merge"
OPEN malformed bcc-trust "$OKA" "$(entry $T2 "**Review: independent · $B · REQUEST CHANGES @ \`$HEAD\`**")"
[[ $(run malformed) -eq 1 ]] && ok || bad "malformed review header ignored instead of failing"
OPEN malformedfixed bcc-trust "$OKA" "$(entry $T2 "**Review: independent · $B · REQUEST CHANGES @ \`$HEAD\`**")" "$(rev $T3 independent "$B" APPROVE "$HEAD")"
[[ $(run malformedfixed) -eq 0 ]] && ok || bad "a corrected review under the same name did not supersede the malformed one"
OPEN malformednoname bcc-trust "$OKA" "$(entry $T2 '**Review: independent CHANGES REQUESTED**')"
[[ $(run malformednoname) -eq 1 ]] && ok || bad "an unattributable malformed header did not fail"
OPEN nobackticks bcc-trust "$OKA" "$(entry $T2 "**Review: independent · $B · CHANGES REQUESTED @ $HEAD**")"
[[ $(run nobackticks) -eq 1 ]] && ok || bad "header without backticks ignored instead of failing"
OPEN plainhdr bcc-trust "$OKA" "$(entry $T2 "Review: independent · $B · CHANGES REQUESTED @ \`$HEAD\`")"
[[ $(run plainhdr) -eq 1 ]] && ok || bad "a non-bold CHANGES REQUESTED header was ignored"
OPEN headinghdr bcc-trust "$OKA" "$(entry $T2 "## Review: independent · $B · CHANGES REQUESTED @ \`$HEAD\`")"
[[ $(run headinghdr) -eq 1 ]] && ok || bad "a '## Review:' heading CHANGES REQUESTED was ignored"
OPEN mangled bcc-trust "$(entry $T1 "**Review: independent ? $A ? APPROVE @ \`$HEAD\`**")"
[[ $(run mangled) -eq 0 ]] && ok || bad "header with encoding-mangled separators not counted"
OPEN tick bcc-trust "$(entry $T1 "$(hdr independent "$A" APPROVE "$HEAD") ✅")"
[[ $(run tick) -eq 0 ]] && ok || bad "header line containing U+2705 not counted"
OPEN tickblock bcc-trust "$OKA" "$(entry $T2 "$(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD") ✅")"
[[ $(run tickblock) -eq 1 ]] && ok || bad "CHANGES REQUESTED header containing U+2705 ignored"
OPEN bomblock bcc-trust "$OKA" "$(entry $T2 "$BOM$(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")")"
[[ $(run bomblock) -eq 1 ]] && ok || bad "a CHANGES REQUESTED starting with a byte-order mark was ignored"
OPEN bomapprove bcc-trust "$(entry $T1 "$BOM$(hdr independent "$A" APPROVE "$HEAD")")"
[[ $(run bomapprove) -eq 0 ]] && ok || bad "an APPROVE starting with a byte-order mark was not counted"

# --- look-alike shapes (round 3): bold closed before the colon, no colon, italic, "<kind> review"; prose is not one
OPEN boldcolon bcc-trust "$OKA" "$(entry $T2 "**Review**: independent · $B · CHANGES REQUESTED @ \`$HEAD\`")"
[[ $(run boldcolon) -eq 1 ]] && ok || bad "'**Review**: …' CHANGES REQUESTED was ignored"
OPEN nocolon bcc-trust "$OKA" "$(entry $T2 "**Review** independent · $B · CHANGES REQUESTED @ \`$HEAD\`")"
[[ $(run nocolon) -eq 1 ]] && ok || bad "'**Review** independent …' CHANGES REQUESTED was ignored"
OPEN italic bcc-trust "$OKA" "$(entry $T2 "*Review: independent · $B · CHANGES REQUESTED @ \`$HEAD\`*")"
[[ $(run italic) -eq 1 ]] && ok || bad "an italic CHANGES REQUESTED header was ignored"
OPEN kindfirst bcc-trust "$OKA" "$(entry $T2 "**Independent review · $B · CHANGES REQUESTED @ \`$HEAD\`**")"
[[ $(run kindfirst) -eq 1 ]] && ok || bad "'**Independent review · …**' CHANGES REQUESTED was ignored"
OPEN prosehdr bcc-trust "$OKA" "$(entry $T2 'Review: independent reviewer asked why?')"
[[ $(run prosehdr) -eq 0 ]] && ok || bad "a prose line starting 'Review: independent …' blocked the merge"

# --- more shapes (round 4): parenthesised kind, leading emoji, HTML bold, lower-case verdict with dashes
OPEN parenkind bcc-trust "$OKA" "$(entry $T2 "**Review (independent)** · $B · CHANGES REQUESTED @ \`$HEAD\`")"
[[ $(run parenkind) -eq 1 ]] && ok || bad "'**Review (independent)** · …' CHANGES REQUESTED was ignored"
OPEN emoji bcc-trust "$OKA" "$(entry $T2 "🔴 $(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")")"
[[ $(run emoji) -eq 1 ]] && ok || bad "an emoji-prefixed CHANGES REQUESTED header was ignored"
OPEN htmlbold bcc-trust "$OKA" "$(entry $T2 "<b>Review: independent · $B · CHANGES REQUESTED @ \`$HEAD\`</b>")"
[[ $(run htmlbold) -eq 1 ]] && ok || bad "an HTML-bold CHANGES REQUESTED header was ignored"
OPEN dashes bcc-trust "$OKA" "$(entry $T2 "Review: independent - $B - changes requested")"
[[ $(run dashes) -eq 1 ]] && ok || bad "a dash-separated lower-case CHANGES REQUESTED was ignored"

# --- an edit that turns a review into a non-header blocks (only "Superseded:" is the sanctioned withdrawal)
OPEN struck bcc-trust "$OKA" "$(entry $T2 "~~$(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")~~" OWNER $T2 comment 2026-12-01T05:00:00Z)"
[[ $(run struck) -eq 1 ]] && ok || bad "a CHANGES REQUESTED edited into strikethrough was dropped silently"
OPEN requoted bcc-trust "$OKA" "$(entry $T2 "> $(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")" OWNER $T2 comment 2026-12-01T05:00:00Z)"
[[ $(run requoted) -eq 1 ]] && ok || bad "a CHANGES REQUESTED edited into a quote was dropped silently"
OPEN prefixed bcc-trust "$OKA" "$(entry $T2 "OLD $(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")" OWNER $T2 comment 2026-12-01T05:00:00Z)"
[[ $(run prefixed) -eq 1 ]] && ok || bad "a CHANGES REQUESTED edited with a prefix word was dropped silently"
OPEN lastsha bcc-trust "$OKA" "$(entry $T2 "**Review: independent · $B (fix @ abc1234) · REQUEST CHANGES @ \`$HEAD\`**")"
[[ $(run lastsha) -eq 1 ]] && ok || bad "a malformed header was judged stale from an earlier '@ <hex>' instead of its last one"
OPEN hexname bcc-trust "$OKA" "$(entry $T2 '**Review: independent · deadbeef1 bot · REQUEST CHANGES**')"
[[ $(run hexname) -eq 1 ]] && ok || bad "a hex-looking word without '@' made a malformed header look stale"

# --- malformed headers: older head is stale; a later COMMENT or an older-head review does not clear one
OPEN malformedold bcc-trust "$OKA" "$(entry $T2 "**Review: independent · $B · REQUEST CHANGES @ \`$OLD\`**")"
[[ $(run malformedold) -eq 0 ]] && ok || bad "a malformed header naming an older head blocked the current head"
OPEN malformedcomment bcc-trust "$OKA" "$(entry $T2 "**Review: independent · $B · REQUEST CHANGES @ \`$HEAD\`**")" "$(rev $T3 independent "$B" COMMENT "$HEAD")"
[[ $(run malformedcomment) -eq 1 ]] && ok || bad "a later COMMENT cleared a malformed header"
OPEN malformedoldfix bcc-trust "$OKA" "$(entry $T2 "**Review: independent · $B · REQUEST CHANGES @ \`$HEAD\`**")" "$(rev $T3 independent "$B" APPROVE "$OLD")"
[[ $(run malformedoldfix) -eq 1 ]] && ok || bad "a correct review of an OLDER head superseded a current malformed header"

# --- authorship, edits, PR reviews, pending reviews
OPEN outsider bcc-trust "$(rev $T1 independent "$A" APPROVE "$HEAD" NONE)"
[[ $(run outsider) -eq 1 ]] && ok || bad "approval by an account without write access counted"
grep -q 'ignored a review header by @someone (NONE)' "$tmp/outsider.out" && ok || bad "ignored outsider header not reported"
OPEN outsiderblock bcc-trust "$OKA" "$(rev $T2 independent 'Drive-by (X)' 'CHANGES REQUESTED' "$HEAD" CONTRIBUTOR)"
[[ $(run outsiderblock) -eq 0 ]] && ok || bad "an outsider's CHANGES REQUESTED blocked the merge"
OPEN outsidermalformed bcc-trust "$OKA" "$(entry $T2 '**Review: independent · nonsense' NONE)"
[[ $(run outsidermalformed) -eq 0 ]] && ok || bad "an outsider's malformed header blocked the merge"
OPEN edited bcc-trust "$(rev $T1 independent "$A" APPROVE "$HEAD" OWNER 2026-12-01T05:00:00Z)"
[[ $(run edited) -eq 1 ]] && ok || bad "an approval edited after posting was counted"
OPEN editedblock bcc-trust "$OKA" "$(rev $T2 independent "$B" APPROVE "$HEAD" OWNER 2026-12-01T06:00:00Z)" "$(rev $T3 independent 'Other (X)' APPROVE "$HEAD")"
[[ $(run editedblock) -eq 1 ]] && ok || bad "an edited review did not block (e.g. CHANGES REQUESTED edited into APPROVE)"
OPEN superseded bcc-trust "$OKA" "$(entry $T2 "Superseded: $(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")" OWNER 2026-12-01T06:00:00Z)"
[[ $(run superseded) -eq 0 ]] && ok || bad "a review marked 'Superseded:' still blocked"
grep -q 'superseded (not counted):' "$tmp/superseded.out" && ok || bad "a superseded header was not listed"
OPEN editsoon bcc-trust "$(rev $T1 independent "$A" APPROVE "$HEAD" OWNER 2026-12-01T01:05:00Z)"
[[ $(run editsoon) -eq 1 ]] && ok || bad "an approval edited 5 minutes after posting was counted (grace too wide)"
OPEN badtime bcc-trust "$(rev garbage independent "$A" APPROVE "$HEAD")"
[[ $(run badtime) -eq 1 ]] && ok || bad "a review with an unparseable timestamp was counted"
OPEN lastedited bcc-trust "$(rev $T1 independent "$A" APPROVE "$HEAD" OWNER $T1 comment 2026-12-01T01:00:30Z)"
[[ $(run lastedited) -eq 1 ]] && ok || bad "an approval with a GraphQL lastEditedAt was counted"
OPEN hiddenbump bcc-trust "$(rev $T1 independent "$A" APPROVE "$HEAD" OWNER 2026-12-02T09:00:00Z comment null)"
[[ $(run hiddenbump) -eq 0 ]] && ok || bad "updated_at moved by hiding/other activity counted as an edit despite lastEditedAt=null"
OPEN hidden bcc-trust "$OKA" "$(rev $T2 independent "$B" 'CHANGES REQUESTED' "$HEAD" OWNER $T2 comment null true)"
[[ $(run hidden) -eq 0 ]] && ok || bad "a review hidden on GitHub still blocked"
grep -q 'hidden on GitHub, treated as superseded' "$tmp/hidden.out" && ok || bad "a hidden header was not listed"
OPEN asreview bcc-trust "$(rev $T1 independent "$A" APPROVE "$HEAD" OWNER $T1 review)"
[[ $(run asreview) -eq 1 ]] && ok || bad "an approval posted as a GitHub PR review was counted"
grep -q 'is a GitHub PR review' "$tmp/asreview.out" && ok || bad "a header posted as a GitHub PR review was not reported"
grep -q 'prefix this review.s body with "Superseded:"' "$tmp/asreview.out" && ok || bad "the PR-review remedy does not say how to clear it"
OPEN asreviewblock bcc-trust "$OKA" "$(rev $T2 independent "$B" 'CHANGES REQUESTED' "$HEAD" OWNER $T2 review)"
[[ $(run asreviewblock) -eq 1 ]] && ok || bad "a CHANGES REQUESTED posted as a GitHub PR review did not block"
OPEN asreviewcomment bcc-trust "$OKA" "$(rev $T2 independent "$B" COMMENT "$HEAD" OWNER $T2 review)"
[[ $(run asreviewcomment) -eq 1 ]] && ok || bad "a header posted as a GitHub PR review blocked only for some verdicts"
OPEN pending bcc-trust "$OKA" "$(entry '' "$(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")" OWNER '' review)"
[[ $(run pending) -eq 0 ]] && ok || bad "a pending (unsubmitted) PR review was read"
snap bommid bcc-trust false OPEN $'## Summary\nintro\n\n\xef\xbb\xbf## Handoff\n- **Implementer:** Codex email (OpenAI)' "$OKA"
[[ $(run bommid) -eq 0 ]] && ok || bad "a byte-order mark at a later line start hid the Handoff heading"

# --- PR state
snap draft bcc-trust true OPEN "$HANDOFF" "$OKA"
[[ $(run draft) -eq 1 ]] && ok || bad "draft PR accepted"
snap merged bcc-trust false MERGED "$HANDOFF" "$OKA"
[[ $(run merged) -eq 1 ]] && ok || bad "merged/closed PR accepted"

# --- one independent review is the rule; risky changes need a second reviewer
# withfiles <name> <path...>: give a snapshot its changed-file list
withfiles() { local name="$1"; shift
  php -r '$f = $argv[1]; $p = json_decode(file_get_contents($f), true); $p["files"] = array_slice($argv, 2); file_put_contents($f, json_encode($p));' "$tmp/$name.json" "$@"; }
two() { php "$CHECK" --two-reviews --from-json "$tmp/$1.json" > "$tmp/$1.out" 2>&1; echo $?; }
SECOND="$(rev $T2 independent "$B" APPROVE "$HEAD")"
OPEN fe1 bcc-frontend "$OKA"; withfiles fe1 src/components/feed/FeedTabs.tsx src/components/identity/AuthorCard.tsx \
  src/components/onboarding/reputation-demo/DemoAuthorCard.tsx src/components/blog/DisclosureBlock.tsx \
  src/components/entity/entity-profile-unclaimed-validator.test.tsx src/lib/format.ts package.json package-lock.json
[[ $(run fe1) -eq 0 ]] && ok || bad "an ordinary frontend PR did not pass with one review"
grep -q 'reviewers needed: 1' "$tmp/fe1.out" && ok || bad "one reviewer not reported as enough"
for path in 'src/app/(auth)/login/page.tsx' src/lib/auth/safe-callback.ts src/components/auth/AuthCard.tsx \
  'src/app/api/auth/[...nextauth]/route.ts' src/middleware.ts src/lib/auth.ts src/lib/wallet/linkFlow.ts \
  src/components/settings/WalletsSection.tsx src/components/settings/PrivacySettingsForm.tsx \
  src/components/profile/panels/settings/AccountSettingsPanel.tsx src/hooks/useMyPrivacy.ts \
  src/components/claim/ClaimFlow.tsx src/lib/security-headers.ts next.config.ts .github/workflows/ci.yml \
  src/hooks/useAuthorization.ts src/hooks/useBlocks.ts src/components/groups/GroupTransferOwnership.tsx \
  src/hooks/useConversations.ts src/lib/api/validator-team-endpoints.ts 'src/app/(main)/(app)/me/team-invites/page.tsx' \
  'src/app/(main)/(app)/u/[handle]/about/edit/page.tsx' src/lib/profile/load-member-subpage.ts \
  src/lib/api/profile-prefs-endpoints.ts src/components/blog/markdown/url-allowlist.ts src/lib/format/stored-text.ts \
  src/lib/onboarding/return-to.ts src/app/providers.tsx src/lib/push/revoke.ts \
  src/components/profile/panels/ProfileEditPanel.tsx src/components/profile/useBlockMember.tsx \
  src/hooks/useViewerScope.ts src/hooks/undoForThisViewer.ts src/components/system/SeedUserQuery.tsx \
  src/lib/api/anon-seed.ts src/lib/seo/public-index.ts src/hooks/useSignInPrompt.ts src/components/blog/markdown/plugins/remarkBccMentions.ts; do
  OPEN risky BCC-Frontend "$OKA"; withfiles risky src/lib/format.ts "$path"
  [[ $(run risky) -eq 1 ]] && ok || bad "a risky frontend PR passed with one review: $path"
done
# The other repos: each path is caught by one word of its repo's list and by nothing else in it.
last=''
while read -r repo path; do
  [[ "$repo" == "$last" ]] || OPEN risky "$repo" "$OKA"
  last="$repo"; withfiles risky README.md "$path"
  [[ $(run risky) -eq 1 ]] && grep -qF "risky paths: $path" "$tmp/risky.out" && ok || bad "a risky $repo PR passed with one review: $path"
done <<'PATHS'
bcc-trust .github/workflows/deploy.yml
bcc-trust .github/workflows/notify-root.yml
bcc-trust scripts/.htaccess
bcc-trust .htaccess
bcc-trust includes/database/schema-login-days.php
bcc-trust includes/database/schema-wallets.php
bcc-trust includes/database/schema-user-info.php
bcc-trust scripts/endpoint-exposure-guard.php
bcc-trust app/Domain/Core/Services/Capability/CapabilityCatalog.php
bcc-trust app/Domain/Core/Security/IpResolver.php
bcc-trust includes/admin/moderation-ip.php
bcc-trust includes/admin/tabs/tab-activity.php
bcc-trust includes/admin/tabs/tab-devices.php
bcc-trust includes/admin/tabs/tab-fraud.php
bcc-trust includes/admin/tabs/tab-rings.php
bcc-trust includes/admin/tabs/tab-users.php
bcc-trust app/Domain/Core/Admin/UsersScreen.php
bcc-trust app/Domain/Core/REST/MyAccountEndpoint.php
bcc-trust app/Domain/Core/REST/AuthEndpoint.php
bcc-trust app/Domain/Core/Support/AuthorizationCheck.php
bcc-trust app/Domain/Onchain/Support/AlchemyCredential.php
bcc-trust app/Domain/Core/Support/JwtToken.php
bcc-trust app/Domain/Rank/Services/RankLoginListener.php
bcc-trust app/Domain/Core/Services/BreachedPasswordCheck.php
bcc-trust app/Domain/Core/Services/PendingEmailService.php
bcc-trust app/Domain/Core/Support/Permission.php
bcc-trust app/Domain/Core/REST/RecoveryEmailEndpoint.php
bcc-trust app/Domain/Onchain/ValueObjects/CosmosSecurityContact.php
bcc-trust app/Domain/Core/Admin/SessionsPage.php
bcc-trust app/Domain/Core/Services/SignInNotice.php
bcc-trust app/Domain/Core/Services/SignupLimits.php
bcc-trust app/Domain/Core/Services/SignOutEverywhere.php
bcc-trust app/Domain/Onchain/Services/ValidatorStepUpService.php
bcc-trust app/Domain/Core/Services/TwoFactorCodes.php
bcc-trust app/Domain/Core/Repositories/TokenStateRepository.php
bcc-trust app/Domain/Core/Controllers/GitHubController.php
bcc-trust app/Domain/Core/Controllers/XController.php
bcc-trust app/Domain/Core/DTO/XConnectionDTO.php
bcc-trust app/Domain/Core/Repositories/XRepository.php
bcc-trust app/Domain/Core/Services/x/XApiService.php
bcc-trust app/Domain/Core/Services/x/XScoreService.php
bcc-trust app/Domain/Onchain/Controllers/WalletController.php
bcc-trust app/Domain/Onchain/Services/ClaimService.php
bcc-trust app/Domain/Onchain/Services/ValidatorPageOperatorAuthority.php
bcc-trust app/Domain/Onchain/Services/PageOwnershipAligner.php
bcc-trust app/Domain/Core/Services/CommunityCustodyService.php
bcc-trust app/Domain/Onchain/Services/RelationshipLogWriter.php
bcc-trust app/Domain/Onchain/Services/ValidatorTeamService.php
bcc-trust app/Domain/Onchain/Repositories/ValidatorMsgQueueRepository.php
bcc-trust app/Domain/Onchain/Services/PageTeamSettings.php
bcc-trust app/Domain/Onchain/Services/ValidatorLinkTargetCheck.php
bcc-trust app/Domain/Onchain/Services/CosmosTxInclusionFetcher.php
bcc-trust app/Domain/Core/REST/AdminValidatorWriteEndpoint.php
bcc-trust app/Domain/Core/REST/MessagesEndpoint.php
bcc-trust app/Domain/Core/Services/MyBlocksService.php
bcc-trust app/Domain/Core/Services/BlockFollowBackfill.php
bcc-trust app/Domain/Core/Services/HandleService.php
bcc-trust app/Domain/Core/REST/MyProfileFieldsEndpoint.php
bcc-trust app/Domain/Core/REST/MyPrivacyEndpoint.php
bcc-trust app/Domain/Core/Support/ProfileSectionVisibility.php
bcc-trust app/Domain/Core/REST/MyReportsEndpoint.php
bcc-trust app/Domain/Disputes/Repositories/UserReportRepository.php
bcc-trust app/Domain/Core/Repositories/ContentReportRepository.php
bcc-trust app/Domain/Core/REST/AdminReportsEndpoint.php
bcc-trust app/Domain/Disputes/Admin/ReportListTable.php
bcc-trust app/Domain/Core/Services/Admin/ModerationService.php
bcc-trust app/Domain/Core/Services/ModerationQueueService.php
bcc-trust app/Domain/Core/Repositories/AdminDashboardRepository.php
bcc-trust app/Domain/Core/Repositories/PushSubscriptionRepository.php
bcc-trust app/Domain/Core/Repositories/DeviceFingerprintRepository.php
bcc-trust app/Domain/Core/Repositories/VerificationRepository.php
bcc-trust app/Domain/Core/Repositories/UserInfoRepository.php
bcc-trust app/Domain/Core/Services/UserLifecycleService.php
bcc-trust app/Domain/Core/Repositories/UserMetaSwapRepository.php
bcc-trust app/Domain/Core/Controllers/UserStatusController.php
bcc-trust app/Domain/Core/Services/UserSyncService.php
bcc-trust app/Domain/Core/Services/MemberErasureService.php
bcc-trust app/Domain/Core/Repositories/MemberBanRepository.php
bcc-trust app/Domain/Core/Repositories/SuspensionRepository.php
bcc-trust app/Domain/Core/Integration/PeepSoBanListener.php
bcc-trust app/Domain/Core/Repositories/AuditLogRepository.php
bcc-trust app/Domain/Core/Support/PeepSoChatPrefs.php
bcc-trust app/Domain/Core/Support/NotificationPrefs.php
bcc-trust app/Domain/Core/REST/NotificationsEndpoint.php
bcc-trust app/Domain/Core/Repositories/NotificationRepository.php
bcc-trust app/Domain/Core/Services/NotificationViewService.php
bcc-trust app/Domain/Core/Services/DigestService.php
bcc-trust app/Domain/Onchain/Services/NftGroupGateService.php
bcc-trust app/Domain/Onchain/Services/NftGroupReconcileSweepService.php
bcc-trust app/Domain/Onchain/Services/ValidatorGroupRevokeService.php
bcc-trust app/Domain/Core/Support/GroupInteractionGate.php
bcc-trust app/Domain/Core/Services/GroupJoinRequestService.php
bcc-trust app/Domain/Core/Support/GroupLeaveGuard.php
bcc-trust app/Domain/Core/Services/GroupMembersService.php
bcc-trust app/Domain/Core/Support/GroupRole.php
bcc-trust app/Domain/Onchain/REST/HolderGroupsEndpoint.php
bcc-trust app/Domain/Core/REST/MyGroupsEndpoint.php
bcc-trust app/Domain/Core/REST/UserGroupsEndpoint.php
bcc-trust app/Domain/Onchain/REST/ValidatorGroupsEndpoint.php
bcc-trust app/Domain/Onchain/REST/PageDelegatorGroupEndpoint.php
bcc-trust app/Domain/Core/Services/GroupsService.php
bcc-trust app/Domain/Onchain/Services/DelegationEligibilityService.php
bcc-trust app/Domain/Onchain/Services/HoldingsService.php
bcc-trust app/Domain/Onchain/Services/GateIdentityResolver.php
bcc-trust app/Domain/Core/Support/PublicAllPolicy.php
bcc-trust app/Domain/Core/Support/MemberTargetAccess.php
bcc-trust app/Domain/Core/Support/PublicIdentity.php
bcc-trust app/Domain/Core/Repositories/PublicIndexRepository.php
bcc-trust app/Domain/Core/Services/PublicProfileIndex.php
bcc-trust app/Domain/Core/Repositories/PublicExclusionRepository.php
bcc-trust app/Domain/Core/Support/PeepSoNameParts.php
bcc-trust app/Domain/Core/Repositories/UserMiniRepository.php
bcc-trust app/Domain/Core/Support/PeepSoFriendGate.php
bcc-trust app/Domain/Core/Support/RestrictedGroups.php
bcc-trust app/Domain/Core/Services/Feed/ViewerExclusions.php
bcc-trust app/Domain/Core/Support/MemberSearchCandidates.php
bcc-trust app/Domain/Core/Services/Mentions/MentionSearchService.php
bcc-trust app/Domain/Core/Announcements/AnnouncementCapabilityResolver.php
bcc-trust app/Domain/Core/Support/SiteRequestSignature.php
bcc-trust app/Domain/Onchain/REST/HeliusWebhookEndpoint.php
bcc-trust app/Domain/Onchain/REST/IndexerTickEndpoint.php
bcc-trust app/Domain/Core/REST/DigestUnsubscribeEndpoint.php
bcc-trust app/Domain/Core/Support/CorsPolicy.php
bcc-trust includes/early-preflight.php
bcc-trust app/Domain/Core/Support/FrontendOrigin.php
bcc-trust app/Domain/Core/Support/FrontendRedirect.php
bcc-trust app/Domain/Core/Support/InternalPath.php
bcc-trust app/Domain/Core/Support/Encryption.php
bcc-trust app/Domain/Onchain/Support/AlchemyEndpoint.php
bcc-trust app/Domain/Onchain/Support/HeliusEndpoint.php
bcc-trust app/Domain/Onchain/Support/ProviderConfigStatus.php
bcc-trust app/Domain/Onchain/Support/EndpointDescriptor.php
bcc-trust app/Domain/Core/Repositories/RateLimitRepository.php
bcc-trust includes/config/limits.php
bcc-trust app/Domain/Onchain/Admin/AdminActionSupport.php
bcc-trust app/Infrastructure/EdgeCache.php
bcc-core .github/workflows/deploy.yml
bcc-core scripts/.htaccess
bcc-core .htaccess
bcc-core src/Crypto/EthSignatureVerifier.php
bcc-core src/Http/SafeHttpClient.php
bcc-core src/Log/Logger.php
bcc-core src/Mail/BccMailer.php
bcc-core src/Security/Throttle.php
bcc-core src/Admin/ApiKeysPage.php
bcc-core src/Admin/DeveloperPage.php
bcc-core src/Support/AuthHeader.php
bcc-core src/Support/AuthorizationHeader.php
bcc-core src/Wallet/ChallengeRepository.php
bcc-core src/Permissions/Permissions.php
bcc-core src/Contracts/SuspensionUnknownException.php
bcc-core src/Rest/IdentityEndpoint.php
bcc-core src/Contracts/PageOwnerResolverInterface.php
bcc-core src/PeepSo/PeepSoMessageWriter.php
bcc-core src/PeepSo/PeepSoBlockWriter.php
bcc-core src/PeepSo/PeepSoMemberEraser.php
bcc-core src/Repositories/PeepSoMemberErasureRepository.php
bcc-core src/Repositories/PeepSoGroupPrivacy.php
bcc-core src/PeepSo/DefaultPostAudience.php
bcc-core src/Feed/PostVisibilityLevel.php
bcc-core src/Feed/GroupSyndicationGate.php
bcc-core src/Repositories/UserMetaRepository.php
bcc-core src/PeepSo/PeepSoStoredAddress.php
bcc-core src/Media/MemberFileRemover.php
bcc-core src/Media/MemberFolders.php
bcc-core src/Support/FrontendOriginConfig.php
bcc-core src/Support/HeadlessOrigin.php
bcc-core src/PeepSo/PeepSoGroupWriter.php
bcc-core src/Repositories/PeepSoGroupMembershipWriteRepository.php
bcc-core src/Repositories/PeepSoActivityRepository.php
bcc-search .github/workflows/deploy.yml
bcc-search app/Services/UserSearchService.php
bcc-search app/DTO/UserDTO.php
bcc-search app/Repositories/GroupSearchRepository.php
bcc-search app/DTO/GroupDTO.php
Blue-collar-crypto .github/workflows/site-url-guard.yml
Blue-collar-crypto .claude/agents/qa-engineer.md
Blue-collar-crypto .claude/hooks/bash-guard.mjs
Blue-collar-crypto .claude/settings.json
Blue-collar-crypto .mcp.json
Blue-collar-crypto .gitignore
Blue-collar-crypto .claude/skills/merge-gate/SKILL.md
Blue-collar-crypto .claude/skills/pr-review/SKILL.md
Blue-collar-crypto docs/ai/HANDOFF.md
Blue-collar-crypto docs/ai/SECURITY.md
Blue-collar-crypto scripts/review-record-check.php
Blue-collar-crypto scripts/auth-cache-isolation-probe.sh
Blue-collar-crypto scripts/dependency-audit.sh
Blue-collar-crypto scripts/phpcs/bcc-security.xml
PATHS
# Ordinary files, near misses, scores, and a plugin's own tests and docs: one review.
while read -r repo paths; do
  OPEN plain "$repo" "$OKA"; read -ra list <<<"$paths"; withfiles plain "${list[@]}"
  [[ $(run plain) -eq 0 ]] && ok || bad "an ordinary $repo PR needed two reviews: $(grep 'reviewers needed' "$tmp/plain.out")"
done <<'PATHS'
bcc-trust bcc-trust.php composer.json .github/workflows/ci.yml .github/dependabot.yml docs/wallets.md tests/Unit/WalletLinkTest.php
bcc-trust app/Domain/Core/Services/TrustScoreService.php app/Domain/Core/Security/TrustGraph.php app/Domain/Core/Security/TransactionManager.php app/Domain/Core/Services/ContributionRecoveryEvaluator.php
bcc-trust app/Domain/Core/Services/AuthorBadgeResolver.php app/Domain/Core/Support/AuthoredPostKinds.php app/Domain/Core/Repositories/AdjudicationClaimRepository.php app/Domain/Core/Repositories/OptionClaimRepository.php
bcc-trust app/Domain/Onchain/Services/SolanaCollectionAuthority.php app/Domain/Core/ValueObjects/GroupVerification.php app/Domain/Core/Services/Feed/BlogStatusTransitionHandler.php app/Domain/Onchain/Admin/ChainsPage.php app/Domain/Core/REST/FeedEndpoint.php app/Domain/Core/Services/DesignInspector.php app/Domain/Core/Support/UnclaimedValidators.php app/Domain/Disputes/Services/DisputeNotificationService.php app/Domain/Core/Announcements/AnnouncementModerationPolicy.php app/Domain/Onchain/Services/HallProvisioningService.php
bcc-core bcc-core.php .github/dependabot.yml .github/workflows/ci.yml src/Feed/ActivityFeedService.php src/PeepSo/PeepSoStatusWriter.php src/Support/AuthorLine.php tests/Crypto/Bech32Test.php
bcc-search .github/dependabot.yml .github/workflows/ci.yml app/Controllers/SearchController.php app/Support/QueryQualityGate.php tests/Unit/UserSearchServiceTest.php
Blue-collar-crypto docs/api-contract-v1.md docs/ai/CURRENT_STATE.md .github/dependabot.yml .github/workflows/ci.yml scripts/contract-parity-guard.php .claude/skills/ux-review/SKILL.md
PATHS
OPEN norepo some-other-repo "$OKA"
[[ $(run norepo) -eq 1 ]] && grep -q 'no path list for this repo' "$tmp/norepo.out" && ok || bad "a repo without a path list passed with one review"
OPEN fe2 bcc-frontend "$OKA" "$SECOND"; withfiles fe2 src/lib/auth.ts
[[ $(run fe2) -eq 0 ]] && ok || bad "a risky frontend PR with two independent reviewers rejected"
OPEN fesec bcc-frontend "$OKA" "$(rev $T2 security "$B" APPROVE "$HEAD")"; withfiles fesec src/lib/auth.ts
[[ $(run fesec) -eq 0 ]] && ok || bad "a security review by another agent did not count as the second one"
OPEN fesame bcc-frontend "$OKA" "$(rev $T2 security "$A" APPROVE "$HEAD")"; withfiles fesame src/lib/auth.ts
[[ $(run fesame) -eq 1 ]] && ok || bad "one agent's independent and security reviews counted as two reviewers"
OPEN feimpl bcc-frontend "$OKA" "$(rev $T2 security 'Codex email (OpenAI)' APPROVE "$HEAD")"; withfiles feimpl src/lib/auth.ts
[[ $(run feimpl) -eq 1 ]] && ok || bad "the implementer's security review counted"
OPEN seconly bcc-trust "$(rev $T2 security "$B" APPROVE "$HEAD")"
[[ $(run seconly) -eq 1 ]] && ok || bad "a security review alone passed"
for repo in bcc-frontend bcc-trust bcc-core bcc-search Blue-collar-crypto; do
  OPEN nofiles "$repo" "$OKA"; withfiles nofiles
  [[ $(run nofiles) -eq 1 ]] && ok || bad "a $repo PR with no readable file list passed with one review"
  grep -q 'file list could not be read' "$tmp/nofiles.out" && ok || bad "the unreadable file list is not named ($repo)"
done
OPEN flag bcc-trust "$OKA"
[[ $(two flag) -eq 1 ]] && ok || bad "--two-reviews passed with one review"
OPEN flag2 bcc-trust "$OKA" "$SECOND"
[[ $(two flag2) -eq 0 ]] && ok || bad "--two-reviews rejected two reviewers"
OPEN fesame2 bcc-trust "$OKA" "$(rev $T2 independent "$A" APPROVE "$HEAD")"
[[ $(two fesame2) -eq 1 ]] && ok || bad "two reviews under one name counted as two reviewers"

# --- fail closed on input
printf 'not json' > "$tmp/garbage.json"
[[ $(run garbage) -eq 2 ]] && ok || bad "unreadable snapshot did not exit 2"
php "$CHECK" >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "no arguments did not exit 2"
php "$CHECK" bcc-trust notanumber >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "non-numeric PR did not exit 2"

# --- live path through a fake gh that serves RAW GraphQL pages and applies the script's own jq filter
fake="$tmp/fake"; mkdir -p "$fake"
php -r 'echo json_encode(["number" => 7, "headRefOid" => $argv[1], "isDraft" => false, "state" => "OPEN", "body" => $argv[2], "changedFiles" => 1]);' "$HEAD" "$BOM$HANDOFF" > "$fake/view.json"
echo '[{"filename":"README.md"}]' > "$fake/files.json"
# gqlc <createdAt> <body> [association] [lastEditedAt|null] [isMinimized]: one GraphQL comment node
gqlc() { php -r 'echo json_encode(["createdAt" => $argv[1], "lastEditedAt" => ($argv[4] ?? "null") === "null" ? null : $argv[4],
  "isMinimized" => ($argv[5] ?? "false") === "true", "body" => $argv[2], "authorAssociation" => $argv[3] ?? "OWNER",
  "author" => ["login" => "someone"]], JSON_UNESCAPED_UNICODE);' "$@"; }
# gqlr <databaseId> <submittedAt> <body>: one GraphQL review node
gqlr() { php -r 'echo json_encode(["databaseId" => (int) $argv[1], "submittedAt" => $argv[2], "lastEditedAt" => null,
  "body" => $argv[3], "authorAssociation" => "OWNER", "author" => ["login" => "someone"]], JSON_UNESCAPED_UNICODE);' "$@"; }
# page <comments|reviews> <node-json...>: a raw GraphQL page
page() { local conn="$1"; shift; local list; list="$(IFS=,; echo "$*")"
  php -r 'echo json_encode(["data" => ["repository" => ["pullRequest" => [$argv[1] => ["pageInfo" => ["hasNextPage" => false, "endCursor" => null],
    "nodes" => json_decode("[" . $argv[2] . "]", true)]]]]], JSON_UNESCAPED_UNICODE);' "$conn" "$list" > "$fake/graphql-$conn.json"; }
GH="php scripts/tests/fixtures/review-record-check/fake-gh.php"
live() { BCC_GH_CMD="$GH" FAKE_GH_DIR="$fake" php "$CHECK" bcc-trust 7 2>&1; }
LIVEOK="$(gqlc $T1 "$BOM$(hdr independent "$A" APPROVE "$HEAD") ✅ looks good")"
page comments "$LIVEOK" "$(gqlc 2026-12-01T00:30:00Z 'Unrelated note with ✅ and … characters')"; page reviews
out="$(live)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "live path with BOM/multibyte comments and gh stderr noise did not PASS (rc=$rc): $out"
grep -q 'using BCC_GH_CMD=' <<<"$out" && ok || bad "a BCC_GH_CMD override was not announced"
page comments "$(gqlc $T1 "$(hdr independent "$A" APPROVE "$HEAD")" OWNER 2026-12-01T01:00:20Z)"
out="$(live)"; rc=$?
[[ $rc -eq 1 ]] && grep -q 'edited after posting' <<<"$out" && ok || bad "live path missed an edit (GraphQL lastEditedAt) (rc=$rc)"
page comments "$LIVEOK" "$(gqlc $T2 "$(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")" OWNER null true)"
out="$(live)"; rc=$?
[[ $rc -eq 0 ]] && grep -q 'hidden on GitHub' <<<"$out" && ok || bad "live path missed a hidden review (GraphQL isMinimized) (rc=$rc)"
page comments "$LIVEOK"; page reviews "$(gqlr 4242 $T2 "$(hdr independent "$B" 'CHANGES REQUESTED' "$HEAD")")"
out="$(live)"; rc=$?
[[ $rc -eq 1 ]] && grep -q 'pulls/7/reviews/4242' <<<"$out" && ok || bad "live path: a PR-review header did not block with its review id in the remedy (rc=$rc)"
out="$(BCC_GH_CMD="$GH" FAKE_GH_DIR="$fake" FAKE_GH_FAIL=1 php "$CHECK" bcc-trust 7 2>&1)"; rc=$?
[[ $rc -eq 2 ]] && ok || bad "gh failure did not exit 2 (rc=$rc)"

# --- live path, every repo: the file list decides how many reviews
page comments "$LIVEOK"; page reviews
view() { php -r 'echo json_encode(["number" => 7, "headRefOid" => $argv[1], "isDraft" => false, "state" => "OPEN", "body" => $argv[2], "changedFiles" => (int) $argv[3]]);' "$HEAD" "$HANDOFF" "$1" > "$fake/view.json"; }
fe() { BCC_GH_CMD="$GH" FAKE_GH_DIR="$fake" php "$CHECK" bcc-frontend 7 2>&1; }
view 1; echo '[{"filename":"src/components/feed/FeedTabs.tsx"}]' > "$fake/files.json"
out="$(fe)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "live: an ordinary frontend PR did not pass with one review (rc=$rc): $out"
echo '[{"filename":"app/Domain/Core/REST/AccountCredentialCheck.php"}]' > "$fake/files.json"
out="$(live)"; rc=$?
[[ $rc -eq 1 ]] && grep -q 'risky paths: app/Domain/Core/REST/AccountCredentialCheck.php' <<<"$out" && ok || bad "live: a risky backend PR passed with one review (rc=$rc): $out"
echo '[{"filename":"src/lib/format.ts","previous_filename":"src/lib/auth/safe-callback.ts"}]' > "$fake/files.json"
out="$(fe)"; rc=$?
[[ $rc -eq 1 ]] && grep -q 'risky paths: src/lib/auth/safe-callback.ts' <<<"$out" && ok || bad "live: a file renamed out of a risky path passed with one review (rc=$rc): $out"
view 2; echo '[{"filename":"src/components/feed/FeedTabs.tsx"}]' > "$fake/files.json"
out="$(fe)"; rc=$?
[[ $rc -eq 1 ]] && grep -q 'file list could not be read' <<<"$out" && ok || bad "live: a short file list passed with one review (rc=$rc)"
view 1; rm -f "$fake/files.json"
out="$(fe)"; rc=$?
[[ $rc -eq 1 ]] && grep -q 'file list could not be read' <<<"$out" && ok || bad "live: a failed file read passed with one review (rc=$rc)"

rm -rf "$tmp"
echo "review-record-check: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
