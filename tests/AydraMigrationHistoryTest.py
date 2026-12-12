import copy
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('history', Path(__file__).resolve().parents[1] / 'deployment/docker/AydraMigrationHistory.py')
history = importlib.util.module_from_spec(spec)
spec.loader.exec_module(history)
SERVER = '12345678-1234-1234-1234-123456789abc'
TENANT = '12345678-1234-1234-1234-123456789def'
A, B, C = '2026_01_01_a', '2026_01_02_b', '2026_01_03_c'
H, J = 'a' * 64, 'b' * 64


class HistoryTest(unittest.TestCase):
    def setUp(self):
        self.local = {'central': {A: H, B: J}, 'tenant': {A: H, B: J, C: H}}
        self.inventory = {'version': 1, 'source': 'code_present_dans_image', 'server_uuid': SERVER,
                          'hashes_are_application_proof': False, 'orphan_visibility': 'visible_schemas_only',
                          'central': self.entry('central', self.local['central'], [A]), 'tenants': [], 'orphans': []}
        self.registry = {'version': 1, 'mode': 'dev', 'server_uuid': SERVER, 'databases': {
            'central': {'tenant_uuid': None, 'migrations': {A: {'sha256': H, 'evidence': 'observed_application'}}}}}

    def entry(self, db, files, applied):
        return {'database': db, 'applied': applied, 'pending': sorted(set(files) - set(applied)),
                'unknown': sorted(set(applied) - set(files)), 'current_sha256': copy.deepcopy(files),
                'historical_hashes': 'unverified'}

    def tenant(self, applied, version=B):
        entry = self.entry('boutique', self.local['tenant'], applied)
        entry.update(tenant_uuid=TENANT, schema_version=version, archived=True, exists=True,
                     open_deployments=0, divergences=[])
        self.inventory['tenants'].append(entry)
        return entry

    def compare(self, registry=None):
        return history.compare(self.inventory, self.local, SERVER, registry)

    def test_missing_history_never_self_enrolls(self):
        before = copy.deepcopy(self.inventory)
        result = self.compare()
        self.assertEqual(result['databases'][0]['migrations'], {A: 'historical_unverified', B: 'pending'})
        self.assertTrue(result['blockers'])
        self.assertFalse(result['execution_authorized'])
        self.assertEqual(before, self.inventory)

    def test_verified_and_pending(self):
        result = self.compare(self.registry)
        self.assertEqual(result['databases'][0]['migrations'], {A: 'verified_against_registry', B: 'pending'})
        self.assertEqual(result['blockers'], [])
        self.assertFalse(result['execution_authorized'])

    def test_modified(self):
        self.local['central'][A] = J
        self.assertEqual(self.compare(self.registry)['databases'][0]['migrations'][A], 'applied_modified')

    def test_deleted_and_unknown(self):
        del self.local['central'][A]
        self.assertEqual(self.compare(self.registry)['databases'][0]['migrations'][A], 'applied_deleted')
        self.assertEqual(self.compare()['databases'][0]['migrations'][A], 'applied_unknown_file')

    def test_registry_from_other_server_refused(self):
        self.registry['server_uuid'] = TENANT
        with self.assertRaises(history.HistoryError):
            self.compare(self.registry)

    def test_inventory_from_other_server_refused(self):
        self.inventory['server_uuid'] = TENANT
        with self.assertRaises(history.HistoryError):
            self.compare()

    def test_gap_before_schema_version(self):
        self.tenant([B])
        self.assertIn('migration_gap_through_schema_version', self.compare()['databases'][1]['issues'])

    def test_tenant_identity_mismatch(self):
        self.tenant([A, B])
        self.registry['databases']['boutique'] = {'tenant_uuid': SERVER, 'migrations': {}}
        with self.assertRaises(history.HistoryError):
            self.compare(self.registry)

    def test_missing_orphan_open_deployment(self):
        entry = self.tenant([])
        entry['exists'] = False
        entry['open_deployments'] = 1
        self.inventory['orphans'] = ['orphan']
        result = self.compare()
        self.assertIn('orphan_database:orphan', result['blockers'])
        self.assertIn('boutique:open_deployment', result['blockers'])
        self.assertIn('boutique:database_missing_or_not_visible', result['blockers'])

    def test_image_differences(self):
        self.local['central'][B] = H
        self.assertIn('central:image_sources_differ', self.compare(self.registry)['blockers'])

    def test_missing_applied_row(self):
        self.inventory['central'] = self.entry('central', self.local['central'], [])
        self.assertEqual(self.compare(self.registry)['databases'][0]['migrations'][A], 'history_without_applied_row')

    def test_inconsistent_inventory(self):
        self.inventory['central']['pending'] = []
        with self.assertRaises(history.HistoryError):
            self.compare()

    def test_duplicate_json_keys(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / 'duplicate.json'
            path.write_text('{"version":1,"version":2}')
            with self.assertRaises(history.HistoryError):
                history.load_json(path)

    def test_local_manifest(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            (root / 'aydra.ps1').touch()
            for scope in ('central', 'tenant'):
                directory = root / 'database' / 'migrations' / scope
                directory.mkdir(parents=True)
                (directory / (A + '.php')).write_bytes(b'abc')
            self.assertEqual(history.local_manifest(root)['tenant'][A], history.hashlib.sha256(b'abc').hexdigest())


if __name__ == '__main__':
    unittest.main()
