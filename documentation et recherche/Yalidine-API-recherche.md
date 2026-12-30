# API Yalidine — référence pour Aydra

Recherche du 30 décembre 2026 à partir des neuf pages « yalidine Api Reference » et des dix pages « yalidine Webhooks » fournies par l'utilisateur. Les pages sont des copies HTML enregistrées localement, pas une vérification de l'API en direct ; la version et la date de publication de la documentation ne sont pas établies. Aucun appel authentifié, envoi de colis ou test d'intégration n'a été effectué.

**Attention aux copies HTML :** les exemples enregistrés contiennent des valeurs ressemblant à des identifiants. Ne pas les committer ni les partager sans les examiner et les expurger. Cette synthèse ne reprend ni identifiant ni donnée client réelle.

## Périmètre et authentification

La référence indique une API REST dont la racine est `https://api.yalidine.app/v1/`. Chaque requête utilise `X-API-ID` et `X-API-TOKEN`, générés depuis le tableau de bord développeur. Ces identifiants doivent rester côté serveur et privés à la boutique ; ne pas les placer dans JavaScript, les journaux ou Git. La session JWT du portail ne figure pas parmi les en-têtes de l'API documentés dans ces pages.

La page Authentication propose un contrôle de connexion par lecture de `GET /v1/wilayas/`. Elle précise que les appels sont journalisés. Un compte actif et les autorisations adaptées restent nécessaires ; aucune clé n'a été vérifiée pour ce travail.

## Routes présentes dans les pages fournies

| Usage | Méthode et chemin | Observations |
| --- | --- | --- |
| Wilayas | `GET /v1/wilayas/`, `GET /v1/wilayas/{id}` | Identifiant, nom, zone et disponibilité de livraison. |
| Communes | `GET /v1/communes/`, `GET /v1/communes/{id}` | Filtrage notamment par wilaya, livraison à domicile et stop desk. |
| Bureaux | `GET /v1/centers/`, `GET /v1/centers/{center_id}` | Identifiants, adresse, commune, wilaya et coordonnées GPS. |
| Tarifs | `GET /v1/fees/?from_wilaya_id={id}&to_wilaya_id={id}` | Les deux wilayas sont exigées ; la réponse décrit les tarifs par commune. |
| Colis | `GET /v1/parcels/`, `GET /v1/parcels/{tracking}` | Recherche notamment par tracking, référence de commande et statut. |
| Création | `POST /v1/parcels/` | Tableau d'un ou plusieurs colis ; résultats individuels. |
| Modification | `PATCH /v1/parcels/{tracking}` | Seulement au statut « En préparation ». |
| Suppression | `DELETE /v1/parcels/{tracking}` ou `DELETE /v1/parcels/?tracking={liste}` | Seulement au statut « En préparation ». |
| Historique | `GET /v1/histories/`, `GET /v1/histories/{tracking}` | Événements de statut et motifs ; filtrage disponible. |

La route de tarifs indiquée par la référence fournie est **`/v1/fees/`**, et non `/v1/deliveryfees/` mentionnée dans une source tierce. Les chemins et comportements doivent être vérifiés lors de l'intégration avec les accès et l'environnement réels.

## Pagination, filtres et quotas

Pour la plupart des listes, `page` et `page_size` sont facultatifs ; taille annoncée : 100 par défaut, de 1 à 1 000. La réponse comprend `has_more`, `total_data`, `data` et `links`. La page Pagination nomme les liens `self`, `before` et `after`, mais les exemples Communes utilisent `next` : traiter cette divergence comme une question ouverte et ne pas inventer de garantie sur le nom du lien suivant.

Les listes documentent des filtres propres à chaque ressource et `fields` pour sélectionner des champs. Plusieurs valeurs peuvent souvent être séparées par une virgule ; les filtres de dates ont leurs propres règles. Le paramètre est montré comme `order_by` dans les exemples, alors que le texte contient aussi la coquille `orderd_by` ; vérifier le comportement. Les indicateurs `asc` et `desc` sont présentés sans valeur.

