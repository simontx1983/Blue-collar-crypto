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
HANDOFF=$'## Summary\nSee the `**Implementer:**` line below.\n\n## Handoff\n- **Coordinator:** main agent (Anthropic). **Implementer:** Codex email (OpenAI). **Reviewers so far:** none\n- **Done:** things'
A='Claude subagent (Anthropic)'
B='Codex code-review session (OpenAI)'

# snap <name> <repo> <draft> <state> <body> <comment-json-objects...>
snap() {
  local name="$1" repo="$2" draft="$3" state="$4" body="$5"; shift 5
  local list; list="$(IFS=,; echo "$*")"
  php -r '
    $c = json_decode("[" . $argv[6] . "]", true);
    echo json_encode(["repo" => $argv[1], "number" => 7, "head" => $argv[2],
      "isDraft" => $argv[3] === "true", "state" => $argv[4], "body" => $argv[5], "comments" => $c]);
  ' "$repo" "$HEAD" "$draft" "$state" "$body" "$list" > "$tmp/$name.json"
}
# rev <created_at> <kind> <who> <verdict> <sha> [association] [updated_at] [header-suffix]
rev() {
  php -r '
    [$_, $at, $kind, $who, $verdict, $sha] = $argv;
    $assoc = $argv[6] ?? "OWNER"; $upd = $argv[7] ?? $at; $suffix = $argv[8] ?? "";
    echo json_encode(["created_at" => $at, "updated_at" => $upd, "login" => "someone", "association" => $assoc,
      "body" => "**Review: {$kind} · {$who} · {$verdict} @ `{$sha}`**{$suffix}\n\nFindings: none."], JSON_UNESCAPED_UNICODE);
  ' "$@"
}
raw() { # raw <created_at> <first-line> [association]
  php -r 'echo json_encode(["created_at" => $argv[1], "updated_at" => $argv[1], "login" => "someone",
    "association" => $argv[3] ?? "OWNER", "body" => $argv[2] . "\n\nmore"], JSON_UNESCAPED_UNICODE);' "$@"
}
run() { php "$CHECK" --from-json "$tmp/$1.json" > "$tmp/$1.out" 2>&1; echo $?; }
OPEN() { snap "$1" "${2:-bcc-trust}" false OPEN "$HANDOFF" "${@:3}"; }

# --- core PASS and the merge command
OPEN pass bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run pass) -eq 0 ]] && ok || bad "single independent approval not accepted"
grep -q -- "--match-head-commit $HEAD" "$tmp/pass.out" && ok || bad "merge command missing the checked head"
grep -q 'implementer (Handoff): Codex email (OpenAI)$' "$tmp/pass.out" && ok || bad "implementer not read from the Handoff list item"

# --- SHA matching
OPEN short bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "${HEAD:0:8}")"
[[ $(run short) -eq 0 ]] && ok || bad "8-char SHA prefix rejected"
OPEN tiny bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "${HEAD:0:6}")"
[[ $(run tiny) -eq 1 ]] && ok || bad "6-char SHA accepted"
OPEN stale bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$OLD")"
[[ $(run stale) -eq 1 ]] && ok || bad "approval of an older head accepted"
OPEN staleblock bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$B" 'CHANGES REQUESTED' "$OLD")" "$(rev 2026-12-01T02:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run staleblock) -eq 0 ]] && ok || bad "an older head's CHANGES REQUESTED blocked the new head"
grep -q "$B (independent) requested changes at older head" "$tmp/staleblock.out" && ok || bad "older-head CHANGES REQUESTED not named"

# --- implementer: from the Handoff list only; missing, duplicated, placeholder all FAIL
OPEN self bcc-trust "$(rev 2026-12-01T01:00:00Z independent 'Codex email (OpenAI)' APPROVE "$HEAD")"
[[ $(run self) -eq 1 ]] && ok || bad "implementer's own approval accepted"
snap prose bcc-trust false OPEN 'Summary: the `**Implementer:**` line is parsed.' "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run prose) -eq 1 ]] && ok || bad "Implementer mentioned only in prose was accepted"
snap dup bcc-trust false OPEN $'## Handoff\n- **Implementer:** X (OpenAI)\n- **Implementer:** Y (Anthropic)' "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run dup) -eq 1 ]] && ok || bad "duplicated Implementer lines accepted"
snap placeholder bcc-trust false OPEN $'## Handoff\n- **Implementer:** <agent + provider>   **Reviewers so far:** none' "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run placeholder) -eq 1 ]] && ok || bad "template placeholder accepted as the implementer"
snap outside bcc-trust false OPEN $'## Notes\n- **Implementer:** X (OpenAI)\n\n## Handoff\n- **Done:** y' "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run outside) -eq 1 ]] && ok || bad "Implementer line outside the Handoff section accepted"

