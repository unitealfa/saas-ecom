import copy, json, tempfile, unittest, sys
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'deployment/docker'))
from AydraSeederPlan import pending_plan, validate_receipt, digest, canonical

class SeederReceiptTest(unittest.TestCase):
    server='d2f0500f-f1a6-11f1-b246-ba9525548008'
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory(); self.addCleanup(self.tmp.cleanup); self.folder=Path(self.tmp.name)
        self.seed=self.entry('a'); self.current={'version':1,'selected':[self.seed],'unqualified':[]}
    def entry(self, ch):
        r={'name':'CountrySeeder','sha256':ch*64,'dependencies':{'app/Model.php':'b'*64}}; r['signature']=digest(canonical(r));return r
    def dump(self,path,obj): path.write_text(json.dumps(obj),encoding='utf-8')
    def fixture(self,run='c'*32,seed=None,at='2026-12-12T15:00:00+00:00'):
        seed=seed or self.seed; prefix=self.folder/('maintenance-'+run)
        def path(s): return Path(str(prefix)+'-'+s)
        plan={'version':1,'kind':'a6_maintenance_plan','run_id':run,'seed_country':False,'seed_additive':[seed],'snapshot':{'server_uuid':self.server,'databases':{'aydra':{'pending':[]}}}}
        self.dump(path('plan.json'),plan); path('runner.php').write_bytes(b'runner')
        intent={'kind':'a6_live_intent','mode':'dev','run_id':run,'server_uuid':self.server,'plan_sha256':digest(path('plan.json').read_bytes()).upper(),'candidate_image':'sha256:'+'d'*64,'runner_sha256':digest(b'runner')}
        self.dump(path('started.json'),intent)
        def result(target,repeat):
            row={k:seed[k] for k in ('name','sha256','signature')};row.update(existing_rows_preserved=True,repeated=repeat,tables={'aydra.countries':{'before':5,'after':5,'added':0}})
            return {'version':1,'kind':'a6_maintenance_result','run_id':run,'target':target,'status':'verified','server_uuid':self.server,'central_applied':[],'seed_additive':[row]}
        self.dump(path('clone.json'),{'version':1,'kind':'a6_clone_result','candidate_image':intent['candidate_image'],'runner_sha256':intent['runner_sha256'],'plan_sha256':intent['plan_sha256'],'result':result('clone',True)})
        done={'version':1,'kind':'a6_live_completed','intent':intent,'result':result('dev',False),'recorded_at':at};self.dump(path('completed.json'),done)
        return path('completed.json'),done
    def pending(self):return pending_plan(self.current,self.folder,self.server)
    def test_no_history(self): self.assertEqual(self.pending()['selected'],[self.seed])
    def test_clone_only(self): p,_=self.fixture();p.unlink();self.assertEqual(self.pending()['selected'],[self.seed])
    def test_reviewed_runner_contract_signature(self):
        seed = self.entry('a')
        seed['models'] = [['App\\Models\\Central\\Features\\Feature', ['code']]]
        seed['signature'] = digest(canonical({key:value for key,value in seed.items() if key != 'signature'}))
        path,_ = self.fixture(seed=seed)
        self.assertIsNotNone(validate_receipt(self.folder, path, self.server))
        tampered = self.entry('b')
        tampered['models'] = [['App\\Models\\Central\\Features\\Feature', ['name']]]
        path,_ = self.fixture(run='d'*32, seed=tampered)
        self.assertRaisesRegex(ValueError, 'Invalid seed signature', validate_receipt, self.folder, path, self.server)
    def test_live_matching(self): self.fixture();r=self.pending();self.assertEqual(r['selected'],[]);self.assertEqual(len(r['already_executed']),1)
    def test_changed_signature(self): self.fixture(seed=self.entry('e'));self.assertEqual(self.pending()['selected'],[self.seed])
    def test_latest_not_old_match(self): self.fixture();self.fixture(run='d'*32,seed=self.entry('e'),at='2026-12-13T15:00:00+00:00');self.assertEqual(self.pending()['selected'],[self.seed])
    def test_legacy_country_not_full_receipt(self): self.dump(self.folder/'maintenance-old-completed.json',{'result':{'seed_country':{'added':0}}});self.assertEqual(self.pending()['selected'],[self.seed])
    def test_clone_as_live_rejected(self): p,d=self.fixture();d['result']['target']='clone';self.dump(p,d);self.assertRaises(ValueError,self.pending)
    def test_wrong_counts_rejected(self): p,d=self.fixture();d['result']['seed_additive'][0]['tables']['aydra.countries'].update(after=6,added=1);self.dump(p,d);self.assertRaises(ValueError,self.pending)
    def test_plan_tampering(self): p,d=self.fixture();q=p.with_name(p.name.replace('completed','plan'));q.write_text(q.read_text()+' ');self.assertRaises(ValueError,self.pending)
    def test_other_server(self): self.fixture();self.assertRaises(ValueError,pending_plan,self.current,self.folder,'11111111-1111-1111-1111-111111111111')
    def test_missing_clone(self): p,_=self.fixture();p.with_name(p.name.replace('completed','clone')).unlink();self.assertRaises(OSError,self.pending)
    def test_runner_changed(self): p,_=self.fixture();p.with_name(p.name.replace('completed.json','runner.php')).write_bytes(b'changed');self.assertRaises(ValueError,self.pending)
    def test_duplicate_json_refused(self): p,_=self.fixture();p.write_text('{"result":{},"result":{}}');self.assertRaises(ValueError,self.pending)
