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


# AYDRA LOCAL DEV DEMO AUTO-QUALIFICATION v2
# This is a local development trust policy, not an audited-source attestation.
# A7, its allowlist, A9 incident/history checks and container hash checks are unchanged.
LOCAL_DEMO = 'database/seeders/Central/LocalStorefrontDemoSeeder.php'
LOCAL_DEMO_GUARD = "    public function run(): void\n    {\n        DemoDeliveryIsolation::run(fn () => $this->runDemo());\n    }\n\n    private function runDemo(): void\n    {\n        $central = DB::connection(config('tenancy.database.central_connection'));\n        if (! app()->runningInConsole() || ! app()->environment('local') || tenancy()->initialized\n            || config('tenancy.isolation_mode') !== 'dev' || config('app.url') !== 'http://aydra-dev.localhost:8080'\n            || config('tenancy.saas_base_domain') !== 'aydra-dev.localhost'\n            || $central->getDriverName() !== 'mysql' || $central->getConfig('host') !== 'mysql'\n            || $central->getConfig('username') !== 'aydra_dev_provisioning' || $central->getDatabaseName() !== 'aydra'\n            || config('mail.default') !== 'array' || $this->command === null || $central->transactionLevel() !== 0) {\n            throw new LogicException('Seeder réservé à Docker DEV local, connexion provisioning aydra et mail array.');\n        }\n"
LOCAL_DEMO_GUARD_STABLE = "    public function run(): void\n    {\n        DemoDeliveryIsolation::run(fn () => $this->runDemo());\n    }\n\n    private function runDemo(): void\n    {\n        $central = DB::connection(config('tenancy.database.central_connection'));\n        $mode = getenv('AYDRA_DEMO_MODE');\n        $devMode = $mode === false || $mode === '' || in_array($mode, ['probe', 'auto'], true);\n        $stableMode = in_array($mode, ['stable-local-probe', 'stable-local-auto'], true);\n        $stableUrl = parse_url((string) config('app.url'));\n        $stableRelease = getenv('AYDRA_STABLE_LOCAL_RELEASE_SHA');\n        $stableRuntimeVerified = $stableMode\n            && app()->environment('local')\n            && config('tenancy.isolation_mode') === 'stable'\n            && is_array($stableUrl)\n            && ($stableUrl['scheme'] ?? null) === 'http'\n            && ($stableUrl['host'] ?? null) === 'aydra.localhost'\n            && ! (isset($stableUrl['user']) || isset($stableUrl['pass']) || isset($stableUrl['path'])\n                || isset($stableUrl['query']) || isset($stableUrl['fragment']))\n            && config('tenancy.saas_base_domain') === 'aydra.localhost'\n            && $central->getDriverName() === 'mysql'\n            && $central->getConfig('host') === 'mysql'\n            && $central->getConfig('username') === 'aydra_stable_provisioning'\n            && $central->getDatabaseName() === 'aydra'\n            && is_string($stableRelease)\n            && preg_match('/\\A[a-f0-9]{40}\\z/D', $stableRelease) === 1;\n        $devRuntimeVerified = $devMode\n            && config('tenancy.isolation_mode') === 'dev'\n            && config('app.url') === 'http://aydra-dev.localhost:8080'\n            && config('tenancy.saas_base_domain') === 'aydra-dev.localhost'\n            && $central->getDriverName() === 'mysql'\n            && $central->getConfig('host') === 'mysql'\n            && $central->getConfig('username') === 'aydra_dev_provisioning'\n            && $central->getDatabaseName() === 'aydra';\n        if (! app()->runningInConsole() || ! app()->environment('local') || tenancy()->initialized\n            || (! $devRuntimeVerified && ! $stableRuntimeVerified)\n            || config('mail.default') !== 'array' || $this->command === null || $central->transactionLevel() !== 0) {\n            throw new LogicException('Seeder réservé au cycle DEV local ou au cycle STABLE local vérifié, avec connexion provisioning et mail array.');\n        }\n        $automatic = in_array($mode, ['probe', 'auto', 'stable-local-probe', 'stable-local-auto'], true);\n"
LOCAL_DEMO_ID_MARKERS = (
    "private const string OWNER_UUID = 'b8d2d152-f6c5-4b9b-88de-17677e295d2a';",
    "'slug' => 'demo-atlas'",
    "'slug' => 'demo-nova'",
    "'key' => '829911e2-f819-43f3-8254-b53a740bf4ad'",
    "'key' => 'c65d189e-99c8-4ec3-9c27-43a862d1c3df'",
)


