# PRONO-AI / ORACLE FOOT

PRONO-AI est une application personnelle de recherche statistique sur les matchs de football. Elle synchronise des rencontres et des cotes, produit des estimations multi-marchés et conserve les snapshots de données et de prédictions pour permettre une évaluation rétrospective.

Les prédictions sont expérimentales : elles ne garantissent ni résultat ni rentabilité et doivent être interprétées avec les indicateurs de qualité, les abstentions et les limites de couverture des fournisseurs.

## Architecture

- Laravel 12 / PHP 8.2+ : interface, persistance MySQL ou SQLite, commandes Artisan, snapshots et orchestration.
- FastAPI / Python 3.12 : Dixon-Coles/Poisson, Elo, forme récente, retrait de marge et têtes spécialisées par marché.
- Docker Compose : web, scheduler, ai-service, base de données et dépendances locales.

Le modèle central reste Dixon-Coles. Les marchés 1N2, buts, BTTS et score exact utilisent des têtes spécialisées, tandis que l'ensemble conserve ses poids existants. Le système peut s'abstenir lorsqu'un entraînement, une donnée ou une séparation de probabilités n'est pas suffisamment fiable.

## Sources de données

- football-data.org v4 : calendrier, statuts, scores et compétitions accessibles par le compte.
- API-Football : source séparée pour la CAN et les compétitions africaines
  configurées, avec identifiants externes préfixés pour éviter les collisions.
- The Odds API : snapshots de cotes lorsqu'une ligue et un marché sont disponibles.
- TheSportsDB : horaires UTC complémentaires pour le Championship lorsque le
  calendrier OpenFootball ne publie pas d'heure. Les réponses sont mises en
  cache dans `storage/app/thesportsdb/` pour limiter les appels de la clé
  publique de test ; le répertoire est ignoré par Git.

Variables TheSportsDB : `THESPORTSDB_ENABLED`, `THESPORTSDB_BASE_URL`,
`THESPORTSDB_API_KEY`, `THESPORTSDB_TIMEOUT`, `THESPORTSDB_PAUSE_MS`,
`THESPORTSDB_RETRY_PAUSE_MS` et `THESPORTSDB_CACHE_PATH`. La clé publique
`123` est un identifiant de test soumis à un quota très limité, pas un secret
à utiliser en production.

Le flux The Odds API `soccer_efl_champ` n'est actuellement pas configuré et
`THE_ODDS_API_ENABLED` reste à `false` ; aucun blend de marché n'est donc
présenté comme disponible pour ELC.

## Championnats ajoutés depuis Football-Data.co.uk (déc. 2026)

Quatre divisions ont été ajoutées dans `config/imports.php` :
League One (`E2` → code interne `EL1`), League Two (`E3` → `EL2`),
Serie B (`I2` → `SB`) et Ligue 2 (`F2` → `FL2`).
Résultats, statistiques et cotes de clôture sont importés par
`oracle:import-football-data-uk`. Les rencontres à venir et leurs cotes
non-closing passent par `oracle:sync-football-data-uk-fixtures`
(`fixtures.csv`), puis `oracle:generate-predictions`.

La Saudi Pro League n'est pas publiée par Football-Data.co.uk.
OpenFootball/world ne propose que la saison 2024-25 (`middle-east/saudi-arabia/2024-25_sa1.txt`).
TheSportsDB la référence (id 4668, saison 2026-2027) mais elle n'est branchée
que pour les horaires de coupes. L'ajouter comme source complète demande
API-Football (clé non configurée actuellement) ou une nouvelle source de
résultats. Aucun ajout Saudi n'a donc été fait.

Import réalisé le 16/12/2026 : 2 536 matchs reçus et importés (saisons
2025-26 et 2026-27), 0 rejeté, 34 518 lignes de cotes. Comptage final :
League One 768, League Two 777, Serie B 550, Ligue 2 441 (dont 1 ancien
match resté SCHEDULED). Un seul match à venir était publié dans
`fixtures.csv` pour ces divisions (Crewe – Salford, League Two, 17/12/2026).
Le pronostic officiel a été généré (1N2 : 0,348 / 0,269 / 0,384, non abstenu).
League One, Serie B et Ligue 2 n'avaient aucun match à venir publié au
moment de l'import.

### Matchs à venir via TheSportsDB (déc. 2026)

Pour ne pas dépendre des seuls quelques jours publiés dans `fixtures.csv`,
les rencontres à venir de ces quatre divisions viennent maintenant de
TheSportsDB (`config/imports.php`, clé `thesportsdb.fixture_leagues`) :
League One id 4396, League Two id 4397, Serie B id 4394 et Ligue 2 id 4401,
saison 2026-2027. Le connecteur lit les tours restants
(`eventsround.php`) à partir du prochain tour publié, met les tours en cache
dans `storage/app/thesportsdb`, et ramène les noms d'équipes TheSportsDB vers
les noms internes par des alias.

Commande : `php artisan oracle:import-thesportsdb-leagues` (options
`--league=`, `--refresh`, `--dry-run`). Elle est planifiée chaque jour à
05:45 (Africa/Douala) puis lance la génération des pronostics.

Import du 16/12/2026 : 1 019 matchs reçus, 1 018 importés, 1 mis à jour,
0 rejeté, 0 divergent. Matchs programmés à venir : League One 324,
League Two 324 (dont 1 déjà présent via `fixtures.csv`), Serie B 200,
Ligue 2 171. Des pronostics officiels ont été générés et vérifiés pour
chaque ligue (3 par ligue avec `--limit=3`). Le test
`tests/Feature/TheSportsDbLeaguesImportTest.php` vérifie l'import des matchs
à venir, la résolution des alias d'équipes et l'absence de doublons lors
d'une seconde exécution.

