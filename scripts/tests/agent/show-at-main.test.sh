#!/usr/bin/env bash
# Regression cases for scripts/agent/show-at-main.sh (+ show-at-main.php): a
# bounded read of one file at a git ref. Runs against a fixture git repository
# standing in for the bcc-core checkout (BCC_PLUGINS_DIR); no network.
#
# Cases: every selector has a positive control (--lines, --heading with nested
# sub-headings kept and the next same-level heading excluded, --route through
# the shared contract parser, --grep with merged context blocks, --symbol for
# TS and PHP); a selector that matches nothing is exit 1 and says so; the
# --max-chars bound cuts at a line end with a next= hint; a missing path lists
# the parent folder and exits 1; a binary file and an unknown ref exit 2; the
# working tree is never read (a dirty edit does not show); a fetch failure is
# exit 2 unless --no-fetch; the output names no local directory.
set -u
cd "$(dirname "$0")/../../.."
pass=0; fail=0
ok()  { pass=$((pass+1)); }
bad() { fail=$((fail+1)); echo "FAIL: $1"; }
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
export BCC_PLUGINS_DIR="$tmp/plugins"
repo="$BCC_PLUGINS_DIR/bcc-core"; mkdir -p "$repo/docs" "$repo/src"
has() { grep -qxF "$2" <<<"$1" || bad "$3 (missing line: $2)"; }

cat > "$repo/docs/guide.md" <<'EOF'
# Guide

Intro line.

## Section A

A body line 1.
A body line 2.

### A.1 detail

Nested detail line.

#### `GET /bcc/v1/widgets/{id}`

Route body: returns one widget.

#### `POST /bcc/v1/widgets` · `DELETE /bcc/v1/widgets/:id`

Two-verb heading body.

## Section B

B body.
Needle one here.
Filler.
Filler.
Filler.
Needle two here.
Last line.
EOF
cat > "$repo/src/a.ts" <<'EOF'
import x from "y";
export interface Widget { id: string }
export function makeWidget(id: string): Widget { return { id }; }
const helper = 1;
EOF
printf '<?php\nfinal class WidgetRepo\n{\n    public function find(): void {}\n}\n' > "$repo/src/Repo.php"
printf 'bin\0ary\n' > "$repo/bin.dat"
git -C "$repo" init -q && git -C "$repo" -c core.autocrlf=false -c user.email=t@t -c user.name=t add -A && git -C "$repo" -c core.autocrlf=false -c user.email=t@t -c user.name=t commit -q -m fixture
SHA="$(git -C "$repo" rev-parse HEAD)"
echo "A body line 1 EDITED IN THE WORKING TREE" >> "$repo/docs/guide.md"   # must never show
N="$(git -C "$repo" show HEAD:docs/guide.md | wc -l | tr -d ' ')"
run() { bash scripts/agent/show-at-main.sh --repo bcc-core --no-fetch --ref HEAD "$@" 2>"$tmp/err"; }

# 1. --lines
out="$(run --path docs/guide.md --lines 5,8)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "--lines exit $rc"
has "$out" "repo=bcc-core path=docs/guide.md ref=$SHA selector=lines=5,8 lines=5-8 of $N chars=$(printf '## Section A\n\nA body line 1.\nA body line 2.\n' | wc -c | tr -d ' ') of $(git -C "$repo" show HEAD:docs/guide.md | wc -c | tr -d ' ')" "--lines header"
has "$out" "A body line 2." "--lines body"
has "$out" "show-at-main: exit=0 lines=5-8/$N truncated=no" "--lines verdict"
grep -q 'EDITED IN THE WORKING TREE' <<<"$out" && bad "the working tree must never be read" || ok
grep -qF "$tmp" <<<"$out" && bad "a local directory leaked into stdout" || ok
out="$(run --path docs/guide.md --lines 30,)"; has "$out" "Last line." "--lines a, reads to the end"
out="$(run --path docs/guide.md --lines 99)"; [[ $? -eq 1 ]] && has "$out" "show-at-main: exit=1 matched=0 of $N lines scanned (starts past the end)" "lines past end" && ok || bad "lines past the end must exit 1"

# 2. --heading: the section with its nested sub-headings, up to the next same-level heading
out="$(run --path docs/guide.md --heading "Section A")"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "--heading exit $rc"
has "$out" "## Section A" "heading line" ; has "$out" "### A.1 detail" "nested heading kept"; has "$out" "Two-verb heading body." "deeper section kept"
grep -q '^## Section B' <<<"$out" && bad "the next same-level heading must not be included" || ok
grep -q '^B body' <<<"$out" && bad "the next section's body must not be included" || ok
out="$(run --path docs/guide.md --heading "a.1 DETAIL")"; has "$out" "Nested detail line." "heading match is case-insensitive"
grep -q 'GET /bcc/v1/widgets' <<<"$out" && ok || bad "a level-3 section keeps its level-4 children"
out="$(run --path docs/guide.md --heading "Section Z")"; rc=$?
[[ $rc -eq 1 ]] && has "$out" "show-at-main: exit=1 matched=0 of $N lines scanned" "no-match verdict" && ok || bad "no heading match must exit 1 (got $rc)"

