#!/usr/bin/env python3
"""Retire finished git worktrees safely. Dry run by default.

    python scripts/agent/retire-worktree.py "<worktree>" ["<worktree>" ...]   # check only
    python scripts/agent/retire-worktree.py --apply "<worktree>" [...]        # remove them
    python scripts/agent/retire-worktree.py --open-pr [--apply] "<worktree>"  # also with an open PR

Run it from the shared umbrella checkout; any worktree under the umbrella's
.claude/worktrees/ works, whichever of the five repos it belongs to.

Why not plain `git worktree remove`: on Windows it follows every folder link
(junction) inside the worktree and deletes the TARGET (docs/ai/CONVENTIONS.md §8).
This unlinks each junction itself first, and refuses whenever something could be
lost. Commits that only the worktree's own history knows are kept in the main
checkout under refs/retired/ (local, never pushed). It never deletes a branch and
never uses --force.

A branch with an open pull request is refused, because it may still need a repair.
With --open-pr it may go when GitHub has exactly the same version: one open pull
request, whose head and whose branch there are both this HEAD. The pull request and
both branches stay as they are. Every other check is the same.

Exit codes: 0 = every worktree is OK to retire, or removed; 1 = at least one was
refused, with the reason printed.
"""
import json
import os
import re
import stat
import subprocess
import sys


def umbrella_root():
    """The shared umbrella checkout, also when this copy runs from a worktree of it."""
    here = os.path.dirname(os.path.abspath(__file__))
    r = subprocess.run(["git", "-C", here, "rev-parse", "--path-format=absolute", "--git-common-dir"],
                       capture_output=True, text=True, encoding="utf-8", errors="replace")
    if r.returncode:
        print("REFUSED: cannot find the umbrella checkout this script belongs to")
        sys.exit(1)
    return os.path.abspath(os.path.dirname(r.stdout.strip()))


ROOT = umbrella_root()
WT_ROOT = os.path.join(ROOT, ".claude", "worktrees")
PLUGINS = os.path.join(ROOT, "app", "public", "wp-content", "plugins")
MAINS = [ROOT, os.path.join(ROOT, "bcc-frontend")] + [
    os.path.join(PLUGINS, p) for p in ("bcc-core", "bcc-trust", "bcc-search")
]
BULK = {"node_modules", "vendor", ".next"}  # may hold their own .git or many files
IN_PROGRESS = ("MERGE_HEAD", "CHERRY_PICK_HEAD", "REVERT_HEAD", "BISECT_LOG", "rebase-merge", "rebase-apply")


class Refused(Exception):
    pass


OK_IGNORED = re.compile(
    r"(^|/)(node_modules|\.next|vendor|\.turbo|coverage|\.phpunit[^/]*|\.phpstan[^/]*|test-results|"
    r"playwright-report|next-env\.d\.ts|[^/]*\.tsbuildinfo|\.vercel|__pycache__)(/|$)"
)


def norm(p):
    return os.path.normcase(os.path.abspath(p))


def lp(p):
    """Windows long-path form, so a deep node_modules can be read."""
    p = os.path.abspath(p)
    return p if os.name != "nt" or p.startswith("\\\\?\\") else "\\\\?\\" + p


def plain(p):
    return p.replace("\\\\?\\", "")


def run(args, ok=False, feed=None):
    r = subprocess.run(args, capture_output=True, text=True, encoding="utf-8", errors="replace", input=feed)
    if r.returncode and not ok:
        stop(f"{' '.join(args[:4])} failed: {(r.stderr or r.stdout).strip()[:300]}")
    return r.stdout.strip() if not r.returncode else ""


def stop(why):
    raise Refused(why)


def is_link(path):
    st = os.lstat(path)
    return stat.S_ISLNK(st.st_mode) or bool(getattr(st, "st_file_attributes", 0) & stat.FILE_ATTRIBUTE_REPARSE_POINT)


def walk(top):
    """Every reparse point and nested repository under top, never entering a link.
    An unreadable folder raises: a failed scan is not an empty scan."""
    links, nested, stack = [], [], [(lp(top), False)]
    while stack:
        cur, bulk = stack.pop()
        with os.scandir(cur) as it:
            for e in it:
                if is_link(e.path):
                    links.append(e.path)
                elif e.is_dir(follow_symlinks=False):
                    if e.name == ".git" and cur != lp(top) and not bulk:
                        nested.append(e.path)
                    stack.append((e.path, bulk or e.name in BULK))
                elif e.name == ".git" and cur != lp(top) and not bulk:
                    nested.append(e.path)
    return links, nested


