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
-   `MontanteProposalService` ne retient en priorité que les jambes qui sont
  exactement le pronostic publié du match (même marché, même sélection, même
  ligne) et reprend sa probabilité publiée. Le facteur appris par famille est
  appliqué APRÈS cette reprise : la probabilité publiée n'écrase plus
  l'apprentissage. Si aucune combinaison n'existe
  avec ces seules jambes, le bassin complet des marchés cotés est utilisé et
  la page l'indique (« Sélections hors pronostic publié ») ;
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

Migration : `2026_12_16_000001_add_is_daily_to_montante_tickets_table`.
Tests : `tests/Feature/MontanteTicketTest.php` (coupon du jour, verdicts,
facteur appris, commande qui ne remplace pas le coupon du jour, plancher de
cote).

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

## Direction visuelle « Carnet de match » (déc. 2026)

- Pages d’accueil (`dashboard`), Matchs (`matches.index`), Résultats (`results`), Montante (`montante.index`), Créer un coupon (`coupon-builder.index`), Mon coupon (`coupon.index`) et Réglages (`settings.index`) partagent le même cadre : en-tête et navigation vert forêt, papier chaud, typographie Archivo pour les titres et chiffres, Newsreader pour les textes. Les variables et le cadre commun sont dans `resources/css/home.css` (actifs via `body.matchday`).
- La page Matchs utilise `resources/css/matches.css` : registre éditorial des rencontres (heure, équipe, statut/score, 1N2, score probable, qualité, actions), onglets de période, filtres et pagination. Les fonctions existantes sont conservées : filtres, onglets, ajout au coupon, modale d’analyse et rafraîchissement live toutes les 30 s.
- La page Résultats (`results` route) utilise `resources/css/results.css` : masthead éditorial, filtres date/ligue, bande vert forêt pour l’historique des gros combinés (statistiques et tables dépliables), registre des résultats avec score et verdict, pagination. Les fonctions existantes sont conservées : filtres, verdicts de règlement, rejeu, gros combinés et rafraîchissement toutes les 60 s.
- La page Montante (`montante.index`) utilise `resources/css/montante.css` : masthead éditorial, onglets Aujourd’hui/Demain, encarts d’avertissement (sélections hors pronostic publié, palier élargi/repli), bande vert forêt pour le coupon (sélections numérotées, bouton « Régénérer le coupon »), historique des coupons avec verdicts, tableaux calibrage et performance. Les fonctions existantes sont conservées : onglets de journée, régénération sécurisée par jeton, historique réglé et mesure par palier.
- La page Créer un coupon (`coupon-builder.index`) et Mon coupon (`coupon.index`) utilisent `resources/css/coupon.css` : masthead éditorial, formulaire de recherche, coupon proposé sur bande vert forêt (sélections, probabilité et cote), états sans résultat/variantes épuisées, état vide, résumé du coupon personnel et confirmation de suppression. Les fonctions existantes sont conservées : génération/régénération sécurisée, formulaire de recherche et gestion du coupon local (ajout, suppression, vidage). Le dialogue de confirmation est rendu via `@stack('modals')`.
- La page Réglages (`settings.index`) utilise `resources/css/settings.css` : masthead, cartes d’état des services, alertes The Odds API et API-Football, fournisseurs, options avancées et journal d’audit dépliables. Les fonctions existantes sont conservées : vérification d’intégrité, enregistrement des paramètres et accès aux données et alias.
- La modale d’analyse des matchs (`partials/match-modal`) est rendue via `@stack('modals')` hors de `main` : elle couvre tout l’écran, passe au-dessus de l’en-tête et son corps défile dans la carte (`max-h 92vh`) sur bureau et mobile.
- Vérifié dans le navigateur (18/12/2026) : `/matches?date_filter=today`, `/results`, `/montante`, `/coupon-builder`, `/coupon` et `/settings` en 1440 px et 390 px, thèmes sombre et clair, ouverture de la modale, des combinés, du coupon rempli et du dialogue de confirmation, aucune erreur console.

## Tests

~~~powershell
pytest -q ai-service/tests
php artisan test
npm run test:coupon
~~~

Les tests couvrent notamment la convergence réelle de l'optimiseur, la conservation d'un modèle valide après un échec, l'ECE multiclasses et les contrats de synchronisation football-data.org.
