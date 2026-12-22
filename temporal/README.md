# Temporal — règlement d'un pronostic 1X2

## Ce que fait Temporal

When a step fails, Temporal retries it. When the process crashes, the workflow resumes from the last saved step instead of starting over. Temporal calls this durable execution, and it is open source (MIT).

## Le processus choisi

Le processus multi-étapes choisi est le **règlement d'un pronostic 1X2** du service Python `ai-service/` : de la cote 1X2 du bookmaker jusqu'à la note du pronostic sur le résultat final du match. Il est réparti sur trois fichiers existants, non modifiés :

- `ai-service/app/core/devig.py` — retrait de la marge du bookmaker ;
- `ai-service/app/core/dixon_coles.py` — grille de scores et marchés ;
- `ai-service/app/core/metrics.py` — notes du pronostic (RPS, log loss, Brier).

### Les étapes, en activités numérotées

1. `devig_bookmaker_odds` → `devig_odds` (`ai-service/app/core/devig.py`). Retire la marge de la cote 1X2 et rend les probabilités justes. Absorbe une cote momentanément incomplète ou un échec numérique passager de la recherche de racine (méthode Shin).
2. `build_score_grid` → `compute_score_matrix` (`ai-service/app/core/dixon_coles.py`). Construit la grille de probabilités de scores Dixon-Coles à partir des buts attendus. Absorbe un accès momentanément impossible aux paramètres du modèle (état en cours de réécriture par l'entraînement).
3. `extract_market_probabilities` → `extract_match_markets_from_matrix` (`ai-service/app/core/dixon_coles.py`). Lit les marchés publiés depuis la grille : 1N2, double chance, BTTS, totaux, meilleurs scores. Absorbe une grille tronquée ou un service momentanément indisponible.
4. `settle_prediction` → `calculate_rps`, `calculate_log_loss`, `calculate_brier_multiclass` (`ai-service/app/core/metrics.py`). Note le pronostic du modèle et la cote du marché sur le résultat final. Absorbe une lecture temporairement impossible du résultat.

## Les fichiers

| Fichier | Rôle |
| --- | --- |
| `temporal/activities.py` | Une activité par étape. Chaque activité importe la fonction existante dans son corps et lui passe des dictionnaires JSON (sans secret). |
| `temporal/workflows.py` | Le workflow `PredictionSettlementWorkflow` : enchaîne les 4 activités dans l'ordre, avec `RetryPolicy(maximum_attempts=5)` et un délai `start_to_close_timeout` de 30 s (très au-dessus du temps réel de chaque fonction). Code déterministe : aucun réseau, aucun fichier, aucune base. |
| `temporal/worker.py` | Le worker : `Client.connect`, puis `Worker` avec `ThreadPoolExecutor` sur la file `pronostia-settlement`. |
| `temporal/starter.py` | Démarre un workflow de règlement et imprime son résultat. |
| `temporal/server.py` | Serveur Temporal local (port 7233) avec sa Web UI (port 8233). Développement seulement : l'historique reste en mémoire. |
| `temporal/check.py` | Test du workflow sur un serveur local, avec des doublures d'activités : aucun service réel n'est appelé. |

## Comment lancer

Prérequis : Python 3.11 ou plus, et le `.venv` du projet avec les dépendances installées (le SDK `temporalio` est dans `ai-service/requirements.txt`) :

```
python -m venv .venv
.venv\Scripts\python.exe -m pip install -r ai-service/requirements.txt
```

Les activités réelles appellent `ai-service` : il faut aussi ses paquets (`numpy`, `scipy`) dans ce même `.venv`. Sur Linux, remplacez `python` par `python3` et `.venv\Scripts\python.exe` par `.venv/bin/python`.

Depuis la racine du projet, dans trois terminaux :

1. `python temporal/server.py` — démarre le serveur local et la Web UI : http://localhost:8233
2. `python temporal/worker.py` — le worker qui exécute les activités
3. `python temporal/starter.py` — démarre un règlement et affiche son résultat (les étapes réelles du service `ai-service` sont exécutées ; ici, ce sont des calculs locaux, sans appel réseau)

Ouvrez ensuite http://localhost:8233 : chaque étape s'y affiche avec son résultat, et chaque tentative en échec avec sa relance.

Le test se lance seul, sans serveur déjà démarré :

```
python temporal/check.py
```

Il démarre un serveur Temporal local, enregistre des doublures d'activités, fait échouer la doublure de l'étape 3 au premier appel, puis vérifie que le workflow se termine et que cette activité a bien été appelée deux fois.

Chaque script se relance seul avec le Python du `.venv` s'il est lancé hors de `.venv`. Le serveur `server.py` s'arrête avec Ctrl+C et garde son historique en mémoire : il est perdu à l'arrêt.

## Clés d'idempotence

Aucune étape n'a besoin de clé d'idempotence aujourd'hui : les quatre appellent des fonctions de calcul pures, sans écriture externe, et une relance redonne le même résultat. Si une étape est ajoutée plus tard pour écrire vers une API ou la base (par exemple enregistrer le règlement dans Laravel), passez-lui une clé d'idempotence comme `match_id`, car une relance peut répéter l'étape.

## Le reste de l'application

L'application Laravel et le service `ai-service` ne sont pas modifiés et **n'utilisent pas encore ce workflow**. Le workflow ne tourne que lorsque vous lancez `server.py`, `worker.py` puis `starter.py`, comme ci-dessus.

Pour apprendre : https://learn.temporal.io/getting_started/python/