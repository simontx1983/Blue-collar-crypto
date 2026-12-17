#!/usr/bin/env bash
# Regression cases for scripts/agent/retire-worktree.py: it must refuse whatever
# could lose work, and removing a worktree must leave every link target intact.
# Builds a throwaway umbrella with the five checkouts; no network, no token.
set -u
cd "$(dirname "$0")/../../.."
src="$PWD/scripts/agent/retire-worktree.py"
pass=0; fail=0
ok()  { pass=$((pass+1)); }
bad() { fail=$((fail+1)); echo "FAIL: $1"; echo "$out" | sed 's/^/    /'; }
py="$(command -v python3 || command -v python)"
"$py" -c 1 2>/dev/null || py="$(command -v python)"
tmp="$(cd "$(mktemp -d)" && pwd -P)"
cleanup() { "$py" - "$tmp" <<'PY'
import os, shutil, stat, sys
top = sys.argv[1]
for d, dirs, _ in os.walk(top):  # unlink every link first, so no delete can follow one
    for n in list(dirs):
        p = os.path.join(d, n); st = os.lstat(p)
        if stat.S_ISLNK(st.st_mode): os.unlink(p); dirs.remove(n)
        elif getattr(st, "st_file_attributes", 0) & 0x400: os.rmdir(p); dirs.remove(n)
def again(f, p, _): os.chmod(p, 0o700); f(p)
shutil.rmtree(top, onerror=again)
PY
}
trap cleanup EXIT
link() { "$py" -c '
import os, sys
t, l = map(os.path.abspath, sys.argv[1:])
if os.name == "nt":
    import _winapi; _winapi.CreateJunction(t, l)
else: os.symlink(t, l)' "$1" "$2"; }

export GIT_CONFIG_GLOBAL="$tmp/gitconfig" GIT_CONFIG_NOSYSTEM=1
git config --file "$tmp/gitconfig" user.email t@example.invalid
git config --file "$tmp/gitconfig" user.name test
git config --file "$tmp/gitconfig" init.defaultBranch main
U="$tmp/u"; P="$U/app/public/wp-content/plugins"; W="$U/.claude/worktrees"
for r in "$U" "$U/bcc-frontend" "$P/bcc-core" "$P/bcc-trust" "$P/bcc-search"; do
  mkdir -p "$r"; git init -q "$r"
  printf '/app\n/bcc-frontend\n/.claude/worktrees/\nnode_modules\n.env.local\n/notes\n' > "$r/.gitignore"
  echo tracked > "$r/file.txt"
  if [[ "$r" == "$U" ]]; then mkdir -p "$U/scripts/agent"; cp "$src" "$U/scripts/agent/"; fi
  git -C "$r" add -A; git -C "$r" commit -qm init
  git clone -q --bare "$r" "$tmp/$(basename "$r").git"
  git -C "$r" remote add origin "$tmp/$(basename "$r").git"; git -C "$r" fetch -q origin
done
mkdir -p "$W"
tool() { out="$("$py" "$U/scripts/agent/retire-worktree.py" "$@" 2>&1)"; rc=$?; }
refused() { [[ $rc -eq 1 && "$out" == *"REFUSED"*"$1"* ]] && ok || bad "$2 (exit $rc)"; }
new() { git -C "$1" worktree add -q --detach "$W/$2" origin/main; }

# refuses whatever could lose work
new "$U/bcc-frontend" a
echo x > "$W/a/new.txt";            tool "$W/a" --apply; refused "uncommitted or untracked" "untracked file"
rm "$W/a/new.txt"; echo x >> "$W/a/file.txt"; tool "$W/a" --apply; refused "uncommitted or untracked" "changed file"
git -C "$W/a" checkout -q -- file.txt; mkdir "$W/a/notes"; echo x > "$W/a/notes/n.md"
                                    tool "$W/a" --apply; refused "ignored files" "ignored notes"
rm -r "$W/a/notes"; git -C "$U/bcc-frontend" config status.showUntrackedFiles no; echo x > "$W/a/new.txt"
                                    tool "$W/a" --apply; refused "uncommitted or untracked" "untracked file git was told to hide"
git -C "$U/bcc-frontend" config --unset status.showUntrackedFiles; rm "$W/a/new.txt"
for f in assume-unchanged skip-worktree; do
  git -C "$W/a" update-index --$f file.txt; tool "$W/a" --apply; refused "not to report" "$f"
  git -C "$W/a" update-index --no-$f file.txt
done
echo KEY=mine > "$W/a/.env.local";  tool "$W/a" --apply; refused "ignored files" "an .env.local of its own"
cp "$W/a/.env.local" "$U/bcc-frontend/.env.local"
git -C "$W/a" commit -q --allow-empty -m local
                                    tool "$W/a" --apply; refused "not on GitHub" "unpushed commit"
local_sha="$(git -C "$W/a" rev-parse HEAD)"
git -C "$W/a" push -q origin HEAD:refs/heads/gone; git -C "$U/bcc-frontend" fetch -q origin
git -C "$tmp/bcc-frontend.git" update-ref -d refs/heads/gone
                                    tool "$W/a" --apply; refused "not on GitHub" "a branch deleted on the server, its tracking ref left behind"
git -C "$W/a" checkout -q origin/main; : > "$(git -C "$W/a" rev-parse --path-format=absolute --git-dir)/MERGE_HEAD"
                                    tool "$W/a" --apply; refused "unfinished" "a merge in progress"
rm "$(git -C "$W/a" rev-parse --path-format=absolute --git-dir)/MERGE_HEAD"; git -C "$U/bcc-frontend" worktree lock "$W/a"
                                    tool "$W/a" --apply; refused "locked" "locked worktree"
git -C "$U/bcc-frontend" worktree unlock "$W/a"; git -C "$U/bcc-frontend" config log.date bogus
                                    tool "$W/a" --apply; refused "failed" "a history that cannot be read is not an empty one"
git -C "$U/bcc-frontend" config --unset log.date
tool "$P/bcc-core" --apply;         refused "only worktrees under" "a main checkout"
tool "$W/a" --force;                refused "usage" "unknown flag"
[[ -f "$W/a/file.txt" ]] && ok || bad "a refusal must leave the worktree alone"

# refuses a worktree another one links into, and one reached through a link
mkdir "$W/a/node_modules"; echo keep > "$W/a/node_modules/keep.txt"
new "$U/bcc-frontend" b; link "$W/a/node_modules" "$W/b/node_modules"
tool "$W/a" --apply;                refused "other folders link into it" "shared node_modules"
mkdir -p "$W/plain/deep/er"; link "$W/a/node_modules" "$W/plain/deep/er/nm"; unlink_() { "$py" -c 'import os,sys; (os.rmdir if os.name=="nt" else os.unlink)(sys.argv[1])' "$1"; }
unlink_ "$W/b/node_modules"; tool "$W/a" --apply; refused "plain" "a link deep in a plain folder"
unlink_ "$W/plain/deep/er/nm"; rm -r "$W/a/node_modules"; link "$P/bcc-core" "$W/a/node_modules"; link "$W/a/node_modules" "$W/plain/hop"
                                    tool "$W/a" --apply; refused "plain" "a link through this worktree's own link"
unlink_ "$W/plain/hop"; unlink_ "$W/a/node_modules"; mkdir "$W/a/node_modules"; echo keep > "$W/a/node_modules/keep.txt"
link "$W/a/node_modules" "$W/b/node_modules"
link "$W/a" "$W/alias"; tool "$W/alias" --apply; refused "itself a link" "a linked path"
unlink_ "$W/alias"

# refuses a branch whose pull request is open, or that it cannot ask about
if [[ "$(uname -s)" == Linux* || "$(uname -s)" == Darwin* ]]; then
  mkdir "$tmp/bin"; git -C "$U/bcc-frontend" worktree add -q -b topic "$W/c" origin/main
  printf '#!/bin/sh\necho "[{\\"number\\":7}]"\n' > "$tmp/bin/gh"; chmod +x "$tmp/bin/gh"
  PATH="$tmp/bin:$PATH" tool "$W/c" --apply; refused "open pull request #7" "open PR"
  printf '#!/bin/sh\nexit 1\n' > "$tmp/bin/gh"
  PATH="$tmp/bin:$PATH" tool "$W/c" --apply; refused "failed" "an unanswered PR check is not 'no PR'"
fi

# dry run changes nothing; --apply removes the worktree and keeps the link's target
tool "$W/b";  cp "$W/a/node_modules/keep.txt" "$tmp/keep"; [[ $rc -eq 0 && "$out" == *"Dry run"* && -e "$W/b/node_modules/keep.txt" ]] && ok || bad "dry run"
new "$U" um; mkdir -p "$W/um/app/public/wp-content/plugins"
link "$P/bcc-core" "$W/um/app/public/wp-content/plugins/bcc-core"
echo x > "$W/um/app/public/real.txt"; tool "$W/um" --apply; refused "ignored files" "a real file beside the link"
rm "$W/um/app/public/real.txt"
tool "$W/um" --apply; [[ $rc -eq 0 && ! -e "$W/um" ]] && ok || bad "apply with a link to a main checkout"
[[ -d "$P/bcc-core/.git" && -f "$P/bcc-core/file.txt" ]] && ok || bad "the main checkout must survive"
# one run over several: b goes first, so nothing links into a any more; a missing one is reported
tool --apply "$W/b" "$W/nope" "$W/a"
[[ $rc -eq 1 && ! -e "$W/b" && ! -e "$W/a" && "$out" == *"2 of 3 removed, 1 refused"* ]] && ok || bad "several worktrees in one run"
# the commit only a's own history knew is kept, in the main checkout and not on the server
[[ "$out" == *"only here"* && "$(git -C "$U/bcc-frontend" for-each-ref --format='%(objectname)' refs/retired/a)" == "$local_sha" ]] && ok || bad "a commit only the worktree knew must be kept"
[[ -z "$(git -C "$tmp/bcc-frontend.git" for-each-ref refs/retired)" ]] && ok || bad "refs/retired stays local"

# refuses to work next to a main checkout that lost its .git
new "$U/bcc-frontend" d; mv "$P/bcc-search/.git" "$tmp/gone"
tool "$W/d" --apply; refused "already broken" "a broken main checkout"

echo "retire-worktree: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
