<?php

$europeanHistory = [];
$seasonNames = [
    '2022-23' => '2022-2023',
    '2023-24' => '2023-2024',
    '2024-25' => '2024-2025',
    '2025-26' => '2025-2026',
    '2026-27' => '2026-2027',
];
$europeanCompetitions = [
    'belgium-pro' => [
        'base_url' => 'https://raw.githubusercontent.com/openfootball/belgium/master',
        'path' => 'be1.txt',
        'first_season' => '2023-24',
        'code' => 'OF-BE1',
        'name' => 'Pro League',
        'country' => 'Belgium',
        'timezone' => 'Europe/Brussels',
    ],
    'netherlands-eredivisie' => [
        'base_url' => 'https://raw.githubusercontent.com/openfootball/europe/master',
        'path' => 'netherlands/%s_nl1.txt',
        'first_season' => '2022-23',
        'code' => 'OF-NL1',
        'name' => 'Eredivisie',
        'country' => 'Netherlands',
        'timezone' => 'Europe/Amsterdam',
    ],
    'portugal-primeira-liga' => [
        'base_url' => 'https://raw.githubusercontent.com/openfootball/europe/master',
        'path' => 'portugal/%s_pt1.txt',
        'first_season' => '2022-23',
        'code' => 'OF-PT1',
        'name' => 'Primeira Liga',
        'country' => 'Portugal',
        'timezone' => 'Europe/Lisbon',
    ],
];
foreach ($europeanCompetitions as $key => $competition) {
    foreach ($seasonNames as $season => $seasonName) {
        if ($season < $competition['first_season']) {
            continue;
        }

        $europeanHistory[$key.'-'.$season] = [
            'base_url' => $competition['base_url'],
            'path' => str_contains($competition['path'], '%s')
                ? sprintf($competition['path'], $season)
                : $season.'/'.$competition['path'],
            'code' => $competition['code'],
            'name' => $competition['name'],
            'country' => $competition['country'],
            'timezone' => $competition['timezone'],
            'season' => $seasonName,
        ];
    }
}

