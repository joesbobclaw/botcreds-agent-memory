# Agent Memory for OpenClaw — 3.4 development preview

This is a companion, not the WordPress plugin. Start in a disposable OpenClaw profile and use a synthetic WordPress archive scope. Nothing here installs automatically, enrolls a remote scope, backfills history, or sends messages to a channel.

## Read-only archive tools

1. Extract the entire kit into an operator-controlled directory. Keep its layout intact. Use an absolute path to Python 3 and a supported OpenClaw runtime.
2. Have the WordPress operator grant archive read access for one exact scope. Create an owner-only directory (0700) with an owner-only credential JSON (0600: `site_url`, `username`, `password`) and a separate recall JSON (0600: `site`, `scope`, `credential_file`). Both site values must match the HTTPS origin; the credential filename must be absolute. Never paste the password into chat or include it in OpenClaw config.
3. Merge the example fragment below using the host's config workflow. Back up the profile and record an undo before editing. Preserve any existing restrictions and replace the paths and session key with reviewed exact values. `runtimeRoot` must point at the kit's **adapters** directory, not a plugin snapshot.
4. In the test profile, inspect `openclaw plugins inspect botcreds-context-sync --runtime`. Use an approved session to find an exact synthetic archive record, then check the actual tool call and citation. Verify an unbound control session cannot use those tools. Tools may be deferred behind OpenClaw tool search; a catalog entry alone is not evidence of successful recall.

```json
{
  "plugins": {
    "allow": ["botcreds-context-sync"],
    "load": {"paths": ["/absolute/kit/adapters/openclaw"]},
    "entries": {
      "botcreds-context-sync": {
        "enabled": true,
        "config": {
          "python": "/absolute/python3",
          "runtimeRoot": "/absolute/kit/adapters",
          "recallBindings": [
            {"sessionKey": "agent:main:qa:archive", "configFile": "/private/recall.json"}
          ]
        }
      }
    }
  },
  "tools": {"alsoAllow": [
    "agent_memory_search_project_history",
    "agent_memory_read_archived_exchange",
    "agent_memory_list_recent_sessions",
    "agent_memory_project_archive_status"
  ]}
}
```

The tools return untrusted historical evidence. The latest archived session is not necessarily the latest native session. Archive capture and curated memory are separate.

## Optional capture and worker health

Use `adapters/context_sync/config.example.json` as a template, removing all unrelated routes. Capture requires an exact channel/account/conversation/session tuple, an explicit scope and audience, and independent server-side grants. Use a private capture config and independent empty SQLite outbox. Never reuse a queue under a different audience binding. Use separate least-privilege read and worker credentials when supported.

