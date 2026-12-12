"""Aydra A6: source reference only, not proof of migration application.
Install under the existing operation and watcher locks, with DEV stopped.
Never connects to SQL, starts Docker, migrates, seeds, or authorizes execution.
"""
from __future__ import annotations
import argparse, datetime, hashlib, json, os, pathlib, re, stat, subprocess, sys, tempfile, unittest

BASE = 'AydraMigrationSourceBaseline.json'
MODULE = 'AydraMigrationSourceBaseline.py'
MARK = '        # A6_MIGRATION_SOURCE_BASELINE_V1'
ANCHOR = "        $mysql = Get-AydraPlanContainer 'mysql'"
GUARD = '        Assert-AydraIsolation -Environments $profiles -Inventory $inventory -HistoricalDirectory $HistoricalDirectory'
SEED_MARK = '        # A6_SEEDER_SOURCE_REVIEW_V1'
INSERT = r'''        # A6_MIGRATION_SOURCE_BASELINE_V1
        $sourcePython = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        $sourceModule = Join-Path $Repo 'deployment/docker/AydraMigrationSourceBaseline.py'
        $sourceResult = @(& $sourcePython.Source -B $sourceModule --check --repo $Repo)
        if ($LASTEXITCODE -notin @(0,1)) { throw 'Migration source baseline check failed.' }
        $sourceReport = ($sourceResult -join "`n") | ConvertFrom-Json -ErrorAction Stop
        if ($sourceReport.kind -cne 'migration_source_comparison' -or $sourceReport.execution_authorized -ne $false -or $sourceReport.application_proof -ne $false) { throw 'Invalid migration source baseline report.' }
        Write-Host '=== Migration source baseline (not application history) ==='
        foreach ($scope in @('central','tenant')) {
            $entry = $sourceReport.scopes.$scope
            Write-Host ('  {0}: {1} unchanged, {2} new, {3} modified, {4} removed' -f $scope,$entry.unchanged,@($entry.new).Count,@($entry.modified).Count,@($entry.removed).Count)
            foreach ($kind in @('new','modified','removed')) {
                foreach ($name in @($entry.$kind)) { Write-Host ('  SOURCE REVIEW: {0}: {1}: {2}' -f $scope,$kind,$name) -ForegroundColor Yellow }
            }
        }
        Write-Host 'Source baseline provides no proof of historical application; maintenance remains disabled.' -ForegroundColor Yellow
'''
SHA = re.compile(r'[0-9a-f]{64}\Z')
NAME = re.compile(r'[A-Za-z0-9_]{1,255}\Z')


def require(ok, msg):
    if not ok: raise ValueError(msg)


def safe(p):
    for q in (p,*p.parents):
        s=q.lstat()
        require(not stat.S_ISLNK(s.st_mode) and not getattr(s,'st_file_attributes',0)&0x400, 'Link/reparse point refused')
    return p


def regular(p):
    require(safe(p).is_file(), 'Expected regular file')
    return p


def digest(p): return hashlib.sha256(regular(p).read_bytes()).hexdigest()


def manifest(repo):
    regular(repo/'aydra.ps1')
    out={}
    for scope in ('central','tenant'):
        folder=safe(repo/'database/migrations'/scope)
        require(folder.is_dir(),'Missing migration folder')
        rows={}
        for p in sorted(folder.glob('*.php')):
            require(NAME.fullmatch(p.stem) and p.stem.lower() not in {k.lower() for k in rows},'Invalid or duplicate migration name')
            rows[p.stem]=digest(p)
        require(rows,'Empty migration folder')
        out[scope]=rows
    return out


def unique(pairs):
    out={}
    for k,v in pairs:
        require(k not in out,'Duplicate JSON key')
        out[k]=v
    return out


def read_json(p): return json.loads(regular(p).read_text(encoding='utf-8-sig'),object_pairs_hook=unique)


def snapshot(current):
    return {'version':1,'kind':'migration_source_baseline','created_at':datetime.datetime.now(datetime.timezone.utc).isoformat(), 'application_proof':False,'execution_authorized':False,'scopes':current}


