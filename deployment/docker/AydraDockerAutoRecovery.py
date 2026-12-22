#!/usr/bin/env python3
"""AYDRA: bounded local Docker Desktop recovery before DEV data operations."""
import argparse
import contextlib
import ctypes
from ctypes import wintypes as W
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import time

HELPER = 'deployment/docker/AydraDockerAutoRecovery.py'
MARKERS = ('dev-sync-incomplete.json', 'a6-prepare-incomplete.json',
           'a6-maintenance-incomplete.json', 'stable-update-incomplete.json',
           'local-landing-dev-incomplete.json', 'local-landing-stable-incomplete.json')
ANCHOR = "    Assert-AydraEngine\n    $inventory=Get-AydraInventory\n"
REPLACEMENT = """    # AYDRA local Docker recovery v1: before any database operation.
    if ($Command -eq 'dev') {
        $dockerHealthPython = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        $dockerHealthScript = Join-Path $dockerDir 'AydraDockerAutoRecovery.py'
        & $dockerHealthPython.Source -B $dockerHealthScript --ensure --repo $PSScriptRoot | Out-Host
        $dockerHealthCode = $LASTEXITCODE
        if ($dockerHealthCode -notin @(0,10)) { throw 'Docker Desktop recovery refused or failed. No database maintenance started.' }
        try {
            Assert-AydraEngine
            $inventory=Get-AydraInventory
        } catch {
            # Retry only the read-only initial engine and inventory checks.
            # Never replay a Docker mutating command or an interrupted seeder.
            if ($dockerHealthCode -eq 10 -or $_.Exception.Message -notmatch '^Docker command (timed out|failed)') { throw }
            Write-Host 'DEV Docker preflight interrupted; rechecking the local engine once.' -ForegroundColor Yellow
            & $dockerHealthPython.Source -B $dockerHealthScript --ensure --repo $PSScriptRoot | Out-Host
            if ($LASTEXITCODE -notin @(0,10)) { throw 'Docker Desktop recovery failed. No database maintenance started.' }
            Assert-AydraEngine
            $inventory=Get-AydraInventory
        }
    } else {
        Assert-AydraEngine
        $inventory=Get-AydraInventory
    }
"""

def require(ok, message):
    if not ok:
        raise RuntimeError(message)

def sha(data):
    return hashlib.sha256(data).hexdigest()

def safe(root, path):
    require(path.resolve().is_relative_to(root), 'Unsafe path')
    for q in (path, *path.parents):
        if q == root: break
        require(not q.is_symlink() and not (q.exists() and getattr(q.lstat(), 'st_file_attributes', 0) & 0x400),
                'Link/reparse point refused: ' + str(q))
    return path

def managed_root():
    p = Path(os.environ['LOCALAPPDATA']) / 'AydraDocker'
    require(p.is_dir() and not p.is_symlink() and not (getattr(p.lstat(), 'st_file_attributes', 0) & 0x400),
            'Managed AYDRA directory unavailable')
    return p

def win():
    require(os.name == 'nt', 'Windows required')
    return ctypes.WinDLL('kernel32', use_last_error=True)

@contextlib.contextmanager
def exclusive_locks(root):
    """Only hold existing official lock files; never remove or recreate them."""
    k = win()
    k.CreateFileW.argtypes = [W.LPCWSTR,W.DWORD,W.DWORD,W.LPVOID,W.DWORD,W.DWORD,W.HANDLE]
    k.CreateFileW.restype = W.HANDLE
    k.CloseHandle.argtypes = [W.HANDLE]; k.CloseHandle.restype = W.BOOL
    handles = []
    try:
        for name in ('operation.lock','dev-watch.lock','stable-session.lock'):
            p = safe(root, root / name)
            # OPEN_EXISTING: no creation, deletion, permission rewrite or forced release.
            h = k.CreateFileW(str(p),0xC0000000,0,None,3,0x80,None)
            if h == ctypes.c_void_p(-1).value:
                code = ctypes.get_last_error()
                if code == 2 and name in ('dev-watch.lock','stable-session.lock'): continue
                raise RuntimeError('Cannot obtain '+name+' (Windows error '+str(code)+'); active operation or unavailable lock. No Docker restart.')
            handles.append(h)
        yield
    finally:
        for h in reversed(handles):
            k.CloseHandle(h)

def pristine_env():
    # Match the official AYDRA launcher: never connect to an external Docker host.
    return {k:v for k,v in os.environ.items() if not (k.upper().startswith(('AYDRA_','COMPOSE_'))
        or k.upper() in {'DOCKER_HOST','DOCKER_CONTEXT','DOCKER_TLS_VERIFY','DOCKER_CERT_PATH'})}

def docker_exe():
    executable = shutil.which('docker.exe') or shutil.which('docker')
    require(executable, 'Docker CLI unavailable')
    return executable

def invoke(args, timeout, *, desktop=False):
    command = [docker_exe()] + ([] if desktop else ['--context','desktop-linux']) + list(args)
    try:
        r = subprocess.run(command, capture_output=True, text=True, encoding='utf-8', errors='replace',
                           env=pristine_env(), timeout=timeout)
        return r.returncode, r.stdout.strip()
    except subprocess.TimeoutExpired:
        # Python ends only this timed-out Docker CLI process, not Docker Desktop, WSL or containers.
        return 124, ''

