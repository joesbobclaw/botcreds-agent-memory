"""Run one operator-approved channel memory pair; emits content-free status."""
from contextlib import closing
import json
import os
from pathlib import Path
import sqlite3
import stat
import sys

from cortex import MarkdownFile, WordPressEntry, sync_with_baseline
from curated import Curated, private_read


def tick(config_path, make_client=Curated):
    path = Path(config_path)
    if not path.is_absolute() or path.resolve(strict=True) != path:
        raise ValueError('Canonical absolute config path required')
    cfg = private_read(path)
    if (not isinstance(cfg, dict) or set(cfg) - {'managed_file'} != {'approved', 'directory', 'filename', 'key', 'audience', 'credential_config'}
            or type(cfg.get('managed_file', False)) is not bool
            or cfg['approved'] is not True or not isinstance(cfg['audience'], str)
            or not cfg['audience'].strip() or len(cfg['audience']) > 256):
        raise ValueError('Exact explicit binding required')
    credentials = Path(cfg['credential_config'])
    if not credentials.is_absolute() or credentials.resolve(strict=True) != credentials:
        raise ValueError('Canonical absolute curated config path required')
    client = make_client(credentials)
    remote = WordPressEntry(client, cfg['key'])
    if not client.allow_write:
        raise ValueError('Explicit curated write approval required')
    baseline = path.with_suffix('.cortex.sqlite')
    fd = os.open(baseline, os.O_RDWR | os.O_CREAT | os.O_NONBLOCK | os.O_NOFOLLOW, 0o600)
    try:
        info = os.fstat(fd)
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid()
                or info.st_mode & 0o077 or info.st_nlink != 1):
            raise ValueError('Private baseline database required')
    finally:
        os.close(fd)
    with closing(sqlite3.connect(baseline, timeout=1)) as db:
        slot = MarkdownFile(cfg['directory'], cfg['filename'], managed=cfg.get('managed_file', False))
        try:
            binding = dict(path=str(Path(cfg['directory'])/cfg['filename']), origin=client.site,
                           key=cfg['key'], audience=cfg['audience'])
            return sync_with_baseline(db, binding, slot, remote)
        finally:
            slot.close()


if __name__ == '__main__':
    try:
        if len(sys.argv) != 2:
            raise ValueError('Expected one private configuration path')
        result = tick(sys.argv[1])
        print(json.dumps({'status': result['status'], 'baseline_verified': result['baseline_verified']}))
    except Exception:
        print(json.dumps({'status': 'sync_failed', 'baseline_verified': False}))
        sys.exit(2)
