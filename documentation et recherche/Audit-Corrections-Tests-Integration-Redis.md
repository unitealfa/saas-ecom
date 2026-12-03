# Audit des 107 echecs - integration-redis

## Configuration geographique historique

La recherche statique dans `app`, `bootstrap`, `config`, `database`, `routes`, `resources`, `tests` et `deployment` trouve la cle active `central.geography.reference` dans `GeographicAreaSeeder.php` et l'ancienne cle uniquement dans `ConfigurationLayoutTest.php`, qui exige son absence. Aucun appel dynamique a l'ancienne cle n'a ete identifie par cette recherche ; une reference externe au depot reste possible. Le contenu `reference` des deux fichiers est identique.

Suppression manuelle possible apres validation et sauvegarde hors depot :

```powershell
$sauvegardeGeographie = Join-Path $env:USERPROFILE 'AYDRA_BACKUPS\config-geography.php'
New-Item -ItemType Directory -Force -Path (Split-Path $sauvegardeGeographie) | Out-Null
if (Test-Path -LiteralPath $sauvegardeGeographie) { throw 'Une sauvegarde existe deja ; choisir un autre chemin.' }
Copy-Item -LiteralPath 'config/geography.php' -Destination $sauvegardeGeographie
$originalHash = (Get-FileHash -LiteralPath 'config/geography.php' -Algorithm SHA256).Hash
$sauvegardeHash = (Get-FileHash -LiteralPath $sauvegardeGeographie -Algorithm SHA256).Hash
if ($originalHash -ne $sauvegardeHash) { throw 'La sauvegarde ne correspond pas au fichier original.' }
if ((Read-Host 'Supprimer config/geography.php ? Saisir OUI pour confirmer') -ceq 'OUI') {
    Remove-Item -LiteralPath 'config/geography.php'
}
```

Restauration : `Copy-Item -LiteralPath $sauvegardeGeographie -Destination 'config/geography.php'`. Aucune de ces commandes n'a ete executee ; le cache de configuration eventuellement actif devra etre pris en compte lors de la validation.

Journaux fournis inventories ; les corrections sont statiques et non testees. Les en-tetes tronques sont conserves tels quels. Les causes non demontrees restent ouvertes.

## 001/107
- Test : `FAILED  Tests\Central\Unit\ConfigurationLayoutTest > central project conf…`
- Erreur : `Failed asserting that an array is null.`
- Localisation : `tests/Central/Unit/ConfigurationLayoutTest.php:11`
- Cause : config/geography.php duplique config/central/geography.php ; aucun consommateur actif hors test trouve. Suppression physique interdite.
- Statut : non resolu, fichier candidat a suppression.

