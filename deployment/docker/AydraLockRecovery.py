#!/usr/bin/env python3
"""Install guarded AYDRA DEV lock recovery. No lock files, data or containers are deleted."""
import argparse
import ctypes
from ctypes import wintypes as W
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time

HELPER = 'deployment/docker/AydraLockRecovery.py'
ANCHOR = "    # One official mutating operation at a time, across both profiles.\n    $lockPath=Join-Path $root 'operation.lock'\n"
INSERT = """    # AYDRA verified stale operation lock recovery v1 (DEV only).
    if ($Command -ceq 'dev') {
        $lockRecoveryPython = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        & $lockRecoveryPython.Source -B (Join-Path $dockerDir 'AydraLockRecovery.py') --recover --repo $PSScriptRoot
        if ($LASTEXITCODE -ne 0) { throw 'DEV operation lock recovery refused. No lock was deleted.' }
    }
"""
MARKERS = ('dev-sync-incomplete.json', 'a6-prepare-incomplete.json',
           'a6-maintenance-incomplete.json', 'stable-update-incomplete.json')

def require(condition, message):
    if not condition:
        raise RuntimeError(message)

def safe(root, path):
    require(path.resolve().is_relative_to(root), 'Unsafe path')
    for q in (path, *path.parents):
        if q == root:
            break
        require(not q.is_symlink() and not (q.exists() and getattr(q.lstat(), 'st_file_attributes', 0) & 0x400),
                'Link or reparse point refused: ' + str(q))
    return path

def sha(data):
    return hashlib.sha256(data).hexdigest()

def write_atomic(path, data):
    fd, tmp = tempfile.mkstemp(prefix='.aydra-lock-patch-', dir=path.parent)
    try:
        with os.fdopen(fd, 'wb') as out:
            out.write(data); out.flush(); os.fsync(out.fileno())
        os.replace(tmp, path)
    finally:
        if os.path.exists(tmp):
            os.unlink(tmp)

def patch_launcher(raw):
    text = raw.decode('utf-8-sig').replace('\r\n', '\n')
    require(text.count(ANCHOR) == 1, 'Launcher anchor changed; no installation')
    if INSERT in text:
        return raw
    require('AYDRA verified stale operation lock recovery v1' not in text, 'Existing recovery differs')
    text = text.replace(ANCHOR, INSERT + ANCHOR, 1)
    if b'\r\n' in raw:
        text = text.replace('\n', '\r\n')
    return text.encode('utf-8-sig' if raw.startswith(b'\xef\xbb\xbf') else 'utf-8')

def win():
    require(os.name == 'nt', 'Windows required')
    return ctypes.WinDLL('kernel32', use_last_error=True)

def root_path():
    p = Path(os.environ['LOCALAPPDATA']) / 'AydraDocker'
    require(p.is_dir() and not p.is_symlink() and not (getattr(p.lstat(), 'st_file_attributes', 0) & 0x400),
            'Managed AydraDocker directory missing or unsafe')
    return p

def lock_handle(path):
    """Open existing lock exclusively; never create or remove it."""
    k = win()
    k.CreateFileW.argtypes = [W.LPCWSTR, W.DWORD, W.DWORD, W.LPVOID, W.DWORD, W.DWORD, W.HANDLE]
    k.CreateFileW.restype = W.HANDLE
    h = k.CreateFileW(str(path), 0xC0000000, 0, None, 3, 0x80, None)
    if h == ctypes.c_void_p(-1).value:
        code = ctypes.get_last_error()
        if code == 2:
            return None, 'missing'
        if code in (32, 33):
            return None, 'busy'
        raise RuntimeError('Lock inaccessible: ' + str(path.name) + ' (Windows error ' + str(code) + ')')
    return h, 'free'

def close_handle(h):
    if h is not None:
        k = win(); k.CloseHandle.argtypes = [W.HANDLE]; k.CloseHandle.restype = W.BOOL
        k.CloseHandle(h)

class RM_UNIQUE_PROCESS(ctypes.Structure):
    _fields_ = [('pid', W.DWORD), ('start', W.FILETIME)]

class RM_PROCESS_INFO(ctypes.Structure):
    _fields_ = [('process', RM_UNIQUE_PROCESS),
                ('app', W.WCHAR * 256), ('service', W.WCHAR * 64),
                ('app_type', ctypes.c_int), ('app_status', W.ULONG),
                ('session', W.DWORD), ('restartable', W.BOOL)]

