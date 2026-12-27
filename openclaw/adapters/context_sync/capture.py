"""Native text capture into the released deletion-aware outbox; no network in hooks."""
import argparse
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import sys
import time

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'reference'))
from outbox import Outbox, canonical, valid_scope


def digest(*parts):
    return hashlib.sha256(json.dumps(parts, ensure_ascii=False, separators=(',', ':')).encode()).hexdigest()


def utc_now():
    return datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')


class CaptureBox(Outbox):
    def __init__(self, filename, site):
        super().__init__(filename, site)
        self.db.executescript('''
            CREATE TABLE IF NOT EXISTS native_events (
                scope TEXT NOT NULL, session_hash TEXT NOT NULL, native_id TEXT NOT NULL,
                sequence INTEGER NOT NULL, occurred_at TEXT NOT NULL, payload_hash TEXT NOT NULL,
                PRIMARY KEY(scope, session_hash, native_id));
            CREATE TABLE IF NOT EXISTS native_sessions (
                scope TEXT NOT NULL, binding TEXT PRIMARY KEY, source TEXT NOT NULL,
                session_id TEXT NOT NULL, session_hash TEXT NOT NULL, path TEXT,
                file_identity TEXT, offset INTEGER NOT NULL DEFAULT 0, anchor TEXT,
                health TEXT NOT NULL DEFAULT 'registered');
            CREATE TABLE IF NOT EXISTS native_sync_status (
                scope TEXT PRIMARY KEY, checked_at TEXT NOT NULL, feed_verified INTEGER NOT NULL,
                paused INTEGER NOT NULL, counts_json TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS native_projects (
                binding TEXT PRIMARY KEY, scope TEXT NOT NULL, session_hash TEXT NOT NULL, project_json TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS openclaw_lifecycle (
                scope TEXT NOT NULL, session_hash TEXT NOT NULL, generation_hash TEXT NOT NULL,
                hook TEXT NOT NULL, through_sequence INTEGER NOT NULL, observed_at TEXT NOT NULL,
                PRIMARY KEY(scope, session_hash, generation_hash, hook, through_sequence));
            CREATE TABLE IF NOT EXISTS openclaw_checkpoint_retry (
                identity TEXT PRIMARY KEY, scope TEXT NOT NULL, session_hash TEXT NOT NULL,
                attempts INTEGER NOT NULL, next_attempt REAL NOT NULL);
            CREATE TABLE IF NOT EXISTS native_counters (
                name TEXT PRIMARY KEY, count INTEGER NOT NULL DEFAULT 0);
        ''')

        # Reconcile content-free derivative state even if a legacy Outbox CLI consumed invalidations.
        with self.db:
            for row in self.db.execute("SELECT scope,identity FROM deleted_resources WHERE resource='session'").fetchall():
                self._purge_session_derivatives(row['scope'], row['identity'])
            for row in self.db.execute('SELECT scope FROM retired_scopes').fetchall():
                self._purge_scope_derivatives(row['scope'])

    def count(self, name):
        with self.db:
            self.db.execute('INSERT INTO native_counters VALUES (?,1) ON CONFLICT(name) DO UPDATE SET count=count+1', (name,))

    def _purge_session_derivatives(self, scope, identity):
        self.db.execute('DELETE FROM openclaw_checkpoint_retry WHERE scope=? AND session_hash=?', (scope, identity))
        self.db.execute('DELETE FROM openclaw_lifecycle WHERE scope=? AND session_hash=?', (scope, identity))
        self.db.execute('DELETE FROM native_projects WHERE scope=? AND session_hash=?', (scope, identity))
        self.db.execute('DELETE FROM native_events WHERE scope=? AND session_hash=?', (scope, identity))
        # Keep content-free blocked bindings; do not retain transcript paths after remote deletion.
        self.db.execute("UPDATE native_sessions SET path=NULL,health='deleted',file_identity=NULL,anchor=NULL WHERE scope=? AND session_hash=?", (scope, identity))

    def _purge_resource_derivatives(self, scope, resource, identity):
        if resource == 'checkpoint':
            self.db.execute('DELETE FROM openclaw_checkpoint_retry WHERE scope=? AND identity=?', (scope, identity))

    def _purge_scope_derivatives(self, scope):
        self.db.execute('DELETE FROM openclaw_checkpoint_retry WHERE scope=?', (scope,))
        self.db.execute('DELETE FROM openclaw_lifecycle WHERE scope=?', (scope,))
        self.db.execute('DELETE FROM native_projects WHERE scope=?', (scope,))
        self.db.execute('DELETE FROM native_events WHERE scope=?', (scope,))
        self.db.execute("UPDATE native_sessions SET path=NULL,health='retired',file_identity=NULL,anchor=NULL WHERE scope=?", (scope,))


