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

## Audit live et BTTS (22/12/2026)

### Scores en direct

- ESPN est activé pour les championnats configurés. Les slugs peuvent être
  vérifiés en ligne de service dans `EspnLiveScoresService::leagues()`.
- Le statut ESPN est désormais persisté en base (`LIVE`, `PAUSED`,
  `FINISHED`) avec les scores correspondants. L'API live combine ESPN et
  SportScore et rafraîchit l'affichage toutes les 30 secondes.
- Le repli ESPN clôture les matchs ouverts hors sources principales ; les
  matchs déjà terminés par la source principale ne sont pas écrasés.
- Un match de coupe qui ne possède pas de slug ESPN vérifié n'est pas
  déclaré live par ESPN. Aucun mapping supposé n'est inventé.

### Marché BTTS

- Seule la sélection **Les deux équipes marquent** reste publiable.
- « Les deux équipes ne marquent pas » / BTTS Non est retiré du moteur,
  de la revue, des cotes exploitées, des combinés, des affichages, des
  replays de marchés et des nouveaux coupons.
- BTTS Oui reste au même niveau que le 1N2, les totaux, les buts par équipe
  et la double chance dans l'alternance des marchés principaux.
- Les anciens historiques BTTS Non peuvent rester visibles comme données
  historiques ou traces, mais ils ne produisent plus de nouvelle sélection.

### Validation

- Tests Python ciblés du moteur de marchés : 50 tests réussis.
- Vérification ciblée BTTS de la matrice, du catalogue et des sélections :
  les suites Python BTTS passent.
- Syntaxe PHP vérifiée sur les fichiers live-score et BTTS modifiés.
- Le runner PHP du conteneur Docker ne contient pas les dépendances
  `phpunit/phpunit` de développement ; le PHPUnit global disponible sur la
  machine locale est trop ancien pour PHP 8.2 (`each()` retiré). Ces limites
  ont empêché l'exécution locale de la suite PHPUnit complète.

## Évaluations 1N2 récentes (22/12/2026)

### Cotes pré-match et pipeline complet

- Le benchmark walk-forward porte sur 6 000 matchs, dont 575 avec une cote
  1N2 pré-match complète (28/10–21/12/2026). Il choisit les poids sur 165
  cotes de validation et réserve 410 cotes (02–21/12) au holdout.
- Marché seul : log loss 0,9761 ; production actuelle : 0,9857
  (Δ −0,0096, p = 0,1435). Le gain n'est pas significatif : **aucun poids
  n'est modifié**. La validation sélectionne le marché seul, mais le holdout
  ne justifie pas son activation.
- Le jeu coté ne contient aucun xG ; la calibration Platt optionnelle était
  inactive. Les matchs d'une même journée sont prédits avant mise à jour des
  résultats, Elo ou forme. La référence suit le poids PD à 100 % effectivement
  servi et les poids standards 25 % / 60 %.
- Rapport : `docs/backtests/prematch-full-pipeline-2026-12-22.md`.

### Challenger penaltyblog

- Comparaison structurelle hors marché sur 29 131 résultats anglais. Sur le
  holdout (2 874 matchs couverts), Bivariate Poisson obtient 1,052241 contre
  1,052230 pour la référence (Δ +0,000011, p = 0,98369) : **non retenu**.
- Le jeu ne contenant pas de cotes historiques, ce résultat ne mesure pas
  l'effet du marché; `penaltyblog` n'est pas une dépendance de production.
- Script : `ai-service/scripts/backtest_penaltyblog.py` ; rapport :
  `docs/backtests/penaltyblog-challenger.md`.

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

### Cotes des quatre championnats (déc. 2026)

Les matchs à venir de League One, League Two, Serie B et Ligue 2 n'avaient
presque aucune cote : un seul match (Crewe – Salford) en avait. Trois causes :
- les clés de sport `soccer_england_league1`, `soccer_england_league2`,
  `soccer_italy_serie_b` et `soccer_france_ligue_two` manquaient dans
  `config/services.php` (`the_odds_api.sports`) ; l'import ne demandait donc
  jamais ces quatre championnats ;
- `fixtures.csv` de Football-Data.co.uk ne couvre que quelques jours à
  l'avance pour `E2`/`E3` et ne publie ni `I2` ni `F2` ;
- la tâche `oracle:sync-odds` (lundi 08:00) ne relançait pas la génération
  des pronostics après le relevé, donc les prédictions déjà officielles
  gardaient des cotes manquantes.