def ft(value):
    return (value.dwHighDateTime << 32) | value.dwLowDateTime

def holders(path):
    """Read-only Windows Restart Manager query for the exact lock path."""
    rm = ctypes.WinDLL('Rstrtmgr', use_last_error=True)
    rm.RmStartSession.argtypes = [ctypes.POINTER(W.DWORD), W.DWORD, W.LPWSTR]
    rm.RmStartSession.restype = W.DWORD
    rm.RmRegisterResources.argtypes = [W.DWORD, W.UINT, ctypes.POINTER(W.LPCWSTR),
                                      W.UINT, ctypes.c_void_p, W.UINT, ctypes.c_void_p]
    rm.RmRegisterResources.restype = W.DWORD
    rm.RmGetList.argtypes = [W.DWORD, ctypes.POINTER(W.UINT), ctypes.POINTER(W.UINT),
                            ctypes.POINTER(RM_PROCESS_INFO), ctypes.POINTER(W.DWORD)]
    rm.RmGetList.restype = W.DWORD
    rm.RmEndSession.argtypes = [W.DWORD]
    rm.RmEndSession.restype = W.DWORD
    session = W.DWORD()
    key = ctypes.create_unicode_buffer(33)
    require(rm.RmStartSession(ctypes.byref(session), 0, key) == 0, 'Restart Manager unavailable')
    try:
        files = (W.LPCWSTR * 1)(str(path))
        require(rm.RmRegisterResources(session, 1, files, 0, None, 0, None) == 0,
                'Restart Manager could not register exact lock')
        size = W.UINT(0)
        for _ in range(4):
            need = W.UINT(0)
            count = W.UINT(size.value)
            reasons = W.DWORD(0)
            arr = (RM_PROCESS_INFO * count.value)() if count.value else None
            rc = rm.RmGetList(session, ctypes.byref(need), ctypes.byref(count), arr, ctypes.byref(reasons))
            if rc == 0:
                return [(int(arr[i].process.pid), ft(arr[i].process.start), int(arr[i].app_type))
                        for i in range(count.value)]
            require(rc == 234 and 0 < need.value <= 512, 'Restart Manager query failed: ' + str(rc))
            size = W.UINT(need.value)
        raise RuntimeError('Lock holder list changed repeatedly')
    finally:
        rm.RmEndSession(session)

def process_handle(pid, started):
    k = win()
    k.OpenProcess.argtypes = [W.DWORD, W.BOOL, W.DWORD]; k.OpenProcess.restype = W.HANDLE
    k.GetProcessTimes.argtypes = [W.HANDLE, ctypes.POINTER(W.FILETIME), ctypes.POINTER(W.FILETIME),
                                 ctypes.POINTER(W.FILETIME), ctypes.POINTER(W.FILETIME)]
    k.GetProcessTimes.restype = W.BOOL
    k.QueryFullProcessImageNameW.argtypes = [W.HANDLE, W.DWORD, W.LPWSTR, ctypes.POINTER(W.DWORD)]
    k.QueryFullProcessImageNameW.restype = W.BOOL
    h = k.OpenProcess(0x1000 | 0x0001 | 0x00100000, False, pid)
    require(h, 'Process unavailable or permission denied')
    try:
        times = [W.FILETIME() for _ in range(4)]
        require(k.GetProcessTimes(h, *(ctypes.byref(t) for t in times)), 'Cannot verify process start')
        require(ft(times[0]) == started, 'PID was reused')
        name = ctypes.create_unicode_buffer(32768); n = W.DWORD(len(name))
        require(k.QueryFullProcessImageNameW(h, 0, name, ctypes.byref(n)), 'Cannot verify process image')
        require(Path(name.value).name.lower() in {'powershell.exe', 'pwsh.exe'},
                'Only a PowerShell launcher is eligible for assisted termination')
        return h, Path(name.value).name
    except BaseException:
        close_handle(h); raise

def ps_exe():
    p = shutil.which('powershell.exe')
    require(p, 'Windows PowerShell unavailable')
    return p