def verify_context():
    code, endpoint = invoke(['context','inspect','desktop-linux','--format','{{.Endpoints.docker.Host}}'], 8)
    require(code == 0 and re.fullmatch(r'npipe:/+\./pipe/dockerDesktopLinuxEngine', endpoint),
            'Local Docker Desktop Linux context not verified. No restart.')

def engine_healthy():
    code, value = invoke(['info','--format','{{.OSType}}'], 8)
    return code == 0 and value == 'linux'

def retry_health(attempts, delay=2):
    for i in range(attempts):
        if engine_healthy(): return True
        if i + 1 < attempts: time.sleep(delay)
    return False

def parse_status(text):
    # Docker Desktop pretty output has a "Status running/stopped" row;
    # handle documented JSON formats too, without inferring ambiguous states.
    try:
        j = json.loads(text)
        if isinstance(j, dict):
            for key, value in j.items():
                if key.casefold() == 'status' and isinstance(value,str):
                    return value.casefold()
        if isinstance(j,list):
            for row in j:
                if isinstance(row,dict):
                    row = {str(k).casefold():v for k,v in row.items()}
                    if str(row.get('name','')).casefold() == 'status':
                        return str(row.get('value','')).casefold()
    except (ValueError,TypeError):
        pass
    matches=re.findall(r'^Status\s+(running|stopped)\s*$',text,flags=re.I|re.M)
    return matches[0].casefold() if len(matches)==1 else None

def desktop_state():
    code, out = invoke(['desktop','status','--format','json'], 15, desktop=True)
    state = parse_status(out) if code == 0 else None
    if state not in ('running','stopped'):
        code, out = invoke(['desktop','status'], 15, desktop=True)
        state = parse_status(out) if code == 0 else None
    require(state in ('running','stopped'), 'Docker Desktop state unknown. No automatic restart.')
    return state

def assert_no_incidents(root, repo):
    for name in MARKERS:
        path = root / name
        require(not path.exists() and not path.is_symlink(), 'Unresolved incident: '+name+'. No automatic restart.')
    # Import the exact existing Aydra maintenance journal inspector, not a replacement.
    import importlib
    folder = str(repo / 'deployment/docker')
    if folder not in sys.path: sys.path.insert(0, folder)
    inspector = importlib.import_module('AydraMaintenanceRecovery')
    require(Path(inspector.__file__).resolve() == (repo/'deployment/docker/AydraMaintenanceRecovery.py').resolve(),
            'Unexpected maintenance inspector')
    state = inspector.inspect(root)
    require(state['state'] == 'no_active_maintenance_marker' and not state['orphan_runs'],
            'Unresolved maintenance journal. Recovery required; no Docker restart.')

def ensure_engine(repo, root):
    verify_context()
    if retry_health(2): return 0
    print('DEV: local Docker Linux engine not responding; verifying safe recovery.', flush=True)
    with exclusive_locks(root):
        assert_no_incidents(root, repo)
        verify_context()
        if engine_healthy(): return 0
        state = desktop_state()
        action = 'start' if state == 'stopped' else 'restart'
        # User opted into automatic official Desktop lifecycle recovery for local DEV.
        # No reset, prune, volume removal, WSL shutdown, process kill or mutating command retry.
        print('DEV: Docker Desktop '+action+' (one attempt, volumes retained).', flush=True)
        rc, _ = invoke(['desktop',action,'--timeout','180'], 200, desktop=True)
        require(rc == 0, 'Docker Desktop '+action+' did not complete; no forced shutdown or second restart.')
        deadline = time.monotonic() + 120
        while time.monotonic() < deadline:
            if engine_healthy():
                verify_context()
                assert_no_incidents(root, repo)
                print('[PASS] AYDRA_DOCKER_ENGINE_RECOVERED', flush=True)
                return 10
            time.sleep(3)
        raise RuntimeError('Docker Linux engine still unavailable after recovery; stop, data retained.')

def verify_repo(repo):
    require(all((repo/p).is_file() for p in ('artisan','composer.json','aydra.ps1')),
            'Select AYDRA repository root')
    actual = subprocess.check_output(['git','-C',str(repo),'rev-parse','--show-toplevel'], text=True).strip()
    require(Path(actual).resolve()==repo,'Select repository root')
    require(not subprocess.check_output(['git','-C',str(repo),'ls-files','-u']), 'Unmerged Git files')

def patch_launcher(data):
    text=data.decode('utf-8-sig').replace('\r\n','\n')
    if REPLACEMENT in text:
        require(text.count(REPLACEMENT)==1,'Multiple recovery blocks')
        return data
    require('AYDRA local Docker recovery v1' not in text, 'Existing recovery code changed')
    require(text.count(ANCHOR)==1,'Reviewed engine/inventory anchor changed; no installation')
    changed=text.replace(ANCHOR,REPLACEMENT,1)
    if b'\r\n' in data: changed=changed.replace('\n','\r\n')
    return changed.encode('utf-8-sig' if data.startswith(b'\xef\xbb\xbf') else 'utf-8')