# --- verdict history: CHANGES REQUESTED blocks; later APPROVE clears; COMMENT replaces nothing; order is by time
OPEN changes bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T02:00:00Z security "$B" 'CHANGES REQUESTED' "$HEAD")"
[[ $(run changes) -eq 1 ]] && ok || bad "open CHANGES REQUESTED did not block a PR that otherwise passes"
OPEN fixed bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" 'CHANGES REQUESTED' "$HEAD")" "$(rev 2026-12-01T03:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run fixed) -eq 0 ]] && ok || bad "later approval by the same reviewer not accepted"
OPEN unsorted bcc-trust "$(rev 2026-12-01T03:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T01:00:00Z independent "$A" 'CHANGES REQUESTED' "$HEAD")"
[[ $(run unsorted) -eq 0 ]] && ok || bad "verdicts not ordered by time (newer APPROVE listed first)"
OPEN unsorted2 bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T03:00:00Z independent "$A" 'CHANGES REQUESTED' "$HEAD")"
[[ $(run unsorted2) -eq 1 ]] && ok || bad "newer CHANGES REQUESTED did not win over an older APPROVE"
OPEN commentafterblock bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$B" APPROVE "$HEAD")" "$(rev 2026-12-01T02:00:00Z independent "$A" 'CHANGES REQUESTED' "$HEAD")" "$(rev 2026-12-01T03:00:00Z independent "$A" COMMENT "$HEAD")"
[[ $(run commentafterblock) -eq 1 ]] && ok || bad "a later COMMENT cleared a CHANGES REQUESTED"
OPEN commentafterok bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T02:00:00Z independent "$A" COMMENT "$HEAD")"
[[ $(run commentafterok) -eq 0 ]] && ok || bad "a later COMMENT dropped an approval"
OPEN twokinds bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T02:00:00Z security "$A" APPROVE "$HEAD")"
[[ $(run twokinds) -eq 0 ]] && ok || bad "a security review overwrote the same agent's independent approval"
OPEN seconly bcc-trust "$(rev 2026-12-01T01:00:00Z security "$A" APPROVE "$HEAD")"
[[ $(run seconly) -eq 1 ]] && ok || bad "security-only approval accepted as independent"