La page Rate limits annonce par défaut 5 requêtes/seconde, 50/minute, 1 000/heure et 10 000/jour ; ces valeurs peuvent dépendre du compte. Les en-têtes de quota restant sont `x-second-quota-left`, `x-minute-quota-left`, `x-hour-quota-left` et `x-day-quota-left`. En cas de dépassement, la référence indique HTTP 429 et `Retry-After` en secondes. Les fenêtres sont décrites comme démarrant à la première requête ; des dépassements répétés peuvent entraîner une suspension temporaire. Ne pas supposer qu'une nouvelle tentative de création est sûre sans contrôle d'idempotence.

## Création d'un colis

La référence décrit un tableau JSON de colis et les champs suivants :

| Champ | Obligation indiquée | Signification |
| --- | --- | --- |
| `order_id` | Obligatoire | Référence de commande ; unique **dans la même requête**. |
| `from_wilaya_name` | Obligatoire | Nom de la wilaya d'origine accepté par le référentiel. |
| `firstname`, `familyname`, `contact_phone` | Obligatoires | Coordonnées du destinataire. Plusieurs téléphones peuvent être séparés par des virgules. |
| `address`, `to_commune_name`, `to_wilaya_name` | Obligatoires | Adresse et destination selon les référentiels. |
| `product_list` | Obligatoire | Description du contenu. |
| `price` | Obligatoire, entier de 0 à 150 000 | Montant à récupérer auprès du destinataire. |
| `do_insurance`, `declared_value` | Obligatoires | Assurance et valeur déclarée ; celle-ci est de 0 à 150 000. |
| `length`, `width`, `height`, `weight` | Obligatoires, entiers ≥ 0 | Dimensions en cm ; vérifier l'unité et la précision attendues pour `weight`. |
| `freeshipping`, `is_stopdesk`, `has_exchange` | Obligatoires, booléens | Livraison payée par l'expéditeur, livraison en bureau et demande d'échange. |
| `stopdesk_id` | Conditionnel | Obligatoire si `is_stopdesk` est vrai ; identifiant du bureau. |
| `product_to_collect` | Conditionnel | Obligatoire si `has_exchange` est vrai. |
| `opening_decision` | Facultatif | `accept` ou `reject` pour l'ouverture. |

La page indique un téléphone commençant par zéro, avec neuf chiffres pour mobile ou huit pour fixe, mais son exemple doit être vérifié avant de transformer cette formulation ambiguë en validation stricte. Les champs `stopdesk_id` sont décrits comme chaîne à la création et entier à la modification : confirmer le type. La page parle d'un tableau de colis, sans établir de limite de lot.

Chaque résultat associe `order_id` à un `tracking` et comporte un résultat individuel `success`. Un lot peut donc réussir partiellement : enregistrer les succès et échecs séparément. L'unicité documentée de `order_id` dans un lot **ne prouve pas** une idempotence entre plusieurs requêtes. En cas de délai d'attente ou de réponse perdue, réconcilier l'état avant toute réémission ; `GET /v1/parcels/` documente un filtre `order_id`, sans garantir qu'il soit unique globalement.

## Consultation, modification, suppression et suivi

Les réponses de consultation et modification masquent les champs personnels indiqués par la page Parcels : prénom, nom, téléphone, adresse, `phone_number` et segment de téléphone de `qr_text`. Ne jamais remplacer les coordonnées correctes en base avec ces valeurs masquées.

La modification ne change que les champs fournis et n'est possible que lorsque le dernier statut est « En préparation ». La suppression suit la même restriction. Ces opérations externes ne doivent pas être confondues avec l'annulation locale d'une commande, une sortie de stock ou un remboursement.

Les données d'un colis incluent notamment le `tracking`, les dates, `last_status`, le coût de livraison, le lien `label`, et `payment_status`. La documentation distingue les états financiers `not-ready`, `ready`, `receivable` et `payed` des états de livraison. Ne pas déduire un reversement réellement reçu de la seule livraison.

