"""Run one explicitly bound, read-only curated snapshot poll."""
from contextlib import closing
import json
import os
from pathlib import Path
import sqlite3
import stat
import sys

from curated import Curated, private_read
from curated_delta import poll


def tick(path, make_client=Curated):
    path = Path(path)
    if not path.is_absolute() or path.resolve(strict=True) != path:
        raise ValueError('Canonical config required')
    cfg = private_read(path)
    if (set(cfg) != {'approved', 'audience', 'credential_config'} or cfg['approved'] is not True
            or not isinstance(cfg['audience'], str) or not 1 <= len(cfg['audience'].strip()) <= 256):
        raise ValueError('Explicit read binding required')
    cred = Path(cfg['credential_config'])
    if not cred.is_absolute() or cred.resolve(strict=True) != cred:
        raise ValueError('Canonical credential configuration required')
    client = make_client(cred)
    if client.allow_write:
        raise ValueError('Use a read-only curated bridge binding')
    baseline = path.with_suffix('.curated-delta.sqlite')
    fd = os.open(baseline, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600)
    with closing(os.fdopen(fd, 'rb')) as handle:
        info = os.fstat(handle.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077 or info.st_nlink != 1:
            raise ValueError('Private baseline required')
        with closing(sqlite3.connect(baseline, timeout=1)) as db:
            report = poll(db, client, binding=cfg['audience'])
    if report['initialized']:
        return 'initialized'
    return 'changed' if report['changed'] or report['no_longer_visible'] else 'unchanged'


if __name__ == '__main__':
    try:
        status = tick(sys.argv[1])
    except Exception:
        status = 'sync_failed'
    print(json.dumps({'status': status}))
