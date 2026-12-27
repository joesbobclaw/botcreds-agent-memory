"""Store explicitly approved session summaries, not curated memory."""
import hashlib
import json
from pathlib import Path
import re
import sys
from urllib.error import HTTPError

sys.path.insert(0, str(Path(__file__).resolve().parent))
from curated import Curated
from recall import Recall

IDENT = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}')


def save(client, args, send=None):
    fields = {'session_id', 'checkpoint_id', 'title', 'summary', 'expected_revision', 'approved'}
    if set(args) != fields or args['approved'] is not True:
        raise ValueError('Explicit summary approval required')
    sid, checkpoint = args['session_id'], args['checkpoint_id']
    if any(not isinstance(x, str) or not IDENT.fullmatch(x) for x in (sid, checkpoint)):
        raise ValueError('Exact session and checkpoint required')
    for key, limit in [('title', 200), ('summary', 8192)]:
        if not isinstance(args[key], str) or not args[key].strip() or len(args[key].encode()) > limit:
            raise ValueError('Invalid summary field')
    n = args['expected_revision']
    if type(n) is not int or not 0 <= n < 2147483647:
        raise ValueError('Invalid revision')
    record = dict(source='openclaw', session_id=sid, title=args['title'],
                  status='completed', summary=args['summary'], summary_checkpoint_id=checkpoint)
    send = send or (lambda body: Curated.request(client, 'sessions', body))
    receipt = send(dict(scope=client.scope, expected_revision=n, record=record))
    digest = hashlib.sha256(json.dumps(record, ensure_ascii=False, separators=(',', ':')).encode()).hexdigest()
    if (not isinstance(receipt, dict) or receipt.get('scope') != client.scope
            or receipt.get('record') != record or type(receipt.get('revision')) is not int
            or receipt['revision'] != n + 1 or receipt.get('payload_hash') != digest):
        raise ValueError('Summary receipt not verified')
    return {'saved': True, 'session_id': sid, 'revision': n+1, 'payload_hash': digest,
            'curated_memory_written': False}


if __name__ == '__main__':
    try:
        raw = sys.stdin.buffer.read(16385)
        if len(raw) > 16384:
            raise ValueError('Input exceeds bound')
        packet = json.loads(raw)
        if packet['name'] != 'save_session_summary':
            raise ValueError('Invalid operation')
        result = save(Recall(sys.argv[1]), packet['args'])
    except HTTPError as exc:
        result = {'error': 'summary_write_unconfirmed', 'status': exc.code}
        exc.close()
    except Exception:
        result = {'error': 'summary_unverified'}
    print(json.dumps(result, ensure_ascii=True))
