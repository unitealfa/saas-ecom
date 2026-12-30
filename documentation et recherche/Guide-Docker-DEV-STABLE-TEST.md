# Aydra — Guide Docker pour les collaborateurs

État de référence : 12 décembre 2026, branche module-storefront. Ce guide décrit les commandes existantes ; il ne constitue pas une garantie de restauration ou une autorisation de maintenance.

## 1. Environnements

| Profil | Usage | Données |
|---|---|---|
| DEV | Développement local, synchronisation du code dans les conteneurs | MySQL, Redis et stockage persistants propres au DEV |
| STABLE | Release validée par CI, images identifiées par digest | Volumes et secrets distincts |
| TEST | Tests Laravel dans Docker | MySQL et Redis de test isolés et jetables |

Prérequis : Windows PowerShell 5.1, Git, Python 3.10+ accessible comme python.exe, Docker Desktop en mode Linux, accès au dépôt. Exécuter depuis la racine Git. Le port DEV est 8080 ; vérifier les ports et les anciens profils avant toute installation. Le code applicatif est intégré aux images, sans bind mount du code local. Les secrets et preuves locales sont privés sous `%LOCALAPPDATA%\AydraDocker`, jamais à copier dans Git. Redis TCP, Horizon et Scheduler sont conservés.

## 2. Premier démarrage ou mise à jour

Pour une installation DEV neuve uniquement :

```powershell
.\aydra.ps1 install dev
```

Choisir la messagerie proposée (Gmail ou ignorer). Si un ancien projet aydra-final existe, l'installateur peut demander le dossier historique réel. Ne pas inventer ce chemin. Une installation existante ne doit pas être réinitialisée. Après installation, arrêter les services avant de lancer une session normale :

```powershell
.\aydra.ps1 stop dev
.\aydra.ps1 dev
```

Pour un collaborateur déjà installé : arrêter la session DEV par Ctrl+C ; vérifier `git status`, conserver les modifications locales et récupérer la branche convenue sans écraser son travail. Puis lancer `.\aydra.ps1 dev`. Ne pas lancer `migrate:fresh`, `db:wipe`, `docker compose down -v` ni `docker system prune` pour mettre à jour.

URL DEV : http://aydra-dev.localhost:8080. Attendre `AYDRA SYNC ACTIF` avant les opérations métier. Ctrl+C demande l'arrêt gracieux de la session. `-NoWatch` démarre sans synchroniseur ; utiliser `stop dev` pour arrêter ce mode.

## 3. Migrations, seeders et sauvegardes

A9 consulte SQL avant le démarrage normal. Lorsqu'une migration centrale ou un seeder A7 qualifié est en attente, `.\aydra.ps1 dev` lance automatiquement le parcours A6 : sauvegarde portable vérifiée, répétition sur clone, comparaison des sources et résultats, puis application DEV seulement si toutes les preuves concordent. Aucun prompt REHEARSE/APPLY-DEV n'est demandé dans ce démarrage normal. Un refus ou une incohérence laisse DEV arrêté avec ses preuves de récupération. Les commandes `maintain` lancées séparément conservent leurs confirmations explicites. Les migrations tenant restent gérées par les déploiements Laravel et leur réglage dédié ; elles ne sont pas exécutées par la boucle A6 centrale.

| Commande | Effet |
|---|---|
| `.\aydra.ps1 plan dev -Prepare` | Consultation SQL avec DEV arrêté ; confirmer PLAN |
| `.\aydra.ps1 plan dev` | Inventaire Laravel selon les préconditions du profil en marche |
| `.\aydra.ps1 plan dev -Prepare -ApproveDataChanges` | Revue des sources de données ; APPROVE-DATA n'autorise pas une migration |
| `.\aydra.ps1 plan dev -Prepare -RecordDataSnapshot` | Enregistrer l'observation SQL et les hashes actuels après revue ; RECORD-SNAPSHOT n'est pas une preuve d'exécution historique |
| `.\aydra.ps1 maintain dev -SeedPending` | Plan des seeders qualifiés non attestés pour ce serveur ; consultation seulement |
| `.\aydra.ps1 maintain dev -Rehearse -SeedPending` | Répétition isolée, sous confirmation REHEARSE ; pas d'application réelle |
| `.\aydra.ps1 maintain dev -Apply -SeedPending` | Application DEV seulement après répétition et APPLY-DEV ; aucune migration centrale en attente admise avec ce mode |
| `.\aydra.ps1 backup dev` | Sauvegarde froide privée, confirmation BACKUP, arrêt DEV et conservation des volumes |

