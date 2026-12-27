# 3.2 Suggestions: complete review and application workflow

Automatic OpenClaw/Claude Code capture is excluded. See the release QA report for verified workflow coverage.

## Operator path

1. An administrator opens **Agent Memory → Suggestions** and selects an archive scope in which their WordPress account is explicitly enrolled. Without enrollment, the page explains the host CLI command. No grant is inferred from administrator status or access to curated memory.
2. Select up to ten archived original messages, specify the exact configured Connector provider/model and explicitly authorize source export and potentially billable generation. Existing curated KV entries are not transcripts. Native processing uses WordPress AI Client/Connectors when available; the external processing API remains usable independently.
3. Inspect the ephemeral preview, its recorded rationale and exact original quotes. Save useful candidates to the pending Suggestions inbox. Nothing is saved automatically. Unsaved previews disappear on navigation.
4. Expand original evidence with dates and authenticated source passages, related same-topic proposals and typed links. These are review signals, not automatic semantic contradiction detection. Approve or dismiss with a note.
5. Revise by creating a new pending proposal. The original stays immutable, original citations are retained, and a supersedes link records ancestry. Review notes do not silently alter current memory.
6. For an approved fact/decision, separately confirm publication to the **shared curated store**, whose readers may differ from archive participants. See the currently applied topic statement before replacing it. Apply requires administrator capability plus archive enrollment. Review by an enrolled nonadministrator alone does not grant shared-store publication or provider spending.
7. Retrieve applied memory through existing entry/search/MCP interfaces. Application schedules the usual optional embeddings work after commit; exact-text search does not depend on it. Skill file suggestions remain inspectable text only: no file installation or execution.

## API parity

- `POST /proposals/ID/revisions`: `scope`, stable client `revision_id`, `expected_payload_hash`, `statement`, `rationale`. Reuse the revision ID and unchanged payload for a lost-ack retry. Result starts pending and preserves evidence and ancestry.
- Existing `POST /proposals/ID/reviews`: explicit acceptance/rejection CAS remains review-only.
- `POST /proposals/ID/apply`: `scope`, integer `expected_review_revision`, explicit `replaces` (empty string for a new topic), `shared_store_authorized:true`. Requires accepted current revision, enrolled administrator and transactional storage. No arbitrary destination key or executable files.
- Application writes and its immutable receipt are one scope-locked database transaction. Failure rolls back memory, revision and receipt. Repeated application does not create another revision or restore a superseded/deleted entry. The response distinguishes `current`, `replayed` and writes performed by this request.

## Managed memory and replacement

Each scope/topic maps to one reserved key `derived-memory/SHA256(scope)/SHA256(topic)`. Its value contains kind, statement, scope, topic, originating proposal ID and producer label. This is searchable curated-store memory, not archive storage. Existing curated grants remain required. In 3.3, managed derived memory also inherits source-scope visibility and taxonomy policy. Hashes in the key are identifiers, not encryption or access controls.

Generic upsert cannot overwrite managed keys (including case/collation aliases of existing keys). Revise/review/apply instead. Generic deletion remains allowed. Applying to an occupied topic requires the exact currently applied proposal ID and hash; it never blindly overwrites unrelated memory. This keeps old statements in the normal revision history until managed source deletion.

Applied proposals cannot receive a new review decision. Make a new pending revision and apply it deliberately; acceptance alone is never a replacement. An application receipt remains available for replay even if the current entry was deleted or superseded, and does not resurrect it.

## Deletion

Deleting original source sessions purges their dependent proposals/reviews/application receipts, their matching managed revision snapshots, and current managed memory if it still corresponds to that application. Whole-scope retirement covers managed derived memory too. Deleting a current decision never reactivates an older decision. External exports, caches, provider retention and backups are outside this managed deletion guarantee. Independent manually copied memories remain independent.

## Request safety

Dashboard actions require administrator capability and a WordPress nonce, and use the same scope-enforcing handlers as the API. Generated/source text is escaped, not interpreted as markup or executed. Browser refresh cannot re-run an already-submitted generation ticket: an atomic content-free option receipt claims it before a potentially paid call. Ticket receipts persist (no text or credentials), and there is no automatic retry after uncertain outcomes. API previews remain explicitly non-idempotent as documented in NATIVE_PROCESSING.md.

Not included: automatic collection, background extraction, automatic approval/promotion, Skill installation, a new provider key store, or automatic semantic resolution of conflicting claims.
