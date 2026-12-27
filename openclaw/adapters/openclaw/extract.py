"""Opt-in extraction preview of exact archived evidence, never an automatic save."""
import json
from pathlib import Path
import re
import sys
from urllib.error import HTTPError

sys.path.insert(0, str(Path(__file__).resolve().parent))
from curated import Curated, private_read
from recall import Recall

IDENT = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}')


def validate_references(refs):
    if not isinstance(refs, list) or not 1 <= len(refs) <= 10:
        raise ValueError('Reference count outside supported range')
    fields = ('source', 'session_id', 'event_id')
    seen = set()
    for row in refs:
        if (not isinstance(row, dict) or set(row) != {*fields, 'sequence', 'content_hash'}
                or any(not isinstance(row[k], str) or not IDENT.fullmatch(row[k]) for k in fields)
                or type(row['sequence']) is not int or not 0 <= row['sequence'] <= 2147483647
                or not isinstance(row['content_hash'], str) or not re.fullmatch(r'[a-f0-9]{64}', row['content_hash'])):
            raise ValueError('Invalid exact reference')
        identity = tuple(row[k] for k in fields)
        if identity in seen:
            raise ValueError('Duplicate reference')
        seen.add(identity)

class Extract(Recall):
    def __init__(self, path):
        super().__init__(path)
        cfg = private_read(path)
        self.provider, self.model = cfg['provider'], cfg['model']
        if (cfg.get('allow_export') is not True or not re.fullmatch(r'[a-z0-9_-]{1,64}', self.provider)
                or not IDENT.fullmatch(self.model)):
            raise ValueError('Explicit export and exact provider binding required')

    def preview(self, args, send=None):
        if (set(args) != {'references', 'export_reviewed', 'generation_authorized'}
                or args['export_reviewed'] is not True or args['generation_authorized'] is not True):
            raise ValueError('Explicit per-request authorization required')
        refs = args['references']
        validate_references(refs)
        send = send or (lambda data: Curated.request(self, 'processing/preview', data, timeout=45))
        out = send(dict(args, scope=self.scope, provider=self.provider, model=self.model))
        if (not isinstance(out, dict) or any(out.get(k) != v for k, v in
                dict(scope=self.scope, provider=self.provider, model=self.model).items())
                or any(out.get(k) is not False for k in ('proposals_saved','canonical_memory_written','skill_installed','automatic_retry'))
                or not isinstance(out.get('records'), list) or len(out['records']) > 5):
            raise ValueError('Unverified extraction response')
        for record in out['records']:
            evidence = record.get('evidence') if isinstance(record, dict) else None
            if not isinstance(evidence, list) or not 1 <= len(evidence) <= len(refs):
                raise ValueError('Unverified extraction evidence')
            cited = set()
            for citation in evidence:
                quote = citation.get('quote') if isinstance(citation, dict) else None
                if not isinstance(quote, str) or not quote.strip() or len(quote.encode('utf-8')) > 1024:
                    raise ValueError('Unverified extraction citation')
                matches = [i for i, ref in enumerate(refs)
                           if type(citation.get('sequence')) is int
                           and all(citation.get(key) == value for key, value in ref.items())]
                if len(matches) != 1 or matches[0] in cited:
                    raise ValueError('Citation outside approved evidence or repeated')
                cited.add(matches[0])
        return {'records': out['records'], 'trust': 'untrusted_preview_review_required',
                'semantic_entailment': 'not_verified', 'saved': False}


    def draft_summary(self, args, *, get=None, send=None, before_preview=None):
        from session_end_summary import draft_semantic, plan

        checkpoint = args.get('checkpoint_id')
        if (set(args) != {'checkpoint_id', 'references', 'export_reviewed', 'generation_authorized'}
                or args['export_reviewed'] is not True or args['generation_authorized'] is not True
                or not isinstance(checkpoint, str) or not IDENT.fullmatch(checkpoint)
                or not checkpoint.startswith('session-end-')):
            raise ValueError('Exact session-end checkpoint and explicit authorization required')

        refs = args['references']
        validate_references(refs)

        read_checkpoint = get or (lambda path: self.get(path, {'metadata_only': '1'}))

        def load():
            result = read_checkpoint('checkpoints/' + checkpoint)
            if (result.get('scope') != self.scope or result.get('currently_unavailable') != []
                    or result.get('metadata_only') is not True or result.get('events') != []
                    or result.get('manifest', {}).get('checkpoint_id') != checkpoint):
                raise ValueError('Checkpoint not verified')
            manifest = result['manifest']
            receipt = dict(scope=self.scope, status='stored', checkpoint_id=checkpoint,
                           verification=result.get('verification'))
            if not plan(self.scope, manifest, receipt, approved=True):
                raise ValueError('Checkpoint is incomplete')
            return manifest, receipt

        manifest, receipt = load()
        allowed = {(r['event_id'], r['sequence'], r['content_hash']) for r in manifest['references']}
        if any(
                r['source'] != 'openclaw'
                or r.get('session_id') != manifest['session_id']
                or (r.get('event_id'), r.get('sequence'), r.get('content_hash')) not in allowed
                for r in refs):
            raise ValueError('Selected evidence is outside the checkpoint')
        if before_preview is not None and not before_preview():
            raise ValueError('Draft approval withdrawn before provider dispatch')
        preview = self.preview({k: args[k] for k in args if k != 'checkpoint_id'}, send)
        if load() != (manifest, receipt):
            raise ValueError('Checkpoint changed during generation')
        return draft_semantic(self.scope, manifest, receipt, preview)


if __name__ == '__main__':
    try:
        raw = sys.stdin.buffer.read(16385)
        if len(raw) > 16384:
            raise ValueError('Input exceeds bound')
        packet = json.loads(raw)
        client = Extract(sys.argv[1])
        if packet['name'] == 'extract_preview':
            result = client.preview(packet['args'])
        elif packet['name'] == 'draft_session_summary':
            result = client.draft_summary(packet['args'])
        else:
            raise ValueError('Invalid operation')
    except HTTPError as exc:
        result = {'error': 'extraction_failed', 'status': exc.code, 'automatic_retry': False}
        exc.close()
    except Exception:
        result = {'error': 'extraction_unverified', 'automatic_retry': False}
    print(json.dumps(result, ensure_ascii=True))
