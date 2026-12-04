import json
import os
import subprocess
import tempfile
import unittest
from concurrent.futures import ThreadPoolExecutor
from copy import deepcopy
from pathlib import Path
from unittest.mock import Mock, patch

import worker


def response(input_tokens=120, output_tokens=10):
    return {
        "model": worker.MODEL,
        "usage": {"input_tokens": input_tokens, "output_tokens": output_tokens,
                  "service_tier": "standard", "server_tool_use": {"web_search_requests": 0}},
        "stop_reason": "end_turn",
        "content": [{"type": "text", "text": "Synthetic advice."}],
    }


class SourceTests(unittest.TestCase):
    def setUp(self):
        root = tempfile.TemporaryDirectory()
        self.addCleanup(root.cleanup)
        self.workspace = Path(root.name)
        self.git("init", "--quiet", "-b", "main")
        self.git("remote", "add", "origin", "https://github.com/simontx1983/Blue-collar-crypto.git")
        self.file = self.workspace / "sample.md"
        self.file.write_text("First line\nReviewed line\nThird line\n", encoding="utf-8")
        self.git("add", "--", "sample.md")
        self.git("commit", "--quiet", "-m", "Synthetic fixture")
        self.commit = self.git("rev-parse", "HEAD")
        self.git("update-ref", "refs/remotes/origin/main", self.commit)
        self.request = {
            "id": "fixture-one",
            "workstream": "fixture",
            "budget_usd": "0.202560",
            "max_output_tokens": 512,
            "task": "Summarize the reviewed line.",
            "sources": [{
                "repo": "umbrella", "commit": self.commit, "path": "sample.md",
                "first_line": 2, "last_line": 2,
            }],
        }

    def git(self, *args):
        return subprocess.run(
            ["git", "-C", str(self.workspace), "-c", "user.name=Fixture",
             "-c", "user.email=fixture@example.invalid", *args],
            check=True, capture_output=True, text=True,
        ).stdout.strip()

    def test_plan_reads_immutable_excerpt_and_reserves_worst_case(self):
        self.file.write_text("Local worktree data\n", encoding="utf-8")
        plan = worker.make_plan(self.workspace, self.request)
        self.assertEqual(plan["reserve_microusd"], 202560)
        self.assertEqual(plan["budget_microusd"], 202560)
        payload = plan["request"]
        self.assertEqual(payload["service_tier"], "standard_only")
        self.assertNotIn("tools", payload)
        self.assertNotIn("stream", payload)
        message = json.loads(payload["messages"][0]["content"])
        self.assertEqual(message["sources"][0]["text"], "Reviewed line")
        self.assertNotIn("Local worktree data", worker.canonical(plan).decode())
        self.assertEqual(worker.fingerprint(plan), worker.fingerprint(worker.make_plan(self.workspace, self.request)))
        self.request["task"] = "Summarize it tersely."
        self.assertNotEqual(worker.fingerprint(plan), worker.fingerprint(worker.make_plan(self.workspace, self.request)))

    def test_rejects_unpublished_commit(self):
        self.file.write_text("Unpublished line\n", encoding="utf-8")
        self.git("commit", "--quiet", "-am", "Unpublished fixture")
        self.request["sources"][0]["commit"] = self.git("rev-parse", "HEAD")
        with self.assertRaises(worker.WorkerError):
            worker.make_plan(self.workspace, self.request)

    def test_git_reader_disables_fetch_and_replacement(self):
        with patch.dict(os.environ, {"GIT_DIR": "elsewhere"}), patch.object(worker.subprocess, "run") as run:
            run.return_value.stdout = b"local fixture"
            self.assertEqual(worker.git(self.workspace, "cat-file", "blob", "object"), b"local fixture")
            self.assertIn("--no-replace-objects", run.call_args.args[0])
            child_env = run.call_args.kwargs["env"]
            self.assertEqual(child_env["GIT_NO_LAZY_FETCH"], "1")
            self.assertEqual(child_env["GIT_ALLOW_PROTOCOL"], "")
            self.assertNotIn("GIT_DIR", child_env)

    def test_cli_rejects_changed_preview_before_execution(self):
        request = self.workspace / "request.json"
        worker.write_json(request, self.request)
        plan = worker.make_plan(self.workspace, self.request)
        digest = worker.fingerprint(plan)
        previews = self.workspace / ".bcc-claude-api-worker" / "previews"
        previews.mkdir(parents=True)
        worker.write_json(previews / f"{plan['id']}-{digest}.json", {"different": True})
        args = ["worker", "--workspace", str(self.workspace), "run", str(request),
                "--approve", digest, "--claim", "fixture-claim.md"]
        with patch.object(worker.Path, "home", return_value=self.workspace), patch.object(
            worker.sys, "argv", args
        ), patch.object(worker, "execute") as execute:
            self.assertEqual(worker.main(), 1)
            execute.assert_not_called()
        self.assertFalse((previews.parent / "ledger.sqlite3").exists())

    def test_rejects_unknown_workspace_and_missing_nested_repo(self):
        source = self.request["sources"][0]
        (self.workspace / "bcc-frontend").mkdir()
        source["repo"] = "frontend"
        with self.assertRaises(worker.WorkerError):
            worker.make_plan(self.workspace, self.request)
        source["repo"] = "umbrella"
        self.git("remote", "set-url", "origin", "https://example.invalid/Blue-collar-crypto.git")
        with self.assertRaises(worker.WorkerError):
            worker.make_plan(self.workspace, self.request)

    def test_rejects_disallowed_paths_before_git_read(self):
        for path in ("../sample.md", "RUBRIC_PRIVATE.md", "other/.env.local", ".agent-bridge/input.md",
                     ".claude/handoffs/sample.md"):
            with self.subTest(path=path), patch.object(worker, "git") as git:
                self.request["sources"][0]["path"] = path
                with self.assertRaises(worker.WorkerError):
                    worker.make_plan(self.workspace, self.request)
                git.assert_not_called()

    def test_rejects_file_links_before_reading_blob(self):
        source = self.request["sources"][0]
        entry = b"120000 blob " + b"a" * 40 + b"\tsample.md\x00"
        with patch.object(worker, "verify_repo", return_value=self.workspace), patch.object(
            worker, "git", side_effect=[b"commit\n", b"", entry]
        ) as git:
            with self.assertRaisesRegex(worker.WorkerError, "regular Git-tracked file"):
                worker.excerpt(self.workspace, source)
            self.assertEqual(git.call_count, 3)

    def test_rejects_bad_range_and_insufficient_budget(self):
        self.request["sources"][0]["last_line"] = 4
        with self.assertRaisesRegex(worker.WorkerError, "range extends"):
            worker.make_plan(self.workspace, self.request)
        self.request["budget_usd"] = "0.202559"
        with self.assertRaisesRegex(worker.WorkerError, "maximum modeled cost"):
            worker.make_plan(self.workspace, self.request)

    def test_mailbox_claim_matches_the_exact_plan(self):
        plan = worker.make_plan(self.workspace, self.request)
        digest = worker.fingerprint(plan)
        mailbox = self.workspace / ".agent-bridge" / "mailbox"
        mailbox.mkdir(parents=True)
        claim = mailbox / "fixture-claim.md"
        claim.write_text(
            f"---\nid: fixture\nworker_request: fixture-one\nworkstream: fixture\nworker_digest: {digest}\n---\n",
            encoding="utf-8",
        )
        worker.mailbox_claim(self.workspace, claim.name, plan, digest)
        for name in ("../fixture-claim.md", "missing.md"):
            with self.assertRaises(worker.WorkerError):
                worker.mailbox_claim(self.workspace, name, plan, digest)
        with self.assertRaisesRegex(worker.WorkerError, "does not match"):
            worker.mailbox_claim(self.workspace, claim.name, plan, "changed-digest")


