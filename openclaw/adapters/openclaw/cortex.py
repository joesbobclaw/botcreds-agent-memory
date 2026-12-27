"""Pure reconciliation decisions for independently approved channel memory pairs."""
import hashlib


def fingerprint(content):
    """Fingerprint exact UTF-8 bytes without trimming or normalizing Markdown."""
    if content is None:
        return None
    if not isinstance(content, str) or len(content.encode('utf-8')) > 8000:
        raise ValueError('Channel memory exceeds its UTF-8 byte limit')
    return hashlib.sha256(content.encode('utf-8')).hexdigest()


def reconcile(local, remote, *, baseline_known=False, baseline=None):
    """Return an action; never mutate the file, remote entry, or baseline.

    baseline is the hash of the last *verified common* version. A missing
    object is distinct from an empty document and does not authorize deletion.
    """
    local_hash, remote_hash = fingerprint(local), fingerprint(remote)
    if local_hash == remote_hash:
        return 'unchanged'
    if not baseline_known:
        if local_hash is None:
            return 'pull'
        if remote_hash is None:
            return 'push'
        return 'conflict'
    if local_hash is None or remote_hash is None:
        return 'missing_conflict'
    if local_hash == baseline:
        return 'pull'
    if remote_hash == baseline:
        return 'push'
    return 'conflict'


def sync_pair(local, remote, *, baseline_known=False, baseline=None):
    """Reconcile two adapters implementing read() and replace_if(expected, value).

    replace_if must compare exact bytes atomically with the write; do not adapt
    an unconditional update endpoint using a separate read before writing.
    The caller may persist baseline only when this returns baseline_verified.
    """
    a, b = local.read(), remote.read()
    action = reconcile(a, b, baseline_known=baseline_known, baseline=baseline)
    if action in ('conflict', 'missing_conflict'):
        return {'status': action, 'baseline_verified': False}
    if action == 'push' and remote.replace_if(b, a) is not True:
        return {'status': 'changed_during_sync', 'baseline_verified': False}
    if action == 'pull' and local.replace_if(a, b) is not True:
        return {'status': 'changed_during_sync', 'baseline_verified': False}
    expected = b if action == 'pull' else a
    after_local, after_remote = local.read(), remote.read()
    if after_local != expected or after_remote != expected:
        return {'status': 'changed_during_sync', 'baseline_verified': False}
    if expected is None and baseline_known and baseline is not None:
        return {'status': 'missing_conflict', 'baseline_verified': False}
    return {'status': action, 'baseline_verified': True, 'baseline': fingerprint(expected)}