## 002/107
- Test : `FAILED  Tests\Central\Unit\ModelOrganizationTest > organized models prese…`
- Erreur : `Failed asserting that two strings are identical.`
- Localisation : `tests/Central/Unit/ModelOrganizationTest.php:57`
- Cause et correction : Alias morph shop utilise par le modele.
- Fichier modifie : `tests/Central/Unit/ModelOrganizationTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 003/107
- Test : `FAILED  Tests\Central\Unit\SubscriptionAssignmentValidationTest > assignm…`
- Erreur : `Failed asserting that false is true.`
- Localisation : `tests/Central/Unit/SubscriptionAssignmentValidationTest.php:20`
- Cause et correction : Constat et reference obligatoires dans les donnees de validation.
- Fichier modifie : `tests/Central/Unit/SubscriptionAssignmentValidationTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 004/107
- Test : `FAILED  Tests\Central\Feature\Admin\Audit\CentralActivityTest > central a…`
- Erreur : `Expected: <!DOCTYPE html>\n`
- Localisation : `tests/Central/Feature/Admin/Audit/CentralActivityTest.php:24`
- Cause et correction : Suggestions globales distinctes des resultats filtres ; confidentialite conservee.
- Fichier modifie : `tests/Central/Feature/Admin/Audit/CentralActivityTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 005/107
- Test : `FAILED  Tests\Central\Feature\Admin\Audit\CentralActivityTest > activity…`
- Erreur : `Expected: <!DOCTYPE html>\n`
- Localisation : `tests/Central/Feature/Admin/Audit/CentralActivityTest.php:46`
- Cause et correction : Suggestions globales distinctes des resultats filtres ; confidentialite conservee.
- Fichier modifie : `tests/Central/Feature/Admin/Audit/CentralActivityTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 006/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SaasCreditNoteManagementTest…`
- Erreur : `Expected: <!DOCTYPE html>\n`
- Localisation : `tests/Central/Feature/Admin/Billing/SaasCreditNoteManagementTest.php:134`
- Cause et correction : Preparation sans droit issue puis emission autorisee et controles PDF.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SaasCreditNoteManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 007/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SaasCreditNoteManagementTest…`
- Erreur : `Failed asserting that two strings are identical.`
- Localisation : `tests/Central/Feature/Admin/Billing/SaasCreditNoteManagementTest.php:227`
- Cause et correction : Apres mise a jour reussie, montant du brouillon 600 conserve apres refus.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SaasCreditNoteManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 008/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SaasCreditNoteManagementTest…`
- Erreur : `Expected: <!DOCTYPE html>\n`
- Localisation : `tests/Central/Feature/Admin/Billing/SaasCreditNoteManagementTest.php:513`
- Cause et correction : Quantite proportionnelle restante 0.83 apres 500 sur 3000.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SaasCreditNoteManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 009/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SaasPaymentManagementTest > T…`
- Erreur : `Exception [Illuminate\Validation\ValidationException] not thrown.`
- Localisation : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php:108`
- Cause et correction : Case proof_reviewed absente ou fausse refusee sans recu ni droits.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 010/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SaasPaymentManagementTest > m…`
- Erreur : `Session is missing expected key [errors].`
- Localisation : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php:236`
- Cause et correction : Validation du type de preuve et statut DECLARED.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 011/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SaasPaym…  ValidationException`
- Erreur : `The review note field is required.`
- Localisation : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php:316`
- Cause et correction : Note de rapprochement obligatoire chiffree sans activation.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 012/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SaasPaymentManagementTest > T…`
- Erreur : `Failed asserting that 1 is identical to 2.`
- Localisation : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php:389`
- Cause et correction : Deux methodes distinctes dans le hash idempotent, concurrence preservee.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 013/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SaasPaymentManagementTest > p…`
- Erreur : `Failed asserting that two arrays are identical.`
- Localisation : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php:645`
- Cause et correction : Cache valide explicitement avec identite isolee.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 014/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\Subscrip…  ValidationException`
- Erreur : `The payment field must be an array.`
- Localisation : chemin non etabli avec certitude dans le journal.
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 015/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\Subscrip…  ValidationException`
- Erreur : `The payment field must be an array.`
- Localisation : chemin non etabli avec certitude dans le journal.
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 016/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SubscriptionRequestWorkflowTe…`
- Erreur : `Failed asserting that two variables reference the same object.`
- Localisation : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php:231`
- Cause et correction : NIF facultatif ; utiliser une configuration fiscale invalide.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 017/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SubscriptionRequestWorkflowTe…`
- Erreur : `Failed asserting that an instance of class Illuminate\Auth\Access\AuthorizationException is an instance of class Illuminate\Validation\ValidationException.`
- Localisation : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php:288`
- Cause et correction : Policy refuse action sur demande finale.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 018/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\Subscrip…  ValidationException`
- Erreur : `The proof field is required when payment choice is 2. (and 1 more error)`
- Localisation : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php:297`
- Cause et correction : Versement externe avec justificatif obligatoire.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 019/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SubscriptionRequestWorkflowTe…`
- Erreur : `Expected: <!DOCTYPE html>\n`
- Localisation : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php:317`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 020/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SubscriptionRequestWorkflowTe…`
- Erreur : `Failed asserting that an instance of class App\Models\Central\Billing\SaasInvoice is null.`
- Localisation : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php:422`
- Cause et correction : NIF facultatif ; utiliser une configuration fiscale invalide.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 021/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SubscriptionRequestWorkflowTe…`
- Erreur : `Failed asserting that an instance of class Illuminate\Validation\ValidationException is an instance of class Illuminate\Auth\Access\AuthorizationException.`
- Localisation : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php:453`
- Cause et correction : Preuve valide presente avant controle autorisation.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 022/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SubscriptionRequestWorkflowTe…`
- Erreur : `Failed asserting that two arrays are identical.`
- Localisation : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php:535`
- Cause et correction : Cache valide explicitement avec identite isolee.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 023/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SubscriptionRequestWorkflowTe…`
- Erreur : `Failed asserting that an instance of class App\Models\Central\Billing\SaasInvoice is null.`
- Localisation : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php:688`
- Cause et correction : NIF facultatif ; utiliser une configuration fiscale invalide.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 024/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SubscriptionRequestWorkflowTe…`
- Erreur : `Expected response status code [409] but received 302.`
- Localisation : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php:820`
- Cause et correction : Refus HTTP 409 de preuve corrompue apres autorisation et avant transmission.
- Fichier modifie : `app/Services/Central/Billing/PaymentDocumentService.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 025/107
- Test : `FAILED  Tests\Central\Feature\Admin\Countries\Cou…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\User].`
- Localisation : `tests/Central/Feature/Admin/Countries/CountryManagementTest.php:74`
- Diagnostic partiel : Fixture plan gratuit ajoutee ; reste la notification en transaction.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 026/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagem…  QueryException`
- Erreur : `SQLSTATE[45000]: <<Unknown error>>: 1644 Used plan composition is immutable`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:79`
- Cause et correction : Composition du plan avant abonnement pour respecter le trigger.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 027/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTest > domain…`
- Erreur : `Session is missing expected key [errors].`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:175`
- Cause et correction : Chaque domaine invalide du dataset est effectivement transmis.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 028/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTest > domain…`
- Erreur : `Session is missing expected key [errors].`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:175`
- Cause et correction : Chaque domaine invalide du dataset est effectivement transmis.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 029/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTest > domain…`
- Erreur : `Session is missing expected key [errors].`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:175`
- Cause et correction : Chaque domaine invalide du dataset est effectivement transmis.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 030/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTest > domain…`
- Erreur : `Session is missing expected key [errors].`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:175`
- Cause et correction : Chaque domaine invalide du dataset est effectivement transmis.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 031/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTest > domain…`
- Erreur : `Session is missing expected key [errors].`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:175`
- Cause et correction : Chaque domaine invalide du dataset est effectivement transmis.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 032/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTest > domain…`
- Erreur : `Session is missing expected key [errors].`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:175`
- Cause et correction : Chaque domaine invalide du dataset est effectivement transmis.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 033/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTest > domain…`
- Erreur : `Session is missing expected key [errors].`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:175`
- Cause et correction : Chaque domaine invalide du dataset est effectivement transmis.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 034/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTest > review…`
- Erreur : `Session has unexpected errors:`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:462`
- Cause et correction : Label de domaine et confirmation conformes au formulaire.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 035/107
- Test : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTe…  TypeError`
- Erreur : `App\Http\Controllers\Storefront\StorefrontController::__invoke(): Argument #2 ($catalog) must be of type App\Services\Tenant\Shop\ShopProfileCatalog, App\Http\Middleware\EnsureLocalDiagnostics given, called in /app/tests/Central/F`
- Localisation : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php:488`
- Cause et correction : Dependance correcte du controleur et absence de redirection.
- Fichier modifie : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 036/107
- Test : `FAILED  Tests\Central\Feature\Admin\Features\FeatureCatal…  LogicException`
- Erreur : `Free plan missing: run FreePlanSeeder first.`
- Localisation : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php:166`
- Cause et correction : Initialisation explicite du plan gratuit avant lecture.
- Fichier modifie : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 037/107
- Test : `FAILED  Tests\Central\Feature\Admin\Features\FeatureCatal…  LogicException`
- Erreur : `Free plan missing: run FreePlanSeeder first.`
- Localisation : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php:185`
- Cause et correction : Seeder explicite avec conservation du controle mass assignment.
- Fichier modifie : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 038/107
- Test : `FAILED  Tests\Central\Feature\Admin\Features\FeatureCatalogTest > the fre…`
- Erreur : `Expected: Free plan missing: run FreePlanSeeder first.`
- Localisation : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php:197`
- Cause et correction : Le seeder est utilise pour verifier le refus de fonctionnalite incompatible.
- Fichier modifie : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 039/107
- Test : `FAILED  Tests\Central\Feature\Admin\Features\FeatureCatalogTest > the fre…`
- Erreur : `Expected: Free plan missing: run FreePlanSeeder first.`
- Localisation : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php:197`
- Cause et correction : Le seeder est utilise pour verifier le refus de fonctionnalite incompatible.
- Fichier modifie : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 040/107
- Test : `FAILED  Tests\Central\Feature\Admin\Features\FeatureCatalogTest > the fre…`
- Erreur : `Expected: Free plan missing: run FreePlanSeeder first.`
- Localisation : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php:197`
- Cause et correction : Le seeder est utilise pour verifier le refus de fonctionnalite incompatible.
- Fichier modifie : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 041/107
- Test : `FAILED  Tests\Central\Feature\Admin\Features\FeatureCatalogTest > the fre…`
- Erreur : `Expected: Free plan missing: run FreePlanSeeder first.`
- Localisation : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php:197`
- Cause et correction : Le seeder est utilise pour verifier le refus de fonctionnalite incompatible.
- Fichier modifie : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 042/107
- Test : `FAILED  Tests\Central\Feature\Admin\Staff\StaffManagementTest > staff cre…`
- Erreur : `Expected response status code [201, 301, 302, 303, 307, 308] but received 500.`
- Localisation : `tests/Central/Feature/Admin/Staff/StaffManagementTest.php:212`
- Diagnostic partiel : Fixture plan gratuit ajoutee ; reste la notification en transaction.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 043/107
- Test : `FAILED  Tests\Central\Feature\Admin\Staff\StaffManagementTest > staff inv…`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Localisation : `tests/Central/Feature/Admin/Staff/StaffManagementTest.php:345`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 044/107
- Test : `FAILED  Tests\Central\Feature\Admin\Staff\StaffManagementTest > legacy us…`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Localisation : `tests/Central/Feature/Admin/Staff/StaffManagementTest.php:486`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 045/107
- Test : `FAILED  Tests\Central\Feature\Admin\Tenants\Tenan…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Tenants\Tenant].`
- Localisation : `tests/Central/Feature/Admin/Tenants/TenantManagementTest.php:140`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 046/107
- Test : `FAILED  Tests\Central\Feature\Admin\Tenants\TenantManagementTest > duplic…`
- Erreur : `Session is missing expected key [errors].`
- Localisation : `tests/Central/Feature/Admin/Tenants/TenantManagementTest.php:194`
- Cause et correction : Seeder du plan gratuit dans la fixture de creation.
- Fichier modifie : `tests/Central/Feature/Admin/Tenants/TenantManagementTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 047/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\Central…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Users\User].`
- Localisation : `tests/Central/Feature/Admin/Users/CentralUserModuleTest.php:120`
- Diagnostic partiel : Fixture plan gratuit ajoutee ; notification non validee.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 048/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\CentralUserModuleTest > approva…`
- Erreur : `Expected response status code [201, 301, 302, 303, 307, 308] but received 403.`
- Localisation : `tests/Central/Feature/Admin/Users/CentralUserModuleTest.php:173`
- Cause et correction : Inscription publique : refus avant verification, puis approbation sans changer la date de preuve.
- Fichier modifie : `tests/Central/Feature/Admin/Users/CentralUserModuleTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 049/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\MerchantApprovalWorkflowTest >…`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Localisation : `tests/Central/Feature/Admin/Users/MerchantApprovalWorkflowTest.php:196`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 050/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\MerchantApprovalWorkflowTest >…`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Localisation : `tests/Central/Feature/Admin/Users/MerchantApprovalWorkflowTest.php:222`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 051/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > cen…`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Localisation : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php:73`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 052/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > an…`
- Erreur : `Failed asserting that null matches expected 'Compte créé pour Invited. L’invitation a été envoyée.'.`
- Localisation : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php:103`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 053/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\UserAcco…  InvalidCountException`
- Erreur : `Method warning(<Any Arguments>) from Mockery_13_Illuminate_Log_LogManager should be called`
- Localisation : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php:126`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 054/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > cha…`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Localisation : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php:248`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 055/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > edi…`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Localisation : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php:263`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 056/107
- Test : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > an…`
- Erreur : `Failed asserting that null matches expected 'L’invitation a été envoyée.'.`
- Localisation : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php:332`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 057/107
- Test : `FAILED  Tests\Central\Feature\Auth\MerchantJourneyTest > the real status…`
- Erreur : `Failed asserting that 2 is identical to 1.`
- Localisation : `tests/Central/Feature/Auth/MerchantJourneyTest.php:61`
- Cause et correction : Retrait de la seconde presentation du meme message de session.
- Fichier modifie : `resources/views/central/pages/auth/registration-status.blade.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 058/107
- Test : `FAILED  Tests\Central\Feature\Auth\MerchantJourneyTest > progress retains…`
- Erreur : `Failed asserting that two arrays are identical.`
- Localisation : `tests/Central/Feature/Auth/MerchantJourneyTest.php:260`
- Cause et correction : Contrat de progression complete avec status_value et archive_url.
- Fichier modifie : `tests/Central/Feature/Auth/MerchantJourneyTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 059/107
- Test : `FAILED  Tests\Central\Feature\Auth\MiddlewareBoundaryTest…  LogicException`
- Erreur : `Shop profile reads require tenant context.`
- Localisation : chemin non etabli avec certitude dans le journal.
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 060/107
- Test : `FAILED  Tests\Central\Feature\Auth\RegistrationTest > new users can regis…`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Localisation : `tests/Central/Feature/Auth/RegistrationTest.php:50`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 061/107
- Test : `FAILED  Tests\Central\Feature\Auth\RegistrationTest > public registration…`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Localisation : `tests/Central/Feature/Auth/RegistrationTest.php:73`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 062/107
- Test : `FAILED  Tests\Central\Feature\Auth\RegistrationTes…  InvalidCountException`
- Erreur : `Method warning(<Any Arguments>) from Mockery_13_Illuminate_Log_LogManager should be called`
- Localisation : `tests/Central/Feature/Auth/RegistrationTest.php:105`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 063/107
- Test : `FAILED  Tests\Central\Feature\Auth\RegistrationTes…  InvalidCountException`
- Erreur : `Method warning(<Any Arguments>) from Mockery_13_Illuminate_Log_LogManager should be called`
- Localisation : `tests/Central/Feature/Auth/RegistrationTest.php:105`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 064/107
- Test : `FAILED  Tests\Central\Feature\Authorization\Admin…  UrlGenerationException`
- Erreur : `Missing required parameter for [Route: central.carriers.show] [URI: admin/carriers/{carrier}] [Missing parameter: carrier].`
- Localisation : `tests/Central/Feature/Authorization/AdminRouteAccessTest.php:108`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 065/107
- Test : `FAILED  Tests\Central\Feature\Authorization\Centr…  BadMethodCallException`
- Erreur : `Call to undefined method App\Models\Central\Domains\Domain::factory()`
- Localisation : `tests/Central/Feature/Authorization/CentralUserAccessTest.php:55`
- Cause et correction : DomainFactory explicite ; le modele ne dispose pas de factory().
- Fichier modifie : `tests/Central/Feature/Authorization/CentralUserAccessTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 066/107
- Test : `FAILED  Tests\Central\Feature\Authorization\Centr…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\User].`
- Localisation : `tests/Central/Feature/Authorization/CentralUserAccessTest.php:126`
- Cause : LocalAuthenticationSeeder ne cree plus les comptes manager/reader attendus ; documentation historique divergente.
- Statut : decision necessaire sur les comptes de demonstration.