`GET /v1/histories/` expose notamment `tracking`, `date_status`, `status`, `reason` et le lieu associé. Le tri par défaut est annoncé sur `date_status` décroissant. Des statuts tels que « En préparation », « Ramassé », « Expédié », « Sorti en livraison », « Livré » et divers retours sont documentés ; conserver la valeur d'origine, gérer les statuts inconnus et ne pas attribuer de conséquences métier irréversibles sans règles validées.

## Tarifs et géographie

Les pages Wilayas, Communes et Centers permettent d'identifier les zones et bureaux Yalidine. Pour les communes, `has_stop_desk` et `is_deliverable` sont documentés. Les noms et identifiants du transporteur doivent être mis en correspondance avec la géographie Aydra sans supposer que leurs identifiants sont interchangeables.

`GET /v1/fees/` exige `from_wilaya_id` et `to_wilaya_id`. Les champs annoncés incluent `zone`, `retour_fee`, `cod_percentage`, `insurance_percentage`, `oversize_fee` et, par commune, les prix `express_home`, `express_desk`, et éventuellement `economic_home` et `economic_desk`. Les montants par mode incluent la taxe de commune mais excluent le supplément de poids.

Pour ce supplément, la page donne : poids volumétrique = largeur × hauteur × longueur en cm × 0,0002 ; poids facturable = maximum du poids réel en kg et du poids volumétrique ; supplément = 0 jusqu'à 5 kg, puis `(poids facturable − 5) × oversize_fee`. Vérifier les arrondis et les conditions contractuelles avant utilisation financière.

## Webhooks

Les dix pages « yalidine Webhooks » confirment que des webhooks sont documentés, contrairement à l'une des sources tierces précédemment consultées. La référence décrit un endpoint HTTPS fourni par le marchand, configuré dans le tableau de bord Yalidine. Un nouveau webhook est créé désactivé ; après validation et test, il doit être activé. Sa modification provoque une nouvelle validation ; sa suppression efface aussi ses journaux chez Yalidine.

### Validation de l'URL

Yalidine envoie une requête `GET` contenant `subscribe` et `crc_token`. L'endpoint doit répondre en moins de 10 secondes avec un statut HTTP 2xx et restituer exactement la valeur reçue de `crc_token` dans le corps de la réponse. Cette vérification a lieu à la création, à la modification et périodiquement ensuite ; l'endpoint doit donc la conserver après activation. Un échec peut désactiver le webhook.

### Livraison et intégrité

Les événements arrivent en `POST` JSON. La documentation nomme la signature d'en-tête `X_YALIDINE_SIGNATURE` et son accès PHP `HTTP_X_YALIDINE_SIGNATURE`. Elle décrit une signature HMAC-SHA-256 calculée sur les **octets bruts du corps** avec la clé secrète du webhook, puis comparée à la signature reçue. La clé est propre au webhook et peut être régénérée depuis le tableau de bord. L'exemple fournisseur utilise une comparaison simple ; pour une future intégration, utiliser une comparaison résistante aux variations de temps et refuser une signature manquante ou incorrecte. Confirmer le nom exact de l'en-tête reçu à travers le serveur web et le proxy : la prise en charge des underscores peut varier.

Le fournisseur présente cette vérification comme recommandée mais facultative ; pour Aydra, la vérifier avant d'accepter un événement est une proposition de sécurité à intégrer lors de l'implémentation, et non une fonctionnalité déjà en place. Conserver la clé chiffrée côté serveur et isolée par boutique, sans journaliser la signature, le corps sensible ou les liens de bordereaux contenant un jeton.

La réponse de réception doit être un HTTP 2xx en moins de 10 secondes. La documentation recommande d'enregistrer le message et de le traiter en arrière-plan. Pour éviter de perdre un événement, ne répondre positivement qu'après enregistrement durable de la réception authentifiée ; traiter ensuite les événements de façon asynchrone et rejouable.

