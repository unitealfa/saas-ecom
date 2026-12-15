"""Read-only DEV migration history comparison. Never runs SQL or writes history."""
from __future__ import annotations

import argparse
import hashlib
import json
import re
import stat
from pathlib import Path


class HistoryError(ValueError):
    pass


def require(condition, message):
    if not condition:
        raise HistoryError(message)


def identifier(value, pattern, message):
    require(isinstance(value, str) and re.fullmatch(pattern, value) is not None, message)
    return value


DB = r'[A-Za-z0-9_-]{1,64}'
UUID = r'[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}'
MIGRATION = r'[A-Za-z0-9_]{1,255}'
SHA = r'[0-9a-f]{64}'


def mapping(value):
    # PHP encodes an empty associative array as [].
    if value == []:
        return {}
    require(isinstance(value, dict), 'Invalid migration map')
    return value


def hashes(value):
    result = mapping(value)
    for name, digest in result.items():
        identifier(name, MIGRATION, 'Invalid migration name')
        identifier(digest, SHA, 'Invalid SHA-256')
    return result


def names(value):
    require(isinstance(value, list), 'Invalid migration list')
    for name in value:
        identifier(name, MIGRATION, 'Invalid migration name')
    require(len(value) == len(set(value)), 'Duplicate migration')
    return set(value)


def safe_path(path):
    for item in (path, *path.parents):
        info = item.lstat()
        require(not stat.S_ISLNK(info.st_mode) and not
                getattr(info, 'st_file_attributes', 0) & 0x400,
                'Links and reparse points are forbidden')
    return path


def local_manifest(repo):
    repo = Path(repo).absolute()
    require(safe_path(repo / 'aydra.ps1').is_file(), 'Invalid project root')
    result = {}
    for scope in ('central', 'tenant'):
        folder = safe_path(repo / 'database' / 'migrations' / scope)
        require(folder.is_dir(), 'Missing migration directory')
        result[scope] = hashes({p.stem: hashlib.sha256(safe_path(p).read_bytes()).hexdigest()
                                for p in sorted(folder.glob('*.php')) if safe_path(p).is_file()})
        require(bool(result[scope]), 'Empty migration directory')
    return result


def load_json(path):
    def unique(pairs):
        result = {}
        for key, value in pairs:
            require(key not in result, 'Duplicate JSON key')
            result[key] = value
        return result
    return json.loads(safe_path(Path(path).absolute()).read_text(encoding='utf-8-sig'),
                      object_pairs_hook=unique)


