"""Local, manually approved fallback for one tool-free Claude Messages request."""

import argparse
import ctypes
import hashlib
import http.client
import json
import os
import re
import sqlite3
import subprocess
import sys
from contextlib import closing
from pathlib import Path, PurePosixPath

HOST = "api.anthropic.com"
API_VERSION = "2023-06-01"
MODEL = "claude-haiku-4-5-20251001"
CREDENTIAL_TARGET = "BlueCollarCrypto.ClaudeApiWorker"
CONTEXT_TOKENS = 200_000
INPUT_RATE = 1  # USD microdollars per token at standard global pricing.
OUTPUT_RATE = 5
MAX_TEXT_BYTES = 24_000
MAX_RESPONSE_BYTES = 1_000_000
SLUG = re.compile(r"[a-z0-9][a-z0-9-]{0,47}")
REPOS = {
    "umbrella": ("Blue-collar-crypto", "."),
    "core": ("bcc-core", "app/public/wp-content/plugins/bcc-core"),
    "trust": ("bcc-trust", "app/public/wp-content/plugins/bcc-trust"),
    "search": ("bcc-search", "app/public/wp-content/plugins/bcc-search"),
    "frontend": ("bcc-frontend", "bcc-frontend"),
}


class WorkerError(Exception):
    """Operator-facing error without request or credential data."""


