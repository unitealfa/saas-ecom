"""AYDRA A6: read-only source review, not execution history.
Baseline: SHA256 from the user's 2026-12-10 audit; DockerInitialSeeder amended 2026-12-12 (F07).
No Docker, SQL or source writes.
The three catalog hashes are normalized transcript comparisons, not raw-file evidence.
No seeder is authorized by this tool.
"""
from pathlib import Path
import argparse
import hashlib
import json
import stat
import sys
import tempfile
import unittest

BASELINE = {'Central/ActivityPermissionSeeder.php': '4f4fa2f70c302b7711d736999a8a6a0af945842b70b29255b9da8d7e97c1d608',
 'Central/AuthorizationSeeder.php': 'c2b63ef1ddd1eaae7f7aec2c6704a4b2f14d676a4f2000a05dad59a6b3347ace',
 'Central/BillingPermissionSeeder.php': '6d3e4e906540dbe1ee44f1a61f21b7f05dea97bd53b87632edf6e9427cbaf4f9',
 'Central/CarrierMappingPermissionSeeder.php': 'a8815c4158b3d568bda949ebda608dc9ee105179ed215fd2833b2e202bfa8925',
 'Central/CarrierPermissionSeeder.php': 'c1038e885631a8488eb7cbf631eaf69a6f3bca6d749a7638e852bc38f97069f9',
 'Central/CartLifetimeFeatureSeeder.php': '0711110f9c7356813148c6abb8043e0a2c7f94d48646e2cb486d6eb3c2791b54',
 'Central/CountrySeeder.php': '70e75c625a527d60ef15f6e9c18900016bb326c1e39a89e2b86219b780c67ee2',
 'Central/CreditNotePermissionSeeder.php': '921eeec0fcc5e7a3943a1a14a7f25582cdd218cba3e105e4baa504bb3c9492d8',
 'Central/DashboardPermissionSeeder.php': '14450070c173ecc0ae3e70c1d4447e1dbfb60019d6144382139970c5e84ca0f0',
 'Central/DeliveryPermissionSeeder.php': '7bf08f9f507a26ac8bbbc8858ca10a2a59e860d0b0565eb6e4592bd7a02d7b6d',
 'Central/DeploymentPermissionSeeder.php': '1553d34fc29929bd30c1998189dd4bae85bc780b2f0833a9db5c6e50363f9998',
 'Central/DockerInitialSeeder.php': '5612401f013e9c64f6bb6b3f2bf2e4242ddf3b1cb133504e2bba577333b063a9',
 'Central/DomainPermissionSeeder.php': '50533d03c8a00b4c533f2fc3580658b5847541b02d6d5086f32b59770b1a3f83',
 'Central/DomainQuotaFeatureSeeder.php': 'd3c1a121afac5065e805a0c91685703221b9455811a4fbd7c96001cbf20b04f9',
 'Central/FeaturePermissionSeeder.php': '0584bccb65e0ff81af86e006c938cb459568a8c5c80ae5ec740534e13d05ed23',
 'Central/FreePlanSeeder.php': 'e879f542c3622aa757342246fa7a5f16c6fe9788e71b48e1650adda8d7eec1ca',
 'Central/LandingPageQuotaFeatureSeeder.php': 'c7212407470731b02f1b773dc5051135ae41dc2840eacf81889f54b8ab0b0699',
 'Central/GeographicAreaSeeder.php': '9e16f4a0eb3174dc1b60c2985ede66e7bb0d4066408eaf095417e234874e1ef9',
 'Central/GeographyPermissionSeeder.php': '1faf0feec956edc25173e27e07ef0677330e4a3a47297dd307d04764247e56df',
 'Central/InvoicePermissionSeeder.php': '456a20631bd4ed4c8e31cdfa228129d53db436276181540e6dad25475d47aa97',
 'Central/LocalAuthenticationSeeder.php': '7f81981d83d1f05b761b8a50594beb8e660c5e6cb9b5e5286c8ed338fb71c179',
 'Central/LocalDevelopmentSeeder.php': 'f9cb27d5797307b787abe84a403da1d46678ecd367c863b298b647a37eac5e67',
 'Central/LocalStorefrontDemoSeeder.php': 'f5f4bf92a9dd02395b17018855422252eb0d36c477d188b95dc293e9bb62874d',
 'Central/MediaPermissionSeeder.php': 'a1c232288a4086ffee731490ec42dab9b47b6939a290e7b75cfc664e71bdf8cb',
 'Central/OperationsPermissionSeeder.php': 'c3e1aeb15f72e1bd6b1cc982a63994ef167aaa363987200a438b81ba4c25a7ce',
 'Central/PaymentPermissionSeeder.php': '80929d0c4be9cabdce808a197b7f7fddf207a47ba113197c36f68c28963c9f57',
 'Central/PickupPointPermissionSeeder.php': '0a71d3fc1f0adae093cc7ed14327c685d0e47ba0686b4230a9de2d0448fb85ce',
 'Central/PlanPermissionSeeder.php': 'bee4f20dc4f3afa9e90c4b686567b50b9d00b97b585f8bb6fb0128e83bab4c27',
 'Central/ProductQuotaFeatureSeeder.php': '9f5a502259704a4109ed0b41c0c1438d27cb8663ebe06577a7d83e661403eccc',
 'Central/QuotaPermissionSeeder.php': 'ffc1c05dcd5deb76d429298ad9b03f529157f141b89e50e49436057c9a312b83',
 'Central/SamexGeoMappingSeeder.php': '87fba38e1c0b1fe38eaebbf4a64899c5ec905ca2ec05c837db63ef819924d656',
 'Central/SamexShippingRateSeeder.php': '49939fa48de3b1b4301810f29a4cbaf5abc0f0ccc6331b8e68a47709d406b785',
 'Central/ShippingCarrierSeeder.php': 'c52429fb49d4d775ef68ec473ee79d5e833e63c6bae9b3f4468e919198ccbb9d',
 'Central/SubscriptionPermissionSeeder.php': '938d634636f8feabd78b6934dd97ef52d340d3e7e8167d565131c50e880a48f6',
 'Central/TenantTeamQuotaFeatureSeeder.php': '20dbc35dab4a3b96a5b0f082fe74b895f69f14d5dd46787cb8575dbf0fd6f639',
 'DatabaseSeeder.php': 'df1a990de364a9a0356566c5916bdd773e2d128ecb5f9f38bbf5d157b8f7d951',
 'Tenant/AuthorizationSeeder.php': 'c24108282053aeda3f03c4c495289d2e154aad3df4cdfd55b711812817797354',
 'Tenant/ShopProfilePermissionSeeder.php': '621c646b04ef6ddb2ae5a2394f36c073e4a7d630654692880626f0729534dea5'}

