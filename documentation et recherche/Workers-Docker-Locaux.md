# Architecture Docker locale Aydra

## 1. Objectifs

Deux environnements locaux indépendants : DEV pour le développement et la synchronisation des sources ; STABLE pour l'exécution d'une release publiée et identifiée. Les images contiennent le code et les dépendances Linux. Aucun montage du code source Windows dans `/app`. Les données persistantes restent dans des volumes Docker.

## 2. Prérequis

Windows PowerShell 5.1 ou 7, Docker Desktop Linux (contexte `desktop-linux`), Docker Compose 2.39.0 minimum, Git et Python 3.10+ pour DEV avec synchronisation. Docker Engine 29.9.3, Compose 5.7.1 et Python 3.14.10 ont été observés sur le poste de développement le 7 décembre 2026. Les ports DEV HTTP 8080 et Vite 5173 doivent être disponibles.

## 3. Architecture des services

| Service | Responsabilité | DEV | STABLE |
| --- | --- | --- | --- |
| Nginx | Entrée HTTP | Oui | Oui |
| PHP-FPM | Exécution Laravel | Oui | Oui |
| MySQL | Données métier et provisionnement | Oui | Oui |
| Redis | Files Redis et caches configurés | Oui | Oui |
| Horizon | Supervision des workers Redis | Oui | Oui |
| Provisioning | Traitements boutique sur MySQL | Oui | Oui |
| Scheduler | Tâches planifiées Laravel | Oui | Oui |
| Vite | Développement frontend | Oui | Non |

DEV comporte huit services ; STABLE est configuré pour sept. Redis communique en TCP sur le réseau interne Docker. MySQL et Redis ne sont pas publiés sur un port hôte par ces configurations. Les sessions Laravel restent dans MySQL. Horizon traite les files Redis configurées pour les courriels et documents ; le provisionnement conserve sa connexion MySQL.

## 4. Isolation des environnements

DEV : projet `aydra-dev`, URL http://aydra-dev.localhost:8080, Vite sur `127.0.0.1:5173`, images `aydra-dev-*:local`. Volumes : `aydra-dev-mysql-data`, `aydra-dev-redis-data`, `aydra-dev-laravel-storage`, `aydra-dev-vite-state`.