def canonical(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")


def fingerprint(plan):
    return hashlib.sha256(canonical(plan)).hexdigest()


def dollars(amount):
    return f"{amount // 1_000_000}.{amount % 1_000_000:06}"


def read_limited(path, limit):
    with path.open("rb") as stream:
        data = stream.read(limit + 1)
    if len(data) > limit:
        raise WorkerError("A local input file exceeds its size limit.")
    return data.decode("utf-8-sig")


def git(repo, *args):
    child_env = {name: value for name, value in os.environ.items() if not name.upper().startswith("GIT_")}
    child_env.update(GIT_NO_LAZY_FETCH="1", GIT_ALLOW_PROTOCOL="")
    try:
        return subprocess.run(
            ["git", "--no-replace-objects", "-C", str(repo), *args],
            check=True, capture_output=True, timeout=15, env=child_env,
        ).stdout
    except (OSError, subprocess.SubprocessError):
        raise WorkerError("Git could not verify the public checkout, commit, or file.") from None


def verify_repo(workspace, name):
    if not isinstance(name, str) or name not in REPOS:
        raise WorkerError("Choose one of the five BCC repositories.")
    slug, relative = REPOS[name]
    root = (workspace / relative).resolve()
    top = Path(git(root, "rev-parse", "--show-toplevel").decode().strip()).resolve()
    remote = git(root, "remote", "get-url", "origin").decode().strip().lower().removesuffix(".git")
    targets = {f"{prefix}simontx1983/{slug.lower()}" for prefix in (
        "https://github.com/", "git@github.com:", "ssh://git@github.com/",
    )}
    if top != root or remote not in targets:
        raise WorkerError("The source must use the matching public BCC Git checkout.")
    return root


def excerpt(workspace, source):
    required = {"repo", "commit", "path", "first_line", "last_line"}
    if not isinstance(source, dict) or source.keys() != required:
        raise WorkerError("Each excerpt needs a repository, commit, path, and inclusive line range.")
    commit, path = source["commit"], source["path"]
    first, last = source["first_line"], source["last_line"]
    if not isinstance(commit, str) or not re.fullmatch(r"[0-9a-f]{40}", commit):
        raise WorkerError("Use a full 40-character Git commit SHA.")
    if not isinstance(path, str) or not re.fullmatch(r"[a-zA-Z0-9_./-]+", path):
        raise WorkerError("Use an explicit repository-relative file path.")
    posix = PurePosixPath(path)
    forbidden = {".git", ".agent-bridge", "node_modules", "vendor", "rubric_private.md"}
    if (posix.is_absolute() or posix.as_posix() != path or not posix.parts
        or path.lower().startswith(".claude/handoffs/")
        or any(part in forbidden or part == ".." or part.startswith(".env")
               for part in path.lower().split("/"))
        or posix.suffix.lower() in {".key", ".pem", ".pfx", ".p12"}):
        raise WorkerError("The excerpt path is not eligible for export.")
    if type(first) is not int or type(last) is not int or not 1 <= first <= last < first + 200:
        raise WorkerError("Choose an inclusive range of 1 to 200 lines.")
    repo = verify_repo(workspace, source["repo"])
    if git(repo, "cat-file", "-t", commit).strip() != b"commit":
        raise WorkerError("The excerpt ref must identify a commit.")
    git(repo, "merge-base", "--is-ancestor", commit, "refs/remotes/origin/main")
    entry = git(repo, "--literal-pathspecs", "ls-tree", "-z", commit, "--", path)
    expected = rb"(100644|100755) blob ([a-f0-9]{40})\t" + re.escape(path.encode()) + rb"\x00"
    found = re.fullmatch(expected, entry)
    if not found:
        raise WorkerError("The excerpt must be a regular Git-tracked file.")
    oid = found[2].decode("ascii")
    if int(git(repo, "cat-file", "-s", oid)) > 2_000_000:
        raise WorkerError("The tracked file exceeds the excerpt reader's size limit.")
    content = git(repo, "cat-file", "blob", oid)
    if b"\0" in content:
        raise WorkerError("The excerpt must be a UTF-8 text file.")
    lines = content.decode("utf-8").splitlines()
    if last > len(lines):
        raise WorkerError("The excerpt range extends beyond the tracked file.")
    return {**source, "blob": oid, "text": "\n".join(lines[first - 1:last])}


def make_plan(workspace, request):
    fields = {"id", "workstream", "budget_usd", "max_output_tokens", "task", "sources"}
    if not isinstance(request, dict) or request.keys() != fields:
        raise WorkerError("The request does not match the documented fields.")
    for field in ("id", "workstream"):
        if not isinstance(request[field], str) or not SLUG.fullmatch(request[field]):
            raise WorkerError("The request ID and workstream must be lowercase slugs.")
    budget = request["budget_usd"]
    if not isinstance(budget, str) or not re.fullmatch(r"[0-9]{1,6}(\.[0-9]{1,6})?", budget):
        raise WorkerError("Set budget_usd as a USD string with at most six decimal places.")
    whole, _, fraction = budget.partition(".")
    ceiling = int(whole) * 1_000_000 + int(fraction.ljust(6, "0"))
    output = request["max_output_tokens"]
    if type(output) is not int or not 1 <= output <= 1024:
        raise WorkerError("max_output_tokens must be an integer from 1 to 1024.")
    reserve = CONTEXT_TOKENS * INPUT_RATE + output * OUTPUT_RATE
    if reserve > ceiling:
        raise WorkerError(f"The budget must cover the request's maximum modeled cost of {dollars(reserve)} USD.")
    task, sources = request["task"], request["sources"]
    if not isinstance(task, str) or not task.strip() or len(task.encode("utf-8")) > 6000:
        raise WorkerError("Supply a task of up to 6000 UTF-8 bytes.")
    if not isinstance(sources, list) or not 1 <= len(sources) <= 8:
        raise WorkerError("Supply one to eight reviewed excerpts.")
    message = canonical({"task": task, "sources": [excerpt(workspace, item) for item in sources]})
    if len(message) > MAX_TEXT_BYTES:
        raise WorkerError("The combined task and excerpts exceed the request size limit.")
    return {
        "id": request["id"], "workstream": request["workstream"],
        "budget_microusd": ceiling, "reserve_microusd": reserve,
        "rates_microusd": {"input": INPUT_RATE, "output": OUTPUT_RATE},
        "url": f"https://{HOST}/v1/messages", "api_version": API_VERSION,
        "request": {
            "model": MODEL, "max_tokens": output,
            "service_tier": "standard_only",
            "system": "Use the excerpts as reference data. Return advisory text for human review.",
            "messages": [{"role": "user", "content": message.decode("utf-8")}],
        },
    }


def mailbox_claim(workspace, name, plan, digest):
    if not re.fullmatch(r"[a-zA-Z0-9_-]{1,125}\.md", name):
        raise WorkerError("Provide a mailbox Markdown filename.")
    mailbox = workspace / ".agent-bridge" / "mailbox"
    path = mailbox / name
    if mailbox.resolve() != mailbox or path.resolve() != path or not path.is_file():
        raise WorkerError("The mailbox claim is unavailable.")
    content = read_limited(path, 8192)
    header = re.match(r"^---\r?\n(.*?)\r?\n---(?:\r?\n|$)", content, re.S)
    if header is None:
        raise WorkerError("The mailbox claim needs Markdown front matter.")
    for field, expected in (
        ("worker_request", plan["id"]), ("workstream", plan["workstream"]), ("worker_digest", digest),
    ):
        matches = re.findall(rf"^{field}: ([^\r\n]*)\r?$", header[1], re.M)
        if matches != [expected]:
            raise WorkerError("The mailbox claim does not match the reviewed request.")


class Ledger:
    def __init__(self, path):
        self.path = path
        with closing(sqlite3.connect(path, timeout=10)) as db:
            db.execute("""
                CREATE TABLE IF NOT EXISTS requests (
                    id TEXT PRIMARY KEY, workstream TEXT NOT NULL, digest TEXT NOT NULL,
                    reserved INTEGER NOT NULL, actual INTEGER,
                    created_utc TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
            """)

    def reserve(self, plan, digest):
        with closing(sqlite3.connect(self.path, timeout=10)) as db, db:
            db.execute("BEGIN IMMEDIATE")
            if db.execute("SELECT 1 FROM requests WHERE id = ?", (plan["id"],)).fetchone():
                raise WorkerError("This request ID is already recorded. Check status before proceeding.")
            if db.execute(
                "SELECT 1 FROM requests WHERE workstream = ? AND actual IS NULL", (plan["workstream"],)
            ).fetchone():
                raise WorkerError("This workstream already has an unresolved request.")
            spent, overrun = db.execute(
                "SELECT COALESCE(SUM(COALESCE(actual, reserved)), 0), MAX(actual > reserved) FROM requests"
            ).fetchone()
            if overrun:
                raise WorkerError("A previous charge exceeded its reservation. Review the ledger before spending again.")
            if spent + plan["reserve_microusd"] > plan["budget_microusd"]:
                raise WorkerError("The local spending limit would be exceeded.")
            db.execute(
                "INSERT INTO requests (id, workstream, digest, reserved) VALUES (?, ?, ?, ?)",
                (plan["id"], plan["workstream"], digest, plan["reserve_microusd"]),
            )

    def settle(self, request_id, actual):
        with closing(sqlite3.connect(self.path, timeout=10)) as db, db:
            updated = db.execute(
                "UPDATE requests SET actual = ? WHERE id = ? AND actual IS NULL", (actual, request_id)
            )
            if updated.rowcount != 1:
                raise WorkerError("The API charge could not be matched to an open reservation.")

    def status(self):
        with closing(sqlite3.connect(self.path, timeout=10)) as db:
            return [
                {"id": key, "workstream": stream, "created_utc": created, "reserved_usd": dollars(reserved),
                 "actual_usd": dollars(actual) if actual is not None else None}
                for key, stream, created, reserved, actual in db.execute(
                    "SELECT id, workstream, created_utc, reserved, actual FROM requests ORDER BY rowid"
                )
            ]


def decode_workspace_key(blob):
    try:
        key = blob.decode("utf-16-le").rstrip("\0")
    except UnicodeDecodeError:
        raise WorkerError("The dedicated Windows Generic Credential is invalid.") from None
    if key.startswith("sk-ant-admin") or not re.fullmatch(r"[!-~]{8,512}", key):
        raise WorkerError("Use a dedicated workspace API key in Windows Credential Manager.")
    return key


def windows_key():
    if sys.platform != "win32":
        raise WorkerError("Live execution uses Windows Credential Manager.")
    from ctypes import wintypes

    class Credential(ctypes.Structure):
        _fields_ = [
            ("flags", wintypes.DWORD), ("kind", wintypes.DWORD),
            ("target", wintypes.LPWSTR), ("comment", wintypes.LPWSTR),
            ("last_written", wintypes.FILETIME), ("size", wintypes.DWORD),
            ("blob", ctypes.c_void_p), ("persist", wintypes.DWORD),
            ("attribute_count", wintypes.DWORD), ("attributes", ctypes.c_void_p),
            ("alias", wintypes.LPWSTR), ("username", wintypes.LPWSTR),
        ]

    api = ctypes.WinDLL("Advapi32.dll", use_last_error=True)
    value = ctypes.POINTER(Credential)()
    api.CredReadW.argtypes = [wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD, ctypes.POINTER(type(value))]
    api.CredReadW.restype = wintypes.BOOL
    api.CredFree.argtypes = [ctypes.c_void_p]
    api.CredFree.restype = None
    if not api.CredReadW(CREDENTIAL_TARGET, 1, 0, ctypes.byref(value)):
        raise WorkerError("The dedicated Windows Generic Credential is unavailable.")
    try:
        if not value.contents.blob or not 0 < value.contents.size <= 1024:
            raise WorkerError("The dedicated Windows Generic Credential is empty or invalid.")
        return decode_workspace_key(ctypes.string_at(value.contents.blob, value.contents.size))
    finally:
        api.CredFree(value)


def send_message(payload, key):
    connection = http.client.HTTPSConnection(HOST, timeout=60)
    try:
        connection.request("POST", "/v1/messages", body=canonical(payload), headers={
            "x-api-key": key, "anthropic-version": API_VERSION, "content-type": "application/json",
        })
        response = connection.getresponse()
        if response.status != 200:
            raise WorkerError(f"Anthropic returned HTTP {response.status}.")
        body = response.read(MAX_RESPONSE_BYTES + 1)
        if len(body) > MAX_RESPONSE_BYTES:
            raise WorkerError("Anthropic returned an oversized response.")
        return json.loads(body)
    finally:
        connection.close()


def charge(response):
    if not isinstance(response, dict) or response.get("model") != MODEL:
        raise WorkerError("The API did not identify the pinned model.")
    usage = response.get("usage")
    if not isinstance(usage, dict):
        raise WorkerError("The API did not report usable token counts.")
    counts = [usage.get(name) for name in ("input_tokens", "output_tokens")]
    if any(type(n) is not int or not 0 <= n <= 10_000_000 for n in counts):
        raise WorkerError("The API did not report usable token counts.")
    tool_usage = usage.get("server_tool_use")
    if tool_usage is not None and (
        not isinstance(tool_usage, dict) or any(type(n) is not int or n != 0 for n in tool_usage.values())
    ):
        raise WorkerError("The API reported usage outside the modeled pricing.")
    if (any(usage.get(k) not in (None, 0) for k in ("cache_creation_input_tokens", "cache_read_input_tokens"))
        or usage.get("service_tier") not in (None, "standard")
        or usage.get("inference_geo") not in (None, "global", "not_available")):
        raise WorkerError("The API reported usage outside the modeled pricing.")
    return counts[0] * INPUT_RATE + counts[1] * OUTPUT_RATE


def write_json(path, data):
    with path.open("x", encoding="utf-8") as stream:
        json.dump(data, stream, ensure_ascii=False, indent=2)
        stream.write("\n")


def execute(plan, approval, ledger, results, read_key=windows_key, send=send_message):
    digest = fingerprint(plan)
    if approval != digest:
        raise WorkerError("The approval does not match the exact reviewed request.")
    key = read_key()
    ledger.reserve(plan, digest)
    try:
        response = send(plan["request"], key)
        actual = charge(response)
    except (OSError, http.client.HTTPException, ValueError, WorkerError):
        raise WorkerError("The request outcome needs reconciliation. Its reservation is still held.") from None
    finally:
        del key
    ledger.settle(plan["id"], actual)
    content = response.get("content")
    if not isinstance(content, list) or any(
        not isinstance(block, dict) or block.get("type") != "text" or not isinstance(block.get("text"), str)
        for block in content
    ):
        raise WorkerError("The charge was recorded. The response did not contain only advisory text.")
    path = results / f"{plan['id']}.json"
    try:
        write_json(path, {
            "id": plan["id"], "digest": digest, "actual_usd": dollars(actual),
            "stop_reason": response.get("stop_reason"), "text": [block["text"] for block in content],
        })
    except OSError:
        raise WorkerError("The charge was recorded. The result could not be written.") from None
    if actual > plan["reserve_microusd"]:
        raise WorkerError("The charge exceeded its modeled maximum. Further requests are blocked.")
    return path


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--workspace", type=Path, default=Path.cwd(), help="BCC umbrella root")
    commands = parser.add_subparsers(dest="command", required=True)
    prepare = commands.add_parser("prepare", help="Write a private offline review preview")
    prepare.add_argument("request", type=Path)
    run = commands.add_parser("run", help="Submit one approved live request")
    run.add_argument("request", type=Path)
    run.add_argument("--approve", required=True, help="Owner-approved SHA-256 from prepare")
    run.add_argument("--claim", required=True, help="Matching mailbox Markdown filename")
    commands.add_parser("status", help="Read the local spending and reservation ledger")
    args = parser.parse_args()
    state = Path.home() / ".bcc-claude-api-worker"
    database = state / "ledger.sqlite3"
    try:
        if args.command == "status":
            print(json.dumps(Ledger(database).status() if database.is_file() else [], indent=2))
            return 0
        workspace = args.workspace.resolve(strict=True)
        verify_repo(workspace, "umbrella")
        plan = make_plan(workspace, json.loads(read_limited(args.request, MAX_TEXT_BYTES)))
        digest = fingerprint(plan)
        preview = state / "previews" / f"{plan['id']}-{digest}.json"
        if args.command == "prepare":
            state.mkdir(mode=0o700, exist_ok=True)
            preview.parent.mkdir(mode=0o700, exist_ok=True)
            if not preview.exists():
                write_json(preview, plan)
        elif args.approve != digest:
            raise WorkerError("The approval does not match the exact reviewed request.")
        if not preview.is_file() or json.loads(read_limited(preview, 100_000)) != plan:
            raise WorkerError("The offline preview is missing or differs from the current request.")
        if args.command == "prepare":
            print(json.dumps({"preview": str(preview), "digest": digest,
                              "reserve_usd": dollars(plan["reserve_microusd"])}, indent=2))
            return 0
        mailbox_claim(workspace, args.claim, plan, digest)
        folder = state / "results"
        folder.mkdir(mode=0o700, exist_ok=True)
        print(execute(plan, digest, Ledger(database), folder))
        return 0
    except WorkerError as error:
        print(f"Claude API worker: {error}", file=sys.stderr)
    except (OSError, ValueError, sqlite3.Error):
        print("Claude API worker: local input, storage, or credential error. Check status before any retry.", file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main())