POLICY = {'Central/ActivityPermissionSeeder.php': ('additive_candidate',
                                          'Création des permissions manquantes via firstOrCreate; cache '
                                          'invalidé.'),
 'Central/AuthorizationSeeder.php': ('manual_review',
                                     'Renomme des permissions historiques; vérifie les rôles existants.'),
 'Central/BillingPermissionSeeder.php': ('additive_candidate',
                                         'Création des permissions manquantes via firstOrCreate; cache '
                                         'invalidé.'),
 'Central/CarrierMappingPermissionSeeder.php': ('additive_candidate',
                                                'Création des permissions manquantes via firstOrCreate; '
                                                'cache invalidé.'),
 'Central/CarrierPermissionSeeder.php': ('additive_candidate',
                                         'Création des permissions manquantes via firstOrCreate; cache '
                                         'invalidé.'),
 'Central/CartLifetimeFeatureSeeder.php': ('additive_candidate',
                                           'Ajoute une fonctionnalité absente; refuse les configurations '
                                           'incompatibles.'),
 'Central/CountrySeeder.php': ('additive_candidate', 'firstOrCreate avec les enregistrements archivés.'),
 'Central/CreditNotePermissionSeeder.php': ('additive_candidate',
                                            'Création des permissions manquantes via firstOrCreate; cache '
                                            'invalidé.'),
 'Central/DashboardPermissionSeeder.php': ('additive_candidate',
                                           'Création des permissions manquantes via firstOrCreate; cache '
                                           'invalidé.'),
 'Central/DeliveryPermissionSeeder.php': ('additive_candidate',
                                          'Création des permissions manquantes via firstOrCreate; cache '
                                          'invalidé.'),
 'Central/DeploymentPermissionSeeder.php': ('additive_candidate',
                                            'Création des permissions manquantes via firstOrCreate; cache '
                                            'invalidé.'),
 'Central/DockerInitialSeeder.php': ('initial_install_only', 'Installation initiale interactive.'),
 'Central/DomainPermissionSeeder.php': ('additive_candidate',
                                        'Création des permissions manquantes via firstOrCreate; cache '
                                        'invalidé.'),
 'Central/DomainQuotaFeatureSeeder.php': ('additive_candidate',
                                          'Ajoute une fonctionnalité absente; refuse les configurations '
                                          'incompatibles.'),
 'Central/FeaturePermissionSeeder.php': ('additive_candidate',
                                         'Création des permissions manquantes via firstOrCreate; cache '
                                         'invalidé.'),
 'Central/FreePlanSeeder.php': ('manual_review', 'Crée une version commerciale et modifie le plan par défaut ; préserver les abonnements historiques.'),
 'Central/LandingPageQuotaFeatureSeeder.php': ('additive_candidate', 'Registers two features without granting plan capacity.'),
 'Central/GeographicAreaSeeder.php': ('manual_review',
                                      'Conflits de référentiel possibles; écrit un journal activité.'),
 'Central/GeographyPermissionSeeder.php': ('additive_candidate',
                                           'Création des permissions manquantes via firstOrCreate; cache '
                                           'invalidé.'),
 'Central/InvoicePermissionSeeder.php': ('additive_candidate',
                                         'Création des permissions manquantes via firstOrCreate; cache '
                                         'invalidé.'),
 'Central/LocalAuthenticationSeeder.php': ('no_data_operation',
                                           'Message informatif, aucun changement de données explicite.'),
 'Central/LocalDevelopmentSeeder.php': ('initial_install_only',
                                        'Peut créer un compte de démonstration sur une base vide.'),
 'Central/LocalStorefrontDemoSeeder.php': ('local_lifecycle_only',
                                        'DEV automatique ou STABLE local vérifié uniquement; jamais A7 ni seeder global.'),
 'Central/MediaPermissionSeeder.php': ('additive_candidate',
                                       'Création des permissions manquantes via firstOrCreate; cache '
                                       'invalidé.'),
 'Central/OperationsPermissionSeeder.php': ('additive_candidate',
                                            'Création des permissions manquantes via firstOrCreate; cache '
                                            'invalidé.'),
 'Central/PaymentPermissionSeeder.php': ('additive_candidate',
                                         'Création des permissions manquantes via firstOrCreate; cache '
                                         'invalidé.'),
 'Central/PickupPointPermissionSeeder.php': ('additive_candidate',
                                             'Création des permissions manquantes via firstOrCreate; cache '
                                             'invalidé.'),
 'Central/PlanPermissionSeeder.php': ('additive_candidate',
                                      'Création des permissions manquantes via firstOrCreate; cache '
                                      'invalidé.'),
 'Central/ProductQuotaFeatureSeeder.php': ('additive_candidate',
                                           'Ajoute une fonctionnalité absente; refuse les configurations '
                                           'incompatibles.'),
 'Central/QuotaPermissionSeeder.php': ('additive_candidate',
                                       'Création des permissions manquantes via firstOrCreate; cache '
                                       'invalidé.'),
 'Central/SamexGeoMappingSeeder.php': ('manual_review', 'Peut réactiver des correspondances existantes.'),
 'Central/SamexShippingRateSeeder.php': ('additive_candidate',
                                         'Ignore les tarifs existants; dépend du référentiel.'),
 'Central/ShippingCarrierSeeder.php': ('manual_review', 'Peut réactiver un transporteur existant.'),
 'Central/SubscriptionPermissionSeeder.php': ('additive_candidate',
                                              'Création des permissions manquantes via firstOrCreate; cache '
                                              'invalidé.'),
 'Central/TenantTeamQuotaFeatureSeeder.php': ('additive_candidate',
                                              'Ajoute une fonctionnalité absente; refuse les configurations '
                                              'incompatibles.'),
 'DatabaseSeeder.php': ('composite_excluded', 'Orchestrateur global, inclut les initialiseurs locaux.'),
 'Tenant/AuthorizationSeeder.php': ('tenant_lifecycle_only',
                                    'Peut convertir un état autorisation sans affectations.'),
 'Tenant/ShopProfilePermissionSeeder.php': ('tenant_lifecycle_only',
                                            'Appelle AuthorizationSeeder; déjà appelé par '
                                            'TenantProvisioner.')}

