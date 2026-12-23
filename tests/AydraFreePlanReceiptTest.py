import importlib.util
import json
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'deployment' / 'docker'))
SPEC = importlib.util.spec_from_file_location('aydra_free_plan_test', ROOT / 'deployment' / 'docker' / 'AydraSeederPlan.py')
planner = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(planner)


class FreePlanReceiptTest(unittest.TestCase):
    def test_qualification_signature_is_deterministic_and_refuses_changed_source(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            path = root / 'source.php'
            path.write_bytes(b'qualified')
            sources = {'source.php': planner.digest(b'qualified')}
            with patch.object(planner, 'FREE_PLAN_SOURCES', sources):
                first = planner.free_plan_qualification(root)
                self.assertEqual(first, planner.free_plan_qualification(root))
                path.write_bytes(b'changed')
                with self.assertRaises(ValueError):
                    planner.free_plan_qualification(root)

    def test_landing_grant_evidence_strictly_validated(self):
        good = {'landing_pages': {'is_active': 1, 'limit': 3}, 'landing_page_urls_per_page': None}
        self.assertEqual(planner.validate_landing_grants(good), good)
        for bad in ({}, None, {'landing_pages': None},
                    dict(good, landing_pages={'is_active': True, 'limit': 3}),
                    dict(good, landing_pages={'is_active': 1, 'limit': -1}),
                    dict(good, landing_pages={'is_active': 1, 'limit': '3'})):
            with self.assertRaises(ValueError):
                planner.validate_landing_grants(bad)

    def test_v5_grant_evidence_requires_third_quota(self):
        old = {'landing_pages': None, 'landing_page_urls_per_page': None}
        new = dict(old, landing_pages_per_product={'is_active': 1, 'limit': None})
        self.assertEqual(planner.validate_landing_grants(new, per_product=True), new)
        with self.assertRaises(ValueError):
            planner.validate_landing_grants(old, per_product=True)
        with self.assertRaises(ValueError):
            planner.validate_landing_grants(new)

    def test_incomplete_free_operation_is_not_treated_as_success(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            run = 'a' * 32
            (folder / f'maintenance-{run}-started.json').write_text('{}', encoding='utf-8')
            (folder / f'maintenance-{run}-plan.json').write_text(json.dumps({'free_plan_upgrade': True}), encoding='utf-8')
            with self.assertRaisesRegex(ValueError, 'recovery required'):
                planner.scan_free_plan_receipts(folder, '12345678-1234-1234-1234-123456789abc', {'signature': 'b' * 64})

    def test_matching_and_changed_sources_are_distinguished_and_a7_is_ignored(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            run = 'a' * 32
            server = '12345678-1234-1234-1234-123456789abc'
            (folder / f'maintenance-{run}-started.json').write_text('{}', encoding='utf-8')
            (folder / f'maintenance-{run}-plan.json').write_text(json.dumps({'free_plan_upgrade': True}), encoding='utf-8')
            (folder / f'maintenance-{run}-completed.json').write_text('{}', encoding='utf-8')
            evidence = {'run_id': run, 'signature': 'b' * 64, 'recorded_at': '2026-12-14T00:00:00+00:00'}
            (folder / f'free-plan-{run}.json').write_text(json.dumps(evidence), encoding='utf-8')
            other = 'c' * 32
            (folder / f'maintenance-{other}-started.json').write_text('{}', encoding='utf-8')
            (folder / f'maintenance-{other}-plan.json').write_text('{}', encoding='utf-8')
            with patch.object(planner, 'free_plan_evidence', return_value=evidence):
                self.assertEqual(planner.scan_free_plan_receipts(folder, server, {'signature': 'b' * 64})['status'], 'matching')
                self.assertEqual(planner.scan_free_plan_receipts(folder, server, {'signature': 'd' * 64})['status'], 'sources_changed')
                (folder / f'free-plan-{run}.json').write_text('{}', encoding='utf-8')
                with self.assertRaisesRegex(ValueError, 'receipt mismatch'):
                    planner.scan_free_plan_receipts(folder, server, {'signature': 'b' * 64})

    def test_receipt_requires_clone_live_final_checks_and_intact_backup(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp); run = 'a' * 32
            server = '12345678-1234-1234-1234-123456789abc'
            prefix = folder / ('maintenance-' + run)
            path = lambda suffix: Path(str(prefix) + '-' + suffix)
            backup = folder / 'backup-20261214-120000-deadbeef'; backup.mkdir()
            (backup / 'data.bin').write_bytes(b'backup')
            manifest = {'schema':2,'mode':'dev','files':[{'path':'data.bin','bytes':6,'sha256':planner.digest(b'backup')}]}
            (backup / 'backup-manifest.json').write_text(json.dumps(manifest), encoding='utf-8')
            sources = {'database/seeders/Central/FreePlanSeeder.php': 'd' * 64}
            plan = {'version':1,'kind':'a6_maintenance_plan','run_id':run,'free_plan_upgrade':True,
                    'free_plan_sources':sources,'seed_additive':[],'seed_country':False,
                    'backup':backup.name,'backup_manifest_sha256':planner.digest((backup / 'backup-manifest.json').read_bytes()),
                    'snapshot':{'kind':'dev_data_state_snapshot','application_proof':False,'execution_authorized':False,
                                'server_uuid':server,'databases':{'aydra':{'pending':[]}}}}
            path('plan.json').write_text(json.dumps(plan), encoding='utf-8')
            path('runner.php').write_bytes(b'runner')
            intent = {'version':1,'kind':'a6_live_intent','mode':'dev','run_id':run,'server_uuid':server,
                      'plan_sha256':planner.digest(path('plan.json').read_bytes()),'backup':str(backup),
                      'candidate_image':'sha256:'+'c'*64,'runner_sha256':planner.digest(b'runner')}
            path('started.json').write_text(json.dumps(intent), encoding='utf-8')
            def result(target, repeated):
                return {'version':1,'kind':'a6_maintenance_result','status':'verified','target':target,
                        'run_id':run,'server_uuid':server,'central_applied':[],'seed_additive':[],'seed_country':None,
                        'free_plan_upgrade':{'sources':sources,'created':1,'features':2,'repeated':repeated}}
            clone = {'version':1,'kind':'a6_clone_result','plan_sha256':intent['plan_sha256'],
                     'candidate_image':intent['candidate_image'],'runner_sha256':intent['runner_sha256'],'result':result('clone',True)}
            path('clone.json').write_text(json.dumps(clone), encoding='utf-8')
            done = {'version':1,'kind':'a6_live_completed','intent':intent,'result':result('dev',False),
                    'recorded_at':'2026-12-14T00:00:00+00:00',
                    'free_plan_final_checks':{'default_plan':True,'migration_ledger':True,'backup_integrity':True}}
            path('completed.json').write_text(json.dumps(done), encoding='utf-8')
            with patch.object(planner, 'FREE_PLAN_SOURCES', sources):
                self.assertEqual(planner.free_plan_evidence(folder,path('completed.json'),server)['status'], 'verified')
                # New source receipts must retain exact opt-in state on clone and live.
                sources['database/seeders/Central/FreePlanSeeder.php'] = 'e879f542c3622aa757342246fa7a5f16c6fe9788e71b48e1650adda8d7eec1ca'
                path('plan.json').write_text(json.dumps(plan), encoding='utf-8')
                intent['plan_sha256'] = planner.digest(path('plan.json').read_bytes())
                path('started.json').write_text(json.dumps(intent), encoding='utf-8')
                clone['plan_sha256'] = intent['plan_sha256']
                path('clone.json').write_text(json.dumps(clone), encoding='utf-8')
                path('completed.json').write_text(json.dumps(done), encoding='utf-8')
                with self.assertRaisesRegex(ValueError, 'landing grants evidence'):
                    planner.free_plan_evidence(folder,path('completed.json'),server)
                grants = {'landing_pages': {'is_active': 1, 'limit': 3}, 'landing_page_urls_per_page': None}
                clone['result']['free_plan_upgrade']['landing_grants'] = grants
                done['result']['free_plan_upgrade']['landing_grants'] = grants
                path('clone.json').write_text(json.dumps(clone), encoding='utf-8')
                path('completed.json').write_text(json.dumps(done), encoding='utf-8')
                self.assertEqual(planner.free_plan_evidence(folder,path('completed.json'),server)['status'], 'verified')
                done['result']['free_plan_upgrade']['landing_grants'] = dict(grants, landing_pages=None)
                path('completed.json').write_text(json.dumps(done), encoding='utf-8')
                with self.assertRaisesRegex(ValueError, 'landing grants differ'):
                    planner.free_plan_evidence(folder,path('completed.json'),server)
                done['result']['free_plan_upgrade']['landing_grants'] = grants
                path('completed.json').write_text(json.dumps(done), encoding='utf-8')
                (backup / 'data.bin').write_bytes(b'broken')
                with self.assertRaisesRegex(ValueError, 'integrity mismatch'):
                    planner.free_plan_evidence(folder,path('completed.json'),server)


if __name__ == '__main__':
    unittest.main()