class Capture:
    """Exact operator-approved source→scope bindings. Configuration is trusted local input."""
    def __init__(self, config):
        self.validate_config(config)
        self.config = config
        self.box = CaptureBox(config['db'], config['site'])
        # Pin routing semantics, not merely the destination origin, across restarts.
        fingerprint = digest(config['site'], config['claude_root'], config['routes'])
        with self.box.db:
            self.box.db.execute("INSERT OR IGNORE INTO config VALUES ('native_policy',?)", (fingerprint,))
        if self.box.db.execute("SELECT value FROM config WHERE name='native_policy'").fetchone()[0] != fingerprint:
            self.box.db.close()
            raise ValueError('Policy changed; use an explicit migration/new outbox, never reinterpret queued audiences')

    @staticmethod
    def validate_config(config):
        if not isinstance(config, dict) or set(config) != {'version', 'site', 'db', 'claude_root', 'routes'} or type(config['version']) is not int or config['version'] != 1:
            raise ValueError('Invalid capture configuration')
        if not isinstance(config['routes'], list) or not config['routes']:
            raise ValueError('Explicit route list required')
        audiences, matches = {}, set()
        for r in config['routes']:
            required = {'adapter', 'match', 'scope', 'audience', 'approved'}
            if not isinstance(r, dict) or set(r) not in (required, required | {'include_subfolders'}):
                raise ValueError('Invalid route')
            if 'include_subfolders' in r and (r['adapter'] not in ('claude-code', 'codex') or type(r['include_subfolders']) is not bool):
                raise ValueError('Subfolder flag is local-client-only and boolean')
            if (r['approved'] is not True or not valid_scope(r['scope']) or not isinstance(r['audience'], str)
                    or not r['audience'].strip() or len(r['audience']) > 256):
                raise ValueError('Route approval and audience are required')
            fields = {'channel', 'account', 'conversation', 'session'} if r['adapter'] == 'openclaw' else {'cwd'} if r['adapter'] in ('claude-code', 'codex') else None
            if fields is None or not isinstance(r['match'], dict) or set(r['match']) != fields:
                raise ValueError('Exact native source identity required')
            if any(not isinstance(v, str) or not v or '*' in v for v in r['match'].values()):
                raise ValueError('Wildcards and missing routing facts are forbidden')
            if r['adapter'] in ('claude-code', 'codex') and str(Path(r['match']['cwd']).resolve()) != r['match']['cwd']:
                raise ValueError('Local client cwd must be a canonical absolute path')
            signature = digest(r['adapter'], r['match'])
            if signature in matches:
                raise ValueError('Duplicate native routing identity')
            matches.add(signature)
            if r['scope'] in audiences and audiences[r['scope']] != r['audience']:
                raise ValueError('Different audiences cannot share a scope')
            audiences[r['scope']] = r['audience']
        claude = [r for r in config['routes'] if r['adapter'] in ('claude-code', 'codex')]
        for i, a in enumerate(claude):
            for b in claude[i + 1:]:
                left, right = Path(a['match']['cwd']), Path(b['match']['cwd'])
                if a['adapter'] == b['adapter'] and ((a.get('include_subfolders', False) and right.is_relative_to(left))
                        or (b.get('include_subfolders', False) and left.is_relative_to(right))):
                    raise ValueError('Overlapping Claude roots are not allowed')

    def route(self, adapter, facts):
        matches = []
        for r in self.config['routes']:
            if r['adapter'] != adapter:
                continue
            if adapter not in ('claude-code', 'codex'):
                if r['match'] == facts: matches.append(r)
                continue
            cwd = facts.get('cwd')
            if (not isinstance(cwd, str) or not Path(cwd).is_absolute()
                    or str(Path(cwd).resolve()) != cwd):
                continue  # Reject symlink aliases/traversal rather than widening coverage.
            root = Path(r['match']['cwd'])
            if cwd == str(root) or (r.get('include_subfolders', False) and Path(cwd).is_relative_to(root)):
                matches.append(r)
        if len(matches) != 1:
            self.box.count('unmapped_source')
            return None
        route = matches[0]
        state = self.box.status(route['scope'])
        if not state['enrolled'] or state['paused'] or state['retired']:
            self.box.count('scope_unavailable')
            return None
        return route

    @staticmethod
    def text_policy(text):
        if not isinstance(text, str) or not text.strip():
            return 'empty'
        if len(text.encode('utf-8')) > 32768:
            return 'oversized'
        # Deliberately narrow and fail-closed. This is not a general secret/PII detector.
        patterns = (r'-----BEGIN [A-Z ]*PRIVATE KEY-----', r'\bsk-[A-Za-z0-9_-]{16,}',
                    r'\b(?:ghp|github_pat)_[A-Za-z0-9_]{16,}', r'(?i)\b(?:password|api[_ -]?key|access[_ -]?token)\s*[:=]\s*\S+')
        return 'credential_pattern' if any(re.search(p, text) for p in patterns) else None

    @staticmethod
    def project(route, cwd):
        root = Path(route['match']['cwd'])
        path = str(Path(cwd).relative_to(root))
        home = Path.home()
        display = '~/' + str(root.relative_to(home)) if root.is_relative_to(home) and root != home else str(root)
        return {'root': display, 'path': path}

    def record(self, route, source, session, native_id, kind, text, timestamp=None, truncated=False, project=None):
        if not isinstance(native_id, str) or not native_id or len(native_id) > 512:
            self.box.count('missing_native_id')
            return {'capture': 'gap_missing_native_id'}
        rejection = self.text_policy(text)
        if rejection:
            self.box.count('excluded_' + rejection)
            return {'capture': 'excluded_' + rejection}
        scope = route['scope']
        session_id = 'session-' + digest(source, session)
        sid = self.box.session_identity(scope, source, session_id)
        event_id = 'message-' + digest(kind, native_id)
        # The native identity includes role; identical input replay keeps first-observed time and sequence.
        key = digest(kind, native_id)
        payload_hash = digest(text, kind, timestamp, truncated)
        if self.box._deleted(scope, 'session', sid):
            self.box.count('deleted_source_ignored')
            return {'capture': 'deleted'}
        try:
            self.box.db.execute('BEGIN IMMEDIATE')
            if self.box.status(scope)['paused'] or self.box.status(scope)['retired']:
                raise ValueError('Capture scope was paused or retired')
            row = self.box.db.execute('SELECT * FROM native_events WHERE scope=? AND session_hash=? AND native_id=?', (scope, sid, key)).fetchone()
            if row and row['payload_hash'] != payload_hash:
                raise ValueError('Native message changed under immutable identity')
            if row:
                # Preserve original metadata/hash across reader upgrades and replay, including
                # acknowledged rows whose plaintext has been cleared after receipt.
                identity = hashlib.sha256("\0".join((scope, source, session_id, event_id)).encode()).hexdigest()
                if not self.box.db.execute('SELECT 1 FROM queue WHERE identity=?', (identity,)).fetchone():
                    raise ValueError('Native event receipt missing')
                self.box.db.commit()
                return {'capture': 'queued_or_replayed', 'identity': identity}
            sequence = row['sequence'] if row else self.box.db.execute('SELECT COALESCE(MAX(sequence),-1)+1 FROM native_events WHERE scope=? AND session_hash=?', (scope, sid)).fetchone()[0]
            occurred = row['occurred_at'] if row else timestamp or utc_now()
            event = dict(event_id=event_id, session_id=session_id, source=source, sequence=sequence,
                         type=kind, occurred_at=occurred, content=text, redacted=False, truncated=truncated)
            if project is not None: event['project'] = project
            canonical(event)
            if not row:
                self.box.db.execute('INSERT INTO native_events VALUES (?,?,?,?,?,?)', (scope, sid, key, sequence, occurred, payload_hash))
            # enqueue commits event+native identity in this same SQLite transaction. No network.
            identity = self.box.enqueue(scope, event, reviewed=True)
            return {'capture': 'queued_or_replayed', 'identity': identity}
        except BaseException:
            self.box.db.rollback()
            raise

    def codex(self, packet):
        """Supported hook fields only; never open Codex history/transcript files."""
        if not isinstance(packet, dict):raise ValueError('Invalid Codex event')
        route = self.route('codex', {'cwd': packet.get('cwd')})
        if route is None:return {'capture': 'not_enrolled'}
        name = packet.get('hook_event_name')
        if name not in ('SessionStart', 'UserPromptSubmit', 'Stop', 'SessionEnd'):
            self.box.count('excluded_codex_event');return {'capture': 'excluded_event'}
        if packet.get('agent_id') or packet.get('parent_session_id'):
            self.box.count('excluded_codex_subagent');return {'capture': 'excluded_subagent'}
        session = packet.get('session_id')
        if not isinstance(session,str) or not session or len(session)>512:
            self.box.count('missing_native_id');return {'capture': 'gap_missing_native_id'}
        if name == 'Stop' and packet.get('stop_hook_active') is True:
            return {'capture': 'stop_reentry_ignored'}
        binding = 'codex-' + digest(session)
        sid = self.box.session_identity(route['scope'], 'codex', 'session-' + digest('codex', session))
        if self.box._deleted(route['scope'], 'session', sid):return {'capture':'deleted'}
        with self.box.db:
            self.box.db.execute("INSERT OR IGNORE INTO native_sessions(scope,binding,source,session_id,session_hash,path,file_identity,offset,anchor,health) VALUES(?,?,?,?,?,NULL,NULL,0,NULL,?)",
                (route['scope'],binding,'codex',session,sid,'registered_future_only'))
        if name in ('SessionStart','SessionEnd'):
            return {'capture':'registered_future_only'}
        turn = packet.get('turn_id')
        if not isinstance(turn,str) or not turn or len(turn)>512:
            self.box.count('missing_native_id');return {'capture': 'gap_missing_native_id'}
        kind = 'user_message' if name=='UserPromptSubmit' else 'assistant_message'
        text = packet.get('prompt') if name=='UserPromptSubmit' else packet.get('last_assistant_message')
        result = self.record(route,'codex',session,digest(session,turn,kind),kind,text,project=self.project(route, packet['cwd']))
        if result.get('capture')=='queued_or_replayed':
            with self.box.db:self.box.db.execute("UPDATE native_sessions SET health='hook_text_only_partial' WHERE binding=?",(binding,))
        return result

    def openclaw(self, packet):
        if not isinstance(packet, dict) or set(packet) != {'hook', 'context', 'event'}:
            raise ValueError('Invalid OpenClaw packet')
        ctx, event = packet['context'], packet['event']
        if not isinstance(ctx, dict) or not isinstance(event, dict):
            raise ValueError('Invalid native facts')
        if packet['hook'] in ('session_start', 'session_end', 'before_compaction', 'after_compaction'):
            return self.openclaw_lifecycle(packet['hook'], ctx, event)
        if packet['hook'] not in ('message_received', 'message_sent'):
            raise ValueError('Unsupported message hook')
        if packet['hook'] == 'message_sent' and event.get('success') is not True:
            self.box.count('unsuccessful_delivery_ignored')
            return {'capture': 'not_delivered'}
        facts = dict(channel=ctx.get('channelId'), account=ctx.get('accountId'),
                     conversation=ctx.get('conversationId'), session=ctx.get('sessionKey'))
        route = self.route('openclaw', facts)
        if not route:
            return {'capture': 'not_enrolled'}
        kind = 'user_message' if packet['hook'] == 'message_received' else 'assistant_message'
        return self.record(route, 'openclaw', facts['session'], event.get('messageId'), kind, event.get('content'))

    def openclaw_lifecycle(self, hook, context, payload):
        # Session hooks lack channel/account/conversation facts. Bind only an unambiguous
        # explicitly enrolled session key, and never infer a route from a prefix.
        if set(context) != {'sessionKey', 'sessionId'} or payload or any(
                not isinstance(v, str) or not 0 < len(v) <= 512 for v in context.values()):
            raise ValueError('Invalid lifecycle facts')
        session = context['sessionKey']
        matches = [r for r in self.config['routes'] if r['adapter'] == 'openclaw'
                   and r['match']['session'] == session]
        if len(matches) != 1:
            return {'capture': 'not_enrolled'}
        scope = matches[0]['scope']
        sid = self.box.session_identity(scope, 'openclaw', 'session-' + digest('openclaw', session))
        with self.box.db:
            self.box.db.execute('BEGIN IMMEDIATE')
            status = self.box.status(scope)
            if not status['enrolled'] or status['paused'] or status['retired'] or self.box._deleted(scope, 'session', sid):
                return {'capture': 'scope_or_session_unavailable'}
            through = self.box.db.execute(
                'SELECT COALESCE(MAX(sequence),-1) FROM native_events WHERE scope=? AND session_hash=?',
                (scope, sid)).fetchone()[0]
            self.box.db.execute('INSERT OR IGNORE INTO openclaw_lifecycle VALUES (?,?,?,?,?,?)',
                (scope, sid, digest(context['sessionId']), hook, through, utc_now()))
        return {'capture': 'lifecycle_watermark_local', 'through_sequence': through}

    @staticmethod
    def open_regular(path):
        handle = os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb')
        info = os.fstat(handle.fileno())
        if not stat.S_ISREG(info.st_mode):
            handle.close()
            raise ValueError('Native transcript must be a regular file')
        return handle, info

    def open_transcript(self, path):
        # Walk every descendant with directory-relative O_NOFOLLOW, not a racy resolve-then-open.
        root = Path(self.config['claude_root'])
        if not root.is_absolute() or root.resolve() != root:
            raise ValueError('Native root must be canonical')
        relative = path.relative_to(root)
        if not relative.parts or any(p in ('.', '..') for p in relative.parts):
            raise ValueError('Invalid native descendant')
        directory = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            for part in relative.parts[:-1]:
                next_dir = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=directory)
                os.close(directory);directory = next_dir
            fd = os.open(relative.parts[-1], os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=directory)
        finally:
            os.close(directory)
        handle = os.fdopen(fd, 'rb');info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode):
            handle.close();raise ValueError('Native source must be a regular file')
        return handle, info

    @staticmethod
    def anchor(handle, offset):
        handle.seek(max(0, offset - 256))
        return hashlib.sha256(handle.read(min(offset, 256))).hexdigest()

    def claude(self, packet):
        if isinstance(packet, dict) and packet.get('hook_event_name') == 'Stop' and packet.get('stop_hook_active') is True:
            self.box.count('stop_reentry_ignored')
            return {'capture': 'stop_reentry_ignored'}
        if not isinstance(packet, dict) or packet.get('hook_event_name') not in ('SessionStart', 'UserPromptSubmit', 'Stop', 'PreCompact', 'SessionEnd'):
            raise ValueError('Unsupported Claude lifecycle hook')
        session, cwd, filename = packet.get('session_id'), packet.get('cwd'), packet.get('transcript_path')
        if not isinstance(session, str) or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9-]{0,127}', session):
            raise ValueError('Invalid Claude session ID')
        route = self.route('claude-code', {'cwd': cwd})
        if not route:
            return {'capture': 'not_enrolled'}
        if not isinstance(filename, str):
            raise ValueError('Exact transcript path required')
        path = Path(filename)
        root = Path(self.config['claude_root']).resolve(strict=True)
        # A selected native session may not redirect capture outside its configured root or through symlinks.
        if not path.is_absolute() or path.name != session + '.jsonl' or path.is_symlink() or path.resolve().is_relative_to(root) is False or str(path.resolve()) != filename:
            raise ValueError('Transcript path is outside the exact native boundary')
        binding = digest('claude-code', cwd, session)
        row = self.box.db.execute('SELECT * FROM native_sessions WHERE binding=?', (binding,)).fetchone()
        sid = 'session-' + digest('claude-code', session)
        session_hash = self.box.session_identity(route['scope'], 'claude-code', sid)
        if self.box._deleted(route['scope'], 'session', session_hash): return {'capture': 'deleted'}
        with self.box.db:
            self.box.db.execute('INSERT OR IGNORE INTO native_projects VALUES (?,?,?,?)',
                (binding, route['scope'], session_hash, json.dumps(self.project(route, cwd))))
        if not row:
            offset, inode, anchor = 0, None, None
            if path.exists():
                with self.open_transcript(path)[0] as h:
                    info = os.fstat(h.fileno());offset = info.st_size
                    inode = digest(info.st_dev, info.st_ino);anchor = self.anchor(h, offset)
                    if offset:
                        h.seek(offset - 1)
                        if h.read(1) != b'\n':
                            raise ValueError('Enrollment waits for a complete native line')
            sid = 'session-' + digest('claude-code', session)
            with self.box.db:
                self.box.db.execute('INSERT INTO native_sessions VALUES (?,?,?,?,?,?,?,?,?,?)',
                    (route['scope'], binding, 'claude-code', sid, self.box.session_identity(route['scope'], 'claude-code', sid), filename, inode, offset, anchor, 'registered_future_only'))
            return {'capture': 'registered_future_only'}
        return self.scan(binding)

    def scan(self, binding, limit=100):
        row = self.box.db.execute('SELECT * FROM native_sessions WHERE binding=?', (binding,)).fetchone()
        if not row or not row['path'] or row['health'] in ('deleted', 'retired'):
            return {'capture': 'deleted_or_unknown'}
        if row['health'] == 'source_changed':
            return {'capture': 'blocked_source_changed'}
        state = self.box.status(row['scope'])
        if state['paused'] or state['retired'] or not state['enrolled']:
            return {'capture': 'paused'}
        path = Path(row['path'])
        if not path.exists():
            return {'capture': 'awaiting_native_file'}
        captured = 0
        consumed_bytes = 0
        skipping = row['health'] == 'skipping_oversized_record'
        with self.open_transcript(path)[0] as h:
            info = os.fstat(h.fileno());inode = digest(info.st_dev, info.st_ino);offset = row['offset']
            if row['file_identity'] and (row['file_identity'] != inode or info.st_size < offset or self.anchor(h, offset) != row['anchor']):
                self.box.db.execute("UPDATE native_sessions SET health='source_changed' WHERE binding=?", (binding,));self.box.db.commit()
                raise ValueError('Native transcript changed; no cursor reset/backfill')
            h.seek(offset)
            for _ in range(limit):
                if consumed_bytes >= 1048576:
                    break  # Bounded hook work; the worker resumes from the committed cursor.
                line = h.readline(262145)
                if not line:
                    break
                consumed_bytes += len(line)
                if skipping or len(line) > 262144:
                    # Oversize is a visible exclusion, not an endless retry or a JSON suffix.
                    complete = line.endswith(b'\n')
                    next_offset = h.tell();anchor = self.anchor(h, next_offset);h.seek(next_offset)
                    health = 'text_only_partial' if complete else 'skipping_oversized_record'
                    if not self.advance_cursor(binding, offset, next_offset, inode, anchor, health,
                                               oversized_bytes=len(line), excluded=complete):
                        return {'capture': 'concurrent_progress'}
                    offset = next_offset;skipping = not complete
                    if complete: captured += 1
                    continue
                if not line.endswith(b'\n'):
                    break
                item = json.loads(line)
                self.claude_record(row, item)
                next_offset = h.tell();anchor = self.anchor(h, next_offset);h.seek(next_offset)
                # Native events deduplicate if another scan won this cursor commit.
                if not self.advance_cursor(binding, offset, next_offset, inode, anchor, 'text_only_partial'):
                    return {'capture': 'concurrent_progress'}
                offset = next_offset;captured += 1
        return {'capture': 'skipping_oversized_record' if skipping else 'text_only_partial', 'records_consumed': captured}

    def advance_cursor(self, binding, before, after, inode, anchor, health, oversized_bytes=0, excluded=False):
        with self.box.db:
            result = self.box.db.execute("UPDATE native_sessions SET offset=?,file_identity=?,anchor=?,health=? WHERE binding=? AND offset=? AND path IS NOT NULL",
                (after, inode, anchor, health, binding, before))
            if result.rowcount != 1: return False
            if oversized_bytes:
                self.box.db.execute("INSERT INTO native_counters VALUES ('excluded_native_bytes',?) ON CONFLICT(name) DO UPDATE SET count=count+excluded.count", (oversized_bytes,))
            if excluded:
                self.box.db.execute("INSERT INTO native_counters VALUES ('excluded_oversized_native_record',1) ON CONFLICT(name) DO UPDATE SET count=count+1")
        return True

    def claude_record(self, row, item):
        if not isinstance(item, dict):
            raise ValueError('Malformed Claude record')
        role = item.get('type')
        if role not in ('user', 'assistant') or item.get('isSidechain') is True or item.get('isMeta') is True:
            self.box.count('excluded_nonconversation')
            return
        # Native compaction summaries use the user role but are not human prompts.
        # Match the explicit metadata flag, never prose that a person might quote.
        if item.get('isCompactSummary') is True:
            self.box.count('excluded_generated_summary')
            return
        if item.get('sessionId') != row['path'].split('/')[-1][:-6]:
            raise ValueError('Transcript session mismatch')
        message = item.get('message')
        if not isinstance(message, dict) or message.get('role') != role:
            raise ValueError('Native role mismatch')
        blocks = message.get('content');partial = False
        if isinstance(blocks, str):
            text = blocks
        elif isinstance(blocks, list):
            if role == 'user' and any(isinstance(b, dict) and b.get('type') == 'tool_result' for b in blocks):
                self.box.count('excluded_tool_result');return
            partial = any(not isinstance(b, dict) or b.get('type') != 'text' for b in blocks)
            text = '\n'.join(b['text'] for b in blocks if isinstance(b, dict) and b.get('type') == 'text' and isinstance(b.get('text'), str))
        else:
            raise ValueError('Unsupported native content')
        timestamp = item.get('timestamp')
        if not isinstance(timestamp, str):
            raise ValueError('Native timestamp required')
        parsed = datetime.fromisoformat(timestamp.replace('Z', '+00:00'))
        if parsed.tzinfo is None:
            raise ValueError('Native timestamp must have timezone')
        timestamp = parsed.astimezone(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
        route = {'scope': row['scope']}
        provenance = self.box.db.execute('SELECT project_json FROM native_projects WHERE binding=?', (row['binding'],)).fetchone()
        self.record(route, 'claude-code', item['sessionId'], item.get('uuid'), role + '_message', text, timestamp, partial,
                    project=json.loads(provenance[0]) if provenance else None)

    def sync_openclaw_checkpoint(self, scope, *, get=None, send=None, now=None, include_session_end=False):
        """At most one bounded upload per scope per poll. No network in the hook."""
        now = time.time() if now is None else now
        routes = {}
        for route in self.config['routes']:
            if route['adapter'] != 'openclaw' or route['scope'] != scope:
                continue
            session_id = 'session-' + digest('openclaw', route['match']['session'])
            routes[self.box.session_identity(scope, 'openclaw', session_id)] = session_id
        if not routes:
            return
        for row in self.box.db.execute(
                """SELECT * FROM openclaw_lifecycle WHERE scope=? AND through_sequence>=0
                AND (hook='before_compaction' OR (? AND hook='session_end')) ORDER BY rowid""",
                (scope, int(include_session_end))):
            sid, end = routes.get(row['session_hash']), row['through_sequence']
            if sid is None or self.box._deleted(scope, 'session', row['session_hash']):
                continue
            prefix = 'session-end-' if row['hook'] == 'session_end' else 'compaction-'
            checkpoint_id = prefix + digest(sid, row['generation_hash'], end)
            identity = hashlib.sha256((scope + chr(0) + checkpoint_id).encode()).hexdigest()
            if self.box._deleted(scope, 'checkpoint', identity):
                continue
            saved = self.box.db.execute('SELECT receipt FROM checkpoints WHERE identity=?', (identity,)).fetchone()
            retry = self.box.db.execute('SELECT attempts,next_attempt FROM openclaw_checkpoint_retry WHERE identity=?',
                                        (identity,)).fetchone()
            if (saved and saved['receipt']) or (retry and retry['next_attempt'] > now):
                continue
            start = max(0, end - 99)
            if not saved:
                # Wait for original uploads before freezing the immutable manifest.
                if self.box.db.execute("""SELECT 1 FROM queue q JOIN event_refs r USING(identity)
                        WHERE q.scope=? AND r.source='openclaw' AND r.session_id=?
                        AND r.sequence BETWEEN ? AND ? AND q.state='pending' LIMIT 1""",
                        (scope, sid, start, end)).fetchone():
                    continue
            feed = self.box.pull_changes(scope, get=get)
            if (not feed.get('feed_verified') or not feed.get('feed_caught_up') or feed['paused'] or feed['retired']
                    or self.box._deleted(scope, 'session', row['session_hash'])
                    or self.box._deleted(scope, 'checkpoint', identity)):
                return
            if not saved:
                self.box.prepare_checkpoint(scope, 'openclaw', sid, checkpoint_id, start, end,
                    capture_gaps=['native_hook_observations_only'])
            attempts = (retry['attempts'] if retry else 0) + 1
            with self.box.db:
                self.box.db.execute('INSERT OR REPLACE INTO openclaw_checkpoint_retry VALUES (?,?,?,?,?)',
                    (identity, scope, row['session_hash'], attempts, now + min(3600, 30 * 2 ** min(attempts - 1, 7))))
            return self.box.submit_checkpoint(identity, send=send)

    def sync_session_end_summary(self, scope, *, get=None, send=None, now=None):
        """Publish at most one opt-in, create-only coverage report per poll."""
        from urllib.error import HTTPError
        sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'openclaw'))
        from session_end_summary import plan

        now = time.time() if now is None else now
        for row in self.box.db.execute(
                'SELECT identity,manifest,receipt FROM checkpoints WHERE scope=? AND receipt IS NOT NULL ORDER BY rowid',
                (scope,)).fetchall():
            manifest, receipt = json.loads(row['manifest']), json.loads(row['receipt'])
            body = plan(scope, manifest, receipt, approved=True)
            if not body:
                continue
            record = body['record']
            sid = self.box.session_identity(scope, 'openclaw', record['session_id'])
            identity = digest('session-end-summary', row['identity'])
            retry = self.box.db.execute('SELECT attempts,next_attempt FROM openclaw_checkpoint_retry WHERE identity=?',
                                        (identity,)).fetchone()
            if retry and (retry['next_attempt'] < 0 or retry['next_attempt'] > now):
                continue
            feed = self.box.pull_changes(scope, get=get)
            if (not feed.get('feed_verified') or not feed.get('feed_caught_up') or feed['paused'] or feed['retired']
                    or self.box._deleted(scope, 'session', sid) or self.box._deleted(scope, 'checkpoint', row['identity'])):
                return
            attempts = (retry['attempts'] if retry else 0) + 1
            with self.box.db:
                self.box.db.execute('INSERT OR REPLACE INTO openclaw_checkpoint_retry VALUES (?,?,?,?,?)',
                    (identity, scope, sid, attempts, now + min(3600, 30 * 2 ** min(attempts - 1, 7))))
            terminal = False
            status = 'unconfirmed'
            try:
                data = json.dumps(body, ensure_ascii=False, separators=(',', ':')).encode()
                reply = (send or (lambda raw: self.box._post('sessions', raw)))(data)
                encoded = json.dumps(record, ensure_ascii=False, separators=(',', ':')).encode()
                if (isinstance(reply, dict) and reply.get('scope') == scope and reply.get('record') == record
                        and type(reply.get('revision')) is int and reply['revision'] == 1
                        and reply.get('payload_hash') == hashlib.sha256(encoded).hexdigest()):
                    terminal, status = True, 'stored'
            except HTTPError as error:
                error.close()
                if error.code == 409:
                    # Preserve an existing reviewed summary. Never update it automatically.
                    terminal, status = True, 'conflict'
                elif error.code in (401, 403):
                    with self.box.db:
                        self.box.db.execute('UPDATE scopes SET paused=1 WHERE scope=?', (scope,))
            except (OSError, ValueError):
                pass
            if terminal:
                with self.box.db:
                    self.box.db.execute('UPDATE openclaw_checkpoint_retry SET next_attempt=-1 WHERE identity=?', (identity,))
                self.box.count('session_end_summary_' + status)
            return status

    def poll(self, *, get=None, send=None, send_checkpoint=None, include_session_end=False, include_session_summary=False):
        reports = {}
        for scope in sorted({r['scope'] for r in self.config['routes']}):
            if not self.box.status(scope)['enrolled']:
                continue
            changes = self.box.pull_changes(scope, get=get)
            # Offline capture is allowed; no upload until deletion feed is verified/caught up.
            if changes['paused'] or changes['retired']:
                self.sync_health(scope, changes)
                reports[scope] = changes
                continue
            for row in self.box.db.execute('SELECT binding FROM native_sessions WHERE scope=? AND path IS NOT NULL', (scope,)).fetchall():
                try:
                    self.scan(row['binding'])
                except (ValueError, OSError, json.JSONDecodeError):
                    self.box.count('native_scan_error')
                    with self.box.db:
                        self.box.db.execute("UPDATE native_sessions SET health='scan_error' WHERE binding=? AND health NOT IN ('source_changed','deleted','retired')", (row['binding'],))
            reports[scope] = self.box.sync_once(scope, get=get, send=send)
            if not reports[scope].get('paused') and not reports[scope].get('retired'):
                self.sync_openclaw_checkpoint(scope, get=get, send=send_checkpoint, include_session_end=include_session_end or include_session_summary)
                if include_session_summary:
                    self.sync_session_end_summary(scope, get=get)
                reports[scope].update(self.box.status(scope))
            # Record the explicitly verified pre-upload deletion-feed state; stored receipts remain queue state.
            self.sync_health(scope, dict(reports[scope], feed_verified=reports[scope].get('feed_verified', changes['feed_verified'])))
        return reports

    def sync_health(self, scope, result):
        with self.box.db:
            self.box.db.execute('INSERT OR REPLACE INTO native_sync_status VALUES (?,?,?,?,?)',
                (scope, utc_now(), int(result.get('feed_verified', False)), int(result.get('paused', False)), json.dumps(result['counts'], sort_keys=True)))

    def openclaw_conflicts(self, scope, limit=20):
        """Bounded, content-free operator diagnostics; never retry or overwrite."""
        if (scope not in {r['scope'] for r in self.config['routes'] if r['adapter'] == 'openclaw'}
                or type(limit) is not int or not 1 <= limit <= 100):
            raise ValueError('Expected exact configured OpenClaw scope and limit 1..100')
        state = self.box.status(scope)
        if not state['enrolled'] or state['retired']:
            raise ValueError('Scope unavailable')
        rows = self.box.db.execute("""SELECT r.session_id,r.event_id,r.sequence,q.content_hash,q.attempts
            FROM queue q JOIN event_refs r USING(identity)
            WHERE q.scope=? AND r.source='openclaw' AND q.state='conflict'
            ORDER BY q.rowid LIMIT ?""", (scope, limit + 1)).fetchall()
        return dict(scope=scope, conflicts=[dict(row) for row in rows[:limit]], more=len(rows) > limit)

    def _summary_checkpoint(self, scope, checkpoint):
        """Inspect one exact locally verified checkpoint without generating or uploading."""
        import re
        if (scope not in {r['scope'] for r in self.config['routes'] if r['adapter'] == 'openclaw'}
                or not isinstance(checkpoint, str) or not re.fullmatch(r'session-end-[A-Za-z0-9_.:-]{1,116}', checkpoint)):
            raise ValueError('Exact enrolled scope and end checkpoint required')
        state = self.box.status(scope)
        if not state['enrolled'] or state['retired'] or state['paused']:
            return None
        identity = hashlib.sha256((scope + '\0' + checkpoint).encode()).hexdigest()
        row = self.box.db.execute('SELECT manifest,receipt FROM checkpoints WHERE scope=? AND identity=?',
                                  (scope, identity)).fetchone()
        if not row or not row['receipt'] or self.box._deleted(scope, 'checkpoint', identity):
            return None
        manifest = json.loads(row['manifest'])
        sid = self.box.session_identity(scope, 'openclaw', manifest['session_id'])
        if self.box._deleted(scope, 'session', sid):
            return None
        return manifest, json.loads(row['receipt'])

    def summary_references(self, scope, checkpoint):
        data = self._summary_checkpoint(scope, checkpoint)
        if data is None:
            return None
        sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'openclaw'))
        from session_end_summary import pending_semantic_input
        return pending_semantic_input(scope, *data)

    def pending_summary_reviews(self, scope, limit=20, *, before=None):
        """List recent verified review selections without reading message text."""
        if (scope not in {r['scope'] for r in self.config['routes'] if r['adapter'] == 'openclaw'}
                or type(limit) is not int or not 1 <= limit <= 20
                or (before is not None and (type(before) is not int or not 1 <= before < 2**63))):
            raise ValueError('Explicit scope and bounded review limit required')
        rows = self.box.db.execute(
            'SELECT rowid,manifest FROM checkpoints WHERE scope=? AND receipt IS NOT NULL '
            'AND (? IS NULL OR rowid < ?) ORDER BY rowid DESC LIMIT 101',
            (scope, before, before)).fetchall()
        checkpoints = []
        incomplete = len(rows) > 100
        for row in rows[:100]:
            try:
                manifest = json.loads(row['manifest'])
                checkpoint = manifest['checkpoint_id']
                if not isinstance(checkpoint, str):
                    raise ValueError('Invalid checkpoint identity')
            except (ValueError, TypeError, KeyError):
                incomplete = True
                continue
            if checkpoint.startswith('session-end-'):
                checkpoints.append((row['rowid'], checkpoint))
        attempts = set()
        if checkpoints and self.box.db.execute(
                "SELECT 1 FROM sqlite_master WHERE type='table' AND name='openclaw_semantic_attempts'").fetchone():
            placeholders = ','.join('?' for _ in checkpoints)
            attempts = {row['checkpoint'] for row in self.box.db.execute(
                f'SELECT checkpoint FROM openclaw_semantic_attempts WHERE scope=? AND checkpoint IN ({placeholders})',
                (scope, *(key for _, key in checkpoints)))}
        selections = []
        next_before = rows[99]['rowid'] if len(rows) > 100 else None
        for rowid, checkpoint in checkpoints:
            if checkpoint in attempts:
                continue
            try:
                selection = self.summary_references(scope, checkpoint)
            except (ValueError, TypeError, KeyError):
                incomplete = True
                continue
            if selection:
                if len(selections) == limit:
                    next_before = last_selected
                    break
                selections.append(selection)
                last_selected = rowid
        result = {'selections': selections, 'more_or_scan_limited': incomplete or next_before is not None,
                  'export_authorized': False}
        if next_before is not None:
            result['next_before'] = next_before
        return result

    def draft_reviewed_summary(self, scope, checkpoint, client, approval, *, before_preview=None):
        """One unsaved draft for the exact approved evidence and provider."""
        if client.scope != scope or client.site != self.config['site'].rstrip('/'):
            raise ValueError('Mismatched extraction origin or scope')
        selection = self.summary_references(scope, checkpoint)
        if selection is None or not isinstance(approval, dict) or approval != dict(
                selection=selection, scope=scope, site=client.site, provider=client.provider,
                model=client.model, export_approved=True, generation_approved=True):
            raise ValueError('Exact evidence and provider approval required')
        data = self._summary_checkpoint(scope, checkpoint)
        from session_end_summary import generate_once, pending_semantic_input
        if data is None or pending_semantic_input(scope, *data) != selection:
            raise ValueError('Checkpoint changed after review')
        return generate_once(self.box.db, client, *data, export_approved=approval['export_approved'],
                             generation_approved=approval['generation_approved'], before_preview=before_preview)

    def status(self):
        return {'coverage': 'native_text_only_partial', 'scopes': {s: self.box.status(s) for s in sorted({r['scope'] for r in self.config['routes']})},
                'native_sessions': [dict(r) for r in self.box.db.execute('SELECT scope,source,health,offset FROM native_sessions')],
                'sync_checks': [dict(r) for r in self.box.db.execute('SELECT * FROM native_sync_status')],
                'observations': {r['name']: r['count'] for r in self.box.db.execute('SELECT * FROM native_counters')}}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', required=True)
    parser.add_argument('action', choices=('enroll', 'hook-openclaw', 'hook-claude', 'hook-codex', 'poll', 'watch', 'status', 'conflicts', 'summary-references', 'pending-summary-reviews', 'draft-reviewed-summary'))
    parser.add_argument('--scope')
    parser.add_argument('--checkpoint')
    parser.add_argument('--before', type=int)
    parser.add_argument('--extractor-config')
    parser.add_argument('--approval-file')
    parser.add_argument('--limit', type=int, default=20)
    parser.add_argument('--interval', type=int, default=30)
    args = parser.parse_args()
    if not 1 <= args.interval <= 300:
        raise ValueError('Worker interval must be1..300seconds')
    path = Path(args.config)
    if path.parent.is_symlink() or path.parent.stat().st_mode & 0o077:
        raise ValueError('Capture configuration requires a private parent directory')
    with Capture.open_regular(path)[0] as handle:
        if os.fstat(handle.fileno()).st_mode & 0o077:
            raise ValueError('Capture config must be private')
        config = json.load(handle)
    capture = Capture(config)
    try:
        if args.action == 'enroll':
            for scope in {r['scope'] for r in config['routes']}:
                capture.box.enroll(scope)
        elif args.action.startswith('hook-'):
            raw = sys.stdin.buffer.read(262145)
            if len(raw) > 262144:
                raise ValueError('Hook input too large')
            packet = json.loads(raw)
            if args.action == 'hook-openclaw':
                capture.openclaw(packet)
            elif args.action == 'hook-codex':
                capture.codex(packet)
            else:
                capture.claude(packet)
            return  # No stdout: Claude must not inject hook output into model context.
        elif args.action == 'pending-summary-reviews':
            print(json.dumps(capture.pending_summary_reviews(args.scope, args.limit, before=args.before), separators=(',', ':')))
            return
        elif args.action == 'summary-references':
            result = capture.summary_references(args.scope, args.checkpoint)
            print(json.dumps({'selection': result, 'export_authorized': False}, separators=(',', ':')))
            return
        elif args.action == 'draft-reviewed-summary':
            if not args.extractor_config or not args.approval_file:
                raise ValueError('Private extractor configuration and approval required')
            from worker import private_read
            approval = private_read(args.approval_file)
            sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'openclaw'))
            from extract import Extract
            draft = capture.draft_reviewed_summary(args.scope, args.checkpoint,
                                                   Extract(args.extractor_config), approval)
            print(json.dumps({'draft': draft, 'saved': False}, separators=(',', ':')))
            return
        elif args.action == 'conflicts':
            print(json.dumps(capture.openclaw_conflicts(args.scope, args.limit), separators=(',', ':')))
            return
        elif args.action in ('poll', 'watch'):
            while True:
                capture.poll()
                if args.action == 'poll':
                    break
                print(json.dumps(capture.status(), separators=(',', ':')), flush=True)
                time.sleep(args.interval)
        print(json.dumps(capture.status(), separators=(',', ':')))
    finally:
        capture.box.db.close()