CATALOG_TRANSCRIPT = {'app/Services/Central/Roles/CentralRoleCatalog.php': '1b4f7f95cfc404646b50406c5081ea42c7c6290c232cfaf1ae137dd96f46d6ed',
 'app/Services/Tenant/Authorization/ShopProfilePermissions.php': '2cc2ebd522e29076fa8264ffb061859c051bb784f136220c5b39208128f2592c',
 'app/Services/Tenant/Authorization/TenantPermissionCatalog.php': 'c19fd84527fd31123eeb548b61cf4092d84a88f81829fbc2b4c9a3543b0d95a8'}

DEPENDENCIES = {'Central/ActivityPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/AuthorizationSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/BillingPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/CarrierMappingPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/CarrierPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/CreditNotePermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/DashboardPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/DeliveryPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/DeploymentPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/DomainPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/FeaturePermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/FreePlanSeeder.php': ['app/Services/Central/Plans/FreePlanCatalog.php'],
 'Central/LocalStorefrontDemoSeeder.php': ['app/Services/Central/Tenants/DemoDeliveryIsolation.php',
                                         'app/Services/Central/Tenants/TenantCreator.php',
                                         'app/Jobs/Central/ProvisionTenantDatabase.php',
                                         'app/Services/Central/Subscriptions/SubscriptionWorkflowNotifier.php',
                                         'app/Services/Tenant/Products/ProductOptions.php',
                                         'app/Models/Tenant/Products/ProductVariant.php',
                                         'app/Services/Tenant/Storefront/LandingPageManager.php',
                                         'app/Services/Tenant/Storefront/LandingPageTemplates.php',
                                         'app/Services/Tenant/Storefront/TemplateRegistry.php',
                                         'app/Models/Tenant/Storefront/ContentPage.php',
                                         'app/Enums/Tenant/Storefront/ContentPageKindEnum.php',
                                         'app/Services/Tenant/Authorization/TenantQuotaService.php',
                                         'app/Services/Central/Plans/LocalDemoLandingPlan.php',
                                         'app/Services/Central/Tenants/LocalDemoRuntime.php',
                                         'app/Services/Central/Subscriptions/DefaultSubscription.php'],
 'Central/GeographicAreaSeeder.php': ['database/data/geography/dz/Wilaya_Of_Algeria.json',
                                      'database/data/geography/dz/Commune_Of_Algeria.json'],
 'Central/GeographyPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/InvoicePermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/MediaPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/OperationsPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/PaymentPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/PickupPointPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/PlanPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/QuotaPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Central/SamexGeoMappingSeeder.php': ['database/data/shipping/samex-wilayas.json',
                                       'database/seeders/Central/ShippingCarrierSeeder.php'],
 'Central/SamexShippingRateSeeder.php': ['database/data/shipping/samex-wilayas.json',
                                         'app/Models/Central/Shipping/ShippingCarrier.php',
                                         'app/Services/Central/Shipping/ShippingRateCatalog.php',
                                         'database/seeders/Central/ShippingCarrierSeeder.php'],
 'Central/SubscriptionPermissionSeeder.php': ['app/Services/Central/Roles/CentralRoleCatalog.php'],
 'Tenant/AuthorizationSeeder.php': ['app/Services/Tenant/Authorization/TenantPermissionCatalog.php'],
 'Tenant/ShopProfilePermissionSeeder.php': ['app/Services/Tenant/Authorization/TenantPermissionCatalog.php',
                                            'app/Services/Tenant/Authorization/ShopProfilePermissions.php',
                                            'database/seeders/Tenant/AuthorizationSeeder.php']}


