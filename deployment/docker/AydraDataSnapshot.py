"""Validate a DEV SQL observation and attach current source hashes, not execution proof."""
import argparse
import datetime
import hashlib
import json
import re
import sys
from pathlib import Path
from AydraSyncDev import fingerprint

ROOTS = ('database/migrations/', 'database/seeders/', 'database/data/')
UUID = re.compile(r'[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}', re.I)
NAME = re.compile(r'[A-Za-z0-9_]{1,255}')
SHA = re.compile(r'[0-9a-f]{64}')

def require(condition, msg):
    if not condition:
        raise ValueError(msg)

def unique(pairs):
    out = {}
    for k, v in pairs:
        require(k not in out, 'Duplicate JSON key')
        out[k] = v
    return out

def snapshot(obs, entries):
    require(isinstance(obs, dict) and obs.get('version') == 1 and obs.get('mode') == 'dev', 'Invalid observation')
    require(isinstance(obs.get('server_uuid'), str) and UUID.fullmatch(obs['server_uuid']), 'Invalid server UUID')
    sources = sorted((p, h) for p, h in entries if p.startswith(ROOTS))
    require(len({p.lower() for p, h in sources}) == len(sources), 'Duplicate sources')
    require(all(SHA.fullmatch(h) for p, h in sources), 'Invalid source hash')
    digest = hashlib.sha256(json.dumps(sources, ensure_ascii=True, separators=(',', ':')).encode('ascii')).hexdigest().upper()
    require(digest == obs.get('data_fingerprint'), 'Data sources changed since SQL observation')
    local = {}
    for scope in ('central', 'tenant'):
        prefix = 'database/migrations/' + scope + '/'
        local[scope] = {p[len(prefix):-4]: h for p, h in sources if p.startswith(prefix) and p.endswith('.php') and '/' not in p[len(prefix):]}
        require(local[scope] and all(NAME.fullmatch(n) for n in local[scope]), 'Missing or invalid migration manifest')
    require(isinstance(obs.get('databases'), list) and obs['databases'], 'Missing database observations')
    seen, tenants, databases = set(), set(), {}
    for row in obs['databases']:
        require(isinstance(row, dict), 'Invalid database observation')
        db, tenant = row.get('database'), row.get('tenant_uuid')
        require(isinstance(db, str) and re.fullmatch(r'aydra|boutique_[A-Za-z0-9_-]{1,55}', db), 'Invalid database name')
        require(db.lower() not in seen, 'Duplicate database')
        seen.add(db.lower())
        scope = 'central' if db == 'aydra' else 'tenant'
        if scope == 'central':
            require(tenant is None and row.get('schema_version') is None, 'Invalid central identity')
        else:
            require(isinstance(tenant, str) and UUID.fullmatch(tenant) and tenant.lower() not in tenants, 'Invalid tenant identity')
            tenants.add(tenant.lower())
        applied = row.get('applied')
        require(isinstance(applied, list) and all(isinstance(n, str) and NAME.fullmatch(n) for n in applied), 'Invalid applied migration list')
        require(len(applied) == len(set(applied)), 'Duplicate migration')
        require(set(applied) <= set(local[scope]), 'Applied migration unknown in sources')
        version = row.get('schema_version')
        if scope == 'tenant':
            require(version in local[scope] and applied and version == max(applied), 'Tenant schema version mismatch')
            require(all(n in applied for n in local[scope] if n <= version), 'Tenant migration gap')
        databases[db] = {'tenant_uuid': tenant, 'schema_version': version,
            'applied': {n: {'current_source_sha256': local[scope][n], 'evidence': 'sql_row_observed_current_source_only'} for n in sorted(applied)},
            'pending': sorted(set(local[scope]) - set(applied))}
    require('aydra' in databases, 'Central database missing')
    return {'version': 1, 'kind': 'dev_data_state_snapshot', 'mode': 'dev',
            'recorded_at_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
            'server_uuid': obs['server_uuid'].lower(), 'data_fingerprint': digest,
            'application_proof': False, 'execution_authorized': False,
            'databases': databases, 'sources': dict(sources),
            'seeder_execution_history': 'unknown_not_observed'}