def validate(base):
    require(isinstance(base,dict) and base.get('version')==1 and base.get('kind')=='migration_source_baseline' and base.get('application_proof') is False and base.get('execution_authorized') is False,'Invalid baseline')
    require(isinstance(base.get('created_at'),str),'Missing baseline date')
    datetime.datetime.fromisoformat(base['created_at'])
    scopes=base.get('scopes')
    require(isinstance(scopes,dict) and set(scopes)=={'central','tenant'},'Invalid scopes')
    for rows in scopes.values():
        require(isinstance(rows,dict) and rows,'Invalid migration map')
        require(len({k.lower() for k in rows})==len(rows),'Duplicate migration names')
        for k,v in rows.items(): require(NAME.fullmatch(k) and isinstance(v,str) and SHA.fullmatch(v),'Invalid migration digest')
    return scopes


def compare(base,current):
    prior=validate(base)
    out={}
    for scope in ('central','tenant'):
        a,b=prior[scope],current[scope]
        common=set(a)&set(b)
        out[scope]={'unchanged':sum(a[k]==b[k] for k in common),'new':sorted(set(b)-set(a)), 'modified':sorted(k for k in common if a[k]!=b[k]),'removed':sorted(set(a)-set(b))}
    return {'version':1,'kind':'migration_source_comparison','baseline_created_at':base['created_at'],'application_proof':False,'execution_authorized':False,'scopes':out,'changes_detected':any(v[k] for v in out.values() for k in ('new','modified','removed'))}


def patch(raw):
    bom=raw.startswith(b'\xef\xbb\xbf'); text=raw.decode('utf-8-sig'); nl='\r\n' if '\r\n' in text else '\n'
    require('\r' not in text.replace('\r\n','') and not (nl=='\r\n' and '\n' in text.replace('\r\n','')),'Mixed newlines')
    require(all(text.count(x)==1 for x in (GUARD,SEED_MARK,ANCHOR)) and text.index(GUARD)<text.index(SEED_MARK)<text.index(ANCHOR),'Unexpected plan integration point')
    block=INSERT.replace('\n',nl)
    if MARK in text:
        require(text.count(MARK)==1 and text.count(block+ANCHOR)==1,'Existing integration differs')
        return raw
    return (b'\xef\xbb\xbf' if bom else b'')+text.replace(ANCHOR,block+ANCHOR,1).encode('utf-8')


def new_file(p,data):
    with p.open('xb') as f: f.write(data); f.flush(); os.fsync(f.fileno())


def atomic(p,data):
    fd,name=tempfile.mkstemp(prefix='.a6-source-',suffix='.tmp',dir=p.parent)
    try:
        with os.fdopen(fd,'wb') as f: f.write(data); f.flush(); os.fsync(f.fileno())
        os.replace(name,p)
    finally:
        if os.path.exists(name): os.unlink(name)


def install(repo):
    require(os.name=='nt','Install requires Windows')
    folder=safe(repo/'deployment/docker'); plan=regular(folder/'AydraDevPlan.ps1'); module=folder/MODULE; base=folder/BASE
    raw=plan.read_bytes(); patched=patch(raw); payload=regular(pathlib.Path(__file__).absolute()).read_bytes()
    if os.path.lexists(module) or os.path.lexists(base) or MARK.encode() in raw:
        require(os.path.lexists(module) and os.path.lexists(base) and regular(module).read_bytes()==payload and patched==raw,'Partial or different installation; refusing overwrite')
        validate(read_json(base)); print('Already installed; baseline retained.'); return
    running=subprocess.run(['docker','ps','-q','--filter','label=com.docker.compose.project=aydra-dev'],check=True,capture_output=True,text=True)
    require(not running.stdout.strip(),'DEV must be stopped')
    current=manifest(repo); data=(json.dumps(snapshot(current),indent=2,sort_keys=True)+'\n').encode()
    backup=pathlib.Path(tempfile.mkdtemp(prefix='aydra-a6-migration-source-')); new_file(backup/'AydraDevPlan.ps1.bak',raw); new_file(backup/'candidate.ps1',patched)
    print('Source backup:',backup,flush=True)
    env=dict(os.environ,AYDRA_PARSE_FILE=str(backup/'candidate.ps1'))
    subprocess.run(['powershell.exe','-NoProfile','-NonInteractive','-Command',r'$t=$null;$e=$null;$null=[System.Management.Automation.Language.Parser]::ParseFile($env:AYDRA_PARSE_FILE,[ref]$t,[ref]$e);if($e.Count){$e | Out-String | Write-Error;exit 1}'],env=env,check=True)
    require(manifest(repo)==current and plan.read_bytes()==raw and not os.path.lexists(module) and not os.path.lexists(base),'Sources changed during verification')
    created=[]
    try:
        new_file(module,payload); created.append((module,payload))
        new_file(base,data); created.append((base,data))
        atomic(plan,patched)
        require(plan.read_bytes()==patched and module.read_bytes()==payload and base.read_bytes()==data,'Final verification failed')
    except BaseException:
        if plan.read_bytes()==patched: atomic(plan,raw)
        for p,expected in reversed(created):
            if p.is_file() and p.read_bytes()==expected: p.unlink()
        raise
    print('Source baseline captured: central=%d tenant=%d'%(len(current['central']),len(current['tenant'])))
    print('[PASS] A6_MIGRATION_SOURCE_BASELINE_INSTALLED')