Les migrations de boutique passent par le déploiement Laravel administrateur, pas par une boucle Artisan manuelle. Ne jamais réécrire une migration appliquée. Les 26 seeders qualifiés dans cette version ont une liste de sources et de dépendances directes ; les 10 autres sont exclus. La liste n'est pas une fermeture transitive du code, des événements et des effets externes. Un changement de dépendance indirecte exige une nouvelle revue, même si l'outil n'en détecte pas le besoin. Les signatures et reçus sont liés au serveur et ne doivent pas être fabriqués, supprimés ou copiés entre collaborateurs.

La sauvegarde DEV portable contient les archives de volumes, les images nécessaires à leur restauration, les métadonnées, les hashes et l'historique disponible. Ne pas publier les archives. Les essais de restauration effectués utilisent de nouveaux volumes ; aucune restauration automatique vers le DEV actif n'est autorisée par ce guide.

## 4. Synchronisation et incidents

Les sources app/routes/resources sont synchronisées selon le périmètre autorisé. Les changements de config, migrations, seeders, données de référence, bootstrap et public peuvent exiger un arrêt et une reconstruction. Une suppression ou un renommage déclenche une reconstruction contrôlée avec nouvelle consultation A9 ; si une maintenance est nécessaire, DEV reste arrêté. Les workers sont arrêtés et relancés selon le lot, sans forcer leur arrêt pendant un traitement.

```powershell
.\aydra.ps1 status
.\aydra.ps1 validate
```

Si un marqueur d'incident apparaît, ne pas le supprimer. `recover-maintenance` inspecte l'incident et les journaux sans autoriser de restauration ni retirer le marqueur. `recover-dev` ne concerne que la synchronisation ; il exige des sources et conteneurs cohérents et une confirmation RECOVER. Une consultation SQL interrompue relève de `plan dev -Prepare`, avec contrôle du MySQL enregistré et confirmation RECOVER-PREPARE. Si une commande refuse, conserver le rapport et faire examiner l'incident.

## 5. STABLE et TEST

`.\aydra.ps1 stable` utilise les releases validées et les images par digest. La nouvelle empreinte STABLE inclut database/data. Une release ancienne peut être bloquée lors de la transition ; ne pas remplacer manuellement son empreinte. Aucune transition réelle STABLE n'a été validée dans cette campagne.

```powershell
.\aydra.ps1 test
```

Pour un fichier ciblé :

```powershell
.\aydra.ps1 test -TestFiles @('tests/Tenant/Feature/Shop/StorefrontAppearanceStorageTest.php')
```

Le profil TEST dispose de sa propre base et de Redis isolés. Après construction de l'image TEST, analyser PHPStan avec sa configuration intégrée :

```powershell
docker --context desktop-linux run --rm --network none --security-opt no-new-privileges:true --workdir /app --env APP_ENV=testing --entrypoint php aydra-tests-tests:latest /app/vendor/bin/phpstan analyse --configuration=/app/phpstan.neon --no-progress --memory-limit=1G
```

Contrôles Python et PowerShell :

```powershell
python -B -m unittest discover -s tests -p 'Aydra*Test.py' -v
python -B deployment/docker/AydraStartup.py --self-test
powershell.exe -NoProfile -NonInteractive -File tests/AydraStartupTest.ps1 -Module (Join-Path (Get-Location).Path 'deployment/docker/AydraStartup.ps1')
git diff --check HEAD
```

## 6. Points restant à qualifier

- Démarrage A9 avec application complète d'une nouvelle migration centrale sur clone isolé (le refus réel et le démarrage sans maintenance sont validés).
- Transition STABLE ancienne vers nouvelle empreinte ; vérification SQL après construction des images.
- Dépendances transitives des seeders, initialisation neuve et cas du ProductQuotaFeatureSeeder absent de DockerInitialSeeder dans les sources examinées.
- Permissions Storefront : la migration du 9 décembre clôt la mise à niveau même si le propriétaire local manque ou est inactif. Ne pas réinitialiser son marqueur ni réattribuer des droits sans examen de l'historique de révocation. Une évolution doit être explicitement autorisée et testée sans modifier la migration appliquée.
- Identifier les tests ignorés à partir d'un résultat réel et relancer la suite Laravel complète après les corrections.
- Audit des secrets de l'historique Git et revue de la sélection finale. `demande.txt` et `demande2.txt` sont des fichiers de travail à conserver localement, hors du commit technique proposé.

