"""Exercise the exact readiness SELECT on a disposable SQLite fixture (not MySQL integration)."""
import ast
import hashlib
import re
import sqlite3
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

class FreePlanSourceConsistencyTest(unittest.TestCase):
    """Check all active qualifications against the same reviewed source bytes."""

    def test_current_source_qualification_agrees_in_all_four_layers(self):
        folder = ROOT / 'deployment/docker'
        rel = 'database/seeders/Central/FreePlanSeeder.php'
        def literal_map(file, name):
            parsed = ast.parse(file.read_text(encoding='utf-8-sig'))
            maps = [node.value for node in ast.walk(parsed) if isinstance(node, ast.Assign)
                    and any(isinstance(target, ast.Name) and target.id == name
                            for target in node.targets)]
            self.assertEqual(len(maps), 1)
            return ast.literal_eval(maps[0])

        sources = literal_map(folder / 'AydraSeederPlan.py', 'FREE_PLAN_SOURCES')
        startup = literal_map(folder / 'AydraStartup.py', 'v5')
        self.assertEqual(startup[rel], sources[rel])
        for filename, pattern, operator in (
            ('AydraMaintenance.ps1', r"\$freeSources = \[ordered\]@\{(.*?)\n    \}", '='),
            ('AydraMaintenance.php', r"function FreePlanUpgrade\(.*?\$sources = \[(.*?)\n    \];", '=>'),
        ):
            with self.subTest(filename=filename):
                content = (folder / filename).read_text(encoding='utf-8-sig')
                blocks = re.findall(pattern, content, re.S)
                self.assertEqual(len(blocks), 1)
                pairs = re.findall(r"'([^']+)'\s*" + re.escape(operator) + r"\s*'([0-9a-f]{64})'", blocks[0])
                self.assertEqual(len(pairs), len(dict(pairs)))
                self.assertEqual(dict(pairs), sources)
        for path, digest in sources.items():
            with self.subTest(path=path):
                self.assertEqual(hashlib.sha256((ROOT / path).read_bytes()).hexdigest(), digest)