## 067/107
- Test : `FAILED  Tests\Central\Feature\Authorization\RouteSecurityTest > central a…`
- Erreur : `Failed asserting that two arrays are identical.`
- Localisation : `tests/Central/Feature/Authorization/RouteSecurityTest.php:31`
- Cause et correction : Exception restreinte aux deux routes geographiques publiques GET/HEAD.
- Fichier modifie : `tests/Central/Feature/Authorization/RouteSecurityTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 068/107
- Test : `FAILED  Tests\Central\Feature\CentralManagementTe…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Users\User].`
- Localisation : `tests/Central/Feature/CentralManagementTest.php:103`
- Diagnostic partiel : Fixture plan gratuit ajoutee ; notification non validee.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 069/107
- Test : `FAILED  Tests\Central\Feature\CentralManagementTe…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Users\User].`
- Localisation : `tests/Central/Feature/CentralManagementTest.php:131`
- Diagnostic partiel : Fixture plan gratuit ajoutee ; notification non validee.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 070/107
- Test : `FAILED  Tests\Central\Feature\CentralManagementTest > creation and assign…`
- Erreur : `Expected response status code [201, 301, 302, 303, 307, 308] but received 500.`
- Localisation : `tests/Central/Feature/CentralManagementTest.php:157`
- Diagnostic partiel : Fixture plan gratuit ajoutee ; notification non validee.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 071/107
- Test : `FAILED  Tests\Central\Feature\CentralManagementTe…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Tenants\Tenant].`
- Localisation : `tests/Central/Feature/CentralManagementTest.php:247`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 072/107
- Test : `FAILED  Tests\Central\Feature\CentralManagementTest > the…  LogicException`
- Erreur : `Free plan missing: run FreePlanSeeder first.`
- Localisation : chemin non etabli avec certitude dans le journal.
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 073/107
- Test : `FAILED  Tests\Central\Feature\CentralManagementTest > ser…  LogicException`
- Erreur : `Free plan missing: run FreePlanSeeder first.`
- Localisation : chemin non etabli avec certitude dans le journal.
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 074/107
- Test : `FAILED  Tests\Central\Feature\CentralManagementTest > exp…  LogicException`
- Erreur : `The latest free plan has no active shops quota.`
- Localisation : chemin non etabli avec certitude dans le journal.
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 075/107
- Test : `FAILED  Tests\Central\Feature\Database\DocumentedCentralSchemaTest > cent…`
- Erreur : `Failed asserting that two arrays are identical.`
- Localisation : `tests/Central/Feature/Database/DocumentedCentralSchemaTest.php:142`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 076/107
- Test : `FAILED  Tests\Central\Feature\Settings\InternationalContactsTest > a repl…`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Localisation : `tests/Central/Feature/Settings/InternationalContactsTest.php:139`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 077/107
- Test : `FAILED  Tests\Central\Feature\Settings\InternationalContactsTest > person…`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Localisation : `tests/Central/Feature/Settings/InternationalContactsTest.php:148`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 078/107
- Test : `FAILED  Tests\Central\Integration\DashboardQueryCountTest > staff dashboa…`
- Erreur : `Expected response status code [200] but received 302.`
- Localisation : `tests/Central/Integration/DashboardQueryCountTest.php:28`
- Cause et correction : Redirection root attendue ; assertions SQL restent conservees.
- Fichier modifie : `tests/Central/Integration/DashboardQueryCountTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 079/107
- Test : `FAILED  Tests\Central\Integration\UserContactConcurrencyTest > two real f…`
- Erreur : `Failed asserting that two strings are identical.`
- Localisation : `tests/Central/Integration/UserContactConcurrencyTest.php:106`
- Diagnostic partiel : Fixture plan gratuit ajoutee ; comportement des processus reste a valider.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 080/107
- Test : `FAILED  Tests\Central\Integration\UserContactConcurrencyT…  LogicException`
- Erreur : `Free plan missing: run FreePlanSeeder first.`
- Localisation : chemin non etabli avec certitude dans le journal.
- Cause et correction : Initialisation explicite du plan gratuit dans la fixture de concurrence.
- Fichier modifie : `tests/Central/Integration/UserContactConcurrencyTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 081/107
- Test : `FAILED  Tests\Tenant\Database\DocumentedTenantS…  InvalidArgumentException`
- Erreur : `Database connection [tenant] not configured.`
- Localisation : `tests/Tenant/Database/DocumentedTenantSchemaTest.php:4`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 082/107
- Test : `FAILED  Tests\Tenant\Feature\CentralShopProvisioningTest > the durable ce…`
- Erreur : `Failed asserting that 1 is identical to 0.`
- Localisation : `tests/Tenant/Feature/CentralShopProvisioningTest.php:55`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 083/107
- Test : `FAILED  Tests\Tenant\Feature\Dashboard\DashboardController…  ViewException`
- Erreur : `Undefined variable $errors (View: /app/resources/views/tenant/pages/auth/login.blade.php)`
- Localisation : `tests/Tenant/Feature/Dashboard/DashboardControllerTest.php:116`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 084/107
- Test : `FAILED  Tests\Tenant\Feature\Dashboard\DashboardController…  ViewException`
- Erreur : `Undefined variable $errors (View: /app/resources/views/tenant/pages/auth/login.blade.php)`
- Localisation : `tests/Tenant/Feature/Dashboard/DashboardControllerTest.php:125`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 085/107
- Test : `FAILED  Tests\Tenant\Feature\ShopCreationWorkflowTest > a public registra…`
- Erreur : `Expected response status code [201, 301, 302, 303, 307, 308] but received 500.`
- Localisation : `tests/Tenant/Feature/ShopCreationWorkflowTest.php:57`
- Cause et correction : Initialisation explicite du plan gratuit ; erreurs en cascade possibles.
- Fichier modifie : `tests/Tenant/Feature/ShopCreationWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 086/107
- Test : `FAILED  Tests\Tenant\Feature\ShopCreationWorkflowTest > first shop is man…`
- Erreur : `Expected response status code [201, 301, 302, 303, 307, 308] but received 500.`
- Localisation : `tests/Tenant/Feature/ShopCreationWorkflowTest.php:91`
- Cause et correction : Initialisation explicite du plan gratuit ; erreurs en cascade possibles.
- Fichier modifie : `tests/Tenant/Feature/ShopCreationWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 087/107
- Test : `FAILED  Tests\Tenant\Feature\ShopCreationWorkflow…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\User].`
- Localisation : `tests/Tenant/Feature/ShopCreationWorkflowTest.php:129`
- Diagnostic partiel : Preparation commune du plan gratuit corrigee ; suite a diagnostiquer.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 088/107
- Test : `FAILED  Tests\Tenant\Feature\ShopCreationWorkflow…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Tenants\Tenant].`
- Localisation : `tests/Tenant/Feature/ShopCreationWorkflowTest.php:139`
- Diagnostic partiel : Preparation commune du plan gratuit corrigee ; suite a diagnostiquer.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 089/107
- Test : `FAILED  Tests\Tenant\Feature\ShopCreationWorkflowTest > t…  LogicException`
- Erreur : `Free plan missing: run FreePlanSeeder first.`
- Localisation : chemin non etabli avec certitude dans le journal.
- Cause et correction : Initialisation explicite du plan gratuit.
- Fichier modifie : `tests/Tenant/Feature/ShopCreationWorkflowTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 090/107
- Test : `FAILED  Tests\Tenant\Feature\ShopCreationWorkflow…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Tenants\Tenant].`
- Localisation : `tests/Tenant/Feature/ShopCreationWorkflowTest.php:185`
- Diagnostic partiel : Preparation commune du plan gratuit corrigee ; suite a diagnostiquer.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 091/107
- Test : `FAILED  Tests\Tenant\Feature\ShopCreationWorkflow…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Tenants\Tenant].`
- Localisation : `tests/Tenant/Feature/ShopCreationWorkflowTest.php:207`
- Diagnostic partiel : Preparation commune du plan gratuit corrigee ; suite a diagnostiquer.
- Statut : non resolu ; validation dynamique ciblee necessaire.