Corrections : les quatre clés de sport sont ajoutées dans
`config/services.php`, avec une table d'alias d'équipes par ligue
(`the_odds_api.team_aliases`) pour les noms internes abrégés face aux noms
complets de The Odds API (ex. `Burton Albion` → `Burton`, `Stade de Reims`
→ `Reims`). La tâche planifiée `oracle:sync-odds` enchaîne maintenant
`oracle:generate-predictions`. La cadence reste hebdomadaire
(plan gratuit : 500 crédits/mois, un passage complet coûte jusqu'à 91 crédits).
Pour un relevé ciblé sans toucher aux autres ligues :
`php artisan oracle:sync-odds --sport=soccer_england_league1
--sport=soccer_england_league2 --sport=soccer_italy_serie_b
--sport=soccer_france_ligue_two`. Le test
`TheOddsApiSyncTest::test_added_leagues_have_their_odds_api_sport_key` et
`test_league_one_and_ligue_two_events_store_real_odds` vérifient les clés et
l'enregistrement des cotes. Une synchronisation réelle ciblée le 16/12/2026 a
reçu 35 événements et en a rapproché 33 (EL1 12 matchs avec cotes, EL2 11,
SB 10 ; FL2 n'a aucun événement pendant la trêve). Un match EL2
(Colchester – Fleetwood) reste sans cote : TheSportsDB le place le 19/12
12:30 UTC et The Odds API le 20/12 13:00 UTC, au-delà de la fenêtre de
rapprochement de ±24 h. La génération des pronostics suivante a retiré
`market_odds_incomplete` pour ces 33 matchs.

### Verdict des combinés « résultat + buts » (déc. 2026)

La fiche match affichait « Verdict non disponible » pour un pronostic publié
sur `result_total_combo` (famille `combos`), par exemple Zaragoza 0–3
FC Barcelone avec la sélection `away_win_over_1_5` :
`PredictionSettlementService::selectionOutcome()` ne traitait pas ce marché et
renvoyait `null`, donc aucune évaluation `published` n'était créée. Le
libellé affiché restait aussi la clé anglaise de secours
(« Away win over 1 5 ») car `MarketNormalizationService` n'avait pas de règle
pour ces combinés.

Corrections :
- `selectionOutcome()` règle `combos`, `result_total_combo` et
  `result_btts_combo` avec `comboHit()` (même règle que la calibration des
  combinés) et pose « Score final x-y » comme résultat réel ; une sélection
  inconnue reste sans verdict ;
- `MarketNormalizationService::getSelectionLabel()` produit les libellés
  français (« Victoire FC Barcelone + plus de 1,5 but », « Victoire X + les
  deux marquent ») et `getMarketDisplayName()` nomme les trois marchés.

Les tests `MarketSettlementTest::test_result_total_combo_published_selection_settles_from_the_score`
et `MarketNormalizationTest::test_formats_french_labels_for_result_and_goals_combos`
couvrent ces règles.

### Montante : coupon quotidien, verdicts et apprentissage (déc. 2026)

La page `/montante` construisait son coupon à chaque visite, sans commande
planifiée, et son bassin de jambes ignorait le filtre de validation des
combinés de la page principale : elle pouvait proposer un match dont le
pronostic avait été refusé par la revue, et des marchés différents du
pronostic publié affiché sur l'accueil. Les coupons n'étaient réglés que par
une tâche quotidienne à 00:30, et leurs résultats ne servaient à aucune
correction des propositions suivantes.

Corrections :
- `ParlayService::bookmakerCandidatesForDate()` exige maintenant une
  prédiction validée (`requireValidatedInitialPick = true`), comme les
  combinés de la page principale ;
- `MontanteProposalService` ne retient que les jambes qui sont exactement
  le pronostic publié du match (même marché, même sélection, même ligne)
  (voir « Filtres de fiabilité Montante » ci-dessous) et reprend sa
  probabilité publiée. Le facteur appris par famille est appliqué APRÈS cette
  reprise : la probabilité publiée n'écrase plus l'apprentissage ;
- `oracle:montante-propose` est planifiée toutes les heures de 06:00 à 22:00
  (Africa/Douala). La première proposition de la date est enregistrée comme
  coupon du jour (`montante_tickets.is_daily`) : elle reste affichée toute la
  journée même sans visite ni nouvelles cotes, et les régénérations
  manuelles restent des variantes mesurées ;
- `oracle:montante-performance` passe de quotidienne à toutes les 10 minutes
  (comme `oracle:settle-parlays`) : la page « Résultats des coupons » dit
  pour chaque coupon s'il a gagné, perdu ou est remboursé, avec le verdict de
  chaque sélection, et la commande affiche le même historique ;
- apprentissage : les jambes des coupons terminés sont agrégées par famille
  de marché (`MontanteTicketService::legCalibration()`). L'écart entre taux
  réel et probabilité annoncée donne un facteur borné (0,80–1,25, prior 20,
  échantillon minimal 15 jambes), appliqué aux propositions suivantes par
  `applyCalibration()`. Le tableau « Apprentissage par famille de marché » de
  la page montre l'échantillon, le taux réel, la probabilité annoncée et le
  facteur. Le modèle global continue son entraînement nocturne
  (`oracle:train-model`, 23:55).

Plancher de cote (déc. 2026) : la cote totale minimale est de 2,00 pour tous
les paliers (`strict` 2,02 ; `elargi` 2,00 ; `repli` 2,00). Un coupon du jour
enregistré sous l'ancienne règle avec une cote inférieure à 2,00 est ignoré et
remplacé par une nouvelle proposition valide (`dailyFor()` filtre le plancher,
`record()` démarque l'ancien coupon quotidien).

#### Filtres de fiabilité Montante (20/12/2026)

Chaque jambe doit maintenant réunir trois conditions dans
`MontanteProposalService::onlyPublishedPicks()` et `eligibleLegs()` :
- **pick publié** : même marché, même sélection et même ligne que le pronostic
  officiel affiché sur l'accueil. Le repli hors pronostic publié est supprimé :
  sans deux jambes conformes, aucun coupon n'est proposé ;
- **confiance** : `review_decision` = `VALIDATED` (ou `VALIDATED_LOCAL`) et
  `review_confidence` = `high`. Une alternative non validée est écartée ;
- **calibration** : le marché publié doit avoir au moins 15 résultats réglés
  dans `MarketCalibrationService::stats()` (marchés normalisés : `1x2`,
  `double_chance`, `total_goals`, `team_total_goals` sont calibrés ; `btts`,
  handicap asiatique et marchés sans échantillon sont écartés).

`dailyFor()` vérifie aussi ces marqueurs (`isReliableTicket()`) : un ancien
coupon du jour enregistré avant les filtres n'est plus servi et une nouvelle
proposition conforme le remplace.

Effet mesuré le 20/12/2026 (proposition avant/après, script sur la base
réelle) :
- 20/12 : 20 jambes publiées (12 `total_goals` + 8 `1x2`), toutes validées et
  calibrées ; paliers inchangés (0 strict, 7 élargi, 8 repli), coupon 2 jambes
  à cote 2,80 et probabilité 39,1 % (inchangé) ; l'ancien coupon quotidien
  #10 (deux handicaps asiatiques non calibrés, cote 3,44) a été remplacé par
  le coupon #12 conforme (cote 2,80) ;
- 21/12 : avant, 0 jambe publiée et un coupon hors pronostic publié (cote
  2,95, 44,0 %) ; après, aucun coupon (0 jambe conforme) ;
- historique : sur les 12 coupons et 25 jambes enregistrés, 5 jambes
  (handicap asiatique) portaient un marché non calibré, réparties sur 4
  coupons ; 8 coupons sur 12 n'utilisaient que des marchés calibrés.

Migration : `2026_12_16_000001_add_is_daily_to_montante_tickets_table`.
Tests : `tests/Feature/MontanteTicketTest.php` (coupon du jour, verdicts,
facteur appris, commande qui ne remplace pas le coupon du jour, plancher de
cote, rejet des jambes non publiées/non validées/non calibrées, ancien coupon
sans marqueurs ignoré).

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
- un statut live encore bloqué (`ET`, `P`, `2H`…) plus de 5 h après le coup
  d'envoi est classé `FINISHED` : TheSportsDB laisse parfois `ET`/`P` sans
  jamais publier `AET`/`PEN`/`FT` (vérifié le 18/12/2026 sur
  Andorra–Tenerife et Cadiz–Sporting Gijón, confirmés terminés par ESPN) ;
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
BZZOIRO_API_KEY=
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

Si `/leagues` renvoie un catalogue vide (plan gratuit sans accès aux saisons)
ou seulement des erreurs de plan, le fournisseur est mis en pause
(`API_FOOTBALL_EMPTY_CATALOG_PAUSE_HOURS`, 24 h par défaut) : les tâches
planifiées sautent leurs passages, aucune requête n’est envoyée pendant la
pause et une alerte `provider.api-football.plan-restricted` est levée. Elle
est affichée dans Réglages → Centre de diagnostic. `--refresh-catalogue`
permet de retenter manuellement et de lever la pause si le catalogue revient.

## Scores en direct gratuits (ESPN + SportScore)

L’endpoint `/api/matches/live` (interrogé par la page Matchs toutes les 30 s)
complète les scores de football-data.org avec deux sources gratuites sans clé :

- **ESPN scoreboard** (`app/Services/FootballData/EspnLiveScoresService.php`) :
  un scoreboard par compétition et par journée, demandé en parallèle et mis en
  cache 30 s par couple compétition/journée. Couvre les grands championnats
  (PL, ELC, EL1, EL2, PD, PD2, SA, SB, BL1, BL2, FL1, FL2, Eredivisie, Primeira
  Liga, Pro League, Süper Lig, Grèce) et les coupes (CL, EL, UECL, TDP, CDF,
  CDR, CI, DFBP, FAC, EFLC). Seules les compétitions qui ont des matchs
  aujourd’hui ou proches de l’heure actuelle sont interrogées. Les alias
  ESPN sont fusionnés avec ceux des coupes et complétés dans
  `services.espn_live.aliases`.
- **SportScore** (`app/Services/FootballData/SportScoreService.php`) : flux
  public (`https://sportscore.com/api/widget/matches/?sport=football&limit=50&src=pronoia`),
  cache 30 s, utilisé en repli quand ESPN n’a pas de score pour la rencontre.

Règles communes :

- Rapprochement : noms d’équipes normalisés (accents, casse, suffixes de club,
  formes abrégées) et écart d’horaire maximal de 6 h. Un résultat déjà
  `FINISHED` avec score officiel n’est jamais écrasé.
- Une panne ou un quota d’une source ne bloque pas la page : l’autre source et
  les scores locaux restent affichés.
- Attribution affichée sur la page Matchs : « Scores en direct : ESPN ·
  Powered by SportScore » avec lien `https://sportscore.com/`.
- Variables ESPN : `ESPN_LIVE_ENABLED`, `ESPN_LIVE_BASE_URL`,
  `ESPN_LIVE_CACHE_SECONDS`, `ESPN_LIVE_TIMEOUT`, `ESPN_LIVE_CACHE_KEY`.
- Variables SportScore : `SPORTSCORE_ENABLED`, `SPORTSCORE_BASE_URL`,
  `SPORTSCORE_LIMIT`, `SPORTSCORE_TIMEOUT`, `SPORTSCORE_SRC`.
- Limite connue de SportScore : l’endpoint public renvoie au plus 50 matchs
  récents par appel, sans filtre de date ni pagination. ESPN comble ce manque
  pour les grands championnats ; football-data.org reste la source principale.
- Tests : `tests/Feature/EspnLiveScoresTest.php` et
  `tests/Feature/SportScoreLiveTest.php`.

## Commandes utiles

~~~text
oracle:sync-matches
oracle:sync-api-football
oracle:sync-api-football --live
oracle:sync-odds
oracle:sync-bzzoiro-odds
oracle:sync-live-scores
oracle:train-model
oracle:generate-predictions
oracle:football-data-competitions --refresh
oracle:evaluate-prediction-performance
oracle:generate-parlays
oracle:montante-propose
oracle:montante-performance
oracle:import-openfootball-world --league=championship-2026-27
oracle:sync-thesportsdb-kickoffs --league=ELC
~~~

oracle:football-data-competitions --refresh permet de vérifier le catalogue accessible avant d'activer la découverte internationale. La liste manuelle FOOTBALL_DATA_COMPETITIONS reste toujours le secours et les compétitions de clubs déjà configurées sont conservées.

## Mon coupon personnel (déc. 2026)

Un coupon construit à la main, en plus des combinés automatiques (qui ne sont
pas remplacés). Il vit entièrement dans le navigateur (localStorage), sans
compte utilisateur, sans nouvelle table SQL et sans API backend.

### Architecture et fichiers

- `routes/web.php` : `GET /coupon` → `CouponController@index`, nom `coupon.index`.
- `app/Http/Controllers/CouponController.php` : rend seulement la vue ; le
  contrôleur ne calcule ni ne stocke le coupon.
- `resources/views/coupon/index.blade.php` : page compacte « Mon coupon » avec
  compteur, cote cumulée, liste des sélections, suppression individuelle,
  bouton « Vider mon coupon » + modale de confirmation (Annuler / Confirmer la
  suppression), bouton « Ajouter d’autres pronostics » (retour au tableau de
  bord) et état vide (« Ton coupon est actuellement vide » + « Découvrir les
  pronostics »).
- `resources/js/coupon.js` : module JavaScript central, importé par
  `resources/js/app.js`. Toutes les pages passent par lui : boutons d’ajout,
  compteur de navigation, page `/coupon`. Exposé aussi sur
  `window.PronoCoupon` (utilisé par la modale d’analyse).
- `resources/views/components/add-to-coupon.blade.php` : bouton réutilisable
  « Ajouter au coupon » (données en attribut `data-coupon-item`).
- `resources/views/components/coupon-nav-link.blade.php` : lien de navigation
  avec compteur `data-coupon-count` (en-tête, tiroir mobile et barre latérale).
- `resources/views/layouts/app.blade.php` : compteur ajouté dans l’en-tête et
  les deux navigations.
- `resources/css/app.css` : styles du coupon (badge, bouton d’ajout, lignes
  compactes, modale de confirmation, toast, adaptation mobile).
- `app/Services/Odds/PublishedPickOddsResolver.php` : récupère la cote décimale
  bookmaker réellement enregistrée pour une sélection publiée (1N2, totaux,
  BTTS, double chance, handicap asiatique, buts par équipe, mi-temps). Sans
  relevé correspondant, renvoie `null` (jamais de cote inventée).
- Pages où l’ajout est disponible : tableau de bord (matchs du jour et
  « Les matchs à surveiller »), liste des matchs (`/matches`, mobile et
  bureau) et modale d’analyse (pronostic officiel). `MatchController` ajoute
  aussi `odds`, `odds_source` et `odds_updated_at` au pronostic publié ; le
  tableau de bord attache la cote bookmaker réelle aux sélections de catégorie
  quand elle existe.

### Stockage local

- Clé versionnée : `pronoia.coupon.v1`, structure
  `{ version: 1, updatedAt, items: [...] }`.
- Chaque sélection : `key` (`matchId|market|selection` canonique), `matchId`,
  `matchLabel`, `league`, `kickoff`, `market`, `selection`, `label`,
  `probability`, `odds`, `addedAt`. La clé normalise le marché et la sélection
  (minuscules, accents et séparateurs retirés, alias `1N2`/`Résultat 1X2` →
  `1x2`, `Double chance` → `double_chance`, préfixe `1x2:` retiré de la
  sélection) pour qu’un même pronostic ajouté depuis le tableau de bord, la
  liste des matchs ou la modale soit reconnu comme un doublon. Deux marchés
  différents d’un même match restent deux sélections distinctes.
- Lecture validée : JSON corrompu, structure inattendue ou champs manquants
  sont écartés sans erreur. Les anciennes formes (tableau direct ou
  `{ selections: [...] }`) sont migrées vers la version courante. Si
  localStorage est indisponible, un stockage en mémoire prend le relais.
- Le coupon survit aux changements de page, aux actualisations et à la
  fermeture/réouverture du navigateur. Plusieurs onglets se synchronisent par
  l’événement `storage` ; le compteur et la page se mettent à jour.
- Le coupon est indépendant des sessions de génération des combinés
  (`/coupon-builder`, `/parlays`).

### Règles affichées

- Probabilité = chance estimée (0–1), affichée en pourcentage, jamais comme
  une cote.
- Cote individuelle = cote décimale bookmaker (`@1,85`), ou badge « Cote
  indisponible ».
- Cote cumulée = produit exact des cotes individuelles (arrondi au centième),
  uniquement si TOUTES les sélections ont une cote exploitable (nombre fini
  strictement > 1). Si une seule cote manque ou est invalide (≤ 1, NaN,
  texte), le produit partiel n’est JAMAIS affiché : la page affiche « Cote
  cumulée indisponible : une ou plusieurs sélections n’ont pas de cote
  exploitable. » et indique combien de sélections ont une cote valide.
- Aucune probabilité combinée n’est calculée (sélections corrélées possibles,
  notamment deux marchés d’un même match).

### Actions et comportement

- Supprimer une sélection : ligne retirée immédiatement, compteur et cote
  cumulée recalculés, sauvegarde immédiate.
- Vider le coupon : modale de confirmation (Annuler / Confirmer la
  suppression), puis état vide.
- Ajouter d’autres pronostics : retour à la page principale ; les sélections
  déjà présentes sont conservées.
- Confirmation visuelle : toast discret et bouton qui passe à « Dans le
  coupon ✓ ».

### Tests exécutés

- `npm run test:coupon` (Node `node --test`, `tests/js/coupon.test.mjs`) :
  12 tests réussis — clé versionnée, ajout/doublon/deux marchés même match,
  plusieurs matchs, suppression individuelle, produit exact de la cote
  cumulée, cote manquante ou invalide, séparation probabilité/cote,
  persistance après réinitialisation, vidage, données corrompues, migration
  d’ancienne structure, synchronisation `storage` entre onglets.
- `php vendor/bin/phpunit tests/Feature/CouponPageTest.php tests/Feature/ExampleTest.php tests/Feature/CouponBuilderControllerTest.php` :
  28 tests, 132 assertions, OK — page `/coupon` et état vide, actions,
  compteur de navigation, boutons sur le tableau de bord et la liste des
  matchs, clé `odds` dans les données de modale, `/coupon-builder` et
  `/parlays` toujours fonctionnels.
- `npm run build` : build Vite réussi (CSS et JS incluent le module coupon).
- Correction latente au passage : `MarketCalibrationService::stats()`
  initialise `$totals = []` avant la boucle (sans évaluations `FINAL`, la
  variable était indéfinie et faisait échouer le tableau de bord neuf).

### Test navigateur réel (agent-browser, 17 déc. 2026)

Parcours exécuté dans Chrome sur l’application Docker (`http://127.0.0.1:8000`),
au bureau puis au format mobile 390 × 844 :

- Ajout depuis le tableau de bord (aujourd’hui et sélections par risque),
  depuis la liste des matchs (mobile et bureau) et depuis la modale d’analyse :
  compteur mis à jour partout, toast « Sélection ajoutée au coupon », bouton
  « Dans le coupon ✓ » désactivé, aucune navigation ni fermeture de modale
  parasites.
- Doublons entre pages : Tenerife ou nul ajouté au tableau de bord reste
  « Dans le coupon ✓ » sur la liste des matchs ; Cadiz et Granada ajoutés
  depuis la liste et une modale ont produit une clé unique chacun.
- Cote cumulée : deux sélections à cote réelle (`@1,33` et `@2,10`) →
  `x2,79` ; avec une sélection sans cote → « Cote cumulée indisponible : une
  ou plusieurs sélections n’ont pas de cote exploitable. » et « 1 sélection
  sur 2 dispose d’une cote valide. » (aucun produit partiel affiché).
- Suppression d’une ligne (cote et compteur recalculés), « Vider mon coupon »
  avec Annuler (rien ne bouge) puis Confirmer (état vide, compteur 0,
  `items: []`), persistance après actualisation, « Ajouter d’autres
  pronostics » (retour à l’accueil, sélections conservées), synchronisation
  entre deux onglets (suppression dans l’un → compteur et bouton mis à jour
  dans l’autre).
- Mobile : tiroir de navigation avec « Mon coupon 3 », page `/coupon` sans
  débordement horizontal (`scrollWidth = 390`), modale dans l’écran, boutons
  de confirmation accessibles.
- Aucune erreur JavaScript relevée pendant le parcours.

### Corrections trouvées pendant le test navigateur

- **Build frontend figé dans le conteneur** : `docker-compose.yml` ne montait
  pas `public/build`, donc l’image servait un JS/CSS sans le module coupon
  (`window.PronoCoupon` absent, clics sans effet). Ajout du montage
  `./public/build:/var/www/html/public/build` sur le service `web` ; après
  `npm run build` sur l’hôte, le nouveau manifeste est servi immédiatement.
- **Clés différentes selon la page** : le tableau de bord envoyait le libellé
  du marché (`Double chance`, `Résultat 1X2`) et les autres pages
  l’identifiant brut (`double_chance`, `1N2`), ce qui permettait le même
  pronostic en double et empêchait le bouton « Dans le coupon ✓ » de
  reconnaître un ajout fait ailleurs. Le tableau de bord transmet désormais
  le marché et la sélection bruts (`market_key`, `selection_key`) et
  `coupon.js` normalise la clé ; l’ancienne clé `1x2:home` est ramenée à
  `home` pour migrer les sélections déjà enregistrées.

### Points restants

- Certains marchés n’ont aucun relevé bookmaker dans la base (ex. double
  chance de certains matchs de coupe) : leur sélection s’ajoute avec « Cote
  indisponible », et la cote cumulée reste indisponible tant que ce prix
  manque.

## Couverture Conference League et Taça de Portugal (déc. 2026)

### Pourquoi aucune proposition Montante le 17/12/2026

- La base ne contenait aucun match de Conference League ni de Taça de
  Portugal : seulement 5 matchs (Copa del Rey, League Two) sur la journée.
- `API_FOOTBALL_KEY` est sur le plan gratuit : toutes les requêtes de saison
  courante sont refusées (`Free plans do not have access to this season, try
  from 2022 to 2024`). Le catalogue API-Football est donc vide.
- `football-data.org` (abonnement gratuit) n’expose ni la Conference League
  ni la Taça de Portugal.
- The Odds API expose bien `soccer_uefa_europa_conference_league` (18 matchs
  le 17/12), mais la clé de sport n’était pas dans `config/services.php`,
  donc aucun match de Conference League n’était créé ni coté.
- TheSportsDB ne publie qu’un seul des deux matchs de Taça de Portugal du
  jour ; The Odds API ne couvre pas cette coupe.

Sans cotes bookmaker récentes pour au moins deux matchs distincts, la
Montante refusait à juste titre d’inventer un prix.

### Ce qui est branché

- **Conference League (UECL)** : clé de sport The Odds API
  `soccer_uefa_europa_conference_league` (`UECL`) et compétition
  `UEFA Conference League` dans `config/services.php`. Le sync crée les
  matchs manquants et stocke les cotes réelles (1N2, totaux, handicap,
  double chance, BTTS, mi-temps).
- **Taça de Portugal (TDP)** : nouveau connecteur
  `app/Services/Import/EspnCupConnector.php` (API scoreboard publique ESPN,
  sans clé, une requête par journée) et commande
  `app/Console/Commands/ImportEspnCupsCommand.php`
  (`oracle:import-espn-cups --cup=TDP`). Configuration dans
  `config/imports.php` (`espn_cups`, slug `por.taca.portugal`). Les alias
  ramènent les noms ESPN vers l’équipe interne qui possède l’historique
  (`Benfica` → `Sport Lisboa e Benfica`, `Tondela` → `CD Tondela`,
  `FC Porto` → `FC Porto`) pour éviter un doublon d’équipe sans passé.
- Source `espn` ajoutée aux listes de sources prédictibles
  (`GeneratePredictionsCommand`, `FootballDataService`, `ReplayInputs`).
- **Planification** (`routes/console.php`) :
  - `oracle:sync-odds --sport=soccer_uefa_europa_conference_league
    --targeted-event-markets --event-budget=18 --event-horizon-hours=24`
    chaque jour à 11:00 (Africa/Douala), puis régénération des pronostics.
    L’option `--basic` est retirée : les marchés par événement des
    pronostics publiés (double chance, buts par équipe, BTTS, mi-temps)
    sont demandés pour les matchs qui commencent dans les 24 h, un seul
    marché par événement (1 crédit), plafonnés à 18 événements. Coût
    maximal d’un passage : 3 crédits (`/odds`) + 18 = 21 crédits, au lieu
    de 40 crédits si les 5 marchés étaient demandés. `onexbet` et
    `marathonbet` sont ajoutés aux bookmakers (5 bookmakers = toujours 1
    région facturée) car pinnacle/bet365/unibet ne publient pas
    `double_chance` sur UECL.
  - `oracle:import-espn-cups --cup=TDP` chaque jour à 05:50, puis
    régénération des pronostics.

### Résultat réel du 17/12/2026

- Sync ciblé UECL : 18 matchs créés, 123 snapshots de cotes, 0 erreur.
- Import ESPN Taça : 2 matchs créés (Uniao Leiria vs FC Porto 19:00 UTC,
  Sport Lisboa e Benfica vs CD Tondela 20:45 UTC).
- `oracle:generate-predictions` : 18 pronostics publiés en Conference
  League (5 validés, les autres avec alternative ou données limitées selon
  les équipes connues du modèle) et 2 en Taça de Portugal.
- `oracle:montante-propose` : coupon #8 enregistré pour le 17/12, palier
  élargi — Ajax vs Getafe (Victoire Ajax, 1,45) et Panathinaikos vs
  Brighton & Hove Albion (Panathinaikos handicap +0,5, 1,99), cote totale
  2,89. Le palier strict n’était pas atteignable (probabilité minimale
  stricte non remplie), le palier élargi est signalé sur la page.
- Vérifié en HTTP : `/montante` affiche Ajax vs Getafe, `/` et
  `/matches?date_filter=today` affichent les matchs Conference League et
  Taça de Portugal.

### Tests

- `php vendor/bin/phpunit tests/Feature/EspnCupImportTest.php
  tests/Feature/TheOddsApiSyncTest.php tests/Feature/MontanteTicketTest.php` :
  19 tests, 97 assertions, OK (import ESPN simulé, alias d’équipes, date
  UTC, sync The Odds API, Montante).
- `php artisan schedule:list` : les deux nouvelles tâches sont planifiées
  (UECL 11:00, ESPN 05:50 Africa/Douala).

### Nettoyage des doublons d’équipes (17/12/2026)

- Vérification des 28 équipes créées par les imports UECL (The Odds API) et
  TDP (ESPN) : 3 seulement avaient une équipe existante avec de l’historique.
- Reliées à l’équipe existante qui a le plus de matchs terminés :
  - `FC Twente Enschede` (id 974) → `FC Twente '65` (id 548, 109 terminés)
  - `Sint Truiden` (id 977) → `Sint-Truidense VV` (id 530, 91 terminés)
  - `SC Braga` (id 990) → `Sporting Clube de Braga` (id 564, 108 terminés)
- Les matchs concernés pointent maintenant vers l’équipe existante, les alias
  sont conservés (`manual_dedupe`), les lignes dupliquées sont supprimées et
  les pronostics des matchs concernés ont été régénérés.
- Les 25 autres équipes créées n’avaient aucun équivalent existant (vérifié
  par nom normalisé et jetons communs) : elles restent telles quelles, aucune
  donnée n’est inventée. `Red Star Belgrade` n’est pas relié à `Red Star`
  (club français de Ligue 2). `FC Porto`, `Sport Lisboa e Benfica` et
  `CD Tondela` étaient déjà correctement reliés par les alias ESPN.
- Prévention : alias UECL ajoutés dans `config/services.php` et appliqués
  aussi lors de la création d’un match The Odds API.

### Doublons d’affiches (20/12/2026)

- Cause : `football-data-uk` nomme les clubs différemment des autres sources
  (`Feyenoord` / `Feyenoord Rotterdam`, `PSV` / `PSV Eindhoven`). Le résolveur
  d’équipes créait donc une seconde équipe, puis une seconde rencontre pour la
  même affiche. Le tableau de bord listait les deux.
- `FootballDataService::teamNamesAreEquivalent()` compare les mots distinctifs
  des deux noms. Un nom plus court désigne le même club quand tous ses mots
  figurent dans l’autre ; les suffixes de réserve (`II`, `Castilla`, `U21`…)
  écartent la fusion.
- `resolveTeam()` utilise cette règle, et `locateExistingMatch()` ajoute un
  repli par noms d’équipes (même compétition, coup d’envoi à ±6 h). L’ingestion
  garde alors les équipes, la compétition et l’`external_id` déjà enregistrés.
- `MultiSourceImporter::findExisting()` délègue à `locateExistingMatch()` : une
  seule règle d’identité de rencontre pour toutes les sources.
- `oracle:merge-duplicate-teams --similar-names` détecte les équipes créées
  pour une même affiche. `--dry-run` liste les paires avant toute écriture.
- Simulation du 20/12/2026 : 27 paires d’équipes, 430 rencontres en double
  (dont 5 affiches du 20/12 en Eredivisie et 2. Bundesliga).
- Tests : `tests/Unit/TeamNameMatchingTest.php` (noms équivalents et clubs
  distincts) et `test_a_second_source_with_short_team_names_does_not_create_a_second_fixture`
  dans `tests/Feature/MultiSourceImportTest.php`.
- `php vendor/bin/phpunit tests/Unit/TeamNameMatchingTest.php tests/Feature/MultiSourceImportTest.php` :
  13 tests, 69 assertions, OK.

### Verdicts Montante et stabilité des pronostics (20/12/2026)

- Les jambes Montante n’avaient pas de verdict pour les rencontres dont la
  source de calendrier (football-data-uk, TheSportsDB, openfootball) ne publie
  jamais le score final. Ces matchs restaient `SCHEDULED`, donc « En attente ».
- Nouvelle commande `oracle:sync-espn-results` : elle lit le scoreboard public
  ESPN et clôture ces rencontres (statut `FINISHED`, score, `last_synced_at`).
  Elle ne touche pas une rencontre déjà terminée. Délai ESPN porté à 30 s pour
  ce passage : un scoreboard dépasse 100 Ko et expirait à 8 s.
- Planifiée toutes les 15 minutes (`--days=2`), journal
  `storage/logs/oracle-espn-results.log`. Pour les rencontres concernées,
  `--dry-run` interroge quand même ESPN (appel réseau) et affiche les scores
  trouvés, sans rien écrire en base : ni match, ni règlement, ni cache
  (`CACHE_STORE=database`).
- `MontanteTicketService::legCalibration()` lit maintenant toutes les jambes
  dont le match est terminé, même sur un coupon encore en attente : une seule
  jambe réglée suffit à apprendre la famille de marché.
- Passage réel du 20/12/2026 : 80 rencontres clôturées avec le score ESPN.
  Coupons #11 (19/12, repli) et #12 (20/12, élargi) réglés gagnants ; les
  jambes réglées alimentent la table d’apprentissage.
- `oracle:generate-predictions` ne régénère plus un pronostic déjà publié
  (sélection choisie, non en abstention) sans changement réel des données.
  La fraîcheur des données changeait l’empreinte à chaque passage et la page
  Matchs affichait un autre pronostic quelques minutes plus tard. Depuis le
  21/12/2026, la commande compare une empreinte stable des données envoyées au
  moteur : cotes, absences, forme, classement, repos, effectif. La fraîcheur
  (`quality_score`, heures écoulées) est exclue. Une donnée nouvelle déclenche
  une régénération ; `--force` ou `--match=ID` forcent une régénération ; un
  pronostic en abstention reste régénérable.
- Trace des régénérations : table `prediction_regenerations` (modèle
  `PredictionRegeneration`). Chaque ligne garde l’ancienne et la nouvelle
  empreinte, l’ancien et le nouveau pronostic, les champs qui ont changé et la
  raison (`baseline`, `data_changed`, `forced`, `match_requested`). Un
  pronostic publié avant cette table reçoit une ligne `baseline` sans être
  régénéré.
- Tests : `tests/Feature/SyncEspnResultsCommandTest.php`,
  `tests/Feature/PredictionStabilityTest.php`, et
  `test_a_pending_ticket_leg_on_a_finished_match_counts_for_learning`.
- `php vendor/bin/phpunit tests/Feature/PredictionStabilityTest.php` :
  3 tests, 30 assertions, OK.

### Collecte des scores et doublons restants (21/12/2026)

- Diagnostic football-data.org : le fournisseur est joignable (HTTP 200 depuis
  l’hôte et depuis le conteneur `web`, `oracle:check-providers` OK, et
  `oracle:sync-live-scores` relit 19 matchs). Les échecs du 20/12 dans
  `laravel.log` sont des incidents réseau passagers : `cURL error 28`
  (timeout) puis `cURL error 6` (DNS introuvable). L’alerte
  `provider.football-data.org.live_stale` a été résolue le 20/12 à 23:55.
  La compétition `EL` reste hors de l’abonnement (TIER_TWO) : elle n’est
  jamais renvoyée par `/matches`.
- Repli par compétition : nouveau service `EspnResultSyncService`, partagé par
  `oracle:sync-espn-results` et `oracle:sync-live-scores`. Les compétitions
  réellement couvertes par football-data.org (configurées et présentes dans
  l’abonnement) gardent la source principale ; toutes les autres compétitions
  mappées dans `services.espn_live.leagues` passent par ESPN. Si
  football-data.org échoue, ESPN couvre toutes les compétitions mappées.
  L’alerte reste un avertissement quand le repli fonctionne, et devient
  critique seulement si les deux sources échouent.
- Centre de diagnostic : nouveau bloc « Source des derniers scores par
  compétition » (table `score_source_statuses`, service
  `ScoreSourceStatusService`). Chaque compétition suivie affiche la source
  principale, la dernière source ayant fourni un score (`football-data.org` ou
  `ESPN`, avec le nombre de matchs et l’heure Africa/Douala) et l’état du
  repli ESPN (actif avec sa raison, inactif quand la source principale
  couvre la compétition, ou non configuré). `oracle:sync-live-scores`
  enregistre l’état de couverture après chaque passage ; `FootballDataService`
  et `EspnResultSyncService` enregistrent la source des scores écrits.
- Reprise initiale : la migration `2026_12_21_000003_backfill_score_source_statuses`
  appelle `ScoreSourceStatusService::backfillFromFinishedMatches()`. Elle
  renseigne la source, la date et le nombre de matchs du dernier match terminé
  ayant une source de score connue (`football-data.org`, `football-data-uk`,
  `openfootball-world`, `openligadb`, `thesportsdb`, `api-football`, `ESPN`,
  `statsbomb`, `11footy`). Elle ne remplace jamais une source déjà enregistrée
  et laisse vide une source inconnue (par exemple `the-odds-api`). Pour une
  compétition qui a des matchs terminés mais aucune source fiable, le Centre
  de diagnostic affiche « Dernier score : source inconnue » au lieu de
  « aucun depuis la mise en place ».
- Tests : `tests/Feature/ScoreSourceDiagnosticTest.php` et assertions ajoutées
  dans `SyncLiveScoresFallbackTest` (reprise initiale, source inconnue laissée
  vide, source existante conservée). `php vendor/bin/phpunit
  tests/Feature/ScoreSourceDiagnosticTest.php
  tests/Feature/SyncLiveScoresFallbackTest.php` : 5 tests, 51 assertions, OK.
- Doublons restants fusionnés : 11 équipes (47 rencontres, 318 prédictions
  déplacées), listées dans `RESIDUAL_TEAM_MAP` de
  `oracle:merge-duplicate-teams`. Exemples : Nijmegen et NEC Nijmegen → NEC,
  For Sittard → Fortuna Sittard, Sp Lisbon et Sporting CP → Sporting Clube de
  Portugal, Sp Braga et Sporting Braga → Sporting Clube de Braga, SL Benfica →
  Sport Lisboa e Benfica, GD Estoril → GD Estoril Praia, Vitesse → SBV
  Vitesse, Hertha BSC → Hertha Berlin. Après fusion : 984 équipes (au lieu de
  995), zéro rencontre en double depuis le 01/12/2026, et un nouveau
  `--dry-run` ne propose plus aucune fusion.
- Tests : `tests/Feature/SyncLiveScoresFallbackTest.php` (repli quand
  football-data.org échoue, repli pour une compétition hors football-data.org)
  et `tests/Feature/SyncEspnResultsCommandTest.php`.
  `SyncEspnResultsCommandTest` inclut un test `--dry-run` : ESPN est appelé,
  mais aucun match, règlement ou cache n'est écrit.
  `php vendor/bin/phpunit tests/Feature/SyncEspnResultsCommandTest.php
  tests/Feature/SyncLiveScoresFallbackTest.php` : 5 tests, 28 assertions, OK.

### Doublons restants et alias d’équipes (21/12/2026)

- Pro League (`OF-BE1`) : 11 équipes abrégées de football-data-uk (saison
  2026-2027) dupliquaient les clubs openfootball / football-data.org :
  Club Brugge → Club Brugge KV, Standard → Standard Liège, St Truiden →
  Sint-Truidense VV, Westerlo → KVC Westerlo, St. Gilloise → Union
  Saint-Gilloise, Gent → KAA Gent, Charleroi → Sporting Charleroi, Waregem →
  SV Zulte Waregem, Genk → KRC Genk, Anderlecht → RSC Anderlecht, Antwerp →
  Royal Antwerp FC.
- Coupes (`CDR`, `CI`) : 32 équipes créées par les imports openfootball /
  the-odds-api face à des clubs déjà suivis en championnat (AD Ceuta FC,
  SD Eibar, Sporting Gijón, Real Sociedad, CD Alavés, Real Valladolid, Real
  Zaragoza, Racing Santander, SD Huesca, RC Celta, UD Almería, Real Oviedo,
  RCD Mallorca, Carrarese, Mantova, Padova, Reggiana, Bari, Hellas Verona,
  Spezia, Bologna FC, Lazio Roma, CD Leonesa, Granada CF, Delfino Pescara,
  Ascoli, Vicenza, Benevento, et les libellés `[awarded]` de Granada,
  Brescia, Spezia et Monopoli). Les clubs distincts (Ceuta 6 de Junio,
  CD Ibiza, UD Ibiza, UD Logroñés, SD Logroñés, Xerez CD, Xerez DFC,
  Chievo Verona) restent séparés ; `Trapani Calcio [awarded]` n’a pas
  d’autre équipe Trapani à rejoindre.
- Fusion réelle via `oracle:merge-duplicate-teams` : 43 équipes absorbées,
  154 statistiques d’équipe et 43 alias déplacés, 0 rencontre fusionnée
  (aucune affiche en double), 0 prédiction déplacée. Base : 941 équipes,
  1 279 alias. Un nouveau `--dry-run` ne propose plus aucune fusion.
- Alias d’équipes : 1 279 alias, 0 orphelin, 0 collision de nom normalisé
  entre équipes, 125 alias `auto_resolver_normalized` non validés (variantes
  normalisées sans conflit). Un seul recoupement de libellé : l’alias
  `Strasbourg` (the-odds-api) pointe vers RC Strasbourg Alsace, alors que
  l’équipe amateur Strasbourg Koenigshoffen (#1003) a `short_name`
  « Strasbourg ». 8 alias malformés contiennent une heure de coup d’envoi
  (ex. `"20:00 Manchester United"`, `"16:30 Nottingham Forest"`), dont 7 non
  validés et 1 validé (`12:30 Milton Keynes Dons`) ; ils n’ont pas été
  supprimés.
- Nettoyage des alias (21/12/2026) : les 7 alias non validés avec une heure
  de coup d’envoi ont été supprimés (`19:45 Wycombe Wanderers`,
  `20:00 Manchester United`, `20:00 Brighton & Hove Albion`,
  `16:30 Manchester United`, `19:30 Nottingham Forest`,
  `17:15 Brighton & Hove Albion`, `16:30 Nottingham Forest`). L’alias validé
  `12:30 Milton Keynes Dons` est renommé `Milton Keynes Dons` et son doublon
  non validé est retiré. Le `short_name` de Strasbourg Koenigshoffen (#1003)
  devient `Strasbourg Koenigshoffen` : il ne recoupe plus l’alias
  `Strasbourg` de RC Strasbourg Alsace. Base : 1 271 alias, aucun alias avec
  une heure de coup d’envoi.
- Prévention (21/12/2026) : le modèle `TeamAlias` retire maintenant toute
  heure de coup d’envoi (`12:30`, `20h45`) avant l’écriture, quel que soit le
  code qui crée l’alias (import, résolution automatique, The Odds API, saisie
  manuelle). Un alias qui n’est qu’une heure n’est pas enregistré, et le
  formulaire d’ajout d’alias refuse ce cas avec un message. Test :
  `php vendor/bin/phpunit tests/Feature/TeamAliasKickoffGuardsTest.php`.
  Le nettoyage ne sera donc plus à refaire.
- Imports (21/12/2026) : l’heure est aussi retirée en amont, avant la
  recherche d’équipe. `FootballDataService::resolveTeam()` et
  `findKnownTeam()` nettoient le nom fournisseur, et
  `TheOddsApiService::rememberAlias()` nettoie le nom externe. Un import qui
  reçoit `12:30 Milton Keynes Dons` retrouve donc l’équipe et l’alias
  `Milton Keynes Dons` au lieu de créer une équipe ou un alias avec l’heure.
  Test ajouté : `test_import_resolution_creates_no_team_nor_alias_with_a_kickoff_time`.

### Constructeur de coupon : fin des erreurs 500 (21/12/2026)

- Cause : les jours chargés, `CouponBuilderController::findBestCoupon()`
  dépassait les 30 s de PHP-FPM (`Maximum execution time of 30 seconds
  exceeded` dans `laravel.log` les 18/12 à 23:34 et 20/12 vers 12:04). Le tri
  `usort` et le hachage SHA-256 étaient recalculés pour chaque transition.
- Correction : options préconverties, dédoublonnage par clé de sélections,
  insertion triée dans un faisceau de 8, masque entier des groupes de
  marchés, et élagage par bornes de suffisance (cote restante possible).
- Mesure sur un pire cas simulé de 20 matchs × 16 options (cible 30, 10
  matchs) : environ 9,8 s au lieu de plus de 30 s. Un jour réel à 12 matchs ×
  16 options prend environ 0,9 s.
- Test : `test_a_busy_day_with_many_matches_returns_a_valid_coupon` dans
  `tests/Feature/CouponBuilderControllerTest.php`.

### Limites

- La Taça de Portugal n’a pas de cotes bookmaker dans The Odds API
  (vérifié le 17/12/2026 : seule `soccer_portugal_primeira_liga` existe
  pour le Portugal ; API-Football gratuit ne couvre pas la saison
  courante) : les pronostics sont générés et affichés, mais ces matchs
  n’entrent pas dans la Montante (qui exige des cotes bookmaker
  récentes) ni dans les combinés à cote réelle. Aucun critère de qualité
  n’est assoupli et aucune cote n’est inventée.
- L’interface l’indique clairement via le composant
  `resources/views/components/no-odds-note.blade.php` sur la Montante
  (en-tête et état sans coupon), la page Créer un coupon (en-tête et
  résultat), la section « Propositions de combinés » du tableau de bord
  et la page Combinés.
- Les clubs absents de l’historique du modèle (ex. Uniao Leiria, plusieurs
  clubs de Conference League) produisent des pronostics à données limitées
  ou non validés, avec alternative. Le modèle ne fabrique pas d’historique.
- Le plan gratuit API-Football reste inutilisable pour les saisons
  courantes ; il ne faut pas compter sur lui sans changement d’abonnement.
  Le catalogue vide est maintenant détecté : le fournisseur est mis en pause
  24 h au lieu de rappeler `/leagues` toutes les 30 minutes, et l’alerte
  compréhensible est visible dans Réglages → Centre de diagnostic. La pause
  est stockée dans le cache (`api-football.plan-paused`).
- Les crédits The Odds API sont limités (500/mois) : le sync UECL
  quotidien coûte 3 crédits pour `/odds`, plus 1 crédit par événement ciblé
  (plafond 18, seulement pour les matchs dans les 24 h) ; le sync complet
  du lundi reste plafonné à 91 crédits (17 sports × 3 + 8 événements × 5,
  Coupe de France incluse).
  Avant tout appel payant, le service exige `min_remaining_credits` (100)
  + le coût maximal estimé du passage : la réserve de 100 crédits n’est
  jamais entamée, sinon la synchronisation est ignorée avec une alerte.
- Vérifié en réel le 17/12/2026 : 13 matchs UECL avec pronostic
  `double_chance` sont couverts (prix > 1,00), 16 crédits consommés
  (3 + 13), 10 candidats Double chance et 4 jambes publiées disponibles
  pour la Montante. `team_totals` n’est pas publié par les bookmakers
  disponibles pour Panathinaikos–Brighton (0 prix inventé).
- Tests de non-régression : `tests/Feature/TheOddsApiPlanningBudgetTest.php`
  vérifie la planification UECL (sans `--basic`, budget 18, horizon 24,
  plafond hebdomadaire 88) et le budget de crédits (réserve + coût estimé,
  blocage à 120 < 121 crédits, budget 1 événement respecté, seul le marché
  publié est demandé).

## Coupe de France (déc. 2026)

### Ce qui est branché

- **Source calendrier et historique** : API scoreboard publique ESPN (sans
  clé), slug `fra.coupe_de_france`, via `EspnCupConnector`. Compétition
  interne `CDF` (`Coupe de France`, France) dans `config/imports.php`.
- **Import** : `oracle:import-espn-cups --cup=CDF --include-history`.
  L’option `--include-history` ajoute les 69 journées historiques
  configurées (saisons 2022-23 à 2025-26 et tours antérieurs de 2026-27).
  Import réel du 18/12/2026 : **419 matchs** (387 terminés, 32 à venir),
  **265 équipes**, saisons 2022-23 à 2026-27. Les noms ESPN sont ramenés
  aux noms internes par les alias de `config/imports.php` (ex. `Nice` →
  `OGC Nice`, `Paris Saint-Germain` → `Paris Saint-Germain FC`).
- **Conference League (`UECL`)** : même source ESPN, slug
  `uefa.europa.conf`. Les alias ramènent les noms ESPN aux équipes
  internes déjà créées (ex. `Ajax Amsterdam` → `Ajax`, `Braga` →
  `Sporting Clube de Braga`). L’import retrouve les matchs créés par The
  Odds API et les passe à `FINISHED` avec leur score réel, sans changer
  leur `data_source`.
- **Planification** : la tâche ESPN quotidienne de 05:50 (Africa/Douala)
  importe désormais `TDP`, `CDF` et `UECL`, puis régénère les pronostics.
- **Cotes réelles** : clé The Odds API `soccer_france_coupe_de_france`
  (`CDF`) et alias d’équipes ajoutés dans `config/services.php`
  (`VSJB FC` → `Riviera`, `Nîmes Olympique` → `Nimes`, etc.). Sync réel du
  18/12/2026 : 25 événements reçus, 25 rapprochés, 0 affiche créée,
  **163 snapshots** de cotes, 0 non rapproché. 7 des 32 affiches à venir
  n’ont pas de cote publiée par The Odds API (Montpellier–La Tamponnaise,
  Lannion–Le Mans, St Paul en Jarez–Troyes, Sablé–Rennes,
  Bressuire–Anglet Genets, US Marseille Endoume–Bourg-Peronnas,
  Lens–Reipertswiller).
- **Entraînement** : `oracle:train-model` ajoute toujours l’historique CDF
  ESPN aux matchs récents. Le plafond par défaut est passé à 20 000 matchs
  (tous les matchs terminés disponibles, 12 942 le 19/12/2026) pour ne plus
  perdre d’anciens matchs quand de nouveaux résultats arrivent.
  Réentraînement réel du 19/12/2026 : 12 942 matchs, 996 équipes, candidat
  accepté (`walk_forward_accepted_elc_offset_disabled`), log loss 1,0366
  contre 1,0733 pour la référence Laplace et 1,0493 pour l’ancien modèle.
  Comparaison appariée au champion sur les mêmes plis : 1,0366 contre 1,0667
  (écart -0,0301, 10 174 matchs).
- **Coupe de France — clubs amateurs** : les équipes avec moins de 10 matchs
  et un historique CDF reçoivent une pénalité de shrinkage renforcée
  (`DIXON_COLES_SPARSE_PRIOR`, défaut 20) pour éviter des forces extrêmes sur
  1 à 3 rencontres. Lors d’une confrontation mixte amateur/professionnel en
  CDF, le rappel vers la moyenne de buts de la coupe n’est plus appliqué au
  club amateur. Validation CDF : 271 matchs, 1,0201 avec offset de scoring
  CDF contre 1,0263 sans offset (écart -0,0063, erreur-type 0,0014).
- **Offset ELC** : si l’offset de scoring ELC dégrade la validation par
  rapport à la variante sans offset, il est désactivé au lieu de rejeter
  tout le candidat (19/12/2026 : 1,0865 avec offset contre 1,0862 sans).
- **Garde-fous de promotion** : quand l’échantillon de validation change
  (compétitions ou historique ajoutés), le log loss global n’est plus
  comparé à l’ancien chiffre mesuré sur un autre échantillon. Le candidat
  est comparé au champion réentraîné sur les mêmes plis, et tout recul est
  rejeté (`candidate_worse_than_champion`), même dans l’erreur-type appariée.
  L’erreur-type reste calculée et rapportée à titre indicatif. Le même
  critère strict s’applique à l’écart ELC entre modèle avec et sans offset
  de compétition. Le verrou strict « log loss candidat ≤ log loss servi »
  reste actif quand l’échantillon est identique.
- **Pronostics** : `oracle:generate-predictions --league=CDF --limit=250
  --force` a régénéré les 23 prédictions officielles disponibles le
  19/12/2026. Aucune abstention ; les clubs amateurs restent signalés
  `low_sample_team` avec une confiance basse. Après le nouvel entraînement,
  Lens–Reipertswiller passe de 61,9 % à 85,1 % pour Lens (1N2 domicile,
  lambda 3,28 contre 0,74) ; Sablé–Rennes passe à 78,9 % pour Rennes,
  US Castanet–Marseille à 79,5 % pour Marseille et La Saint-Pierre–PSG à
  95,2 % pour Paris. Plus aucune équipe CDF n’est inconnue du modèle.

### Changements du 19/12/2026 (entraînement CDF)

- `ai-service/app/core/poisson_regressor.py` : ajout de `sparse_prior` et
  d’une pénalité L2 par équipe pour les clubs de coupe avec moins de
  10 matchs ; la shrinkage ne cible que la CDF ; le rappel de compétition
  est ignoré sur une confrontation mixte amateur/professionnel.
- `ai-service/app/core/training_validation.py` : `sparse_prior` est transmis
  aux modèles candidat et champion de la validation walk-forward, pour que
  la comparaison porte sur la même méthode.
- `ai-service/app/main.py` : prior par défaut à 20 (`DIXON_COLES_SPARSE_PRIOR`),
  validation avec ce prior, et désactivation de l’offset ELC quand il dégrade
  la validation au lieu de rejeter tout le candidat.
- `app/Console/Commands/TrainPredictionModelCommand.php` : plafond par défaut
  porté à 20 000 matchs ; affichage de la comparaison appariée au champion,
  de la validation ELC et de la validation CDF.
- `ai-service/tests/test_poisson_gradient.py` : test du gradient analytique
  avec `sparse_prior=20`.
- `ai-service/tests/test_statistical_core.py` : test du rappel de compétition
  désactivé sur une confrontation CDF amateur/professionnel.
- Vérifications : `pytest -q` → 134 tests réussis ;
  `php vendor/bin/phpunit tests/Feature/TrainPredictionModelCommandTest.php`
  → 2 tests, 11 assertions.

### Limites

- Les clubs amateurs n’ont souvent que 2 à 4 matchs réels dans
  l’historique ESPN : le modèle les modélise avec un amortissement fort et
  les signale explicitement. Leur confiance reste basse (`low`) et aucun
  match, score ou historique n’est inventé.
- Les 7 affiches sans cote The Odds API restent hors Montante et hors
  combinés à cote réelle ; l’interface l’indique via `no-odds-note`.
- Le modèle reste global (pas de modèle séparé par compétition) ; l’offset
  CDF est borné à ±0,35 en échelle log et amorti vers zéro.

### Tests

- `php vendor/bin/phpunit --filter
  'EspnCupImportTest|TheOddsApiPlanningBudgetTest'` : import ESPN simulé
  (CDF, `--include-history`, alias, score et saison) et budget hebdomadaire
  à 91 crédits.
- `pytest ai-service/tests/test_market_api.py
  ai-service/tests/test_api_auth.py` : 28 tests OK (promotion, rejet,
  validation walk-forward).

## Marchés BTTS, classement et rattrapage des résultats (20/12/2026)

Constat sur les pronostics publiés : le BTTS n’apparaissait presque plus
(7 pronostics sur la période mesurée), « Plus de 1,5 but » dominait une grande
partie des cartes, 85 rencontres déjà jouées restaient `SCHEDULED` et les cotes
ne couvraient que les championnats présents dans `fixtures.csv`.

### Marchés publiés : BTTS et « Plus de 1,5 but »

- `ai-service/app/core/selection_engine.py` : le classement par catégorie
  déduplique désormais par `market_id` et non par famille. Le BTTS et les totaux
  de buts partagent la famille `goals` ; le BTTS était donc éliminé dès qu’un
  total était retenu.
- `ai-service/app/main.py` : la limite par catégorie passe de 6 à 8 sélections
  pour que le BTTS reste visible dans « équilibré ».
- `app/Services/Prediction/PredictionRevisionService.php` :
  - alternance déterministe du marché principal (BTTS, totaux, buts par équipe,
    double chance, 1N2) selon l’identifiant du match ; le marché tournant n’est
    retenu que s’il est réellement présentable ;
  - « Plus de 1,5 but » n’est plus choisi par défaut : il est classé en repli
    derrière les autres marchés complets et reçoit une pénalité de score ;
  - si les catégories ne contiennent que des marchés de période (matchs à
    faible historique), un repli choisit un marché complet (1N2, BTTS, total,
    buts par équipe…) avant de publier un marché de période ;
  - le marché tournant (par exemple le BTTS) est aussi cherché dans le calcul
    complet quand il est absent du top 8 des catégories : le repli ne se
    limitait pas au premier candidat de catégorie.
- Vérification sur 30 pronostics régénérés : totaux 8 (dont 3 « Plus de 1,5 »),
  double chance 8, 1N2 6, buts par équipe 4, BTTS 2, autres 2. Le BTTS réapparaît
  et « Plus de 1,5 » ne domine plus.
- Échantillon large du 20/12/2026 (160 pronostics régénérés, 12 championnats :
  PL, PD, SA, BL1, BL2, ELC, EL1, EL2, SB, FL2, OF-PT1, OF-NL1, CDF) :
  double chance 54, totaux 43, buts par équipe 34, BTTS 14, 1N2/1x2 10, autres 5.
  Aucun marché de période publié (0 `sh_total_goals`, 0 mi-temps). Avant le
  correctif du repli, le même échantillon ne publiait que 5 BTTS.

### Classement de championnat dans le modèle

- `ai-service/app/schemas.py` : `PredictRequest` accepte `home_rank`,
  `away_rank` et `league_size` (optionnels).
- `ai-service/app/main.py` : `apply_standings_prior()` déplace légèrement les
  buts attendus selon l’écart de classement, avec un effet borné à ±20 % et
  avant la projection Dixon-Coles. Le warning `standings_prior_applied` trace
  chaque utilisation.
- Vérification du rattrapage : après import Football-Data.co.uk, il ne restait
  plus que 9 matchs `SCHEDULED` sur 14–18/12 (contre plus de 80 avant). Les
  matchs du 19/12 (PL, BL1, PD, SA, ELC, EFLC…) restent en attente de
  publication par football-data.org/ESPN ; les passages automatiques de 06:10
  et 22:30 les traiteront dès que les sources seront à jour. Les coupons
  Montante perdus sont clôturés immédiatement (`montante_tickets` : 5 `LOST`,
  2 `WON`, 4 `PENDING`).
- `app/Console/Commands/GeneratePredictionsCommand.php` : calcule le classement
  avec les seuls matchs terminés avant la rencontre (victoire 3 points, nul 1),
  met le résultat en cache par championnat/saison et transmet les trois champs
  au service Python. Un écart premier/dernier pèse donc sur les buts attendus,
  sans remplacer l’historique des équipes. Les coupes de plus de 30 clubs sont
  exclues de ce prior (un classement de coupe n’a pas de sens et dépassait la
  borne `league_size ≤ 60`, ce qui provoquait des HTTP 422).
- Les cotes bookmaker restent transmises via `market_probabilities` ; quand
  `fixtures.csv` ou The Odds API fournit un prix, le blend marché s’applique.

### Mise à jour des résultats et des coupons

- `app/Console/Commands/SyncLiveScoresCommand.php` : option `--days-back`
  (1 à 14 jours, défaut 1). Le passage toutes les minutes reste léger ; un
  second passage quotidien à 06:10 utilise `--days-back=7` pour rattraper les
  scores manqués.
- `routes/console.php` :
  - import Football-Data.co.uk supplémentaire à 06:20 (Europe/London) pour
    passer les matchs de la veille à `FINISHED` ;
  - import ESPN des coupes supplémentaire à 22:30 (Africa/Douala) ;
  - The Odds API ciblé sur la Coupe de France et l’EFL Cup tous les deux jours
    (`--targeted-event-markets`, budget 10 événements, horizon 36 h), en plus
    du passage hebdomadaire du lundi.
- `app/Services/Prediction/PredictionSettlementService.php` : le règlement
  automatique ne retraite plus tous les matchs terminés à chaque passage.
  Il ne traite que les pronostics officiels sans `settled_at_utc`, puis marque
  leur règlement complet. Les pronostics historiques sans sélection publiée
  restent ainsi éligibles, et les passages suivants ne recalculent pas
  l’historique.
- `app/Services/FootballData/FootballDataService.php` : un match revu par le
  live sans changement de statut, de score, d’équipes ou de date ne recalcule
  plus tout son score de qualité ; seules les mises à jour réelles le font.
  Un passage `--days-back=2` réel a importé 37 matchs en environ 23 s, sans
  processus bloqué (les anciens passages lancés avant le correctif avaient
  laissé quatre processus concurrents).
- `app/Services/Montante/MontanteTicketService.php` : un coupon Montante est
  déclaré `LOST` dès qu’une jambe est perdue, sans attendre les autres matchs.

### Cotes : sources gratuites

- `football-data.co.uk` (déjà intégré) reste la source gratuite sans clé :
  `fixtures.csv` fournit les cotes 1N2 et Plus/Moins 2,5 des matchs à venir,
  relevées le vendredi et le mardi. Il ne couvre pas les coupes comme la CDF
  ou l’EFL Cup.
- La Coupe de France et l’EFL Cup utilisent le relevé ciblé The Odds API
  (plan gratuit, quota limité). Le garde-fou de crédits reste actif. Un relevé
  réel du 20/12 a rapproché 7 matchs et enregistré 49 snapshots de cotes.
- Source gratuite optionnelle branchée : Bzzoiro Sports Data
  (`https://sports.bzzoiro.com/docs/football/`, API v2, en-tête
  `Authorization: Token VOTRE_CLE`). Voir la section « Cotes Bzzoiro
  (optionnel) » ci-dessous et `docs/data-sources.md`. Sans clé, aucun appel et
  aucune cote inventée.

### Cotes Bzzoiro (optionnel)

Bzzoiro Sports Data est branché comme source de cotes optionnelle. Une clé
dans `.env` suffit à l’activer ; sans clé, la commande n’effectue aucun appel
HTTP et n’écrit aucune cote (aucun prix n’est inventé).

- `config/services.php` : bloc `bzzoiro` (`enabled`, `api_key`, `base_url`,
  `timeout`, `days_ahead`, `max_events`, `max_pages`).
- `app/Services/Odds/BzzoiroOddsService.php` : lit `/events/` (matchs à venir)
  et `/odds/?event_id=…&is_live=false` (lignes pré-match uniquement). Convertit
  les marchés réels : 1N2, totaux (`over_under_15/25/35`), BTTS, double chance
  et handicap asiatique (ligne ramenée côté équipe). Les lignes `is_live` et
  les marchés hors périmètre sont ignorés. Les snapshots portent
  `source = bzzoiro` et le bookmaker `bzzoiro_consensus` sur la clé gratuite.
- `app/Console/Commands/SyncBzzoiroOddsCommand.php` :
  `php artisan oracle:sync-bzzoiro-odds --date-from=YYYY-MM-DD
  --date-to=YYYY-MM-DD --dry-run`. Si `BZZOIRO_API_KEY` est absente, la
  commande affiche un avertissement et s’arrête sans appel réseau. En mode
  `--dry-run`, les événements sont rapprochés, mais aucun marché, bookmaker
  ou snapshot n’est créé.
- `routes/console.php` : passage quotidien à 12:10 (Africa/Douala), suivi de la
  régénération des pronostics, uniquement si la clé est présente et
  `BZZOIRO_ENABLED=true`. Journal : `storage/logs/oracle-bzzoiro.log`.
- `oracle:check-providers` teste le domaine `sports.bzzoiro.com` et Réglages
  affiche l’état « Non configuré · aucune cote importée » sans clé.

Variables à mettre dans `.env` (voir `.env.example`) :

~~~dotenv
BZZOIRO_ENABLED=true
BZZOIRO_API_KEY=votre-cle-gratuite
BZZOIRO_BASE_URL=https://sports.bzzoiro.com/api/v2
BZZOIRO_DAYS_AHEAD=7
BZZOIRO_MAX_EVENTS=100
BZZOIRO_TIMEOUT=20
~~~

Limites : la clé gratuite renvoie le prix consensus (pas le détail par
bookmaker), l’API accepte 7 500 requêtes par jour et se met à jour environ
toutes les 15 min. Le rapprochement se fait par noms d’équipes et écart
horaire (±24 h) ; un match non rapproché reste sans cote. Tests :
`tests/Feature/BzzoiroOddsTest.php` (clé absente sans appel, source désactivée,
import réel simulé, dry-run sans écriture, match sans cotes laissé vide).

### Tests

- `pytest -q` dans `ai-service` : 136 tests réussis (dont BTTS et totaux dans
  la même famille, et prior de classement borné).
- `php vendor/bin/phpunit tests/Unit/PredictionRevisionServiceTest.php
  tests/Feature/MontanteTicketTest.php` : 25 tests, 125 assertions, OK.
- `php vendor/bin/phpunit tests/Feature/FootballDataSyncTest.php
  tests/Feature/MarketSettlementTest.php` : 9 tests, 39 assertions, OK.
- `php vendor/bin/phpunit tests/Feature/BzzoiroOddsTest.php
  tests/Feature/TheOddsApiSyncTest.php` : 15 tests, 72 assertions, OK.
- Service Python redémarré ; 30 pronostics réels régénérés pour vérifier le
  classement (`standings_prior_applied`) et la répartition des marchés, puis
  160 pronostics sur 12 championnats après correction du repli BTTS.

### Modèle dédié au nul : mesure et refus (21/12/2026)

- Nouveau script `ai-service/scripts/backtest_draw_model.py` : walk-forward sur
  le jeu de préparation, modèle du nul (régression logistique) ajusté sur la
  fenêtre de validation (60 % → 80 %), noté une seule fois sur le test.
- Référence = probabilité 1N2 réellement publiée (structurel 0,65 + Elo 0,25
  + forme 0,10, spécialistes 45 %, marché 25 % ou 60 %).
- Résultat du 21/12/2026 sur 6 000 matchs (5 700 prédictions) : log loss test
  0,9912 → 0,9881, soit −0,0031, mais p = 0,12 au test de Diebold-Mariano.
  Le nul lui-même se dégrade (1,3763 → 1,3877) ; le gain vient d'un niveau de
  nul plus bas, pas d'un meilleur signal.
- Décision : **non retenu**, aucune valeur publiée en production. Rapport :
  `docs/backtests/draw-model.md`.

### Features de classement dans le moteur (21/12/2026)

- `ai-service/app/core/standings_features.py` : `StandingsTable` calcule, par
  compétition et saison, la position, les points par match, la différence de
  buts par match, l'écart de points avec l'adversaire et la table
  domicile/extérieur. Seuls les matchs déjà enregistrés comptent ; une équipe
  avec moins de 3 matchs ne reçoit aucune feature.
- `GeneratePredictionsCommand::standingsContext()` calcule les mêmes valeurs sur
  les matchs terminés avant le coup d'envoi et envoie le bloc `standings`.
- `ai-service/app/main.py` applique l'arête de classement au 1N2 publié et au
  1N2 isolé : `p'_home ∝ p_home·exp(w·edge)`, `p'_away ∝ p_away·exp(-w·edge)`,
  nul inchangé. Poids `STANDINGS_FEATURE_WEIGHT`, défaut 0 (désactivé).
- Mesure walk-forward (`ai-service/scripts/backtest_standings_features.py`,
  rapport `docs/backtests/standings-features.md`) sur 6 000 matchs : log loss
  test 0,9912 → 0,9861 avec toutes les features (−0,0052), p = 0,0115 au test
  de Diebold-Mariano. La position seule donne −0,0026 (p = 0,0065). Ces
  résultats initiaux n’ont pas été confirmés sur les fenêtres regroupées et
  la saison 2025-2026 ; le réglage reste donc désactivé.
- Quand le bloc `standings` manque, l'ancien prior sur les buts attendus sert
  encore de repli, sans cumul avec les features.
- Tests : `ai-service/tests/test_standings_features.py` (6 tests).

### Poids du marché par compétition (22/12/2026)

- `backtest_market_weight_by_competition.py` : poids du marché par compétition,
  validation avant 2026-01-01 (2 325 lignes), test A janvier-juin 2026
  (2 536 lignes), test B juillet-décembre 2026 (2 837 lignes). Cotes de clôture
  (football-data.co.uk) ; 576 matchs seulement ont une cote pré-coup d'envoi.
- Test A : −0,0135 (p ≈ 0,0000). Test B : −0,0081 (p = 0,0003). Significatif
  sur les deux fenêtres.
- Poids choisis sur la validation : 1,0 pour BL1, BL2, EL1, EL2, FL1, PD, PD2,
  PL, SA, SB ; 0,9 pour ELC ; 0,8 pour FL2.
- Par compétition, seul PD est significatif sur les deux fenêtres.
- **Appliqué pour PD seulement** : poids de marché 1,0 pour PD
  (`ai-service/app/core/market_weight.py`). Les autres compétitions gardent la
  règle 25 % / 60 %.
- Rapport : `docs/backtests/market-weight-by-competition.md`.

### Poids du marché par compétition : cotes pré-match (22/12/2026)

- Même mesure avec les **cotes pré-coup d'envoi** réellement utilisées en
  production : 576 matchs avec cote (28/10–21/12/2026), poids repris de la
  mesure de clôture (`market-weight-choices.json`). Test A 01/01–30/11/2026
  (164 lignes), test B à partir du 01/12/2026 (411 lignes).
- Poids par compétition : test A Δ −0,0158 (p = 0,12), test B Δ −0,0046
  (p = 0,35) → non significatif sur les deux fenêtres.
- PD seul (1,0) : test A Δ −0,0033 (p = 0,53), test B Δ −0,0032 (p = 0,045)
  → significatif sur test B seulement.
- Par compétition, seul PD est significatif (test B, p = 0,021) ; ELC, FL1 et
  SA augmentent sur une fenêtre. **Décision : non retenu**, rien de nouveau
  n'est appliqué. La limite de puissance est réelle (164 et 411 lignes).
- Rapport : `docs/backtests/market-weight-by-competition-prematch.md`.

### Poids du marché par compétition : cotes pré-match, mise à jour (23/12/2026)

- Nouvel export `oracle:export-xg-dataset --market-odds=prematch` : 13 189
  matchs, dont 582 avec une cote pré-coup d'envoi (05/12/2025 → 22/12/2026),
  soit 6 de plus que la mesure du 22/12.
- Mesure refaite avec les poids de clôture (`market-weight-choices.json`),
  découpe inchangée : test A 164 lignes, test B 417.
- Variante par compétition : test A Δ −0,0155 (p = 0,13), test B Δ −0,0038
  (p = 0,45). PD seul : test A Δ −0,0032 (p = 0,55), test B Δ −0,0031
  (p = 0,044).
- Par compétition, seul PD est significatif, et sur test B seulement (p = 0,022 ;
  test A p = 0,55). BL1 baisse sur les deux fenêtres sans significativité.
- **Décision : non retenu**, même conclusion que le 22/12. Les poids restent
  inchangés. Prochaine mesure quand `oracle:odds-sample` atteindra 1 000 matchs
  avec une série 1N2 pré-match.
- Rapport : `docs/backtests/market-weight-by-competition-prematch.md`.

### Features de classement : fenêtres regroupées (22/12/2026)

- `backtest_standings_features.py --test-seasons 2025-2026,last20` regroupe la
  saison 2025-2026 et les derniers 20 % (4 767 prédictions), poids figés.
- Toutes les features −0,0014 (p = 0,14), position seule −0,0006 (p = 0,19),
  toutes contre position seule −0,0008 (p = 0,15). Aucun test significatif.
- Le gain initial vient presque uniquement des derniers 20 % (−0,0052) ; la
  saison 2025-2026 est plate (−0,0002). Gain non confirmé.
- Rapport : `docs/backtests/standings-features-pooled.md`.

### Dixon-Coles : xi par division et fenêtre plus courte (22/12/2026)

- `ai-service/scripts/backtest_decay_window.py` : mesure sur les 15 saisons
  anglaises (seanelvidge). Validation sur 2023-2024 et 2024-2025, test unique
  sur 2025-2026 et 2026-2027.
- `xi` par division (grille 0,0008 / 0,0019 / 0,0035 / 0,006, même fenêtre de
  5 000 matchs) : au test +0,00014 de log loss, p = 0,93. Non retenu.
- Fenêtre plus courte (1 500, 2 500, 3 500, 5 000) : la validation choisit
  5 000, identique à la référence. Aucun raccourcissement retenu.
- Rapport : `docs/backtests/decay-window.md`. Rien ne change en production.

### Features de classement : seconde fenêtre (22/12/2026)

- `backtest_standings_features.py` accepte `--test-seasons` : les poids sont
  alors figés sur ceux choisis sur la validation de la première mesure.
- Seconde fenêtre, saison 2025-2026 seule (3 630 prédictions) : toutes les
  features −0,00025 de log loss (p = 0,81), position seule −0,00003
  (p = 0,96), toutes contre position seule −0,00022 (p = 0,70).
- Le gain de −0,0052 de la première fenêtre n'est pas confirmé : il pourrait
  venir des seules lignes avec cote de marché, absentes de 2025-2026.
- Rapport : `docs/backtests/standings-features-2025-2026.md`.
- `STANDINGS_FEATURE_WEIGHT` vaut désormais 0 par défaut et dans Docker ; le
  prior distinct sur les buts attendus n’est pas modifié.

### Historique anglais ancien : import et mesure (22/12/2026)

- Source : `seanelvidge/England-football-results` (CC BY 4.0). CSV téléchargé
  dans `ai-service/data/external/england-league-results.csv` (ignoré par git).
- `ai-service/scripts/build_england_results_dataset.py` garde les 15 dernières
  saisons (2012-2013 → 2026-2027) et les 4 divisions (PL, ELC, EL1, EL2) :
  29 131 matchs dans `ai-service/data/england-results-dataset.json`.
- `ai-service/scripts/backtest_english_history.py` : walk-forward sur les
  saisons 2025-2026 et 2026-2027, référence = 5 000 derniers matchs, variante =
  les 15 saisons.
- Résultat : log loss 1,0517 → 1,0513 (Δ −0,0004), p = 0,67 au test de
  Diebold-Mariano. La décroissance Dixon-Coles (demi-vie d'un an) rend
  l'historique ancien presque sans effet.
- Décision : **non retenu**, rien d'importé en base ni de branché dans le
  moteur. Rapport : `docs/backtests/english-history.md`.

### Collecte des cotes et suivi CLV (23/12/2026)

- **Collecte pré-match** : `oracle:sync-bzzoiro-odds` passe d'un à quatre passages
  par jour (00:10, 06:10, 12:10 et 18:10, Africa/Douala) pour accumuler plusieurs
  relevés par match (ouverture, intermédiaire, clôture). Le quota gratuit Bzzoiro
  (7 500 requêtes/jour) n'est pas dépassé. The Odds API n'a plus de crédits
  aujourd'hui (réponse 401 `OUT_OF_USAGE_CREDIT`) ; `football-data-uk` continue
  ses deux passages quotidiens.
- Premier import Bzzoiro réel du 23/12/2026 : 4 368 snapshots, dont 71 matchs à
  venir avec un 1N2 pré-match. `oracle:odds-sample` mesure l'échantillon terminé :
  **517 matchs** avec série 1N2 complète avant le coup d'envoi (2026-11 : 161 ;
  2026-12 : 356). La cible de 500 est atteinte ; la prochaine mesure du poids par
  compétition attendra une accumulation supplémentaire (nouvel export
  `oracle:export-xg-dataset --market-odds=prematch`, puis
  `backtest_market_weight_by_competition.py`).
- **CLV** : nouvelle commande `oracle:report-clv --from=2026-12-12`, planifiée
  chaque jour à 00:30 WAT (`oracle-clv.log`, rapport
  `storage/app/backtest/clv-report.json`). Pour chaque match terminé, elle prend
  la dernière publication officielle avant le coup d'envoi et la ligne de
  clôture 1N2 (série complète, même bookmaker et même horodatage, au plus tard au
  coup d'envoi, marge retirée proportionnelle). Elle mesure l'écart moyen
  modèle − clôture, la log loss des deux, la marge de clôture et le CLV de la
  sélection publiée quand elle porte sur le 1N2 : CLV brut
  `ln(cote à la publication / cote brute de clôture)` et CLV juste
  `ln(cote à la publication / cote juste de clôture)`, comme les paris virtuels.
- Résultat du 23/12/2026 (depuis le 12/12) : 257 matchs évalués, 24 sans ligne de
  clôture. Écart moyen modèle − clôture : domicile −0,0007, nul +0,0071,
  extérieur −0,0064. Log loss modèle 0,9562 contre 0,9477 pour la clôture
  (Δ +0,0085 : le modèle fait légèrement moins bien que la ligne finale).
  15 pronostics publiés portent sur le 1N2 ; 13 ont une cote à la publication :
  CLV brut moyen +0,0087 (1 positif sur 13), CLV juste moyen −0,0600 pour une
  marge moyenne de clôture de 6,83 %. Même lecture que le backtest : aucun
  avantage mesurable sur le marché.
- `oracle:report-forward-backtest` ne sature plus la mémoire : il ne charge plus
  les JSON de variables de tous les snapshots, seulement ceux de la dernière
  publication retenue par match. Rapport du 23/12/2026 : 236 matchs, log loss
  modèle 0,9513 contre 0,9429 pour le marché.
- Test : `tests/Feature/ReportClvCommandTest.php` (1 test, 17 assertions).

## Direction visuelle « Carnet de match » (déc. 2026)

- Pages d’accueil (`dashboard`), Matchs (`matches.index`), Résultats (`results`), Montante (`montante.index`), Créer un coupon (`coupon-builder.index`), Mon coupon (`coupon.index`) et Réglages (`settings.index`) partagent le même cadre : en-tête et navigation vert forêt, papier chaud, typographie Archivo pour les titres et chiffres, Newsreader pour les textes. Les variables et le cadre commun sont dans `resources/css/home.css` (actifs via `body.matchday`).
- La page Matchs utilise `resources/css/matches.css` : registre éditorial des rencontres (heure, équipe, statut/score, 1N2, score probable, qualité, actions), onglets de période, filtres et pagination. Les fonctions existantes sont conservées : filtres, onglets, ajout au coupon, modale d’analyse et rafraîchissement live toutes les 30 s.
- La page Résultats (`results` route) utilise `resources/css/results.css` : masthead éditorial, filtres date/ligue, bande vert forêt pour l’historique des gros combinés (statistiques et tables dépliables), registre des résultats avec score et verdict, pagination. Les fonctions existantes sont conservées : filtres, verdicts de règlement, rejeu, gros combinés et rafraîchissement toutes les 60 s.
- La page Montante (`montante.index`) utilise `resources/css/montante.css` : masthead éditorial, onglets Aujourd’hui/Demain, encarts d’avertissement (palier élargi/repli), bande vert forêt pour le coupon (sélections numérotées, bouton « Régénérer le coupon »), historique des coupons avec verdicts, tableaux calibrage et performance. Les fonctions existantes sont conservées : onglets de journée, régénération sécurisée par jeton, historique réglé et mesure par palier.
- La page Créer un coupon (`coupon-builder.index`) et Mon coupon (`coupon.index`) utilisent `resources/css/coupon.css` : masthead éditorial, formulaire de recherche, coupon proposé sur bande vert forêt (sélections, probabilité et cote), états sans résultat/variantes épuisées, état vide, résumé du coupon personnel et confirmation de suppression. Les fonctions existantes sont conservées : génération/régénération sécurisée, formulaire de recherche et gestion du coupon local (ajout, suppression, vidage). Le dialogue de confirmation est rendu via `@stack('modals')`.
- La page Réglages (`settings.index`) utilise `resources/css/settings.css` : masthead, cartes d’état des services, alertes The Odds API et API-Football, fournisseurs, options avancées et journal d’audit dépliables. Les fonctions existantes sont conservées : vérification d’intégrité, enregistrement des paramètres et accès aux données et alias.
- La modale d’analyse des matchs (`partials/match-modal`) est rendue via `@stack('modals')` hors de `main` : elle couvre tout l’écran, passe au-dessus de l’en-tête et son corps défile dans la carte (`max-h 92vh`) sur bureau et mobile.
- Vérifié dans le navigateur (18/12/2026) : `/matches?date_filter=today`, `/results`, `/montante`, `/coupon-builder`, `/coupon` et `/settings` en 1440 px et 390 px, thèmes sombre et clair, ouverture de la modale, des combinés, du coupon rempli et du dialogue de confirmation, aucune erreur console.

## Correctifs de l’audit (22/12/2026)

- Le règlement enregistre maintenant `settled_at_utc` après avoir traité un
  pronostic officiel, y compris les anciens pronostics sans sélection publiée.
  La migration `2026_12_22_000001_add_settled_at_utc_to_predictions_table.php`
  ajoute le marqueur nullable ; un second passage ne retraitera pas ces lignes.
- Le `--dry-run` Bzzoiro ne crée plus les marchés avant de parcourir les
  événements ; le test vérifie l’absence d’écriture de marchés, bookmakers et
  snapshots.
- Les features de classement sont désactivées par défaut (`0`) dans Python et
  Docker, car leurs résultats n’ont pas été confirmés par les fenêtres
  indépendantes.
- Les assertions de rendu PHPUnit ont été alignées sur les libellés actuels de
  l’interface ; les vues ne changent pas.
- Vérification : PHPUnit complet, **307 tests réussis** ; suite Python dans
  Docker, **153 tests réussis**. Migration appliquée à la base Docker et service
  IA vérifié (`STANDINGS_FEATURE_WEIGHT=0`, santé HTTP 200).

## Tests

~~~powershell
pytest -q ai-service/tests
php artisan test
npm run test:coupon
~~~

Les tests couvrent notamment la convergence réelle de l'optimiseur, la conservation d'un modèle valide après un échec, l'ECE multiclasses et les contrats de synchronisation football-data.org.

## Correctifs de l’audit frontend (23/12/2026)

- **Cotes et mémoire** : `/odds` ne charge plus les prédictions complètes et
  leurs JSON volumineux. La page ne récupère que les champs utilisés pour le
  calcul, limite les snapshots au marché 1N2 et calcule les indicateurs du
  registre en base. L’historique des pronostics virtuels est paginé par
  50 lignes. Sur la base locale, la route est passée de HTTP 500 à HTTP 200.
- **Interactions clavier** : les lignes Matchs et les sélections du tableau de
  bord n’imbriquent plus un bouton dans un élément lui-même présenté comme
  bouton/lien. Les actions d’analyse et d’ajout au coupon restent séparées.
  Le tiroir mobile expose son état, se ferme avec Échap, piège le focus pendant
  son ouverture et le rend au bouton d’origine à la fermeture.
- **Modale d’analyse** : son titre accessible est présent et mis à jour avec
  les équipes ; le focus reste dans la modale, revient au déclencheur à la
  fermeture et les onglets exposent leur état, avec navigation par flèches.
- **Formulaires et comparateur** : chaque cote et la méthode de calcul ont un
  libellé relié à leur champ. Le comparateur n’invente plus de valeurs de
  rating ou de score probable lorsque les données manquent ; l’indisponibilité
  du service de prédiction est signalée à l’écran et consignée.
- **Actualisation** : l’accueil en direct et l’historique des résultats
  attendent que l’utilisateur ait terminé une saisie, fermé les détails ou la
  modale et quitté la position de lecture avant de recharger la page.
- **Lisibilité et textes** : les couleurs de texte à faible contraste ont été
  assombries pour atteindre le seuil WCAG AA (4,5:1) sur les surfaces claires.
  Les formulations à la deuxième personne ont été harmonisées au vouvoiement.
- **Validation** : tests ciblés cotes/comparateur (4 tests, 41 assertions),
  `npm run build`, `npm run test:coupon` (12 tests), contrôle HTTP de `/odds`
  (200) et vérification clavier dans le navigateur : focus du menu piégé,
  fermeture par Échap, retour du focus et ouverture/fermeture de la modale.
