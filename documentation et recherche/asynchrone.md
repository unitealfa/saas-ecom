# Mails de comptes : historique et configuration actuelle

> Architecture actuelle : voir [Workers Docker locaux](Workers-Docker-Locaux.md). DEV peut activer Gmail ; IGNORER et STABLE utilisent actuellement `array`. Les procédures historiques ci-dessous ne configurent pas les profils gérés par le lanceur. Ne pas relancer automatiquement un envoi dont le résultat est incertain.

> Pour activer localement les listeners en mode database avec Docker, consulter [Workers Docker locaux](Workers-Docker-Locaux.md). La valeur par défaut de l’application reste sync ; ne pas démarrer simultanément Windows et Docker.

## Portée de cette livraison

- Invitations centrales (création, renvoi central et personnel, renouvellement après changement d’adresse non vérifiée) : `AccountInvitationRequested`, `StaffInvitationResent` → `SendAccountInvitation`.
- Boutique : `TeamInvitationMailRequested`, `TeamInvitationMailResent` → `SendTeamInvitation` ; `WelcomeEmployeeMailRequested` → `SendWelcomeEmployee` ; `EmployeeEmailConfirmationRequested` → `SendEmployeeEmailConfirmation` ; `EmployeePasswordResetRequested` → `SendEmployeePasswordReset`.
- La vérification centrale et le mot de passe oublié central restent inchangés. Leur notification native et leurs réponses Fortify exigent une revue complémentaire pour garantir une URL préparée dans la requête, la compatibilité des tests existants et l’absence d’une classe supplémentaire non autorisée. Ne pas prétendre que tous les mails sont asynchrones.
- Correctifs séparés de `ProvisionTenantDatabase` : déploiement absent ignoré ; écritures d’échec réunies dans une transaction centrale.

## Configuration et déploiement

`QUEUE_ACCOUNT_MAIL_CONNECTION` vaut `sync` par défaut. L’exécution reste immédiate, sans worker requis. `database` est l’autre connexion prise en charge pour les nouveaux listeners. Ne pas activer `database` en production sans worker opérationnel ; ne pas modifier `QUEUE_CONNECTION` pour cette fonctionnalité. La file est `default`, distincte de `saas-documents` et `tenant-provisioning`. La connexion de queue database doit écrire dans la connexion physique centrale et ne doit pas avoir le marqueur `central: true` (Stancl doit ajouter `tenant_id`).

Lorsque l’infrastructure le permet : définir `QUEUE_ACCOUNT_MAIL_CONNECTION=database`, mettre à jour la configuration Laravel, puis utiliser un worker permanent :

```sh
php artisan queue:work database --queue=default --sleep=2 --tries=3 --timeout=60 --max-time=3600 --no-interaction -v
php artisan queue:restart
```

Exécuter `queue:restart` à chaque déploiement avec des workers actifs. Le modèle `deployment/supervisor/aydra-default.conf` est livré mais non installé. `aydra:local-queue` gère une tâche Windows supplémentaire uniquement en local ; aucun worker n’est lancé par l’installateur.

`MAIL_SMTP_TIMEOUT` est optionnel : valeur par défaut `null` comme avant. 20 secondes est une recommandation, pas une valeur imposée. Les listeners ont 3 tentatives au total, backoff 10/60/300 secondes, timeout 60 secondes. Vérifier `retry_after > timeout` et la capacité réelle du worker. Aucune modification du délai ou des tentatives des documents SaaS.

## Cohérence, sécurité et échecs

