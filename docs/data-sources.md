# Sources de données et licences

Ce document décrit chaque source déjà branchée au projet. Il ne déclare aucune
source nouvelle : l'audit de couverture n'en a pas trouvé qui apporte du xG
mesuré sur la Championship 2025-26.

Règle commune à toutes les sources :

- une statistique absente reste nulle ; aucune valeur n'est estimée à partir
  d'une autre colonne ;
- les fichiers redistribuables sont limités : les données 11footy et StatsBomb
  restent hors Git et hors dépôt public ;
- le xG d'un match n'entre jamais dans la prédiction de ce même match : les
  caractéristiques xG ne lisent que les matchs strictement antérieurs.

## Tableau récapitulatif

| Source | URL / dépôt | Licence | Période couverte dans la base | Champs disponibles | Rapprochement | Risque de doublon | Risque de fuite | Qualité estimée |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| football-data.org | `api.football-data.org/v4` | Abonnement du fournisseur, attribution obligatoire, pas de rediffusion | 2025-26 → 2026-27 (saisons courantes) | Scores, mi-temps, statut, calendrier, effectifs | `external_id` du fournisseur + `provider_entity_maps` | Faible (identifiant stable) | Nul (résultats datés) | Élevée |
| football-data.co.uk | `football-data.co.uk/mmz4281` | Gratuit pour usage personnel, rediffusion non autorisée, **entraînement d'un modèle d'IA interdit** | 2025-26 et 2026-27 | Résultats, mi-temps, tirs, tirs cadrés, cotes de clôture ; `HxG`/`AxG` importés mais **jamais utilisés pour l'entraînement** | Nom d'équipe + alias configurés (`team_aliases`), date | **Élevé** : noms abrégés distincts des noms officiels | Nul (résultats datés) | Élevée pour les chiffres, **moyenne** pour l'identité d'équipe |
| 11footy (archive SQLite locale) | Release locale, non redistribuée | **CC BY-NC 4.0** (déclarée dans le fichier) | ELC et BL2, 2025-26 et 2026-27 | Scores, mi-temps, tirs, tirs cadrés, corners, fautes, cartons, possession, `shots.xg` | `external_id = 11footy:<id>`, alias configurés | Élevé : chevauchement direct avec football-data.co.uk | Nul | Élevée |
| openfootball (dépôt `england`) | `raw.githubusercontent.com/openfootball/england` | **CC0 1.0 / domaine public** ([LICENSE.md](https://github.com/openfootball/england/blob/master/LICENSE.md)) | Calendriers 2026-27, résultats ELC | Date, heure, scores, tour | Nom d'équipe + alias, date | Moyen : calendrier en double avec football-data-uk | Nul | Bonne (communautaire) |
| StatsBomb open-data | `raw.githubusercontent.com/statsbomb/open-data` | Contrat open-data StatsBomb : usage non commercial, attribution | PL 2015-16 uniquement | Événements, tirs, `statsbomb_xg`, xG joueur | `external_id` StatsBomb + alias | Faible | Nul | Très élevée (référence xG) |
| TheSportsDB | `thesportsdb.com/api/v1/json` | API gratuite, attribution, clé publique `123` | ELC 2026-27 | Heure de coup d'envoi UTC | Alias configurés + date | Faible (complète l'heure) | Nul | Moyenne (horaires seulement) |
| OpenLigaDB | `api.openligadb.de` | Gratuit, attribution | BL2 2026 | Calendrier, scores | Nom + date | Faible | Nul | Moyenne |
| The Odds API | `the-odds-api.com` | Abonnement, pas de rediffusion | Matchs à venir | Cotes 1N2, Plus-Moins 2,5 | `external_id` | Faible | **Élevé si relu après le match** (cotes de clôture) : seules les cotes pré-match sont écrites | Élevée |
| Bzzoiro Sports Data (optionnel) | `sports.bzzoiro.com/api/v2` | API gratuite (7 500 requêtes/jour), prix consensus des bookmakers sur clé gratuite | Matchs à venir | 1N2, totaux, BTTS, double chance, handicap asiatique | Noms d'équipes + date (±24 h) et alias | Moyen : rapprochement par noms | Nul : lignes pré-match uniquement (`is_live=false`) | Moyenne à élevée (prix consensus) |

## Cotes Bzzoiro (optionnel)

La source est branchée mais inactive sans clé API : `BZZOIRO_API_KEY` vide =
aucun appel HTTP et aucune cote écrite. Avec la clé gratuite, l'API renvoie
le prix consensus des bookmakers (`bookmaker_slug = consensus`). Aucune cote
n'est inventée quand un marché manque ou que la clé est absente.

Variables : `BZZOIRO_ENABLED` (défaut `true`), `BZZOIRO_API_KEY`,
`BZZOIRO_BASE_URL` (`https://sports.bzzoiro.com/api/v2`),
`BZZOIRO_DAYS_AHEAD` (7), `BZZOIRO_MAX_EVENTS` (100) et `BZZOIRO_TIMEOUT` (20).
Commande : `php artisan oracle:sync-bzzoiro-odds [--date-from= --date-to= --dry-run]`.

## Décision : le xG de football-data.co.uk est exclu de l'entraînement

Date : 2026-12-10.

Les conditions d'utilisation de football-data.co.uk interdisent d'utiliser
leurs données pour entraîner un modèle d'IA. La décision est appliquée :

- le xG de `football-data-uk` n'entre plus dans les données d'entraînement, ni
  dans l'export du backtest, ni dans l'état du modèle après réentraînement ;
- les autres champs de cette source restent utilisés : scores, mi-temps, tirs,
  tirs cadrés et cotes de clôture. Les marchés 1N2, Plus-Moins 2,5 et BTTS
  gardent donc leurs données ;
- aucun chiffre n'est inventé : le xG exclu devient nul pour l'entraînement,
  comme un match non mesuré.

La règle est portée par un seul endroit :
`TeamMatchStat::XG_TRAINING_EXCLUDED_PROVIDERS` (`['football-data-uk']`) et
`TeamMatchStat::trainingXg()`. `oracle:train-model` et
`oracle:export-xg-dataset` lisent le xG par cette méthode.

### Une source de xG par valeur, par compétition et par saison

Chaque valeur xG stockée porte sa propre source : colonne
`team_match_stats.xg_provider`. La provenance de la ligne (`provider`) peut
changer quand un autre import complète des champs vides ; `xg_provider`, lui,
n'est écrit qu'avec le xG et ne change plus ensuite.

La source xG est choisie **par compétition et par saison**, pas pour tout
l'entraînement : `TeamMatchStat::trainingXgProvidersByScope()` retient, pour
chaque couple compétition + saison, le fournisseur autorisé le plus fréquent de
ce couple. Une source licenciée qui ne couvre qu'une ligue garde donc son xG,
même si une autre source est majoritaire dans les autres ligues.

À l'intérieur d'un couple compétition + saison, une seule source est retenue :
les valeurs des autres fournisseurs sortent à `null`, et la commande affiche
l'avertissement « xG de plusieurs sources pour PL|2025-2026 : … retenu, écarté :
… ». L'export écrit la source retenue de chaque match dans `home_xg_provider` /
`away_xg_provider` pour que le backtest le vérifie.

Limite connue : deux ligues peuvent désormais utiliser deux mesures xG
différentes, qui n'ont pas forcément la même échelle. La comparaison entre
ligues doit en tenir compte ; la règle empêche seulement un mélange à
l'intérieur d'une même compétition et saison.

Le modèle actuellement servi n'applique aucun xG : le poids effectif est de 0
(`XG_ADJUSTMENT_WEIGHT_DEFAULT = 0.0`, variable `XG_ADJUSTMENT_WEIGHT` non
définie) et les prédictions répondent `xg_not_applied:xg_adjustment_disabled`.
Son historique xG interne est donc sans effet sur les probabilités publiées. Un
réentraînement reconstruit cet historique sans `football-data-uk`, sous réserve
de la validation stricte avant promotion.

## Ce que l'audit a confirmé sur le xG

- Le xG de la base provient de deux sources mesurées uniquement :
  `football-data-uk` (colonnes `HxG`/`AxG` du fichier CSV, 3 414 lignes, dont
  **0 utilisable pour l'entraînement** après cette décision) et
  `statsbomb` (somme de `shot.statsbomb_xg`, 760 lignes).
- Aucune colonne n'est déduite d'une autre : `FootballDataUkConnector::teamStats()`
  ignore une colonne absente.
- La Championship n'a **aucun xG avant 2026-27** : les fichiers
  football-data.co.uk de 2025-26 ne contiennent pas `HxG`/`AxG`, et 11footy
  n'expose pas de xG par tir pour cette saison dans l'archive importée.

## Sources manquantes pour la Championship 2025-26

Aucune source déjà branchée ne couvre cette saison en xG. Les options
identifiées, à valider avant tout import (licence non certaine pour certaines) :

1. Understat (xG par match depuis 2014-15, accès non documenté publiquement) :
   licence et conditions d'utilisation à vérifier avant usage.
2. FBref / Opta (xG par match depuis 2017-18) : conditions de réutilisation
   restrictives, import à éviter sans accord écrit.
3. StatsBomb open-data ne publie que la Premier League 2015-16 : inutilisable
   pour la Championship.

Tant qu'aucune de ces sources n'est acquise avec une licence vérifiée, le poids
xG de la Championship 2025-26 doit rester à zéro.

## Commandes

```bash
# Couverture par championnat et par saison (lecture seule)
docker compose exec -T web php artisan oracle:data-coverage

# Comparaison xG, avec ou sans rapprochement vérifié des identités
cd ai-service
./venv/Scripts/python.exe -m scripts.backtest_championship_xg \
  --aliases scripts/championship-team-aliases.json \
  --output data/championship-xg-backtest.json
```
