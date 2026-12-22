<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Jeton partagé exigé par les routes API mutantes (ingestion, prédiction,
    // cotes). Vide = API désactivée.
    'api' => [
        'token' => env('API_TOKEN'),
    ],

    'admin' => [
        'password' => env('APP_ADMIN_PASSWORD'),
    ],

    // Planification : certains hébergeurs mutualisés tuent les processus
    // détachés, il faut alors exécuter les tâches dans le processus courant.
    'scheduler' => [
        'run_in_background' => (bool) env('SCHEDULER_RUN_IN_BACKGROUND', true),
    ],

    'hybrid_prediction' => [
        'mode' => env('PREDICTION_HYBRID_MODE', 'ASSISTED'),
        'allow_ai_in_parlays' => env('PREDICTION_ALLOW_AI_IN_PARLAYS', true),
        // Bande dans laquelle un marché peut devenir le pronostic publié.
        // Au-dessus du plafond, la ligne reste analysée mais ne masque pas
        // un autre marché déjà situé dans la bande.
        'publish_probability_floor' => (float) env('PREDICTION_PUBLISH_PROBABILITY_FLOOR', 0.55),
        'publish_probability_ceiling' => (float) env('PREDICTION_PUBLISH_PROBABILITY_CEILING', 0.82),
        'min_calibration_sample' => max(1, (int) env('PREDICTION_MIN_CALIBRATION_SAMPLE', 30)),
        // Applique la calibration 1N2 seulement si elle a battu le modèle servi
        // en validation chronologique. Un candidat sans gain n'est jamais lu.
        'use_1n2_calibration' => filter_var(
            env('PREDICTION_USE_1N2_CALIBRATION', true),
            FILTER_VALIDATE_BOOL
        ),
    ],

    'prediction' => [
        // Phase de test : une donnée limitée dégrade la confiance mais ne
        // bloque plus la production d'une prédiction.
        'allow_limited_data' => filter_var(
            env('PREDICTION_ALLOW_LIMITED_DATA_PREDICTIONS', true),
            FILTER_VALIDATE_BOOL
        ),
    ],

    'football_data' => [
        'api_key' => env('FOOTBALL_DATA_API_KEY'),
        'base_url' => env('FOOTBALL_DATA_BASE_URL', 'https://api.football-data.org/v4'),
        'discover_international' => filter_var(env('FOOTBALL_DATA_DISCOVER_INTERNATIONAL', false), FILTER_VALIDATE_BOOL),
        'catalog_cache_minutes' => max(5, (int) env('FOOTBALL_DATA_CATALOG_CACHE_MINUTES', 1440)),
        'international_keywords' => array_values(array_filter(array_map(
            'trim',
            explode(',', env('FOOTBALL_DATA_INTERNATIONAL_KEYWORDS', 'world cup,euro,uefa nations league,copa america,africa cup of nations,african cup of nations,afcon,world cup qualifiers,euro qualifiers,africa cup qualifiers,international friendly'))
        ))),
        'competitions' => array_values(array_filter(array_map(
            'trim',
            // EL = UEFA Europa League, classée TIER_TWO par le fournisseur :
            // sur un abonnement inférieur, `/matches` la filtre et répond 200
            // avec zéro rencontre — la synchronisation le signale alors
            // explicitement au lieu de la faire passer pour une compétition vide.
            explode(',', env('FOOTBALL_DATA_COMPETITIONS', 'PL,PD,BL1,SA,FL1,CL,EL'))
        ))),
    ],

    'api_football' => [
        'api_key' => env('API_FOOTBALL_KEY'),
        'base_url' => env('API_FOOTBALL_BASE_URL', 'https://v3.football.api-sports.io'),
        'competitions' => array_values(array_filter(array_map(
            'intval',
            explode(',', env('API_FOOTBALL_COMPETITIONS', '6'))
        ))),
        'seasons' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('API_FOOTBALL_SEASONS', ''))
        ))),
        // Découverte du catalogue réellement accessible à la clé. Les
        // compétitions configurées restent toujours prioritaires.
        'discover' => filter_var(env('API_FOOTBALL_DISCOVER', true), FILTER_VALIDATE_BOOL),
        'catalog_cache_minutes' => max(5, (int) env('API_FOOTBALL_CATALOG_CACHE_MINUTES', 1440)),
        // Un catalogue vide (plan gratuit sans accès aux saisons) met le
        // fournisseur en pause pour éviter un appel /leagues toutes les 30 min.
        'empty_catalog_pause_hours' => max(1, (int) env('API_FOOTBALL_EMPTY_CATALOG_PAUSE_HOURS', 24)),
        'max_competitions_per_sync' => max(1, (int) env('API_FOOTBALL_MAX_COMPETITIONS', 12)),
        'max_pages_per_sync' => max(1, (int) env('API_FOOTBALL_MAX_PAGES', 2)),
        'days_ahead' => max(1, (int) env('API_FOOTBALL_DAYS_AHEAD', 14)),
        'daily_call_limit' => max(1, (int) env('API_FOOTBALL_DAILY_CALL_LIMIT', 100)),
        'timeout' => max(5, (int) env('API_FOOTBALL_TIMEOUT', 20)),
        'countries' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('API_FOOTBALL_COUNTRIES', ''))
        ))),
        'types' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('API_FOOTBALL_TYPES', 'league,cup'))
        ))),
        'exclude_competitions' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('API_FOOTBALL_EXCLUDE_COMPETITIONS', ''))
        ))),
        // Compétitions déjà connues de football-data.org : elles gardent le
        // même code interne pour que les deux fournisseurs alimentent la même
        // ligne `leagues` (et donc les mêmes matchs).
        'league_map' => [
            39 => 'PL',
            140 => 'PD',
            78 => 'BL1',
            135 => 'SA',
            61 => 'FL1',
            2 => 'CL',
            3 => 'EL',
            848 => 'UECL',
            // Compétitions internationales également exposées par
            // football-data.org : le code partagé évite deux lignes `leagues`
            // (et donc deux matchs) pour une même rencontre.
            1 => 'WC',
            4 => 'EC',
            13 => 'CLI',
        ],
    ],

    'the_odds_api' => [
        // Flux désactivé par défaut : aucune cote bookmaker n'alimente les
        // sélections publiées (pas de cote enregistrée, aucun paper bet, pas
        // de CLV affiché), et la cadence du plan gratuit épuise le quota en
        // quelques heures. À remettre à true quand le flux sera consommé.
        'enabled' => (bool) env('THE_ODDS_API_ENABLED', false),
        'api_key' => env('THE_ODDS_API_KEY'),
        'base_url' => env('THE_ODDS_API_BASE_URL', 'https://api.the-odds-api.com/v4'),
        'regions' => env('THE_ODDS_API_REGIONS', 'eu'),
        'markets' => array_values(array_filter(array_map(
            'trim',
            // L'endpoint /odds n'accepte que h2h, totals et spreads ; btts
            // renvoie 422 INVALID_MARKET et ferait échouer la synchronisation.
            explode(',', env('THE_ODDS_API_MARKETS', 'h2h,totals,spreads'))
        ))),
        // onexbet et marathonbet publient les marchés par événement
        // (double_chance, btts, team_totals) que pinnacle/bet365/unibet ne
        // fournissent pas toujours. 5 bookmakers restent dans le même groupe
        // de facturation (1 à 10 bookmakers = 1 région).
        'bookmakers' => array_values(array_filter(array_map(
            'trim',
            explode(',', env('THE_ODDS_API_BOOKMAKERS', 'pinnacle,bet365,unibet,onexbet,marathonbet'))
        ))),
        // Marchés uniquement disponibles par événement (l'endpoint /odds les refuse).
        // `totals_h1` et `h2h_h1` couvrent les pronostics de mi-temps publiés.
        'event_markets' => env('THE_ODDS_API_EVENT_MARKETS', 'btts,team_totals,double_chance,totals_h1,h2h_h1'),
        // Chaque marché demandé coûte un crédit : on borne le lot.
        'event_market_max_events' => (int) env('THE_ODDS_API_EVENT_MARKET_MAX_EVENTS', 8),
        // Un run complet consomme jusqu'à 91 crédits (51 pour 17 sports × 3
        // marchés + 40 pour 8 événements × 5 marchés). Le garde-fou exige
        // `min_remaining_credits + coût estimé du passage` avant tout appel
        // payant : la réserve de 100 crédits n'est jamais entamée.
        'min_remaining_credits' => (int) env('THE_ODDS_API_MIN_CREDITS', 100),
        'sports' => [
            'PL' => 'soccer_epl',
            'PD' => 'soccer_spain_la_liga',
            'BL1' => 'soccer_germany_bundesliga',
            'SA' => 'soccer_italy_serie_a',
            'FL1' => 'soccer_france_ligue_one',
            // Quatre championnats sans cote jusqu'ici : leurs clés existent
            // dans le catalogue The Odds API (`/sports?all=true` vérifié le
            // 16/12/2026). Sans ces lignes, l'import ne demandait jamais
            // leurs cotes.
            'EL1' => 'soccer_england_league1',
            'EL2' => 'soccer_england_league2',
            'SB' => 'soccer_italy_serie_b',
            'FL2' => 'soccer_france_ligue_two',
            'CL' => 'soccer_uefa_champs_league',
            // Ligue Conférence UEFA : clé vérifiée via GET /v4/sports le
            // 17/12/2026 (18 affiches le jour même). Sans elle, les matchs de
            // Conference League n'entraient jamais dans la base.
            'UECL' => 'soccer_uefa_europa_conference_league',
            // Coupes nationales : clés vérifiées via GET /v4/sports.
            'FAC' => 'soccer_fa_cup',
            'EFLC' => 'soccer_england_efl_cup',
            'CDR' => 'soccer_spain_copa_del_rey',
            'DFBP' => 'soccer_germany_dfb_pokal',
            'CI' => 'soccer_italy_coppa_italia',
            // Coupe de France : clé vérifiée via GET /v4/sports le 17/12/2026
            // (25 affiches rapprochées, 7 affiches ESPN sans cote).
            'CDF' => 'soccer_france_coupe_de_france',
        ],
        // Noms publiés par The Odds API => nom interne de l'équipe, par code
        // de ligue. Les noms internes Football-Data.co.uk sont souvent
        // abrégés (« Burton », « Reims ») et le rapprochement automatique
        // refusait ces variantes : les événements restaient sans cote.
        'team_aliases' => [
            // Coupe de France : noms publiés par The Odds API => équipe
            // interne (les clubs amateurs sont créés par l'import ESPN sous
            // leur nom harmonisé ; VSJB FC est le nom fournisseur du Riviera
            // FC, club né de la fusion Villefranche / Saint-Jean-Beaulieu).
            'CDF' => [
                'Nîmes Olympique' => 'Nimes',
                'Cannes' => 'AS Cannes',
                'Nice' => 'OGC Nice',
                'Toulouse' => 'Toulouse FC',
                'Stade de Reims' => 'Reims',
                'FC Rouen' => 'Rouen',
                'Aviron Bayonnais FC' => 'Bayonne',
                'Angers' => 'Angers SCO',
                'Lorient' => 'FC Lorient',
                'US Oberlauterbach' => 'Oberlauterbach',
                'Strasbourg' => 'RC Strasbourg Alsace',
                'Saint Etienne' => 'St Etienne',
                'Annecy FC' => 'Annecy',
                'Thaon' => 'ES Thaon',
                'US Quevilly-Rouen' => 'US Quevilly',
                'Cosne UCS' => 'Union Cosnoise',
                'Auxerre' => 'AJ Auxerre',
                'Brest' => 'Stade Brestois 29',
                'Le Havre' => 'Le Havre AC',
                'Paris Saint Germain' => 'Paris Saint-Germain FC',
                'Lille' => 'Lille OSC',
                'Lyon' => 'Olympique Lyonnais',
                'Marseille' => 'Olympique de Marseille',
                'VSJB FC' => 'Riviera',
            ],
            // Conference League : noms publiés par The Odds API => équipe
            // interne qui possède l'historique de résultats (évite un doublon
            // sans passé lors de la création d'un match).
            'UECL' => [
                'FC Twente Enschede' => "FC Twente '65",
                'Sint Truiden' => 'Sint-Truidense VV',
                'SC Braga' => 'Sporting Clube de Braga',
            ],
            'EL1' => [
                'Barnsley' => 'Barnsley FC',
                'Blackpool' => 'Blackpool FC',
                'Bradford City' => 'Bradford',
                'Bromley FC' => 'Bromley',
                'Burton Albion' => 'Burton',
                'Cambridge United' => 'Cambridge',
                'Doncaster Rovers' => 'Doncaster',
                'Huddersfield Town' => 'Huddersfield',
                'Leicester City' => 'Leicester',
                'Mansfield Town' => 'Mansfield',
                'Peterborough United' => 'Peterboro',
                'Plymouth Argyle' => 'Plymouth',
                'Reading' => 'Reading FC',
                'Stevenage' => 'Stevenage FC',
                'Stockport County FC' => 'Stockport',
                'Wigan Athletic' => 'Wigan',
                'Wimbledon' => 'AFC Wimbledon',
                'Wycombe Wanderers' => 'Wycombe',
            ],
            'EL2' => [
                'Accrington Stanley' => 'Accrington',
                'Barnet' => 'Barnet FC',
                'Bristol Rovers' => 'Bristol Rvs',
                'Cheltenham Town' => 'Cheltenham',
                'Colchester United' => 'Colchester',
                'Crewe Alexandra' => 'Crewe',
                'Exeter City' => 'Exeter',
                'Grimsby Town' => 'Grimsby',
                'Northampton Town' => 'Northampton',
                'Oldham Athletic' => 'Oldham',
                'Port Vale' => 'Port Vale FC',
                'Rochdale' => 'Rochdale AFC',
                'Rotherham United' => 'Rotherham',
                'Salford City' => 'Salford',
                'Shrewsbury Town' => 'Shrewsbury',
                'Swindon Town' => 'Swindon',
                'Tranmere Rovers' => 'Tranmere',
                'York City' => 'York',
            ],
            'SB' => [
                'Avellino' => 'US Avellino',
                'Catanzaro' => 'US Catanzaro',
                'Cesena' => 'Cesena FC',
                'Empoli' => 'Empoli FC',
                'Hellas Verona' => 'Verona',
                'Modena' => 'Modena FC',
                'Pisa' => 'Pisa',
                'Südtirol' => 'FC Südtirol',
                'US Catanzaro 1929' => 'US Catanzaro',
            ],
            'FL2' => [
                'Amiens SC' => 'Amiens',
                'AS Nancy' => 'Nancy',
                'AS Nancy Lorraine' => 'Nancy',
                'AS Saint-Etienne' => 'St Etienne',
                'Clermont Foot' => 'Clermont',
                'Dijon FCO' => 'Dijon',
                'EA Guingamp' => 'Guingamp',
                'FC Annecy' => 'Annecy',
                'FC Sochaux' => 'Sochaux',
                'FC Sochaux-Montbéliard' => 'Sochaux',
                'Grenoble Foot 38' => 'Grenoble',
                'Montpellier HSC' => 'Montpellier',
                'Red Star FC' => 'Red Star',
                'Rodez AF' => 'Rodez',
                'SC Bastia' => 'Bastia',
                'Stade de Reims' => 'Reims',
                'Stade Lavallois' => 'Laval',
                'Stade Lavallois MFC' => 'Laval',
                'Troyes' => 'ES Troyes AC',
                'US Boulogne' => 'Boulogne',
                'US Boulogne Côte d\'Opale' => 'Boulogne',
                'USL Dunkerque' => 'Dunkerque',
            ],
        ],
        // Une affiche absente est créée depuis l'événement (équipes, heure et
        // compétition réelles) ; ses cotes sont stockées dans le même passage.
        'create_missing_matches' => (bool) env('THE_ODDS_API_CREATE_MATCHES', true),
        'competitions' => [
            'soccer_fa_cup' => ['code' => 'FAC', 'name' => 'FA Cup', 'country' => 'England'],
            'soccer_england_efl_cup' => ['code' => 'EFLC', 'name' => 'EFL Cup', 'country' => 'England'],
            'soccer_spain_copa_del_rey' => ['code' => 'CDR', 'name' => 'Copa del Rey', 'country' => 'Spain'],
            'soccer_germany_dfb_pokal' => ['code' => 'DFBP', 'name' => 'DFB-Pokal', 'country' => 'Germany'],
            'soccer_italy_coppa_italia' => ['code' => 'CI', 'name' => 'Coppa Italia', 'country' => 'Italy'],
            'soccer_uefa_europa_conference_league' => ['code' => 'UECL', 'name' => 'UEFA Conference League', 'country' => 'Europe'],
        ],
    ],

    // Cotes Bzzoiro Sports Data (optionnel). Source gratuite : la clé donne le
    // prix consensus des bookmakers (pas le détail par bookmaker). Sans clé,
    // le service ne fait aucun appel et n'écrit aucune cote.
    'bzzoiro' => [
        'enabled' => filter_var(env('BZZOIRO_ENABLED', true), FILTER_VALIDATE_BOOL),
        'api_key' => env('BZZOIRO_API_KEY'),
        'base_url' => env('BZZOIRO_BASE_URL', 'https://sports.bzzoiro.com/api/v2'),
        'timeout' => max(5, (int) env('BZZOIRO_TIMEOUT', 20)),
        'days_ahead' => max(1, (int) env('BZZOIRO_DAYS_AHEAD', 7)),
        'max_events' => max(1, (int) env('BZZOIRO_MAX_EVENTS', 100)),
        'max_pages' => max(1, (int) env('BZZOIRO_MAX_PAGES', 3)),
    ],

    // Scores en direct gratuits (SportScore) : mis en cache côté serveur pour
    // rester sous la limite publique (~10 000 requêtes / 24 h / IP).
    'sportscore' => [
        'enabled' => filter_var(env('SPORTSCORE_ENABLED', true), FILTER_VALIDATE_BOOL),
        'base_url' => env('SPORTSCORE_BASE_URL', 'https://sportscore.com'),
        'cache_key' => env('SPORTSCORE_CACHE_KEY', 'sportscore:live:football'),
        'cache_seconds' => max(10, (int) env('SPORTSCORE_CACHE_SECONDS', 30)),
        'timeout' => max(3, (int) env('SPORTSCORE_TIMEOUT', 8)),
        'limit' => min(50, max(1, (int) env('SPORTSCORE_LIMIT', 50))),
        'src' => env('SPORTSCORE_SRC', 'pronoia'),
    ],

    // Scores en direct gratuits (ESPN scoreboard public, sans clé) : couvre
    // les grands championnats et les coupes, en complément de SportScore.
    'espn_live' => [
        'enabled' => filter_var(env('ESPN_LIVE_ENABLED', true), FILTER_VALIDATE_BOOL),
        'base_url' => env('ESPN_LIVE_BASE_URL', 'https://site.api.espn.com/apis/site/v2/sports/soccer'),
        'cache_key' => env('ESPN_LIVE_CACHE_KEY', 'espn:live:football'),
        'cache_seconds' => max(10, (int) env('ESPN_LIVE_CACHE_SECONDS', 30)),
        'timeout' => max(3, (int) env('ESPN_LIVE_TIMEOUT', 8)),
        'leagues' => [
            'PL' => 'eng.1',
            'ELC' => 'eng.2',
            'EL1' => 'eng.3',
            'EL2' => 'eng.4',
            'PD' => 'esp.1',
            'PD2' => 'esp.2',
            'SA' => 'ita.1',
            'SB' => 'ita.2',
            'BL1' => 'ger.1',
            'BL2' => 'ger.2',
            'FL1' => 'fra.1',
            'FL2' => 'fra.2',
            'OF-NL1' => 'ned.1',
            'OF-PT1' => 'por.1',
            'OF-BE1' => 'bel.1',
            'OF-TR1' => 'tur.1',
            'OF-GR1' => 'gre.1',
            'OF-CH1' => 'sui.1',
            'CL' => 'uefa.champions',
            'EL' => 'uefa.europa',
            'UECL' => 'uefa.europa.conf',
            'TDP' => 'por.taca.portugal',
            'CDF' => 'fra.coupe_de_france',
            'CDR' => 'esp.copa_del_rey',
            'CI' => 'ita.coppa_italia',
            'DFBP' => 'ger.dfb_pokal',
            'FAC' => 'eng.fa',
            'EFLC' => 'eng.league_cup',
        ],
        // Noms publiés par ESPN => nom interne (les alias des coupes dans
        // imports.espn_cups sont fusionnés automatiquement).
        'aliases' => [
            'Inter Milan' => 'FC Internazionale Milano',
            'Bayern Munich' => 'FC Bayern München',
            'Cologne' => 'FC Köln',
            'Hamburg' => 'Hamburger SV',
            'Saint-Etienne' => 'AS Saint-Étienne',
            'Paris Saint-Germain' => 'Paris Saint-Germain FC',
            'Lyon' => 'Olympique Lyonnais',
            'Brest' => 'Stade Brestois 29',
        ],
    ],

    'ai_service' => [
        'url' => env('AI_SERVICE_URL', 'http://127.0.0.1:8001'),
        'secret' => env('AI_SERVICE_SECRET'),
        // Certaines prédictions complètes (marchés étendus + historique xG)
        // dépassent 5 s : un délai trop court les rejette à tort.
        'timeout' => (int) env('AI_SERVICE_TIMEOUT', 15),
        // La validation walk-forward réentraîne plusieurs plis avant de
        // répondre; son délai est distinct de celui des prédictions.
        'training_timeout' => (int) env('AI_SERVICE_TRAINING_TIMEOUT', 1800),
    ],

];