### Format et événements

Le corps comporte `type` et `events` : chaque livraison regroupe un seul type et contient un ou plusieurs événements. Chaque événement possède `event_id`, `occurred_at` et `data`. Les types documentés sont :

| Type | Données montrées dans les exemples | Usage potentiel |
| --- | --- | --- |
| `parcel_created` | `order_id`, `tracking`, `label`, `import_id` | Rapprocher une création de colis et sa référence de commande. |
| `parcel_edited` | `tracking`, `label` | Observer une modification du colis. |
| `parcel_deleted` | `tracking` | Observer une suppression côté transporteur. |
| `parcel_status_updated` | `tracking`, `status`, `reason` | Suivre les étapes et motifs de livraison. |
| `parcel_payment_updated` | `tracking`, `status`, `payment_id` | Suivre distinctement l'état de paiement transporteur. |

Les exemples de `label` comportent un jeton dans l'URL : traiter ces liens comme sensibles. Des champs supplémentaires peuvent apparaître. Les événements peuvent être reçus plusieurs fois ou dans un ordre différent de leur création : dédupliquer par `event_id` dans le contexte adéquat et conserver `occurred_at`. Son format exact, son fuseau horaire et la manière d'arbitrer des événements simultanés ne sont pas précisés ; ne pas supposer que ce seul horodatage règle tous les conflits. Réconcilier les cas ambigus avec l'API avant une transition irréversible. Un `payment_status` ne démontre pas à lui seul un reversement effectivement reçu.

### Nouvelles tentatives et tests

La page Retry Policy annonce sept tentatives au total : immédiatement, puis après 5 minutes, 15 minutes, 1 heure, 3 heures, 12 heures et 1 jour, chaque délai étant compté depuis la tentative précédente. Après la dernière tentative, le webhook est automatiquement désactivé ; un courriel d'alerte est annoncé après chaque échec. La page Best Practices décrit aussi une alerte après plusieurs jours d'échecs : la coordination exacte de ces deux descriptions reste à confirmer.

Le tableau de bord propose un test par type d'événement auquel le webhook est abonné. La documentation précise que ces tests ne sont pas ajoutés au journal du webhook. Aucun test réel n'a été lancé ici.

## Conséquences pour Aydra et points encore ouverts

- Le catalogue central possède une fiche Yalidine, mais l'activation du catalogue ne prouve pas qu'un compte boutique est connecté. Les secrets et autorisations doivent rester isolés par boutique.
- La commande Aydra réserve actuellement le stock au checkout ; sa confirmation ne déduit pas le stock physique. L'API Yalidine ne définit pas à elle seule le moment métier de sortie du stock. Choisir explicitement cet événement et rendre atomiques la consommation de la réservation et la sortie physique locales, indépendamment des appels réseau ; prévoir réconciliation et reprise en cas de résultat externe incertain.
- L'envoi doit utiliser les snapshots de la commande confirmée, les correspondances géographiques contrôlées et une référence stable ; ne pas enregistrer de coordonnées ou secrets dans les journaux. Ne pas inventer une garantie d'absence de doublons côté transporteur.
- Les lectures de wilayas, communes, bureaux et informations publiques du transporteur relèvent du cache prévu par l'architecture §36 : isolation, expiration, invalidation et contrôles métier à jour. Les tarifs dépendant d'un compte doivent respecter son isolation.
- **À confirmer :** sandbox, liste exhaustive des erreurs et statuts HTTP, idempotence de création des colis entre requêtes, limites des lots, format exact des réponses API, fuseau horaire des événements, transport effectif de l'en-tête de signature, disponibilité et durée des liens de bordereau, comportement des tarifs et précision du poids. Ces points ne sont pas établis par les pages examinées.

Sources locales : copies HTML dans `C:\Users\mouay\Downloads\yalidin api ref` et `C:\Users\mouay\Downloads\yalidine webhook ref`.
