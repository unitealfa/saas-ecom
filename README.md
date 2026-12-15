# Aydra

Plateforme SaaS e-commerce multi-tenant.

## Démarrage local avec Docker

Le mode Docker est recommandé pour le développement local sous Windows. Il fournit PHP, MySQL, Redis, Nginx, Vite et les workers.

### Prérequis

- Git.
- Docker Desktop en mode conteneurs Linux, contexte `desktop-linux`.
- Docker Compose 2.39.0 minimum (plancher conservateur ; Compose 5.7.1 testé).
- Windows PowerShell 5.1 ou PowerShell 7.
- Python 3.10 ou plus pour la synchronisation DEV.
- Une connexion Internet pour les dépendances et images nécessaires.

PHP, Composer, Node.js, MySQL et Redis ne doivent pas être installés séparément sur Windows pour ce mode.

### Première installation

Sur un nouveau poste uniquement, cloner le dépôt :

```powershell
git clone https://github.com/unitealfa/saas-ecom.git aydra
cd aydra
git switch dev
```

Cette procédure suppose que le lanceur a été intégré à la branche dev. Pendant le chantier, utiliser la branche qui contient effectivement `aydra.ps1`.

Vérifier les outils :

```powershell
docker version
docker compose version
docker context ls
python --version
```

Initialiser DEV une seule fois :

```powershell
.\aydra.ps1 install dev
```

Cette commande prépare les fichiers privés, les images, les volumes et une nouvelle base DEV. Choisir les identifiants administrateur lorsque demandés. Sur un profil déjà initialisé, elle ne régénère pas les clés, mots de passe ou données. Une installation historique n'est pas importée automatiquement. Suivre le diagnostic si une ancienne installation est détectée.

### Travailler sur le projet

Se placer sur sa branche de travail, après arrêt de la session DEV précédente.

```powershell
.\aydra.ps1 dev
```

Attendre les messages `ENVIRONMENT OPERATIONAL` et `AYDRA SYNC ACTIF`.

- Application : http://aydra-dev.localhost:8080
- Horizon : http://aydra-dev.localhost:8080/horizon (compte autorisé requis).

Modifier le code depuis son éditeur habituel. Python synchronise les sources autorisées dans Docker. Garder le terminal DEV ouvert. Vite gère les CSS et JavaScript. Les modifications backend peuvent provoquer un rechargement gracieux des workers. Ne pas effectuer d'opération métier pendant un lot backend.

Les suppressions, renommages, migrations et modifications hors du périmètre de synchronisation nécessitent une revue spécifique. Un changement de branche ne garantit pas la suppression des anciens fichiers distants.

### Arrêter DEV

Appuyer sur Ctrl+C dans le terminal DEV actif. Le lanceur demande un arrêt gracieux. Pour une pile sans session active :

```powershell
.\aydra.ps1 stop dev
.\aydra.ps1 status
```

Les données persistantes sont conservées. Si les conteneurs restent actifs avec un verrou DEV libre, vérifier l'état de la session avant de poursuivre le développement.

### Utiliser STABLE

```powershell
.\aydra.ps1 stable
```

STABLE est destiné à exécuter une version publiée depuis la branche dev. Le lanceur recherche une release valide, prépare la première installation si nécessaire et contrôle les mises à jour au démarrage. Une mise à jour peut demander confirmation et être refusée si la compatibilité des données n'est pas établie. Aucun code local n'est synchronisé vers STABLE et aucun build local des images applicatives STABLE n'est prévu.

**Le parcours complet STABLE reste à valider avec une première release réelle.** En son absence, le lanceur refuse l'installation. Ne pas contourner cette protection.

### Commandes utiles

| Commande | Utilisation |
| --- | --- |
| `.\aydra.ps1 install dev` | Installation initiale DEV |
| `.\aydra.ps1 dev` | Développement avec synchronisation |
| `.\aydra.ps1 dev -NoWatch` | DEV sans synchronisation |
| `.\aydra.ps1 stable` | Installation, contrôle des mises à jour et lancement STABLE |
| `.\aydra.ps1 install stable` | Installation explicite STABLE |
| `.\aydra.ps1 smtp dev` | Configurer la messagerie DEV après arrêt |
| `.\aydra.ps1 status` | État des environnements |
| `.\aydra.ps1 validate` | Vérification des configurations |
| `.\aydra.ps1 test` | Tests PHP isolés |
| `.\aydra.ps1 backup dev` | Sauvegarde DEV après arrêt |
| `.\aydra.ps1 recover-dev` | Récupération contrôlée d'une synchronisation interrompue |
| `.\aydra.ps1 stop dev` | Arrêter DEV |
| `.\aydra.ps1 stop stable` | Arrêter STABLE |
| `.\aydra.ps1 stop all` | Arrêter les deux environnements |
| `.\aydra.ps1 uninstall dev` | Désinstaller les conteneurs et réseaux DEV après confirmation |
| `.\aydra.ps1 uninstall stable` | Désinstaller les conteneurs et réseaux STABLE après confirmation |
| `.\aydra.ps1 help` | Afficher l'aide |

