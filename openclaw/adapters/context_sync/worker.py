"""Supervised sync worker: one private outbox, no plaintext secrets in service definitions."""
import argparse
from datetime import datetime, timezone
import fcntl
import hashlib
import json
import logging
from logging.handlers import RotatingFileHandler
import os
from pathlib import Path
import signal
import stat
import threading

from capture import Capture, utc_now


def private_read(path):
    path = Path(path)
    if path.parent.is_symlink() or path.parent.stat().st_mode & 0o077:
        raise ValueError('Private parent directory required')
    with Capture.open_regular(path)[0] as handle:
        info = os.fstat(handle.fileno())
        if info.st_mode & 0o077 or info.st_uid != os.getuid():
            raise ValueError('Private owner-controlled file required')
        raw = handle.read(1048577)
        if len(raw) > 1048576:
            raise ValueError('Configuration too large')
        return json.loads(raw)



def approved_draft_job(capture, job_path, make_client=None):
    """Process one private, explicitly reviewed draft job; never log or save its text."""
    path = Path(job_path)
    if not path.is_absolute() or path.resolve(strict=True) != path:
        raise ValueError('Exact private job path required')
    job = private_read(path)
    if not isinstance(job, dict) or set(job) != {'scope', 'checkpoint', 'extractor_config', 'approval'}:
        raise ValueError('Invalid reviewed draft job')
    extractor = Path(job['extractor_config'])
    if not extractor.is_absolute() or extractor.resolve(strict=True) != extractor:
        raise ValueError('Exact private extractor config required')
    result_path = path.with_suffix('.draft.json')
    job_digest = hashlib.sha256(json.dumps(job, sort_keys=True, separators=(',', ':'),
                                           ensure_ascii=False).encode()).hexdigest()
    def verify_staged():
        try:
            existing = private_read(result_path)
        except (OSError, ValueError):
            return 'invalid_staged_result'
        if (not isinstance(existing, dict) or existing.get('checkpoint_id') != job['checkpoint']
                or existing.get('job_digest') != job_digest
                or existing.get('saved') is not False or existing.get('review_required') is not True
                or not isinstance(existing.get('summary'), str) or not existing['summary'].strip()):
            return 'invalid_staged_result'
        return 'already_staged'

    if job['scope'] not in {route['scope'] for route in capture.config['routes']
                            if route['adapter'] == 'openclaw'}:
        raise ValueError('Exact enrolled OpenClaw scope required')
    def caught_up():
        feed = capture.box.pull_changes(job['scope'])
        return (feed.get('feed_verified') and feed.get('feed_caught_up')
                and not feed.get('paused') and not feed.get('retired'))

    def approval_current():
        try:
            return path.resolve(strict=True) == path and private_read(path) == job
        except (OSError, ValueError):
            return False

    if not caught_up():
        return 'deletion_feed_unverified'
    if not approval_current():
        return 'approval_changed'
    if os.path.lexists(result_path):
        if capture.summary_references(job['scope'], job['checkpoint']) != job['approval']['selection']:
            return 'checkpoint_unavailable'
        return verify_staged()
    if make_client is None:
        import sys
        sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'openclaw'))
        from extract import Extract
        make_client = Extract
    client = make_client(extractor)
    if not approval_current():
        return 'approval_changed'
    draft = capture.draft_reviewed_summary(job['scope'], job['checkpoint'],
                                           client, job['approval'], before_preview=approval_current)
    if draft is None:
        return 'not_generated'
    if (draft.get('checkpoint_id') != job['checkpoint'] or draft.get('saved') is not False
            or draft.get('review_required') is not True):
        raise ValueError('Expected an unsaved review draft')
    if not caught_up():
        return 'deletion_feed_unverified'
    if not approval_current():
        return 'approval_changed'
    if capture.summary_references(job['scope'], job['checkpoint']) != job['approval']['selection']:
        return 'checkpoint_unavailable'
    return 'staged' if atomic_health(result_path, dict(draft, job_digest=job_digest), create_only=True) else verify_staged()

def state_of(status):
    scopes = status['scopes']
    if not scopes or any(not s['enrolled'] for s in scopes.values()):
        return 'not_enrolled'
    if any(s['retired'] for s in scopes.values()):
        return 'retired'
    if any(s['paused'] for s in scopes.values()):
        return 'paused'
    if any(r['health'] in ('scan_error', 'source_changed') for r in status['native_sessions']):
        return 'source_error'
    if any(r['health'] == 'skipping_oversized_record' for r in status['native_sessions']):
        return 'source_record_pending'
    checks = {r['scope']: r for r in status['sync_checks']}
    if any(scope not in checks or not checks[scope]['feed_verified'] for scope in scopes):
        return 'offline_or_unverified'
    if any(s['counts'].get('conflict', 0) for s in scopes.values()):
        return 'conflict'
    if any(s['counts'].get('pending', 0) for s in scopes.values()):
        return 'queued'
    return 'healthy'