def note_hook_failure(exception_type):
    """Best-effort content-free diagnostic; never turn observability failure into a model gate."""
    try:
        index = sys.argv.index('--config')
        directory = Path(sys.argv[index + 1]).parent
        if directory.is_symlink() or directory.stat().st_mode & 0o077: return
        target = directory / 'hook-failure.json'
        staged = directory / ('hook-failure-' + str(os.getpid()) + '.tmp')
        fd = os.open(staged, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
        with os.fdopen(fd, 'w') as handle:
            json.dump({'schema': 1, 'checked_at': utc_now(), 'action': 'hook-codex' if 'hook-codex' in sys.argv else 'hook-claude',
                       'exception_type': exception_type, 'capture': 'gap_hook_failure'}, handle)
        os.replace(staged, target)
    except Exception:
        pass


if __name__ == '__main__':
    try:
        main()
    except BaseException as error:
        if any(a in sys.argv[1:] for a in ('hook-claude','hook-codex')):
            note_hook_failure(type(error).__name__)
            sys.exit(0)  # Observer only: exit2 blocks Claude Stop and can cause a re-prompt loop.
        if not isinstance(error, Exception): raise
        print('Agent Memory capture failed; inspect content-free status. No automatic upload acknowledgment.', file=sys.stderr)
        sys.exit(2)