# --- headers: must start the comment; malformed FAILS; mangled separators and trailing text still parse
OPEN quoted bcc-trust "$(raw 2026-12-01T01:00:00Z 'Relayed from another session:')"
[[ $(run quoted) -eq 1 ]] && ok || bad "comment without a header counted"
OPEN blockquote bcc-trust "$(raw 2026-12-01T01:00:00Z "> **Review: independent · $A · APPROVE @ \`$HEAD\`**")"
[[ $(run blockquote) -eq 1 ]] && ok || bad "blockquoted header counted as a review"
OPEN quotebeside bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(raw 2026-12-01T02:00:00Z "> **Review: independent · $B · CHANGES REQUESTED @ \`$HEAD\`**")"
[[ $(run quotebeside) -eq 0 ]] && ok || bad "a blockquoted copy of a review blocked the merge"
OPEN embedded bcc-trust "$(raw 2026-12-01T01:00:00Z "**Review note:** see **Review: independent · $A · APPROVE @ \`$HEAD\`**")"
[[ $(run embedded) -eq 1 ]] && ok || bad "a header embedded mid-line was counted"
OPEN malformed bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(raw 2026-12-01T02:00:00Z "**Review: independent · $B · REQUEST CHANGES @ \`$HEAD\`**")"
[[ $(run malformed) -eq 1 ]] && ok || bad "malformed review header ignored instead of failing"
OPEN nobackticks bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(raw 2026-12-01T02:00:00Z "**Review: independent · $B · CHANGES REQUESTED @ $HEAD**")"
[[ $(run nobackticks) -eq 1 ]] && ok || bad "header without backticks ignored instead of failing"
OPEN mangled bcc-trust "$(raw 2026-12-01T01:00:00Z "**Review: independent ? $A ? APPROVE @ \`$HEAD\`**")"
[[ $(run mangled) -eq 0 ]] && ok || bad "header with encoding-mangled separators not counted"
OPEN tick bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD" OWNER 2026-12-01T01:00:00Z ' ✅')"
[[ $(run tick) -eq 0 ]] && ok || bad "header line containing U+2705 not counted"
OPEN tickblock bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T02:00:00Z independent "$B" 'CHANGES REQUESTED' "$HEAD" OWNER 2026-12-01T02:00:00Z ' ✅')"
[[ $(run tickblock) -eq 1 ]] && ok || bad "CHANGES REQUESTED header containing U+2705 ignored"

# --- authorship and edits
OPEN outsider bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD" NONE)"
[[ $(run outsider) -eq 1 ]] && ok || bad "approval by an account without write access counted"
grep -q 'ignored a review header by @someone (NONE)' "$tmp/outsider.out" && ok || bad "ignored outsider header not reported"
OPEN outsiderblock bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T02:00:00Z independent 'Drive-by (X)' 'CHANGES REQUESTED' "$HEAD" CONTRIBUTOR)"
[[ $(run outsiderblock) -eq 0 ]] && ok || bad "an outsider's CHANGES REQUESTED blocked the merge"
OPEN edited bcc-trust "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD" OWNER 2026-12-01T05:00:00Z)"
[[ $(run edited) -eq 1 ]] && ok || bad "approval edited after posting was counted"

# --- PR state
snap draft bcc-trust true OPEN "$HANDOFF" "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run draft) -eq 1 ]] && ok || bad "draft PR accepted"
snap merged bcc-trust false MERGED "$HANDOFF" "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run merged) -eq 1 ]] && ok || bad "merged/closed PR accepted"

# --- bcc-frontend: two INDEPENDENT approving reviewers, repo name case-insensitive
OPEN fe1 bcc-frontend "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run fe1) -eq 1 ]] && ok || bad "bcc-frontend merged on one review"
OPEN fecase BCC-Frontend "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run fecase) -eq 1 ]] && ok || bad "BCC-Frontend (other case) merged on one review"
OPEN fe2 bcc-frontend "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T02:00:00Z independent "$B" APPROVE "$HEAD")"
[[ $(run fe2) -eq 0 ]] && ok || bad "bcc-frontend with two independent reviewers rejected"
OPEN fesec bcc-frontend "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T02:00:00Z security "$B" APPROVE "$HEAD")"
[[ $(run fesec) -eq 1 ]] && ok || bad "bcc-frontend accepted one independent + one security approval"
OPEN fesame bcc-frontend "$(rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD")" "$(rev 2026-12-01T02:00:00Z independent "$A" APPROVE "$HEAD")"
[[ $(run fesame) -eq 1 ]] && ok || bad "two reviews under one name counted as two reviewers"

# --- fail closed on input
printf 'not json' > "$tmp/garbage.json"
[[ $(run garbage) -eq 2 ]] && ok || bad "unreadable snapshot did not exit 2"
php "$CHECK" >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "no arguments did not exit 2"
php "$CHECK" bcc-trust notanumber >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "non-numeric PR did not exit 2"

# --- live path through a fake gh: multibyte bodies, stderr noise, pagination lines, gh failure
fake="$tmp/fake"; mkdir -p "$fake"
php -r 'echo json_encode(["number" => 7, "headRefOid" => $argv[1], "isDraft" => false, "state" => "OPEN", "body" => $argv[2]]);' "$HEAD" "$HANDOFF" > "$fake/view.json"
{ rev 2026-12-01T01:00:00Z independent "$A" APPROVE "$HEAD" OWNER 2026-12-01T01:00:00Z ' ✅ looks good'; echo
  raw 2026-12-01T00:30:00Z 'Unrelated note with ✅ and … characters'; echo; } > "$fake/issues.jsonl"
: > "$fake/reviews.jsonl"
out="$(BCC_GH_CMD="php scripts/tests/fixtures/review-record-check/fake-gh.php" FAKE_GH_DIR="$fake" php "$CHECK" bcc-trust 7 2>&1)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "live path with multibyte comments and gh stderr noise did not PASS (rc=$rc): $out"
out="$(BCC_GH_CMD="php scripts/tests/fixtures/review-record-check/fake-gh.php" FAKE_GH_DIR="$fake" FAKE_GH_FAIL=1 php "$CHECK" bcc-trust 7 2>&1)"; rc=$?
[[ $rc -eq 2 ]] && ok || bad "gh failure did not exit 2 (rc=$rc)"

rm -rf "$tmp"
echo "review-record-check: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
