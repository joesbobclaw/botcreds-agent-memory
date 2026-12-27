"""Read curated WordPress entries through a separately approved prefix."""
import base64
import json
from pathlib import Path
import re
import sys
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request, build_opener

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'context_sync'))
from worker import credential_env, private_read
from outbox import NoRedirect

KEY = re.compile(r'[A-Za-z0-9_-]+(?:/[A-Za-z0-9_.-]+)*')

def safe_key(key):
    return bool(KEY.fullmatch(key)) and not any(part in ('.', '..') for part in key.split('/'))


class Curated:
    def __init__(self, path):
        cfg = private_read(path)
        self.site = cfg['site'].rstrip('/')
        url = urlsplit(self.site)
        if (url.scheme != 'https' or not url.hostname or url.username is not None
                or url.password is not None or url.query or url.fragment or url.path):
            raise ValueError('An HTTPS origin is required')
        prefix = cfg['key_prefix']
        if not 2 <= len(prefix) <= 128 or not prefix.endswith('/') or not safe_key(prefix[:-1]):
            raise ValueError('An explicit slash-terminated prefix is required')
        self.prefix = prefix
        self.allow_write = cfg.get('allow_write') is True
        self.allow_semantic = cfg.get('allow_semantic') is True
        credential = Path(cfg['credential_file'])
        if not credential.is_absolute():
            raise ValueError('An absolute credential path is required')
        self.credential = credential_env(dict(cfg, site=self.site), credential)

    def get(self, path, params):
        return self.request(path + '?' + urlencode(params))

    def request(self, path, data=None, *, timeout=15):
        request = Request(self.site + '/wp-json/botcreds-memory/v1/' + path, data=json.dumps(data).encode() if data is not None else None,
                          headers={'Authorization': 'Basic ' + base64.b64encode(self.credential.encode()).decode(),
                                   'Accept': 'application/json', 'Content-Type': 'application/json'})
        with build_opener(NoRedirect()).open(request, timeout=timeout) as response:
            raw = response.read(262145)
            if len(raw) > 262144:
                raise ValueError('Response exceeds bound')
            return json.loads(raw)

    def valid_key(self, key):
        return isinstance(key, str) and len(key) <= 256 and key.startswith(self.prefix) and safe_key(key)

    def project(self, row):
        if not isinstance(row, dict) or not self.valid_key(row.get('key')) or not isinstance(row.get('value'), str):
            raise ValueError('Invalid or out-of-prefix memory result')
        return {'key': row['key'], 'value': row['value'][:4000], 'truncated': len(row['value']) > 4000}

    def call(self, name, args):
        if name == 'curated_get' and set(args) == {'key'} and self.valid_key(args['key']):
            result = self.project(self.get('entries/by-key', {'key': args['key']}))
            if result['key'] != args['key']:
                raise ValueError('Returned key mismatch')
            return {'entry': result, 'trust': 'untrusted_curated_content'}
        if name == 'curated_search' and set(args) <= {'query', 'limit', 'semantic_approved'}:
            query, limit = args.get('query'), args.get('limit', 5)
            if not isinstance(query, str) or not query.strip() or len(query) > 256 or type(limit) is not int or not 1 <= limit <= 10:
                raise ValueError('Invalid search arguments')
            params = {'key': self.prefix, 'search': query, 'limit': limit}
            if 'semantic_approved' in args:
                if not getattr(self, 'allow_semantic', False) or args['semantic_approved'] is not True:
                    raise ValueError('Operator opt-in and explicit query export approval required')
                params['semantic'] = True
            reply = self.request('curated/search', params)
            rows = reply['entries']
            if not isinstance(rows, list) or len(rows) > limit:
                raise ValueError('Invalid search response')
            entries = []
            for row in rows:
                entry = self.project(row)
                match = row.get('match_type')
                if match == 'semantic' and params.get('semantic') is not True:
                    raise ValueError('Semantic match returned for a text-only request')
                if match in ('text', 'semantic'):
                    entry['match_type'] = match
                entries.append(entry)
            return {'entries': entries, 'trust': 'untrusted_curated_content'}
        if name == 'curated_set' and getattr(self, 'allow_write', False) and set(args) <= {'key', 'value', 'tags'}:
            key, value, tags = args.get('key'), args.get('value'), args.get('tags', [])
            if (not self.valid_key(key) or not isinstance(value, str) or not value.strip()
                    or len(value.encode()) > 8000 or not isinstance(tags, list) or len(tags) > 12
                    or any(not isinstance(tag, str) or not re.fullmatch(r'[A-Za-z0-9_-]{1,48}', tag) for tag in tags)):
                raise ValueError('Invalid write')
            data = {'key': key, 'value': value}
            if 'tags' in args:
                data['tags'] = tags
            result = self.request('entries', data)
            if not isinstance(result, dict) or result.get('key') != key or result.get('value') != value:
                raise ValueError('Write receipt did not match')
            return {'stored': True, 'key': key}
        if name == 'curated_link' and getattr(self, 'allow_write', False) and set(args) == {'key', 'target_key', 'rel_type'}:
            source, target, kind = args['key'], args['target_key'], args['rel_type']
            if (not self.valid_key(source) or not self.valid_key(target) or source == target
                    or kind not in ('references', 'parent', 'see-also', 'supersedes')):
                raise ValueError('Invalid relationship')
            result = self.request('entries/' + source + '/relationships', {'target_key': target, 'rel_type': kind})
            if not isinstance(result, dict) or result.get('rel_type') != kind or not str(result.get('id','')).isdigit():
                raise ValueError('Relationship receipt did not match')
            return {'linked': True, 'key': source, 'target_key': target, 'rel_type': kind}
        raise ValueError('Invalid operation')

if __name__ == '__main__':
    try:
        raw = sys.stdin.buffer.read(16385)
        if len(raw) > 16384:
            raise ValueError('Input exceeds bound')
        packet = json.loads(raw)
        result = Curated(sys.argv[1]).call(packet['name'], packet['args'])
    except HTTPError as error:
        result = {'error': 'rate_limited' if error.code == 429 else 'http_error', 'status': error.code}
        error.close()
    except Exception:
        result = {'error': 'curated_operation_failed'}
    print(json.dumps(result, ensure_ascii=True))
