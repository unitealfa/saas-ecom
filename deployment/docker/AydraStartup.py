"""A9 read-only startup source and history checks. Never authorizes DB writes."""
import argparse
import hashlib
import json
import math
import re
import sys
import unittest
from pathlib import Path
from unittest.mock import patch
from AydraSyncDev import fingerprint, source_manifest, safe_local
from AydraSeederAudit import audit
from AydraSeederPlan import plan, pending_plan, free_plan_qualification, scan_free_plan_receipts
from AydraMaintenanceRecovery import inspect


def require(condition, message):
    if not condition:
        raise ValueError(message)


def inputs(repo):
    report = audit(repo)
    bad = [r['path'] for r in report['seeders']
           if r['source_status'] != 'matches_audited_source']
    require(not bad, 'Seeder review required: ' + ', '.join(bad))
    candidates = plan(repo)
    hot = sorted((name, item[1]) for name, item in source_manifest(repo).items())
    data = [fingerprint(repo), hot, candidates, free_plan_qualification(repo)]
    return hashlib.sha256(json.dumps(data, ensure_ascii=True, sort_keys=True,
                                     separators=(',', ':')).encode('ascii')).hexdigest()


def sync_recovery_digest(root):
    path = safe_local(root, 'dev-sync-incomplete.json')
    require(path is not None and path.stat().st_size <= 65536, 'Invalid DEV marker file')
    raw = path.read_bytes()
    def unique(pairs):
        result = {}
        for key, value in pairs:
            require(key not in result, 'Duplicate marker key')
            result[key] = value
        return result
    marker = json.loads(raw.decode('utf-8-sig'), object_pairs_hook=unique)
    services = {'php-fpm', 'vite', 'scheduler', 'horizon', 'provisioning'}
    phases = {'initialisation', 'preparation', 'identite_conteneur', 'verification_chemins',
              'creation_archive', 'arret', 'copie_worker', 'verification_copie_worker',
              'copie', 'redemarrage', 'verification_workers', 'finalisation', 'reconstruction'}
    require(isinstance(marker, dict) and marker.get('mode') == 'dev'
            and type(marker.get('pid')) is int and marker['pid'] > 0
            and type(marker.get('started_at')) in (int, float) and math.isfinite(marker['started_at']) and marker['started_at'] > 0
            and isinstance(marker.get('batch_id'), str) and re.fullmatch('[0-9a-f]{32}', marker['batch_id'])
            and isinstance(marker.get('phase'), str) and marker['phase'] in phases
            and isinstance(marker.get('services'), list)
            and all(isinstance(s, str) and s in services for s in marker['services'])
            and len(set(marker['services'])) == len(marker['services']), 'Invalid DEV sync marker')
    archive = root / ('dev-sync-recovered-' + marker['batch_id'] + '.json')
    require(not archive.exists() and not archive.is_symlink(), 'Existing recovery archive')
    return hashlib.sha256(raw).hexdigest()


def check_incident(root, recovery_sha=None):
    for name in ('dev-sync-incomplete.json', 'a6-prepare-incomplete.json',
                 'a6-maintenance-incomplete.json'):
        p = root / name
        if name == 'dev-sync-incomplete.json' and recovery_sha is not None:
            require(re.fullmatch('[0-9a-f]{64}', recovery_sha) and sync_recovery_digest(root) == recovery_sha,
                    'DEV recovery marker changed')
        else:
            require(not p.exists() and not p.is_symlink(), 'Unresolved incident: ' + name)
    state = inspect(root)
    require(state['state'] == 'no_active_maintenance_marker' and not state['orphan_runs'],
            'Unresolved maintenance journal; run recover-maintenance')


def ready(repo, root, server, recovery_sha=None):
    check_incident(root, recovery_sha)
    value = inputs(repo)
    selection = pending_plan(plan(repo), root / 'dev', server)
    require(not selection['selected'], 'Seeders still pending; startup refused')
    scan_free_plan_receipts(root / 'dev', server, free_plan_qualification(repo))
    require(inputs(repo) == value, 'Sources changed during startup verification')
    check_incident(root, recovery_sha)
    return value