class ExecutionTests(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.folder = Path(temp.name)
        self.database = self.folder / "ledger.sqlite3"
        self.ledger = worker.Ledger(self.database)
        self.plan = {
            "id": "fixture-one", "workstream": "fixture", "budget_microusd": 202560,
            "reserve_microusd": 202560, "request": {"model": worker.MODEL, "max_tokens": 512},
        }
        self.key = Mock(return_value="synthetic-credential")

    def execute(self, transport, approval=None):
        approved = worker.fingerprint(self.plan) if approval is None else approval
        return worker.execute(self.plan, approved, self.ledger, self.folder, self.key, transport)

    def test_invalid_approval_never_reads_key_or_calls_api(self):
        transport = Mock()
        with self.assertRaisesRegex(worker.WorkerError, "approval does not match"):
            self.execute(transport, "different")
        self.key.assert_not_called()
        transport.assert_not_called()
        self.assertEqual(self.ledger.status(), [])

    def test_windows_credential_decoder_rejects_admin_keys_and_bad_encoding(self):
        text = "synthetic-workspace-key"
        self.assertEqual(worker.decode_workspace_key((text + "\0").encode("utf-16-le")), text)
        with self.assertRaises(worker.WorkerError):
            worker.decode_workspace_key("sk-ant-admin01-synthetic".encode("utf-16-le"))
        with self.assertRaises(worker.WorkerError):
            worker.decode_workspace_key(b"x")

    def test_reserves_before_single_call_then_settles_and_stores_data(self):
        def send(payload, key):
            self.assertEqual(worker.Ledger(self.database).status()[0]["actual_usd"], None)
            self.assertEqual(payload, self.plan["request"])
            self.assertEqual(key, "synthetic-credential")
            return response()

        transport = Mock(side_effect=send)
        path = self.execute(transport)
        self.assertEqual(self.ledger.status()[0]["actual_usd"], "0.000170")
        self.assertEqual(json.loads(path.read_text(encoding="utf-8"))["text"], ["Synthetic advice."])
        with self.assertRaisesRegex(worker.WorkerError, "already recorded"):
            self.execute(transport)
        transport.assert_called_once()

    def test_timeout_retains_reservation_and_blocks_same_workstream(self):
        transport = Mock(side_effect=TimeoutError("synthetic-credential"))
        with self.assertRaisesRegex(worker.WorkerError, "reservation is still held") as error:
            self.execute(transport)
        self.assertNotIn("synthetic-credential", str(error.exception))
        self.ledger = worker.Ledger(self.database)
        self.assertIsNone(self.ledger.status()[0]["actual_usd"])
        self.plan["id"] = "fixture-two"
        with self.assertRaisesRegex(worker.WorkerError, "workstream already has"):
            self.execute(transport)
        self.plan["workstream"] = "other"
        with self.assertRaisesRegex(worker.WorkerError, "spending limit"):
            self.execute(transport)
        transport.assert_called_once()

    def test_rejects_unmodeled_usage_and_keeps_reservation(self):
        result = response()
        result["usage"]["cache_read_input_tokens"] = 10
        with self.assertRaisesRegex(worker.WorkerError, "reservation is still held"):
            self.execute(Mock(return_value=result))
        self.assertIsNone(self.ledger.status()[0]["actual_usd"])

    def test_missing_key_does_not_reserve_or_send(self):
        self.key.side_effect = worker.WorkerError("No dedicated credential")
        transport = Mock()
        with self.assertRaisesRegex(worker.WorkerError, "No dedicated credential"):
            self.execute(transport)
        self.assertEqual(self.ledger.status(), [])
        transport.assert_not_called()

    def test_recorded_charge_survives_result_write_failure(self):
        result = self.folder / "fixture-one.json"
        result.write_text("existing", encoding="utf-8")
        with self.assertRaisesRegex(worker.WorkerError, "charge was recorded"):
            self.execute(Mock(return_value=response()))
        self.assertEqual(result.read_text(encoding="utf-8"), "existing")
        self.assertEqual(self.ledger.status()[0]["actual_usd"], "0.000170")

    def test_unexpected_content_settles_usage_without_publishing(self):
        reply = response()
        reply["content"] = [{"type": "tool_use"}]
        with self.assertRaisesRegex(worker.WorkerError, "charge was recorded"):
            self.execute(Mock(return_value=reply))
        self.assertFalse((self.folder / "fixture-one.json").exists())
        self.assertEqual(self.ledger.status()[0]["actual_usd"], "0.000170")

    def test_overrun_records_actual_and_blocks_further_requests(self):
        with self.assertRaisesRegex(worker.WorkerError, "exceeded its modeled maximum"):
            self.execute(Mock(return_value=response(200001, 512)))
        self.assertEqual(self.ledger.status()[0]["actual_usd"], "0.202561")
        self.plan["id"] = "fixture-two"
        self.plan["budget_microusd"] = 999999
        transport = Mock()
        with self.assertRaisesRegex(worker.WorkerError, "previous charge exceeded"):
            self.execute(transport)
        transport.assert_not_called()

    def test_concurrent_reservations_cannot_exceed_shared_budget(self):
        other = {**deepcopy(self.plan), "id": "fixture-two", "workstream": "other"}

        def reserve(plan):
            try:
                worker.Ledger(self.database).reserve(plan, worker.fingerprint(plan))
                return True
            except worker.WorkerError:
                return False

        with ThreadPoolExecutor(max_workers=2) as pool:
            self.assertEqual(sorted(pool.map(reserve, [self.plan, other])), [False, True])
        self.assertEqual(len(self.ledger.status()), 1)

    def test_http_redirect_is_not_followed(self):
        with patch.object(worker.http.client, "HTTPSConnection") as factory:
            connection = factory.return_value
            connection.getresponse.return_value.status = 302
            with self.assertRaisesRegex(worker.WorkerError, "HTTP 302"):
                worker.send_message({"model": worker.MODEL}, "synthetic-credential")
            factory.assert_called_once_with("api.anthropic.com", timeout=60)
            connection.request.assert_called_once()
            self.assertEqual(connection.request.call_args.args[:2], ("POST", "/v1/messages"))
            connection.close.assert_called_once()


if __name__ == "__main__":
    unittest.main()