La désinstallation demande une confirmation explicite puis supprime les conteneurs, les volumes actifs (bases et fichiers) et la configuration privée du mode choisi. Les sauvegardes, les autres générations de volumes et les images partagées sont conservées. Fermez d'abord le synchroniseur DEV avec `Ctrl+C`. Pour réinstaller, utilisez `.\aydra.ps1 install dev` ou `.\aydra.ps1 install stable`.

### Travail en équipe

La branche dev est la référence commune. Chaque collaborateur travaille sur sa branche et soumet ses changements par Pull Request vers dev. DEV utilise le code local, y compris les modifications non enregistrées dans Git, dans les limites du périmètre synchronisé. STABLE utilise uniquement une release publiée. Le workflow GitHub Actions est configuré pour publier une release STABLE après le succès de la CI sur un push dev ; son exécution réelle reste à valider.

### Données et sécurité

DEV et STABLE disposent de configurations, volumes, bases MySQL, instances Redis et secrets distincts. Les configurations privées se trouvent dans `%LOCALAPPDATA%\AydraDocker`.

Ne jamais publier les mots de passe, APP_KEY, fichiers applicatifs privés ou sauvegardes. Ne jamais utiliser `docker compose down -v`, `docker volume prune`, `migrate:fresh` ou `db:wipe` sur des données à conserver. Ne pas lancer les anciens workers Windows sur les mêmes files.

Ces environnements locaux ne sont pas des installations de production.

### Messagerie DEV

À l’installation, choisir Gmail ou IGNORER. Gmail utilise l’identité prévue par le projet et un mot de passe d’application saisi sans affichage. IGNORER utilise le transport `array` : aucun courriel réel, y compris de vérification, n’est envoyé. Gmail DEV a été validé manuellement.

Pour modifier ce choix, arrêter le synchroniseur avec Ctrl+C, puis :

```powershell
.\aydra.ps1 stop dev
.\aydra.ps1 smtp dev
.\aydra.ps1 dev
```

Choisir `1` pour Gmail, `3` pour IGNORER ou `0` pour revenir, puis confirmer. Le secret existant peut être conservé ou remplacé ; IGNORER ne le supprime pas. Une console interactive est nécessaire. Les valeurs vides ou invalides sont refusées ou redemandées ; un secret accepté peut toutefois échouer lors de l’envoi.

Les fichiers privés sont dans `%LOCALAPPDATA%\AydraDocker\dev`, notamment `application.env`, `mail-mode.txt` et, s’il existe, `gmail.password`. Ne pas les publier. STABLE utilise actuellement `array` : Gmail, SMTP personnalisé, reconfiguration SMTP STABLE et envoi volontaire de test ne sont pas disponibles. La reprise automatique d’une création partielle des bases n’est pas garantie ; conserver les ressources et consulter la procédure technique.

### Documentation technique

- [Workers Docker locaux](<documentation et recherche/Workers-Docker-Locaux.md>)
- [Architecture asynchrone](<documentation et recherche/asynchrone.md>)
- [Vérification du cache](<documentation et recherche/Verification-Cache-Windows-Docker.md>)

Les anciennes procédures Herd et workers Windows concernent des installations historiques et ne doivent pas être combinées sans revue avec le nouveau lanceur.

### Dépannage DEV : récupération au démarrage

Herd, Laragon et MySQL Windows ne sont pas requis. Docker Desktop Linux, Python et PowerShell suffisent pour le lancement local (Git pour le dépôt).

- Avant de fermer Windows/Docker Desktop, appuyer sur `Ctrl+C` dans le terminal DEV et attendre `DEV stopped. Data retained.`. Sans session active, utiliser `./aydra.ps1 stop all` puis `./aydra.ps1 status`. Ne pas fermer brutalement le terminal.
- `./aydra.ps1 dev` réessaie les sauvegardes locales concurrentes pendant la préparation d'un lot et reconstruit un lot interrompu admissible. Si le code reste instable, il reporte le transfert. Un incident de données non résolu reste bloquant.
- MySQL DEV arrêté avec code 137 sans OOM : le lancement conserve une archive physique de l'état incident (non qualifiée comme sauvegarde restaurable), démarre seulement MySQL pour la récupération InnoDB et les vérifications A9. Un échec d'intégrité, de santé, d'identité ou de continuité reste bloquant. Ne jamais utiliser `innodb_force_recovery` automatiquement.
- `./aydra.ps1 status` : état des huit services, verrou DEV et marqueurs. Le journal privé est `%LOCALAPPDATA%\AydraDocker\dev-sync.log`. Ne jamais effacer les marqueurs ni les volumes pour démarrer.
- Pour les diagnostics détaillés et les limites : [guide Docker](<documentation et recherche/Guide-Docker-DEV-STABLE-TEST.md>).