def verify_demo_inputs(repo, root):
    # Only read source hashes from the existing, identified DEV containers.
    from AydraSyncDev import inspect_service, remote_paths, check_remote_extras, hashes, worker_path, docker
    from AydraSeederAudit import file_bytes
    check_incident(root)
    before = inputs(repo)
    local = source_manifest(repo)
    require(bool(local), 'Empty DEV source manifest')
    rel = 'database/seeders/Central/LocalStorefrontDemoSeeder.php'
    expected = hashlib.sha256(file_bytes(repo / rel)).hexdigest()
    for service in ('php-fpm', 'provisioning', 'horizon', 'scheduler'):
        cid, image = inspect_service(service)
        check_remote_extras(service, remote_paths(cid), local)
        required = sorted(p for p in local if service == 'php-fpm' or worker_path(p))
        observed = hashes(cid, required)
        require(all(observed.get(p) == local[p][1] for p in required), 'DEV source drift: ' + service)
        if service == 'provisioning':
            value = docker('exec', '--user', '82:82', cid, 'sha256sum', '/app/' + rel).decode('ascii').split()
            require(len(value) == 2 and value[0] == expected, 'DEV demo seeder hash mismatch')
        require(inspect_service(service, cid) == (cid, image), 'DEV container changed')
    require(inputs(repo) == before, 'Sources changed during DEV demo preflight')
    check_incident(root)
    return before


class Tests(unittest.TestCase):
    def setUp(self):
        self.repo = Path('repo'); self.root = Path('root')
        self.audit = self.mock('audit', {'seeders':[{'path':'A.php','source_status':'matches_audited_source'}]})
        self.plan = self.mock('plan', {'selected':[{'name':'A','signature':'x'}]})
        self.build = self.mock('fingerprint', [('config/a','x')])
        self.hot = self.mock('source_manifest', {'app/A.php':((1,2,3),'y')})
        self.incident = self.mock('inspect', {'state':'no_active_maintenance_marker','orphan_runs':[]})
        self.pending = self.mock('pending_plan', {'selected':[]})
        self.free = self.mock('free_plan_qualification', {'signature':'f'*64})
        self.free_history = self.mock('scan_free_plan_receipts', {'status':'matching'})
    def mock(self,name,result):
        p=patch(__name__+'.'+name,return_value=result); self.addCleanup(p.stop); return p.start()
    def test_stable(self): self.assertEqual(inputs(self.repo),inputs(self.repo))
    def test_hot_changes(self):
        before=inputs(self.repo); self.hot.return_value={'app/A.php':((1,2,3),'z')}; self.assertNotEqual(before,inputs(self.repo))
    def test_build_changes(self):
        before=inputs(self.repo); self.build.return_value=[('config/a','z')]; self.assertNotEqual(before,inputs(self.repo))
    def test_dependency_signature(self):
        before=inputs(self.repo); self.plan.return_value={'selected':[{'name':'A','signature':'z'}]}; self.assertNotEqual(before,inputs(self.repo))
    def test_unreviewed(self):
        for status in ('new_unreviewed','modified_since_audit','removed_since_audit'):
            self.audit.return_value={'seeders':[{'path':'new.php','source_status':status}]}; self.assertRaises(ValueError,inputs,self.repo)
    def test_orphan(self):
        self.incident.return_value={'state':'orphan_started_journal','orphan_runs':['a']}; self.assertRaises(ValueError,check_incident,self.root)
    def test_ready(self): self.assertEqual(ready(self.repo,self.root,'server'),inputs(self.repo))
    def test_pending(self):
        self.pending.return_value={'selected':[{'name':'A'}]}; self.assertRaises(ValueError,ready,self.repo,self.root,'server')
    def test_free_plan_incident_refuses_startup(self):
        self.free_history.side_effect=ValueError('incomplete free plan'); self.assertRaises(ValueError,ready,self.repo,self.root,'server')
    def test_drift(self):
        self.hot.side_effect=[{}, {'app/A.php':((1,2,3),'z')}]; self.assertRaises(ValueError,ready,self.repo,self.root,'server')
    def test_marker(self):
        import tempfile
        with tempfile.TemporaryDirectory() as d:
            root=Path(d); (root/'a6-maintenance-incomplete.json').touch(); self.assertRaises(ValueError,check_incident,root)


    def test_exact_sync_recovery_marker_only(self):
        import tempfile
        with tempfile.TemporaryDirectory() as d:
            root = Path(d)
            marker = root / 'dev-sync-incomplete.json'
            marker.write_text(json.dumps({'mode':'dev','pid':1,'started_at':1,'batch_id':'a'*32,'phase':'preparation','services':[]}))
            digest = sync_recovery_digest(root)
            self.assertRaises(ValueError, check_incident, root)
            check_incident(root, digest)
            marker.write_text(marker.read_text()+' ')
            self.assertRaises(ValueError, check_incident, root, digest)
            marker.write_text('{"mode":"stable"}')
            self.assertRaises(ValueError, sync_recovery_digest, root)

    def test_sync_recovery_does_not_bypass_maintenance(self):
        import tempfile
        with tempfile.TemporaryDirectory() as d:
            root = Path(d)
            (root/'dev-sync-incomplete.json').write_text(json.dumps({'mode':'dev','pid':1,'started_at':1,'batch_id':'a'*32,'phase':'copie','services':['php-fpm']}))
            digest = sync_recovery_digest(root)
            (root/'a6-maintenance-incomplete.json').touch()
            self.assertRaises(ValueError, check_incident, root, digest)