class SeederPlanGuardTest(unittest.TestCase):
    def setUp(self):
        import AydraSeederPlan as planner
        from unittest.mock import patch
        self.planner = planner
        self.patch = patch
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.repo = Path(self.tmp.name)
        self.dep = 'app/Model.php'
        self.seeder = 'Central/ProbeSeeder.php'
        self.source = b'qualified seeder'
        self.dependency = b'qualified dependency'
        for name, raw in [('database/seeders/'+self.seeder, self.source), (self.dep,self.dependency)]:
            path = self.repo/name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(raw)
        self.specs = {'ProbeSeeder': {'path':'database/seeders/'+self.seeder,
                      'sha256':digest(self.source), 'dependencies':{self.dep:digest(self.dependency)}}}

    def test_all_declared_dependencies_have_fixed_hashes(self):
        import re
        self.assertTrue(self.planner.SPECS)
        self.assertIn('LandingPageQuotaFeatureSeeder', self.planner.SPECS)
        self.assertNotIn('FreePlanSeeder', self.planner.SPECS)
        deps = [h for s in self.planner.SPECS.values() for h in s['dependencies'].values()]
        self.assertTrue(deps)
        self.assertTrue(all(isinstance(h,str) and re.fullmatch('[0-9a-f]{64}',h) for h in deps))

    def test_landing_spec_matches_runner_and_has_fixed_dependencies(self):
        root = Path(__file__).resolve().parents[1]
        import re
        runner = (root / 'deployment/docker/AydraMaintenance.php').read_text(encoding='utf-8-sig')
        entries = json.loads(re.search(r"<<<'A7SPEC'\n(.*?)\nA7SPEC,", runner, re.S).group(1))
        dynamic = {name for name, spec in self.planner.SPECS.items() if 'models' in spec}
        self.assertEqual(set(entries) | dynamic, set(self.planner.SPECS))
        spec = self.planner.SPECS['LandingPageQuotaFeatureSeeder']
        self.assertEqual(digest((root / spec['path']).read_bytes()), spec['sha256'])
        self.assertEqual(entries['LandingPageQuotaFeatureSeeder']['models'], [['App\\Models\\Central\\Features\\Feature', ['code']]])
        self.assertEqual(self.planner.SPECS['TenantShippingQuotaFeatureSeeder']['models'],
                         [['App\\Models\\Central\\Features\\Feature', ['code']]])
        for name, expected in self.planner.SPECS.items():
            if name in dynamic:
                continue
            self.assertEqual(entries[name]['sha256'], expected['sha256'])
            self.assertEqual(set(entries[name]['dependencies']), set(expected['dependencies']))
            for path, value in entries[name]['dependencies'].items():
                if value is not None:
                    self.assertEqual(value, expected['dependencies'][path])
        for path, value in spec['dependencies'].items():
            self.assertEqual(digest((root / path).read_bytes()), value)

    def test_signature_format_is_unchanged(self):
        with self.patch.object(self.planner, 'SPECS', self.specs):
            result = self.planner.plan(self.repo)
        entry = {'name':'ProbeSeeder', 'sha256':digest(self.source),
                 'dependencies':{self.dep:digest(self.dependency)}}
        entry['signature'] = digest(canonical(entry))
        self.assertEqual(result, {'version':1,'reviewed_count':1,'selected':[entry],'unqualified':[]})

    def test_runner_model_contract_is_included_in_signed_plan(self):
        models = [['App\\Models\\Central\\Features\\Feature', ['code']]]
        spec = {**self.specs['ProbeSeeder'], 'models':models}
        with self.patch.object(self.planner, 'SPECS', {'ProbeSeeder':spec}):
            result = self.planner.plan(self.repo)
        entry = result['selected'][0]
        self.assertEqual(entry['models'], models)
        unsigned = {key:value for key,value in entry.items() if key != 'signature'}
        self.assertEqual(entry['signature'], digest(canonical(unsigned)))
        self.assertEqual(result['reviewed_count'], 1)

    def test_changed_dependency_is_refused(self):
        (self.repo/self.dep).write_bytes(b'changed')
        with self.patch.object(self.planner, 'SPECS', self.specs):
            with self.assertRaisesRegex(ValueError, 'changed reviewed dependency'):
                self.planner.plan(self.repo)

    def test_missing_dependency_is_refused(self):
        (self.repo/self.dep).unlink()
        with self.patch.object(self.planner, 'SPECS', self.specs):
            with self.assertRaises(FileNotFoundError):
                self.planner.plan(self.repo)

    def test_unqualified_dependency_is_refused(self):
        self.specs['ProbeSeeder']['dependencies'][self.dep] = None
        with self.patch.object(self.planner, 'SPECS', self.specs):
            with self.assertRaises(ValueError):
                self.planner.plan(self.repo)

if __name__=='__main__':unittest.main(verbosity=2)
