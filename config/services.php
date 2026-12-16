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
        'bookmakers' => array_values(array_filter(array_map(
            'trim',
            explode(',', env('THE_ODDS_API_BOOKMAKERS', 'pinnacle,bet365,unibet'))
        ))),
        // Marchés uniquement disponibles par événement (l'endpoint /odds les refuse).
        // `totals_h1` et `h2h_h1` couvrent les pronostics de mi-temps publiés.
        'event_markets' => env('THE_ODDS_API_EVENT_MARKETS', 'btts,team_totals,double_chance,totals_h1,h2h_h1'),
        // Chaque marché demandé coûte un crédit : on borne le lot.
        'event_market_max_events' => (int) env('THE_ODDS_API_EVENT_MARKET_MAX_EVENTS', 8),
        // Un run consomme jusqu'à ~73 crédits : en dessous de ce seuil, le sync
        // est ignoré et une alerte est créée au lieu d'appeler l'API.
        'min_remaining_credits' => (int) env('THE_ODDS_API_MIN_CREDITS', 100),
        'sports' => [
            'PL' => 'soccer_epl',
            'PD' => 'soccer_spain_la_liga',
            'BL1' => 'soccer_germany_bundesliga',
            'SA' => 'soccer_italy_serie_a',
            'FL1' => 'soccer_france_ligue_one',
            'CL' => 'soccer_uefa_champs_league',
            // Coupes nationales : clés vérifiées via GET /v4/sports.
            'FAC' => 'soccer_fa_cup',
            'EFLC' => 'soccer_england_efl_cup',
            'CDR' => 'soccer_spain_copa_del_rey',
            'DFBP' => 'soccer_germany_dfb_pokal',
            'CI' => 'soccer_italy_coppa_italia',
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
