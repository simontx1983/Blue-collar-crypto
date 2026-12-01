#!/usr/bin/env bash
#
# Regression harness for scripts/review-record-check.php (decision logic only;
# --from-json snapshots, no network). It must PASS only when the required
# reviews are recorded on the PR at its current head, from an agent other than
# the implementer, and it must fail closed (exit 2) on unreadable input.

set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
CHECK="scripts/review-record-check.php"
tmp="$(mktemp -d)"
pass=0; fail=0
ok()  { pass=$((pass + 1)); }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }

HEAD=0123456789abcdef0123456789abcdef01234567
OLD=fedcba9876543210fedcba9876543210fedcba98
IMPL='- **Coordinator:** main agent (Anthropic). **Implementer:** Codex email (OpenAI). **Reviewers so far:** none'

# snap <name> <repo> <draft:true|false> <body> <comment-json-objects...>
snap() {
  local name="$1" repo="$2" draft="$3" body="$4"; shift 4
  local list; list="$(IFS=,; echo "$*")"
  php -r '
    $c = json_decode("[" . $argv[5] . "]", true);
    echo json_encode(["repo" => $argv[1], "number" => 7, "head" => $argv[2],
      "isDraft" => $argv[3] === "true", "state" => "OPEN", "body" => $argv[4], "comments" => $c]);
  ' "$repo" "$HEAD" "$draft" "$body" "$list" > "$tmp/$name.json"
}
# rev <created_at> <kind> <who> <verdict> <sha>
rev() {
  php -r 'echo json_encode(["created_at" => $argv[1],
    "body" => "**Review: {$argv[2]} · {$argv[3]} · {$argv[4]} @ `{$argv[5]}`**\n\nFindings: none."]);' "$@"
}
run() { php "$CHECK" --from-json "$tmp/$1.json" > "$tmp/$1.out" 2>&1; echo $?; }

# 1. one independent approval at the head, from someone else: PASS with a merge command
snap pass bcc-trust false "$IMPL" "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "$HEAD")"
[[ $(run pass) -eq 0 ]] && ok || bad "single independent approval not accepted"
grep -q -- "--match-head-commit $HEAD" "$tmp/pass.out" && ok || bad "merge command missing the checked head"

# 2. 8-character SHA prefix counts; a review of an older head does not
snap short bcc-trust false "$IMPL" "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "${HEAD:0:8}")"
[[ $(run short) -eq 0 ]] && ok || bad "8-char SHA prefix rejected"
snap stale bcc-trust false "$IMPL" "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "$OLD")"
[[ $(run stale) -eq 1 ]] && ok || bad "approval of an older head accepted"
grep -q 'older head' "$tmp/stale.out" && ok || bad "stale review not reported"

# 3. the implementer approving its own PR does not count
snap self bcc-trust false "$IMPL" "$(rev 2026-12-01T01:00:00Z independent 'Codex email (OpenAI)' APPROVE "$HEAD")"
[[ $(run self) -eq 1 ]] && ok || bad "implementer's own approval accepted"

# 4. changes requested at the head blocks, until the same reviewer approves later
snap changes bcc-trust false "$IMPL" \
  "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' 'CHANGES REQUESTED' "$HEAD")" \
  "$(rev 2026-12-01T02:00:00Z security 'Codex release_coordinator (OpenAI)' APPROVE "$HEAD")"
[[ $(run changes) -eq 1 ]] && ok || bad "open CHANGES REQUESTED not blocking"
snap fixed bcc-trust false "$IMPL" \
  "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' 'CHANGES REQUESTED' "$HEAD")" \
  "$(rev 2026-12-01T03:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "$HEAD")"
[[ $(run fixed) -eq 0 ]] && ok || bad "later approval by the same reviewer not accepted"

# 5. a later security review by the same agent keeps its earlier independent approval
snap twokinds bcc-trust false "$IMPL" \
  "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "$HEAD")" \
  "$(rev 2026-12-01T02:00:00Z security 'Claude subagent (Anthropic)' APPROVE "$HEAD")"
[[ $(run twokinds) -eq 0 ]] && ok || bad "security review overwrote the independent approval"

# 6. a security approval alone is not an independent review
snap seconly bcc-trust false "$IMPL" "$(rev 2026-12-01T01:00:00Z security 'Claude subagent (Anthropic)' APPROVE "$HEAD")"
[[ $(run seconly) -eq 1 ]] && ok || bad "security-only approval accepted as independent"

# 7. bcc-frontend needs two different approving reviewers
snap fe1 bcc-frontend false "$IMPL" "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "$HEAD")"
[[ $(run fe1) -eq 1 ]] && ok || bad "bcc-frontend merged on one review"
snap fe2 bcc-frontend false "$IMPL" \
  "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "$HEAD")" \
  "$(rev 2026-12-01T02:00:00Z independent 'Codex code-review session (OpenAI)' APPROVE "$HEAD")"
[[ $(run fe2) -eq 0 ]] && ok || bad "bcc-frontend with two reviewers rejected"

# 8. no Implementer line, a draft PR, a header quoted mid-comment: all FAIL
snap noimpl bcc-trust false "no handoff here" "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "$HEAD")"
[[ $(run noimpl) -eq 1 ]] && ok || bad "missing Implementer line accepted"
snap draft bcc-trust true "$IMPL" "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "$HEAD")"
[[ $(run draft) -eq 1 ]] && ok || bad "draft PR accepted"
quoted="$(php -r 'echo json_encode(["created_at" => "2026-12-01T01:00:00Z", "body" => "Relayed from another session:\n**Review: independent · Claude subagent (Anthropic) · APPROVE @ `" . $argv[1] . "`**"]);' "$HEAD")"
snap quoted bcc-trust false "$IMPL" "$quoted"
[[ $(run quoted) -eq 1 ]] && ok || bad "header that does not start the comment was counted"

# 9a. a header whose "·" separators were mangled to "?" by a non-UTF-8 shell still counts
mangled="$(php -r 'echo json_encode(["created_at" => "2026-12-01T01:00:00Z", "body" => "**Review: independent ? Codex privacy session (OpenAI) ? APPROVE @ `" . $argv[1] . "`**"]);' "$HEAD")"
snap mangled bcc-trust false "$IMPL" "$mangled"
[[ $(run mangled) -eq 0 ]] && ok || bad "header with encoding-mangled separators not counted"

# 9. a 6-character SHA is too short to name a head
snap tiny bcc-trust false "$IMPL" "$(rev 2026-12-01T01:00:00Z independent 'Claude subagent (Anthropic)' APPROVE "${HEAD:0:6}")"
[[ $(run tiny) -eq 1 ]] && ok || bad "6-char SHA accepted"

# 10. fail closed: unreadable snapshot and usage errors exit 2
printf 'not json' > "$tmp/garbage.json"
[[ $(run garbage) -eq 2 ]] && ok || bad "unreadable snapshot did not exit 2"
php "$CHECK" >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "no arguments did not exit 2"
php "$CHECK" bcc-trust notanumber >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "non-numeric PR did not exit 2"

rm -rf "$tmp"
echo "review-record-check: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