Résultats observés avant ce guide : PHPStan niveau 7 sans erreur ; 107 tests Laravel ciblés et 530 assertions ; 77 tests Python et 12 scénarios PowerShell ; reconstruction réelle après suppression d'un fichier de test, 8 services opérationnels, HTTP 200, arrêt propre et aucun marqueur. Ces résultats ne remplacent pas les validations encore ouvertes.

## Récupération DEV et diagnostic des incidents de synchronisation

Le lanceur reste l'unique point d'entrée normal. Les sources locales sont la référence de DEV, non celles d'un conteneur modifié. `operation.lock` sérialise les opérations ; `dev-watch.lock` protège une session Python. Arrêter la session par Ctrl+C et attendre la fin du lot avant une opération manuelle. Aucun SIGKILL volontaire, aucun montage du code local, aucune purge de volumes.

| Symptôme | Diagnostic et action |
|---|---|
| Docker indisponible | Ouvrir Docker Desktop Linux, vérifier `docker --context desktop-linux info`, puis `./aydra.ps1 status`. |
| Port 8080/5173 occupé | Vérifier `Get-NetTCPConnection -State Listen`, libérer le service concurrent sans modifier les volumes. |
| `Source modifiee pendant la preparation` | Le synchroniseur ne copie aucun octet incompatible avec le manifeste ; il archive le lot non muté, attend une source stable et retente au maximum quatre fois par cycle. |
| `dev-sync-incomplete.json` | `dev` valide le marqueur et son SHA-256, les journaux de maintenance et le profil DEV, exécute A9 en lecture seule, reconstruit les services de code puis vérifie l'inventaire, les empreintes, les workers, Horizon et `/up`. Le marqueur original n'est archivé qu'après réussite. En cas d'interruption il reste présent. |
| MySQL code 137, OOM false | Seul ce cas d'arrêt anormal est admissible automatiquement. A9 préserve une archive physique privée `dev/mysql-incident-*` puis utilise la consultation SQL-only et InnoDB. Cette archive n'est pas une sauvegarde portable validée. Les vérifications A6/A9 et les confirmations de maintenance restent requises. |
| MySQL OOM/corruption, Redis AOF invalide | Refus/échec du démarrage : lire les logs ciblés et examiner la sauvegarde. Ne pas réparer l'AOF ni forcer MySQL automatiquement. |
| `a6-prepare-incomplete.json` | `./aydra.ps1 plan dev -Prepare` et confirmation RECOVER-PREPARE, uniquement pour la consultation SQL. |
| `a6-maintenance-incomplete.json`, journal orphelin | `./aydra.ps1 recover-maintenance` : diagnostic seulement. Ne pas réessayer, restaurer ou effacer automatiquement. |
| STABLE update marker | Parcours STABLE dédié ; ne pas appliquer la récupération DEV. |

### Contrôles par service (lecture seule)

`docker --context desktop-linux logs --tail 80 aydra-dev-<service>-1` avec `nginx`, `php-fpm`, `vite`, `horizon`, `provisioning`, `scheduler`, `mysql` ou `redis`. Examiner les logs localement, ne jamais transmettre des secrets. `docker --context desktop-linux inspect aydra-dev-mysql-1 --format '{{json .State}}'` donne ExitCode/OOMKilled/Health. MySQL : rechercher `Shutdown complete`, `InnoDB`, `ready for connections`. Redis : vérifier AOF et healthcheck, jamais `FLUSHALL` ni `redis-check-aof --fix` sur DEV. Horizon : vérifier processus et healthcheck ; ne pas vider les jobs. Provisioning : file MySQL transactionnelle centrale, non Redis. Scheduler : vérifier processus `schedule:work`. Nginx/PHP : HTTP `/up` avec Host DEV ; Vite : port 5173 et healthcheck. Ne pas publier un `docker inspect` complet ni les fichiers de secrets.

Le journal `dev-sync.log` est rotatif, et `dev-sync-aborted-*.json` documente les abandons prouvés avant mutation. `dev-sync-recovered-*.json` conserve le marqueur originel. Les archives privées restent hors Git. Les étapes A9 vérifient l'état des migrations et des seeders ; elles ne prouvent pas l'intégrité exhaustive de toutes les lignes métier. La récupération d'un lot interrompu refuse une maintenance ou une approbation de données en attente : ne pas forcer le démarrage dans ce cas. Un arrêt externe de Windows/Docker Desktop ne peut pas être garanti par PowerShell. L'arrêt direct pendant une session Watch active exige toujours Ctrl+C dans son terminal. Redis/STABLE ne disposent pas d'une récupération automatique nouvelle. La validation Windows/Docker des nouvelles branches de récupération reste indispensable.