class FreePlanSqlTest(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(':memory:')
        self.addCleanup(self.db.close)
        self.db.executescript("""
        ATTACH DATABASE ':memory:' AS aydra;
        CREATE TABLE aydra.plans(id INTEGER PRIMARY KEY, is_default INT, code TEXT, name TEXT, is_active INT, deleted_at TEXT, monthly_price INT, annual_price INT);
        CREATE TABLE aydra.features(id INTEGER PRIMARY KEY, code TEXT, is_active INT, deleted_at TEXT, value_type INT, quota_scope INT, period INT);
        CREATE TABLE aydra.plan_features(plan_id INT, feature_id INT, is_active INT, `limit` INT, UNIQUE(plan_id, feature_id));
        INSERT INTO aydra.plans VALUES(1,1,'free','Gratuit complet',1,NULL,0,0);
        INSERT INTO aydra.features VALUES(1,'shops',1,NULL,2,1,1),(2,'landing_pages',1,NULL,2,2,1),(3,'landing_page_urls_per_page',1,NULL,2,2,1);
        INSERT INTO aydra.plan_features VALUES(1,1,1,2);
        """)
        prepare = (ROOT / 'deployment/docker/AydraDevPrepare.ps1').read_text(encoding='utf-8-sig')
        self.sql = re.search(r"SELECT CASE WHEN .*?THEN 1 ELSE 0 END;", prepare, re.S).group(0)
        runner = (ROOT / 'deployment/docker/AydraMaintenance.ps1').read_text(encoding='utf-8-sig')
        self.final_sql = re.search(r"function Get-AydraLandingFreePlanSql.*?START TRANSACTION READ ONLY;\n(SELECT .*?);\nROLLBACK;", runner, re.S).group(1)

        self.final_sql = self.final_sql.replace("pf.`limit` IS NULL))", "((f.code='shops' AND pf.`limit`=2) OR (f.code<>'shops' AND pf.`limit` IS NULL))))").replace("pf.`limit` IS NOT NULL))))", "((f.code='shops' AND (pf.`limit` IS NULL OR pf.`limit`<>2)) OR (f.code<>'shops' AND pf.`limit` IS NOT NULL))))))")

    def ready(self):
        return self.db.execute(self.sql).fetchone()[0]

    def final(self, count, predicates):
        return self.db.execute(self.final_sql.format(count, predicates)).fetchone()[0]

    def test_optional_without_grants_is_ready(self):
        self.assertEqual(self.ready(), 1)
        predicate = "AND NOT EXISTS (SELECT 1 FROM aydra.plan_features WHERE feature_id IN (2,3))"
        self.assertEqual(self.final(1, predicate), 1)
        self.db.execute('INSERT INTO aydra.plan_features VALUES(1,2,1,NULL)')
        self.assertEqual(self.final(1, predicate), 0)

    def test_finite_and_disabled_grants_are_valid(self):
        self.db.execute('INSERT INTO aydra.plan_features VALUES(1,2,1,3),(1,3,0,0)')
        self.assertEqual(self.ready(), 1)
        predicate = 'AND EXISTS (SELECT 1 FROM aydra.plan_features WHERE feature_id=2 AND is_active=1 AND `limit`=3) AND EXISTS (SELECT 1 FROM aydra.plan_features WHERE feature_id=3 AND is_active=0 AND `limit`=0)'
        self.assertEqual(self.final(3, predicate), 1)
        self.db.execute('UPDATE aydra.plan_features SET `limit`=NULL WHERE feature_id=2')
        self.assertEqual(self.final(3, predicate), 0)

    def test_new_optional_product_quota_and_custom_default(self):
        self.db.execute("INSERT INTO aydra.features VALUES(4,'landing_pages_per_product',1,NULL,2,2,1)")
        self.assertEqual(self.ready(), 1)
        self.db.execute('INSERT INTO aydra.plan_features VALUES(1,4,1,2)')
        self.assertEqual(self.ready(), 1)
        sql = self.final_sql.replace("('landing_pages','landing_page_urls_per_page')", "('landing_pages','landing_page_urls_per_page','landing_pages_per_product')")
        predicate = 'AND EXISTS (SELECT 1 FROM aydra.plan_features WHERE feature_id=4 AND is_active=1 AND `limit`=2)'
        self.assertEqual(self.db.execute(sql.format(2, predicate)).fetchone()[0], 1)
        self.db.execute("UPDATE aydra.plans SET code='merchant_custom', name='Custom'")
        self.db.execute("INSERT INTO aydra.features VALUES(5,'products',1,NULL,2,2,1)")
        self.assertEqual(self.ready(), 1)
        self.db.execute('DELETE FROM aydra.plan_features WHERE feature_id=1')
        self.assertEqual(self.ready(), 0)

    def test_other_feature_still_required(self):
        self.db.execute("INSERT INTO aydra.features VALUES(4,'products',1,NULL,2,2,1)")
        self.assertEqual(self.ready(), 0)
        self.db.execute('INSERT INTO aydra.plan_features VALUES(1,4,1,NULL)')
        self.assertEqual(self.ready(), 1)
        self.db.execute('UPDATE aydra.plan_features SET `limit`=2 WHERE feature_id=4')
        self.assertEqual(self.ready(), 0)

    def test_inactive_and_missing_features_rejected(self):
        self.db.execute('INSERT INTO aydra.plan_features VALUES(1,2,1,3)')
        self.db.execute('UPDATE aydra.features SET is_active=0 WHERE id=2')
        self.assertEqual(self.ready(), 0)
        self.db.execute('DELETE FROM aydra.features WHERE id=2')
        self.assertEqual(self.ready(), 0)

if __name__ == '__main__':
    unittest.main(verbosity=2)