STABLE : projet `aydra-stable`, URL et port déterminés par le profil (18083 par défaut lorsque l'historique est conservé), images applicatives par digest, trois volumes persistants par génération. Les nouvelles générations utilisent `aydra-stable-g-IDENTIFIANT-mysql-data`, `aydra-stable-g-IDENTIFIANT-redis-data`, `aydra-stable-g-IDENTIFIANT-laravel-storage`.

Les volumes historiques ne sont ni importés ni effacés. Les secrets, fichiers applicatifs, cookies et préfixes Redis sont distincts. Le lanceur vérifie l'isolation et refuse les configurations non conformes. Les installations historiques encore actives exigent une vérification spécifique. DEV utilise Gmail ou le transport `array` selon le profil ; STABLE utilise actuellement `array`, sans envoi réel.

## 5. Installation initiale DEV

```powershell
.\aydra.ps1 install dev
```

Cette commande prépare la configuration privée, les secrets, les images et les données initiales d'une nouvelle installation. Elle ne doit pas servir à réinitialiser une base existante. Le 7 décembre 2026, une réexécution a confirmé `Already initialized. No keys, passwords or data changed.`

Si le lanceur exige le répertoire privé historique exact :

```powershell
.\aydra.ps1 install dev -HistoricalDirectory "CHEMIN_HISTORIQUE_REEL"
```

Ne jamais inventer ce chemin.

## 6. Utilisation quotidienne DEV

```powershell
.\aydra.ps1 dev
```

Attendre le contrôle HTTP et `AYDRA SYNC ACTIF`. Python surveille les sources autorisées dans `app`, `routes` et `resources`. Il compare les empreintes, regroupe les sauvegardes rapprochées (500 ms de stabilité, refus si les changements persistent pendant cinq secondes) et transfère les modifications. Les lots backend peuvent nécessiter l'arrêt gracieux et le redémarrage des workers. Les CSS/JS et certaines vues Blade d'interface ne relancent pas les workers. Ne pas effectuer d'opérations métier pendant un lot backend.

### Limites

Les suppressions et renommages ne sont pas appliqués automatiquement. Les fichiers hors périmètre (`config`, `database`, `public`, `bootstrap`) nécessitent une revue spécifique. Les migrations et seeders ne sont pas exécutés automatiquement lors d'une modification. Un changement de dépendances ou d'entrées de build peut nécessiter une reconstruction contrôlée. Arrêter DEV avant de changer de branche et vérifier les fichiers obsolètes dans Docker avant reprise. Le synchroniseur ne garantit pas leur suppression, notamment entre deux sessions.

```powershell
.\aydra.ps1 dev -NoWatch
```

Ce mode démarre DEV sans Python. Ne pas considérer une modification locale comme appliquée dans Docker sans vérification. Le lanceur n'utilise pas Compose Watch natif, même si les recettes contiennent encore des sections `develop.watch`.

## 7. Arrêt gracieux

Dans une session DEV ou STABLE gérée, Ctrl+C demande un arrêt gracieux. En DEV, le synchroniseur termine ou interrompt son travail suivant les protections du lot, puis le lanceur arrête les services. Les workers reçoivent SIGTERM. Le synchroniseur limite à 330 secondes son attente lors du rechargement ; un dépassement bloque le lot et conserve le marqueur d'incident. Il n'impose pas de SIGKILL pour terminer un job en cours. L'arrêt de la pile n'impose pas de délai forcé.

Pour une pile sans session active :

```powershell
.\aydra.ps1 stop dev
.\aydra.ps1 stop stable
.\aydra.ps1 stop all
.\aydra.ps1 status
```

Ne jamais supprimer les fichiers de verrouillage pour contourner une opération active. Un verrou DEV libre avec des conteneurs actifs signifie qu'aucun synchroniseur ne détient ce verrou à cet instant. Cela ne prouve pas une synchronisation active. Ce scénario a été observé le 7 décembre ; sa cause n'a pas été établie. Un arrêt explicite propre et un redémarrage DEV ont ensuite réussi.

## 8. STABLE et publication GitHub

```powershell
.\aydra.ps1 stable
```

Le workflow GitHub Actions prévoit : CI (`composer ci:check`), puis construction et publication GHCR des images web, worker et nginx après succès de CI sur un push dev. Les tests CI utilisent actuellement MySQL 8.0.46. La release contient `aydra-release.json` : SHA Git, trois références d'images par digest, empreintes des trois recettes Compose et empreinte des migrations, seeders et `config/tenancy.php`. Une CI en échec ne doit pas produire de nouvelle release valide. La vérification de la tête dev réduit les courses de publication sans constituer une transaction atomique GitHub. Une authentification GHCR peut être nécessaire selon les permissions des packages.

Sans release valide, la première installation STABLE est refusée. Le workflow réel et les droits du registre restent à valider. STABLE est un environnement local, pas une plateforme de production.

## 9. Mise à jour STABLE

Le mécanisme implémenté (encore à auditer et valider intégralement) prévoit :

1. Lecture et validation du manifeste et de sa compatibilité.
2. Préparation des images candidates et confirmation de la mise à jour.
3. Arrêt gracieux et sauvegarde interne à froid.
4. Vérification des archives et restauration vers une nouvelle génération de volumes.
5. Vérification des moteurs MySQL et Redis.
6. Préparation et activation de la configuration candidate.
7. Précontrôles applicatifs puis activation des services et finalisation du marqueur.

Les anciennes générations sont conservées. Une modification de l'empreinte de base ou certaines modifications de recettes et moteurs bloquent la mise à jour automatique ; les migrations de données exigent une procédure approuvée. Un marqueur `stable-update-incomplete.json` indique une transaction interrompue. Ne pas le supprimer manuellement. Si la version candidate a pu modifier des données, la récupération automatique est volontairement limitée. Une restauration ne doit jamais écraser silencieusement des données plus récentes.

Les tests isolés de restauration et simulations d'interruption ne remplacent pas un test réel du parcours STABLE complet.

## 10. Sauvegarde DEV

Arrêter DEV proprement puis :

```powershell
.\aydra.ps1 backup dev
```

Emplacement : `%LOCALAPPDATA%\AydraDocker\dev\backup-...`. La sauvegarde contient trois archives de volumes (MySQL, Redis, stockage Laravel), la configuration, les secrets privés, un manifeste SHA256 et, pour les sauvegardes récentes, les métadonnées des moteurs. Ne jamais la transmettre dans un chat, Git ou un stockage public.

Une restauration isolée DEV a été exécutée : comparaison des archives extraites, démarrage MySQL avec la configuration compatible, 42 tables contrôlées par CHECK TABLE, démarrage Redis et vérification des indicateurs de persistance. Les deux moteurs ont été arrêtés proprement. Les données de cette sauvegarde comptaient un utilisateur et aucune boutique ; cela ne prouve pas la restauration complète de tous les parcours métier ou de toutes les données historiques. Aucune commande publique de restauration destructive des volumes actifs n'est proposée.

## 11. Redis et persistance

Configuration retenue : AOF actif, `appendfsync everysec`, `aof-load-truncated no` dans la recette actuelle, `noeviction`, sauvegardes RDB, plafond Redis 128 Mio et limite du conteneur 384 Mio. Une panne brutale peut perdre des écritures récentes ou corrompre l'AOF.

Le 7 décembre 2026, un incident DEV a nécessité une réparation autorisée de la fin de l'AOF après sauvegarde et validation sur une copie isolée. Redis a redémarré sainement ; l'absence de perte historique totale n'a pas été démontrée. Ne jamais réparer un AOF actif, vider Redis ou supprimer son volume sans procédure approuvée. Vérifier séparément les jobs disponibles, réservés, différés, échoués et les états métier MySQL. La reprise ne garantit pas l'exécution exactement une fois. Les caches de catalogues nécessitent leurs propres contrôles de cohérence avant activation.

## 12. Récupération DEV

```powershell
.\aydra.ps1 status
.\aydra.ps1 recover-dev
```

Consulter le journal privé `%LOCALAPPDATA%\AydraDocker\dev-sync.log` (rotation de trois archives de 2 Mio). Si `dev-sync-incomplete.json` existe, ne pas relancer aveuglément la synchronisation. La récupération vérifie les fichiers locaux, conteneurs, empreintes et contrôles de santé ; elle ne doit archiver le marqueur qu'après vérification et confirmation explicite. Toute divergence bloque la récupération. Le contrôle HTTP utilise l'adresse loopback et l'en-tête Host attendu. La récupération après un incident Docker réel reste à valider intégralement.

## 13. Tests

```powershell
.\aydra.ps1 validate
.\aydra.ps1 test
python -B .\tests\AydraSyncDevTest.py -v
powershell.exe -NoProfile -File .\deployment\docker\Test-AydraIsolation.ps1
```

Les tests PHP Docker utilisent une pile distincte. Ne jamais les rediriger vers les volumes persistants DEV ou STABLE.

## 14. État de validation au 7 décembre 2026

| Contrôle | État |
| --- | --- |
| Tests Python | 17 réussis |
| Tests d'isolation PowerShell | 27 réussis, 0 échec selon le résultat communiqué |
| Démarrage DEV et après recréation | Validé, 8 services |
| HTTP /up et Horizon | 200, Horizon actif |
| Migrations centrales affichées | 54 appliquées |
| Synchronisation initiale | 703 fichiers |
| Modification locale visible dans le navigateur | Confirmée par le développeur |
| Arrêt Ctrl+C pendant un lot | Validé précédemment |
| Arrêt explicite des huit services | Validé |
| Réinstallation d'un DEV initialisé | Refus de réinitialisation confirmé |
| Sauvegarde DEV | Validée |
| Restauration isolée des moteurs | Validée |
| Isolation des générations Compose | Testée |
| Interruptions STABLE simulées | Testées |
| Installation, mise à jour et récupération STABLE réelles | Non validées |
| Job Horizon réel pendant le cycle complet de synchronisation | À compléter |
| Recette métier complète | À compléter |
| Workflow de publication GitHub réel | À valider |

Les anciennes procédures expérimentales ne doivent pas être combinées avec cette architecture.

## 15. Opérations interdites sans revue

- Supprimer les volumes persistants ou utiliser `docker system prune --volumes` / `docker compose down -v`.
- Utiliser `migrate:fresh` ou `db:wipe` sur les données conservées.
- Effacer les marqueurs ou verrous pour forcer une reprise.
- Lancer plusieurs consommateurs sur les mêmes files sans coordination.
- Publier des secrets ou archives privées.
- Réparer une base ou un AOF actif.
- Considérer une release STABLE comme validée uniquement parce que le manifeste existe.

## 16. Organisation du code

| Fichier | Responsabilité |
| --- | --- |
| aydra.ps1 | Lanceur principal |
| AydraRuntime.ps1 | Exécution Docker et contrôles runtime |
| AydraIsolation.ps1 | Contrôles d'isolation |
| AydraProfiles.ps1 | Profils, secrets et configurations |
| AydraOperations.ps1 | Démarrage, arrêt, sauvegarde et restauration |
| AydraSyncDev.py | Synchronisation DEV |
| Test-AydraIsolation.ps1 | Tests d'isolation |
| Dockerfile.alpine | Images applicatives |
| compose.final.yml | Infrastructure commune |
| compose.dev.yml | Services et cibles DEV |
| compose.dev-isolation.yml | Isolation DEV |
| compose.stable.yml | Images STABLE |
| compose.stable-isolation.yml | Isolation STABLE |
| .github/workflows/tests.yml | CI et publication |

Les scripts techniques sont dans `deployment/docker`, sauf le lanceur principal situé à la racine.

## 17. Messagerie et reprise d'installation

À la première installation DEV, la console propose Gmail ou IGNORER. Gmail utilise l'identité prévue par le code et un mot de passe d'application saisi sans affichage ; l'identité et le serveur ne sont pas personnalisables. Si un secret compatible existe déjà, il est réutilisé ; un secret historique compatible peut être proposé à la réutilisation après confirmation. Les entrées vides ou invalides sont redemandées selon le champ ; un secret syntaxiquement accepté n'est pas une preuve que Gmail l'acceptera. Une console interactive est nécessaire. Gmail DEV a été validé manuellement.

```powershell
.\aydra.ps1 stop dev
.\aydra.ps1 smtp dev
.\aydra.ps1 dev
```

Arrêter d'abord la session de synchronisation avec Ctrl+C. `smtp dev` refuse un synchroniseur ou des conteneurs DEV actifs. Le choix `1` active Gmail, `3` choisit IGNORER et `0` quitte ; la modification exige confirmation. IGNORER sélectionne `array`, donc aucun mail réel n'est envoyé. Un secret Gmail existant n'est pas supprimé par ce choix. Si le secret est absent au démarrage, la console propose de le configurer ou d'ignorer les mails. En cas de refus de démarrage, consulter le message et `status` sans désactiver les contrôles d'isolation. Les erreurs d'authentification Gmail exigent de vérifier le mot de passe d'application et la configuration du compte, sans publier de secret ni relancer aveuglément les envois incertains.

Les fichiers privés sont sous `%LOCALAPPDATA%\AydraDocker\dev` : `application.env`, `mail-mode.txt`, `gmail.password` lorsqu'il existe et les secrets des services. Ils sont protégés par les permissions Windows et ne doivent pas être copiés dans Git, les images ou les journaux. STABLE possède son propre profil sous `%LOCALAPPDATA%\AydraDocker\stable`. Ne pas remplacer les clés ni modifier ces fichiers à la main pour contourner les contrôles.

STABLE conserve `array` ; Gmail, SMTP personnalisé DEV/STABLE, reconfiguration SMTP STABLE et commande d'envoi de test volontaire restent indisponibles. La reprise automatique d'une création partielle des bases n'est pas garantie : conserver les ressources, relever le message et l'état avec `status`, sauvegarder avant toute opération sensible et faire examiner l'état avant de réessayer. `recover-dev` concerne une synchronisation interrompue, pas une restauration générale des bases. La reprise STABLE est conditionnée aux contrôles de son marqueur et peut exiger une intervention contrôlée.
