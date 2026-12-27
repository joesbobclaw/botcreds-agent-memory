"""Reference incremental adapter for an explicitly supplied, reviewed append-only JSONL feed.

Not a native transcript watcher. No tool outputs, imported records, or hidden reasoning.
Each packet is {"origin":"local", "capture_reviewed":true, "event":<protocol event>}.
Run only with explicit scope enrollment and --capture-reviewed. No startup service is installed.
"""
import argparse
import hashlib
import json
from pathlib import Path
import re
import time
from outbox import Outbox, canonical


class ReviewedStream:
    def __init__(self, outbox, scope, filename, feed_id, *, reviewed=False):
        if not reviewed:
            raise ValueError("Explicit review/redaction of the selected feed is required")
        if not isinstance(feed_id, str) or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}", feed_id):
            raise ValueError("Invalid feed identity")
        if not outbox.status(scope)["enrolled"] or outbox.status(scope)["retired"]:
            raise ValueError("Scope must be explicitly enrolled")
        self.outbox, self.scope, self.path, self.feed_id = outbox, scope, Path(filename), feed_id
        self.next_sync = 0
        self.outbox.db.execute("""CREATE TABLE IF NOT EXISTS reviewed_feed_cursors (
            scope TEXT NOT NULL, feed_id TEXT NOT NULL, file_identity TEXT NOT NULL,
            offset INTEGER NOT NULL, anchor TEXT NOT NULL, PRIMARY KEY(scope, feed_id))""")
        self.outbox.db.commit()

    @staticmethod
    def _anchor(handle, offset):
        handle.seek(max(0, offset - 256))
        return hashlib.sha256(handle.read(min(offset, 256))).hexdigest()

    def step(self, *, get=None, send=None, now=None, force_sync=False):
        now = time.monotonic() if now is None else now
        state = self.outbox.status(self.scope)
        if state["retired"] or state["paused"]:
            return dict(state, capture_status="paused", records_consumed=0)
        # Pull invalidations first. Offline capture still enters the durable local queue, never a false cloud acknowledgment.
        feed = self.outbox.pull_changes(self.scope, get=get)
        if feed["retired"] or feed["paused"] or (feed["feed_verified"] and not feed["feed_caught_up"]):
            return dict(feed, capture_status="waiting_for_verified_changes", records_consumed=0)
        row = self.outbox.db.execute("SELECT * FROM reviewed_feed_cursors WHERE scope=? AND feed_id=?",
                                     (self.scope, self.feed_id)).fetchone()
        if self.path.is_symlink():
            raise ValueError("Select a regular reviewed feed, not a symbolic link")
        captured = 0
        import os
        import stat
        with os.fdopen(os.open(self.path, os.O_RDONLY | os.O_NOFOLLOW), "rb") as handle:
            info = os.fstat(handle.fileno())
            if not stat.S_ISREG(info.st_mode):
                raise ValueError("Reviewed source must be a regular append-only file")
            identity = hashlib.sha256(f"{info.st_dev}:{info.st_ino}".encode()).hexdigest()
            offset = row["offset"] if row else 0
            if row and (row["file_identity"] != identity or info.st_size < offset or self._anchor(handle, offset) != row["anchor"]):
                raise ValueError("Reviewed feed rotated or changed; select a new explicit feed identity")
            handle.seek(offset)
            while captured < 20:
                start = handle.tell()
                line = handle.readline(262145)
                if len(line) > 262144:
                    raise ValueError("Reviewed record exceeds byte limit")
                if not line or not line.endswith(b"\n"):
                    break  # Incomplete final packet is retried; never advance past it.
                packet = json.loads(line)
                if (not isinstance(packet, dict) or set(packet) != {"origin", "capture_reviewed", "event"}
                        or packet["origin"] != "local" or packet["capture_reviewed"] is not True):
                    raise ValueError("Only explicitly reviewed local originals are eligible")
                event = packet["event"]
                canonical(event)  # Validate even an event belonging to a deleted conversation.
                session_hash = self.outbox.session_identity(self.scope, event.get("source", ""), event.get("session_id", "")) if isinstance(event, dict) else None
                # A permanent deletion consumes the old feed packet without re-enqueueing it.
                if session_hash is None or not self.outbox._deleted(self.scope, "session", session_hash):
                    self.outbox.enqueue(self.scope, event, reviewed=True)
                offset = handle.tell()
                anchor = self._anchor(handle, offset)
                handle.seek(offset)
                with self.outbox.db:
                    self.outbox.db.execute("INSERT OR REPLACE INTO reviewed_feed_cursors VALUES (?,?,?,?,?)",
                                           (self.scope, self.feed_id, identity, offset, anchor))
                captured += 1
                assert offset > start
        if feed["feed_verified"] and (captured == 20 or now >= self.next_sync or force_sync):
            self.outbox.sync_once(self.scope, get=get, send=send)
            self.next_sync = now + 30
        return dict(self.outbox.status(self.scope), records_consumed=captured, feed_verified=feed["feed_verified"],
                    capture_status="reviewed_feed_only_partial_coverage")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("db", "site", "scope", "feed", "feed-id"):
        parser.add_argument("--" + name, required=True)
    parser.add_argument("--capture-reviewed", action="store_true")
    parser.add_argument("--once", action="store_true")
    args = parser.parse_args()
    box = Outbox(args.db, args.site)
    try:
        adapter = ReviewedStream(box, args.scope, args.feed, args.feed_id, reviewed=args.capture_reviewed)
        while True:
            result = adapter.step(force_sync=args.once)
            print(json.dumps(result), flush=True)
            if args.once or box.status(args.scope)["retired"] or box.status(args.scope)["paused"]:
                break
            if result.get("records_consumed", 0) < 20:
                time.sleep(30)
    finally:
        box.db.close()


if __name__ == "__main__":
    main()
