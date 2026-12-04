# Claude API fallback worker

Use this local command when the coordinator routes a small read-only task to a Claude API worker. It submits one tool-free Messages request and saves the reply for human review. It uses Python 3.10+ and Git. Live execution reads a dedicated Windows Generic Credential.

## Offline checks

From the umbrella checkout that contains this script, run the standard-library test suite. The suite uses synthetic requests and responses.

```sh
bash scripts/run-logged.sh claude-worker-offline -- python -B -m unittest discover -s scripts/claude-api-worker -p 'test_*.py' -v
```

Save a request JSON locally, for example under the ignored `.agent-bridge/claude-api-worker/` directory. Replace `FULL_PUBLIC_COMMIT_SHA` with the full SHA printed by Git. The amount below is a fixture for review. Use an owner-approved amount for a real request.

```json
{
  "id": "readme-smoke-01",
  "workstream": "claude-worker-smoke",
  "budget_usd": "0.25",
  "max_output_tokens": 128,
  "task": "Summarize the purpose of this public documentation in one sentence.",
  "sources": [
    {
      "repo": "umbrella",
      "commit": "FULL_PUBLIC_COMMIT_SHA",
      "path": "docs/ai/README.md",
      "first_line": 1,
      "last_line": 3
    }
  ]
}
```

Valid source repository names are `umbrella`, `core`, `trust`, `search`, and `frontend`. Each source must be a regular UTF-8 text file at a commit reachable from that public repository's locally recorded `origin/main`. The worker reads the selected blob and lines, so changes in a working tree do not change the excerpt. Refresh the remote-tracking ref if needed.

```powershell
$request = '.agent-bridge/claude-api-worker/request.json'
python -B scripts/claude-api-worker/worker.py prepare $request
```

Use `--workspace <umbrella-root>` before the subcommand if the script runs from a separate worktree. `prepare` saves the exact outbound request, pricing assumptions, and budget in `~/.bcc-claude-api-worker/previews/` and prints the preview path, request digest, and maximum modeled cost. Review the preview for sensitive content before approving its digest. Keep credentials, private handoffs, member data, and production evidence out of the task and excerpts.

## Owner-approved live trial

1. Record the workstream claim in the shared `.agent-bridge/mailbox/` using its existing Markdown format. Add the request ID, workstream, and digest to the front matter. The claim coordinates ownership, while the owner separately approves the content, digest, and spend.

   ```yaml
   worker_request: readme-smoke-01
   workstream: claude-worker-smoke
   worker_digest: FULL_PREVIEW_SHA256
   ```

2. In Anthropic Console, use a dedicated workspace with a provider-side spending limit and confirm that its billing and residency settings match the pricing the preview shows. Create a normal workspace API key. In Windows Credential Manager, choose **Windows Credentials**, then **Add a generic credential**. Set the target to `BlueCollarCrypto.ClaudeApiWorker`, enter a label for the username, and enter the key as the password. Keep the key in Credential Manager.
3. After approval, use the matching claim filename and preview digest. Check the result file locally and report a reviewed summary through the mailbox.

   ```powershell
   python -B scripts/claude-api-worker/worker.py run $request --approve FULL_PREVIEW_SHA256 --claim CLAIM_FILENAME.md
   python -B scripts/claude-api-worker/worker.py status
   ```

The worker uses pinned Haiku 4.5 at published direct API standard global pricing. It reserves the model's full 200,000-token context at $1 per million input tokens plus the requested output limit at $5 per million tokens. For example, a 128-token output limit reserves $0.200640. A single local SQLite ledger counts settled charges and unresolved reservations against each approved cumulative `budget_usd`. Keep the same ledger across requests. The provider-side workspace limit covers account billing and usage outside this worker. [Claude model limits](https://platform.claude.com/docs/en/models/overview) · [Pricing](https://platform.claude.com/docs/en/about-claude/pricing) · [Workspace spending limits](https://platform.claude.com/docs/en/manage-claude/workspaces)

A timeout, rejected response, or uncertain usage leaves the reservation in place. Check `status` for the request ID and UTC reservation time, then compare it with Console records with the owner. This version keeps unresolved reservations locked and has no release command. The worker sends once per request ID without retries or redirects. A successful trial still needs a Console usage check to verify billing attribution and whether any available subscriber credits applied. [API credits for subscribers](https://platform.claude.com/docs/en/about-claude/api-credits-for-subscribers)

The reply file contains untrusted text. Review it before copying a result to the mailbox or acting on it. The worker has no tools and the mailbox does not launch it.
