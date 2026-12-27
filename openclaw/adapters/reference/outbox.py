"""Explicitly enrolled message capture; no transcript scanning, tool capture, or daemon.

Caller supplies reviewed/redacted eligible message events. Credentials stay in env.
SQLite is the durable queue, not a mirror of curated memory.
"""
import argparse
import base64
from datetime import datetime
import hashlib
import json
import os
from pathlib import Path
import random
import re
import sqlite3
import time
import urllib.error
import urllib.parse
import urllib.request


FIELDS = ("event_id", "session_id", "source", "sequence", "type", "occurred_at",
          "content", "redacted", "truncated")


def project_provenance(project):
    if not isinstance(project, dict) or set(project) != {"root", "path"}:
        raise ValueError("Invalid project provenance")
    root, path = project["root"], project["path"]
    if (not isinstance(root, str) or not root.startswith(("/", "~/")) or root in ("/", "~/")
            or len(root.encode()) > 2048 or root.endswith("/")
            or not isinstance(path, str) or len(path.encode()) > 2048
            or any(c in root + path for c in ("\\", "\x00", "\n", "\r"))
            or any(part in ("", ".", "..") for part in (root[2:] if root.startswith("~/") else root[1:]).split("/"))
            or (path != "." and (path.startswith("/") or any(part in ("", ".", "..") for part in path.split("/"))))):
        raise ValueError("Invalid project path")
    return {"root": root, "path": path}


def canonical(event):
    if not isinstance(event, dict) or not set(FIELDS) <= set(event) or set(event) - set(FIELDS) - {"supersedes", "project"}:
        raise ValueError("Event must contain exactly the protocol fields")
    for key in ("event_id", "session_id", "source"):
        if not isinstance(event[key], str) or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}", event[key]):
            raise ValueError("Invalid event identity")
    if (type(event["sequence"]) is not int or not 0 <= event["sequence"] <= 2147483647
            or event["type"] not in ("user_message", "assistant_message")
            or not isinstance(event["occurred_at"], str)
            or not re.fullmatch(r"\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ", event["occurred_at"])
            or not isinstance(event["content"], str) or len(event["content"].encode("utf-8")) > 32768
            or type(event["redacted"]) is not bool or type(event["truncated"]) is not bool):
        raise ValueError("Invalid message event")
    datetime.strptime(event["occurred_at"], "%Y-%m-%dT%H:%M:%SZ")
    result = {key: event[key] for key in FIELDS}
    if "supersedes" in event:
        ref = event["supersedes"]
        if (not isinstance(ref, dict) or set(ref) != {"event_id", "content_hash"}
                or not isinstance(ref["event_id"], str) or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}", ref["event_id"])
                or ref["event_id"] == event["event_id"] or not isinstance(ref["content_hash"], str)
                or not re.fullmatch(r"[a-f0-9]{64}", ref["content_hash"])):
            raise ValueError("Correction must identify another original and its content hash")
        result["supersedes"] = {key: ref[key] for key in ("event_id", "content_hash")}
    if "project" in event:
        result["project"] = project_provenance(event["project"])
    return json.dumps(result, ensure_ascii=False, separators=(",", ":"))


def valid_scope(scope):
    return isinstance(scope, str) and len(scope) <= 128 and re.fullmatch(r"[a-z0-9][a-z0-9_-]*(/[a-z0-9][a-z0-9_-]*)*", scope)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None  # Never forward the Authorization header to another origin.


