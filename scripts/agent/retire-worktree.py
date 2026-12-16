#!/usr/bin/env python3
"""Retire ONE finished git worktree safely. Dry run by default.

    python scripts/agent/retire-worktree.py "<worktree path>"           # check only
    python scripts/agent/retire-worktree.py "<worktree path>" --apply   # remove it

Run it from the shared umbrella checkout; any worktree under the umbrella's
.claude/worktrees/ works, whichever of the five repos it belongs to.

Why not plain `git worktree remove`: on Windows it follows every folder link
(junction) inside the worktree and deletes the TARGET (docs/ai/CONVENTIONS.md §8).
This unlinks each junction itself first, and refuses whenever something could be
lost. It never deletes a branch and never uses --force.

Exit codes: 0 = OK to retire, or removed; 1 = refused, with the reason printed.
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
OK_IGNORED = re.compile(
    r"(^|/)(node_modules|\.next|vendor|\.turbo|coverage|\.phpunit[^/]*|\.phpstan[^/]*|test-results|"
    r"playwright-report|next-env\.d\.ts|[^/]*\.tsbuildinfo|\.vercel|\.env\.local|__pycache__)(/|$)"
)


def norm(p):
    return os.path.normcase(os.path.abspath(p))


def lp(p):
    """Windows long-path form, so a deep node_modules can be read."""
    p = os.path.abspath(p)
    return p if os.name != "nt" or p.startswith("\\\\?\\") else "\\\\?\\" + p


def plain(p):
    return p.replace("\\\\?\\", "")


def run(args, cwd=None, ok=False):
    r = subprocess.run(args, cwd=cwd, capture_output=True, text=True, encoding="utf-8", errors="replace")
    if r.returncode and not ok:
        stop(f"{' '.join(args[:4])} failed: {(r.stderr or r.stdout).strip()[:300]}")
    return r.stdout.strip() if not r.returncode else ""


def stop(why):
    print(f"REFUSED: {why}")
    sys.exit(1)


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


def linked_from_elsewhere(wt):
    """Another worktree or checkout whose link points into this one, such as a
    shared node_modules. Looks where our links live: the top of every registered
    worktree, its plugins folder, and the folders that hold worktrees."""
    me, hits, places = norm(wt) + os.sep, [], {WT_ROOT, PLUGINS}
    for m in MAINS:
        for line in run(["git", "-C", m, "worktree", "list", "--porcelain"]).splitlines():
            if line.startswith("worktree "):
                w = os.path.abspath(line[9:])
                places |= {w, os.path.dirname(w), os.path.join(w, "app", "public", "wp-content", "plugins")}
    for d in places:
        if (norm(d) + os.sep).startswith(me) or not os.path.isdir(d):
            continue
        with os.scandir(lp(d)) as it:
            for e in it:
                if is_link(e.path):
                    t = plain(os.path.realpath(e.path))
                    if (norm(t) + os.sep).startswith(me):
                        hits.append(plain(e.path))
    return hits


def main():
    args = [a for a in sys.argv[1:] if not a.startswith("--")]
    flags = [a for a in sys.argv[1:] if a.startswith("--")]
    apply = "--apply" in flags
    if len(args) != 1 or set(flags) - {"--apply"}:
        stop("usage: retire-worktree.py <worktree path> [--apply]")
    wt = os.path.abspath(args[0])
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

    dirty = run(["git", "-C", wt, "status", "--porcelain"])
    if dirty:
        stop("uncommitted or untracked files:\n  " + "\n  ".join(dirty.splitlines()[:15]))
    ignored = [l[3:].strip('"') for l in run(["git", "-C", wt, "status", "--porcelain", "--ignored"]).splitlines() if l[:2] == "!!"]
    odd = [i for i in ignored if not OK_IGNORED.search(i)]
    real_odd = [i for i in odd if holds_files(lp(os.path.join(wt, i.rstrip("/").replace("/", os.sep))))]
    if real_odd:
        stop("ignored files that may be notes or work; move them first:\n  " + "\n  ".join(real_odd[:15]))

    run(["git", "-C", home, "fetch", "-q", "origin"])
    head = run(["git", "-C", wt, "rev-parse", "HEAD"])
    branch = run(["git", "-C", wt, "branch", "--show-current"])
    if not run(["git", "-C", wt, "branch", "-r", "--contains", head], ok=True):
        stop(f"HEAD {head[:8]} is not on GitHub; push it or say why it can go")
    if branch:
        url = run(["git", "-C", home, "remote", "get-url", "origin"])
        slug = re.sub(r"(\.git)?/?$", "", re.split(r"github\.com[:/]", url)[-1])
        raw = run(["gh", "pr", "list", "-R", slug, "--head", branch, "--state", "open", "--json", "number"])
        if json.loads(raw or "[]"):
            stop(f"branch {branch} still has an open pull request #{json.loads(raw)[0]['number']}")

    try:
        links, nested = walk(wt)
    except OSError as e:
        stop(f"could not read every folder ({e}); a failed scan is not an empty scan")
    if nested:
        stop("another repository or worktree lives inside it:\n  " + "\n  ".join(nested[:10]))
    users = linked_from_elsewhere(wt)
    if users:
        stop("other folders link into it:\n  " + "\n  ".join(users[:10]))

    print(f"OK to retire: {wt}\n  branch {branch or '(detached)'} at {head[:8]}, links inside: {len(links)}")
    for l in links:
        print(f"  link {plain(l)} -> {plain(os.path.realpath(l))}")
    if not apply:
        print("Dry run. Nothing changed. Add --apply to remove it.")
        return

    probe = wt + ".retiring"
    try:
        os.rename(wt, probe)
        os.rename(probe, wt)
    except OSError as e:
        if os.path.isdir(probe) and not os.path.exists(wt):
            os.rename(probe, wt)
        stop(f"a program still uses it ({e})")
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


if __name__ == "__main__":
    main()
