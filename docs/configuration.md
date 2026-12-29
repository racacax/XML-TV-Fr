# Configuration (config/config.json)

## Exemple complet

```json
{
  "fetch_policies": {
    "cache-first": [1, 2, 3, 4, 5, 6, 7],
    "network-first": [0],
    "cache-only": [-2, -1]
  },
  "cache_ttl": 8,
  "cache_physical_ttl": 8,
  "output_path": "var/export/",
  "time_limit": null,
  "memory_limit": -1,
  "export_handlers": [
    {"class": "GZExport", "params": {}},
    {"class": "ZIPExport", "params": {}}
  ],
  "delete_raw_xml": false,
  "enable_dummy": false,
  "priority_orders": {"Telerama": 0.2, "UltraNature": 0.5},
  "guides": [
    {"channels": ["config/channels.json"], "filename": "xmltv"}
  ],
  "nb_threads": 1,
  "min_endtime": 84600,
  "ui": "MultiColumnUI",
  "connectivity_check_url": "https://xmltvfr.fr",
  "provider_limits": {"SFR": 5},
  "provider_block_threshold": 3,
  "exit_on_provider_block": false,
  "extra_params": {}
}
```

## Description des paramètres

| Paramètre | Type | Défaut | Description |
|-----------|------|--------|-------------|
| `fetch_policies` | objet | voir ci-dessous | Politique de récupération par jour |
| `cache_ttl` | entier | `8` | Nombre de jours avant qu'un cache EPG soit considéré expiré |
| `cache_physical_ttl` | entier | `8` | Nombre de jours avant la suppression physique du cache sur le disque |
| `output_path` | chaîne | `"var/export/"` | Dossier de destination des fichiers XMLTV |
| `time_limit` | entier\|null | `null` | Temps d'exécution max en secondes (`null` = illimité) |
| `memory_limit` | entier | `-1` | Quantité de mémoire max (`-1` = illimitée) |
| `export_handlers` | tableau | GZ + ZIP | Liste des formats d'export ([voir détails](./export.md)) |
| `delete_raw_xml` | booléen | `false` | Supprimer le XML brut après compression |
| `enable_dummy` | booléen | `false` | Afficher un EPG mire si aucun programme n'est trouvé pour une chaine |
| `priority_orders` | objet | `{}` | Modifier la priorité globale de certains providers |
| `guides` | tableau | voir ci-dessous | Liste des fichiers XMLTV à générer ([voir détails](./channels.md#générer-plusieurs-guides-xmltv)) |
| `nb_threads` | entier | `1` | Nombre de threads parallèles (nécessite l'accès shell) |
| `min_endtime` | entier | `84600` | Heure minimale (en secondes depuis minuit) à laquelle le dernier programme doit se terminer pour que le jour soit considéré complet (84600 = 23h30) |
| `ui` | chaîne | `"MultiColumnUI"` | Interface terminal : `MultiColumnUI` ou `ProgressiveUI` |
| `connectivity_check_url` | chaîne\|null | `"https://xmltvfr.fr"` | URL testée pour vérifier la connectivité internet lorsque plusieurs providers échouent consécutivement. `null` pour désactiver. |
| `provider_limits` | objet | `{"SFR": 5}` | Nombre maximum d'utilisations simultanées par provider (ex: `{"SFR": 5}` autorise 5 chaînes SFR en parallèle). |
| `provider_block_threshold` | entier | `3` | Nombre de blocages consécutifs (« Access Denied ») d'un provider avant de réagir ([voir détails](#providers-bloquants-provider_block_threshold-et-exit_on_provider_block)). |
| `exit_on_provider_block` | booléen | `false` | Au seuil de blocages, arrêter le processus (code de sortie 3, reprise possible avec `--resume`) au lieu de désactiver le provider. |
| `extra_params` | objet | `{}` | Paramètres supplémentaires transmis aux providers (ex: `{"mycanal_enable_details": true}`). |

## Politique de récupération (`fetch_policies`)

Les jours sont exprimés en décalage par rapport à aujourd'hui : `0` = aujourd'hui, `1` = demain, `-1` = hier, etc.

| Politique | Comportement |
|-----------|-------------|
| `network-first` | Récupère toujours les données depuis le provider. Si le provider échoue, utilise le cache en fallback. Utilisé par défaut pour aujourd'hui (`[0]`). |
| `cache-first` | Utilise le cache s'il est disponible et valide, sinon récupère depuis le provider. |
| `cache-only` | Utilise uniquement le cache existant, sans aucune requête réseau. |

Un cache est considéré valide si son dernier programme se termine après `min_endtime` et si son âge est inférieur à `cache_ttl` jours.

Un jour peut apparaître dans une seule politique à la fois. Les jours non déclarés dans `fetch_policies` ne sont pas récupérés.

## Priorités des providers (`priority_orders`)

Permet de modifier globalement la priorité d'un provider pour toutes les chaines. La valeur est un flottant entre 0 et 1 (plus élevé = appelé en premier).

```json
"priority_orders": {
  "Telerama": 0.9,
  "Orange": 0.3
}
```

La priorité par chaine (champ `priority` dans `channels.json`) prend le dessus sur `priority_orders`. Voir [liste des chaines](./channels.md#priorité-par-chaine).

## Limites par provider (`provider_limits`)

Par défaut, un provider ne peut traiter qu'une seule chaine à la fois en mode multi-thread, sauf exceptions. `provider_limits` permet d'augmenter ce nombre pour les providers qui supportent la parallélisation.

```json
"provider_limits": {
  "SFR": 5,
  "Orange": 3
}
```

La valeur par défaut `{"SFR": 5}` reflète le fait que SFR tolère plusieurs requêtes simultanées.

## Paramètres supplémentaires (`extra_params`)

Certains providers acceptent des paramètres de configuration spécifiques transmis via `extra_params` :

| Paramètre | Provider | Type | Défaut | Description |
|-----------|----------|------|--------|-------------|
| `mycanal_enable_details` | MyCanal | booléen | `true` | Active la récupération des détails de programme (synopsis, casting, etc.). Désactiver accélère la récupération mais réduit la richesse des données. |
| `tivi5mondeusa_enable_details` | Tivi5MondeUSA | booléen | `true` | Active la récupération de la saison, du numéro d'épisode et du synopsis (une requête par épisode et par série, environ 2 minutes par jour de programmes). Désactiver ne conserve que la grille. |
| `telecablesat_request_interval` | Telecablesat | nombre | `1` | Délai minimal en secondes entre deux requêtes envoyées au site (très sensible au rate limit), partagé entre les threads. `0` désactive la limite. |
| `tele7jours_request_interval` | Tele7Jours | nombre | `0.5` | Délai minimal en secondes entre deux requêtes envoyées au site (limite de requêtes), partagé entre les threads. `0` désactive la limite. |
| `cogeco_request_interval` | Cogeco | nombre | `0.5` | Délai minimal en secondes entre deux requêtes envoyées au site (limite de requêtes), partagé entre les threads. `0` désactive la limite. Cogeco envoie une requête par programme : le délai allonge nettement la génération. |
| `tvhebdo_enable_details` | TVHebdo | booléen | `true` | Active la récupération de la description, du genre, de l'année et des crédits (une requête par programme). |
| `tvhebdo_proxy` | TVHebdo | tableau `[préfixe, suffixe]` | aucun | Le site n'est accessible que depuis le Canada. Ailleurs, permet de passer par un proxy web : l'URL appelée est `préfixe + URL encodée + suffixe`. |
| `ouestfrance_enable_details` | OuestFrance | booléen | `true` | Active la récupération de la description, de l'année et des crédits (une requête par programme). Désactiver ne conserve que la grille (les titres tronqués sont tout de même complétés). |

```json
"extra_params": {
  "mycanal_enable_details": false
}
```

## Vérification de connectivité (`connectivity_check_url`)

Lorsque plus de 2 providers différents échouent consécutivement avec une erreur réseau, XML TV Fr teste la connectivité internet en faisant une requête vers `connectivity_check_url`. Si la requête échoue, le processus s'arrête immédiatement (code de sortie 1) plutôt que de continuer à tenter des appels réseau voués à l'échec.

Mettre à `null` pour désactiver ce comportement :

```json
"connectivity_check_url": null
```

## Providers bloquants (`provider_block_threshold` et `exit_on_provider_block`)

Certains providers (ex: MyCanal) refusent de répondre (page « Access Denied », HTTP 403) lorsque l'IP est jugée suspecte. Ces réponses ne sont jamais mises en cache, et le jour concerné n'est jamais enregistré avec des données incomplètes.

Après `provider_block_threshold` blocages consécutifs d'un même provider (un succès remet le compteur à zéro) :

- **Par défaut** : le provider est désactivé pour le reste de la récupération. Les autres providers prennent le relais.
- **Avec `exit_on_provider_block: true`** (ou `--exit-on-block`) : la récupération s'arrête proprement (code de sortie `3`, **aucun export**) et l'état est sauvegardé dans `var/resume_state.json`. Après avoir par exemple changé d'IP, relancez avec `php manager.php export --resume` : seules les chaînes/jours non récupérés (dont ceux qui ont échoué à cause du blocage) sont traités. L'état n'est valable que pour la journée en cours. Avec Docker, `var/` doit être monté en volume (ex: `-v ./var:/app/var`) pour que le cache EPG et l'état survivent entre deux lancements.

`--no-exit-on-block` force la désactivation du provider, même si `exit_on_provider_block` est activé dans la config.

## Interface terminal (`ui`)

Deux modes d'affichage sont disponibles :

- **`MultiColumnUI`** (défaut) : affichage multi-colonnes avec l'état en temps réel de chaque thread.
- **`ProgressiveUI`** : affichage ligne par ligne, utile pour les environnements sans terminal interactif (logs, CI).