## 092/107
- Test : `FAILED  Tests\Tenant\Feature\TenantAdministrationIsolationTest > tenant a…`
- Erreur : `Failed asserting that 1 is identical to 3.`
- Localisation : `tests/Tenant/Feature/TenantAdministrationIsolationTest.php:60`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 093/107
- Test : `FAILED  Tests\Tenant\Feature\TenantRequestBoundaryTest > ready shop publi…`
- Erreur : `Expected response status code [503] but received 500.`
- Localisation : `tests/Tenant/Feature/TenantRequestBoundaryTest.php:101`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 094/107
- Test : `FAILED  Tests\Tenant\Feature\Users\ProfilePhotoPreparationTest > prepared…`
- Erreur : `Failed asserting that two strings are identical.`
- Localisation : `tests/Tenant/Feature/Users/ProfilePhotoPreparationTest.php:42`
- Cause et correction : Verification de la route photo tenant signee et isolation centrale.
- Fichier modifie : `tests/Tenant/Feature/Users/ProfilePhotoPreparationTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## 095/107
- Test : `FAILED  Tests\Tenant\Tenancy\DatabaseDiagnosticsT…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Roles\Role].`
- Localisation : `tests/Tenant/Tenancy/DatabaseDiagnosticsTest.php:27`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 096/107
- Test : `FAILED  Tests\Tenant\Tenancy\LocalDevelopmentData…  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Roles\Role].`
- Localisation : `tests/Tenant/Tenancy/LocalDevelopmentDataTest.php:34`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 097/107
- Test : `FAILED  Tests\Tenant\Tenancy\LocalDevelopmentDataTest > local seeding res…`
- Erreur : `Expected: No query results for model [App\Models\Central\Roles\Role].`
- Localisation : `tests/Tenant/Tenancy/LocalDevelopmentDataTest.php:105`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 098/107
- Test : `FAILED  Tests\Tenant\Tenancy\LocalDevelopmentDataTest > local seeding ref…`
- Erreur : `Failed asserting that an instance of class Illuminate\Database\Eloquent\ModelNotFoundException is an instance of class LogicException.`
- Localisation : `tests/Tenant/Tenancy/LocalDevelopmentDataTest.php:134`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 099/107
- Test : `FAILED  Tests\Tenant\Tenancy\SpatieIntegrationTest > Spatie caches permis…`
- Erreur : `Failed asserting that false is true.`
- Localisation : `tests/Tenant/Tenancy/SpatieIntegrationTest.php:151`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 100/107
- Test : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > test seeding creates…`
- Erreur : `Failed asserting that 3 is identical to 2.`
- Localisation : `tests/Tenant/Tenancy/TenancyFoundationTest.php:122`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 101/107
- Test : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > retrying test seedin…`
- Erreur : `Failed asserting that 3 is identical to 2.`
- Localisation : `tests/Tenant/Tenancy/TenancyFoundationTest.php:348`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 102/107
- Test : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > each domain selects…`
- Erreur : `Failed asserting that 3 is identical to 2.`
- Localisation : `tests/Tenant/Tenancy/TenancyFoundationTest.php:388`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 103/107
- Test : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > tenant and unknown h…`
- Erreur : `Expected response status code [404] but received 403.`
- Localisation : `tests/Tenant/Tenancy/TenancyFoundationTest.php:497`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 104/107
- Test : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > a failed migration r…`
- Erreur : `Exception [Exception] not thrown.`
- Localisation : `tests/Tenant/Tenancy/TenancyFoundationTest.php:603`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 105/107
- Test : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > normal seeding creat…`
- Erreur : `Failed asserting that 1 is identical to 0.`
- Localisation : `tests/Tenant/Tenancy/TenancyFoundationTest.php:629`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 106/107
- Test : `FAILED  Tests\Tenant\Tenancy\TenantAccountMailEventsTest > database accou…`
- Erreur : `Failed asserting that 1 is identical to 0.`
- Localisation : `tests/Tenant/Tenancy/TenantAccountMailEventsTest.php:79`
- Cause exacte, modification et contrat : non etablis ; ne pas deduire une correction du seul symptome.
- Statut : non resolu ; remonter le parcours et valider sur environnement isole.

## 107/107
- Test : `FAILED  Tests\Central\Feature\Admin\Billing\SaasBillingScenarioTest > inv…`
- Erreur : `Expected: <!DOCTYPE html>\n`
- Localisation : `tests/Central/Feature/Admin/Billing/SaasBillingScenarioTest.php:195`
- Cause et correction : Preparation de demonstration sans reservation manuelle ; absence de numero et compteur verifiee.
- Fichier modifie : `tests/Central/Feature/Admin/Billing/SaasBillingScenarioTest.php`.
- Statut : correction statique non validee ; risque de regression ou erreur secondaire.

## Validation proposee - commandes regroupees, non executees

Configurer $testCompose pour le projet de tests isole existant, puis :

```powershell
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Audit/CentralActivityTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Billing/SaasBillingScenarioTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Billing/SaasCreditNoteManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Billing/SaasPaymentManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Countries/CountryManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Domains/DomainManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Features/FeatureCatalogTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Staff/StaffManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Tenants/TenantManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Users/CentralUserModuleTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Users/MerchantApprovalWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Users/UserAccountManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Auth/MerchantJourneyTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Auth/RegistrationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Authorization/AdminRouteAccessTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Authorization/CentralUserAccessTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Authorization/RouteSecurityTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/CentralManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Database/DocumentedCentralSchemaTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Settings/InternationalContactsTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Integration/DashboardQueryCountTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Integration/UserContactConcurrencyTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Unit/ConfigurationLayoutTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Unit/ModelOrganizationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Unit/SubscriptionAssignmentValidationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Database/DocumentedTenantSchemaTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/CentralShopProvisioningTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/Dashboard/DashboardControllerTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/ShopCreationWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/TenantAdministrationIsolationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/TenantRequestBoundaryTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/Users/ProfilePhotoPreparationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/DatabaseDiagnosticsTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/LocalDevelopmentDataTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/SpatieIntegrationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/TenancyFoundationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/TenantAccountMailEventsTest.php --display-warnings --fail-on-warning --fail-on-risky
```

Les tests transversaux et de concurrence restent a examiner ; aucune commande ci-dessus ne constitue un resultat.


## Validation du 3 decembre 2026 : 56 echecs

Journal utilisateur : 731 reussis, 56 echoues, 7 ignores, 5332 assertions. Aucun test execute lors de cette intervention. Les noms tronques par Pest restent identifies par chemin et ligne quand disponibles.

### 01/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Billing\SubscripÔÇª  ValidationException`
- Erreur : `The payment field must be an array.`
- Fichier : `tests/Central/Feature/Admin/Billing/SubscriptionRequestAdministrationTest.php`.
- Correction preparee : Paiement externe : retirer reference obsolete, conserver methode, montant et preuve.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Billing/SubscriptionRequestAdministrationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 02/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Billing\SubscripÔÇª  ValidationException`
- Erreur : `The payment field must be an array.`
- Fichier : `tests/Central/Feature/Admin/Billing/SubscriptionRequestAdministrationTest.php`.
- Correction preparee : Paiement externe : retirer reference obsolete, conserver methode, montant et preuve.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Billing/SubscriptionRequestAdministrationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 03/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Billing\SubscriptionRequestWorkflowTeÔÇª`
- Erreur : `Expected: <!DOCTYPE html>\n`
- Fichier : `tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php` ; ligne journal : 319.
- Correction preparee : Verifier brouillon non numerote et libelles reels du formulaire.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 04/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Countries\CountryManagementTest > a nÔÇª`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Countries/CountryManagementTest.php` ; ligne journal : 77.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Countries/CountryManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 05/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Domains\DomainManagementTest > reviewÔÇª`
- Erreur : `Session is missing expected key [errors].`
- Fichier : `tests/Central/Feature/Admin/Domains/DomainManagementTest.php` ; ligne journal : 468.
- Correction preparee : Le formulaire cree un sous-domaine ; refuser les domaines complets reserves au service et au formulaire.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Domains/DomainManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 06/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Features\FeatureCatalogTest > initialÔÇª`
- Erreur : `Failed asserting that two variables reference the same object.`
- Fichier : `tests/Central/Feature/Admin/Features/FeatureCatalogTest.php` ; ligne journal : 189.
- Correction preparee : Appeler directement run() pour tester le mass assignment sans le unguard temporaire du wrapper Seeder Laravel.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Features/FeatureCatalogTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 07/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Staff\StaffManagementTest > staff creÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Staff/StaffManagementTest.php` ; ligne journal : 225.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Staff/StaffManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 08/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Staff\StaffManagementTest > staff invÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Staff/StaffManagementTest.php` ; ligne journal : 347.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Staff/StaffManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 09/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Staff\StaffManagementTest > legacy usÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Staff/StaffManagementTest.php` ; ligne journal : 488.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Staff/StaffManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 10/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Tenants\TenanÔÇª  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Tenants\Tenant].`
- Fichier : `tests/Central/Feature/Admin/Tenants/TenantManagementTest.php` ; ligne journal : 140.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Tenants/TenantManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 11/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Users\CentralUserModuleTest > an inviÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Users/CentralUserModuleTest.php` ; ligne journal : 124.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Users/CentralUserModuleTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 12/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Users\MerchantApprovalWorkflowTest >ÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Users/MerchantApprovalWorkflowTest.php` ; ligne journal : 196.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Users/MerchantApprovalWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 13/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Users\MerchantApprovalWorkflowTest >ÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Users/MerchantApprovalWorkflowTest.php` ; ligne journal : 222.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Users/MerchantApprovalWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 14/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > cenÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php` ; ligne journal : 73.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Users/UserAccountManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 15/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > anÔÇª`
- Erreur : `Failed asserting that null matches expected 'Compte cr├®├® pour Invited. LÔÇÖinvitation a ├®t├® envoy├®e.'.`
- Fichier : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php` ; ligne journal : 103.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Users/UserAccountManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 16/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Users\UserAccoÔÇª  InvalidCountException`
- Erreur : `Method warning(<Any Arguments>) from Mockery_11_Illuminate_Log_LogManager should be called`
- Fichier : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php` ; ligne journal : 126.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Users/UserAccountManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 17/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > chaÔÇª`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php` ; ligne journal : 248.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Users/UserAccountManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 18/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > ediÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php` ; ligne journal : 263.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Users/UserAccountManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 19/56
- Journal : `FAILED  Tests\Central\Feature\Admin\Users\UserAccountManagementTest > anÔÇª`
- Erreur : `Failed asserting that null matches expected 'LÔÇÖinvitation a ├®t├® envoy├®e.'.`
- Fichier : `tests/Central/Feature/Admin/Users/UserAccountManagementTest.php` ; ligne journal : 332.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Admin/Users/UserAccountManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 20/56
- Journal : `FAILED  Tests\Central\Feature\Auth\MiddlewareBoundaryTestÔÇª  LogicException`
- Erreur : `Shop profile reads require tenant context.`
- Fichier : `tests/Central/Feature/Auth/MiddlewareBoundaryTest.php`.
- Diagnostic partiel : ShopProfileCatalog exige tenancy initialisee ; le rendu direct doit recevoir un contexte valable.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Auth/MiddlewareBoundaryTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 21/56
- Journal : `FAILED  Tests\Central\Feature\Auth\RegistrationTest > new users can regisÔÇª`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Fichier : `tests/Central/Feature/Auth/RegistrationTest.php` ; ligne journal : 50.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Mise a jour : Trait CommittedAccountMail groupe explicitement : transaction externe retiree pour ce test seulement ; queue sync dans le groupe. Correction non testee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Auth/RegistrationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 22/56
- Journal : `FAILED  Tests\Central\Feature\Auth\RegistrationTest > public registrationÔÇª`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Fichier : `tests/Central/Feature/Auth/RegistrationTest.php` ; ligne journal : 73.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Mise a jour : Trait CommittedAccountMail groupe explicitement : transaction externe retiree pour ce test seulement ; queue sync dans le groupe. Correction non testee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Auth/RegistrationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 23/56
- Journal : `FAILED  Tests\Central\Feature\Auth\RegistrationTesÔÇª  InvalidCountException`
- Erreur : `Method warning(<Any Arguments>) from Mockery_11_Illuminate_Log_LogManager should be called`
- Fichier : `tests/Central/Feature/Auth/RegistrationTest.php` ; ligne journal : 105.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Mise a jour : Trait CommittedAccountMail groupe explicitement : echec SMTP execute hors transaction externe. Correction non testee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Auth/RegistrationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 24/56
- Journal : `FAILED  Tests\Central\Feature\Auth\RegistrationTesÔÇª  InvalidCountException`
- Erreur : `Method warning(<Any Arguments>) from Mockery_11_Illuminate_Log_LogManager should be called`
- Fichier : `tests/Central/Feature/Auth/RegistrationTest.php` ; ligne journal : 105.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Mise a jour : Trait CommittedAccountMail groupe explicitement : echec SMTP execute hors transaction externe. Correction non testee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Auth/RegistrationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 25/56
- Journal : `FAILED  Tests\Central\Feature\Authorization\AdminÔÇª  UrlGenerationException`
- Erreur : `Missing required parameter for [Route: central.carriers.show] [URI: admin/carriers/{carrier}] [Missing parameter: carrier].`
- Fichier : `tests/Central/Feature/Authorization/AdminRouteAccessTest.php` ; ligne journal : 108.
- Diagnostic partiel : Fixture carrier ajoutee ; autres parametres des routes doivent encore etre prepares.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Authorization/AdminRouteAccessTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 26/56
- Journal : `FAILED  Tests\Central\Feature\Authorization\CentrÔÇª  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\User].`
- Fichier : `tests/Central/Feature/Authorization/CentralUserAccessTest.php` ; ligne journal : 126.
- Correction preparee : Seeder sans comptes fictifs : fixtures explicites et idempotence controlee.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Authorization/CentralUserAccessTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 27/56
- Journal : `FAILED  Tests\Central\Feature\CentralManagementTest > staff invitation usÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/CentralManagementTest.php` ; ligne journal : 112.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/CentralManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 28/56
- Journal : `FAILED  Tests\Central\Feature\CentralManagementTest > creation and assignÔÇª`
- Erreur : `The expected [App\Notifications\Central\Auth\AccountInvitation] notification was not sent.`
- Fichier : `tests/Central/Feature/CentralManagementTest.php` ; ligne journal : 179.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/CentralManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 29/56
- Journal : `FAILED  Tests\Central\Feature\CentralManagementTeÔÇª  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Tenants\Tenant].`
- Fichier : `tests/Central/Feature/CentralManagementTest.php` ; ligne journal : 251.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/CentralManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 30/56
- Journal : `FAILED  Tests\Central\Feature\CentralManagementTest > theÔÇª  LogicException`
- Erreur : `Free plan missing: run FreePlanSeeder first.`
- Fichier : `tests/Central/Feature/CentralManagementTest.php`.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/CentralManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 31/56
- Journal : `FAILED  Tests\Central\Feature\CentralManagementTest > serÔÇª  LogicException`
- Erreur : `Free plan missing: run FreePlanSeeder first.`
- Fichier : `tests/Central/Feature/CentralManagementTest.php`.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/CentralManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 32/56
- Journal : `FAILED  Tests\Central\Feature\CentralManagementTest > expÔÇª  LogicException`
- Erreur : `The latest free plan has no active shops quota.`
- Fichier : `tests/Central/Feature/CentralManagementTest.php`.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/CentralManagementTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 33/56
- Journal : `FAILED  Tests\Central\Feature\Database\DocumentedCentralSchemaTest > centÔÇª`
- Erreur : `Failed asserting that two arrays are identical.`
- Fichier : `tests/Central/Feature/Database/DocumentedCentralSchemaTest.php` ; ligne journal : 142.
- Diagnostic partiel : Quatre tables centrales existent dans migrations et manquent dans les deux schemas documentes ; champs, index et relations restent a verifier avant documentation.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Database/DocumentedCentralSchemaTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 34/56
- Journal : `FAILED  Tests\Central\Feature\Settings\InternationalContactsTest > a replÔÇª`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Fichier : `tests/Central/Feature/Settings/InternationalContactsTest.php` ; ligne journal : 139.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Settings/InternationalContactsTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 35/56
- Journal : `FAILED  Tests\Central\Feature\Settings\InternationalContactsTest > personÔÇª`
- Erreur : `The expected [Illuminate\Auth\Notifications\VerifyEmail] notification was not sent.`
- Fichier : `tests/Central/Feature/Settings/InternationalContactsTest.php` ; ligne journal : 148.
- Diagnostic partiel : Notifications : RefreshDatabase ouvre une transaction, AccountMailEvents refuse le dispatch ; Queue::fake peut aussi intercepter les listeners. Isolation ciblee sans contourner afterCommit encore a construire.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Feature/Settings/InternationalContactsTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 36/56
- Journal : `FAILED  Tests\Central\Unit\ConfigurationLayoutTest > central project confÔÇª`
- Erreur : `Failed asserting that an array is null.`
- Fichier : `tests/Central/Unit/ConfigurationLayoutTest.php` ; ligne journal : 11.
- Diagnostic partiel : config/geography.php duplique config/central/geography.php et ne possede pas de consommateur actif identifie ; suppression physique interdite.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Central/Unit/ConfigurationLayoutTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 37/56
- Journal : `FAILED  Tests\Tenant\Database\DocumentedTenantSÔÇª  InvalidArgumentException`
- Erreur : `Database connection [tenant] not configured.`
- Fichier : `tests/Tenant/Database/DocumentedTenantSchemaTest.php` ; ligne journal : 4.
- Diagnostic partiel : Migration tenant exige connexion tenant initialisee ; ne jamais la remplacer par centrale.
- Mise a jour : Connexion tenant initialisee dans une base temporaire boutique distincte ; migrations et assertions conservent le contexte tenant. Correction non testee.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Database/DocumentedTenantSchemaTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 38/56
- Journal : `FAILED  Tests\Tenant\Feature\CentralShopProvisioningTest > the durable ceÔÇª`
- Erreur : `Failed asserting that 1 is identical to 0.`
- Fichier : `tests/Tenant/Feature/CentralShopProvisioningTest.php` ; ligne journal : 55.
- Correction preparee : Hypothese worker 128 Mio : seuil 512 uniquement dans le test ; restant a confirmer.
- Mise a jour : Diagnostic worker ajoute ; 5 tests reussis individuellement selon utilisateur avec image precedente. Hypothese limite memoire en suite longue non prouvee.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Feature/CentralShopProvisioningTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 39/56
- Journal : `FAILED  Tests\Tenant\Feature\Dashboard\DashboardControllerÔÇª  ViewException`
- Erreur : `Undefined variable $errors (View: /app/resources/views/tenant/pages/auth/login.blade.php)`
- Fichier : `tests/Tenant/Feature/Dashboard/DashboardControllerTest.php` ; ligne journal : 116.
- Correction preparee : Rendu direct : injecter ViewErrorBag et verifier formulaire local et CSRF.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Feature/Dashboard/DashboardControllerTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 40/56
- Journal : `FAILED  Tests\Tenant\Feature\Dashboard\DashboardControllerÔÇª  ViewException`
- Erreur : `Undefined variable $errors (View: /app/resources/views/tenant/pages/auth/login.blade.php)`
- Fichier : `tests/Tenant/Feature/Dashboard/DashboardControllerTest.php` ; ligne journal : 125.
- Correction preparee : Rendu direct : injecter erreurs et verifier affichage et action locale.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Feature/Dashboard/DashboardControllerTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 41/56
- Journal : `FAILED  Tests\Tenant\Feature\ShopCreationWorkflowTest > a public registraÔÇª`
- Erreur : `Failed asserting that two strings are equal.`
- Fichier : `tests/Tenant/Feature/ShopCreationWorkflowTest.php` ; ligne journal : 62.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Feature/ShopCreationWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 42/56
- Journal : `FAILED  Tests\Tenant\Feature\ShopCreationWorkflowÔÇª  AuthorizationException`
- Erreur : `This action is unauthorized.`
- Fichier : `tests/Tenant/Feature/ShopCreationWorkflowTest.php`.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Feature/ShopCreationWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 43/56
- Journal : `FAILED  Tests\Tenant\Feature\TenantAdministrationIsolationTest > tenant aÔÇª`
- Erreur : `Failed asserting that 1 is identical to 3.`
- Fichier : `tests/Tenant/Feature/TenantAdministrationIsolationTest.php` ; ligne journal : 60.
- Correction preparee : Hypothese worker 128 Mio : seuil 512 uniquement dans le test ; restant a confirmer.
- Mise a jour : Diagnostic worker ajoute, memoire 512 seulement en test ; cause non prouvee.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Feature/TenantAdministrationIsolationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 44/56
- Journal : `FAILED  Tests\Tenant\Feature\TenantRequestBoundaryTest > ready shop publiÔÇª`
- Erreur : `Expected response status code [503] but received 500.`
- Fichier : `tests/Tenant/Feature/TenantRequestBoundaryTest.php` ; ligne journal : 101.
- Diagnostic partiel : Table shop absente ; une erreur SQL ne doit pas devenir une reponse publique privee.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Feature/TenantRequestBoundaryTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 45/56
- Journal : `FAILED  Tests\Tenant\Tenancy\DatabaseDiagnosticsTÔÇª  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Roles\Role].`
- Fichier : `tests/Tenant/Tenancy/DatabaseDiagnosticsTest.php` ; ligne journal : 27.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/DatabaseDiagnosticsTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 46/56
- Journal : `FAILED  Tests\Tenant\Tenancy\LocalDevelopmentDataÔÇª  ModelNotFoundException`
- Erreur : `No query results for model [App\Models\Central\Roles\Role].`
- Fichier : `tests/Tenant/Tenancy/LocalDevelopmentDataTest.php` ; ligne journal : 34.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/LocalDevelopmentDataTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 47/56
- Journal : `FAILED  Tests\Tenant\Tenancy\LocalDevelopmentDataTest > local seeding resÔÇª`
- Erreur : `Expected: No query results for model [App\Models\Central\Roles\Role].`
- Fichier : `tests/Tenant/Tenancy/LocalDevelopmentDataTest.php` ; ligne journal : 105.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/LocalDevelopmentDataTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 48/56
- Journal : `FAILED  Tests\Tenant\Tenancy\LocalDevelopmentDataTest > local seeding refÔÇª`
- Erreur : `Failed asserting that an instance of class Illuminate\Database\Eloquent\ModelNotFoundException is an instance of class LogicException.`
- Fichier : `tests/Tenant/Tenancy/LocalDevelopmentDataTest.php` ; ligne journal : 134.
- Cause precise et correction : non etablies ; analyser le parcours et les fixtures avant modification.
- Risque : cas non resolu ; ne pas supposer que les donnees ou autorisations sont correctes.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/LocalDevelopmentDataTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 49/56
- Journal : `FAILED  Tests\Tenant\Tenancy\SpatieIntegrationTest > Spatie caches permisÔÇª`
- Erreur : `Failed asserting that false is true.`
- Fichier : `tests/Tenant/Tenancy/SpatieIntegrationTest.php` ; ligne journal : 151.
- Diagnostic partiel : Permission tenant products.manage : cause exacte non prouvee, verifier guard, attribution et cache.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/SpatieIntegrationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 50/56
- Journal : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > test seeding createsÔÇª`
- Erreur : `Failed asserting that 3 is identical to 2.`
- Fichier : `tests/Tenant/Tenancy/TenancyFoundationTest.php` ; ligne journal : 122.
- Correction preparee : Verifier deux proprietaires et un administrateur local distinct.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/TenancyFoundationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 51/56
- Journal : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > retrying test seedinÔÇª`
- Erreur : `Failed asserting that 3 is identical to 2.`
- Fichier : `tests/Tenant/Tenancy/TenancyFoundationTest.php` ; ligne journal : 348.
- Correction preparee : Verifier idempotence des proprietaires et administrateur local.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/TenancyFoundationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 52/56
- Journal : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > each domain selectsÔÇª`
- Erreur : `Failed asserting that 3 is identical to 2.`
- Fichier : `tests/Tenant/Tenancy/TenancyFoundationTest.php` ; ligne journal : 388.
- Correction preparee : Verifier isolation des deux proprietaires et administrateur local distinct.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/TenancyFoundationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 53/56
- Journal : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > tenant and unknown hÔÇª`
- Erreur : `Expected response status code [404] but received 403.`
- Fichier : `tests/Tenant/Tenancy/TenancyFoundationTest.php` ; ligne journal : 497.
- Diagnostic partiel : Frontiere HTTP 403 contre 404 : contrat et resolution routes a confirmer.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/TenancyFoundationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 54/56
- Journal : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > a failed migration rÔÇª`
- Erreur : `Exception [Exception] not thrown.`
- Fichier : `tests/Tenant/Tenancy/TenancyFoundationTest.php` ; ligne journal : 603.
- Diagnostic partiel : Provisionnement differe ; ancien chemin migration_parameters non consomme par TenantProvisioner actuel.
- Correction et risque : cas non resolu ; aucune garantie revendiquee.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/TenancyFoundationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 55/56
- Journal : `FAILED  Tests\Tenant\Tenancy\TenancyFoundationTest > normal seeding creatÔÇª`
- Erreur : `Failed asserting that 1 is identical to 0.`
- Fichier : `tests/Tenant/Tenancy/TenancyFoundationTest.php` ; ligne journal : 629.
- Correction preparee : Verifier compte administrateur local uniquement et absence en production.
- Risque : comportement non execute ; autres echecs en cascade possibles.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/TenancyFoundationTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### 56/56
- Journal : `FAILED  Tests\Tenant\Tenancy\TenantAccountMailEventsTest > database accouÔÇª`
- Erreur : `Failed asserting that 1 is identical to 0.`
- Fichier : `tests/Tenant/Tenancy/TenantAccountMailEventsTest.php` ; ligne journal : 79.
- Correction preparee : Hypothese worker 128 Mio : seuil 512 uniquement dans le test ; restant a confirmer.
- Mise a jour : Diagnostic worker ajoute ; 3 tests reussis individuellement selon utilisateur avec image precedente. Hypothese memoire non prouvee.
- Validation ciblee : `vendor/bin/pest tests/Tenant/Tenancy/TenantAccountMailEventsTest.php --display-warnings --fail-on-warning --fail-on-risky` dans le conteneur de tests isole.

