#!/usr/bin/env python3
"""Aydra DEV source synchronization with interruption protection."""
import argparse
import contextlib
import ctypes
import hashlib
import io
import tarfile
import json
import logging
from logging.handlers import RotatingFileHandler
import os
from pathlib import Path, PurePosixPath
import re
import signal
import stat
import subprocess
import sys
import threading
import time
import unicodedata
import urllib.request

ROOTS = ('app', 'routes', 'resources')
EXTENSIONS = {'.php', '.js', '.jsx', '.ts', '.tsx', '.css', '.scss', '.sass', '.less', '.vue', '.json', '.svg', '.html'}
SERVICES = {'php-fpm': 'aydra-dev-web:local', 'vite': 'aydra-dev-vite:local'}
WORKERS = {s: 'aydra-dev-worker:local' for s in ('horizon', 'provisioning', 'scheduler')}
BUILD_INPUTS = ('composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'vite.config.js', 'deployment/docker/Dockerfile.alpine', 'deployment/docker/Dockerfile.alpine.dockerignore', 'deployment/docker/aydra-with-secrets.sh', 'deployment/docker/compose.dev.yml', 'deployment/docker/compose.dev-isolation.yml', 'deployment/docker/compose.final.yml', 'deployment/docker/compose.smtp.yml', 'deployment/docker/nginx-local.conf')
BUILD_RECORD_INPUTS = ('composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'vite.config.js', 'deployment/docker/Dockerfile.alpine', 'deployment/docker/Dockerfile.alpine.dockerignore', 'deployment/docker/aydra-with-secrets.sh', 'deployment/docker/nginx-local.conf')
BUILD_ROOTS = ('database/migrations', 'database/seeders', 'database/data', 'config', 'bootstrap', 'public')
# Windows-compatible UTF-8 names, including Livewire single-file component names.
RESERVED_NAMES = re.compile(r'(?:CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³]|CONIN\$|CONOUT\$)', re.IGNORECASE)
FORBIDDEN_CHARS = set('\\:*?"<>|')
LOGGER = logging.getLogger('aydra.dev.sync')
STOP_REQUESTED = False


def request_stop(signum, frame):
    global STOP_REQUESTED
    if not STOP_REQUESTED:
        STOP_REQUESTED = True
        print(
            '\nArret demande. Fin du lot actif avant fermeture.',
            flush=True,
        )


def configure_logging(root):
    for path in [root, *(root / ('dev-sync.log' + (f'.{i}' if i else '')) for i in range(4))]:
        if path.exists() or path.is_symlink():
            info = path.lstat()
            if stat.S_ISLNK(info.st_mode) or getattr(info, 'st_file_attributes', 0) & 0x400:
                raise SyncError('Journal ou repertoire non fiable.')
            if path != root and (not path.is_file() or info.st_nlink != 1):
                raise SyncError('Journal non regulier.')
    handler = RotatingFileHandler(root / 'dev-sync.log', maxBytes=2 * 1024 * 1024,
                                  backupCount=3, encoding='utf-8')
    handler.setFormatter(logging.Formatter('%(asctime)s %(levelname)s %(message)s'))
    LOGGER.addHandler(handler)
    LOGGER.setLevel(logging.INFO)
    LOGGER.propagate = False

class SyncError(Exception):
    pass

class ReconciliationRequired(SyncError):
    pass

class SourceChanged(SyncError):
    """Transient local edit, before any Docker mutation."""

class SourcesUnstable(SyncError):
    """Bounded stabilization did not succeed; retry on the next poll."""

def run(args, data=None, timeout=120):
    try:
        proc = subprocess.run(
            args,
            input=data,
            stdin=None if data is not None else subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            timeout=timeout,
            check=False,
            creationflags=(
                subprocess.CREATE_NO_WINDOW
                if os.name == 'nt' else 0
            ),
        )
    except (OSError, subprocess.TimeoutExpired):
        raise SyncError(f'Commande indisponible ou delai depasse: {args[0]} {args[1]}') from None
    if proc.returncode:
        # Do not print raw stderr/inspect JSON: it can contain local private data.
        raise SyncError(f'Commande en echec ({proc.returncode}): {args[0]} {args[1]}')
    return proc.stdout

def docker(*args, data=None, timeout=120):
    return run(['docker', '--context', 'desktop-linux', *args], data, timeout)

def git(repo, *args):
    return run(['git', '-C', str(repo), *args])

def validate_rel(rel):
    parts = rel.split('/')
    if any(not part or part in ('.', '..') or part.endswith((' ', '.'))
           or RESERVED_NAMES.fullmatch(part.split('.')[0].rstrip(' '))
           or any(ch in FORBIDDEN_CHARS or unicodedata.category(ch).startswith('C')
                  or unicodedata.category(ch) in ('Zl', 'Zp') for ch in part)
           for part in parts):
        raise SyncError('Chemin source non pris en charge: ' + ascii(rel))
    return parts

def safe_local(repo, rel):
    parts = validate_rel(rel)
    p = repo
    for part in parts:
        p = p / part
        try:
            info = p.lstat()
        except FileNotFoundError:
            return None
        if stat.S_ISLNK(info.st_mode) or getattr(info, 'st_file_attributes', 0) & 0x400:
            raise SyncError(f'Lien ou point de reanalyse refuse: {rel}')
    if not p.is_file() or p.stat().st_nlink != 1:
        raise SyncError(f'Source non reguliere: {rel}')
    return p

def allowed(rel):
    p = PurePosixPath(rel)
    if len(p.parts) < 2 or p.parts[0] not in ROOTS or p.suffix.lower() not in EXTENSIONS:
        return False
    return not any(part.startswith('.') or 'credentials' in part.lower() or part.lower() in ('node_modules', 'vendor', 'storage', 'secrets', 'private') for part in p.parts)

def check_remote_extras(service, remote, current):
    for rel in remote:
        validate_rel(rel)
    extra = {rel for rel in remote if allowed(rel)} - set(current)
    if extra:
        raise ReconciliationRequired(f'{service}: {len(extra)} fichiers distants obsoletes. Reconciliation controlee requise.')

def remote_paths(cid):
    script = ('set -eu; cd /app; if find app routes resources -type l -print -quit '
              '| grep -q .; then exit 1; fi; find app routes resources -type f -print0')
    return set(docker('exec', '--user', '82:82', cid, 'sh', '-ec', script, timeout=180)
               .decode('utf-8', 'strict').split('\0')) - {''}

def verify_clean_manifest(service, known, current, reload_workers):
    required = (rel for rel in current if not reload_workers or service not in WORKERS or worker_path(rel))
    if any(known.get(rel) != current[rel][1] for rel in required):
        raise SyncError(f'{service}: empreintes incorrectes apres reconstruction.')

def source_manifest(repo, cache=None):
    cache = cache or {}
    raw = git(repo, 'ls-files', '-z', '--cached', '--others', '--exclude-standard', '--', *ROOTS)
    result = {}
    for rel in sorted(set(raw.decode('utf-8', 'strict').split('\0')) - {''}):
        if not allowed(rel):
            continue
        p = safe_local(repo, rel)
        if p is None:
            # The build context excludes missing tracked files; never delete in-place.
            continue
        st = p.stat()
        stamp = (st.st_mtime_ns, st.st_size, st.st_ctime_ns)
        if st.st_size > 16 * 1024 * 1024:
            raise SyncError(f'Fichier trop volumineux pour la synchronisation: {rel}')
        old = cache.get(rel)
        digest = old[1] if old and old[0] == stamp else hashlib.sha256(p.read_bytes()).hexdigest()
        result[rel] = (stamp, digest)
    return result

def fingerprint(repo, cache=None):
    raw = git(repo, 'ls-files', '-z', '--cached', '--others', '--exclude-standard', '--', *BUILD_ROOTS)
    paths = set(raw.decode('utf-8', 'strict').split('\0')) - {''}
    paths = {rel for rel in paths if not (rel.startswith('bootstrap/cache/') or
             rel.startswith('public/build/') or rel == 'public/hot' or
             rel == 'public/storage' or rel.startswith('public/storage/'))}
    result = []
    for rel in sorted(paths | set(BUILD_INPUTS)):
        parts = validate_rel(rel)
        if any(part.startswith('.env') or 'credentials' in part.lower() or
               part.lower() in ('secrets', 'private') or
               part.lower().endswith(('.pem', '.key', '.p12', '.pfx')) for part in parts):
            raise SyncError('Fichier sensible dans les entrees de build.')
        p = safe_local(repo, rel)
        if p is None:
            if rel in BUILD_INPUTS:
                raise SyncError(f'Entree de build absente: {rel}')
            continue
        info = p.stat()
        stamp = (info.st_mtime_ns, info.st_ctime_ns, info.st_size)
        cached = cache.get(rel) if cache is not None else None
        digest = cached[1] if cached and cached[0] == stamp else hashlib.sha256(p.read_bytes()).hexdigest()
        if cache is not None:
            cache[rel] = (stamp, digest)
        result.append((rel, digest))
    if cache is not None:
        for rel in set(cache) - {item[0] for item in result}:
            del cache[rel]
    return tuple(result)

def build_fingerprint(repo):
    encoded = json.dumps(fingerprint(repo), ensure_ascii=True, separators=(',', ':')).encode('ascii')
    return hashlib.sha256(encoded).hexdigest().upper()

def inspect_service(service, expected_id=None, running=True, include_state=False):
    name = f'aydra-dev-{service}-1'
    data = json.loads(docker('inspect', '--type', 'container', name))[0]
    labels = data['Config']['Labels'] or {}
    if (labels.get('com.docker.compose.project') != 'aydra-dev' or labels.get('com.docker.compose.service') != service or data['Config']['Image'] != {**SERVICES, **WORKERS}[service] or bool(data['State']['Running']) != running or (expected_id and data['Id'] != expected_id)):
        raise SyncError(f'Identite ou etat DEV inattendu: {service}')
    if data['HostConfig'].get('ReadonlyRootfs'):
        raise SyncError(f'Racine en lecture seule: {service}')
    for m in data.get('Mounts', []):
        dest = m['Destination'].rstrip('/') or '/'
        for root in ROOTS:
            target = '/app/' + root
            if dest == '/' or dest == target or target.startswith(dest + '/') or dest.startswith(target + '/'):
                raise SyncError(f'Montage inattendu sur les sources: {service}')
    result = (data['Id'], data['Image'])
    return (*result, data['State']) if include_state else result

# Both scripts reject symlinks in source destination paths. Run with UID/GID 82, not root.
SHELL_COMMON = r'''
set -eu
check_path() {
    p="$1"
    case "$p" in /app/app/*|/app/routes/*|/app/resources/*) ;; *) exit 81;; esac
    while [ "$p" != / ]; do
        [ ! -L "$p" ] || exit 82
        p=${p%/*}
        [ -n "$p" ] || p=/
    done
}
'''
HASH_SCRIPT = SHELL_COMMON + r'''
while IFS= read -r rel; do
    dest="/app/$rel"
    check_path "$dest"
    if [ -f "$dest" ]; then
        hash=$(sha256sum "$dest")
        printf '%s\n' "${hash%% *}"
    elif [ -e "$dest" ]; then
        exit 83
    else
        printf '%s\n' MISSING
    fi
done
'''
WRITE_SCRIPT = SHELL_COMMON + r'''
dest="/app/$1"
check_path "$dest"
[ ! -e "$dest" ] || [ -f "$dest" ] || exit 83
parent=${dest%/*}
mkdir -p "$parent"
check_path "$dest"
tmp=$(mktemp "$parent/.aydra-sync-XXXXXX")
trap 'rm -f "$tmp"' EXIT HUP INT TERM
cat > "$tmp"
hash=$(sha256sum "$tmp")
[ "${hash%% *}" = "$2" ] || exit 84
chmod 0644 "$tmp"
mv -f "$tmp" "$dest"
trap - EXIT HUP INT TERM
hash=$(sha256sum "$dest")
printf '%s\n' "${hash%% *}"
'''

def hashes(cid, paths):
    output = docker('exec', '-i', '--user', '82:82', cid, 'sh', '-ec', HASH_SCRIPT, data=('\n'.join(paths)+'\n').encode('utf-8'), timeout=180).decode('ascii').splitlines() if paths else []
    if len(output) != len(paths) or any(v != 'MISSING' and not re.fullmatch('[0-9a-f]{64}', v) for v in output):
        raise SyncError('Inventaire des empreintes conteneur incomplet.')
    return dict(zip(paths, output))

def read_payload(repo, rel, digest):
    p = safe_local(repo, rel)
    if p is None:
        raise SourceChanged(f'Source disparue: {rel}')
    try:
        payload = p.read_bytes()
    except FileNotFoundError:
        raise SourceChanged(f'Source disparue: {rel}') from None
    if hashlib.sha256(payload).hexdigest() != digest:
        raise SourceChanged(f'Source modifiee pendant la preparation: {rel}')
    return payload

def write_payload(rel, digest, cid, payload):
    result = docker('exec', '-i', '--user', '82:82', cid, 'sh', '-ec', WRITE_SCRIPT, 'aydra-sync', rel, digest, data=payload).decode('ascii').strip()
    if result != digest:
        raise SyncError(f'Empreinte finale incorrecte: {rel}')

def write_file(repo, rel, digest, cid):
    write_payload(rel, digest, cid, read_payload(repo, rel, digest))


def worker_path(rel):
    # Ces vues sont les points d'entree HTTP de connexion ; les vues de documents
    # et leurs composants partages restent toujours traitees comme backend.
    web_views = ('resources/views/central/pages/auth/login.blade.php',
                 'resources/views/tenant/pages/auth/login.blade.php',
                 'resources/views/central/pages/admin/countries/index.blade.php',
                 'resources/views/central/pages/admin/geography/index.blade.php')
    return rel not in web_views and not rel.startswith(('resources/css/', 'resources/js/'))


def settle_manifest(scan, current, timeout=5.0, delay=0.5):
    """Regrouper les sauvegardes proches sans recopier une source instable."""
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        time.sleep(delay)
        latest = scan(current)
        if latest == current:
            return latest
        current = latest
    raise SourcesUnstable('Sources encore instables ; nouvelle tentative au prochain cycle.')


def missing_parents(cid, paths):
    parents = sorted({str(parent) for rel in paths for parent in PurePosixPath(rel).parents
                      if len(parent.parts) > 1}, key=lambda p: (p.count('/'), p))
    if not parents:
        return []
    code = SHELL_COMMON + r''' 
while IFS= read -r rel; do
    dest="/app/$rel"
    check_path "$dest"
    if [ -d "$dest" ]; then
        printf '%s\n' PRESENT
    elif [ -e "$dest" ]; then
        exit 85
    else
        printf '%s\n' MISSING
    fi
done
'''
    values = docker('exec', '-i', '--user', '82:82', cid, 'sh', '-ec', code,
                    data=('\n'.join(parents)+'\n').encode('utf-8')).decode('ascii').splitlines()
    if len(values) != len(parents) or any(v not in ('PRESENT', 'MISSING') for v in values):
        raise SyncError('Inventaire des dossiers incomplet.')
    return [p for p, v in zip(parents, values) if v == 'MISSING']


def make_archive(files, directories):
    if sum(map(len, files.values())) > 64 * 1024 * 1024:
        raise SyncError('Lot trop volumineux: reconstruction explicite necessaire.')
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode='w', format=tarfile.PAX_FORMAT) as tar:
        for name in directories:
            validate_rel(name)
            if name.split('/')[0] not in ROOTS:
                raise SyncError('Dossier hors perimetre.')
            info = tarfile.TarInfo(name)
            info.type = tarfile.DIRTYPE
            info.mode, info.uid, info.gid = 0o755, 82, 82
            tar.addfile(info)
        for name, data in files.items():
            validate_rel(name)
            if not allowed(name):
                raise SyncError('Fichier hors perimetre.')
            info = tarfile.TarInfo(name)
            info.mode, info.uid, info.gid = 0o644, 82, 82
            info.size = len(data)
            info.mtime = int(time.time())
            tar.addfile(info, io.BytesIO(data))
    return buf.getvalue()


def verify_stopped_file(cid, rel, digest):
    raw = docker('cp', '-a', f'{cid}:/app/{rel}', '-', timeout=120)
    with tarfile.open(fileobj=io.BytesIO(raw), mode='r:*') as tar:
        entries = tar.getmembers()
        if (len(entries) != 1 or not entries[0].isreg() or
                PurePosixPath(entries[0].name).name != PurePosixPath(rel).name or
                entries[0].uid != 82 or entries[0].gid != 82 or entries[0].mode & 0o777 != 0o644):
            raise SyncError('Metadonnees de destination inattendues: ' + ascii(rel))
        if hashlib.sha256(tar.extractfile(entries[0]).read()).hexdigest() != digest:
            raise SyncError('Empreinte incorrecte avant redemarrage: ' + ascii(rel))


def wait_workers(containers, services):
    deadline = time.monotonic() + 100
    while time.monotonic() < deadline:
        ready = True
        for service in services:
            cid, image = containers[service]
            actual_cid, actual_image, state = inspect_service(service, cid, include_state=True)
            if (actual_cid, actual_image) != (cid, image):
                raise SyncError('Identite worker modifiee: ' + service)
            if service == 'horizon' and 'Health' not in state:
                raise SyncError('Healthcheck Horizon absent.')
            if state.get('Health', {}).get('Status', 'healthy') != 'healthy':
                ready = False
        if ready:
            return
        time.sleep(0.5)
    raise SyncError('Sante worker non confirmee apres redemarrage.')


def sync_batch(repo, containers, known, manifest, reload_workers, phase=lambda *_: None):
    phase('preparation', [])
    pending = {}
    payloads = {}
    for service in containers:
        pending[service] = [rel for rel, (_, digest) in manifest.items()
                            if (service not in WORKERS or not reload_workers or worker_path(rel))
                            and known[service].get(rel) != digest]
        for rel in pending[service]:
            if rel not in payloads:
                payloads[rel] = read_payload(repo, rel, manifest[rel][1])
    affected = [s for s in ('scheduler', 'horizon', 'provisioning') if reload_workers and pending.get(s)]
    archives = {}
    for service in affected:
        phase('identite_conteneur', [service])
        cid, image = containers[service]
        if inspect_service(service, cid) != (cid, image):
            raise SyncError('Identite worker modifiee.')
        paths = pending[service]
        phase('verification_chemins', [service])
        hashes(cid, paths)  # Validate target paths and reject symlinks while still running.
        phase('creation_archive', [service])
        archives[service] = make_archive({r: payloads[r] for r in paths}, missing_parents(cid, paths))
    # Never change live worker code in this mode. No blanket queue flush or forced kill.
    try:
        for service in affected:
            cid, image = containers[service]
            print(f'RELOAD {service}: SIGTERM, attente des jobs (330s max).', flush=True)
            if inspect_service(service, cid) != (cid, image):
                raise SyncError('Identite worker modifiee.')
            phase('arret', [service])
            # Docker stop sends SIGKILL after its timeout; never force an active job.
            docker('kill', '--signal', 'SIGTERM', cid)
            deadline = time.monotonic() + 330
            while True:
                state = json.loads(docker('inspect', '--type', 'container', cid))[0]['State']
                if not state['Running']:
                    break
                if time.monotonic() >= deadline:
                    raise SyncError(f'Arret gracieux non termine: {service}.')
                time.sleep(2)
            if state['Running'] or state['ExitCode'] != 0 or state['OOMKilled']:
                raise SyncError(f'Arret non gracieux: {service}.')
        for service in affected:
            phase('copie_worker', [service])
            cid, image = containers[service]
            if inspect_service(service, cid, running=False) != (cid, image):
                raise SyncError('Identite worker modifiee ou redemarrage inattendu.')
            docker('cp', '-a', '-', f'{cid}:/app', data=archives[service], timeout=180)
            phase('verification_copie_worker', [service])
            for rel in pending[service]:
                verify_stopped_file(cid, rel, manifest[rel][1])
                print(f'SYNC {service}: ' + ascii(rel), flush=True)
        for service, (cid, image) in containers.items():
            if service in affected or not pending[service]:
                continue
            if inspect_service(service, cid) != (cid, image):
                raise SyncError(f'Conteneur modifie: {service}')
            phase('copie', [service])
            for rel in pending[service]:
                write_payload(rel, manifest[rel][1], cid, payloads[rel])
                print(f'SYNC {service}: ' + ascii(rel), flush=True)
        for service in reversed(affected):
            phase('redemarrage', [service])
            # Scheduler is last to resume.
            cid, image = containers[service]
            if inspect_service(service, cid, running=False) != (cid, image):
                raise SyncError('Identite worker modifiee ou redemarrage inattendu.')
            docker('start', cid)
        if affected:
            phase('verification_workers', affected)
            wait_workers(containers, affected)
            print('RELOAD OK: ' + ', '.join(affected), flush=True)
        for service, paths in pending.items():
            for rel in paths:
                known[service][rel] = manifest[rel][1]
    except BaseException:
        if affected:
            print('LOT INTERROMPU: certains workers DEV peuvent rester arretes ou partiellement mis a jour. Ne pas relancer automatiquement. Inspecter aydra.ps1 status.', file=sys.stderr, flush=True)
        raise


@contextlib.contextmanager
def exclusive_lock(path):
    if os.name != 'nt':
        raise SyncError('Ce pilote est destine a Windows.')
    from ctypes import wintypes
    k = ctypes.WinDLL('kernel32', use_last_error=True)
    k.CreateFileW.argtypes = [wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD, wintypes.LPVOID, wintypes.DWORD, wintypes.DWORD, wintypes.HANDLE]
    k.CreateFileW.restype = wintypes.HANDLE
    k.CloseHandle.argtypes = [wintypes.HANDLE]
    k.CloseHandle.restype = wintypes.BOOL
    if path.exists() and (path.is_symlink() or getattr(path.lstat(), 'st_file_attributes', 0) & 0x400):
        raise SyncError('Verrou non regulier.')
    # Same exclusive-sharing policy as the PowerShell launcher.
    handle = k.CreateFileW(str(path), 0xC0000000, 0, None, 4, 0x80, None)
    if handle in (None, ctypes.c_void_p(-1).value):
        raise SyncError('Verrou DEV indisponible. Arreter Watch avant de continuer.')
    try:
        yield
    finally:
        k.CloseHandle(handle)

def sync_with_marker(repo, containers, known, manifest, reload_workers, marker):
    pending = any(known[service].get(rel) != value[1]
                  for service in containers for rel, value in manifest.items()
                  if service not in WORKERS or not reload_workers or worker_path(rel))
    if not pending:
        return
    # This marker belongs to a private profile, never to the Git repository.
    # Keep it on any interrupted/failed batch; no automatic recovery or forced restart.
    started = time.monotonic()
    batch = {'mode': 'dev', 'pid': os.getpid(), 'started_at': time.time(),
             'batch_id': os.urandom(16).hex(), 'phase': 'initialisation', 'services': []}
    previous = [started]
    def phase(name, services):
        now = time.monotonic()
        LOGGER.info('lot=%s phase_precedente=%s duree_ms=%.0f services=%s',
                    batch['batch_id'], batch['phase'], (now - previous[0]) * 1000,
                    ','.join(batch['services']))
        previous[0] = now
        batch['phase'], batch['services'] = name, services
        with marker.open('r+', encoding='utf-8') as stream:
            stream.seek(0)
            json.dump(batch, stream)
            stream.truncate()
            stream.flush()
            os.fsync(stream.fileno())
        print(f'PHASE {name}: {time.monotonic() - started:.3f} s', flush=True)
    try:
        with marker.open('x', encoding='utf-8') as stream:
            json.dump(batch, stream)
            stream.flush()
            os.fsync(stream.fileno())
    except FileExistsError:
        raise SyncError('Lot DEV precedent incomplet. Inspection manuelle requise.') from None
    try:
        sync_batch(repo, containers, known, manifest, reload_workers, phase)
        phase('finalisation', [])
    except BaseException as exc:
        # Only this typed error in preparation is proven to precede Docker writes.
        # Do not clear a marker after a security failure or any later phase.
        if isinstance(exc, SourceChanged) and batch['phase'] == 'preparation':
            assert_no_data_incident(marker.parent)
            if json.loads(marker.read_text(encoding='utf-8')) != batch:
                raise SyncError('Marqueur modifie; recuperation refusee.') from exc
            archive = marker.with_name('dev-sync-aborted-' + batch['batch_id'] + '.json')
            if archive.exists() or archive.is_symlink():
                raise SyncError('Archive deja presente; marqueur conserve.') from exc
            LOGGER.warning('lot=%s phase=preparation resultat=abandon_sans_mutation cause=%s',
                           batch['batch_id'], ascii(str(exc)))
            marker.rename(archive)
            raise
        LOGGER.error('lot=%s phase=%s erreur=%s marqueur=conserve',
                     batch['batch_id'], batch['phase'], type(exc).__name__)
        batch['last_error'] = type(exc).__name__
        try:
            phase(batch['phase'], batch['services'])
        except OSError:
            LOGGER.error('lot=%s erreur=ecriture_marqueur', batch['batch_id'])
        if isinstance(exc, KeyboardInterrupt):
            raise SyncError('Lot interrompu. Marqueur conserve; inspecter status.') from None
        raise
    marker.unlink()
    LOGGER.info('lot=%s resultat=termine duree_ms=%.0f', batch['batch_id'], (time.monotonic() - started) * 1000)


def retry_source_batch(repo, containers, known, manifest, reload_workers, marker, build):
    baseline = manifest
    for attempt in range(1, 5):
        if STOP_REQUESTED:
            return None
        if attempt > 1 and fingerprint(repo) != build:
            raise SyncError('Entrees de build modifiees; reconstruction requise.')
        try:
            sync_with_marker(repo, containers, known, manifest, reload_workers, marker)
            return manifest
        except SourceChanged as exc:
            if marker.exists() or marker.is_symlink():
                raise
            LOGGER.warning('tentative=%d/4 cause=%s', attempt, ascii(str(exc)))
            if attempt == 4 or STOP_REQUESTED:
                break
            time.sleep(0.25 * attempt)
            try:
                manifest = settle_manifest(lambda cache: source_manifest(repo), source_manifest(repo))
            except SourcesUnstable:
                break
            if set(baseline) - set(manifest):
                raise ReconciliationRequired('Source retiree pendant preparation; reconstruction requise.')
    print('Sources en cours de modification; synchronisation reportee au prochain cycle.', flush=True)
    return None


def recovery_snapshot(repo, root, marker):
    if marker.is_symlink() or not marker.is_file() or getattr(marker.lstat(), 'st_file_attributes', 0) & 0x400:
        raise SyncError('Marqueur absent ou non regulier.')
    data = json.loads(marker.read_text(encoding='utf-8'))
    if (not isinstance(data, dict) or data.get('mode') != 'dev' or
            not isinstance(data.get('pid'), int) or data['pid'] <= 0 or
            not isinstance(data.get('started_at'), (int, float)) or
            not re.fullmatch('[0-9a-f]{32}', str(data.get('batch_id', ''))) or
            not isinstance(data.get('phase'), str) or not isinstance(data.get('services'), list) or
            any(service not in WORKERS and service not in SERVICES for service in data['services'])):
        raise SyncError('Marqueur invalide : inspection manuelle requise.')
    record = safe_local(root, 'dev/build-fingerprint.txt')
    if record is None:
        raise SyncError('Empreinte de build absente.')
    expected = build_fingerprint(repo)
    if record.read_text(encoding='utf-8').strip() != expected:
        raise SyncError('Entrees de build modifiees : reconstruction controlee requise.')
    local = source_manifest(repo)
    if not local:
        raise SyncError('Inventaire source vide.')
    containers = {service: inspect_service(service) for service in {**SERVICES, **WORKERS}}
    for service, (cid, image) in containers.items():
        # Refuse symlinks and any regular file outside the managed source set.
        script = "set -eu; cd /app; for d in app routes resources; do [ -d \"$d\" ] || exit 1; done; if find app routes resources -type l -print -quit | grep -q .; then exit 1; fi; find app routes resources -type f -print0"
        remote = set(docker('exec', '--user', '82:82', cid, 'sh', '-ec', script, timeout=180).decode('utf-8', 'strict').split('\0')) - {''}
        for rel in remote:
            validate_rel(rel)
        remote = {rel for rel in remote if allowed(rel)}
        extra = remote - set(local)
        if extra:
            raise SyncError(f'{service}: {len(extra)} fichiers distants supplementaires ; reconciliation manuelle requise.')
        required = sorted(rel for rel in local if service not in WORKERS or worker_path(rel))
        remote_hashes = hashes(cid, required)
        differences = [rel for rel in required if remote_hashes.get(rel) != local[rel][1]]
        if differences:
            raise SyncError(f'{service}: {len(differences)} fichiers absents ou differents ; aucune modification effectuee.')
        if inspect_service(service, cid) != (cid, image):
            raise SyncError('Identite du conteneur modifiee pendant le controle.')
    wait_workers(containers, list(WORKERS))
    docker('exec', containers['horizon'][0], '/usr/local/bin/aydra-with-secrets', 'php', 'artisan', 'aydra:horizon-health', '--no-interaction')
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    request = urllib.request.Request(
        'http://127.0.0.1:8080/up',
        headers={'Host': 'aydra-dev.localhost:8080'},
    )
    with opener.open(request, timeout=10) as response:
        if response.status != 200:
            raise SyncError('Verification HTTP DEV impossible.')
    return data, local, containers


def assert_no_data_incident(root):
    # Called inside the official lock protocol, including direct Python entrypoints.
    for name in ('a6-prepare-incomplete.json', 'a6-maintenance-incomplete.json'):
        try:
            (root / name).lstat()
        except FileNotFoundError:
            continue
        raise SyncError('Incident de donnees non resolu: ' + name)


def recover_dev(repo, root):
    marker = root / 'dev-sync-incomplete.json'
    with exclusive_lock(root / 'operation.lock'), exclusive_lock(root / 'dev-watch.lock'):
        assert_no_data_incident(root)
        data, local, containers = recovery_snapshot(repo, root, marker)
        print(f"Lot {data['batch_id']} : sources et {len(containers)} conteneurs verifies ; aucune ecriture effectuee.", flush=True)
        if input('Archiver le marqueur apres un nouveau controle ? Taper RECOVER : ').strip() != 'RECOVER':
            print('Annule : marqueur conserve.', flush=True)
            return
        assert_no_data_incident(root)
        new_data, new_local, new_containers = recovery_snapshot(repo, root, marker)
        if new_data != data or new_local != local or new_containers != containers:
            raise SyncError('Etat modifie pendant la confirmation ; marqueur conserve.')
        archive = root / ('dev-sync-recovered-' + data['batch_id'] + '.json')
        if archive.exists() or archive.is_symlink():
            raise SyncError('Archive existante ; marqueur conserve.')
        assert_no_data_incident(root)
        marker.rename(archive)
        print('Marqueur archive ; aucune donnee ni aucun conteneur modifie.', flush=True)


def verify_rebuilt(repo, root):
    assert_no_data_incident(root)
    marker = root/'dev-sync-incomplete.json'
    if recovery_snapshot(repo, root, marker) != recovery_snapshot(repo, root, marker):
        raise SyncError('Sources ou conteneurs modifies pendant la verification.')

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repo', required=True, type=Path)
    parser.add_argument('--managed-stop', action='store_true')
    parser.add_argument('--interval', type=float, default=2.0)
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument('--with-workers', action='store_true', help='Pilote complet app/routes/resources avec arret gracieux des workers')
    modes.add_argument('--check-only', action='store_true', help='Inventaire local sans Docker, sans verrou et sans transfert')
    modes.add_argument('--recover', action='store_true', help='Controle et archivage explicite du marqueur DEV')
    modes.add_argument('--verify-rebuilt', action='store_true', help=argparse.SUPPRESS)
    modes.add_argument('--detect-extra', action='store_true', help=argparse.SUPPRESS)
    modes.add_argument('--build-fingerprint', action='store_true', help=argparse.SUPPRESS)
    parser.add_argument('--expect-clean', action='store_true', help=argparse.SUPPRESS)
    args = parser.parse_args()

    if args.managed_stop:
        if not args.with_workers:
            raise SyncError('Managed stop requires --with-workers.')

        def listen_for_stop():
            # STOP or closed parent pipe requests a graceful exit.
            sys.stdin.readline()
            request_stop(None, None)

        threading.Thread(
            target=listen_for_stop,
            daemon=True,
            name='aydra-stop-listener',
        ).start()
    if not 1 <= args.interval <= 60:
        raise SyncError('Intervalle autorise: 1 a 60 secondes.')
    repo = args.repo.resolve(strict=True)
    if Path(git(repo, 'rev-parse', '--show-toplevel').decode().strip()).resolve() != repo or not (repo/'aydra.ps1').is_file():
        raise SyncError('Racine du projet Aydra non confirmee.')
    if args.build_fingerprint:
        print(build_fingerprint(repo))
        return
    if args.check_only:
        manifest = source_manifest(repo)
        fingerprint(repo)
        if not manifest:
            raise SyncError('Aucune source autorisee trouvee.')
        unicode_paths = [rel for rel in manifest if not rel.isascii()]
        print(f'Inventaire: {len(manifest)} fichiers autorises.')
        print(f'Noms Unicode: {len(unicode_paths)}.')
        for rel in unicode_paths[:5]:
            print('Exemple: ' + ascii(rel))
        print('CHECK OK - aucun transfert, aucune modification.', flush=True)
        return
    if args.detect_extra:
        current = source_manifest(repo)
        if not current:
            raise SyncError('Aucune source autorisee trouvee.')
        for service in {**SERVICES, **WORKERS}:
            cid, image = inspect_service(service)
            check_remote_extras(service, remote_paths(cid), current)
            if inspect_service(service, cid) != (cid, image):
                raise SyncError('Identite du conteneur modifiee pendant le controle.')
        return
    root = Path(os.environ['LOCALAPPDATA']) / 'AydraDocker'
    if not (root/'dev'/'initialized.json').is_file():
        raise SyncError('Profil DEV non initialise.')
    if args.recover:
        recover_dev(repo, root)
        return
    if args.verify_rebuilt:
        verify_rebuilt(repo, root)
        print('Reconstruction DEV verifiee.', flush=True)
        return
    # Hold operation lock while acquiring watch lock, then release operation lock.
    # The watch lock remains held for the entire session.
    with contextlib.ExitStack() as stack:
        with exclusive_lock(root/'operation.lock'):
            stack.enter_context(exclusive_lock(root/'dev-watch.lock'))
            assert_no_data_incident(root)
        configure_logging(root)
        LOGGER.info('session=%s pid=%s resultat=demarrage', os.urandom(16).hex(), os.getpid())
        marker = root/'dev-sync-incomplete.json'
        if marker.exists() or marker.is_symlink():
            raise SyncError('Lot DEV precedent incomplet. Inspection manuelle requise.')
        reload_workers = args.with_workers
        selected = {**SERVICES, **WORKERS} if reload_workers else SERVICES
        containers = {s: inspect_service(s) for s in selected}
        build = fingerprint(repo)
        record = safe_local(root, 'dev/build-fingerprint.txt')
        if record is None or record.read_text(encoding='utf-8').strip() != build_fingerprint(repo):
            raise SyncError('Entrees de build modifiees ou empreinte ancienne : revue et reconstruction explicites requises.')
        def scan(cache=None):
            return source_manifest(repo, cache)
        current = scan()
        if not current:
            raise SyncError('Aucune source autorisee trouvee.')
        known = {}
        for service, (cid, _) in containers.items():
            check_remote_extras(service, remote_paths(cid), current)
            known[service] = hashes(cid, sorted(rel for rel in current if not reload_workers or service not in WORKERS or worker_path(rel)))
            if args.expect_clean:
                verify_clean_manifest(service, known[service], current, reload_workers)
        def sync(manifest):
            return retry_source_batch(repo, containers, known, manifest, reload_workers, marker, build)
        print(f'Initialisation: {len(current)} fichiers autorises; services: {", ".join(selected)}.', flush=True)
        if STOP_REQUESTED:
            return
        if fingerprint(repo) != build:
            raise SyncError('Entrees de build modifiees. Arret pour revue/rebuild explicite.')
        initial = sync(current)
        if initial is not None:
            current = initial
        if STOP_REQUESTED:
            return
        print('AYDRA SYNC ACTIF - Ctrl+C pour arreter. Aucun rebuild.', flush=True)
        if reload_workers:
            print('SYNCHRONISATION: fichiers verifies avant redemarrage; pas de suppression ni config/public/database. Pas de navigation metier pendant les lots.', flush=True)
        else:
            print('Pilote: pas de suppression, pas de reload workers, pas de config/public/database.', flush=True)
        iteration = 0
        build_cache = {}
        while not STOP_REQUESTED:
            time.sleep(args.interval)
            if STOP_REQUESTED:
                break
            iteration += 1
            if fingerprint(repo, None if iteration % 30 == 0 else build_cache) != build:
                raise SyncError('Entrees de build modifiees. Arret pour revue/rebuild explicite.')
            latest = scan(None if iteration % 30 == 0 else current)
            if latest != current:
                try:
                    latest = settle_manifest(scan, latest)
                except SourcesUnstable:
                    LOGGER.info('Sources instables; prochain cycle sans transfert.')
                    continue
                if fingerprint(repo) != build:
                    raise SyncError('Entrees de build modifiees. Arret pour revue/rebuild explicite.')
            removed = set(current) - set(latest)
            if removed:
                raise ReconciliationRequired(f'{len(removed)} fichier(s) retire(s). Reconstruction requise.')
            # Les identites sont recontrolees dans sync_batch avant toute ecriture.
            # Aucun appel Docker n'est necessaire lorsque rien ne doit etre copie.
            if STOP_REQUESTED:
                break
            applied = sync(latest)
            if applied is not None:
                current = applied

        print('Synchronisation arretee proprement.', flush=True)

if __name__ == '__main__':
    try:
        # Defer Ctrl+C only for the regular full synchronization.
        if '--with-workers' in sys.argv:
            signal.signal(signal.SIGINT, request_stop)
        main()
    except KeyboardInterrupt:
        print('\nSynchronisation arretee. Conteneurs conserves.', flush=True)
    except ReconciliationRequired as exc:
        print('RECONCILIATION DEV REQUISE: ' + str(exc).encode('ascii', 'backslashreplace').decode('ascii'), file=sys.stderr)
        sys.exit(42)
    except (SyncError, OSError, ValueError, KeyError, UnicodeError) as exc:
        message = str(exc) if isinstance(exc, SyncError) else type(exc).__name__
        print('AYDRA SYNC ARRETE: ' + message.encode('ascii', 'backslashreplace').decode('ascii'), file=sys.stderr)
        sys.exit(1)