class Tests(unittest.TestCase):
    def setUp(self): self.a={'central':{'a':'a'*64},'tenant':{'b':'b'*64}}; self.b=snapshot(self.a)
    def test_same_not_proof(self):
        r=compare(self.b,self.a); self.assertFalse(r['changes_detected']); self.assertFalse(r['application_proof']); self.assertFalse(r['execution_authorized'])
    def test_changes(self):
        r=compare(self.b,{'central':{'a':'b'*64,'x':'c'*64},'tenant':{'y':'a'*64}})
        self.assertEqual(r['scopes']['central']['modified'],['a']);self.assertEqual(r['scopes']['central']['new'],['x']);self.assertEqual(r['scopes']['tenant']['removed'],['b'])
    def test_fake_proof(self):
        self.b['application_proof']=True
        with self.assertRaises(ValueError): compare(self.b,self.a)
    def test_patch(self):
        raw=(GUARD+'\n'+SEED_MARK+'\n'+ANCHOR+'\n').encode(); new=patch(raw);self.assertEqual(patch(new),new);self.assertIn(MARK.encode(),new)
    def test_missing_guard(self):
        with self.assertRaises(ValueError): patch(ANCHOR.encode())
    def test_crlf_bom(self):
        raw=b'\xef\xbb\xbf'+(GUARD+'\r\n'+SEED_MARK+'\r\n'+ANCHOR+'\r\n').encode();new=patch(raw);self.assertTrue(new.startswith(b'\xef\xbb\xbf'));self.assertNotIn(b'\n',new.replace(b'\r\n',b''))
    def test_duplicate_json(self):
        with self.assertRaises(ValueError): json.loads('{"a":1,"a":2}',object_pairs_hook=unique)
    def test_manifest(self):
        with tempfile.TemporaryDirectory() as t:
            p=pathlib.Path(t);(p/'aydra.ps1').touch()
            for s in ('central','tenant'):
                d=p/'database/migrations'/s;d.mkdir(parents=True);(d/'m.php').write_bytes(b'abc')
            self.assertEqual(manifest(p)['tenant']['m'],hashlib.sha256(b'abc').hexdigest())


def main():
    parser=argparse.ArgumentParser(description=__doc__); actions=parser.add_mutually_exclusive_group(required=True)
    actions.add_argument('--self-test',action='store_true');actions.add_argument('--install',action='store_true');actions.add_argument('--check',action='store_true');parser.add_argument('--repo',type=pathlib.Path)
    a=parser.parse_args()
    if a.self_test: return 0 if unittest.TextTestRunner(verbosity=2).run(unittest.defaultTestLoader.loadTestsFromTestCase(Tests)).wasSuccessful() else 2
    if not a.repo: parser.error('--repo required')
    repo=a.repo.absolute()
    try:
        if a.install: install(repo); return 0
        r=compare(read_json(repo/'deployment/docker'/BASE),manifest(repo)); print(json.dumps(r,indent=2));return 1 if r['changes_detected'] else 0
    except (OSError,ValueError,TypeError,subprocess.CalledProcessError) as e: print('Source baseline refused:',e,file=sys.stderr);return 2

if __name__=='__main__': sys.exit(main())
