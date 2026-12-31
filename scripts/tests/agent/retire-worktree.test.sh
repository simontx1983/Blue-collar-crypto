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
tool "$W/a" --open-prs --apply;     refused "usage" "a misspelled switch"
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

# A branch whose pull request is open: refused, unless --open-pr is given and GitHub
# has exactly the same version. `gh` is a stand-in that prints $tmp/prs and logs its calls.
if [[ "$(uname -s)" == Linux* || "$(uname -s)" == Darwin* ]]; then
  F="$U/bcc-frontend"; S="$tmp/bcc-frontend.git"; mkdir "$tmp/bin"
  git -C "$F" worktree add -q -b topic "$W/c" origin/main
  git -C "$W/c" commit -q --allow-empty -m work; git -C "$W/c" push -q origin topic
  h="$(git -C "$W/c" rev-parse HEAD)"; old="$(git -C "$W/c" rev-parse HEAD~1)"
  printf '#!/bin/sh\necho "$*" >> "%s/calls"\ncat "%s/prs"\n' "$tmp" "$tmp" > "$tmp/bin/gh"; chmod +x "$tmp/bin/gh"
  pr() { printf '{"number":%s,"headRefOid":"%s","isCrossRepository":%s}' "$1" "$2" "${3:-false}"; }
  answers() { printf '%s\n' "$1" > "$tmp/prs"; }
  try() { PATH="$tmp/bin:$PATH" tool "$W/c" --apply "$@"; }

  answers "[$(pr 7 "$h")]";                try; refused "open pull request #7" "open PR, no switch"
  answers "[$(pr 7 "$old")]";              try --open-pr; refused "pull request #7 is at" "a PR at an older version"
  answers "[$(pr 7 "${h:0:12}")]";         try --open-pr; refused "pull request #7 is at" "a PR head that is only the start of ours"
  answers "[$(pr 7 "$h"),$(pr 8 "$h")]";   try --open-pr; refused "2 open pull requests" "two PRs on one branch"
  answers "[$(pr 7 "$h"),$(pr 8 "$old")]"; try --open-pr; refused "2 open pull requests" "two PRs, one at an older version"
  answers "[$(pr 9 "$h" true)]";           try --open-pr; refused "another repository" "a fork's PR from a branch of the same name"
  for a in '' 'null' '{}' '""' 'oops' '[{"number":7}]' "[$(pr 7 "$h")" '{"message":"rate limit"}'; do
    answers "$a";                          try --open-pr; refused "could not read" "an answer that says nothing: '$a'"
  done
  answers "[$(pr 7 "$h")]"
  later="$(git -C "$F" commit-tree -p "$h" -m later "$h^{tree}")"; git -C "$F" push -q origin "$later:refs/heads/topic"
                                           try --open-pr; refused "branch topic on GitHub is at" "a branch that is further on GitHub"
  git -C "$S" update-ref -d refs/heads/topic; git -C "$S" update-ref refs/pull/7/head "$h"
                                           try --open-pr; refused "branch topic on GitHub is at" "a branch that is gone on GitHub"
  git -C "$S" update-ref refs/heads/topic "$h"
  echo x >> "$W/c/file.txt";               try --open-pr; refused "uncommitted or untracked" "changed file, with the switch"
  PATH="$tmp/bin:$PATH" tool "$W/c" --open-pr; refused "uncommitted or untracked" "a dry run must say so too"
  git -C "$W/c" stash -q;                  try --open-pr; refused "stashed work of branch topic" "stashed work"
  git -C "$W/c" stash drop -q
  git -C "$W/c" commit -q --allow-empty -m local
                                           try --open-pr; refused "not on GitHub" "unpushed commit, with the switch"
  git -C "$W/c" reset -q --hard "$h"
  # changed after the comparison: the stand-in for gh changes it when it is asked
  for change in "git -C '$W/c' commit -q --allow-empty -m late" "echo x > '$W/c/late.txt'" "git -C '$W/c' checkout -q --detach" \
      "mkdir -p '$W/c/notes'; echo x > '$W/c/notes/n.md'" "git -C '$W/c' update-index --assume-unchanged file.txt; echo x >> '$W/c/file.txt'"; do
    printf '#!/bin/sh\n%s\ncat "%s/prs"\n' "$change" "$tmp" > "$tmp/bin/gh"
                                           try --open-pr; refused "changed while" "a late change: $change"
    git -C "$W/c" update-index --no-assume-unchanged file.txt
    git -C "$W/c" checkout -q topic; git -C "$W/c" reset -q --hard "$h"; rm -rf "$W/c/late.txt" "$W/c/notes"
  done
  printf '#!/bin/sh\necho "$*" >> "%s/calls"\ncat "%s/prs"\n' "$tmp" "$tmp" > "$tmp/bin/gh"
  # a list of branches that can't be read; the rest of the run is still looked at
  printf '#!/bin/sh\ncase "$*" in *ls-remote*) echo broken;; *) exec "%s" "$@";; esac\n' "$(command -v git)" > "$tmp/bin/git"; chmod +x "$tmp/bin/git"
                                           try --open-pr "$W/nope"; refused "GitHub's list of branches" "an unreadable list of branches"
  [[ "$out" == *"2 refused"* ]] && ok || bad "the next worktree must still be looked at"
  rm "$tmp/bin/git"
  # another branch's stash is no reason to keep this one
  new "$F" e; git -C "$W/e" checkout -q -b topic-two; echo x >> "$W/e/file.txt"; git -C "$W/e" stash -q
  PATH="$tmp/bin:$PATH" tool "$W/c" --open-pr; [[ $rc -eq 0 && "$out" == *"#7"*"Dry run"* && -e "$W/c" ]] && ok || bad "dry run with the switch"
  try --open-pr; [[ $rc -eq 0 && "$out" == *"REMOVED"* && ! -e "$W/c" ]] && ok || bad "same version on GitHub, with the switch"
  [[ "$(git -C "$F" rev-parse topic)" == "$h" && "$(git -C "$S" rev-parse refs/heads/topic)" == "$h" ]] && ok || bad "both branches must stay"
  grep -qv '^pr list ' "$tmp/calls" && bad "gh may only list pull requests" || ok
  git -C "$W/e" stash drop -q
  # a detached worktree has no branch: gh isn't asked, and the switch changes nothing
  : > "$tmp/calls"; new "$F" f; PATH="$tmp/bin:$PATH" tool "$W/f" --open-pr; [[ $rc -eq 0 && ! -s "$tmp/calls" ]] && ok || bad "a detached worktree with the switch"
  git -C "$W/f" commit -q --allow-empty -m local; PATH="$tmp/bin:$PATH" tool "$W/f" --open-pr --apply; refused "not on GitHub" "a detached unpushed commit with the switch"

  git -C "$F" worktree add -q "$W/c" topic
  answers '[]';                            PATH="$tmp/bin:$PATH" tool "$W/c" --open-pr; [[ $rc -eq 0 ]] && ok || bad "the switch without an open PR"
  printf '#!/bin/sh\nexit 1\n' > "$tmp/bin/gh"
                                           try; refused "failed" "an unanswered PR check is not 'no PR'"
                                           try --open-pr; refused "failed" "the same with the switch"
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
