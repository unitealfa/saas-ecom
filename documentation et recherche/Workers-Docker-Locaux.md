# Docker local — configuration actuelle

Utiliser `deployment/docker/compose.final.yml`, avec `compose.smtp.yml` uniquement pour activer explicitement Gmail. Les secrets et la configuration applicative restent hors dépôt. Les comptes MySQL applicatif et provisioning doivent être préparés séparément. Le stockage persistant et les trois volumes existants sont conservés.

Avant de démarrer, arrêter proprement les workers Windows ou Docker consommant les mêmes files. Le mode Windows exige `AYDRA_LOCAL_WORKERS=windows` ; son démarrage est refusé si Docker est inaccessible ou si des conteneurs sont actifs. Ce contrôle ponctuel ne protège pas contre un démarrage concurrent ultérieur. La commande `aydra:docker-workers check` vérifie la configuration et les files depuis le conteneur applicatif, sans démarrer de service.

Pour revenir aux lectures MySQL directes du catalogue, définir `AYDRA_REFERENCE_CACHE_DIRECT_READS=true` dans le fichier applicatif externe puis recréer les processus concernés après sécurisation des files. Ne pas activer le cache si son volume partagé ou sa cohérence n’est pas validé.

La configuration des tests est indépendante : `deployment/docker/compose.tests.yml`. Aucune migration ou initialisation des bases définitives n’est automatique. Gmail nécessite le secret externe et le réseau SMTP explicite ; l’activation peut traiter des jobs déjà en attente, qui doivent être vérifiés au préalable.

---

# Historique — ancienne architecture, commandes obsolètes

Les commandes et modes ci-dessous sont conservés à titre historique et ne doivent plus être utilisés.

# Workers Docker locaux Aydra

Périmètre : Windows/Herd, MySQL natif et Docker Desktop Linux. Compose supervise Redis, le Scheduler et les consommateurs du driver sélectionné. Le runtime PHP 8.5 inclut PhpRedis. Le projet est monté en lecture seule, avec stockage partagé et volume vendor Linux isolé. Aucun déploiement distant ni push d’image.

## Installation initiale

1. Vérifier PHP 8.5, Docker Desktop en mode Linux et Compose V2. Arrêter les tâches historiques (`php artisan aydra:local-queue stop`) lorsqu'aucun travail critique n'est en cours ; arrêter aussi tout worker ou Scheduler lancé manuellement. Ne pas lancer Docker sur une base de production, ni exposer MySQL à Internet.
2. Docker Desktop doit être lancé en mode conteneurs Linux avec le contexte local par défaut ou desktop-linux. Aucun login Docker Hub requis pour un usage normal des images publiques ; un accès Internet est nécessaire à la première construction. L’installateur Python ajoute uniquement les fichiers du projet, pas Docker Desktop lui-même.
3. L’image est construite automatiquement par `aydra:docker-workers check` ou `start`, avec un tag local calculé à partir du Dockerfile. Si le tag existe, il est réutilisé. Le contexte de build se limite à deployment/docker et exclut tout sauf le Dockerfile. Git contient les recettes, jamais les images ni les volumes.
4. Renseigner dans le .env Windows existant : `AYDRA_LOCAL_WORKERS=docker`, `QUEUE_ACCOUNT_MAIL_CONNECTION=database`. Conserver `APP_ENV=local`, `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, le nom et les identifiants MySQL locaux existants, `QUEUE_CONNECTION=database`, `DB_QUEUE_CONNECTION=mysql`, `CACHE_STORE=database`, `FILESYSTEM_DISK=local`. Ne pas changer APP_KEY. DB_URL et DB_SOCKET doivent être absents/vides et le SSL MySQL distant n'est pas pris en charge par ce mode. Les conteneurs utilisent host.docker.internal ; leur accès MySQL doit être autorisé uniquement depuis le réseau Docker local, avec les droits existants sur la centrale et les bases boutique. Si refus MySQL, vérifier le compte utilisateur/hôte exact et le pare-feu ; aucune modification SQL automatique.
5. Créer le mot de passe Redis et lancer les contrôles avec les commandes ci-dessous. `check` démarre Redis, prépare les dépendances Linux et vérifie la configuration sans consommer de jobs. Redis reste démarré après ce contrôle.
6. Démarrer avec `aydra:docker-workers start` ou lors du lancement habituel du serveur. `restart` arrête les workers avant de recréer le conteneur Redis avec le même volume. `stop` arrête les workers, puis Redis. Éviter un arrêt pendant une migration ou un envoi.

### Redis local — phase 1

Redis écoute uniquement sur `127.0.0.1:6379` depuis Herd et sur `redis:6379` depuis Docker. Il utilise un volume nommé, AOF, `noeviction`, un plafond de 128 Mio pour les données et 384 Mio pour le conteneur. Le mot de passe aléatoire est stocké dans un fichier privé ignoré par Git et monté comme secret. Laisser `REDIS_HOST=127.0.0.1` et `REDIS_PORT=6379` dans le contexte Herd. Après modification du secret, utiliser `restart`.

Connexions préparées : `default` (0), `cache` (1), `sessions` (2), `queues` (3), `locks` (4), `permissions` (5), `rate_limiter` (6). Les bases logiques partagent le même compte et la même instance. Elles ne constituent pas une frontière de sécurité. Les queues, les sessions et le cache continuent d’utiliser MySQL.

Depuis la racine Aydra, avec Docker Desktop Linux actif et le `.env` local préparé à l’étape 4 :

```powershell
$php = 'C:\Users\habou\.config\herd\bin\php85\php.exe'
& $php --ri redis
if ($LASTEXITCODE -ne 0) { throw 'Activez PhpRedis pour PHP 8.5 dans Herd.' }

