## Agent Memory

This project uses BotCreds Agent Memory for persistent context across sessions.

### Setup
Set env vars before running Codex:
- `BOTCREDS_MEMORY_URL` — your WordPress site URL (e.g. `https://yoursite.com`)
- `BOTCREDS_MEMORY_KEY` — your application password (`username:app_password`)

### Conversation archive versus curated memory

These are different stores, not interchangeable tools:

- `search_memory`/`get_memory` search curated key/value entries. `set_memory` saves a selected fact or summary there; it does not sync or enumerate original conversations.
- When asked about past conversations, sessions, what was discussed or captured source exchanges, use the project-scoped `agent_memory_archive.search_project_history` tool and verify originals with `read_archived_exchange`. Cite source/session/event. Use the returned cursor when `more_candidates` is true before claiming a complete search. `project_archive_status` reports archive scope status, not complete native capture coverage.
- For “last N” or recent-session questions, use `list_recent_sessions(source="codex", limit=N)` when available and follow `next_offset` while `more_sessions` is true. Do not guess recency from marker/topic searches. Archived session IDs can include app-generated requests or incomplete fragments; use the returned evidence and coverage fields rather than claiming complete human conversations. If this tool is missing, disclose the retrieval limitation.
- An empty curated-memory search does **not** establish that no archived conversations exist. The native companion must be configured/trusted in the active approved local project for its archive tools to appear. If the archive tools are unavailable, say that this session lacks archive access; do not claim the archive is empty or silently substitute local history.
- Do not harvest local history, widen capture roots, or save a local-history-derived summary merely to make an archive lookup appear successful. If the user explicitly requests a curated summary, identify its actual source and do not call it original archive evidence.
- Neither tool family automatically loads all history into the current context. Capture remains separately enrolled and future-only; tool availability, capture receipts and retrieval are distinct checks.

### Usage Rules
1. **Before starting any task:** call `search_memory` with the task topic to load relevant prior context.
2. **After completing a task:** call `set_memory` to save key decisions, files changed, and outcomes. Use namespaced keys like `project/feature-name` or `decision/topic`.
3. **During a task:** call `set_memory` for any significant intermediate decision worth preserving.

### Tool Reference
- `get_memory(key)` — exact key lookup
- `set_memory(key, value, tags[])` — create or update
- `search_memory(query, limit?)` — semantic or text search

Memory server: `$BOTCREDS_MEMORY_URL/wp-json/botcreds-memory/v1/`