def compare_snapshots(current, previous):
    # A snapshot is an observation, never an attestation of executed source bytes.
    def checked(s):
        require(isinstance(s, dict) and s.get('kind') == 'dev_data_state_snapshot', 'Invalid snapshot kind')
        require(s.get('application_proof') is False and s.get('execution_authorized') is False, 'Invalid snapshot evidence')
        require(isinstance(s.get('recorded_at_utc'), str), 'Missing snapshot date')
        date = datetime.datetime.fromisoformat(s['recorded_at_utc'])
        require(date.tzinfo is not None, 'Snapshot date must be timezone-aware')
        require(isinstance(s.get('sources'), dict) and isinstance(s.get('databases'), dict), 'Invalid snapshot maps')
        obs = {'version': s.get('version'), 'mode': s.get('mode'), 'server_uuid': s.get('server_uuid'), 'data_fingerprint': s.get('data_fingerprint'), 'databases': []}
        for db, row in s['databases'].items():
            require(isinstance(row, dict) and isinstance(row.get('applied'), dict), 'Invalid database map')
            obs['databases'].append({'database': db, 'tenant_uuid': row.get('tenant_uuid'), 'schema_version': row.get('schema_version'), 'applied': list(row['applied'])})
        rebuilt = snapshot(obs, list(s['sources'].items()))
        rebuilt['recorded_at_utc'] = s['recorded_at_utc']
        expected = dict(s)
        if 'free_plan_ready' in expected:
            require(type(expected['free_plan_ready']) is bool, 'Invalid free plan observation')
            del expected['free_plan_ready']
        require(rebuilt == expected, 'Snapshot content inconsistent')
        return date
    checked(current)
    blockers = set()
    for old in previous:
        checked(old)
        require(old['server_uuid'] == current['server_uuid'], 'Snapshot belongs to a different MySQL server')
        for db, row in old['databases'].items():
            now = current['databases'].get(db)
            if now is None or now['tenant_uuid'] != row['tenant_uuid']:
                blockers.add(db + ':database_identity_changed')
                continue
            for name, entry in row['applied'].items():
                if name not in now['applied']:
                    blockers.add(db + ':applied_row_disappeared:' + name)
                elif now['applied'][name]['current_source_sha256'] != entry['current_source_sha256']:
                    blockers.add(db + ':observed_applied_source_changed:' + name)
    before = max(previous, key=lambda s: datetime.datetime.fromisoformat(s['recorded_at_utc']))['sources'] if previous else {}
    after = current['sources']
    return {'version': 1, 'kind': 'dev_snapshot_comparison', 'application_proof': False,
            'execution_authorized': False, 'snapshot_count': len(previous),
            'server_uuid': current['server_uuid'], 'data_fingerprint': current['data_fingerprint'],
            'blockers': sorted(blockers), 'new': sorted(set(after) - set(before)) if previous else [],
            'removed': sorted(set(before) - set(after)),
            'modified': sorted(p for p in set(before) & set(after) if before[p] != after[p])}

def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--repo', required=True, type=Path)
    p.add_argument('--compare', action='store_true')
    p.add_argument('--snapshot', action='append', type=Path, default=[])
    args = p.parse_args()
    obs = json.load(sys.stdin, object_pairs_hook=unique)
    current = snapshot(obs, fingerprint(args.repo.resolve(strict=True)))
    if args.compare:
        previous = [json.loads(path.read_text(encoding='utf-8-sig'), object_pairs_hook=unique) for path in args.snapshot]
        report = compare_snapshots(current, previous)
    else:
        require(not args.snapshot, '--snapshot requires --compare')
        report = current
    print(json.dumps(report, ensure_ascii=True, separators=(',', ':')))

if __name__ == '__main__':
    main()