def check_path(path):
    for part in (path, *path.parents):
        info = part.lstat()
        if stat.S_ISLNK(info.st_mode) or getattr(info, 'st_file_attributes', 0) & 0x400:
            raise ValueError("Link/reparse point refused")
    return path

def file_bytes(path):
    path = check_path(path)
    if not path.is_file():
        raise ValueError("Expected regular file")
    return path.read_bytes()

def sha(raw):
    return hashlib.sha256(raw).hexdigest()

def source_status(path, expected):
    if expected is None:
        return "new_unreviewed"
    if path is None:
        return "removed"
    return "matches_audited_source" if path == expected else "modified_unreviewed"

def discover(folder):
    found = {}
    def scan(directory):
        check_path(directory)
        for p in sorted(directory.iterdir()):
            check_path(p)
            if p.is_dir():
                scan(p)
            elif p.suffix.lower() == ".php":
                rel = p.relative_to(folder).as_posix()
                if rel.casefold() in {key.casefold() for key in found}:
                    raise ValueError("Duplicate case-insensitive seeder path")
                found[rel] = sha(file_bytes(p))
    scan(folder)
    return found

def inspect_dependency(repo, rel, baseline, catalogs):
    p = repo / rel
    try:
        raw = file_bytes(p)
    except FileNotFoundError:
        return {"path": rel, "status": "missing", "sha256": None}
    digest = sha(raw)
    if rel in catalogs:
        normalized = raw.decode("utf-8-sig").replace("\r\n", "\n").replace("\r", "\n").strip("\r\n")
        status = ("matches_normalized_transcript" if sha(normalized.encode("utf-8")) == catalogs[rel]
                  else "differs_from_transcript_review_required")
    elif rel.startswith("database/seeders/") and rel[len("database/seeders/"):] in baseline:
        status = source_status(digest, baseline[rel[len("database/seeders/"):]])
    else:
        status = "no_reviewed_hash"
    return {"path": rel, "status": status, "sha256": digest}

