# Agent Scope 3.3 implementation contract

This implements the approved original milestone, not a new authentication or
signed identity system. A principal is the authenticated WordPress user ID;
request author/agent headers and loadout names never select another principal.
Administrators retain trusted control. Existing key grants and exact archive
scope enrollment remain prerequisites. New rules may narrow, never widen them.

## Policy

- Persist one versioned, validated policy per key or archive scope, using private
  non-autoloaded WordPress options. No canonical archive payload or old receipt is
  rewritten. A missing policy is explicit backward-compatible shared visibility;
  malformed policy denies nonadministrators. Shared means existing grant holders,
  never anonymous/public access. No implicit owner migration from author strings.
- Visibility is shared, private (owner only), team (owner or matching assigned
  team), or restricted (owner or explicit user-ID allowlist). Administrators alone
  assign policies, ownership, teams, read scopes and loadouts. Unknown/malformed
  subjects or labels fail closed. Team IDs are literal case-sensitive labels.
- Per-agent namespace and tag read allowlists are independent nullable dimensions:
  null means no extra restriction; [] denies all. OR within a dimension, AND
  across configured dimensions. Namespace matches exact or slash descendants;
  tags match exact. Missing labels cannot satisfy a configured allowlist.
- Archive scopes have administrator-assigned namespace/tags and one visibility
  envelope inherited by original events, checkpoints, sessions, artifacts,
  proposals, receipts and change/count feeds. Existing exact enrollment is still
  required. Curated derived-memory additionally inherits source scope policy,
  without reinterpreting historical explicit shared-store publication as a new
  archive enrollment grant. Source restrictions cannot be dropped by copying or
  requesting an alternative retrieval surface.
- A curated entry cannot be read, overwritten, deleted, linked, revised or
  re-tagged through a deny. New/changed content must satisfy the proposed labels
  as well as the original access decision. Policy management does not mutate the
  content itself; policy persists over deletion/recreation of a key.
- Filter before pagination, totals, metadata aggregation and semantic candidate
  selection. Do not fetch hidden values simply to filter them. Missing/hidden
  relations and revisions must not expose their content or aggregate counts.

## Loadouts and administration

Each authenticated agent can retrieve only its assigned named loadouts. A
loadout contains literal key/namespace/tag selectors plus bounded entry/byte
budgets; selection is deterministic, authorized at read time and is NOT a grant.
REST and native server MCP use the same selector. No automatic prompt injection
or cloud capture is claimed. Read scopes and loadout controls are available to
administrators; existing native clients continue to work without reinstalling.

API contract and hosted positive/negative tests are delivered with the release
candidate. Public release requires the cross-surface denial matrix and actual
WordPress database/permission behavior, not only helper unit tests. Preserve the
working owner pilot; the unresolved CLI child hook test remains a separate open
integration gate and must not be marked passed from healthy worker status.

## API examples

Administrator: `POST /wp-json/botcreds-memory/v1/agent-scope`

```json
{"user_id":123,"policy":{"namespaces":["project/newsroom"],"tags":["approved"],"teams":["newsroom"],"loadouts":{"default":{"namespaces":["project/newsroom"],"limit":20,"max_bytes":32768}}}}
```

Administrator: `POST /wp-json/botcreds-memory/v1/visibility`

```json
{"kind":"key","identity":"project/newsroom/decision","policy":{"visibility":"team","owner":123,"teams":["newsroom"]}}
```

Use `kind: "scope"` for an enrolled archive scope; its policy may additionally
set `namespace` and `tags`. Key policies use the entry's stored namespace/tags.
`GET /agent-scope` returns the caller's policy; only an administrator may inspect
another `user_id`. `GET /visibility` is administrator-only. An agent requests
`GET /context?loadout=default` or MCP `get_context` with `{"loadout":"default"}`.
There is no caller-supplied principal. Existing grant enrollment is still needed.
The default loadout is optional: unassigned names return 404, not a fallback to
all memories. Loadout selectors are ANDed across key/namespace/tag dimensions.
`all_authorized: true` is explicit and cannot be mixed with selectors.
`entry_bytes` budgets serialized entry data, not the whole HTTP envelope.

Options are server-side metadata, not encrypted private storage. WordPress
administrators and database/backup operators remain trusted. Do not treat this
as cross-tenant isolation from the site owner or as signed agent identity.

### Operator / release notes

The submenu registers after the parent menu (priority 20); merely rendering its
PHP callback does not establish that the real wp-admin URL works. Native browser
navigation and policy save/readback are part of acceptance. Distribution must
retain existing `assets/codex`, `docs/suggestions.md` and the four shipped
`adapters/reference` modules, not only PHP runtime files. No reinstall or broader
capture enrollment is required to apply server read policies.
