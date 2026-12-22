<?php

namespace App\Console\Commands;

use App\Services\Deduplication\TeamAndMatchMergeService;
use App\Services\FootballData\FootballDataService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MergeDuplicateTeamsCommand extends Command
{
    protected $signature = 'oracle:merge-duplicate-teams
        {--dry-run : Affiche le plan sans modifier la base}
        {--similar-names : Détecte aussi les équipes créées pour la même affiche sous deux noms (ex. Feyenoord / Feyenoord Rotterdam)}
        {--competition= : Limite la fusion des rencontres à ce code de championnat (ex. ELC)}';

    protected $description = 'Fusionne les équipes en doublon et les rencontres dupliquées qui en découlent.';

    /**
     * Identités en double observées dans les imports. La clé est l'équipe à
     * absorber, la valeur l'équipe canonique conservée (nom complet, source
     * football-data.org/manual, porteuse des prédictions).
     *
     * Les 11 groupes de noms (Monaco, Real Madrid, Manchester City, etc.) sont
     * complétés par les noms abrégés du fournisseur football-data-uk
     * (Inter, Lens, Man City, etc.), qui dupliquaient les mêmes affiches.
     *
     * @var array<int,int>
     */
    private const TEAM_MAP = [
        // Serie A
        156 => 3,   // Inter -> FC Internazionale Milano
        162 => 4,   // Fiorentina -> ACF Fiorentina
        158 => 7,   // Genoa -> Genoa CFC
        161 => 58,  // Bologna -> Bologna FC 1909
        160 => 51,  // Sassuolo -> US Sassuolo Calcio
        157 => 43,  // Udinese -> Udinese Calcio
        159 => 16,  // Frosinone -> Frosinone Calcio

        // Premier League
        144 => 77,  // Man City -> Manchester City FC
        99 => 77,   // Manchester City (statsbomb) -> Manchester City FC
        138 => 13,  // Man United -> Manchester United FC
        145 => 10,  // Newcastle -> Newcastle United FC
        140 => 76,  // Nott'm Forest -> Nottingham Forest FC
        142 => 83,  // Tottenham -> Tottenham Hotspur FC
        101 => 83,  // Tottenham Hotspur (statsbomb) -> Tottenham Hotspur FC
        143 => 20,  // Brighton -> Brighton & Hove Albion FC
        136 => 79,  // Coventry -> Coventry City FC
        137 => 11,  // Hull -> Hull City AFC
        139 => 78,  // Ipswich -> Ipswich Town FC
        141 => 38,  // Leeds -> Leeds United FC
        177 => 135, // West Ham -> West Ham United
        100 => 84,  // Aston Villa -> Aston Villa FC
        102 => 46,  // Real Madrid -> Real Madrid CF

        // La Liga
        154 => 5,   // Ath Bilbao -> Athletic Club
        151 => 68,  // Ath Madrid -> Club Atlético de Madrid
        104 => 68,  // Atlético de Madrid (manual) -> Club Atlético de Madrid
        152 => 24,  // Betis -> Real Betis Balompié
        155 => 23,  // Celta -> RC Celta de Vigo
        148 => 65,  // Espanol -> RCD Espanyol de Barcelona
        150 => 97,  // La Coruna -> RC Deportivo La Coruña
        149 => 42,  // Levante -> Levante UD
        147 => 88,  // Santander -> Real Racing Club de Santander
        153 => 41,  // Sociedad -> Real Sociedad de Fútbol
        146 => 80,  // Vallecano -> Rayo Vallecano de Madrid
        103 => 45,  // FC Barcelone (manual) -> FC Barcelona

        // Ligue 1
        173 => 31,  // Angers -> Angers SCO
        172 => 66,  // Lens -> Racing Club de Lens
        171 => 27,  // Marseille -> Olympique de Marseille
        174 => 17,  // Monaco -> AS Monaco FC
        106 => 17,  // AS Monaco (officiel) -> AS Monaco FC
        176 => 47,  // Paris SG -> Paris Saint-Germain FC
        105 => 47,  // Paris Saint-Germain (officiel) -> Paris Saint-Germain FC
        175 => 29,  // Rennes -> Stade Rennais FC 1901

        // Bundesliga
        169 => 82,  // Dortmund -> Borussia Dortmund
        168 => 91,  // Ein Frankfurt -> Eintracht Frankfurt
        170 => 92,  // Hamburg -> Hamburger SV
        165 => 21,  // Hoffenheim -> TSG 1899 Hoffenheim
        163 => 22,  // Leverkusen -> Bayer 04 Leverkusen
        166 => 63,  // Mainz -> 1. FSV Mainz 05
        167 => 71,  // M'gladbach -> Borussia Mönchengladbach
        164 => 87,  // FC Koln -> 1. FC Köln
    ];

    /**
     * Paires vérifiées par `oracle:data-coverage` pour le Championship (ELC) :
     * même championnat, alias explicite (table `team_aliases` ou config
     * d'import), aucune affiche contradictoire non signalée. L'équipe au nom
     * complet est conservée, celle des sources abrégées est absorbée.
     *
     * @var array<int,int>
     */
    private const ELC_TEAM_MAP = [
        293 => 581, // Birmingham -> Birmingham City
        277 => 586, // Blackburn -> Blackburn Rovers
        278 => 590, // Bolton -> Bolton Wanderers
        294 => 592, // Cardiff -> Cardiff City
        282 => 582, // Charlton -> Charlton Athletic
        283 => 585, // Derby -> Derby County
        285 => 591, // Lincoln -> Lincoln City
        296 => 587, // Oxford -> Oxford United
        279 => 584, // Preston -> Preston North End
        289 => 583, // QPR -> Queens Park Rangers
        298 => 588, // Sheffield Weds -> Sheffield Wednesday
        179 => 589, // Wolves -> Wolverhampton Wanderers
    ];

    /**
     * Doublons restants vérifiés en base le 21/12/2026 : mêmes clubs sous un
     * nom abrégé ou issus de la saison 2022-2023 d'openfootball. Une seule
     * équipe est conservée par club (celle qui porte les rencontres en cours
     * ou le nom le plus complet).
     *
     * @var array<int,int>
     */
    private const RESIDUAL_TEAM_MAP = [
        193 => 545, // Nijmegen (football-data-uk) -> NEC
        541 => 545, // NEC Nijmegen (openfootball 2022-2023) -> NEC
        198 => 535, // For Sittard -> Fortuna Sittard
        216 => 109, // Sp Lisbon -> Sporting Clube de Portugal
        558 => 109, // Sporting CP (openfootball 2022-2023) -> Sporting Clube de Portugal
        224 => 564, // Sp Braga -> Sporting Clube de Braga
        557 => 564, // Sporting Braga (openfootball 2022-2023) -> Sporting Clube de Braga
        554 => 568, // SL Benfica (openfootball 2022-2023) -> Sport Lisboa e Benfica
        556 => 567, // GD Estoril (openfootball 2022-2023) -> GD Estoril Praia
        540 => 542, // Vitesse (openfootball 2022-2023) -> SBV Vitesse
        571 => 593, // Hertha BSC (openligadb) -> Hertha Berlin

        // Pro League (OF-BE1) : noms abrégés football-data-uk (saison
        // 2026-2027) absorbés par le nom complet openfootball / CL.
        227 => 119, // Club Brugge -> Club Brugge KV
        229 => 531, // Standard -> Standard Liège
        231 => 530, // St Truiden -> Sint-Truidense VV
        233 => 524, // Westerlo -> KVC Westerlo
        234 => 521, // St. Gilloise -> Union Saint-Gilloise
        235 => 529, // Gent -> KAA Gent
        237 => 525, // Charleroi -> Sporting Charleroi
        239 => 534, // Waregem -> SV Zulte Waregem
        240 => 527, // Genk -> KRC Genk
        241 => 522, // Anderlecht -> RSC Anderlecht
        243 => 528, // Antwerp -> Royal Antwerp FC

        // Coupes (CDR, CI) : équipes créées par les imports openfootball /
        // the-odds-api face aux clubs déjà suivis en championnat. Les clubs
        // distincts (Ceuta 6 de Junio, CD Ibiza, SD Logroñés, Xerez DFC,
        // Chievo Verona, etc.) ne sont pas fusionnés.
        477 => 302, // AD Ceuta FC -> Ceuta
        480 => 307, // SD Eibar -> Eibar
        481 => 314, // Sporting Gijón -> Sp Gijon
        598 => 41,  // Real Sociedad (CDR) -> Real Sociedad de Fútbol
        621 => 98,  // CD Alavés -> Deportivo Alavés
        624 => 306, // Real Valladolid -> Valladolid
        627 => 336, // Real Zaragoza -> Zaragoza
        629 => 88,  // Racing Santander -> Real Racing Club de Santander
        643 => 338, // SD Huesca -> Huesca
        661 => 23,  // RC Celta -> RC Celta de Vigo
        664 => 316, // UD Almería -> Almeria
        667 => 181, // Real Oviedo -> Oviedo
        681 => 182, // RCD Mallorca -> Mallorca
        682 => 938, // Carrarese Calcio -> Carrarese
        685 => 939, // Mantova 1911 SSD -> Mantova
        687 => 941, // Calcio Padova -> Padova
        691 => 961, // AC Reggiana 1919 -> Reggiana
        693 => 963, // SSC Bari -> Bari
        694 => 185, // Hellas Verona -> Verona
        702 => 962, // Spezia Calcio -> Spezia
        703 => 58,  // Bologna FC -> Bologna FC 1909
        704 => 52,  // Lazio Roma -> SS Lazio
        748 => 335, // CD Leonesa -> Cultural Leonesa
        859 => 305, // Granada CF [awarded] -> Granada
        889 => 960, // Delfino Pescara -> Pescara
        891 => 942, // Ascoli Calcio -> Ascoli
        893 => 937, // L.R. Vicenza Virtus -> Vicenza
        899 => 940, // Benevento Calcio -> Benevento
        903 => 937, // L.R. Vicenza -> Vicenza
        894 => 886, // SS Monopoli 1966 [awarded] -> SS Monopoli 1966
        901 => 698, // Brescia Calcio [awarded] -> Brescia Calcio
        902 => 962, // Spezia Calcio [awarded] -> Spezia
    ];

    /**
     * Deux sources qui nomment un club différemment créent deux équipes
     * internes, donc deux fois la même affiche. Cette détection ne retient une
     * paire que si une seule rencontre de la même compétition et du même jour
     * porte ces deux noms. Le nom le plus complet est conservé.
     *
     * @return array<int,int> équipe absorbée => équipe canonique
     */
    private function detectTeamPairsFromFixtures(): array
    {
        $rows = DB::table('matches')
            ->join('teams as home_teams', 'home_teams.id', '=', 'matches.home_team_id')
            ->join('teams as away_teams', 'away_teams.id', '=', 'matches.away_team_id')
            ->orderBy('matches.match_date_utc')
            ->get([
                'matches.league_id',
                'matches.match_date_utc',
                'home_teams.id as home_team_id',
                'home_teams.name as home_team_name',
                'away_teams.id as away_team_id',
                'away_teams.name as away_team_name',
            ]);

        $byLeagueDay = [];
        foreach ($rows as $row) {
            $byLeagueDay[$row->league_id.'|'.substr((string) $row->match_date_utc, 0, 10)][] = $row;
        }

        $map = [];
        foreach ($byLeagueDay as $bucket) {
            $count = count($bucket);
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $left = $bucket[$i];
                    $right = $bucket[$j];
                    if (abs(strtotime((string) $right->match_date_utc) - strtotime((string) $left->match_date_utc)) > 6 * 3600) {
                        continue;
                    }
                    if (! FootballDataService::teamNamesAreEquivalent($left->home_team_name, $right->home_team_name)
                        || ! FootballDataService::teamNamesAreEquivalent($left->away_team_name, $right->away_team_name)) {
                        continue;
                    }

                    $this->pairTeams($map, $left, $right, 'home');
                    $this->pairTeams($map, $left, $right, 'away');
                }
            }
        }

        return $map;
    }

    /**
     * @param  array<int,int>  $map
     */
    private function pairTeams(array &$map, object $left, object $right, string $side): void
    {
        $leftId = (int) $left->{$side.'_team_id'};
        $rightId = (int) $right->{$side.'_team_id'};
        if ($leftId === $rightId || isset($map[$leftId]) || isset($map[$rightId])) {
            return;
        }

        $leftName = (string) $left->{$side.'_team_name'};
        $rightName = (string) $right->{$side.'_team_name'};
        $map[strlen($rightName) > strlen($leftName) ? $leftId : $rightId] = strlen($rightName) > strlen($leftName) ? $rightId : $leftId;
    }

    public function handle(TeamAndMatchMergeService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $code = strtoupper(trim((string) $this->option('competition')));
        $leagueId = $code === '' ? null : DB::table('leagues')->where('code', $code)->value('id');
        if ($code !== '' && $leagueId === null) {
            $this->error('Championnat inconnu : '.$code);

            return self::FAILURE;
        }
        $detected = $this->option('similar-names') ? $this->detectTeamPairsFromFixtures() : [];
        if ($detected !== []) {
            $this->line('Paires détectées par noms d’équipes : '.count($detected));
            $names = DB::table('teams')->whereIn('id', array_merge(array_keys($detected), array_values($detected)))->pluck('name', 'id');
            foreach ($detected as $duplicateId => $canonicalId) {
                $this->line("  #{$duplicateId} {$names[$duplicateId]} → #{$canonicalId} {$names[$canonicalId]}");
            }
        }

        $stats = $service->merge(
            self::TEAM_MAP + self::ELC_TEAM_MAP + self::RESIDUAL_TEAM_MAP + $detected,
            $dryRun,
            $leagueId === null ? null : [(int) $leagueId]
        );

        $this->info($dryRun
            ? 'Simulation de fusion des doublons (aucune écriture).'
            : 'Fusion des doublons terminée.');

        $rows = [
            ['Équipes fusionnées', $stats['teams_merged']],
            ['Rencontres fusionnées', $stats['matches_merged']],
            ['Cotes déplacées', $stats['odds_moved']],
            ['Prédictions déplacées', $stats['predictions_moved']],
            ['Statistiques d’équipe déplacées', $stats['team_stats_moved']],
            ['Statistiques d’équipe en conflit supprimées', $stats['team_stats_dropped']],
            ['Alias déplacés', $stats['aliases_moved']],
            ['Classements déplacés', $stats['ratings_moved']],
            ['Statistiques joueurs déplacées', $stats['player_stats_moved']],
            ['Autres lignes déplacées', $stats['other_rows_moved']],
            ['Paris mis à jour', $stats['parlays_updated']],
            ['Prédictions officielles démarquées', $stats['officials_demoted']],
        ];

        if ($stats['ledger_rebuilt']) {
            $rows[] = ['Registre reconstruit (blocs)', $stats['ledger_blocks']];
        }

        $this->table(['Élément', 'Quantité'], $rows);

        if ($dryRun) {
            $this->warn('Mode dry-run : la base n’a pas été modifiée.');
        }

        return self::SUCCESS;
    }
}