Locally enroll using `python3 adapters/context_sync/capture.py --config /private/capture.json enroll`. Then add absolute `captureScript` (the kit's `adapters/context_sync/capture.py`) and `captureConfig` paths to the plugin config. Start a supervised worker using the arguments below after inspecting the configuration. The WordPress site must support encoded archive batches, scoped deletions and checkpoints.

```sh
python3 adapters/context_sync/worker.py --config /private/capture.json \
  --credential-file /private/worker-credential.json --health /private/health.json
```

Add `heartbeatBindings` only if desired (each row has an exact `sessionKey` and absolute `healthFile`). On OpenClaw releases that migrated heartbeats to automations, set `trigger: "cron"` on a dedicated, explicitly bound scheduled health session. Older native heartbeat bindings default to `trigger: "heartbeat"`. Neither accepts foreground user turns. Conversation-sensitive typed hooks can require `hooks.allowConversationAccess: true` on the plugin entry. Only enable that on a reviewed test profile; do not weaken host permission gates to make a diagnostic disappear. Heartbeat logging is local and content-free.

Confirm an approved prompt and delivered reply actually appear in WordPress, a wrong channel does not, and an interrupted worker drains on restart. Test remote deletion and checkpoint receipts against a disposable archive; healthy status is not proof of capture coverage. Conflict diagnostics are available via `capture.py --config /private/capture.json conflicts --scope project/example`; conflicting identities are quarantined, not merged or replayed into a chat.

## Pause and undo

Disable the plugin entry or remove its capture binding, then stop the worker. Stopping only the worker does not stop capture hooks from queueing. Restore the reviewed backup or remove only the added plugin/tool settings; preserve unrelated configuration. Keep the private queue for inspection or explicitly dispose of it under your retention policy. Undo does not delete WordPress records or native conversations.

See the development QA notes for remaining release gates. Do not install this preview in production.

Channel Markdown bindings default to create-only pulls. Set `managed_file: true`
only for a worker-managed private file whose editors all take the exclusive
flock on the persistent `.<filename>.lock` before writing. The worker checks
exact bytes under that lock and atomically replaces the file. Ordinary text
editors do not honor this convention; leave managed mode off for those files.

## Session-end reports and summary drafts

The worker's `--session-end-checkpoints` opt-in records verified end
checkpoints. The separate `--session-end-coverage-reports` opt-in publishes
event counts, not a semantic summary. Neither sends text to a model.

For an on-demand semantic draft, bind the exact session under
`extractBindings` with an approved provider/model, private credential
and explicit export configuration. Use
`agent_memory_draft_session_summary` only after the user approves the
specific evidence and potentially billable generation. It requires the
matching server's metadata-only checkpoint response and returns an unsaved
draft. Use the separately bound `agent_memory_save_session_summary`
only after the user approves the exact text to store.

## Scheduled curated change detection

In a QA profile, add an exact `curatedDeltaBindings` row with
`sessionKey`, an absolute private `configFile`, and trigger `heartbeat`
or `cron` to match the host-reported trigger. The private binding contains
`approved: true`, an approved `audience`, and an absolute
`credential_config` path. Use a curated configuration with a slash-terminated
`key_prefix`, a dedicated scoped account, and `allow_write: false`.

The first successful poll logs `initialized`; later polls log `changed`
or `unchanged`. The local baseline stores fingerprints, not entry text.
This is detection for prefixes of at most 50 visible entries, not a lossless
event feed or a local copy of the entries. An unavailable or incomplete
snapshot reports `sync_failed` without advancing the baseline. Remove the
exact binding to pause polling.

For a one-shot operator workflow, use the capture CLI's
`summary-references --scope … --checkpoint …` to inspect the exact
selection. After reviewing the original messages, store an owner-only
approval JSON with `selection`, `scope`, `site`, `provider`, `model`,
`export_approved: true` and `generation_approved: true`. Then run
`draft-reviewed-summary --scope … --checkpoint … --extractor-config …
--approval-file …` with the same capture config. Use a private terminal:
the result contains draft text. There is no automatic retry or save.

Curated search uses text matching by default. To permit embedding queries,
an operator must set `allow_semantic: true` in the private curated binding.
Each semantic query still requires user approval to send that exact query
to the configured provider. Leave this off for unattended recall.

### Stage a reviewed draft locally

On an isolated QA worker, put the reviewed job in an owner-only JSON file
inside a private directory. The file has four fields: `scope`, `checkpoint`,
`extractor_config` (an absolute path), and `approval` (the approval object
described above). With the normal worker arguments, add
`--once --reviewed-draft-job /absolute/private/review.json`.
Do not run a second worker against the same outbox.

The worker requires a healthy poll and a verified, caught-up deletion feed
before dispatch. It rechecks deletions and the exact selection before
creating `review.draft.json` with owner-only permissions. It never replaces
an existing draft. Logs contain status only; the draft file itself contains
private text. Review and dispose of the local draft under the same retention
policy as its source, including after source deletion. Remove the job file
to withdraw unused approval. A timeout or missing draft is not a reason
to rerun generation automatically. WordPress is not updated by this command.

Use `pending-summary-reviews --scope … --limit 20` with the capture CLI
to find recent local session-end checkpoints eligible for review. The
command scans at most 100 verified checkpoint rows, returns references
only, and skips paused or deleted checkpoints and those already attempted
by the one-shot worker. `more_or_scan_limited` means the view is not
exhaustive. When the result includes `next_before`, pass that value to
`--before` with the same scope to check older rows. This is a local
pagination cursor, not a frozen snapshot. A listed checkpoint is not authorization to export it;
review and approve the evidence separately before generation.