### Matchs de coupe bloqués en direct (déc. 2026)

Un match de coupe importé pendant qu'il se jouait gardait son statut
`LIVE`/`PAUSED` et son score partiel : le cache TheSportsDB n'était relu
qu'après `--refresh`, et un score final différent d'un score live partiel
était classé « divergent ».

Corrections :
- `--live` sur `oracle:import-thesportsdb-cups` relit seulement les tours
dont un match est `LIVE`/`PAUSED` ou dont le coup d'envoi vient de passer
(moins de 48 h), puis arrête les appels dès que le match est terminé ;
- le statut TheSportsDB `AP` (après tirs au but) est reconnu comme terminé ;
- un score final remplace désormais un score live provisoire d'un autre
fournisseur, au lieu d'être rejeté comme divergent ;
- la commande
`php artisan oracle:import-thesportsdb-cups --league=CDR --league=CI --live`
est planifiée toutes les 5 minutes. Sans match en direct ou proche du coup
d'envoi, elle s'arrête sans appel réseau. L'option booléenne est passée sans
valeur (`['--live']`) : `'--live' => true` produisait `--live=1`, refusé par
Symfony.

Les tours CDR et CI ont été rechargés avec `--refresh` le 16/12/2026 :
les 24 matchs ont été mis à jour et les 5 matchs concernés sont maintenant
`FINISHED`.

La découverte internationale appelle /competitions, respecte le catalogue réel renvoyé par le compte et est mise en cache. Elle ne fabrique aucun code. Les amicaux ne sont synchronisés que si le catalogue du fournisseur expose réellement une compétition correspondante.

Pour les horaires ELC, OpenFootball reste la référence du calendrier et
TheSportsDB ne complète que les matchs encore à `00:00:00`. Une heure déjà
connue n'est pas remplacée par TheSportsDB. Si TheSportsDB publie un match un
jour différent de celui stocké (par exemple les rencontres reportées du
21/02/2027 et du 28/02/2027), la date n'est pas déplacée et aucune heure n'est
écrite sur la mauvaise date ; l'écart est conservé dans les métadonnées de
`ImportRun` (`date_shifted`).

## Installation locale

~~~powershell
Copy-Item .env.example .env
php artisan key:generate
composer install
npm install
npm run build
php artisan migrate --seed
~~~

Pour le service Python :

~~~powershell
cd ai-service
python -m venv .venv
.venv\Scripts\Activate.ps1
pip install -r requirements.txt
pytest
~~~

## Variables importantes

Renseigner les clés dans .env sans les committer :

~~~dotenv
FOOTBALL_DATA_API_KEY=...
FOOTBALL_DATA_COMPETITIONS=PL,PD,BL1,SA,FL1,CL
FOOTBALL_DATA_DISCOVER_INTERNATIONAL=false
FOOTBALL_DATA_CATALOG_CACHE_MINUTES=1440
API_FOOTBALL_KEY=...
API_FOOTBALL_COMPETITIONS=6
API_FOOTBALL_SEASONS=2025
THE_ODDS_API_KEY=...
AI_SERVICE_URL=http://127.0.0.1:8001
AI_SERVICE_SECRET=...
PREDICTION_HYBRID_MODE=ASSISTED
PREDICTION_BOOTSTRAP_REPLICATES=0
PREDICTION_BOOTSTRAP_MIN_OBSERVATIONS=20
~~~

Le bootstrap d'incertitude est volontairement désactivé par défaut pour ne pas ralentir chaque prédiction. Une valeur comme 32 l'active ; les résultats sont réutilisés en mémoire et restent indisponibles si l'échantillon ou le nombre de réplications valides est insuffisant. Une absence d'intervalle est affichée comme non estimable, jamais comme une bande heuristique.

## Docker Compose

~~~powershell
docker compose up -d --build
docker compose exec web php artisan migrate --seed
docker compose exec web php artisan oracle:sync-matches
docker compose exec web php artisan oracle:sync-odds
docker compose exec web php artisan oracle:generate-predictions
~~~

Le scheduler exécute les synchronisations, les scores live, le règlement des prédictions, l'entraînement nocturne et l'évaluation de performance. Vérifier les journaux dans storage/logs.

API-Football utilise une requête live globale toutes les 30 minutes et une
synchronisation quotidienne des fixtures afin de rester compatible avec le
quota gratuit de 100 requêtes par jour. La CAN correspond au code 6 et la
saison active doit être ajustée dans API_FOOTBALL_SEASONS lorsqu'une nouvelle
saison est publiée.

## Commandes utiles

~~~text
oracle:sync-matches
oracle:sync-api-football
oracle:sync-api-football --live
oracle:sync-odds
oracle:sync-live-scores
oracle:train-model
oracle:generate-predictions
oracle:football-data-competitions --refresh
oracle:evaluate-prediction-performance
oracle:generate-parlays
oracle:import-openfootball-world --league=championship-2026-27
oracle:sync-thesportsdb-kickoffs --league=ELC
~~~

oracle:football-data-competitions --refresh permet de vérifier le catalogue accessible avant d'activer la découverte internationale. La liste manuelle FOOTBALL_DATA_COMPETITIONS reste toujours le secours et les compétitions de clubs déjà configurées sont conservées.

## Tests

~~~powershell
pytest -q ai-service/tests
php artisan test
~~~

Les tests couvrent notamment la convergence réelle de l'optimiseur, la conservation d'un modèle valide après un échec, l'ECE multiclasses et les contrats de synchronisation football-data.org.