Les invitations centrales sont déclenchées après retour de `AuthorizationMutation` ou de la transaction de profil. Les mails tenant sont construits et déclenchés après retour du bloc transactionnel ou de la génération du token de récupération. Aucun modèle Eloquent ne figure dans les événements. Le helper refuse une transaction encore ouverte ou un contexte incorrect et intercepte les exceptions de préparation ou d’envoi. Le listener vérifie le contexte tenant et les UUID ; les URLs de boutique sont déjà préparées par `TenantInvitationUrl`. Les listeners de liens temporaires contrôlent leur expiration. Les listeners centraux, de bienvenue et de réinitialisation retrouvent le compte par UUID et adresse. Les invitations tenant et confirmations d’adresse envoient au destinataire du payload ; elles ne revérifient pas tous les changements métier avant l’envoi. La validité finale du lien est contrôlée par le parcours d’acceptation ou de confirmation existant. Un ancien e-mail peut donc encore être envoyé. Le message de réussite des invitations et de la confirmation d’adresse distingue sync et database ; les réponses génériques de récupération de mot de passe et d’enregistrement du compte restent génériques.

Laravel 13.34.0 : `Illuminate/Events/Dispatcher.php` 674–683 (connexion et file), 748–755 (options et chiffrement) ; `Illuminate/Queue/Queue.php` 196–200 (chiffrement du job). Stancl 3.10.1 : `QueueTenancyBootstrapper.php` 128–158 (payload, sauf `QueueFake`). Le job est chiffré ; la clé `APP_KEY` doit rester disponible aux workers. Ne pas journaliser les événements ni les URLs. Les exceptions transmises aux workers sont génériques ; les hooks `failed()` consignent une opération et une classe, pas les liens ni les jetons. Pour les invitations, priorité au compte central actif et vérifié de l’auteur, puis au propriétaire via `central_user_uuid` en tenant ; sinon journal seulement. La notification utilise le canal `database` et le centre central existant.

L'envoi n'est pas garanti exactement une fois : un timeout après acceptation SMTP peut entraîner un doublon. Une queue sans worker, un job expiré ou une configuration invalide ne garantissent pas la remise du mail. Les jobs échoués nécessitent une politique de rétention et de reprise ; ne jamais les purger sans décision explicite. Si un envoi échoue au moment du dépôt en queue, le helper journalise ; `failed()` ne peut pas s’exécuter si aucun job n’a été créé.

## Vérifications à exécuter localement

Tests Laravel non exécutés lors de la livraison. Vérifier les suites `ProvisioningFailureTest`, `AccountMailEventsTest`, `TenantAccountMailEventsTest`, `LocalAccountMailWorkerTest`, les parcours existants de comptes central et tenant et la suite complète. Les tests en base doivent utiliser une instance MySQL locale isolée. Le test de payload tenant doit utiliser la vraie connexion database : `Queue::fake()` ne produit pas le payload Stancl. Vérifier la génération des liens, les messages sync/database, les annulations de transactions, les échecs SMTP et le destinataire central. Aucun déploiement, aucune installation de Supervisor, aucune configuration de production effectués.


## État local au 25 novembre 2026

Le journal PowerShell fourni confirme 18 fichiers modifiés, 19 créés, 33 contrôles PHP 8.5.12 réussis et 37 cibles déjà appliquées au second passage. Les tests Laravel ont été bloqués à la découverte par `Pest\Exceptions\TestCaseAlreadyInUse` dans `TenantAccountMailEventsTest.php` : `tests/Pest.php` associe déjà le dossier Tenant à `Tests\TestCase`. Retirer uniquement la déclaration locale redondante `pest()->extend(TestCase::class);` dans ce nouveau test, puis relancer les tests sur une base locale isolée. Aucun résultat métier positif n’est établi par ce journal.


## Vérification de l’adresse e-mail centrale

En mode `QUEUE_ACCOUNT_MAIL_CONNECTION=database`, la demande est chiffrée et confiée à la file `default`. Le traitement ignore les demandes expirées et les adresses remplacées. Une erreur SMTP au résultat incertain ne provoque pas de nouvel envoi automatique. En mode `sync`, le comportement existant est conservé.

La validation Windows/Docker et les mesures des catalogues sont consignées dans le suivi.

## Cache des sept catalogues