def lint_demo_source(path):
    import os
    import shutil
    import subprocess
    candidates = [shutil.which('php.exe'), shutil.which('php')]
    if os.name == 'nt':
        candidates.insert(0, str(Path.home() / '.config/herd/bin/php85/php.exe'))
    found = False
    for executable in dict.fromkeys(x for x in candidates if x):
        if not Path(executable).is_file():
            continue
        try:
            result = subprocess.run([executable, '-n', '-l', str(path)],
                                    stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                                    stdin=subprocess.DEVNULL, timeout=30, check=False)
        except OSError:
            continue
        found = True
        if result.returncode == 0:
            return
    require(found, 'Local PHP CLI unavailable for DEV demo qualification (Herd PHP 8.5 or PATH)')
    raise ValueError('DEV demo PHP lint failed; startup refused')


def qualify_local_demo(repo, row):
    from AydraSeederAudit import POLICY, file_bytes
    from AydraSeederPlan import SPECS
    require(row.get('path') == LOCAL_DEMO
            and row.get('source_status') == 'modified_unreviewed'
            and row.get('category') == 'manual_review',
            'DEV demo qualification refused: unknown source state')
    rule = POLICY.get('Central/LocalStorefrontDemoSeeder.php')
    require(isinstance(rule, (tuple, list)) and len(rule) >= 2
            and rule[0] in ('dev_lifecycle_only', 'local_lifecycle_only'),
            'Unknown local demo policy; review required')
    guard = LOCAL_DEMO_GUARD if rule[0] == 'dev_lifecycle_only' else LOCAL_DEMO_GUARD_STABLE
    require('LocalStorefrontDemoSeeder' not in SPECS
            and all(spec.get('path') != LOCAL_DEMO for spec in SPECS.values()),
            'Demo seeder must remain excluded from A7')
    path = repo / LOCAL_DEMO
    raw = file_bytes(path)
    digest = hashlib.sha256(raw).hexdigest()
    require(digest == row.get('sha256'), 'DEV demo changed during source inventory')
    source = raw.decode('utf-8-sig').replace('\r\n', '\n')
    # Match the full observed runtime guard, not only the presence of a mode name.
    # Line wrapping and indentation do not affect the qualification.
    compact = lambda value: re.sub(r'\s+', ' ', value).strip()
    require(compact(source).count(compact(guard)) == 1
            and all(marker in source for marker in LOCAL_DEMO_ID_MARKERS),
            'DEV demo identity or lifecycle guard changed; manual review required')
    lint_demo_source(path)
    require(file_bytes(path) == raw, 'DEV demo changed during syntax check')
    return digest


