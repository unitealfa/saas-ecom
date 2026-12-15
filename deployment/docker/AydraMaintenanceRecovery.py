"""Read-only DEV maintenance incident inspection. Never authorizes a restart or clears a marker."""
import argparse
import json
import re
import sys
import tempfile
import unittest
from pathlib import Path
from AydraSeederPlan import read_record, file_bytes, digest, require, validate_receipt, free_plan_evidence, free_record
from AydraSeederAudit import check_path
from AydraBackupHistory import inspect_backup, BACKUP_NAME

RUN = re.compile(r'[0-9a-f]{32}')
UUID = re.compile(r'[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}')
SHA = re.compile(r'[0-9a-f]{64}')

def exists(p):
    return p.exists() or p.is_symlink()

def inspect_run(dev, run, marker=None):
    require(isinstance(run,str) and RUN.fullmatch(run), 'Invalid run identity')
    check_path(dev)
    prefix = dev / ('maintenance-' + run)
    def path(suffix): return Path(str(prefix) + '-' + suffix)
    intent = read_record(path('started.json'))
    require(intent.get('version') == 1 and intent.get('kind') == 'a6_live_intent' and intent.get('mode') == 'dev' and intent.get('run_id') == run, 'Invalid intent')
    if marker is not None: require(marker == intent, 'Marker differs from started journal')
    server = intent['server_uuid']
    require(UUID.fullmatch(server), 'Invalid server identity')
    require(re.fullmatch(r'sha256:[0-9a-f]{64}', intent['candidate_image']) and SHA.fullmatch(intent['runner_sha256']), 'Invalid image/runner identity')
    plan_path = path('plan.json')
    p = read_record(plan_path)
    require(p.get('version') == 1 and p.get('kind') == 'a6_maintenance_plan' and p.get('run_id') == run and p['snapshot']['server_uuid'] == server, 'Invalid maintenance plan')
    require(digest(file_bytes(plan_path)) == intent['plan_sha256'].lower(), 'Plan hash mismatch')
    require(digest(file_bytes(path('runner.php'))) == intent['runner_sha256'], 'Runner hash mismatch')
    require(BACKUP_NAME.fullmatch(p['backup']), 'Invalid backup name')
    backup = dev / p['backup']
    require(Path(intent['backup']).absolute() == backup.absolute(), 'Intent backup mismatch')
    require(digest(file_bytes(backup/'backup-manifest.json')) == p['backup_manifest_sha256'].lower(), 'Backup manifest link mismatch')
    captured = inspect_backup(backup) is not None
    clone = read_record(path('clone.json'))
    require(clone.get('version') == 1 and clone.get('kind') == 'a6_clone_result' and clone['candidate_image'] == intent['candidate_image'] and clone['runner_sha256'] == intent['runner_sha256'] and clone['plan_sha256'].lower() == intent['plan_sha256'].lower(), 'Clone identity mismatch')
    c = clone['result']
    require(c.get('version') == 1 and c.get('kind') == 'a6_maintenance_result' and c.get('run_id') == run and c.get('target') == 'clone' and c.get('status') == 'verified' and c.get('server_uuid') == server and c['central_applied'] == p['snapshot']['databases']['aydra']['pending'], 'Clone result invalid')
    done_path = path('completed.json')
    status = 'live_outcome_unknown'
    receipts = 0
    if exists(done_path):
        done = read_record(done_path)
        result = done['result']
        require(done.get('version') == 1 and done.get('kind') == 'a6_live_completed' and done['intent'] == intent, 'Completion identity mismatch')
        require(result.get('version') == 1 and result.get('kind') == 'a6_maintenance_result' and result.get('run_id') == run and result.get('target') == 'dev' and result.get('status') == 'verified' and result.get('server_uuid') == server and result['central_applied'] == c['central_applied'], 'Invalid live completion')
        if p.get('seed_additive'):
            receipt = validate_receipt(dev, done_path, server)
            require(receipt is not None, 'Missing additive receipt')
            receipts = len(receipt[2])
        status = 'completion_recorded_database_recheck_required'
        if p.get('free_plan_upgrade') is True:
            free_receipt = dev / ('free-plan-'+run+'.json')
            if exists(free_receipt):
                require(free_record(free_receipt) == free_plan_evidence(dev, done_path, server), 'Free plan receipt mismatch')
            else:
                status = 'free_plan_receipt_missing_database_recheck_required'
    return {'state':status,'run_id':run,'server_uuid':server,'backup':p['backup'],'backup_history_present':captured,'additive_receipts':receipts,'marker_present':marker is not None,'database_verified':False,'execution_authorized':False,'marker_removal_authorized':False}

