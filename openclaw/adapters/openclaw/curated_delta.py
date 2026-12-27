"""Compare bounded curated observations without retaining entry text."""
import re


def fingerprints(client, *, limit=50):
    """Require a complete, content-free prefix snapshot."""
    if type(limit) is not int or not 1 <= limit <= 50:
        raise ValueError('Invalid snapshot bound')
    reply = client.get('curated/snapshot', {'prefix': client.prefix, 'limit': limit})
    rows = reply.get('entries')
    if (reply.get('prefix') != client.prefix or reply.get('complete') is not True
            or not isinstance(rows, list) or len(rows) > limit):
        raise ValueError('Prefix snapshot is too large or incomplete')
    result = {}
    for row in rows:
        if not isinstance(row, dict) or not client.valid_key(row.get('key')):
            raise ValueError('Entry outside snapshot prefix')
        key, value = row['key'], row.get('hash')
        if key in result or not isinstance(value, str) or not re.fullmatch(r'[a-f0-9]{64}', value):
            raise ValueError('Invalid or duplicate snapshot entry')
        result[key] = value
    return result


def compare(baseline, observed):
    """Use only with verified complete views; absence does not establish deletion."""
    return {
        'changed': sorted(key for key, value in observed.items() if baseline.get(key) != value),
        'no_longer_visible': sorted(baseline.keys() - observed.keys()),
    }


def poll(db, client, *, binding, limit=50):
    """Persist one complete view and return counts; never advance on failed reads."""
    import hashlib
    import json

    if not isinstance(binding, str) or not binding.strip():
        raise ValueError('Explicit binding required')
    account = client.credential.split(':', 1)[0].casefold()
    identity = hashlib.sha256(json.dumps(
        [binding, client.site, client.prefix, account], separators=(',', ':')
    ).encode()).hexdigest()
    with db:
        db.execute('BEGIN IMMEDIATE')
        db.execute('''CREATE TABLE IF NOT EXISTS curated_delta_baseline (
            binding TEXT PRIMARY KEY, fingerprints TEXT NOT NULL
        )''')
        previous = db.execute('SELECT fingerprints FROM curated_delta_baseline WHERE binding=?',
                              (identity,)).fetchone()
        current = {hashlib.sha256(key.encode()).hexdigest(): value
                   for key, value in fingerprints(client, limit=limit).items()}
        changes = compare(json.loads(previous[0]), current) if previous else {}
        db.execute('INSERT OR REPLACE INTO curated_delta_baseline VALUES (?,?)',
                   (identity, json.dumps(current, sort_keys=True)))
    return {'initialized': previous is None, 'observed': len(current),
            'changed': len(changes.get('changed', [])),
            'no_longer_visible': len(changes.get('no_longer_visible', []))}