def assert_process_safe(pid):
    # No command lines, credentials or process environment are printed.
    code = r"""
$ErrorActionPreference='Stop'
$target=[int]$env:AYDRA_LOCK_PID
$self=[int]$env:AYDRA_HELPER_PID
$all=@(Get-CimInstance Win32_Process)
$p=@($all | Where-Object {$_.ProcessId -eq $target})
if($p.Count -ne 1){throw 'Process identity not available'}
$sid=(Invoke-CimMethod -InputObject $p[0] -MethodName GetOwnerSid)
if($sid.ReturnValue -ne 0 -or $sid.Sid -ne [Security.Principal.WindowsIdentity]::GetCurrent().User.Value){throw 'Process belongs to another account'}
if(@($all | Where-Object {$_.ParentProcessId -eq $target}).Count){throw 'Process has active children; do not terminate'}
$visited=@{}
while($self -gt 0 -and -not $visited.ContainsKey($self)){
    if($self -eq $target){throw 'Cannot terminate the current launcher or its ancestor'}
    $visited[$self]=$true
    $entry=@($all | Where-Object {$_.ProcessId -eq $self})
    if($entry.Count -ne 1){break}
    $self=[int]$entry[0].ParentProcessId
}
"""
    result = subprocess.run([ps_exe(), '-NoProfile', '-NonInteractive', '-Command', code],
                            env=dict(os.environ, AYDRA_LOCK_PID=str(pid), AYDRA_HELPER_PID=str(os.getpid())),
                            capture_output=True, timeout=30)
    require(result.returncode == 0, 'Process has active children, is an ancestor, or owner could not be verified; no termination.')

def assert_no_active_work(root):
    for marker in MARKERS:
        p = root / marker
        require(not p.exists() and not p.is_symlink(), 'Incident marker present: ' + marker)
    # A forced stop is never attempted while any managed or test stack is running.
    docker = shutil.which('docker.exe') or shutil.which('docker')
    require(docker, 'Docker unavailable; cannot verify stopped profiles')
    for project in ('aydra-dev', 'aydra-stable', 'aydra-tests', 'aydra-final'):
        r = subprocess.run([docker, 'ps', '-q', '--filter', 'label=com.docker.compose.project=' + project],
                           capture_output=True, timeout=30)
        require(r.returncode == 0 and not r.stdout.strip(), 'Running or unverifiable Docker profile: ' + project)
    p = safe(root, root / 'dev-watch.lock')
    h, state = lock_handle(p)
    close_handle(h)
    require(state != 'busy', 'DEV watcher still active. Use the normal cooperative stop.')

def recover(root):
    lock = safe(root, root / 'operation.lock')
    h, state = lock_handle(lock); close_handle(h)
    if state in {'free', 'missing'}:
        return
    rows = holders(lock)
    if not rows:
        raise RuntimeError('No exact holder identified; no termination')
    print('Lock holder PID(s): ' + ', '.join(str(x[0]) for x in rows), flush=True)
    require(len(rows) == 1 and rows[0][2] != 1000, 'Multiple or critical lock holders; no termination')
    pid, started, _ = rows[0]
    h, name = process_handle(pid, started)
    try:
        assert_no_active_work(root)
        assert_process_safe(pid)
        require(sys.stdin.isatty(), 'Interactive O/N confirmation required')
        print('Exact lock holder: ' + name + ' PID ' + str(pid))
        print('Forced termination can close the terminal and discard its unsaved session.')
        print('Only approve if this is an abandoned AYDRA operation. No managed Docker stack is running.')
        answer = input('Terminate this exact PowerShell process? (O/N) [N] ').strip().upper()
        require(answer == 'O', 'Recovery cancelled; process retained')
        assert_no_active_work(root)
        assert_process_safe(pid)
        probe, state = lock_handle(lock); close_handle(probe)
        if state != 'busy':
            print('[PASS] Lock already released'); return
        require(holders(lock) == rows, 'Lock holder changed after confirmation')
        # Terminate the already verified handle, never a newly looked-up PID.
        k = win()
        k.TerminateProcess.argtypes = [W.HANDLE, W.UINT]; k.TerminateProcess.restype = W.BOOL
        require(k.TerminateProcess(h, 1), 'Termination failed')
        k.WaitForSingleObject.argtypes = [W.HANDLE, W.DWORD]; k.WaitForSingleObject.restype = W.DWORD
        require(k.WaitForSingleObject(h, 15000) == 0, 'Process has not exited')
    finally:
        close_handle(h)
    probe, state = lock_handle(lock); close_handle(probe)
    require(state != 'busy', 'Lock remains busy; no further process terminated')
    print('[PASS] AYDRA lock released; lock file retained')