### Commandes de validation regroupees

Avec `$testCompose` configure pour le projet de tests isole existant :

```powershell
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Billing/SubscriptionRequestAdministrationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Countries/CountryManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Domains/DomainManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Features/FeatureCatalogTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Staff/StaffManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Tenants/TenantManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Users/CentralUserModuleTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Users/MerchantApprovalWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Admin/Users/UserAccountManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Auth/MiddlewareBoundaryTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Auth/RegistrationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Authorization/AdminRouteAccessTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Authorization/CentralUserAccessTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/CentralManagementTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Database/DocumentedCentralSchemaTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Feature/Settings/InternationalContactsTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Central/Unit/ConfigurationLayoutTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Database/DocumentedTenantSchemaTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/CentralShopProvisioningTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/Dashboard/DashboardControllerTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/ShopCreationWorkflowTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/TenantAdministrationIsolationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Feature/TenantRequestBoundaryTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/DatabaseDiagnosticsTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/LocalDevelopmentDataTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/SpatieIntegrationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/TenancyFoundationTest.php --display-warnings --fail-on-warning --fail-on-risky
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest tests/Tenant/Tenancy/TenantAccountMailEventsTest.php --display-warnings --fail-on-warning --fail-on-risky
```

Aucune commande ci-dessus executee.