def audit(repo, baseline=BASELINE, policy=POLICY, catalogs=CATALOG_TRANSCRIPT, dependencies=DEPENDENCIES):
    repo = Path(repo).absolute()
    check_path(repo / "aydra.ps1")
    if not (repo / "aydra.ps1").is_file():
        raise ValueError("Invalid Aydra repository")
    folder = check_path(repo / "database" / "seeders")
    current = discover(folder)
    rows = []
    for name in sorted(set(current) | set(baseline)):
        status = source_status(current.get(name), baseline.get(name))
        category, reason = policy.get(name, ("unknown", "New seeder requires review."))
        if status != "matches_audited_source":
            category = "manual_review"
        checks = [inspect_dependency(repo, rel, baseline, catalogs)
                  for rel in dependencies.get(name, [])] if name in current else []
        rows.append({
            "path": "database/seeders/" + name,
            "scope": "central" if name.startswith("Central/") else "tenant" if name.startswith("Tenant/") else "composite",
            "source_status": status,
            "sha256": current.get(name),
            "audit_sha256": baseline.get(name),
            "category": category,
            "reason": reason,
            "known_dependencies": checks,
            "dependency_review_complete": False,
            "execution_history": "unknown_not_observed",
            "execution_authorized": False,
        })
    counts = {}
    for row in rows:
        k = row["source_status"]
        counts[k] = counts.get(k, 0) + 1
    return {"version": 1, "kind": "source_review_only", "baseline_date": "2026-12-10",
            "counts": counts, "source_files": len(current), "seeders": rows,
            "execution_authorized": False, "history_created": False,
            "dependency_review_complete": False}

class AuditTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        (self.root / "aydra.ps1").touch()
        self.write("database/seeders/Central/A.php", b"first")
        self.base = {"Central/A.php": sha(b"first")}
        self.policy = {"Central/A.php": ("additive_candidate", "test")}
    def write(self, rel, raw):
        p = self.root / rel
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_bytes(raw)
    def run_audit(self, catalogs=None, dependencies=None):
        return audit(self.root, self.base, self.policy, catalogs or {}, dependencies or {})
    def test_matches_but_never_authorizes(self):
        report = self.run_audit()
        self.assertEqual(report["counts"], {"matches_audited_source": 1})
        self.assertFalse(report["execution_authorized"])
        self.assertEqual(report["seeders"][0]["execution_history"], "unknown_not_observed")
    def test_modified(self):
        self.write("database/seeders/Central/A.php", b"changed")
        self.assertEqual(self.run_audit()["seeders"][0]["category"], "manual_review")
    def test_removed(self):
        (self.root / "database/seeders/Central/A.php").unlink()
        self.assertEqual(self.run_audit()["counts"], {"removed": 1})
    def test_new(self):
        self.write("database/seeders/Tenant/New.php", b"new")
        self.assertEqual(self.run_audit()["counts"]["new_unreviewed"], 1)
    def test_dependency_changed_without_seeder_change(self):
        rel = "app/Catalog.php"
        self.write(rel, b"<?php\r\n// changed\r\n")
        report = self.run_audit({rel: sha(b"<?php\n// original")}, {"Central/A.php": [rel]})
        self.assertEqual(report["seeders"][0]["known_dependencies"][0]["status"], "differs_from_transcript_review_required")
        self.assertFalse(report["seeders"][0]["execution_authorized"])
    def test_transcript_normalization(self):
        rel = "app/Catalog.php"
        self.write(rel, b"\xef\xbb\xbf<?php\r\n// same\r\n")
        report = self.run_audit({rel: sha(b"<?php\n// same")}, {"Central/A.php": [rel]})
        self.assertEqual(report["seeders"][0]["known_dependencies"][0]["status"], "matches_normalized_transcript")
    def test_missing_dependency(self):
        report = self.run_audit({}, {"Central/A.php": ["app/Missing.php"]})
        self.assertEqual(report["seeders"][0]["known_dependencies"][0]["status"], "missing")
    def test_no_file_writes(self):
        def snap():
            return {p.relative_to(self.root).as_posix(): p.read_bytes() for p in self.root.rglob("*") if p.is_file()}
        before = snap()
        self.run_audit()
        self.assertEqual(before, snap())

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument("--repo")
    group.add_argument("--self-test", action="store_true")
    args = parser.parse_args()
    if args.self_test:
        result = unittest.TextTestRunner(verbosity=2).run(unittest.defaultTestLoader.loadTestsFromTestCase(AuditTests))
        return 0 if result.wasSuccessful() else 1
    try:
        report = audit(args.repo)
    except (OSError, ValueError) as exc:
        print("Audit refused: " + type(exc).__name__, file=sys.stderr)
        return 2
    print(json.dumps(report, ensure_ascii=True, indent=2))
    return 0

if __name__ == "__main__":
    raise SystemExit(main())