def compare(inventory, local, expected_server_uuid, history=None):
    """Compare snapshots only. Historical records must come from a trusted caller.

    Format v1: {version:1, mode:'dev', server_uuid:..., databases:{db:{tenant_uuid:null|uuid,
    migrations:{name:{sha256:..., evidence:'observed_application'}}}}}.
    An empty or missing registry provides no historical evidence. Never self-enroll.
    """
    server = identifier(expected_server_uuid, UUID, 'Missing independent DEV server identity').lower()
    require(isinstance(inventory, dict) and inventory.get('version') == 1 and
            inventory.get('source') == 'code_present_dans_image' and
            inventory.get('hashes_are_application_proof') is False and
            inventory.get('orphan_visibility') == 'visible_schemas_only', 'Unsupported inventory')
    require(identifier(inventory.get('server_uuid'), UUID, 'Invalid inventory server identity').lower() == server,
            'Inventory is not from the expected DEV MySQL server')
    require(isinstance(local, dict) and set(local) == {'central', 'tenant'}, 'Invalid local manifest')
    local = {key: hashes(value) for key, value in local.items()}
    require(all(local.values()), 'Empty local manifest')
    records = {}
    if history is not None:
        require(isinstance(history, dict) and history.get('version') == 1 and history.get('mode') == 'dev',
                'Unsupported DEV registry')
        require(identifier(history.get('server_uuid'), UUID, 'Invalid registry identity').lower() == server,
                'Registry is bound to another server')
        records = mapping(history.get('databases'))
        for db, record in records.items():
            identifier(db, DB, 'Invalid registry database')
            require(isinstance(record, dict) and 'tenant_uuid' in record, 'Invalid registry record')
            if record['tenant_uuid'] is not None:
                identifier(record['tenant_uuid'], UUID, 'Invalid registry tenant')
            for name, proof in mapping(record.get('migrations')).items():
                identifier(name, MIGRATION, 'Invalid registry migration')
                require(isinstance(proof, dict) and proof.get('evidence') == 'observed_application',
                        'Unverified history record')
                identifier(proof.get('sha256'), SHA, 'Invalid registry hash')
    require(isinstance(inventory.get('central'), dict) and isinstance(inventory.get('tenants'), list),
            'Invalid database inventory')
    require(isinstance(inventory.get('orphans'), list), 'Invalid orphan inventory')
    orphans = [identifier(db, DB, 'Invalid orphan identity') for db in inventory['orphans']]
    blockers = ['orphan_database:' + db for db in orphans]
    seen, seen_tenants, output = set(), set(), []
    for scope, entry in [('central', inventory['central'])] + [('tenant', t) for t in inventory['tenants']]:
        require(isinstance(entry, dict), 'Invalid database entry')
        db = identifier(entry.get('database'), DB, 'Invalid database identity')
        require(db.lower() not in seen and db not in orphans, 'Duplicate database identity')
        seen.add(db.lower())
        tenant = None
        if scope == 'tenant':
            tenant = identifier(entry.get('tenant_uuid'), UUID, 'Invalid tenant identity').lower()
            require(tenant not in seen_tenants, 'Duplicate tenant identity')
            seen_tenants.add(tenant)
            require(type(entry.get('exists')) is bool and type(entry.get('archived')) is bool and
                    type(entry.get('open_deployments')) is int and entry['open_deployments'] >= 0 and
                    isinstance(entry.get('divergences'), list) and
                    all(isinstance(x, str) for x in entry['divergences']), 'Invalid tenant state')
        record = records.get(db)
        if record is not None:
            require((record['tenant_uuid'].lower() if record['tenant_uuid'] is not None else None) == tenant,
                    'Registry tenant identity mismatch')
        proofs = mapping(record['migrations']) if record is not None else {}
        issues = list(entry.get('divergences', []))
        if scope == 'tenant' and entry['open_deployments']:
            issues.append('open_deployment')
        if scope == 'tenant' and not entry['exists']:
            issues.append('database_missing_or_not_visible')
        elif entry.get('applied') is None:
            issues.append('migration_table_missing_or_not_visible')
        item = {'database': db, 'tenant_uuid': tenant, 'migrations': {}, 'issues': issues,
                'image_differences': []}
        if scope == 'tenant':
            item['archived'] = entry['archived']
        if (scope != 'tenant' or entry['exists']) and entry.get('applied') is not None:
            applied = names(entry['applied'])
            image = hashes(entry.get('current_sha256'))
            require(names(entry.get('pending')) == set(image) - applied and
                    names(entry.get('unknown')) == applied - set(image), 'Inconsistent image inventory')
            current = local[scope]
            item['image_differences'] = sorted(n for n in set(image) | set(current) if image.get(n) != current.get(n))
            for name in sorted(set(current) | applied | set(proofs)):
                proof = proofs.get(name)
                if name not in applied:
                    status = 'history_without_applied_row' if proof else 'pending'
                elif name not in current:
                    status = 'applied_deleted' if proof else 'applied_unknown_file'
                elif proof is None:
                    status = 'historical_unverified'
                elif proof['sha256'] != current[name]:
                    status = 'applied_modified'
                else:
                    status = 'verified_against_registry'
                item['migrations'][name] = status
                if status not in ('pending', 'verified_against_registry'):
                    issues.append(status + ':' + name)
            if scope == 'tenant':
                version = entry.get('schema_version')
                if version not in current:
                    issues.append('schema_version_unknown')
                elif (set(n for n in current if n <= version) - applied):
                    issues.append('migration_gap_through_schema_version')
                if version in current and any(n > version for n in applied):
                    issues.append('applied_beyond_schema_version')
        blockers.extend(db + ':' + issue for issue in sorted(set(issues)))
        if item['image_differences']:
            blockers.append(db + ':image_sources_differ')
        output.append(item)
    for db in records:
        if not any(item['database'] == db for item in output):
            blockers.append('registry_database_not_in_inventory:' + db)
    return {'version': 1, 'mode': 'dev', 'server_uuid': server, 'databases': output,
            'blockers': sorted(set(blockers)), 'visibility_complete': False,
            'execution_authorized': False}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repo', required=True)
    parser.add_argument('--inventory', required=True)
    parser.add_argument('--expected-server-uuid', required=True)
    parser.add_argument('--history')
    args = parser.parse_args()
    try:
        result = compare(load_json(args.inventory), local_manifest(args.repo), args.expected_server_uuid,
                         load_json(args.history) if args.history else None)
    except (HistoryError, OSError, ValueError, TypeError, KeyError) as exc:
        parser.exit(2, 'Migration history comparison refused: ' + str(exc) + '\n')
    print(json.dumps(result, indent=2, ensure_ascii=True))
    return 1 if result['blockers'] else 0


if __name__ == '__main__':
    raise SystemExit(main())
