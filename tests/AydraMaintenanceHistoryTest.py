import copy, hashlib, json, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'deployment/docker'))
from AydraMaintenanceHistory import merge, check_prior, post_snapshot, commit
from AydraDataSnapshot import snapshot

class MaintenanceHistoryTest(unittest.TestCase):
    def setUp(self):
        self.server='d2f0500f-f1a6-11f1-b246-ba9525548008'
        self.run='a'*32
        self.entries=[('database/migrations/central/001_old.php','1'*64),('database/migrations/central/002_new.php','2'*64),('database/migrations/tenant/001_tenant.php','3'*64)]
        digest=hashlib.sha256(json.dumps(self.entries,separators=(',',':')).encode('ascii')).hexdigest().upper()
        self.snap=snapshot({'version':1,'mode':'dev','server_uuid':self.server,'data_fingerprint':digest,'databases':[{'database':'aydra','tenant_uuid':None,'schema_version':None,'applied':['001_old']}]},self.entries)
        self.plan={'version':1,'kind':'a6_maintenance_plan','run_id':self.run,'snapshot':self.snap}
        self.done={'version':1,'kind':'a6_live_completed','intent':{'kind':'a6_live_intent','mode':'dev','run_id':self.run,'server_uuid':self.server,'plan_sha256':'d'*64,'candidate_image':'sha256:'+'e'*64,'runner_sha256':'f'*64},'result':{'version':1,'kind':'a6_maintenance_result','status':'verified','target':'dev','run_id':self.run,'server_uuid':self.server,'central_applied':['002_new']}}
    def do_merge(self,old=None): return merge(self.plan,self.done,'d'*64,old)
    def test_only_new_rows(self):
        r=self.do_merge(); self.assertEqual(set(r['databases']['aydra']['migrations']),{'002_new'}); self.assertEqual(r['databases']['aydra']['migrations']['002_new']['evidence'],'observed_application')
    def test_clone_is_not_live(self):
        self.done['result']['target']='clone'
        with self.assertRaises(ValueError): self.do_merge()
    def test_unknown_row_refused(self):
        self.done['result']['central_applied']=['001_old']
        with self.assertRaises(ValueError): self.do_merge()
    def test_changed_plan_refused(self):
        self.done['intent']['plan_sha256']='0'*64
        with self.assertRaises(ValueError): self.do_merge()
    def test_different_server_refused(self):
        self.done['result']['server_uuid']='1'*8+'-1111-1111-1111-'+'1'*12
        with self.assertRaises(ValueError): self.do_merge()
    def test_idempotent_commit(self):
        r=self.do_merge(); self.assertEqual(self.do_merge(r),r)
    def test_prior_missing_refused(self):
        r=self.do_merge()
        with self.assertRaises(ValueError): check_prior(self.plan,r)
    def test_prior_matching(self):
        r={'version':1,'mode':'dev','server_uuid':self.server,'databases':{'aydra':{'tenant_uuid':None,'migrations':{'001_old':{'sha256':'1'*64,'evidence':'observed_application'}}}}}
        check_prior(self.plan,r); self.assertIn('001_old',self.do_merge(r)['databases']['aydra']['migrations'])
    def test_post_snapshot(self):
        s=post_snapshot(self.plan,self.entries);self.assertEqual(s['databases']['aydra']['pending'],[]);self.assertFalse(s['application_proof']);self.assertIn('002_new',s['databases']['aydra']['applied'])
    def test_post_source_changed(self):
        with self.assertRaises(ValueError):post_snapshot(self.plan,[*self.entries[:-1],(self.entries[-1][0],'4'*64)])
    def test_atomic_commit_and_refuse_changed(self):
        with tempfile.TemporaryDirectory() as td:
            path=Path(td)/'history.json'; commit(path,self.do_merge(),None)
            self.assertEqual(json.loads(path.read_text()),self.do_merge())
            with self.assertRaises(ValueError):commit(path,{},None)
            self.assertEqual(json.loads(path.read_text()),self.do_merge())
    def test_country_only_does_not_enroll_old(self):
        self.plan['snapshot']['databases']['aydra']['pending']=[]
        self.done['result']['central_applied']=[]
        self.assertEqual(self.do_merge()['databases'],{})
if __name__=='__main__':unittest.main(verbosity=2)