def verify_repo(repo):
    require(all((repo / p).is_file() for p in ('artisan', 'composer.json', 'aydra.ps1')), 'Not AYDRA repository root')
    root = subprocess.check_output(['git','-C',str(repo),'rev-parse','--show-toplevel'],text=True).strip()
    require(Path(root).resolve() == repo, 'Select repository root')
    require(not subprocess.check_output(['git','-C',str(repo),'ls-files','-u']), 'Unmerged Git files')

def validate_ps(path):
    code = r"$ErrorActionPreference='Stop'; $t=$null;$e=$null;[void][System.Management.Automation.Language.Parser]::ParseFile($env:AYDRA_PATCH_STAGE,[ref]$t,[ref]$e); if($e.Count){throw ($e -join '; ')}"
    subprocess.run([ps_exe(), '-NoProfile', '-NonInteractive', '-Command', code],
                   env=dict(os.environ, AYDRA_PATCH_STAGE=str(path)), check=True, timeout=30)

def install(repo, root):
    recover(root)
    lock = safe(root, root / 'operation.lock')
    h, state = lock_handle(lock)
    require(state == 'free', 'Expected existing free operation.lock for installation')
    watcher = None
    try:
        watcher, state = lock_handle(safe(root, root / 'dev-watch.lock'))
        require(state != 'busy', 'DEV watcher active; stop normally first')
        target = safe(repo, repo / 'aydra.ps1')
        helper = safe(repo, repo / HELPER)
        before = target.read_bytes()
        after = patch_launcher(before)
        payload = Path(__file__).read_bytes()
        if helper.exists():
            require(helper.read_bytes() == payload, 'Existing helper differs; no overwrite')
        if after == before:
            require(helper.is_file(), 'Launcher references missing helper')
            print('[PASS] Already installed'); return
        with tempfile.TemporaryDirectory(prefix='aydra-lock-check-') as temp:
            staged = Path(temp) / 'aydra.ps1'; staged.write_bytes(after)
            validate_ps(staged)
        compile(payload, HELPER, 'exec')
        require(target.read_bytes() == before, 'Launcher changed concurrently')
        backup_root = Path(os.environ['LOCALAPPDATA']) / 'AydraPatchBackups'
        backup_root.mkdir(exist_ok=True)
        backup = Path(tempfile.mkdtemp(prefix='lock-recovery-', dir=backup_root))
        (backup / 'aydra.ps1.before').write_bytes(before)
        (backup / 'aydra.ps1.after').write_bytes(after)
        (backup / 'manifest.json').write_text(json.dumps({'root':str(repo), 'before':sha(before),
            'after':sha(after), 'helper_sha256':sha(payload)},indent=2), encoding='utf-8')
        print('BACKUP:', backup)
        created = False
        try:
            if not helper.exists():
                # Exclusive create: do not replace another helper.
                with helper.open('xb') as f:
                    f.write(payload); f.flush(); os.fsync(f.fileno())
                created = True
            require(target.read_bytes() == before, 'Launcher changed concurrently')
            write_atomic(target, after)
        except BaseException:
            if created and helper.exists() and helper.read_bytes()==payload and target.read_bytes()==before:
                helper.unlink()
            raise
        require(target.read_bytes()==after and helper.read_bytes()==payload, 'Installation verification failed; backup retained')
        print('[PASS] Installed guarded DEV lock recovery. No lock file deleted, no database changes.')
    finally:
        close_handle(watcher); close_handle(h)

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repo',type=Path,default=Path.cwd())
    group=parser.add_mutually_exclusive_group()
    group.add_argument('--recover',action='store_true')
    group.add_argument('--apply',action='store_true')
    args=parser.parse_args()
    repo=args.repo.resolve(); verify_repo(repo); root=root_path()
    if args.apply:
        install(repo, root)
    elif args.recover:
        recover(root)
    else:
        target=safe(repo,repo/'aydra.ps1')
        patch_launcher(target.read_bytes())
        print('[PASS] Launcher anchor present. Use --apply to install; --recover for one-time lock recovery.')

if __name__ == '__main__':
    try:
        main()
    except Exception as exc:
        print('STOP:',exc,file=sys.stderr)
        sys.exit(1)