def same_env(home, wt, rel):
    """An .env.local that is just a copy of the main checkout's."""
    if os.path.basename(rel) != ".env.local":
        return False
    try:
        with open(os.path.join(home, rel), "rb") as a, open(os.path.join(wt, rel), "rb") as b:
            return a.read() == b.read()
    except OSError:
        return False


def holds_files(path):
    """False for a link, an empty folder, or a folder that only holds those
    (git reports a whole ignored `app/` when just a plugin link sits in it)."""
    if is_link(path):
        return False
    if not os.path.isdir(path):
        return True
    with os.scandir(path) as it:
        return any(holds_files(e.path) for e in it)


def mains_ok():
    for m in MAINS:
        if not os.path.isdir(os.path.join(m, ".git")):
            return f"{m} has no .git folder"
        top = run(["git", "-C", m, "rev-parse", "--show-toplevel"], ok=True)
        if norm(top or ".") != norm(m):
            return f"{m} is not its own repository"
    return ""


def registered():
    """Every worktree path the five repositories list."""
    out = set()
    for m in MAINS:
        for line in run(["git", "-C", m, "worktree", "list", "--porcelain"]).splitlines():
            if line.startswith("worktree "):
                out.add(os.path.abspath(line[9:]))
    return out


def all_links():
    """[(link, {first hop, final target})] for every folder link that could lead into
    a worktree: all of .claude/worktrees/, worktrees registered elsewhere, and the
    top and plugins folders of the main checkouts. Never enters a link, a .git, or
    the inside of a real node_modules, vendor or .next."""
    found = []

    def add(path):
        hop = plain(os.readlink(path))
        hop = os.path.join(os.path.dirname(plain(path)), hop)  # a relative link
        found.append((plain(path), {norm(hop), norm(plain(os.path.realpath(path)))}))

    trees = {WT_ROOT} | {w for w in registered() if not (norm(w) + os.sep).startswith(norm(WT_ROOT) + os.sep)}
    stack = [lp(t) for t in trees - set(MAINS) if os.path.isdir(t)]
    while stack:
        with os.scandir(stack.pop()) as it:
            for e in it:
                if is_link(e.path):
                    add(e.path)
                elif e.name != ".git" and e.name not in BULK and e.is_dir(follow_symlinks=False):
                    stack.append(e.path)
    for d in MAINS + [PLUGINS]:
        if os.path.isdir(d):
            with os.scandir(lp(d)) as it:
                for e in it:
                    if is_link(e.path):
                        add(e.path)
    return found


def on_server(home):
    """What GitHub lists now, as {ref: commit}: every branch and pull request head. A
    tracking ref proves nothing, because it outlives a branch deleted there."""
    out = run(["git", "-C", home, "ls-remote", "origin", "refs/heads/*", "refs/pull/*/head"])
    lines = [l.split("\t") for l in out.splitlines()]
    if any(len(l) != 2 for l in lines):
        stop("could not read GitHub's list of branches")
    refs = {ref: sha for sha, ref in lines}
    if not refs:
        stop("GitHub listed no branch; cannot tell what is saved there")
    return refs


def open_prs(home, branch):
    """The open pull requests of `branch`. An answer that can't be read is not "none"."""
    url = run(["git", "-C", home, "remote", "get-url", "origin"])
    slug = re.sub(r"(\.git)?/?$", "", re.split(r"github\.com[:/]", url)[-1])
    raw = run(["gh", "pr", "list", "-R", slug, "--head", branch, "--state", "open", "--json", "number,headRefOid,isCrossRepository"])
    try:
        answer = json.loads(raw)
        if not isinstance(answer, list):  # {} and "" would loop like an empty list
            raise TypeError
        return [(pr["number"], pr["headRefOid"], pr["isCrossRepository"]) for pr in answer]
    except (ValueError, KeyError, TypeError):
        stop(f"could not read GitHub's answer about open pull requests of {branch}")


def same_on_github(home, branch, head, prs, refs):
    """Stops unless GitHub has exactly this version of a branch with an open pull request."""
    if len(prs) != 1:
        stop(f"branch {branch} has {len(prs)} open pull requests (" + ", ".join(f"#{n}" for n, _, _ in prs) + "); only one can be compared")
    number, pr_head, from_fork = prs[0]
    if from_fork is not False:
        stop(f"pull request #{number} comes from another repository's branch {branch}")
    if pr_head != head:
        stop(f"pull request #{number} is at {str(pr_head)[:8]}, this worktree at {head[:8]}")
    there = refs.get("refs/heads/" + branch)
    if there != head:
        stop(f"branch {branch} on GitHub is at {str(there)[:8]}, this worktree at {head[:8]}")
    # Stashes belong to the whole repository, and only their message names the branch.
    stashed = [l for l in run(["git", "-C", home, "stash", "list", "--format=%gs"]).splitlines()
               if re.match(r"(WIP on|On) " + re.escape(branch) + ":", l)]
    if stashed:
        stop(f"stashed work of branch {branch}:\n  " + "\n  ".join(stashed[:5]))