def inspect(root, run=None):
    root = Path(root).absolute(); check_path(root)
    dev = check_path(root/'dev')
    marker_path = root/'a6-maintenance-incomplete.json'
    if exists(marker_path):
        marker = read_record(marker_path)
        require(run is None or run == marker.get('run_id'),'Requested run differs from active incident')
        return inspect_run(dev,marker['run_id'],marker)
    if run is not None:
        return inspect_run(dev,run)
    orphans=[]
    for p in sorted(dev.glob('maintenance-*-started.json')):
        run = p.name[len('maintenance-'):-len('-started.json')]
        require(RUN.fullmatch(run), 'Invalid started filename')
        if not exists(dev/('maintenance-'+run+'-completed.json')): orphans.append(run)
    return {'state':'orphan_started_journal' if orphans else 'no_active_maintenance_marker','orphan_runs':orphans,'marker_present':False,'database_verified':False,'execution_authorized':False,'marker_removal_authorized':False}

class Tests(unittest.TestCase):
    def setUp(self):
        td=tempfile.TemporaryDirectory(); self.addCleanup(td.cleanup); self.root=Path(td.name); self.dev=self.root/'dev'; self.dev.mkdir(); self.run='a'*32; self.server='d2f0500f-f1a6-11f1-b246-ba9525548008'; self.backup=self.dev/'backup-20261212-145609-cad6b03c'; self.backup.mkdir(); self.manifest=self.backup/'backup-manifest.json'; self.write(self.manifest,{'schema':2,'mode':'dev','files':[]}); self.prefix=self.dev/('maintenance-'+self.run); self.marker=self.root/'a6-maintenance-incomplete.json'; self.plan={'version':1,'kind':'a6_maintenance_plan','run_id':self.run,'backup':self.backup.name,'backup_manifest_sha256':digest(self.manifest.read_bytes()),'snapshot':{'server_uuid':self.server,'databases':{'aydra':{'pending':[]}}}}; self.write(self.path('plan.json'),self.plan); self.path('runner.php').write_bytes(b'runner'); self.intent={'version':1,'kind':'a6_live_intent','mode':'dev','run_id':self.run,'server_uuid':self.server,'backup':str(self.backup),'plan_sha256':digest(self.path('plan.json').read_bytes()),'candidate_image':'sha256:'+'c'*64,'runner_sha256':digest(b'runner')}; self.write(self.path('started.json'),self.intent); self.clone={'version':1,'kind':'a6_clone_result',**{k:self.intent[k] for k in ('plan_sha256','candidate_image','runner_sha256')},'result':{'version':1,'kind':'a6_maintenance_result','run_id':self.run,'target':'clone','status':'verified','server_uuid':self.server,'central_applied':[]}}; self.write(self.path('clone.json'),self.clone)
    def path(self,s): return Path(str(self.prefix)+'-'+s)
    def write(self,p,obj): p.write_text(json.dumps(obj),encoding='utf-8')
    def mark(self): self.write(self.marker,self.intent)
    def done(self): self.write(self.path('completed.json'),{'version':1,'kind':'a6_live_completed','intent':self.intent,'result':dict(self.clone['result'],target='dev')})
    def test_orphan(self): self.assertEqual(inspect(self.root)['state'],'orphan_started_journal')
    def test_clean(self): self.done(); self.assertEqual(inspect(self.root)['state'],'no_active_maintenance_marker')
    def test_unknown(self): self.mark(); r=inspect(self.root); self.assertEqual(r['state'],'live_outcome_unknown'); self.assertFalse(r['marker_removal_authorized'])
    def test_completed(self): self.mark(); self.done(); r=inspect(self.root); self.assertEqual(r['state'],'completion_recorded_database_recheck_required'); self.assertFalse(r['database_verified'])
    def test_marker_mismatch(self): self.write(self.marker,dict(self.intent,backup='other')); self.assertRaises(ValueError,inspect,self.root)
    def test_plan_tamper(self): self.mark(); self.path('plan.json').write_text('{}'); self.assertRaises((ValueError,KeyError),inspect,self.root)
    def test_runner_tamper(self): self.mark(); self.path('runner.php').write_bytes(b'changed'); self.assertRaises(ValueError,inspect,self.root)
    def test_backup_tamper(self): self.mark(); self.manifest.write_text('{}'); self.assertRaises(ValueError,inspect,self.root)
    def test_no_writes(self): self.mark(); self.done(); before={p:p.read_bytes() for p in self.root.rglob('*') if p.is_file()}; inspect(self.root); self.assertEqual(before,{p:p.read_bytes() for p in self.root.rglob('*') if p.is_file()})

def main():
    p=argparse.ArgumentParser(description=__doc__); p.add_argument('--root',type=Path); p.add_argument('--run'); p.add_argument('--self-test',action='store_true'); a=p.parse_args()
    if a.self_test: return 0 if unittest.TextTestRunner(verbosity=2).run(unittest.defaultTestLoader.loadTestsFromTestCase(Tests)).wasSuccessful() else 1
    require(a.root is not None,'Root required'); r=inspect(a.root,a.run); print(json.dumps(r,indent=2)); print('[PASS] A8_RECOVERY_INSPECTION_READ_ONLY'); return 0
if __name__=='__main__':
    try: sys.exit(main())
    except (OSError,ValueError,TypeError,KeyError,AttributeError) as e: print('Inspection refused: '+str(e),file=sys.stderr);sys.exit(2)