# 3. --route through the shared contract parser (both heading shapes)
out="$(run --path docs/guide.md --route "GET /bcc/v1/widgets/{id}")"; rc=$?
[[ $rc -eq 0 ]] && has "$out" "Route body: returns one widget." "route section" && ok || bad "--route exit $rc"
grep -q 'Two-verb heading body' <<<"$out" && bad "the route section ends at the next level-4 heading" || ok
out="$(run --path docs/guide.md --route "delete /bcc/v1/widgets/:id")"; has "$out" "Two-verb heading body." "second verb of a two-verb heading, case-insensitive method"
out="$(run --path docs/guide.md --route "GET /bcc/v1/widgets/:id")"; has "$out" "Route body: returns one widget." "{id} and :id are the same route"
out="$(run --path docs/guide.md --route "GET /bcc/v1/nothing")"; rc=$?
[[ $rc -eq 1 ]] && grep -q 'selector=route=GET /bcc/v1/nothing (3 route headings in the file)' <<<"$out" && ok || bad "unknown route must exit 1 and count the headings (got $rc)"

# 4. --grep with context; touching blocks merge
out="$(run --path docs/guide.md --grep 'Needle' --context 1)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "--grep exit $rc"
has "$out" "Needle one here." "grep first"; has "$out" "Needle two here." "grep second"; grep -qx -e "--" <<<"$out" && ok || bad "block separator"
grep -q '^## Section A' <<<"$out" && bad "grep must not print unrelated lines" || ok
out="$(run --path docs/guide.md --grep 'Needle' --context 3)"; [[ "$(grep -c '^--$' <<<"$out")" == "0" ]] && ok || bad "touching context blocks must merge"
out="$(run --path docs/guide.md --grep 'zzz')"; [[ $? -eq 1 ]] && ok || bad "grep with no match must exit 1"
run --path docs/guide.md --grep '(' >/dev/null; [[ $? -eq 2 ]] && ok || bad "invalid regex must exit 2"

# 5. --symbol for TS and PHP
out="$(run --path src/a.ts --symbol makeWidget)"; has "$out" 'export function makeWidget(id: string): Widget { return { id }; }' "TS symbol"
out="$(run --path src/a.ts --symbol Widget)"; has "$out" 'export interface Widget { id: string }' "TS interface"
out="$(run --path src/Repo.php --symbol WidgetRepo)"; has "$out" 'final class WidgetRepo' "PHP class"
out="$(run --path src/a.ts --symbol Nope)"; [[ $? -eq 1 ]] && ok || bad "unknown symbol must exit 1"

# 6. --max-chars cuts at a line end with a next= hint
out="$(run --path docs/guide.md --lines 1, --max-chars 200)"; rc=$?
[[ $rc -eq 0 ]] && ok || bad "truncated read exit $rc"
grep -q '^show-at-main: exit=0 lines=1-[0-9]*/'"$N"' truncated=yes next=--lines [0-9]*,'"$N"'$' <<<"$out" && ok || bad "truncation verdict: $(grep '^show-at-main' <<<"$out")"
body="$(sed '1d;$d' <<<"$out")"; [[ ${#body} -le 200 ]] && ok || bad "body over --max-chars (${#body})"
nextline="$(sed -n 's/.*next=--lines \([0-9]*\),.*/\1/p' <<<"$out")"; shownto="$(sed -n 's/^show-at-main: exit=0 lines=1-\([0-9]*\).*/\1/p' <<<"$out")"
[[ "$nextline" == "$((shownto + 1))" ]] && ok || bad "next= must start right after the last shown line ($nextline vs $shownto)"
run --path docs/guide.md --lines 1, --max-chars 50000 >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "--max-chars over the ceiling must exit 2"

# 7. missing path lists the parent folder; binary and unknown ref exit 2
out="$(run --path docs/nope.md --lines 1,2)"; rc=$?
[[ $rc -eq 1 ]] && has "$out" "  guide.md" "parent listing" && has "$out" "show-at-main: exit=1 missing=docs/nope.md ref=$SHA" "missing verdict" && ok || bad "missing path must exit 1 with a listing (got $rc)"
out="$(run --path bin.dat --lines 1,2)"; rc=$?
[[ $rc -eq 2 ]] && has "$out" "show-at-main: exit=2 binary=bin.dat ref=$SHA" "binary verdict" && ok || bad "binary must exit 2 (got $rc)"
out="$(bash scripts/agent/show-at-main.sh --repo bcc-core --no-fetch --ref nope/branch --path docs/guide.md --lines 1,2 2>/dev/null)"; rc=$?
[[ $rc -eq 2 ]] && has "$out" "show-at-main: exit=2 unknown_ref ref=nope/branch repo=bcc-core" "unknown ref verdict" && ok || bad "unknown ref must exit 2 (got $rc)"

# 8. fetch: no remote → exit 2 without --no-fetch; a dirty path argument and usage errors exit 2
out="$(bash scripts/agent/show-at-main.sh --repo bcc-core --path docs/guide.md --lines 1,2 2>/dev/null)"; rc=$?
[[ $rc -eq 2 ]] && has "$out" "show-at-main: exit=2 fetch_failed repo=bcc-core" "fetch failure verdict" && ok || bad "fetch failure must exit 2 (got $rc)"
run --path ../etc/passwd --lines 1,2 >/dev/null; [[ $? -eq 2 ]] && ok || bad "a path with .. must exit 2"
run --path docs/guide.md >/dev/null; [[ $? -eq 2 ]] && ok || bad "no selector must exit 2"
run --path docs/guide.md --lines 1,2 --heading x >/dev/null; [[ $? -eq 2 ]] && ok || bad "two selectors must exit 2"
bash scripts/agent/show-at-main.sh --repo nope --path x --lines 1 >/dev/null 2>&1; [[ $? -eq 2 ]] && ok || bad "unknown repo must exit 2"

echo "show-at-main tests: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