def missing_from(home, sha, kept):
    """True when `sha` is not reachable from any commit in `kept`."""
    feed = "\n".join([sha] + ["^" + k for k in kept]) + "\n"
    return bool(run(["git", "-C", home, "rev-list", "--ignore-missing", "--max-count=1", "--stdin"], feed=feed))


def only_here(home, wt, server):
    """Commits that nothing but this worktree's own history names, newest first."""
    own = run(["git", "-C", wt, "log", "-g", "--format=%H", "HEAD"]).splitlines()  # unreadable is not empty
    own.append(run(["git", "-C", wt, "rev-parse", "-q", "--verify", "ORIG_HEAD^{commit}"], ok=True))
    kept = server + run(["git", "-C", home, "for-each-ref", "--format=%(objectname)",
                         "refs/heads", "refs/tags", "refs/retired"]).splitlines()
    out = []
    for sha in dict.fromkeys(x for x in own if x):
        if missing_from(home, sha, kept):
            out.append(sha)
            kept.append(sha)
    return out


def nothing_unsaved(home, wt):
    """Stops when a file here is saved nowhere else: changed, untracked, ignored or
    hidden from git. Asked at the start and again right before the removal."""
    hidden = [l[2:] for l in run(["git", "-C", wt, "ls-files", "-v"]).splitlines() if l[:1] == "S" or l[:1].islower()]
    if hidden:
        stop("git is told not to report changes in:\n  " + "\n  ".join(hidden[:15]))
    status = ["git", "-C", wt, "status", "--porcelain", "--untracked-files=normal", "--ignore-submodules=none"]
    dirty = run(status)
    if dirty:
        stop("uncommitted or untracked files:\n  " + "\n  ".join(dirty.splitlines()[:15]))
    ignored = [l[3:].strip('"') for l in run(status + ["--ignored"]).splitlines() if l[:2] == "!!"]
    odd = [i for i in ignored if not OK_IGNORED.search(i) and not same_env(home, wt, i)]
    real_odd = [i for i in odd if holds_files(lp(os.path.join(wt, i.rstrip("/").replace("/", os.sep))))]
    if real_odd:
        stop("ignored files that may be notes or work; move them first:\n  " + "\n  ".join(real_odd[:15]))