return [

    /*
    |--------------------------------------------------------------------------
    | Sources de données football additionnelles
    |--------------------------------------------------------------------------
    | Chaque source est indépendante et désactivable. Aucune ne remplace
    | football-data.org ni API-Football : elles alimentent le même stockage
    | central et ne réécrivent jamais la provenance d'un match existant.
    */

    'openfootball' => [
        'enabled' => filter_var(env('OPENFOOTBALL_ENABLED', true), FILTER_VALIDATE_BOOL),
        'base_url' => env('OPENFOOTBALL_BASE_URL', 'https://raw.githubusercontent.com/openfootball/football.json/master'),
        'timeout' => (int) env('OPENFOOTBALL_TIMEOUT', 20),

        // Saisons disponibles dans le dépôt (dossiers). La saison demandée doit
        // exister : aucun dossier n'est inventé.
        'seasons' => ['2025-26'],

        /*
        | Fichier du dépôt => code de compétition interne. Les codes déjà
        | utilisés par football-data.org (PL, PD, BL1, SA, FL1) sont réutilisés
        | afin que la déduplication inter-fournisseurs fonctionne. Les autres
        | reçoivent un code préfixé pour ne jamais collisionner avec les ids
        | API-Football.
        */
        'competitions' => [
            'en.1.json' => ['code' => 'PL', 'name' => 'Premier League', 'country' => 'England'],
            'es.1.json' => ['code' => 'PD', 'name' => 'La Liga', 'country' => 'Spain'],
            'de.1.json' => ['code' => 'BL1', 'name' => 'Bundesliga', 'country' => 'Germany'],
            'it.1.json' => ['code' => 'SA', 'name' => 'Serie A', 'country' => 'Italy'],
            'fr.1.json' => ['code' => 'FL1', 'name' => 'Ligue 1', 'country' => 'France'],
            'nl.1.json' => ['code' => 'OF-NL1', 'name' => 'Eredivisie', 'country' => 'Netherlands'],
            'pt.1.json' => ['code' => 'OF-PT1', 'name' => 'Primeira Liga', 'country' => 'Portugal'],
            'be.1.json' => ['code' => 'OF-BE1', 'name' => 'Pro League', 'country' => 'Belgium'],
            'tr.1.json' => ['code' => 'OF-TR1', 'name' => 'Süper Lig', 'country' => 'Turkey'],
            'gr.1.json' => ['code' => 'OF-GR1', 'name' => 'Super League', 'country' => 'Greece'],
        ],
    ],

    'openfootball_world' => [
        'enabled' => filter_var(env('OPENFOOTBALL_WORLD_ENABLED', true), FILTER_VALIDATE_BOOL),
        'base_url' => env('OPENFOOTBALL_WORLD_BASE_URL', 'https://raw.githubusercontent.com/openfootball/world/master'),
        'timeout' => (int) env('OPENFOOTBALL_WORLD_TIMEOUT', 20),

        /*
        | Fichiers Football.TXT vérifiés dans le dépôt. Ajouter une entrée
        | revient à ajouter une compétition ; aucun chemin n'est deviné.
        */
        'leagues' => [
            'senegal-2025-26' => [
                'path' => 'africa/senegal/2025-26_sn1.txt',
                'code' => 'SN1',
                'name' => 'Ligue 1 Sénégal',
                'country' => 'Senegal',
                'season' => '2025-2026',
            ],
            'senegal-2024-25' => [
                'path' => 'africa/senegal/2024-25_sn1.txt',
                'code' => 'SN1',
                'name' => 'Ligue 1 Sénégal',
                'country' => 'Senegal',
                'season' => '2024-2025',
            ],

            ...$europeanHistory,

            'facup-2018-19' => ['path'=>'2018-19/facup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'FAC','name'=>'FA Cup','country'=>'England','season'=>'2018-2019','cross_league_teams'=>true],
            'facup-2019-20' => ['path'=>'2019-20/facup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'FAC','name'=>'FA Cup','country'=>'England','season'=>'2019-2020','cross_league_teams'=>true],
            'facup-2020-21' => ['path'=>'2020-21/facup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'FAC','name'=>'FA Cup','country'=>'England','season'=>'2020-2021','cross_league_teams'=>true],
            'facup-2021-22' => ['path'=>'2021-22/facup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'FAC','name'=>'FA Cup','country'=>'England','season'=>'2021-2022','cross_league_teams'=>true],
            'facup-2022-23' => ['path'=>'2022-23/facup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'FAC','name'=>'FA Cup','country'=>'England','season'=>'2022-2023','cross_league_teams'=>true],
            'facup-2023-24' => ['path'=>'2023-24/facup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'FAC','name'=>'FA Cup','country'=>'England','season'=>'2023-2024','cross_league_teams'=>true],
            'facup-2024-25' => ['path'=>'2024-25/facup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'FAC','name'=>'FA Cup','country'=>'England','season'=>'2024-2025','cross_league_teams'=>true],
            'eflcup-2018-19' => ['path'=>'2018-19/eflcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'EFLC','name'=>'EFL Cup','country'=>'England','season'=>'2018-2019','cross_league_teams'=>true],
            'eflcup-2019-20' => ['path'=>'2019-20/eflcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'EFLC','name'=>'EFL Cup','country'=>'England','season'=>'2019-2020','cross_league_teams'=>true],
            'eflcup-2020-21' => ['path'=>'2020-21/eflcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'EFLC','name'=>'EFL Cup','country'=>'England','season'=>'2020-2021','cross_league_teams'=>true],
            'eflcup-2021-22' => ['path'=>'2021-22/eflcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'EFLC','name'=>'EFL Cup','country'=>'England','season'=>'2021-2022','cross_league_teams'=>true],
            'eflcup-2022-23' => ['path'=>'2022-23/eflcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'EFLC','name'=>'EFL Cup','country'=>'England','season'=>'2022-2023','cross_league_teams'=>true],
            'eflcup-2023-24' => ['path'=>'2023-24/eflcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'EFLC','name'=>'EFL Cup','country'=>'England','season'=>'2023-2024','cross_league_teams'=>true],
            'eflcup-2024-25' => ['path'=>'2024-25/eflcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/england/master','code'=>'EFLC','name'=>'EFL Cup','country'=>'England','season'=>'2024-2025','cross_league_teams'=>true],
            'copadelrey-2020-21' => ['path'=>'2020-21/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/espana/master','code'=>'CDR','name'=>'Copa del Rey','country'=>'Spain','season'=>'2020-2021','cross_league_teams'=>true],
            'copadelrey-2021-22' => ['path'=>'2021-22/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/espana/master','code'=>'CDR','name'=>'Copa del Rey','country'=>'Spain','season'=>'2021-2022','cross_league_teams'=>true],
            'copadelrey-2022-23' => ['path'=>'2022-23/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/espana/master','code'=>'CDR','name'=>'Copa del Rey','country'=>'Spain','season'=>'2022-2023','cross_league_teams'=>true],
            'copadelrey-2023-24' => ['path'=>'2023-24/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/espana/master','code'=>'CDR','name'=>'Copa del Rey','country'=>'Spain','season'=>'2023-2024','cross_league_teams'=>true],
            'copadelrey-2024-25' => ['path'=>'2024-25/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/espana/master','code'=>'CDR','name'=>'Copa del Rey','country'=>'Spain','season'=>'2024-2025','cross_league_teams'=>true],
            'coppa-2020-21' => ['path'=>'2020-21/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/italy/master','code'=>'CI','name'=>'Coppa Italia','country'=>'Italy','season'=>'2020-2021','cross_league_teams'=>true],
            'coppa-2021-22' => ['path'=>'2021-22/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/italy/master','code'=>'CI','name'=>'Coppa Italia','country'=>'Italy','season'=>'2021-2022','cross_league_teams'=>true],
            'coppa-2022-23' => ['path'=>'2022-23/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/italy/master','code'=>'CI','name'=>'Coppa Italia','country'=>'Italy','season'=>'2022-2023','cross_league_teams'=>true],
            'coppa-2023-24' => ['path'=>'2023-24/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/italy/master','code'=>'CI','name'=>'Coppa Italia','country'=>'Italy','season'=>'2023-2024','cross_league_teams'=>true],
            'coppa-2024-25' => ['path'=>'2024-25/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/italy/master','code'=>'CI','name'=>'Coppa Italia','country'=>'Italy','season'=>'2024-2025','cross_league_teams'=>true],
            'dfbpokal-2018-19' => ['path'=>'2018-19/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/deutschland/master','code'=>'DFBP','name'=>'DFB-Pokal','country'=>'Germany','season'=>'2018-2019','cross_league_teams'=>true],
            'dfbpokal-2019-20' => ['path'=>'2019-20/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/deutschland/master','code'=>'DFBP','name'=>'DFB-Pokal','country'=>'Germany','season'=>'2019-2020','cross_league_teams'=>true],
            'dfbpokal-2020-21' => ['path'=>'2020-21/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/deutschland/master','code'=>'DFBP','name'=>'DFB-Pokal','country'=>'Germany','season'=>'2020-2021','cross_league_teams'=>true],
            'dfbpokal-2021-22' => ['path'=>'2021-22/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/deutschland/master','code'=>'DFBP','name'=>'DFB-Pokal','country'=>'Germany','season'=>'2021-2022','cross_league_teams'=>true],
            'dfbpokal-2022-23' => ['path'=>'2022-23/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/deutschland/master','code'=>'DFBP','name'=>'DFB-Pokal','country'=>'Germany','season'=>'2022-2023','cross_league_teams'=>true],
            'dfbpokal-2023-24' => ['path'=>'2023-24/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/deutschland/master','code'=>'DFBP','name'=>'DFB-Pokal','country'=>'Germany','season'=>'2023-2024','cross_league_teams'=>true],
            'dfbpokal-2024-25' => ['path'=>'2024-25/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/deutschland/master','code'=>'DFBP','name'=>'DFB-Pokal','country'=>'Germany','season'=>'2024-2025','cross_league_teams'=>true],
            'dfbpokal-2025-26' => ['path'=>'2025-26/cup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/deutschland/master','code'=>'DFBP','name'=>'DFB-Pokal','country'=>'Germany','season'=>'2025-2026','cross_league_teams'=>true],
            // Coupes et championnats Super League / Süper Lig disponibles dans openfootball/europe
            'turkey-cup-2024-25' => ['path'=>'turkey/2024-25_trcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/europe/master','code'=>'TRCUP','name'=>'Türkiye Kupası','country'=>'Turkey','season'=>'2024-2025','timezone'=>'Europe/Istanbul','cross_league_teams'=>true],
            'switzerland-cup-2023-24' => ['path'=>'switzerland/2023-24_chcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/europe/master','code'=>'CHCUP','name'=>'Schweizer Cup','country'=>'Switzerland','season'=>'2023-2024','timezone'=>'Europe/Zurich','cross_league_teams'=>true],
            'switzerland-cup-2024-25' => ['path'=>'switzerland/2024-25_chcup.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/europe/master','code'=>'CHCUP','name'=>'Schweizer Cup','country'=>'Switzerland','season'=>'2024-2025','timezone'=>'Europe/Zurich','cross_league_teams'=>true],
            'turkey-super-2026-27' => ['path'=>'turkey/2026-27_tr1.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/europe/master','code'=>'OF-TR1','name'=>'Süper Lig','country'=>'Turkey','season'=>'2026-2027','timezone'=>'Europe/Istanbul'],
            'switzerland-super-2026-27' => ['path'=>'switzerland/2026-27_ch1.txt','base_url'=>'https://raw.githubusercontent.com/openfootball/europe/master','code'=>'OF-CH1','name'=>'Super League (Suisse)','country'=>'Switzerland','season'=>'2026-2027','timezone'=>'Europe/Zurich'],

            // Calendrier complet du Championship 2026-27 (552 matchs, joués et
            // à venir, avec l'heure de coup d'envoi). C'est la source de
            // calendrier ELC qui manquait à la génération des pronostics.
            'championship-2026-27' => [
                'path' => '2026-27/2-championship.txt',
                'base_url' => 'https://raw.githubusercontent.com/openfootball/england/master',
                'code' => 'ELC',
                'name' => 'Championship',
                'country' => 'England',
                'season' => '2026-2027',
                'cross_league_teams' => true,
                // Noms publiés dans le dépôt => nom interne déjà connu.
                'team_aliases' => [
                    'Birmingham City FC' => 'Birmingham',
                    'Blackburn Rovers FC' => 'Blackburn',
                    'Bolton Wanderers FC' => 'Bolton',
                    'Cardiff City FC' => 'Cardiff',
                    'Charlton Athletic FC' => 'Charlton',
                    'Derby County FC' => 'Derby',
                    'Leicester City FC' => 'Leicester',
                    'Lincoln City FC' => 'Lincoln',
                    'Oxford United FC' => 'Oxford',
                    'Preston North End FC' => 'Preston',
                    'Queens Park Rangers FC' => 'QPR',
                    'Sheffield Wednesday FC' => 'Sheffield Weds',
                    'Wolverhampton Wanderers FC' => 'Wolves',
                ],
            ],
        ],
    ],

    /*
    | TheSportsDB : horaires de coup d'envoi publiés en UTC (`strTimestamp`)
    | pour les compétitions dont le calendrier texte ne fournit pas d'heure.
    | La clé de test publique est limitée en débit : un appel par journée,
    | espacé de quelques secondes.
    */
    'thesportsdb' => [
        'enabled' => filter_var(env('THESPORTSDB_ENABLED', true), FILTER_VALIDATE_BOOL),
        'base_url' => env('THESPORTSDB_BASE_URL', 'https://www.thesportsdb.com/api/v1/json'),
        'api_key' => env('THESPORTSDB_API_KEY', '123'),
        'timeout' => (int) env('THESPORTSDB_TIMEOUT', 25),
        'pause_ms' => (int) env('THESPORTSDB_PAUSE_MS', 2500),
        'retry_pause_ms' => (int) env('THESPORTSDB_RETRY_PAUSE_MS', 20000),
        // Chaque journée téléchargée est conservée : le quota gratuit ne
        // supporte pas de relire 46 journées à chaque exécution.
        'cache_path' => env('THESPORTSDB_CACHE_PATH', storage_path('app/thesportsdb')),

        'leagues' => [
            'ELC' => [
                'id' => 4329,
                'season' => '2026-2027',
                'rounds' => 46,
                // Noms publiés par TheSportsDB => nom interne déjà connu.
                // Les autres noms sont résolus par les alias existants.
                'team_aliases' => [
                    'Birmingham City' => 'Birmingham',
                    'Blackburn Rovers' => 'Blackburn',
                    'Bolton Wanderers' => 'Bolton',
                    'Cardiff City' => 'Cardiff',
                    'Charlton Athletic' => 'Charlton',
                    'Coventry City' => 'Coventry City FC',
                    'Derby County' => 'Derby',
                    'Hull City' => 'Hull City AFC',
                    'Ipswich Town' => 'Ipswich Town FC',
                    'Leicester City' => 'Leicester',
                    'Lincoln City' => 'Lincoln',
                    'Oxford United' => 'Oxford',
                    'Preston North End' => 'Preston',
                    'Queens Park Rangers' => 'QPR',
                    'Sheffield Wednesday' => 'Sheffield Weds',
                    'Wolverhampton Wanderers' => 'Wolves',
                ],
            ],
        ],

        /*
        | Championnats sans calendrier complet dans Football-Data.co.uk
        | (`fixtures.csv` ne publie que quelques jours à l'avance). TheSportsDB
        | fournit les tours restants de la saison, avec l'heure UTC publiée.
        | Les alias ramènent les noms TheSportsDB vers les noms internes créés
        | par l'import Football-Data.co.uk.
        */
        'fixture_leagues' => [
            'EL1' => [
                'id' => 4396,
                'season' => '2026-2027',
                'rounds' => 46,
                'code' => 'EL1',
                'name' => 'League One',
                'country' => 'England',
                'team_aliases' => [
                    'Cambridge United' => 'Cambridge',
                    'Leicester City' => 'Leicester',
                    'Wigan Athletic' => 'Wigan',
                    'Peterborough United' => 'Peterboro',
                    'Luton Town' => 'Luton',
                    'Huddersfield Town' => 'Huddersfield',
                    'Burton Albion' => 'Burton',
                    'Plymouth Argyle' => 'Plymouth',
                    'Mansfield Town' => 'Mansfield',
                    'Wycombe Wanderers' => 'Wycombe',
                    'Doncaster Rovers' => 'Doncaster',
                    'Bradford City' => 'Bradford',
                    'Stockport County' => 'Stockport',
                    'Rotherham United' => 'Rotherham',
                    'Exeter City' => 'Exeter',
                    'Northampton Town' => 'Northampton',
                ],
            ],
            'EL2' => [
                'id' => 4397,
                'season' => '2026-2027',
                'rounds' => 46,
                'code' => 'EL2',
                'name' => 'League Two',
                'country' => 'England',
                'team_aliases' => [
                    'Crewe Alexandra' => 'Crewe',
                    'Salford City' => 'Salford',
                    'Northampton Town' => 'Northampton',
                    'Exeter City' => 'Exeter',
                    'Cambridge United' => 'Cambridge',
                    'Bristol Rovers' => 'Bristol Rvs',
                    'Shrewsbury Town' => 'Shrewsbury',
                    'Cheltenham Town' => 'Cheltenham',
                    'Rotherham United' => 'Rotherham',
                    'Swindon Town' => 'Swindon',
                    'Tranmere Rovers' => 'Tranmere',
                    'Accrington Stanley' => 'Accrington',
                    'Colchester United' => 'Colchester',
                    'Grimsby Town' => 'Grimsby',
                    'Oldham Athletic' => 'Oldham',
                    'York City' => 'York',
                    'Harrogate Town' => 'Harrogate',
                ],
            ],
            'SB' => [
                'id' => 4394,
                'season' => '2026-2027',
                'rounds' => 38,
                'code' => 'SB',
                'name' => 'Serie B',
                'country' => 'Italy',
                'team_aliases' => [
                    'Hellas Verona' => 'Verona',
                    'Frosinone' => 'Frosinone Calcio',
                    'Südtirol' => 'FC Südtirol',
                    'Modena' => 'Modena FC',
                    'Empoli' => 'Empoli FC',
                    'Cesena' => 'Cesena FC',
                    'Avellino' => 'US Avellino',
                    'Catanzaro' => 'US Catanzaro',
                    'Arezzo' => 'US Arezzo',
                    'Monza' => 'AC Monza',
                    'Venezia' => 'Venezia FC',
                ],
            ],
            'FL2' => [
                'id' => 4401,
                'season' => '2026-2027',
                'rounds' => 34,
                'code' => 'FL2',
                'name' => 'Ligue 2',
                'country' => 'France',
                'team_aliases' => [
                    'Stade de Reims' => 'Reims',
                    'Clermont Foot' => 'Clermont',
                    'Nancy Lorraine' => 'Nancy',
                    'Saint-Étienne' => 'St Etienne',
                    'Troyes' => 'ES Troyes AC',
                    'Amiens SC' => 'Amiens',
                ],
            ],
        ],

        /*
        | Coupes nationales sans calendrier dans les dépôts openfootball :
        | TheSportsDB publie les tours publiés par les ligues (Copa del Rey,
        | Coppa Italia) avec date, heure UTC, score et identifiant d'événement.
        | Les tours listés couvrent le tour courant et les suivants ; un tour
        | déjà téléchargé reste en cache pour épargner la clé publique.
        */
        'cups' => [
            'CDR' => [
                'id' => 4483,
                'season' => '2026-2027',
                'rounds' => [32, 16, 8, 4, 2],
                'code' => 'CDR',
                'name' => 'Copa del Rey',
                'country' => 'Spain',
                'team_aliases' => [
                    'Real Zaragoza' => 'Zaragoza',
                    'Cartagena' => 'FC Cartagena',
                    'Antequera' => 'Antequera CF',
                    'Deportivo de A Coruña' => 'RC Deportivo La Coruña',
                    'Sant Andreu' => 'UE Sant Andreu',
                    'Zamora' => 'Zamora CF',
                    'FC Andorra' => 'Andorra',
                    'Sporting de Gijón' => 'Sporting Gijón',
                ],
            ],
            'CI' => [
                'id' => 4506,
                'season' => '2026-2027',
                'rounds' => [16, 8, 4, 2],
                'code' => 'CI',
                'name' => 'Coppa Italia',
                'country' => 'Italy',
                'team_aliases' => [
                    'Hellas Verona' => 'Verona',
                ],
            ],
            // Türkiye Kupası : seules les saisons publiées par TheSportsDB
            // sont lues, tour par tour. Le tour 0 (préliminaire) est permis.
            'TRCUP' => [
                'id' => 4960,
                'season' => '2026-2027',
                'rounds' => [1, 2, 3],
                // Les tours absents (4 à 30) sont sondés automatiquement :
                // un tour publié par TheSportsDB est repris sans modifier
                // ce fichier. Un tour vide est re-testé après quelques heures.
                'discover_rounds_until' => 30,
                'code' => 'TRCUP',
                'name' => 'Türkiye Kupası',
                'country' => 'Turkey',
            ],
            // Greek Football Cup (Kypello Elladas) : tours 0 à 5 et tour 16
            // (quarts de finale du 23/12/2026).
            'GRCUP' => [
                'id' => 5830,
                'season' => '2026-2027',
                'rounds' => [0, 1, 2, 3, 4, 5, 16],
                'discover_rounds_until' => 30,
                'code' => 'GRCUP',
                'name' => 'Greek Football Cup',
                'country' => 'Greece',
            ],
        ],
    ],

    /*
    | ESPN scoreboard public (sans clé) : coupes nationales absentes des
    | autres sources (Taça de Portugal, Coupe de France). Les alias ramènent
    | les noms ESPN vers l'équipe interne qui possède l'historique de résultats,
    | afin que le modèle travaille sur un club déjà connu (pas un doublon vide).
    */
    'espn_cups' => [
        'enabled' => filter_var(env('ESPN_CUPS_ENABLED', true), FILTER_VALIDATE_BOOL),
        'base_url' => env('ESPN_SOCCER_BASE_URL', 'https://site.api.espn.com/apis/site/v2/sports/soccer'),
        'timeout' => (int) env('ESPN_CUPS_TIMEOUT', 20),
        'competitions' => [
            'TDP' => [
                'slug' => 'por.taca.portugal',
                'name' => 'Taça de Portugal',
                'country' => 'Portugal',
                'aliases' => [
                    'FC Porto' => 'FC Porto',
                    'Benfica' => 'Sport Lisboa e Benfica',
                    'Tondela' => 'CD Tondela',
                ],
            ],
            'UECL' => [
                'slug' => 'uefa.europa.conf',
                'name' => 'UEFA Conference League',
                'country' => 'Europe',
                'aliases' => [
                    // Noms publiés par ESPN => équipe interne qui porte
                    // l'historique et la ligne créée par The Odds API.
                    'Ajax Amsterdam' => 'Ajax',
                    'Getafe' => 'Getafe CF',
                    'AS Monaco' => 'AS Monaco FC',
                    'Lincoln Red Imps' => 'Lincoln Red Imps FC',
                    'Atalanta' => 'Atalanta BC',
                    'Mjällby AIF' => 'Mjällby AIF',
                    'Borac Banja Luka' => 'FK Borac Banja Luka',
                    'Braga' => 'Sporting Clube de Braga',
                    'Egnatia' => 'KF Egnatia',
                    'CSKA Sofia' => 'PFC CSKA Sofia',
                    'Sint-Truidense' => 'Sint-Truidense VV',
                    'FC Nordsjælland' => 'FC Nordsjaelland',
                    'FC Twente' => "FC Twente '65",
                    'Kairat Almaty' => 'FC Kairat',
                    "Inter D'Escaldes" => "Inter Club d'Escaldes",
                    'AGF' => 'AGF Aarhus',
                    'Jablonec' => 'FK Jablonec',
                    'Iberia 1999' => 'FC Iberia 1999',
                    'KAA Gent' => 'Gent',
                    'Kauno Zalgiris' => 'FK Kauno Žalgiris',
                    'Pafos' => 'Pafos FC',
                    'Heart of Midlothian' => 'Hearts',
                    'Brighton & Hove Albion' => 'Brighton & Hove Albion FC',
                    'F.C. København' => 'FC Copenhagen',
                ],
            ],
            'CDF' => [
                'slug' => 'fra.coupe_de_france',
                'name' => 'Coupe de France',
                'country' => 'France',
                'aliases' => [
                    // Clubs déjà présents en Ligue 1 / Ligue 2 : le modèle
                    // réutilise leur historique de championnat.
                    'Lyon' => 'Olympique Lyonnais',
                    'Marseille' => 'Olympique de Marseille',
                    'Paris Saint-Germain' => 'Paris Saint-Germain FC',
                    'Lille' => 'Lille OSC',
                    'AS Monaco' => 'AS Monaco FC',
                    'Nice' => 'OGC Nice',
                    'Strasbourg' => 'RC Strasbourg Alsace',
                    'Stade Rennais' => 'Stade Rennais FC 1901',
                    'Lens' => 'Racing Club de Lens',
                    'Brest' => 'Stade Brestois 29',
                    'Toulouse' => 'Toulouse FC',
                    'Lorient' => 'FC Lorient',
                    'Angers' => 'Angers SCO',
                    'Stade de Reims' => 'Reims',
                    'Clermont Foot' => 'Clermont',
                    'Saint-Étienne' => 'St Etienne',
                    'Troyes' => 'ES Troyes AC',
                    'Le Mans' => 'Le Mans FC',
                    'Red Star FC 93' => 'Red Star',
                    'AS Nancy Lorraine' => 'Nancy',
                    'Rodez Aveyron' => 'Rodez',
                    'Pau' => 'Pau FC',
                    'SC Amiens' => 'Amiens',
                    'Stade Laval' => 'Laval',
                    'Dijon FCO' => 'Dijon',
                    'Chamois Niortais FC' => 'Niort',
                    // Clubs de divisions inférieures : noms harmonisés avec
                    // The Odds API pour éviter deux fiches pour un même club.
                    'Chateaubriant' => 'Châteaubriant',
                    'Versailles 78' => 'FC Versailles',
                    'Pontarlier' => 'CA Pontarlier',
                    'Castanet' => 'US Castanet',
                    'Epinal' => 'SAS Épinal',
                    'FC Chambly' => 'FC Chambly Oise',
                    'Pays de Saint-Omer' => 'US Saint-Omer',
                    'Saint-Omer' => 'US Saint-Omer',
                    'Saint-Pierre Milizac' => 'La Saint-Pierre Milizac',
                    'Saint-Pryvé Saint Hilaire' => 'Saint-Pryvé Saint-Hilaire',
                    "St-Ouen L'Aumone" => "Saint-Ouen-l'Aumône",
                    'Racing Besancon' => 'Racing Besançon',
                    'Saint-Brieuc' => 'Stade Briochin',
                    'Chambéry SF' => 'Chambéry Savoie',
                    'Lyon-la-Duchere' => 'Lyon-Duchère',
                ],
                // Journées déjà jouées relevées sur l'API ESPN (32es de finale
                // à la finale des saisons 2022-23 à 2025-26, plus les tours
                // antérieurs de 2026-27). Import ponctuel avec --include-history.
                'history_dates' => [
                    '2023-01-06', '2023-01-07', '2023-01-08', '2023-01-14',
                    '2023-01-20', '2023-01-21', '2023-01-22', '2023-02-08',
                    '2023-02-09', '2023-02-28', '2023-03-01', '2023-04-05',
                    '2023-04-06', '2023-04-29',
                    '2024-01-05', '2024-01-06', '2024-01-07', '2024-01-19',
                    '2024-01-20', '2024-01-21', '2024-01-24', '2024-02-06',
                    '2024-02-07', '2024-02-08', '2024-02-27', '2024-02-28',
                    '2024-02-29', '2024-03-13', '2024-04-02', '2024-04-03',
                    '2024-05-25',
                    '2024-12-20', '2024-12-21', '2024-12-22', '2025-01-14',
                    '2025-01-15', '2025-01-22', '2025-02-04', '2025-02-05',
                    '2025-02-06', '2025-02-25', '2025-02-26', '2025-04-01',
                    '2025-04-02', '2025-05-24',
                    '2025-12-19', '2025-12-20', '2025-12-21', '2026-01-10',
                    '2026-01-11', '2026-01-13', '2026-02-03', '2026-02-04',
                    '2026-02-05', '2026-03-03', '2026-03-04', '2026-03-05',
                    '2026-04-21', '2026-04-22', '2026-05-22',
                    '2026-11-04', '2026-11-06', '2026-11-12', '2026-11-13',
                    '2026-11-14', '2026-11-15', '2026-11-27', '2026-11-28',
                    '2026-11-29',
                ],
            ],
            'EFLT' => [
                'slug' => 'eng.trophy',
                'code' => 'EFLT',
                'name' => 'EFL Trophy',
                'country' => 'England',
                'season' => '2026-2027',
                'cross_league_teams' => true,
            ],
        ],
    ],

    'statsbomb' => [
        'enabled' => filter_var(env('STATSBOMB_ENABLED', true), FILTER_VALIDATE_BOOL),
        'base_url' => env('STATSBOMB_BASE_URL', 'https://raw.githubusercontent.com/statsbomb/open-data/master/data'),
        'timeout' => (int) env('STATSBOMB_TIMEOUT', 60),
        // Un fichier d'événements pèse plusieurs mégaoctets : une coupure
        // réseau ne doit pas annuler tout l'import.
        'retry_attempts' => (int) env('STATSBOMB_RETRY_ATTEMPTS', 3),
        'retry_pause_ms' => (int) env('STATSBOMB_RETRY_PAUSE_MS', 1500),
        'import_stats' => filter_var(env('STATSBOMB_IMPORT_STATS', true), FILTER_VALIDATE_BOOL),
        'stats_limit' => (int) env('STATSBOMB_STATS_LIMIT', 25),
        // Fichiers d'événements mis en cache hors Git (licence : pas de
        // redistribution). Évite de retélécharger plusieurs Go à chaque lot.
        'cache_path' => env('STATSBOMB_CACHE_PATH', storage_path('app/statsbomb-cache')),

        /*
        | Couples compétition/saison réellement présents dans competitions.json.
        | Aucune saison n'est supposée disponible : un couple absent renvoie une
        | erreur explicite au lieu d'un import vide silencieux.
        */
        'seasons' => [
            ['competition_id' => 2, 'season_id' => 27, 'code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'season' => '2015-2016'],
        ],
    ],

    /*
    | Football-Data.co.uk : résultats, scores à la pause, tirs, corners,
    | fautes, cartons et cotes de clôture 1N2 / Plus-Moins 2,5.
    |
    | Un fichier par compétition et par saison. Seules les saisons utiles aux
    | compétitions déjà présentes sont listées : télécharger tous les
    | championnats depuis 1993 n'apporterait rien au moteur.
    */
    'football_data_uk' => [
        'enabled' => filter_var(env('FOOTBALL_DATA_UK_ENABLED', true), FILTER_VALIDATE_BOOL),
        'base_url' => env('FOOTBALL_DATA_UK_BASE_URL', 'https://www.football-data.co.uk/mmz4281'),
        'timeout' => (int) env('FOOTBALL_DATA_UK_TIMEOUT', 45),

        /*
        | Le site tombe parfois en panne de DNS quelques secondes (cURL 6) :
        | une seule tentative suffisait à perdre le relevé du jour. Les
        | tentatives sont propres à cette source.
        */
        'retries' => (int) env('FOOTBALL_DATA_UK_RETRIES', 3),
        'retry_delay_ms' => (int) env('FOOTBALL_DATA_UK_RETRY_DELAY_MS', 1500),
        'user_agent' => env('FOOTBALL_DATA_UK_USER_AGENT', 'Mozilla/5.0 (compatible; PRONO-IA/1.0)'),
        'cache_path' => env('FOOTBALL_DATA_UK_CACHE_PATH', storage_path('app/football-data-uk')),

        /*
        | Matchs à venir avec cotes 1N2 / Plus-Moins 2,5 (fichier `fixtures.csv`).
        | Le fichier est réécrit le vendredi après-midi et le mardi midi : il n'est
        | mis en cache que quelques minutes, et les cotes sont écrites en
        | non-closing pour alimenter le blend marché sans quota API.
        */
        'fixtures_url' => env('FOOTBALL_DATA_UK_FIXTURES_URL', 'https://www.football-data.co.uk/fixtures.csv'),
        'fixtures_cache_ttl' => (int) env('FOOTBALL_DATA_UK_FIXTURES_CACHE_TTL', 900),
        // Les fichiers de résultats évoluent le soir des rencontres : un cache
        // de deux heures évite de conserver SCHEDULED un match déjà joué.
        'results_cache_ttl' => (int) env('FOOTBALL_DATA_UK_RESULTS_CACHE_TTL', 7200),
        // Divisions retenues pour les matchs à venir (vide = toutes celles ci-dessous).
        'fixtures_divisions' => array_values(array_filter(array_map('trim', explode(',', (string) env('FOOTBALL_DATA_UK_FIXTURES_DIVISIONS', ''))))),

        'seasons' => ['2627', '2526'],

        // Codes de division tels que publiés => compétition interne.
        'competitions' => [
            'E0' => ['code' => 'PL', 'name' => 'Premier League', 'country' => 'England'],
            // Championship : le code interne partagé avec football-data.org
            // (ELC) évite deux compétitions pour un même championnat lors de la
            // déduplication inter-fournisseurs.
            'E1' => ['code' => 'ELC', 'name' => 'Championship', 'country' => 'England'],
            'E2' => ['code' => 'EL1', 'name' => 'League One', 'country' => 'England'],
            'E3' => ['code' => 'EL2', 'name' => 'League Two', 'country' => 'England'],
            'SP1' => ['code' => 'PD', 'name' => 'Primera Division', 'country' => 'Spain'],
            // Deuxième division espagnole : code interne distinct de PD pour ne
            // jamais fusionner un club de Segunda avec son homologue de Liga.
            'SP2' => ['code' => 'PD2', 'name' => 'Segunda División', 'country' => 'Spain'],
            'I1' => ['code' => 'SA', 'name' => 'Serie A', 'country' => 'Italy'],
            'I2' => ['code' => 'SB', 'name' => 'Serie B', 'country' => 'Italy'],
            'D1' => ['code' => 'BL1', 'name' => 'Bundesliga', 'country' => 'Germany'],
            'D2' => ['code' => 'BL2', 'name' => '2. Bundesliga', 'country' => 'Germany'],
            'F1' => ['code' => 'FL1', 'name' => 'Ligue 1', 'country' => 'France'],
            'F2' => ['code' => 'FL2', 'name' => 'Ligue 2', 'country' => 'France'],
            'N1' => ['code' => 'OF-NL1', 'name' => 'Eredivisie', 'country' => 'Netherlands'],
            'P1' => ['code' => 'OF-PT1', 'name' => 'Primeira Liga', 'country' => 'Portugal'],
            'B1' => ['code' => 'OF-BE1', 'name' => 'Pro League', 'country' => 'Belgium'],
            'T1' => ['code' => 'OF-TR1', 'name' => 'Süper Lig', 'country' => 'Turkey'],
            'G1' => ['code' => 'OF-GR1', 'name' => 'Super League', 'country' => 'Greece'],
        ],
    ],

    // OpenLigaDB complète le calendrier de 2. Bundesliga lorsque les sources
    // CSV et OpenFootball ne publient pas encore la saison courante.
    'openligadb' => [
        'enabled' => filter_var(env('OPENLIGADB_ENABLED', true), FILTER_VALIDATE_BOOL),
        'base_url' => env('OPENLIGADB_BASE_URL', 'https://api.openligadb.de'),
        'timeout' => (int) env('OPENLIGADB_TIMEOUT', 25),
        'live_timeout' => (int) env('OPENLIGADB_LIVE_TIMEOUT', 5),
        'live_lookback_hours' => (int) env('OPENLIGADB_LIVE_LOOKBACK_HOURS', 4),
        'live_lead_minutes' => (int) env('OPENLIGADB_LIVE_LEAD_MINUTES', 10),
        'live_match_limit' => (int) env('OPENLIGADB_LIVE_MATCH_LIMIT', 30),
        'leagues' => [
            'bl2' => [
                'shortcut' => 'bl2',
                'code' => 'BL2',
                'name' => '2. Bundesliga',
                'country' => 'Germany',
                'seasons' => [2026],
            ],
        ],
    ],
];