def inputs(repo):
    report = audit(repo)
    # A7's exact source and dependency hashes are the authority for reviewed seeders.
    candidates = plan(repo)
    a7_sources = {
        'database/seeders/Central/' + item['name'] + '.php': item['sha256']
        for item in candidates['selected']
    }
    reviewed_sources = {
        'database/seeders/Central/FreePlanSeeder.php': '57b8ae93ca6c2090cc67ff18b4bafb917608fdaba41c5611b5875fc0c9ca5009',
        'database/seeders/Central/LandingPageQuotaFeatureSeeder.php': '94e9c7930eabec58e8611f88dc6ca97dfa26ae706200ca72ab5bce53fdf1e91c',
        # Exact reviewed orchestration changes for the shipping quota seeder.
        'database/seeders/Central/DockerInitialSeeder.php': '175a6e240fcd30fe22fe6d6a7deb5206fa10cb5663335e30dc2ea995facfd4c2',
        'database/seeders/DatabaseSeeder.php': '7fd4e0cf1edd436bcc95b5a015236371f116e22415de8bafddc76e2b4e168e90',
        **a7_sources,
    }
    bad = [r for r in report['seeders']
           if r['source_status'] != 'matches_audited_source'
           and not (r['source_status'] in ('modified_unreviewed', 'new_unreviewed')
                    and r.get('sha256') is not None and reviewed_sources.get(r['path']) == r['sha256'])]
    demo_hash = None
    if bad:
        # Only a modified, existing, explicitly local demo seeder is eligible.
        # New, missing or other modified seeders still fail closed.
        require(len(bad) == 1 and bad[0]['path'] == LOCAL_DEMO
                and bad[0]['source_status'] == 'modified_unreviewed',
                'Seeder review required: ' + ', '.join(r['path'] for r in bad))
        demo_hash = qualify_local_demo(repo, bad[0])
    hot = sorted((name, item[1]) for name, item in source_manifest(repo).items())
    data = [fingerprint(repo), hot, candidates, free_plan_qualification(repo)]
    if demo_hash is not None:
        from AydraSeederAudit import file_bytes
        require(hashlib.sha256(file_bytes(repo / LOCAL_DEMO)).hexdigest() == demo_hash,
                'DEV demo changed during startup fingerprint')
        # Exact bytes remain pinned to the A9 startup proof. No baseline mutation.
        data.append({'local_dev_demo_auto_qualified_sha256': demo_hash})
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
    for attempt in range(2):
        check_incident(root, recovery_sha)
        value = inputs(repo)
        selection = pending_plan(plan(repo), root / 'dev', server)
        require(not selection['selected'], 'Seeders still pending; startup refused')
        scan_free_plan_receipts(root / 'dev', server, free_plan_qualification(repo))
        if inputs(repo) == value:
            check_incident(root, recovery_sha)
            return value

    raise ValueError('Sources changed during startup verification')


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
    def test_a7_reviewed_source_is_qualified_by_its_exact_plan_hash(self):
        path = 'database/seeders/Central/SamexShippingRateSeeder.php'
        digest = 'a' * 64
        self.audit.return_value = {'seeders': [{'path': path, 'source_status': 'modified_unreviewed', 'sha256': digest}]}
        self.plan.return_value = {'selected': [{'name': 'SamexShippingRateSeeder', 'sha256': digest, 'signature': 'x'}]}
        self.assertRegex(inputs(self.repo), r'^[0-9a-f]{64}$')
        self.plan.return_value['selected'][0]['sha256'] = 'b' * 64
        self.assertRaisesRegex(ValueError, 'Seeder review required', inputs, self.repo)
        self.audit.return_value['seeders'][0]['source_status'] = 'new_unreviewed'
        self.assertRaisesRegex(ValueError, 'Seeder review required', inputs, self.repo)
    def test_local_demo_automatic_both_reviewed_policies(self):
        import tempfile
        from AydraSeederAudit import POLICY
        for policy, guard in (('dev_lifecycle_only', LOCAL_DEMO_GUARD),
                              ('local_lifecycle_only', LOCAL_DEMO_GUARD_STABLE)):
            with self.subTest(policy=policy), tempfile.TemporaryDirectory() as d:
                repo = Path(d)
                path = repo / LOCAL_DEMO
                path.parent.mkdir(parents=True)
                path.write_text(guard + '\n' + '\n'.join(LOCAL_DEMO_ID_MARKERS), encoding='utf-8')
                row = {'path': LOCAL_DEMO, 'source_status': 'modified_unreviewed',
                       'category': 'manual_review', 'sha256': hashlib.sha256(path.read_bytes()).hexdigest()}
                self.audit.return_value = {'seeders': [row]}
                with patch.dict(POLICY, {'Central/LocalStorefrontDemoSeeder.php': (policy, 'test only')}),                         patch(__name__ + '.lint_demo_source') as lint:
                    first = inputs(repo)
                    self.assertEqual(first, inputs(repo))
                    self.assertEqual(lint.call_count, 2)
                    path.write_bytes(path.read_bytes() + b'\n')
                    self.assertRaisesRegex(ValueError, 'changed during source inventory', inputs, repo)
                    row['sha256'] = hashlib.sha256(path.read_bytes()).hexdigest()
                    self.assertNotEqual(first, inputs(repo))
                    path.write_text('guard removed', encoding='utf-8')
                    row['sha256'] = hashlib.sha256(path.read_bytes()).hexdigest()
                    self.assertRaisesRegex(ValueError, 'identity or lifecycle guard changed', inputs, repo)

    def test_reviewed_v11_1_free_plan_and_local_demo_are_independently_qualified(self):
        import tempfile
        from AydraSeederAudit import POLICY
        from AydraSeederPlan import FREE_PLAN_SOURCES
        free_path = 'database/seeders/Central/FreePlanSeeder.php'
        reviewed = '57b8ae93ca6c2090cc67ff18b4bafb917608fdaba41c5611b5875fc0c9ca5009'
        self.assertEqual(FREE_PLAN_SOURCES[free_path], reviewed)
        with tempfile.TemporaryDirectory() as d:
            repo = Path(d)
            path = repo / LOCAL_DEMO
            path.parent.mkdir(parents=True)
            path.write_text(LOCAL_DEMO_GUARD_STABLE + '\n' + '\n'.join(LOCAL_DEMO_ID_MARKERS), encoding='utf-8')
            free = {'path': free_path, 'source_status': 'modified_unreviewed',
                    'category': 'manual_review', 'sha256': reviewed}
            demo = {'path': LOCAL_DEMO, 'source_status': 'modified_unreviewed',
                    'category': 'manual_review', 'sha256': hashlib.sha256(path.read_bytes()).hexdigest()}
            self.audit.return_value = {'seeders': [free, demo]}
            with patch.dict(POLICY, {'Central/LocalStorefrontDemoSeeder.php': ('local_lifecycle_only', 'test only')}), \
                    patch(__name__ + '.lint_demo_source') as lint:
                self.assertRegex(inputs(repo), r'^[0-9a-f]{64}$')
                lint.assert_called_once_with(path)
                free['sha256'] = '0' * 64
                self.assertRaisesRegex(ValueError, 'Seeder review required', inputs, repo)
                free['sha256'] = reviewed
                free['source_status'] = 'new_unreviewed'
                self.assertRaisesRegex(ValueError, 'Seeder review required', inputs, repo)
                free['source_status'] = 'modified_unreviewed'
                self.free.side_effect = ValueError('FreePlanUpgrade source changed')
                self.assertRaisesRegex(ValueError, 'FreePlanUpgrade source changed', inputs, repo)

    def test_auto_demo_rejects_unknown_policy_and_crossed_guard(self):
        import tempfile
        from AydraSeederAudit import POLICY
        with tempfile.TemporaryDirectory() as d:
            repo = Path(d)
            path = repo / LOCAL_DEMO
            path.parent.mkdir(parents=True)
            path.write_text(LOCAL_DEMO_GUARD + '\n' + '\n'.join(LOCAL_DEMO_ID_MARKERS), encoding='utf-8')
            self.audit.return_value = {'seeders': [{
                'path': LOCAL_DEMO, 'source_status': 'modified_unreviewed',
                'category': 'manual_review', 'sha256': hashlib.sha256(path.read_bytes()).hexdigest(),
            }]}
            with patch(__name__ + '.lint_demo_source') as lint:
                with patch.dict(POLICY, {'Central/LocalStorefrontDemoSeeder.php': ('unknown', 'test')}):
                    self.assertRaisesRegex(ValueError, 'Unknown local demo policy', inputs, repo)
                with patch.dict(POLICY, {'Central/LocalStorefrontDemoSeeder.php': ('local_lifecycle_only', 'test')}):
                    self.assertRaisesRegex(ValueError, 'identity or lifecycle guard changed', inputs, repo)
                lint.assert_not_called()

    def test_auto_demo_does_not_authorize_other_seeders(self):
        self.audit.return_value = {'seeders': [
            {'path': LOCAL_DEMO, 'source_status': 'modified_unreviewed'},
            {'path': 'database/seeders/Central/OtherSeeder.php', 'source_status': 'modified_unreviewed'},
        ]}
        self.assertRaises(ValueError, inputs, self.repo)
        for status in ('new_unreviewed', 'removed'):
            self.audit.return_value = {'seeders': [{'path': LOCAL_DEMO, 'source_status': status}]}
            self.assertRaises(ValueError, inputs, self.repo)

    def test_auto_demo_lint_failure_refuses(self):
        import tempfile
        from AydraSeederAudit import POLICY
        with tempfile.TemporaryDirectory() as d:
            repo = Path(d)
            path = repo / LOCAL_DEMO
            path.parent.mkdir(parents=True)
            path.write_text(LOCAL_DEMO_GUARD_STABLE + '\n' + '\n'.join(LOCAL_DEMO_ID_MARKERS), encoding='utf-8')
            self.audit.return_value = {'seeders': [{
                'path': LOCAL_DEMO, 'source_status': 'modified_unreviewed',
                'category': 'manual_review', 'sha256': hashlib.sha256(path.read_bytes()).hexdigest(),
            }]}
            with patch.dict(POLICY, {'Central/LocalStorefrontDemoSeeder.php': ('local_lifecycle_only', 'test')}),                     patch(__name__ + '.lint_demo_source', side_effect=ValueError('syntax')) as lint:
                self.assertRaisesRegex(ValueError, 'syntax', inputs, repo)
                lint.assert_called_once()

    def test_orphan(self):
        self.incident.return_value={'state':'orphan_started_journal','orphan_runs':['a']}; self.assertRaises(ValueError,check_incident,self.root)
    def test_ready(self): self.assertEqual(ready(self.repo,self.root,'server'),inputs(self.repo))
    def test_pending(self):
        self.pending.return_value={'selected':[{'name':'A'}]}; self.assertRaises(ValueError,ready,self.repo,self.root,'server')
    def test_free_plan_incident_refuses_startup(self):
        self.free_history.side_effect=ValueError('incomplete free plan'); self.assertRaises(ValueError,ready,self.repo,self.root,'server')
    def test_ready_retries_one_transient_source_change(self):
        self.hot.side_effect=[{}, {'app/A.php':((1,2,3),'z')}, {'app/A.php':((1,2,3),'z')}, {'app/A.php':((1,2,3),'z')}]
        self.assertRegex(ready(self.repo,self.root,'server'), r'^[0-9a-f]{64}$')
    def test_drift(self):
        self.hot.side_effect=[{}, {'app/A.php':((1,2,3),'z')}, {'app/A.php':((1,2,3),'z')}, {'app/A.php':((1,2,3),'y')}]
        self.assertRaisesRegex(ValueError, 'Sources changed during startup verification', ready,self.repo,self.root,'server')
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
