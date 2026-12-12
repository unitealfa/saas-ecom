"""Read-only restoration planning. No live history changes or execution authorization."""
import argparse, re, json, sys, tempfile, unittest
from pathlib import Path
from AydraSeederPlan import plan, pending_plan, read_record, digest, file_bytes, require
from AydraSeederAudit import check_path

BACKUP_NAME = re.compile(r'backup-[0-9]{8}-[0-9]{6}-[0-9a-f]{8}')
HISTORY_NAME = re.compile(r'(?:maintenance-[0-9a-f]{32}-(?:plan\.json|started\.json|completed\.json|clone\.json|runner\.php)|data-snapshot-[0-9]{8}-[0-9]{6}-[0-9a-f]{32}\.json|migration-history\.json|data-source-review\.txt)')

def inspect_backup(backup):
    backup = check_path(Path(backup).absolute())
    require(backup.is_dir() and BACKUP_NAME.fullmatch(backup.name), 'Invalid managed backup name')
    manifest=read_record(backup/'backup-manifest.json')
    require(manifest.get('schema')==2 and manifest.get('mode')=='dev', 'Expected DEV backup schema 2')
    require(isinstance(manifest.get('files'),list), 'Missing backup manifest files')
    entries={}
    for entry in manifest['files']:
        rel=entry['path'].replace('\\','/')
        require(rel and not rel.startswith('/') and ':' not in rel and all(p not in ('','.','..') for p in rel.split('/')), 'Unsafe manifest path')
        require(rel.casefold() not in entries, 'Duplicate manifest path')
        entries[rel.casefold()]=(rel,entry)
    folder=backup/'maintenance-history'
    keys={k for k in entries if k.startswith('maintenance-history/')}
    if not keys and not folder.exists() and not folder.is_symlink():
        return None
    check_path(folder)
    require(folder.is_dir(), 'Missing backup history folder')
    actual={p.name for p in folder.iterdir()}
    expected={entries[k][0].split('/',1)[1] for k in keys}
    require(actual==expected and 'history-index.json' in actual,'Backup history inventory mismatch')
    for name in actual:
        require(name=='history-index.json' or HISTORY_NAME.fullmatch(name),'Unexpected backup history entry')
        raw=file_bytes(folder/name)
        rel='maintenance-history/'+name
        entry=entries[rel.casefold()][1]
        require(type(entry['bytes']) is int and entry['bytes']==len(raw) and entry['sha256'].lower()==digest(raw),'Backup history hash mismatch')
    index=read_record(folder/'history-index.json')
    require(index.get('version')==1 and index.get('kind')=='dev_backup_history' and index.get('backup')==backup.name and index.get('mode')=='dev','Backup history index identity mismatch')
    listed=index.get('files')
    require(isinstance(listed,list) and len(listed)==len(set(listed)) and set(listed)==actual-{'history-index.json'},'Backup history index inventory mismatch')
    for p in folder.glob('maintenance-*-started.json'):
        require(p.name.replace('-started.json','-completed.json') in actual,'Incomplete backed up journal')
    for p in folder.glob('maintenance-*-completed.json'):
        prefix=p.name[:-len('completed.json')]
        require(all(prefix+suffix in actual for suffix in ('started.json','plan.json','clone.json','runner.php')),'Incomplete backed up receipt')
    return folder

def recovery_plan(current, backup, server):
    require(re.fullmatch(r'[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}',server),'Invalid server UUID')
    history=inspect_backup(backup)
    if history is None:
        result=dict(current); result['already_executed']=[]
        result['history_evidence']='legacy_backup_no_captured_history'
    else:
        result=pending_plan(current,history,server)
        result['history_evidence']='captured_backup_receipts_only'
    result.update({'kind':'restore_review_only','execution_authorized':False,'live_history_modified':False,'database_verified':False,'backup':Path(backup).name})
    return result

