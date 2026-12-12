"""A9 read-only startup source and history checks. Never authorizes DB writes."""
import argparse
import hashlib
import json
import sys
import unittest
from pathlib import Path
from unittest.mock import patch
from AydraSyncDev import fingerprint, source_manifest
from AydraSeederAudit import audit
from AydraSeederPlan import plan, pending_plan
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
    data = [fingerprint(repo), hot, candidates]
    return hashlib.sha256(json.dumps(data, ensure_ascii=True, sort_keys=True,
                                     separators=(',', ':')).encode('ascii')).hexdigest()


def check_incident(root):
    for name in ('dev-sync-incomplete.json', 'a6-prepare-incomplete.json',
                 'a6-maintenance-incomplete.json'):
        p = root / name
        require(not p.exists() and not p.is_symlink(), 'Unresolved incident: ' + name)
    state = inspect(root)
    require(state['state'] == 'no_active_maintenance_marker' and not state['orphan_runs'],
            'Unresolved maintenance journal; run recover-maintenance')


def ready(repo, root, server):
    check_incident(root)
    value = inputs(repo)
    selection = pending_plan(plan(repo), root / 'dev', server)
    require(not selection['selected'], 'Seeders still pending; startup refused')
    require(inputs(repo) == value, 'Sources changed during startup verification')
    return value


class Tests(unittest.TestCase):
    def setUp(self):
        self.repo = Path('repo'); self.root = Path('root')
        self.audit = self.mock('audit', {'seeders':[{'path':'A.php','source_status':'matches_audited_source'}]})
        self.plan = self.mock('plan', {'selected':[{'name':'A','signature':'x'}]})
        self.build = self.mock('fingerprint', [('config/a','x')])
        self.hot = self.mock('source_manifest', {'app/A.php':((1,2,3),'y')})
        self.incident = self.mock('inspect', {'state':'no_active_maintenance_marker','orphan_runs':[]})
        self.pending = self.mock('pending_plan', {'selected':[]})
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
    def test_drift(self):
        self.hot.side_effect=[{}, {'app/A.php':((1,2,3),'z')}]; self.assertRaises(ValueError,ready,self.repo,self.root,'server')
    def test_marker(self):
        import tempfile
        with tempfile.TemporaryDirectory() as d:
            root=Path(d); (root/'a6-maintenance-incomplete.json').touch(); self.assertRaises(ValueError,check_incident,root)


def main():
    p=argparse.ArgumentParser(description=__doc__); p.add_argument('--repo',type=Path); p.add_argument('--root',type=Path); p.add_argument('--server'); p.add_argument('--check-snapshot',action='store_true'); p.add_argument('--self-test',action='store_true'); a=p.parse_args()
    if a.self_test: return 0 if unittest.TextTestRunner(verbosity=2).run(unittest.defaultTestLoader.loadTestsFromTestCase(Tests)).wasSuccessful() else 1
    require(a.repo is not None,'Repository required'); repo=a.repo.resolve(strict=True)
    require(not a.server or a.root is not None,'Server requires history root')
    if a.check_snapshot:
        require(a.server and a.root, 'Snapshot check requires root and server')
        from AydraMaintenanceHistory import check_prior
        from AydraSeederPlan import read_record
        snap = json.load(sys.stdin)
        require(snap['server_uuid'] == a.server and snap['kind'] == 'dev_data_state_snapshot', 'Invalid startup snapshot')
        check_prior({'snapshot': snap}, read_record(a.root / 'dev' / 'migration-history.json'))
    if a.server: print(ready(repo,a.root.absolute(),a.server))
    else:
        if a.root: check_incident(a.root.absolute())
        print(inputs(repo))
    return 0

if __name__=='__main__':
    try: sys.exit(main())
    except Exception as e:
        print('A9 refused: '+str(e),file=sys.stderr); sys.exit(2)