def retire(path, apply, links_everywhere, open_pr=False):
    wt = os.path.abspath(path)
    if not norm(wt).startswith(norm(WT_ROOT) + os.sep):
        stop(f"only worktrees under {WT_ROOT}")
    if not os.path.isdir(wt):
        stop("no such folder")
    part = wt
    while norm(part) != norm(WT_ROOT):
        if is_link(part):
            stop(f"{part} is itself a link")
        part = os.path.dirname(part)
    if not os.path.isfile(os.path.join(wt, ".git")):
        stop("not a linked worktree (its .git is not a file)")
    if norm(run(["git", "-C", wt, "rev-parse", "--show-toplevel"])) != norm(wt):
        stop("git does not see this folder as its own worktree")
    if norm(os.getcwd()).startswith(norm(wt)):
        stop("your shell is inside it; run this from somewhere else")
    bad = mains_ok()
    if bad:
        stop(f"a main checkout is already broken: {bad}")

    common = run(["git", "-C", wt, "rev-parse", "--path-format=absolute", "--git-common-dir"])
    home = os.path.dirname(common)
    if norm(home) not in {norm(m) for m in MAINS}:
        stop(f"its repository is not one of ours: {home}")
    listing = run(["git", "-C", home, "worktree", "list", "--porcelain"])
    block = next((b for b in listing.split("\n\n") if norm(b.splitlines()[0][9:]) == norm(wt)), None)
    if block is None:
        stop("git does not list it as a worktree")
    if any(l.startswith("locked") for l in block.splitlines()):
        stop("it is locked")

    gitdir = run(["git", "-C", wt, "rev-parse", "--path-format=absolute", "--git-dir"])
    busy = [n for n in IN_PROGRESS if os.path.exists(os.path.join(gitdir, n))]
    if busy:
        stop(f"a merge, rebase or similar is unfinished ({busy[0]})")
    nothing_unsaved(home, wt)

    run(["git", "-C", home, "fetch", "-q", "origin"])
    head = run(["git", "-C", wt, "rev-parse", "HEAD"])
    branch = run(["git", "-C", wt, "branch", "--show-current"])
    refs = on_server(home)
    server = list(refs.values())
    if missing_from(home, head, server):
        stop(f"HEAD {head[:8]} is not on GitHub; push it or say why it can go")
    own = only_here(home, wt, server)
    prs = open_prs(home, branch) if branch else []
    if prs and not open_pr:
        stop(f"branch {branch} still has an open pull request #{prs[0][0]}")
    if prs:
        same_on_github(home, branch, head, prs, refs)

    try:
        links, nested = walk(wt)
    except OSError as e:
        stop(f"could not read every folder ({e}); a failed scan is not an empty scan")
    if nested:
        stop("another repository or worktree lives inside it:\n  " + "\n  ".join(nested[:10]))
    me = norm(wt) + os.sep
    users = [l for l, to in links_everywhere
             if not (norm(l) + os.sep).startswith(me) and os.path.lexists(l) and any((t + os.sep).startswith(me) for t in to)]
    if users:
        stop("other folders link into it:\n  " + "\n  ".join(users[:10]))

    print(f"OK to retire: {wt}\n  branch {branch or '(detached)'} at {head[:8]}, links inside: {len(links)}")
    if prs:
        print(f"  pull request #{prs[0][0]} and its branch on GitHub have the same version; they stay as they are")
    for l in links:
        print(f"  link {plain(l)} -> {plain(os.path.realpath(l))}")
    for sha in own:
        print("  only here: " + run(["git", "-C", home, "log", "-1", "--format=%h %cs %s", sha])[:120])
    if not apply:
        print("Dry run. Nothing changed. Add --apply to remove it.")
        return
    for sha in own:
        ref = f"refs/retired/{re.sub(r'[^A-Za-z0-9-]+', '-', os.path.relpath(wt, WT_ROOT)).strip('-')}/{sha[:12]}"
        run(["git", "-C", home, "update-ref", ref, sha])
        print(f"  kept as {ref}")

    probe = wt + ".retiring"
    try:
        os.rename(wt, probe)
        os.rename(probe, wt)
    except OSError as e:
        if os.path.isdir(probe) and not os.path.exists(wt):
            os.rename(probe, wt)
        stop(f"a program still uses it ({e})")
    # The search above can take minutes, and `git worktree remove` stops for a changed
    # file but not for a new commit, an ignored file or one hidden from git.
    if run(["git", "-C", wt, "rev-parse", "HEAD"]) != head or run(["git", "-C", wt, "branch", "--show-current"]) != branch:
        stop("it changed while it was being checked; run this again")
    try:
        nothing_unsaved(home, wt)
    except Refused as e:
        stop(f"it changed while it was being checked: {e}")
    for l in links:
        if os.name == "nt" and os.path.isdir(l):
            os.rmdir(l)  # removes the link itself, never the target
        else:
            os.unlink(l)
    left, _ = walk(wt)
    if left:
        stop("links are still there: " + ", ".join(left[:5]))
    run(["git", "-C", home, "-c", "core.longpaths=true", "worktree", "remove", wt])
    bad = mains_ok()
    if bad:
        stop(f"CHECK NOW, a main checkout looks broken: {bad}")
    if os.path.exists(wt):
        stop("git removed the worktree but the folder is not empty; look at it")
    print("REMOVED. Main checkouts checked. The branch was not deleted.")


def main():
    flags = [a for a in sys.argv[1:] if a.startswith("--")]
    paths = [a for a in sys.argv[1:] if not a.startswith("--")]
    if not paths or set(flags) - {"--apply", "--open-pr"}:
        print("REFUSED: usage: retire-worktree.py [--apply] [--open-pr] <worktree path> [<worktree path> ...]")
        return 1
    refused = 0
    try:
        links = all_links()
    except (OSError, Refused) as e:
        print(f"REFUSED: could not look for links into these worktrees ({e}); a failed search is not an empty one")
        return 1
    for p in paths:
        try:
            retire(p, "--apply" in flags, links, "--open-pr" in flags)
        except (OSError, Refused) as e:
            refused += 1
            print(f"REFUSED: {e}" if len(paths) == 1 else f"REFUSED {p}: {e}")
    if len(paths) > 1:
        print(f"{len(paths) - refused} of {len(paths)} {'removed' if '--apply' in flags else 'OK to retire'}, {refused} refused")
    return 1 if refused else 0


if __name__ == "__main__":
    sys.exit(main())