def main():
    p=argparse.ArgumentParser(description=__doc__); p.add_argument('--repo',type=Path); p.add_argument('--root',type=Path); p.add_argument('--server'); p.add_argument('--check-snapshot',action='store_true'); p.add_argument('--self-test',action='store_true'); p.add_argument('--sync-recovery-sha'); p.add_argument('--inspect-sync-marker',action='store_true'); p.add_argument('--verify-demo-inputs',action='store_true'); a=p.parse_args()
    if a.self_test: return 0 if unittest.TextTestRunner(verbosity=2).run(unittest.defaultTestLoader.loadTestsFromTestCase(Tests)).wasSuccessful() else 1
    if a.inspect_sync_marker:
        require(a.root is not None and not a.server and not a.sync_recovery_sha, 'Invalid marker inspection')
        digest = sync_recovery_digest(a.root.absolute())
        check_incident(a.root.absolute(), digest)
        print(digest); return 0
    require(a.repo is not None,'Repository required'); repo=a.repo.resolve(strict=True)
    require(not a.sync_recovery_sha or a.root is not None, 'Recovery requires root')
    require(not a.server or a.root is not None,'Server requires history root')
    if a.verify_demo_inputs:
        require(a.root is not None and not a.server and not a.sync_recovery_sha and not a.check_snapshot, 'Invalid demo preflight arguments')
        print(verify_demo_inputs(repo, a.root.absolute())); return 0
    if a.check_snapshot:
        require(a.server and a.root, 'Snapshot check requires root and server')
        from AydraMaintenanceHistory import check_prior
        from AydraSeederPlan import read_record
        snap = json.load(sys.stdin)
        require(snap['server_uuid'] == a.server and snap['kind'] == 'dev_data_state_snapshot', 'Invalid startup snapshot')
        check_prior({'snapshot': snap}, read_record(a.root / 'dev' / 'migration-history.json'))
    if a.server: print(ready(repo,a.root.absolute(),a.server,a.sync_recovery_sha))
    else:
        if a.root: check_incident(a.root.absolute(),a.sync_recovery_sha)
        print(inputs(repo))
    return 0

if __name__=='__main__':
    try: sys.exit(main())
    except Exception as e:
        print('A9 refused: '+str(e),file=sys.stderr); sys.exit(2)