$secret = Join-Path (Get-Location) 'storage/app/private/aydra-redis.password'
if (-not (Test-Path -LiteralPath $secret)) {
    $bytes = New-Object byte[] 32
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    $ascii = [Text.Encoding]::ASCII.GetBytes(([BitConverter]::ToString($bytes) -replace '-', '').ToLowerInvariant())
    $file = [IO.File]::Open($secret, [IO.FileMode]::CreateNew)
    try { $file.Write($ascii, 0, $ascii.Length) } finally { $file.Dispose() }
}
& $php artisan config:clear --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Impossible de vider la configuration locale.' }
& $php artisan aydra:docker-workers check --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Le contrôle Docker a échoué.' }
& $php artisan aydra:docker-workers start --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Le démarrage Docker a échoué.' }
& $php artisan aydra:docker-workers status --no-interaction
& $php artisan test tests/Central/Unit/LocalDockerWorkersTest.php
```

Si PhpRedis manque dans Herd, utiliser `& $php --ini` et `& $php -i | Select-String 'Thread Safety|Architecture|extension_dir'`. Placer `php_redis.dll` dans le répertoire d’extensions indiqué, ajouter `extension=redis` dans le `php.ini` chargé, puis redémarrer Herd. Choisir la DLL qui correspond au PHP local. [Binaires officiels PhpRedis pour PHP 8.5](https://pecl.php.net/package/redis/6.3.0/windows).

Le contrôle compare la configuration effective et vérifie que Herd et Docker atteignent la même instance. Le statut attendu est Redis sain et quatre workers actifs. Pour vérifier que le serveur refuse un client sans mot de passe :

```powershell
$containers = @(docker ps --filter 'label=com.docker.compose.service=redis' --format '{{.ID}}')
if ($containers.Count -ne 1) { throw 'Identifiez le conteneur Redis Aydra avant de poursuivre.' }
docker exec $containers[0] redis-cli --raw ping
# Attendu : NOAUTH Authentication required.
```

## Files et sécurité

- provisioning : central-provisioning / tenant-provisioning ; 3 essais, 300 s ; création, migrations, projection.
- documents : database / saas-documents ; 1 essai, 60 s ; documents et notifications SaaS.
- account-mail : database / default ; 3 essais, 60 s ; nouveaux listeners de comptes.
- scheduler : schedule:work ; un seul exemplaire. Les politiques de reprise existantes sont conservées.
- Mail : les tests automatisés utilisent un transport mémoire sans envoi réseau et une instance Redis isolée. Pour la validation réelle, utiliser Gmail SMTP sur le port 587 avec TLS et vérification du certificat, via deployment/docker/compose.smtp.yml et les secrets externes Docker. Tester uniquement avec des données fictives et une adresse contrôlée par le développeur. Vérifier les jobs existants avant de démarrer Horizon ; ne pas relancer les envois historiques automatiquement. La réception effective et les pièces jointes sont à vérifier dans la boîte de test. Aucun secret SMTP ni accès Internet ne doit être ajouté à la pile Docker de tests.
- APP_KEY et paramètres effectifs sont comparés entre hôte et conteneur, sans afficher les valeurs. Le code local est monté, jamais intégré au contexte de build ni publié. Les conteneurs ont accès aux secrets et documents locaux indispensables : ne jamais utiliser une image non fiable. Les logs peuvent contenir des informations privées, ne pas les publier.
- Les modifications de PHP sont détectées au prochain démarrage de serve ; si serve reste ouvert, lancer restart. Composer Linux est isolé de vendor Windows. Ne jamais lancer deux systèmes de supervision sur la même file/base. Ne pas partager une base de test avec production. Aucun reset, migration, purge ou seeder exécuté par l'installateur.

## Validation

Chaque worker effectue la sonde avant de commencer à traiter les jobs. En cas de configuration modifiée, utiliser `aydra:docker-workers restart` si les conteneurs en cours ne la reprennent pas. Les tests Pest ciblés ne démarrent pas Docker.

## Correctif de préparation Composer

Composer installe d'abord les paquets dans un répertoire temporaire Linux, puis les copie dans le volume dédié et génère l'autoloader depuis /app. Le volume est identifié aussi par le script d'installation et utilise nocopy, afin de ne jamais importer les dépendances Windows. Aucun ancien volume n'est supprimé. Les services exécutent la sonde avant leur commande et créent le marqueur de disponibilité. Ne pas effacer vendor Windows ni utiliser docker system prune pour ce dépannage.

La vérification e-mail centrale utilise également account-mail avec la file database/default. Les sept catalogues partagent /app/storage avec Herd. Avant leur activation, suivre la [sonde et la procédure de bascule](<Verification-Cache-Windows-Docker.md>). Une bascule sûre suspend les écritures, redémarre les processus avec la même configuration et utilise un nouvel identifiant après incident ou repli.

## Bascule vers Redis et Horizon

La phase 1 est déjà installée. Conserver le secret, le port et le volume. Horizon 5.52 gère les e-mails et documents. Le provisionnement garde son worker MySQL, avec un Scheduler indépendant. L’interface et les API Horizon sont réservées au root central actif et vérifié. Redis dispose de bases distinctes pour les catalogues (7) et les métadonnées Horizon (8), en plus des connexions 0 à 6.

```powershell
$php = 'C:\Users\habou\.config\herd\bin\php85\php.exe'
$composer = 'C:\Users\habou\.config\herd\bin\composer.phar'
& $php $composer install --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix --no-interaction
```

1. Suspendre tous les producteurs HTTP et CLI et arrêter le Scheduler. Garder les trois anciens workers MySQL actifs jusqu’à la vidange. Le mode maintenance HTTP seul ne suspend pas le Scheduler.
2. Vérifier les jobs d’e-mail et de document disponibles, réservés et différés. Attendre les jobs différés ou traiter leur reprise individuellement selon leur métier. Garder les tables et l’historique. Démarrer Horizon quand ces deux files MySQL sont vides. Les jobs `tenant-provisioning` restent traités par le worker MySQL.
3. Arrêter les anciens consommateurs et appliquer les variables ci-dessous, toujours avec les producteurs suspendus. Démarrer, vérifier la consommation d’un job autorisé et reprendre les producteurs. Conserver `SESSION_DRIVER=database` pour les sessions centrales et boutique.

```powershell
docker ps --filter 'label=com.docker.compose.service=scheduler'
docker stop '<ID_SCHEDULER_AYDRA>'
$jobs = @'
dump(DB::table('jobs')->whereIn('queue', ['default', 'saas-documents'])->select('queue')->selectRaw('COUNT(*) as total, SUM(reserved_at IS NOT NULL) as reserved, SUM(available_at > UNIX_TIMESTAMP()) as delayed')->groupBy('queue')->get());
'@
& $php artisan tinker --execute $jobs --no-interaction
# Après vidange
& $php artisan aydra:docker-workers stop --no-interaction
```

```dotenv
QUEUE_CONNECTION=redis
QUEUE_ACCOUNT_MAIL_CONNECTION=redis
REDIS_QUEUE_RETRY_AFTER=90
CACHE_STORE=redis
CACHE_LIMITER_STORE=redis-limiter
CACHE_SCHEDULER_STORE=redis-locks
PERMISSION_CACHE_STORE=redis-permissions
REDIS_PREFIX=aydra:local:
REDIS_PERMISSIONS_PREFIX=aydra:local:permissions:
HORIZON_PREFIX=aydra:local:horizon:
AYDRA_REFERENCE_CACHE_BACKEND=redis
AYDRA_REFERENCE_CACHE_DEPLOYMENT=identifiant-inedit
AYDRA_REFERENCE_CACHE_VALIDATED=false
AYDRA_REFERENCE_CACHE_DIRECT_READS=true
```

Choisir des préfixes uniques lorsque plusieurs environnements partagent Redis. Après la sonde et les tests isolés, activer le cache des catalogues avec `AYDRA_REFERENCE_CACHE_VALIDATED=true` et `AYDRA_REFERENCE_CACHE_DIRECT_READS=false`, puis redémarrer Herd et Docker ensemble. Changer d’identifiant après une période sans invalidations.

```powershell
& $php artisan config:clear --no-interaction
& $php artisan aydra:docker-workers check --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Controle Docker non valide.' }
& $php artisan aydra:docker-workers start --no-interaction
& $php artisan aydra:docker-workers status --no-interaction
& $php artisan horizon:status --no-interaction
```

### Panne et retour arrière

Redis indisponible ou saturé bloque les usages critiques au lieu d’activer un autre driver. Les catalogues reviennent à MySQL. Les tâches boutique restent dans MySQL. Les autorisations effectives et leurs attributions sont vérifiées en MySQL. Après restauration, renouveler l’identifiant des catalogues si leur état est incertain. Garder le préfixe de queues jusqu’à la vidange.

Pour revenir à MySQL, suspendre les producteurs et laisser Horizon vider les jobs disponibles, différés et réservés. Vérifier les deux files Redis avant d’arrêter Horizon.

```powershell
$queues = @'
dump(Queue::connection('redis')->size('default'), Queue::connection('redis')->size('saas-documents'));
'@
& $php artisan tinker --execute $queues --no-interaction
```

Quand les deux compteurs sont à zéro, arrêter Docker. Remettre `QUEUE_CONNECTION`, `QUEUE_ACCOUNT_MAIL_CONNECTION` et `CACHE_STORE` à `database`. Retirer les réglages `CACHE_LIMITER_STORE`, `CACHE_SCHEDULER_STORE` et `PERMISSION_CACHE_STORE` de la bascule Redis. Les sessions centrales et boutique restent dans leurs bases MySQL. Garder temporairement les catalogues en lecture directe. Vider la configuration et redémarrer.

### Tests isolés

Les tests utilisent MySQL local temporaire et Redis isolé sur le port 16379. Provoquer interruption, mauvais mot de passe, perte de métadonnées ou saturation uniquement dans cette instance. Pour tester la persistance, écrire une clé de test, attendre la synchronisation AOF ou arrêter proprement, redémarrer le conteneur de test et vérifier la clé. Le répertoire de test est conservé. Contrôler les jobs différés et réservés, l’absence de fuite entre boutiques et le repli des catalogues.

```powershell
$testContainer = 'aydra-redis-test-' + [guid]::NewGuid().ToString('N')
$redisTestDir = Join-Path (Get-Location) ('storage/framework/testing/' + $testContainer)
New-Item -ItemType Directory -Path $redisTestDir -Force | Out-Null
docker run -d --name $testContainer -p 127.0.0.1:16379:6379 --mount "type=bind,source=$redisTestDir,target=/data" redis:8.10.3-alpine redis-server --protected-mode no --appendonly yes --maxmemory 128mb --maxmemory-policy noeviction
if ($LASTEXITCODE -ne 0) { throw 'Redis de test non demarre.' }
$env:AYDRA_TEST_REDIS_PORT = '16379'
try {
    & $php artisan test tests/Central/Unit/LocalDockerWorkersTest.php tests/Central/Integration/RedisInfrastructureTest.php tests/Central/Integration/ReferenceCacheDirectReadsTest.php tests/Central/Integration/AccountVerificationDatabaseQueueTest.php tests/Tenant/Feature/Shop/ShopProfileDirectReadsTest.php
} finally {
    Remove-Item Env:AYDRA_TEST_REDIS_PORT
    docker stop $testContainer
}
```

## Web Docker expérimental et transport Redis

Herd/TCP reste le mode par défaut. Les deux modes web utilisent la même image PHP-FPM, Nginx, OPcache, le volume de données Redis et le stockage partagé ; seul le transport Redis change. Le port HTTP 127.0.0.1:80 doit être libéré par Herd avant Nginx. Domaines, APP_URL, cookies et liens signés restent inchangés. MySQL, sessions et provisionnement restent sur Windows/MySQL. Le socket utilise un volume Linux, le groupe 19001 et le mode 770 ; le démarrage vérifie les accès effectifs de www-data. Docker Compose 2.24.4 ou plus récent est nécessaire pour !reset.

Avant chaque bascule, suspendre les producteurs HTTP et CLI ainsi que le scheduler, attendre les jobs en cours, vérifier les files disponibles, différées et réservées, puis arrêter proprement les services. Queue::size additionne ces trois états. Traiter séparément les jobs échoués. Ne pas démarrer deux ensembles de workers. Les volumes, secrets et .env sont conservés.

Depuis PowerShell à la racine Aydra :

```powershell
$php = 'C:\Users\habou\.config\herd\bin\php85\php.exe'
$queueCheck = 'dump(Queue::connection("redis")->size("default"), Queue::connection("redis")->size("saas-documents"));'
$sha = [Security.Cryptography.SHA256]::Create()
try { $hash = $sha.ComputeHash([Text.Encoding]::UTF8.GetBytes((Get-Location).Path.Replace('\', '/').ToLowerInvariant())) } finally { $sha.Dispose() }
$project = 'aydra-' + (-join ($hash | ForEach-Object { $_.ToString('x2') })).Substring(0, 12)
$stopScheduler = {
    $scheduler = @(docker ps --filter "label=com.docker.compose.project=$project" --filter 'label=com.docker.compose.service=scheduler' --format '{{.ID}}')
    if ($scheduler.Count -ne 1) { throw 'Identifiez le scheduler Aydra avant de continuer.' }
    docker stop --time 330 $scheduler[0]
    if ($LASTEXITCODE -ne 0) { throw 'Arrêt du scheduler échoué.' }
}
# Mode Herd/TCP actuel : arrêter les producteurs ; les deux résultats doivent être zéro.
& $stopScheduler
& $php artisan tinker --execute $queueCheck --no-interaction
& $php artisan aydra:docker-workers stop --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Arrêt incomplet : ne pas basculer.' }

# Web Docker + Redis TCP : arrêter Herd avant de libérer le port 80.
$env:AYDRA_DOCKER_WEB = '1'
Remove-Item Env:AYDRA_DOCKER_REDIS_TRANSPORT -ErrorAction SilentlyContinue
& $php artisan aydra:docker-workers start --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Démarrage web/TCP échoué.' }
& $php artisan aydra:docker-workers status --no-interaction

# Suspendre les producteurs, vérifier les files à zéro, puis arrêter.
& $stopScheduler
& $php artisan tinker --execute $queueCheck --no-interaction
& $php artisan aydra:docker-workers stop --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Arrêt web/TCP incomplet.' }

# Web Docker + Redis socket : aucun port Redis TCP.
$env:AYDRA_DOCKER_REDIS_TRANSPORT = 'socket'
& $php artisan aydra:docker-workers start --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Démarrage web/socket échoué.' }
& $php artisan aydra:docker-workers status --no-interaction
$fpm = @(docker ps --filter "label=com.docker.compose.project=$project" --filter 'label=com.docker.compose.service=php-fpm' --format '{{.ID}}')
if ($fpm.Count -ne 1) { throw 'Impossible d’identifier le PHP-FPM Aydra.' }
docker exec $fpm[0] php artisan tinker --execute $queueCheck --no-interaction
docker exec $fpm[0] php artisan horizon:status --no-interaction

# Retour Herd/TCP : suspendre les producteurs et vérifier les files à zéro.
& $stopScheduler
docker exec $fpm[0] php artisan tinker --execute $queueCheck --no-interaction
& $php artisan aydra:docker-workers stop --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Arrêt web/socket incomplet.' }
Remove-Item Env:AYDRA_DOCKER_REDIS_TRANSPORT -ErrorAction SilentlyContinue
Remove-Item Env:AYDRA_DOCKER_WEB -ErrorAction SilentlyContinue
& $php artisan aydra:docker-workers start --no-interaction
& $php artisan aydra:docker-workers status --no-interaction
# Redémarrer Herd après l’arrêt du web Docker.
```

Validation manuelle après revue : `& $php artisan test tests/Central/Unit/LocalDockerWorkersTest.php`, puis contrôler domaines, sessions, assets, accès privé, neuf connexions Redis et workers dans chaque mode. La compatibilité Windows/Docker et les performances restent à valider réellement.

## Mode expérimental : code intégré aux images

La configuration habituelle reste le mode par défaut. Le mode image utilise un instantané commun pour Nginx, PHP-FPM et les workers ; `storage`, le volume Linux `vendor` et `.env` restent montés séparément. Le fichier `.env`, les clés privées, les fichiers utilisateurs et le cache compilé ne sont pas intégrés aux images. Une modification du code ou des assets exige une reconstruction ; le répertoire `public/build` présent lors de cette opération est celui servi par Nginx. Aucun build Vite n'est déclenché automatiquement.

Avant une bascule ou une actualisation, suspendre les producteurs, arrêter le scheduler et vérifier les files comme indiqué dans la section précédente. Les deux modes utilisent les mêmes configurations PHP-FPM, OPcache, Redis, MySQL et les mêmes données persistantes. Pour activer le mode image ou le mettre à jour :

```powershell
$php = 'C:\Users\habou\.config\herd\bin\php85\php.exe'
$env:AYDRA_DOCKER_WEB = '1'
$env:AYDRA_DOCKER_SOURCE = 'image'
& $php artisan aydra:docker-workers refresh --no-interaction
& $php artisan aydra:docker-workers status --no-interaction
```

En cas d'utilisation du socket Redis, conserver également `AYDRA_DOCKER_REDIS_TRANSPORT=socket`. La commande `refresh` reconstruit avant d'arrêter proprement les services et réutilise leurs données. Pour revenir au montage Windows, suspendre les producteurs, vérifier les files et arrêter le mode image, puis :

```powershell
& $php artisan aydra:docker-workers stop --no-interaction
Remove-Item Env:AYDRA_DOCKER_SOURCE -ErrorAction SilentlyContinue
& $php artisan aydra:docker-workers start --no-interaction
& $php artisan aydra:docker-workers status --no-interaction
```

Compose Watch peut synchroniser les changements, mais n'est pas activé : il devra être évalué après les mesures et en conservant l'exclusion des secrets et données utilisateurs.

### Mesures locales du 30 novembre 2026

Sur chaque endpoint, 3 requêtes d'échauffement puis 20 mesures TTFB HTTP séquentielles, même Redis TCP/MySQL et même configuration FPM :

| Endpoint | Montage Windows : moyenne / médiane / P95 | Image : moyenne / médiane / P95 |
| --- | --- | --- |
| /up | 292,21 / 292,02 / 310,90 ms | 30,35 / 27,53 / 41,12 ms |
| /reference/geography | 364,85 / 366,91 / 388,31 ms | 77,97 / 70,36 / 91,94 ms |

Tous les codes mesurés étaient 200. L'instantané initial s'est construit en environ 4,1 s ; le démarrage image avec reconstructions en cache et contrôles a pris 41,95 s, contre 32,59 s pour le retour au montage. Ce ne sont pas des temps de build complet à froid comparables. Les données `storage` et Redis sont restées en place. Le dashboard authentifié et les parcours navigateur n'ont pas été mesurés : se connecter dans Chrome, ouvrir DevTools > Network, activer Disable cache et comparer 20 rechargements de `/dashboard`, puis naviguer dans plusieurs pages centrales et une boutique avec le même compte et les mêmes actions dans les deux modes. Les tests automatisés n'ont pas été lancés sur décision de l'utilisateur. La validation fonctionnelle complète reste nécessaire avant adoption durable.
