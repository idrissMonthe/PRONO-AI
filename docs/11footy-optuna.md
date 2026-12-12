# Enrichir l'historique et optimiser Dixon-Coles

## Importer 11footy

11footy fournit notamment les historiques du Championship et de la 2. Bundesliga. Son dataset est sous licence **CC BY-NC 4.0** : réserver son usage à un projet non commercial, conserver l'attribution « 11footy » et ne pas committer ni redistribuer l'archive ou l'export. Utiliser l'archive SQLite propre à chaque compétition, jamais le fichier complet en plus des fichiers séparés.

1. Télécharger `england.championship.db.xz` et `germany.2-bundesliga.db.xz` depuis le dépôt 11footy.
2. Décompresser chaque archive puis préparer son JSON avec le convertisseur. Le convertisseur accepte aussi `.db.xz` directement :

   ```powershell
   python ai-service/scripts/prepare_11footy.py --input C:\datasets\england.championship.db.xz --players-db C:\datasets\players.db.xz --output storage/app/imports/11footy-championship.json
   python ai-service/scripts/prepare_11footy.py --input C:\datasets\germany.2-bundesliga.db.xz --players-db C:\datasets\players.db.xz --output storage/app/imports/11footy-2-bundesliga.json
   ```

3. Dans Docker, les fichiers de `storage/` sont montés dans Laravel. Importer chaque export en simulation, puis confirmer l'écriture :

   ```powershell
   docker compose exec web php artisan oracle:import-11footy --file=imports/11footy-championship.json --dry-run
   docker compose exec web php artisan oracle:import-11footy --file=imports/11footy-championship.json
   docker compose exec web php artisan oracle:import-11footy --file=imports/11footy-2-bundesliga.json --dry-run
   docker compose exec web php artisan oracle:import-11footy --file=imports/11footy-2-bundesliga.json
   ```

L'import alimente les matchs, scores et statistiques d'équipe (tirs, tirs cadrés, corners, fautes, cartons, possession et xG agrégé lorsque disponible). Les versions du dataset qui contiennent `match_players`, `player_match_statistics` ou `player_match_event_counts` alimentent aussi `player_match_stats` : titularisation, minutes, buts, passes décisives, tirs, tirs cadrés, xG calculé depuis les tirs et cartons. Les tables de joueurs restent facultatives pour accepter les anciennes releases.

Les statistiques de joueurs alimentent la forme individuelle et les marchés joueurs. Le convertisseur réconcilie l'équipe d'un joueur avec sa feuille de match quand les événements donnent une équipe contradictoire, puis garantit au plus une ligne par identifiant joueur et match. Le moteur utilise le xG individuel disponible pour stabiliser le taux de but, avec un poids borné et réduit lorsque peu de matchs ont du xG. Les compositions importées sont historiques; elles ne sont jamais marquées comme composition confirmée pour une rencontre future. Les périodes d'absence ne sont reliées qu'aux matchs compris dans leurs dates et dont le coup d'envoi est postérieur à `recorded_at`. Les prédictions normales et les rejeux walk-forward ne retiennent que le dernier signal connu à la date de calcul; les niveaux de certitude inconnus sont ignorés.

La release vérifiée du 10 novembre 2026 contient des tirs mais aucun xG renseigné pour le Championship et la 2. Bundesliga; leurs absences sont toutes `inferred/unknown` et ne sont donc pas converties en blessures confirmées. Ces archives enrichissent surtout les résultats, statistiques d'équipe, compositions historiques et statistiques individuelles (notamment buts, passes décisives et tirs). Le recalcul des pronostics ne constitue pas une preuve de gain de performance : vérifier l'apport par un rejeu walk-forward comparé à la version antérieure.

L'import passe par le dédoublonnage existant; en cas de scores divergents, il garde le résultat déjà enregistré et journalise la divergence. L'historique enrichi devient ensuite disponible au contexte d'avant-match et à l'évaluation walk-forward.

## Optimiser les hyperparamètres avec Optuna

L'environnement IA installe Optuna gratuitement. Exporter l'historique terminé de la base, puis lancer la recherche hors ligne :

```powershell
docker compose up -d --build ai-service
docker compose exec web php artisan oracle:export-xg-dataset --output=storage/app/backtest/optuna-dataset.json --limit=20000
docker compose cp storage/app/backtest/optuna-dataset.json ai-service:/app/data/optuna-dataset.json
docker compose exec ai-service python scripts/tune_dixon_coles_optuna.py --dataset /app/data/optuna-dataset.json --trials 40
```

Le script réserve les 20 % de matchs les plus récents comme test final. Optuna minimise la log-loss 1N2 sur les trois plis chronologiques des 80 % antérieurs (Dixon-Coles, spécialistes, Elo et forme). Les paramètres retenus sont ensuite comparés une seule fois, sur le test final intact, au champion courant et à une baseline empirique. L'étude Optuna est conservée dans `ai-service/data/optuna-study.db`, le rapport dans `ai-service/data/optuna-recommendation.json`. Le modèle actif n'est jamais modifié automatiquement; ne promouvoir les paramètres que si le rapport indique qu'ils battent les deux références sur le test final.

Le jeu de données nécessite au moins 30 matchs et assez de dates distinctes pour construire trois plis. L'export contient les statistiques observées disponibles, mais les composantes xG spécifiques ne sont pas dans le périmètre de cette validation Optuna.

## Diagnostiquer une régression par ligue et saison

Après chaque import ou réentraînement, produire un rapport stratifié. La séparation 80/20 se fait sur des dates distinctes : les matchs d'une même date ne sont jamais répartis de part et d'autre du cutoff.

```powershell
docker compose exec web php artisan oracle:export-xg-dataset --output=storage/app/backtest/league-season-dataset.json --limit=20000
docker compose cp storage/app/backtest/league-season-dataset.json ai-service:/app/data/league-season-dataset.json
docker compose exec ai-service python scripts/report_model_by_league.py --dataset /app/data/league-season-dataset.json
```

Le rapport JSON compare Dixon-Coles seul, le pipeline hybride (spécialistes, Elo et forme) et la baseline empirique par compétition et saison. Il indique aussi le nombre d'observations et la couverture des xG domicile/extérieur; les groupes de moins de 30 matchs sont signalés comme réduits. Le modèle est ajusté uniquement sur les 80 % les plus anciens et le bloc récent sert au diagnostic.