Avec `AYDRA_REFERENCE_CACHE_BACKEND=redis`, les projections sont publiées avec une expiration native dans la base `catalogs`. Le verrou de reconstruction Redis a un jeton et une expiration. Deux scripts Lua vérifient le jeton lors de la publication et de la libération. Les marqueurs avant SQL et les générations restent sur le volume durable partagé comme source d’autorité. Une restauration AOF peut perdre des clés Redis et ne peut pas effacer un marqueur déjà posé sur ce volume. La génération est contrôlée avant et après chaque lecture chaude. En cas de Redis indisponible, saturé ou de marqueur incertain, lire MySQL. Si le volume de clôture est perdu ou restauré, garder le cache désactivé et repartir avec un identifiant inédit. Les anciennes projections Redis expirent selon leur TTL. Le nettoyage Artisan continue de cibler les fichiers historiques.

### Queues Redis et Horizon

Les e-mails et documents utilisent deux files Redis supervisées par Horizon. Le provisionnement, les migrations et les projections boutique utilisent la file MySQL `central-provisioning`, insérée dans la transaction métier, et un worker dédié. Son délai de 300 secondes reste inférieur à `retry_after=360`. Un sinistre Redis peut perdre des jobs d’e-mail ou document selon sa persistance. Ne relancer un envoi SMTP au résultat incertain qu’après vérification. Voir [la bascule Docker](<Workers-Docker-Locaux.md#bascule-vers-redis-et-horizon>).

Sans identifiant ou validation, les catalogues lisent directement MySQL. Définir
`AYDRA_REFERENCE_CACHE_DEPLOYMENT` avec un identifiant non secret, unique pour
chaque déploiement MySQL, identique dans Herd et Docker pour la même base. Tant
que `AYDRA_REFERENCE_CACHE_VALIDATED=false`, les catalogues configurés lisent
MySQL directement. `AYDRA_REFERENCE_CACHE_DIRECT_READS=true` force aussi cette
lecture.

Après validation, les six catalogues centraux disposent de 2 592 000 secondes
et le profil boutique de 86 400 secondes. Le répertoire dédié
`storage/framework/cache/aydra-catalogs-v1` isole la base, le catalogue,
la version et, pour le profil, l’UUID boutique. Spatie conserve son cache.
Redis reste écarté. Les mesures du 29 novembre sont consignées dans Suivi-Developpement-Aydra.md.

La connexion MySQL Laravel marque les écritures avant exécution. Ce point
commun couvre Eloquent, Query Builder, imports et seeders utilisant cette
connexion. Le commit ou rollback externe libère le marqueur et change la
génération. Les écritures de pays touchent aussi la géographie. Zones et
transporteurs invalident les projections de livraison concernées. Les offres
dépendent des plans, liaisons et fonctionnalités. Le profil dépend de shop,
shop_addresses et des métadonnées des médias de sa boutique.

Une lecture chaude compare les métadonnées avant et après la lecture du fichier. Le verrou d’écriture reste utilisé pour publier une reconstruction, faire tourner une génération ou nettoyer. Un remplissage commencé sous une génération remplacée est rejeté. Un
marqueur abandonné impose la lecture MySQL. Si l’enregistrement du marqueur
échoue, l’écriture concernée est suspendue pour éviter un cache périmé.

Avant un SQL externe, du PDO direct ou une désactivation temporaire, suspendre
les écritures, désactiver le cache validé sur tous les processus et les
redémarrer proprement. Reprendre les écritures seulement après la bascule.
Pour réactiver, choisir un nouvel identifiant commun. Appliquer la même
procédure après incident. Ne jamais retirer un marqueur selon son âge.
Avant un rollback du code, suspendre les écritures et invalider les sept
caches historiques avant de les resservir.

Le planificateur lance `aydra:prune-reference-cache` quotidiennement.
`aydra:prune-reference-cache --dry-run` compte les entrées expirées,
supplantées et les fichiers temporaires abandonnés. Un temporaire n'est
supprimé que sous le même verrou que sa publication, avec des métadonnées
valides et aucun écrivain enregistré. Les métadonnées et les verrous restent en place.

Après une interruption, les lectures reviennent à MySQL. La [procédure de récupération hors ligne](<Verification-Cache-Windows-Docker.md#récupération-administrative>) couvre les verrous et marqueurs abandonnés. Après une période sans invalidations, activer le cache sur un identifiant inédit commun à Herd et Docker.

### Validation SMTP de bout en bout

Effectuer ce contrôle uniquement avec une boîte de test contrôlée et explicitement autorisée. Gmail DEV a été validé manuellement ; cette procédure isolée reste distincte.

1. Dans une copie de test, utiliser une base MySQL locale dédiée et vide (`aydra_test_smtp`) et un compte MySQL limité à cette base. Configurer `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_DATABASE=aydra_test_smtp`, `DB_URL=null`, `APP_URL=http://aydra.localhost:8010`, `SAAS_BASE_DOMAIN=aydra.localhost`, `SESSION_COOKIE=aydra_smtp_test`, `SESSION_CONNECTION=mysql`, `QUEUE_ACCOUNT_MAIL_CONNECTION=database`, `DB_QUEUE_CONNECTION=mysql`, `DB_QUEUE=default`, `DB_QUEUE_TABLE=jobs` et `DB_QUEUE_RETRY_AFTER=90`. Configurer aussi une clé applicative propre à la copie et le transport autorisé (`MAIL_MAILER=smtp`, relais, port, identifiants et expéditeur). Garder le planificateur et les autres workers de la copie arrêtés.
2. Dans la copie, contrôler d'abord les deux bases affichées, le mode `database`, la file `default`, le transport `smtp` et l'URL de test. Exécuter les commandes d'écriture uniquement si les deux connexions désignent `aydra_test_smtp`.

   ```powershell
   $aydraPhp = 'C:/Users/habou/.config/herd/bin/php85/php.exe'
   $probe = @'
   dump(DB::connection()->getDatabaseName(), DB::connection(config('queue.connections.database.connection'))->getDatabaseName(), config('queue.account_mail_connection'), config('queue.connections.database.queue'), config('mail.default'), config('app.url'));
   '@
   & $aydraPhp artisan tinker --no-interaction --execute $probe
   & $aydraPhp artisan migrate --no-interaction
   & $aydraPhp artisan db:seed --class='Database\Seeders\Central\CountrySeeder' --no-interaction
   & $aydraPhp artisan db:seed --class='Database\Seeders\Central\FreePlanSeeder' --no-interaction
   & $aydraPhp artisan serve --host=127.0.0.1 --port=8010 --no-interaction
   ```

3. En navigation privée, inscrire le commerçant fictif sur `http://aydra.localhost:8010/register` avec la boîte autorisée, puis se connecter. L'inscription demande déjà la vérification. Renvoyer seulement si aucun job n'a été créé. Dans un second terminal de la même copie, vérifier qu'il y a un seul job et que la commande du listener se déchiffre avec la clé de la copie. Le contrôle affiche seulement un booléen.

   ```powershell
   $aydraPhp = 'C:/Users/habou/.config/herd/bin/php85/php.exe'
   $probe = @'
   $p = json_decode(DB::table('jobs')->where('queue', 'default')->sole()->payload, true, flags: JSON_THROW_ON_ERROR); dump(str_contains($p['displayName'], 'SendAccountVerification') && str_starts_with(decrypt($p['data']['command']), 'O:'));
   '@
   & $aydraPhp artisan tinker --no-interaction --execute $probe
   & $aydraPhp artisan queue:work database --queue=default --once --tries=3 --timeout=60 --no-interaction
   & $aydraPhp artisan queue:failed --no-interaction
   ```

4. Vérifier l'acceptation dans les traces du relais SMTP puis la réception dans la boîte. Dans la session du compte fictif, ouvrir le lien avant expiration et vérifier que l'adresse devient vérifiée, puis que le compte attend toujours l'approbation administrative. Pour vérifier l'expiration sur un compte encore non vérifié, faire un second essai avec une autre boîte explicitement autorisée et attendre l'heure du paramètre `expires` avant le premier clic. Le lien doit être refusé et l'adresse doit rester non vérifiée. Ne reporter aucun lien signé ni secret SMTP.
