"""Prepare deterministic session-end metadata from verified archive receipts."""

def plan(scope, manifest, receipt, *, approved=False):
    """Create-only metadata; does not read transcripts or call a provider.

    The caller must supply a checkpoint receipt from the verified outbox.
    """
    if approved is not True or not isinstance(manifest, dict) or not isinstance(receipt, dict):
        return None
    checkpoint = manifest.get('checkpoint_id')
    if (not isinstance(checkpoint, str) or not checkpoint.startswith('session-end-')
            or manifest.get('source') != 'openclaw' or receipt.get('scope') != scope
            or receipt.get('checkpoint_id') != checkpoint or receipt.get('status') != 'stored'):
        return None
    verification = receipt.get('verification')
    refs = manifest.get('references')
    if not isinstance(refs, list) or not refs or not isinstance(verification, dict) or verification.get('stored_complete') is not True:
        return None
    start, end = manifest.get('start_sequence'), manifest.get('through_sequence')
    if (type(start) is not int or type(end) is not int or not 0 <= start <= end
            or len(refs) != end - start + 1):
        return None
    return {
        'scope': scope, 'expected_revision': 0,
        'record': dict(source='openclaw', session_id=manifest['session_id'],
            title='OpenClaw session-end archive summary', status='completed',
            summary=f'Session end observed. The checkpoint verified {len(refs)} archived events '
                    f'(sequence {start}–{end}). This is an archive coverage summary, not a transcript summary.',
            summary_checkpoint_id=checkpoint),
    }


def draft_semantic(scope, manifest, receipt, preview):
    """Build an unsaved, review-only draft from checkpoint-grounded proposals.

    Does not run generation or grant permission to export/archive anything.
    """
    import re

    if (not isinstance(preview, dict) or preview.get('saved') is not False
            or preview.get('trust') != 'untrusted_preview_review_required'):
        raise ValueError('Expected an unsaved extraction preview')
    body = plan(scope, manifest, receipt, approved=True)
    if body is None:
        raise ValueError('Expected a complete stored session-end checkpoint')
    references = {}
    for sequence, ref in enumerate(manifest['references'], manifest['start_sequence']):
        if (not isinstance(ref, dict) or ref.get('sequence') != sequence
                or not isinstance(ref.get('event_id'), str)
                or not isinstance(ref.get('content_hash'), str)
                or not re.fullmatch(r'[a-f0-9]{64}', ref['content_hash'])
                or ref['event_id'] in references):
            raise ValueError('Invalid checkpoint reference')
        references[ref['event_id']] = ref
    records = preview.get('records')
    if not isinstance(records, list) or not 1 <= len(records) <= 5:
        raise ValueError('No bounded semantic proposals to review')
    bullets = []
    for item in records:
        if not isinstance(item, dict) or item.get('kind') not in ('fact', 'decision'):
            raise ValueError('Only facts and decisions may enter the summary draft')
        statement, evidence = item.get('statement'), item.get('evidence')
        if (not isinstance(statement, str) or not statement.strip()
                or len(statement.encode()) > 4096
                or not isinstance(evidence, list) or not 1 <= len(evidence) <= 10):
            raise ValueError('Invalid semantic proposal')
        for citation in evidence:
            if not isinstance(citation, dict) or not isinstance(citation.get('event_id'), str):
                raise ValueError('Invalid citation')
            ref = references.get(citation['event_id'])
            if (not ref or citation.get('source') != 'openclaw'
                    or citation.get('session_id') != manifest['session_id']
                    or any(citation.get(k) != ref[k] for k in ('sequence', 'content_hash'))):
                raise ValueError('Citation outside the verified checkpoint')
        bullets.append('- ' + ' '.join(statement.split()))
    summary = 'Draft based on selected archived messages; not a complete transcript summary.\n\n' + '\n'.join(bullets)
    if len(summary.encode()) > 8192:
        raise ValueError('Summary exceeds the storage limit')
    return {'session_id': manifest['session_id'], 'checkpoint_id': manifest['checkpoint_id'],
            'title': 'OpenClaw session summary', 'summary': summary,
            'saved': False, 'review_required': True, 'semantic_entailment': 'not_verified'}


def pending_semantic_input(scope, manifest, receipt):
    """Return references for review, never consent or archive text."""
    import hashlib
    import json
    import re

    if not plan(scope, manifest, receipt, approved=True):
        return None
    digest = hashlib.sha256(json.dumps(manifest, ensure_ascii=False,
                                      separators=(',', ':')).encode()).hexdigest()
    refs = manifest['references']
    if receipt.get('manifest_hash') != digest or len(refs) > 10:
        return None
    seen = set()
    selected = []
    for sequence, ref in enumerate(refs, manifest['start_sequence']):
        if (not isinstance(ref, dict) or type(ref.get('sequence')) is not int
                or ref['sequence'] != sequence
                or not isinstance(ref.get('event_id'), str)
                or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}', ref['event_id'])
                or ref['event_id'] in seen or not isinstance(ref.get('content_hash'), str)
                or not re.fullmatch(r'[a-f0-9]{64}', ref['content_hash'])):
            return None
        seen.add(ref['event_id'])
        selected.append(dict(source='openclaw', session_id=manifest['session_id'],
                             event_id=ref['event_id'], sequence=sequence,
                             content_hash=ref['content_hash']))
    return dict(checkpoint_id=manifest['checkpoint_id'], references=selected)


def reserve_generation(db, scope, manifest, receipt, *, export_approved=False, generation_approved=False):
    """Reserve one explicitly approved attempt before contacting a provider.

    No automatic reset: a crash after reservation leaves the outcome uncertain.
    This does not call a provider or authorize writing the result.
    """
    if export_approved is not True or generation_approved is not True:
        return None
    selection = pending_semantic_input(scope, manifest, receipt)
    if selection is None:
        return None
    if db.in_transaction:
        raise ValueError('Generation reservation must commit independently')
    with db:
        db.execute('''CREATE TABLE IF NOT EXISTS openclaw_semantic_attempts (
            scope TEXT NOT NULL, checkpoint TEXT NOT NULL,
            PRIMARY KEY (scope, checkpoint)
        )''')
        inserted = db.execute('INSERT OR IGNORE INTO openclaw_semantic_attempts VALUES (?,?)',
                              (scope, selection['checkpoint_id'])).rowcount
    return selection if inserted == 1 else None


def generate_once(db, client, manifest, receipt, *, export_approved=False, generation_approved=False, before_preview=None):
    """Generate an unsaved draft after durably reserving the approved attempt."""
    selection = reserve_generation(db, client.scope, manifest, receipt,
                                   export_approved=export_approved,
                                   generation_approved=generation_approved)
    if selection is None:
        return None
    options = {} if before_preview is None else dict(before_preview=before_preview)
    return client.draft_summary(dict(selection, export_reviewed=True, generation_authorized=True), **options)