def sync_with_baseline(db, binding, local, remote):
    """Serialize cooperating runs and persist only verified, content-free state.

    Caller owns the private SQLite file and supplies an immutable binding of
    the exact local path, remote origin, key and approved audience.
    """
    import json
    import sqlite3

    if (not isinstance(binding, dict) or set(binding) != {'path', 'origin', 'key', 'audience'}
            or any(not isinstance(value, str) or not value or len(value) > 4096 for value in binding.values())):
        raise ValueError('Exact cortex binding required')
    identity = hashlib.sha256(json.dumps(binding, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
    if db.in_transaction:
        raise ValueError('Cortex sync requires independent transaction ownership')
    db.execute('CREATE TABLE IF NOT EXISTS cortex_baselines (identity TEXT PRIMARY KEY, baseline TEXT)')
    try:
        db.execute('BEGIN IMMEDIATE')
    except sqlite3.OperationalError as error:
        if getattr(error, 'sqlite_errorcode', None) in (sqlite3.SQLITE_BUSY, sqlite3.SQLITE_LOCKED):
            return {'status': 'busy', 'baseline_verified': False}
        raise
    try:
        row = db.execute('SELECT baseline FROM cortex_baselines WHERE identity=?', (identity,)).fetchone()
        result = sync_pair(local, remote, baseline_known=row is not None, baseline=row[0] if row else None)
        if result['baseline_verified']:
            db.execute('INSERT INTO cortex_baselines VALUES (?,?) ON CONFLICT(identity) DO UPDATE SET baseline=excluded.baseline',
                       (identity, result['baseline']))
        db.commit()
        return result
    except BaseException:
        db.rollback()
        raise


class MarkdownFile:
    """Read a private Markdown slot; atomically create it without replacing edits."""
    def __init__(self, directory, filename, *, managed=False):
        import os
        import re
        import stat
        from pathlib import Path

        root = Path(directory)
        if not root.is_absolute() or root.resolve(strict=True) != root:
            raise ValueError('Expected canonical directory')
        if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,119}\.md', filename):
            raise ValueError('Expected exact Markdown filename')
        self.fd = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        info = os.fstat(self.fd)
        if info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) & 0o077:
            self.close()
            raise ValueError('Expected owner-only directory')
        self.filename = filename
        self.managed = managed is True

    def close(self):
        import os
        os.close(self.fd)

    def read(self):
        import os
        import stat

        try:
            fd = os.open(self.filename, os.O_RDONLY | os.O_NONBLOCK | os.O_NOFOLLOW, dir_fd=self.fd)
        except FileNotFoundError:
            return None
        with os.fdopen(fd, 'rb') as handle:
            info = os.fstat(handle.fileno())
            if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid()
                    or stat.S_IMODE(info.st_mode) & 0o077 or info.st_nlink != 1):
                raise ValueError('Expected private regular Markdown file')
            data = handle.read(8001)
            if len(data) > 8000:
                raise ValueError('Markdown exceeds byte limit')
            return data.decode('utf-8')

    def replace_if(self, expected, value):
        import os

        if value is None or (expected is not None and not self.managed):
            return False
        if self.managed:
            import fcntl
            import stat

            lock = os.open('.' + self.filename + '.lock',
                           os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600, dir_fd=self.fd)
            try:
                info = os.fstat(lock)
                if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid()
                        or info.st_mode & 0o077 or info.st_nlink != 1):
                    raise ValueError('Invalid managed Markdown lock')
                try:
                    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                except BlockingIOError:
                    return False
                if self.read() != expected:
                    return False
                return self._install(value, create_only=expected is None)
            finally:
                os.close(lock)
        return self._install(value, create_only=True)

    def _install(self, value, *, create_only):
        import os
        import secrets

        fingerprint(value)
        staging = '.cortex-' + secrets.token_hex(16)
        fd = os.open(staging, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600, dir_fd=self.fd)
        try:
            with os.fdopen(fd, 'wb') as handle:
                handle.write(value.encode('utf-8'))
                handle.flush()
                os.fsync(handle.fileno())
            try:
                if create_only:
                    os.link(staging, self.filename, src_dir_fd=self.fd, dst_dir_fd=self.fd, follow_symlinks=False)
                else:
                    os.replace(staging, self.filename, src_dir_fd=self.fd, dst_dir_fd=self.fd)
            except FileExistsError:
                return False
        finally:
            try:
                os.unlink(staging, dir_fd=self.fd)
            except FileNotFoundError:
                pass
        os.fsync(self.fd)
        return True


class WordPressEntry:
    """Conditional remote adapter; no fallback to ordinary curated upserts."""
    def __init__(self, client, key):
        if not client.valid_key(key):
            raise ValueError('Key outside the approved prefix')
        self.client, self.key = client, key

    def read(self):
        from urllib.error import HTTPError
        try:
            row = self.client.get('entries/by-key', {'key': self.key})
        except HTTPError as error:
            # Only the server's explicit entry-absent code permits creation.
            try:
                if error.code == 404 and self._error_code(error) == 'botcreds_memory_not_found':
                    return None
                raise
            finally:
                error.close()
        if not isinstance(row, dict) or row.get('key') != self.key or not isinstance(row.get('value'), str):
            raise ValueError('Remote value or exact key could not be verified')
        fingerprint(row['value'])
        return row['value']

    @staticmethod
    def _error_code(error):
        import json
        try:
            raw = error.read(4097)
            body = json.loads(raw) if len(raw) <= 4096 else None
            return body.get('code') if isinstance(body, dict) else None
        except (OSError, ValueError, AttributeError):
            return None

    def replace_if(self, expected, value):
        from urllib.error import HTTPError
        if not self.client.allow_write or value is None:
            return False
        fingerprint(value)
        try:
            row = self.client.request('entries/conditional', {
                'key': self.key, 'value': value, 'expected_value_hash': fingerprint(expected),
            })
        except HTTPError as error:
            try:
                if error.code == 409 and self._error_code(error) == 'botcreds_memory_precondition_failed':
                    return False
                raise
            finally:
                error.close()
        if not isinstance(row, dict) or row.get('key') != self.key or row.get('value') != value:
            raise ValueError('Conditional write receipt mismatch')
        return True
