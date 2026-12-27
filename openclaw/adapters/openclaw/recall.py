"""Read-only OpenClaw archive bridge. Scope and credential are operator-owned."""
import json
from pathlib import Path
import re
import sys
from urllib.error import HTTPError
from urllib.parse import urlsplit

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'codex'))
from memory_mcp import Memory, TOOLS, credential_env, private_read


class Recall(Memory):
    def __init__(self, config_path):
        cfg = private_read(config_path)
        self.site = cfg['site'].rstrip('/')
        self.scope = cfg['scope']
        url = urlsplit(self.site)
        if (url.scheme != 'https' or not url.hostname or url.username is not None
                or url.password is not None or url.query or url.fragment
                or url.path not in ('', '/')):
            raise ValueError('Expected HTTPS WordPress origin')
        if not re.fullmatch(r'[A-Za-z0-9_.:/-]{1,128}', self.scope):
            raise ValueError('Invalid scope')
        credential = Path(cfg['credential_file'])
        if not credential.is_absolute():
            raise ValueError('Expected absolute credential file')
        self.credential = credential_env(dict(cfg, site=self.site), credential)


def dispatch(config, packet, client=Recall):
    try:
        name = packet['name']
        if name not in {t['name'] for t in TOOLS}:
            return {'error': 'unknown_tool'}
        return client(config).call(name, packet['args'])
    except HTTPError as exc:
        result = {'error': 'rate_limited' if exc.code == 429 else 'http_error',
                  'status': exc.code}
        if exc.code == 429:
            delay = (exc.headers or {}).get('Retry-After', '')
            if re.fullmatch(r'[0-9]{1,9}', delay):
                result['retry_after_seconds'] = int(delay)
            result['guidance'] = 'Wait before retrying the same read once. Do not repeat searches to retry a read.'
        return result
    except Exception:
        return {'error': 'recall_failed', 'guidance': 'Check the local connection, exact session binding and archive grant.'}


if __name__ == '__main__':
    try:
        raw = sys.stdin.buffer.read(16385)
        if len(raw) > 16384:
            raise ValueError('Input exceeds limit')
        result = dispatch(sys.argv[1], json.loads(raw))
    except Exception:
        result = {'error': 'invalid_request'}
    print(json.dumps(result, ensure_ascii=True))