## Suivi complementaire : resultats communiques

- RegistrationTest : 4 echecs, 2 reussites, 43 assertions ; memes resultats avec QUEUE_ACCOUNT_MAIL_CONNECTION=sync. La configuration sync seule ne confirme donc pas une solution.
- CentralShopProvisioningTest : 5/5, 46 assertions avec image precedente ; TenantAccountMailEventsTest : 3/3, 23 assertions avec image precedente. Ces validations individuelles ne valident pas les corrections ulterieures ni le comportement en suite longue.
- L'hypothese du seuil worker en suite longue reste a confirmer ; ne pas presenter le seuil de 512 comme cause prouvee.
- Schema tenant (37/56) : preparation statique d'une base boutique temporaire distincte, initialisation de tenancy, migration sur la connexion tenant et verification des contraintes dans ce contexte ; nettoyage limite a la base de test par le garde existant. Non execute.
- Cas offres et quotas : FreePlanSeeder ajoute aux seules fixtures concernees ; les deux versions utilisees dans le scenario d'expiration sont composees avant toute attribution. Non execute.
- Configuration geographique : config/geography.php est suivi par Git et duplique config/central/geography.php ; recherche dans app, config, database, routes, tests et deployment : seul le test ConfigurationLayoutTest utilise l'ancienne cle. Le seeder GeographicAreaSeeder utilise central.geography.reference. Suppression physique non effectuee, sur instruction.
- Notifications : les resultats communiques ne sont pas reproduits ici. Une modification globale des transactions ou un commit manuel de RefreshDatabase ne sont pas acceptables ; l'isolation ciblee reste a finaliser.