def powershell():
    exe=shutil.which('powershell.exe')
    require(exe,'Windows PowerShell unavailable')
    return exe

def validate_ps(path):
    code=r"$ErrorActionPreference='Stop'; $t=$null;$e=$null;[void][System.Management.Automation.Language.Parser]::ParseFile($env:AYDRA_PATCH_STAGE,[ref]$t,[ref]$e); if($e.Count){throw ($e -join '; ')}"
    subprocess.run([powershell(),'-NoProfile','-NonInteractive','-Command',code],
                   env=dict(os.environ,AYDRA_PATCH_STAGE=str(path)),check=True,timeout=30)

def request_takeover(repo,root):
    # Existing AYDRA cooperative DEV stop; O/N by the current interactive user.
    modules=[repo/'deployment/docker/AydraOperations.ps1',repo/'deployment/docker/AydraDevSession.ps1']
    require(all(p.is_file() for p in modules),'Existing DEV session control unavailable')
    command=r"""
$ErrorActionPreference='Stop'
. (Join-Path $env:AYDRA_PATCH_REPO 'deployment/docker/AydraOperations.ps1')
. (Join-Path $env:AYDRA_PATCH_REPO 'deployment/docker/AydraDevSession.ps1')
$result=Request-AydraDevTakeover $env:AYDRA_PATCH_ROOT
if($result -ceq 'cancelled'){exit 2}
"""
    result=subprocess.run([powershell(),'-NoProfile','-Command',command],
                          env=dict(os.environ,AYDRA_PATCH_REPO=str(repo),AYDRA_PATCH_ROOT=str(root)),timeout=660)
    require(result.returncode==0,'Existing DEV session was not stopped; installation refused')

def atomic(path,data):
    fd,tmp=tempfile.mkstemp(prefix='.aydra-docker-patch-',dir=path.parent)
    try:
        with os.fdopen(fd,'wb') as f:
            f.write(data);f.flush();os.fsync(f.fileno())
        os.replace(tmp,path)
    finally:
        if os.path.exists(tmp):os.unlink(tmp)

def install(repo,root):
    target=safe(repo,repo/'aydra.ps1')
    helper=safe(repo,repo/HELPER)
    before=target.read_bytes()
    after=patch_launcher(before)
    payload=Path(__file__).read_bytes()
    if helper.exists():require(helper.read_bytes()==payload,'Existing helper differs; no overwrite')
    if after==before:
        require(helper.is_file(),'Launcher helper missing')
        print('[PASS] Already installed');return
    with tempfile.TemporaryDirectory(prefix='aydra-docker-check-') as temp:
        staged=Path(temp)/'aydra.ps1';staged.write_bytes(after);validate_ps(staged)
    compile(payload,HELPER,'exec')
    # Never patch an active watcher: use the existing graceful stop mechanism.
    request_takeover(repo,root)
    with exclusive_locks(root):
        require(target.read_bytes()==before,'Launcher changed concurrently')
        backup_root=Path(os.environ['LOCALAPPDATA'])/'AydraPatchBackups'
        backup_root.mkdir(exist_ok=True)
        b=Path(tempfile.mkdtemp(prefix='docker-auto-recovery-',dir=backup_root))
        (b/'aydra.ps1.before').write_bytes(before)
        (b/'aydra.ps1.after').write_bytes(after)
        (b/'manifest.json').write_text(json.dumps({'root':str(repo),'before':sha(before),'after':sha(after),
            'helper_sha256':sha(payload)},indent=2),encoding='utf-8')
        print('BACKUP:',b,flush=True)
        made=False
        try:
            if not helper.exists():
                with helper.open('xb') as stream:
                    made=True;stream.write(payload);stream.flush();os.fsync(stream.fileno())
            require(helper.read_bytes()==payload,'Helper changed during installation')
            require(target.read_bytes()==before,'Launcher changed concurrently')
            atomic(target,after)
        except BaseException:
            if made and helper.exists() and target.read_bytes()==before:
                if helper.read_bytes()==payload:helper.unlink()
            raise
        require(target.read_bytes()==after and helper.read_bytes()==payload,'Write verification failed; backup retained')
    print('[PASS] Installed Docker recovery for DEV preflight. No Docker or database operation executed by installer.')

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repo',type=Path,default=Path.cwd())
    mode=parser.add_mutually_exclusive_group()
    mode.add_argument('--apply',action='store_true')
    mode.add_argument('--ensure',action='store_true')
    args=parser.parse_args()
    repo=args.repo.resolve()
    verify_repo(repo);root=managed_root()
    if args.apply:install(repo,root)
    elif args.ensure:return ensure_engine(repo,root)
    else:
        patch_launcher(safe(repo,repo/'aydra.ps1').read_bytes())
        print('[PASS] Launcher anchor recognized; use --apply.')
    return 0

if __name__=='__main__':
    try:sys.exit(main())
    except Exception as exc:
        print('STOP:',str(exc),file=sys.stderr);sys.exit(1)