class Tests(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.addCleanup(self.tmp.cleanup)
        self.backup=Path(self.tmp.name)/'backup-20261212-145609-cad6b03c';self.backup.mkdir()
        self.server='d2f0500f-f1a6-11f1-b246-ba9525548008'
        self.current={'selected':[{'name':'ProductQuotaFeatureSeeder','signature':'a'*64}],'unqualified':[]}
        self.write_manifest([])
    def write_manifest(self,files):
        entries=[]
        for p in files:
            raw=p.read_bytes();entries.append({'path':str(p.relative_to(self.backup)),'sha256':digest(raw),'bytes':len(raw)})
        (self.backup/'backup-manifest.json').write_text(json.dumps({'schema':2,'mode':'dev','files':entries}))
    def capture(self):
        f=self.backup/'maintenance-history';f.mkdir();p=f/'history-index.json';p.write_text(json.dumps({'version':1,'kind':'dev_backup_history','backup':self.backup.name,'mode':'dev','files':[]}));self.write_manifest([p]);return f,p
    def test_legacy(self):
        r=recovery_plan(self.current,self.backup,self.server);self.assertEqual(r['selected'],self.current['selected']);self.assertEqual(r['already_executed'],[]);self.assertFalse(r['execution_authorized'])
    def test_captured_empty(self):
        self.capture();r=recovery_plan(self.current,self.backup,self.server);self.assertEqual(r['history_evidence'],'captured_backup_receipts_only');self.assertEqual(r['selected'],self.current['selected'])
    def test_tampered_index(self):
        _,p=self.capture();p.write_text('{}');self.assertRaises(ValueError,inspect_backup,self.backup)
    def test_unlisted_file(self):
        f,_=self.capture();(f/'migration-history.json').write_text('{}');self.assertRaises(ValueError,inspect_backup,self.backup)
    def test_missing_index(self):
        _,p=self.capture();p.unlink();self.assertRaises(ValueError,inspect_backup,self.backup)
    def test_wrong_mode(self):
        (self.backup/'backup-manifest.json').write_text('{"schema":2,"mode":"stable","files":[]}');self.assertRaises(ValueError,inspect_backup,self.backup)
    def test_incomplete_journal(self):
        f,p=self.capture();s=f/('maintenance-'+'a'*32+'-started.json');s.write_text('{}');index=json.loads(p.read_text());index['files']=[s.name];p.write_text(json.dumps(index));self.write_manifest([s,p]);self.assertRaises(ValueError,inspect_backup,self.backup)
    def test_captured_receipt(self):
        from AydraSeederPlan import canonical
        f,indexpath=self.capture();run='c'*32;seed={'name':'ProductQuotaFeatureSeeder','sha256':'a'*64,'dependencies':{}};seed['signature']=digest(canonical(seed));self.current['selected']=[seed]
        def save(suffix,obj):
            path=f/('maintenance-'+run+'-'+suffix);path.write_text(json.dumps(obj));return path
        planfile=save('plan.json',{'version':1,'kind':'a6_maintenance_plan','run_id':run,'seed_country':False,'seed_additive':[seed],'snapshot':{'server_uuid':self.server,'databases':{'aydra':{'pending':[]}}}})
        runner=f/('maintenance-'+run+'-runner.php');runner.write_bytes(b'runner')
        intent={'kind':'a6_live_intent','mode':'dev','run_id':run,'server_uuid':self.server,'plan_sha256':digest(planfile.read_bytes()),'candidate_image':'sha256:'+'d'*64,'runner_sha256':digest(b'runner')};save('started.json',intent)
        def result(target,repeat):
            row={k:seed[k] for k in ('name','sha256','signature')};row.update(existing_rows_preserved=True,repeated=repeat,tables={'aydra.features':{'before':5,'after':6,'added':1}})
            return {'version':1,'kind':'a6_maintenance_result','run_id':run,'target':target,'status':'verified','server_uuid':self.server,'central_applied':[],'seed_additive':[row]}
        save('clone.json',{'version':1,'kind':'a6_clone_result','candidate_image':intent['candidate_image'],'runner_sha256':intent['runner_sha256'],'plan_sha256':intent['plan_sha256'],'result':result('clone',True)})
        save('completed.json',{'version':1,'kind':'a6_live_completed','intent':intent,'result':result('dev',False),'recorded_at':'2026-12-12T15:00:00+00:00'})
        index=json.loads(indexpath.read_text());index['files']=[p.name for p in f.iterdir() if p!=indexpath];indexpath.write_text(json.dumps(index));self.write_manifest(list(f.iterdir()))
        r=recovery_plan(self.current,self.backup,self.server);self.assertEqual(r['selected'],[]);self.assertEqual(len(r['already_executed']),1)
        # A different backup cannot borrow the receipt, even with same UUID.
        self.backup=self.backup.parent/'backup-20261212-140000-aaaaaaaa';self.backup.mkdir();self.write_manifest([])
        self.assertEqual(len(recovery_plan(self.current,self.backup,self.server)['selected']),1)
    def test_no_writes(self):
        self.capture();before={str(p):p.read_bytes() for p in self.backup.rglob('*') if p.is_file()};recovery_plan(self.current,self.backup,self.server);self.assertEqual(before,{str(p):p.read_bytes() for p in self.backup.rglob('*') if p.is_file()})

def main():
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('--self-test',action='store_true');p.add_argument('--repo',type=Path);p.add_argument('--backup',type=Path);p.add_argument('--server');a=p.parse_args()
    if a.self_test:
        return 0 if unittest.TextTestRunner(verbosity=2).run(unittest.defaultTestLoader.loadTestsFromTestCase(Tests)).wasSuccessful() else 1
    require(a.repo and a.backup and a.server,'Repo, backup and server required')
    r=recovery_plan(plan(a.repo.resolve(strict=True)),a.backup,a.server)
    print('Backup:',r['backup']);print('History:',r['history_evidence']);print('Seeders to requalify/replay:',len(r['selected']));print('Receipts captured:',len(r['already_executed']));print('No execution authorized. Verify restored database and migration ledger independently.');print('[PASS] A8_BACKUP_HISTORY_REVIEW')
    return 0
if __name__=='__main__':
    try: sys.exit(main())
    except (OSError,ValueError,KeyError,TypeError,AttributeError) as e: print('Recovery review refused: '+type(e).__name__+' / '+str(e),file=sys.stderr);sys.exit(2)