### Avancement complementaire non valide

- Cas 21 a 24 : trait `tests/Support/CommittedAccountMail.php`, groupe explicite de tests RegistrationTest uniquement ; suppression de la transaction de test externe pour ces cas sans commit manuel, base temporaire et purge isolees existantes ; queue mail sync limitee a ces scenarios. Les 17 autres cas de notification restent a adapter et aucune validation dynamique n'a ete effectuee.
- Cas 37 : test `tests/Tenant/Database/DocumentedTenantSchemaTest.php` prepare une base tenant temporaire distincte, initialise tenancy et execute les migrations sur la connexion tenant ; les assertions de schema sont conservees. A valider sans exposer une base metier.
- Cas 38, 43 et 56 : `tests/Support/WorkerDiagnostics.php` capture code et raison d'arret, memoire, jobs disponibles/differes/reserves, echecs et etats des deploiements. Seuil 512 uniquement dans les trois tests ; hypothese de memoire non demontree. 38 et 56 deja reussis individuellement avec l'ancienne image selon l'utilisateur.
- Cas 10, 29 a 32 : fixtures FreePlanSeeder et composition des versions avant les abonnements dans TenantManagementTest et CentralManagementTest. A valider ; les autres preconditions ne sont pas presumees corrigees.
- La configuration geographique historique `config/geography.php` est candidate a suppression, sans suppression effectuee ; le consommateur courant GeographicAreaSeeder utilise `central.geography.reference`.
- Les jeux locaux historiques, le scenario de migration echouee, les routes et les schemas restent a poursuivre. Aucune validation ni execution de tests pendant cette intervention.