class Outbox:
    def __init__(self, filename, site):
        url = urllib.parse.urlsplit(site)
        if url.scheme != "https" or not url.netloc or url.username or url.password or url.query or url.fragment:
            raise ValueError("Use an HTTPS site URL without credentials/query/fragment")
        self.site = site.rstrip("/")
        filename = Path(filename)
        filename.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        if filename.is_symlink() or filename.parent.stat().st_mode & 0o077:
            raise ValueError("Outbox requires a private directory (mode 0700)")
        fd = os.open(filename, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
        os.close(fd)
        os.chmod(filename, 0o600)
        self.db = sqlite3.connect(filename)
        self.db.row_factory = sqlite3.Row
        self.db.execute("PRAGMA journal_mode=WAL")
        self.db.execute("PRAGMA synchronous=FULL")
        self.db.execute("PRAGMA secure_delete=ON")
        self.db.executescript("""
            CREATE TABLE IF NOT EXISTS deleted_resources (
                scope TEXT NOT NULL, resource TEXT NOT NULL, identity TEXT NOT NULL,
                PRIMARY KEY(scope, resource, identity));
            CREATE TABLE IF NOT EXISTS retired_scopes (scope TEXT PRIMARY KEY);
            CREATE TABLE IF NOT EXISTS change_cursors (scope TEXT PRIMARY KEY, cursor TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS config (name TEXT PRIMARY KEY, value TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS scopes (scope TEXT PRIMARY KEY, paused INTEGER NOT NULL DEFAULT 0);
            CREATE TABLE IF NOT EXISTS event_refs (
                identity TEXT PRIMARY KEY, source TEXT NOT NULL, session_id TEXT NOT NULL,
                event_id TEXT NOT NULL, sequence INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS checkpoints (
                identity TEXT PRIMARY KEY, scope TEXT NOT NULL, manifest TEXT NOT NULL,
                manifest_hash TEXT NOT NULL, receipt TEXT);
            CREATE TABLE IF NOT EXISTS queue (
                identity TEXT PRIMARY KEY, scope TEXT NOT NULL, event_json TEXT,
                content_hash TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'pending',
                attempts INTEGER NOT NULL DEFAULT 0, next_attempt REAL NOT NULL DEFAULT 0);
        """)
        with self.db:
            self.db.execute("INSERT OR IGNORE INTO config VALUES ('site',?)", (self.site,))
        if self.db.execute("SELECT value FROM config WHERE name='site'").fetchone()[0] != self.site:
            self.db.close()
            raise ValueError("Outbox is bound to a different server; use a separate database")

    def enroll(self, scope):
        if not valid_scope(scope):
            raise ValueError("Invalid exact archive scope")
        if self.db.execute("SELECT 1 FROM retired_scopes WHERE scope=?", (scope,)).fetchone():
            raise ValueError("Scope was permanently retired; choose a new scope")
        with self.db:
            self.db.execute("INSERT OR IGNORE INTO scopes(scope) VALUES (?)", (scope,))

    def resume(self, scope):
        if self.status(scope)["retired"]:
            raise ValueError("Retired scopes cannot resume")
        with self.db:
            self.db.execute("UPDATE scopes SET paused=0 WHERE scope=?", (scope,))

    @staticmethod
    def session_identity(scope, source, session_id):
        return hashlib.sha256("\0".join((scope, source, session_id)).encode()).hexdigest()

    def _deleted(self, scope, resource, identity):
        return self.db.execute("SELECT 1 FROM deleted_resources WHERE scope=? AND resource=? AND identity=?",
                               (scope, resource, identity)).fetchone() is not None

    def _purge_scope_derivatives(self, scope):
        """Extension point; called inside the same SQLite transaction as source purge."""

    def _purge_session_derivatives(self, scope, identity):
        """Extension point for managed processing drafts."""

    def _purge_resource_derivatives(self, scope, resource, identity):
        """Extension point for explicitly negotiated processing invalidations."""

    def _purge_session(self, scope, identity):
        # Caller holds the SQLite transaction. Retain only an opaque permanent tombstone.
        self.db.execute("INSERT OR IGNORE INTO deleted_resources VALUES (?,'session',?)", (scope, identity))
        rows = self.db.execute("SELECT q.identity,r.source,r.session_id FROM queue q JOIN event_refs r ON q.identity=r.identity WHERE q.scope=?", (scope,)).fetchall()
        for row in rows:
            if self.session_identity(scope, row["source"], row["session_id"]) == identity:
                self.db.execute("DELETE FROM event_refs WHERE identity=?", (row["identity"],))
                self.db.execute("DELETE FROM queue WHERE identity=?", (row["identity"],))
        for row in self.db.execute("SELECT identity,manifest FROM checkpoints WHERE scope=?", (scope,)).fetchall():
            manifest = json.loads(row["manifest"])
            if self.session_identity(scope, manifest["source"], manifest["session_id"]) == identity:
                self.db.execute("INSERT OR IGNORE INTO deleted_resources VALUES (?,'checkpoint',?)", (scope, row["identity"]))
                self.db.execute("DELETE FROM checkpoints WHERE identity=?", (row["identity"],))

        self._purge_session_derivatives(scope, identity)

    def delete_conversation(self, scope, source, session_id, *, confirm_session_id, send=None):
        if not self.status(scope)["enrolled"] or self.status(scope)["retired"]:
            raise ValueError("Scope is not enrolled locally")
        for value in (source, session_id):
            if not isinstance(value, str) or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}", value):
                raise ValueError("Invalid conversation identity")
        if confirm_session_id != session_id:
            raise ValueError("Exact session confirmation required")
        identity = self.session_identity(scope, source, session_id)
        body = json.dumps(dict(scope=scope, source=source, session_id=session_id,
                               confirm_session_id=confirm_session_id)).encode()
        reply = (send or (lambda body: self._post("sync/delete-session", body)))(body)
        if (not isinstance(reply, dict) or reply.get("scope") != scope or reply.get("status") != "deleted"
                or reply.get("session_identity_hash") != identity or reply.get("managed_content_purged") is not True):
            raise ValueError("Deletion acknowledgment is not verified; retry the same identity")
        with self.db:
            self._purge_session(scope, identity)
        return dict(self.status(scope), local_storage_maintenance=self._storage_cleanup(), conversation_deleted=True)

    def enqueue(self, scope, event, *, reviewed=False):
        if not reviewed:
            raise ValueError("Caller must review/redact content before capture")
        if not self.status(scope)["enrolled"] or self.status(scope)["retired"]:
            raise ValueError("Scope is not enrolled locally")
        encoded = canonical(event)
        if self._deleted(scope, "session", self.session_identity(scope, event["source"], event["session_id"])):
            raise ValueError("Conversation was permanently deleted; use a new session identity")
        digest = hashlib.sha256(encoded.encode()).hexdigest()
        identity = hashlib.sha256("\0".join((scope, event["source"], event["session_id"], event["event_id"])).encode()).hexdigest()
        with self.db:
            self.db.execute("UPDATE scopes SET paused=paused WHERE scope=?", (scope,))  # Acquire writer lock before checking tombstones.
            if self.status(scope)["retired"] or self._deleted(scope, "session", self.session_identity(scope, event["source"], event["session_id"])):
                raise ValueError("Conversation or scope was permanently deleted")
            old = self.db.execute("SELECT content_hash FROM queue WHERE identity=?", (identity,)).fetchone()
            if old and old[0] != digest:
                raise ValueError("Changed payload for immutable event ID; use a new correction ID")
            self.db.execute("INSERT OR IGNORE INTO queue(identity,scope,event_json,content_hash) VALUES (?,?,?,?)",
                            (identity, scope, encoded, digest))
            self.db.execute("INSERT OR IGNORE INTO event_refs VALUES (?,?,?,?,?)",
                            (identity, event["source"], event["session_id"], event["event_id"], event["sequence"]))
        return identity

    def status(self, scope):
        counts = {row["state"]: row["n"] for row in self.db.execute(
            "SELECT state,COUNT(*) n FROM queue WHERE scope=? GROUP BY state", (scope,))}
        state = self.db.execute("SELECT paused FROM scopes WHERE scope=?", (scope,)).fetchone()
        cursor = self.db.execute("SELECT cursor FROM change_cursors WHERE scope=?", (scope,)).fetchone()
        totals = self.db.execute("SELECT COALESCE(SUM(LENGTH(event_json)),0),COALESCE(SUM(attempts),0) FROM queue WHERE scope=?", (scope,)).fetchone()
        return {"counts": counts, "enrolled": state is not None, "paused": bool(state and state[0]),
                "retired": self.db.execute("SELECT 1 FROM retired_scopes WHERE scope=?", (scope,)).fetchone() is not None,
                "change_cursor": cursor[0] if cursor else "0", "queued_text_bytes": totals[0],
                "cumulative_upload_attempts": totals[1], "capture_coverage": "not_assessed"}

    @staticmethod
    def archive_wire_body(body):
        """Lossless wire envelope, never used for local identity/hash or stored text.

        Requires an encoded-transport-aware server; no raw fallback on rejection.
        """
        if not isinstance(body, bytes) or len(body) > 262144:
            raise ValueError("Archive request exceeds decoded limit")
        packet = json.loads(body)
        if not isinstance(packet, dict) or set(packet) != {"scope", "events"}:
            raise ValueError("Invalid canonical archive packet")
        events = packet["events"]
        if not isinstance(events, list) or not 1 <= len(events) <= 20:
            raise ValueError("Invalid archive event count")
        encoded = json.dumps(events, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
        return json.dumps({"scope": packet["scope"], "events_encoding": "base64-json-v1",
                           "events_base64": base64.b64encode(encoded).decode("ascii")},
                          separators=(",", ":")).encode("ascii")

    def _send(self, body):
        return self._post("archive/batches", self.archive_wire_body(body))

    def _post(self, path, body):
        return self._request(path, body=body)

    def _get(self, path):
        return self._request(path)

    def _request(self, path, body=None):
        credential = os.environ["BOTCREDS_ARCHIVE_CREDENTIAL"]
        token = base64.b64encode(credential.encode()).decode()
        request = urllib.request.Request(self.site + "/wp-json/botcreds-memory/v1/" + path,
            data=body, method="POST" if body is not None else "GET",
            headers={"Content-Type": "application/json", "Authorization": "Basic " + token})
        with urllib.request.build_opener(NoRedirect()).open(request, timeout=15) as response:
            raw = response.read(262145)
            if len(raw) > 262144:
                raise ValueError("Sync reply exceeds byte limit")
            return json.loads(raw)

    def purge_local_scope(self, scope):
        """Explicit local retirement, also used after a matching authenticated remote marker.

        Logical purge is durable. SQLite maintenance is best effort; not secure erasure of SSDs/backups.
        """
        if not valid_scope(scope):
            raise ValueError("Invalid scope")
        with self.db:
            self.db.execute("INSERT OR IGNORE INTO retired_scopes VALUES (?)", (scope,))
            self.db.execute("UPDATE scopes SET paused=1 WHERE scope=?", (scope,))
            self.db.execute("DELETE FROM event_refs WHERE identity IN (SELECT identity FROM queue WHERE scope=?)", (scope,))
            self.db.execute("DELETE FROM queue WHERE scope=?", (scope,))
            self.db.execute("DELETE FROM checkpoints WHERE scope=?", (scope,))
            self._purge_scope_derivatives(scope)
        return dict(self.status(scope), local_storage_maintenance=self._storage_cleanup(),
                    backup_copies="not_purged", secure_physical_erasure="not_claimed")

    def _storage_cleanup(self):
        maintenance = "complete"
        try:
            self.db.execute("VACUUM")
            if self.db.execute("PRAGMA wal_checkpoint(TRUNCATE)").fetchone()[0] != 0:
                maintenance = "pending"
        except sqlite3.OperationalError:
            maintenance = "pending"
        return maintenance

    def pull_changes(self, scope, get=None):
        if not self.status(scope)["enrolled"]:
            raise ValueError("Scope is not enrolled locally")
        cursor_row = self.db.execute("SELECT cursor FROM change_cursors WHERE scope=?", (scope,)).fetchone()
        cursor = cursor_row[0] if cursor_row else "0"
        path = "changes?" + urllib.parse.urlencode(dict(scope=scope, after=cursor))
        try:
            reply = (get or self._get)(path)
            if (not isinstance(reply, dict) or reply.get("scope") != scope
                    or type(reply.get("retired")) is not bool or not isinstance(reply.get("changes"), list)
                    or len(reply["changes"]) > 20 or not isinstance(reply.get("next_cursor"), str)
                    or not re.fullmatch(r"[0-9]{1,18}", reply["next_cursor"])):
                raise ValueError("Invalid change receipt")
            last = int(cursor)
            for change in reply["changes"]:
                if (not isinstance(change, dict) or type(change.get("id")) not in (int, str)
                        or not re.fullmatch(r"[0-9]{1,18}", str(change["id"])) or int(change["id"]) <= last
                        or (change.get("operation"), change.get("resource")) not in (
                            ("stored", "archive"), ("stored", "checkpoint"), ("stored", "session"), ("stored", "artifact"),
                            ("retired", "scope"), ("deleted", "session"), ("deleted", "checkpoint"), ("deleted", "artifact"),
                            ("stored", "proposal"), ("deleted", "proposal"))
                        or not isinstance(change.get("identity_hash"), str)
                        or not re.fullmatch(r"[a-f0-9]{64}", change["identity_hash"])):
                    raise ValueError("Invalid change entry")
                last = int(change["id"])
            if int(reply["next_cursor"]) != last:
                raise ValueError("Cursor does not match returned page")
            purged = False
            with self.db:
                for change in reply["changes"]:
                    if change["operation"] == "deleted":
                        purged = True
                        identity = change["identity_hash"]
                        self.db.execute("INSERT OR IGNORE INTO deleted_resources VALUES (?,?,?)", (scope, change["resource"], identity))
                        if change["resource"] == "session":
                            self._purge_session(scope, identity)
                        elif change["resource"] == "checkpoint":
                            self.db.execute("DELETE FROM checkpoints WHERE scope=? AND identity=?", (scope, identity))
                        self._purge_resource_derivatives(scope, change["resource"], identity)
                # The entire page and its cursor commit together, including deletion content removal.
                if reply["retired"]:
                    self.db.execute("INSERT OR IGNORE INTO retired_scopes VALUES (?)", (scope,))
                    self.db.execute("UPDATE scopes SET paused=1 WHERE scope=?", (scope,))
                    self.db.execute("DELETE FROM event_refs WHERE identity IN (SELECT identity FROM queue WHERE scope=?)", (scope,))
                    self.db.execute("DELETE FROM queue WHERE scope=?", (scope,))
                    self.db.execute("DELETE FROM checkpoints WHERE scope=?", (scope,))
                    self._purge_scope_derivatives(scope)
                    purged = True
                self.db.execute("INSERT OR REPLACE INTO change_cursors VALUES (?,?)", (scope, reply["next_cursor"]))
            maintenance = self._storage_cleanup() if purged else "not_needed"
            return dict(self.status(scope), changes_received=len(reply["changes"]), feed_verified=True,
                        feed_caught_up=len(reply["changes"]) < 20, local_storage_maintenance=maintenance)
        except urllib.error.HTTPError as error:
            error.close()
            if error.code in (401, 403, 410):
                with self.db:
                    self.db.execute("UPDATE scopes SET paused=1 WHERE scope=?", (scope,))
        except (OSError, ValueError, KeyError):
            pass
        return dict(self.status(scope), feed_verified=False)

    def sync_once(self, scope, *, get=None, send=None, now=None):
        result = self.pull_changes(scope, get=get)
        if not result["feed_verified"] or result["retired"] or not result["feed_caught_up"]:
            return result  # Do not upload before checking a potentially pending deletion.
        return self.flush(scope, send=send, now=now)

    def _handle_write_error(self, scope, error, deletion_codes):
        # A named resource tombstone may race the preflight feed. Only the
        # verified change feed may purge local data; a write error alone never can.
        pause = error.code in (401, 403, 410)
        try:
            if error.code == 410:
                try:
                    raw = error.read(4097)
                    body = json.loads(raw) if len(raw) <= 4096 else None
                    if (isinstance(body, dict) and isinstance(body.get("code"), str)
                            and body["code"] in deletion_codes
                            and isinstance(body.get("data"), dict) and body["data"].get("status") == 410):
                        pause = False
                except (OSError, ValueError, AttributeError, TypeError):
                    pass
        finally:
            error.close()
        if pause:
            with self.db:
                self.db.execute("UPDATE scopes SET paused=1 WHERE scope=?", (scope,))

    def flush(self, scope, send=None, now=None):
        now = time.time() if now is None else now
        state = self.status(scope)
        if not state["enrolled"] or state["paused"] or state["retired"]:
            return state
        rows = self.db.execute("SELECT * FROM queue WHERE scope=? AND state='pending' AND next_attempt<=? ORDER BY rowid LIMIT 20",
                               (scope, now)).fetchall()
        if not rows:
            return state
        selected, events = [], []
        for row in rows:
            event = json.loads(row["event_json"])
            body = json.dumps({"scope": scope, "events": events + [event]}, ensure_ascii=False, separators=(",", ":")).encode()
            if len(body) > 262144:
                break
            selected.append(row)
            events.append(event)
        body = json.dumps({"scope": scope, "events": events}, ensure_ascii=False, separators=(",", ":")).encode()
        # Reserve retries before network I/O. Concurrent flushes can resend, never silently lose data.
        with self.db:
            for row in selected:
                delay = min(3600, 30 * 2 ** min(row["attempts"], 7)) + random.uniform(0, 5)
                self.db.execute("UPDATE queue SET attempts=attempts+1,next_attempt=? WHERE identity=? AND state='pending'",
                                (now + delay, row["identity"]))
        try:
            reply = (send or self._send)(body)
            if not isinstance(reply, dict) or reply.get("scope") != scope or not isinstance(reply.get("receipts"), list):
                return self.status(scope)
            with self.db:
                for receipt in reply["receipts"]:
                    if not isinstance(receipt, dict) or type(receipt.get("index")) is not int or not 0 <= receipt["index"] < len(selected):
                        continue
                    row = selected[receipt["index"]]
                    event = events[receipt["index"]]
                    if any(receipt.get(key) != event[key] for key in ("event_id", "session_id", "source")) or receipt.get("content_hash") != row["content_hash"]:
                        continue
                    if receipt.get("status") == "stored":
                        self.db.execute("UPDATE queue SET state='stored',event_json=NULL WHERE identity=? AND state='pending'", (row["identity"],))
                    elif receipt.get("status") in ("conflict", "invalid"):
                        self.db.execute("UPDATE queue SET state=? WHERE identity=? AND state='pending'", (receipt["status"], row["identity"]))
        except urllib.error.HTTPError as error:
            self._handle_write_error(scope, error, ("session_deleted",))
        except (OSError, ValueError, KeyError):
            pass  # Generic failure: keep content pending; don't log credentials or source text.
        return self.status(scope)


    def prepare_checkpoint(self, scope, source, session_id, checkpoint_id, start_sequence,
                           through_sequence, *, capture_gaps=(), excluded_count=0):
        if not self.status(scope)["enrolled"] or self.status(scope)["retired"]:
            raise ValueError("Scope is not enrolled locally")
        for value in (source, session_id, checkpoint_id):
            if not isinstance(value, str) or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}", value):
                raise ValueError("Invalid checkpoint identity")
        if (type(start_sequence) is not int or type(through_sequence) is not int
                or not 0 <= start_sequence <= through_sequence <= 2147483647
                or through_sequence - start_sequence >= 100
                or type(excluded_count) is not int or not 0 <= excluded_count <= 2147483647
                or not isinstance(capture_gaps, (list, tuple)) or len(capture_gaps) > 99
                or any(not isinstance(gap, str) or len(gap.encode()) > 200 for gap in capture_gaps)):
            raise ValueError("Invalid bounded checkpoint range or gaps")
        if self._deleted(scope, "session", self.session_identity(scope, source, session_id)):
            raise ValueError("Conversation was permanently deleted")
        identity = hashlib.sha256((scope + "\0" + checkpoint_id).encode()).hexdigest()
        if self._deleted(scope, "checkpoint", identity):
            raise ValueError("Checkpoint identity was permanently deleted")
        rows = self.db.execute("""SELECT r.event_id,r.sequence,q.content_hash,q.state
            FROM queue q JOIN event_refs r ON r.identity=q.identity
            WHERE q.scope=? AND r.source=? AND r.session_id=? AND r.sequence>=? AND r.sequence<=?
            ORDER BY r.sequence,r.event_id""",
            (scope, source, session_id, start_sequence, through_sequence)).fetchall()
        if len(rows) > 100 or len({row["sequence"] for row in rows}) != len(rows):
            raise ValueError("Ambiguous sequence range; use a distinct source branch")
        gaps = list(capture_gaps)
        if any(row["state"] != "stored" for row in rows):
            gaps.append("local_upload_unacknowledged_at_checkpoint")
        manifest = dict(checkpoint_id=checkpoint_id, source=source, session_id=session_id,
                        start_sequence=start_sequence, through_sequence=through_sequence,
                        references=[dict(event_id=row["event_id"], sequence=row["sequence"],
                                         content_hash=row["content_hash"]) for row in rows],
                        capture_gaps=gaps, excluded_count=excluded_count)
        encoded = json.dumps(manifest, ensure_ascii=False, separators=(",", ":"))
        digest = hashlib.sha256(encoded.encode()).hexdigest()
        identity = hashlib.sha256((scope + "\0" + checkpoint_id).encode()).hexdigest()
        with self.db:
            self.db.execute("UPDATE scopes SET paused=paused WHERE scope=?", (scope,))
            if self.status(scope)["retired"] or self._deleted(scope, "session", self.session_identity(scope, source, session_id)) or self._deleted(scope, "checkpoint", identity):
                raise ValueError("Conversation or checkpoint was permanently deleted")
            old = self.db.execute("SELECT manifest_hash FROM checkpoints WHERE identity=?", (identity,)).fetchone()
            if old and old[0] != digest:
                raise ValueError("Checkpoint ID already has a different immutable manifest")
            self.db.execute("INSERT OR IGNORE INTO checkpoints(identity,scope,manifest,manifest_hash) VALUES (?,?,?,?)",
                            (identity, scope, encoded, digest))
        return identity

    def submit_checkpoint(self, identity, send=None):
        row = self.db.execute("SELECT * FROM checkpoints WHERE identity=?", (identity,)).fetchone()
        if row is None:
            raise ValueError("Checkpoint not found locally")
        if row["receipt"]:
            return json.loads(row["receipt"])
        result = dict(status="local_only", checkpoint_id=json.loads(row["manifest"])["checkpoint_id"])
        if self.status(row["scope"])["paused"]:
            return result
        body = json.dumps(dict(scope=row["scope"], manifest=json.loads(row["manifest"])),
                          ensure_ascii=False, separators=(",", ":")).encode()
        try:
            reply = (send or (lambda data: self._post("checkpoints", data)))(body)
            if (isinstance(reply, dict) and reply.get("scope") == row["scope"]
                    and reply.get("checkpoint_id") == result["checkpoint_id"]
                    and reply.get("manifest_hash") == row["manifest_hash"] and reply.get("status") == "stored"
                    and isinstance(reply.get("verification"), dict)
                    and type(reply["verification"].get("stored_complete")) is bool):
                with self.db:
                    self.db.execute("UPDATE checkpoints SET receipt=? WHERE identity=?", (json.dumps(reply), identity))
                return reply
        except urllib.error.HTTPError as error:
            self._handle_write_error(row["scope"], error, ("session_deleted", "checkpoint_deleted"))
        except (OSError, ValueError, KeyError):
            pass
        return result

    def before_compaction(self, scope, source, session_id, checkpoint_id, start_sequence,
                          through_sequence, *, send_events=None, send_checkpoint=None,
                          capture_gaps=(), excluded_count=0):
        identity = hashlib.sha256((scope + "\0" + checkpoint_id).encode()).hexdigest()
        existing = self.db.execute("SELECT manifest FROM checkpoints WHERE identity=?", (identity,)).fetchone()
        if existing:
            original = json.loads(existing[0])
            if (original["source"], original["session_id"], original["start_sequence"], original["through_sequence"]) != (source, session_id, start_sequence, through_sequence):
                raise ValueError("Checkpoint ID belongs to a different immutable range")
            original_gaps = [gap for gap in original["capture_gaps"] if gap != "local_upload_unacknowledged_at_checkpoint"]
            if original_gaps != list(capture_gaps) or original["excluded_count"] != excluded_count:
                raise ValueError("Checkpoint ID already records different capture exclusions")
            return self.submit_checkpoint(identity, send=send_checkpoint)
        # One bounded flush only. This is an explicit adapter entry point, not a native hook.
        self.flush(scope, send=send_events)
        identity = self.prepare_checkpoint(scope, source, session_id, checkpoint_id,
                                           start_sequence, through_sequence,
                                           capture_gaps=capture_gaps, excluded_count=excluded_count)
        return self.submit_checkpoint(identity, send=send_checkpoint)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--db", required=True)
    parser.add_argument("--site", required=True)
    parser.add_argument("--scope", required=True)
    parser.add_argument("action", choices=("enroll", "enqueue", "flush", "status", "resume", "sync", "pull", "retire-local", "delete-conversation"))
    parser.add_argument("--event-file")
    parser.add_argument("--source")
    parser.add_argument("--session-id")
    parser.add_argument("--confirm-session-id")
    parser.add_argument("--capture-reviewed", action="store_true")
    args = parser.parse_args()
    outbox = Outbox(args.db, args.site)
    try:
        result = None
        if args.action == "enroll": outbox.enroll(args.scope)
        elif args.action == "resume": outbox.resume(args.scope)
        elif args.action == "enqueue":
            with open(args.event_file, encoding="utf-8") as f: event = json.load(f)
            outbox.enqueue(args.scope, event, reviewed=args.capture_reviewed)
        elif args.action == "flush": outbox.flush(args.scope)
        elif args.action == "sync": result = outbox.sync_once(args.scope)
        elif args.action == "pull": result = outbox.pull_changes(args.scope)
        elif args.action == "delete-conversation":
            result = outbox.delete_conversation(args.scope, args.source, args.session_id, confirm_session_id=args.confirm_session_id)
        elif args.action == "retire-local": result = outbox.purge_local_scope(args.scope)
        print(json.dumps(result if result is not None else outbox.status(args.scope)))
    finally:
        outbox.db.close()


if __name__ == "__main__":
    main()