def atomic_health(path, value, *, create_only=False):
    path = Path(path)
    if path.is_symlink() or path.parent.is_symlink() or path.parent.stat().st_mode & 0o077:
        raise ValueError('Health output requires a private directory')
    staged = path.with_name(path.name + '.' + str(os.getpid()) + '.tmp')
    fd = os.open(staged, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(fd, 'w') as handle:
            json.dump(value, handle, separators=(',', ':'))
            handle.flush();os.fsync(handle.fileno())
        if create_only:
            try:
                os.link(staged, path, follow_symlinks=False)
            except FileExistsError:
                return False
        else:
            os.replace(staged, path)
        return True
    finally:
        if staged.exists():staged.unlink()


def read_health(path, now=None):
    value = private_read(path)
    if not isinstance(value, dict) or value.get('schema') != 1:
        raise ValueError('Unknown worker health schema')
    stamp = datetime.strptime(value['checked_at'], '%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=timezone.utc)
    age = ((now or datetime.now(timezone.utc)) - stamp).total_seconds()
    result = dict(value, age_seconds=max(0, int(age)))
    if value['state'] != 'stopped' and (age < -5 or age > max(60, value['interval_seconds'] * 4)):
        result['state'] = 'stale_or_clock_changed'
    if result['state'] != 'stopped':
        try:
            os.kill(value['pid'], 0)
        except ProcessLookupError:
            result['state'] = 'worker_not_running'
        except PermissionError:
            result['state'] = 'worker_process_unverified'
    return result


class Worker:
    def __init__(self, capture, health_path, interval=15, *, include_session_end=False, include_session_summary=False):
        if type(interval) is not int or not 1 <= interval <= 300:
            raise ValueError('Worker interval must be1..300seconds')
        self.capture, self.path, self.interval = capture, Path(health_path), interval
        self.include_session_summary = include_session_summary
        self.include_session_end = include_session_end
        self.stop = threading.Event();self.started_at = utc_now();self.last_state = None
        lock_path = Path(capture.config['db'] + '.worker.lock')
        self.lock = os.open(lock_path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600)
        if not stat.S_ISREG(os.fstat(self.lock).st_mode):
            os.close(self.lock);raise ValueError('Worker lock must be regular')
        try:
            fcntl.flock(self.lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BaseException:
            os.close(self.lock);raise

    def write(self, state=None):
        status = self.capture.status()
        value = dict(schema=1, pid=os.getpid(), started_at=self.started_at, checked_at=utc_now(),
                     interval_seconds=self.interval, state=state or state_of(status), capture=status)
        atomic_health(self.path, value)
        if value['state'] != self.last_state:
            logging.info('sync_state=%s', value['state'])
            self.last_state = value['state']
        return value

    def step(self):
        try:
            if self.include_session_summary:
                self.capture.poll(include_session_summary=True)
            elif self.include_session_end:
                self.capture.poll(include_session_end=True)
            else:
                self.capture.poll()
            return self.write()
        except Exception:
            # No raw exception, source text, URL response, key or credential enters logs.
            return self.write('worker_error')

    def run(self, once=False, *, draft_job=None):
        try:
            self.write('starting')
            while not self.stop.is_set():
                health = self.step()
                if draft_job and once:
                    outcome = (approved_draft_job(self.capture, draft_job)
                               if health['state'] == 'healthy' else 'sync_not_healthy')
                    logging.info('reviewed_draft=%s', outcome)
                    if outcome not in ('staged', 'already_staged'):
                        raise RuntimeError('Reviewed draft job did not stage a result')
                if once:break
                self.stop.wait(self.interval)
        finally:
            try:
                self.write('stopped')
            finally:
                self.capture.box.db.close()
                os.close(self.lock)


def credential_env(config, credential_path):
    saved = private_read(credential_path)
    if (not isinstance(saved, dict) or saved.get('site_url', '').rstrip('/') != config['site']
            or not isinstance(saved.get('username'), str) or not saved['username'] or ':' in saved['username']
            or not isinstance(saved.get('password'), str) or not saved['password']):
        raise ValueError('Exact-site saved credential required')
    return saved['username'] + ':' + saved['password']


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config')
    parser.add_argument('--credential-file')
    parser.add_argument('--health', required=True)
    parser.add_argument('--interval', type=int, default=15)
    parser.add_argument('--log')
    parser.add_argument('--session-end-coverage-reports', action='store_true')
    parser.add_argument('--session-end-checkpoints', action='store_true')
    parser.add_argument('--once', action='store_true')
    parser.add_argument('--reviewed-draft-job', help='Private exact approved job; requires --once')
    parser.add_argument('--status', action='store_true')
    args = parser.parse_args()
    if args.status:
        print(json.dumps(read_health(args.health), separators=(',', ':')));return
    if not args.config or not args.credential_file:
        raise ValueError('Configuration and exact-site credential source required')
    if args.reviewed_draft_job and not args.once:
        parser.error('--reviewed-draft-job requires --once')
    config = private_read(args.config)
    if args.log:
        log = Path(args.log)
        if log.is_symlink() or log.parent.stat().st_mode & 0o077:
            raise ValueError('Private regular log required')
        handler = RotatingFileHandler(log, maxBytes=262144, backupCount=3)
        os.chmod(log, 0o600);logging.basicConfig(handlers=[handler], level=logging.INFO,
                                             format='%(asctime)s %(message)s')
    worker = None
    old_credential = os.environ.get('BOTCREDS_ARCHIVE_CREDENTIAL')
    try:
        os.environ['BOTCREDS_ARCHIVE_CREDENTIAL'] = credential_env(config, args.credential_file)
        worker = Worker(Capture(config), args.health, args.interval, include_session_end=args.session_end_checkpoints,
                        include_session_summary=args.session_end_coverage_reports)
        for signum in (signal.SIGTERM, signal.SIGINT):
            signal.signal(signum, lambda *_: worker.stop.set())
        worker.run(args.once, draft_job=args.reviewed_draft_job)
    finally:
        if old_credential is None:os.environ.pop('BOTCREDS_ARCHIVE_CREDENTIAL', None)
        else:os.environ['BOTCREDS_ARCHIVE_CREDENTIAL'] = old_credential


if __name__ == '__main__':
    try:main()
    except Exception:
        print('Agent Memory worker unavailable; inspect private health and configuration.', file=__import__('sys').stderr)
        raise SystemExit(2)