## Derniere reprise : inscription et schemas

- Resultats communiques : RegistrationTest 6/6, 49 assertions avec la version precedente du trait ; cette validation ne couvre pas la generalisation ulterieure. Les migrations tenant atteignent la comparaison du schema, qui signalait passkeys et tenant_authorization_state absentes de la documentation.
- Les scenarios de notification concernes sont groupes explicitement avec CommittedAccountMail ; isolation par base temporaire prefixee, queue synchrone limitee a ces scenarios, et gestionnaire de transactions standard pour les vrais callbacks. QueueFake laisse passer le listener cible la ou necessaire. Aucune execution n'a valide cette generalisation ; verifier particulierement ordre des tests, callbacks, jobs et caches.
- Les six tables signalees ont ete ajoutees aux deux diagrammes et au schema principal ; l'assertion de cle primaire tient compte des identifiants non auto-incrementes. La comparaison complete de toutes les migrations, contraintes, index et relations reste a effectuer et les schemas restent non valides.
- WorkerDiagnostics reutilise un seul listener par dispatcher et reinitialise son etat. Les proprietes WorkerStopping ont ete comparees aux sources Laravel installees. Non teste.
- DocumentedTenantSchemaTest ne tente le nettoyage qu'apres creation confirmee et utilise le garde de nom de base temporaire existant, meme si l'initialisation tenant echoue. Non teste.
- Les autres cas du journal des 56 restent ouverts lorsqu'aucune correction et preuve ciblee n'est indiquee. Les executions demandees sont interdites pendant cette intervention.

## Validation regroupee proposee, non executee

Depuis la racine du projet, utiliser le projet de tests isole existant. Une seule reconstruction est prevue :

```powershell
$testCompose = @('-p', 'aydra-tests', '-f', 'deployment/docker/compose.tests.yml')
docker compose @testCompose build tests
docker compose @testCompose up -d --wait mysql redis
$testsAydra = @(
    'tests/Central/Feature/Admin/Billing/SubscriptionRequestAdministrationTest.php'
    'tests/Central/Feature/Admin/Billing/SubscriptionRequestWorkflowTest.php'
    'tests/Central/Feature/Admin/Countries/CountryManagementTest.php'
    'tests/Central/Feature/Admin/Domains/DomainManagementTest.php'
    'tests/Central/Feature/Admin/Features/FeatureCatalogTest.php'
    'tests/Central/Feature/Admin/Staff/StaffManagementTest.php'
    'tests/Central/Feature/Admin/Tenants/TenantManagementTest.php'
    'tests/Central/Feature/Admin/Users/CentralUserModuleTest.php'
    'tests/Central/Feature/Admin/Users/MerchantApprovalWorkflowTest.php'
    'tests/Central/Feature/Admin/Users/UserAccountManagementTest.php'
    'tests/Central/Feature/Auth/RegistrationTest.php'
    'tests/Central/Feature/Auth/MiddlewareBoundaryTest.php'
    'tests/Central/Feature/Authorization/AdminRouteAccessTest.php'
    'tests/Central/Feature/Authorization/CentralUserAccessTest.php'
    'tests/Central/Feature/CentralManagementTest.php'
    'tests/Central/Feature/Database/DocumentedCentralSchemaTest.php'
    'tests/Central/Feature/Settings/InternationalContactsTest.php'
    'tests/Central/Unit/ConfigurationLayoutTest.php'
    'tests/Tenant/Database/DocumentedTenantSchemaTest.php'
    'tests/Tenant/Feature/CentralShopProvisioningTest.php'
    'tests/Tenant/Feature/Dashboard/DashboardControllerTest.php'
    'tests/Tenant/Feature/ShopCreationWorkflowTest.php'
    'tests/Tenant/Feature/TenantAdministrationIsolationTest.php'
    'tests/Tenant/Feature/TenantRequestBoundaryTest.php'
    'tests/Tenant/Tenancy/DatabaseDiagnosticsTest.php'
    'tests/Tenant/Tenancy/LocalDevelopmentDataTest.php'
    'tests/Tenant/Tenancy/SpatieIntegrationTest.php'
    'tests/Tenant/Tenancy/TenancyFoundationTest.php'
    'tests/Tenant/Tenancy/TenantAccountMailEventsTest.php'
)
docker compose @testCompose run --rm --no-deps -T tests php -d memory_limit=512M vendor/bin/pest @testsAydra --display-warnings --fail-on-warning --fail-on-risky
```
