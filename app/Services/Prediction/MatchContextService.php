<?php

namespace App\Services\Prediction;

use App\Models\FootballMatch;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contexte d'avant-match dérivé exclusivement des rencontres antérieures au
 * coup d'envoi.
 *
 * Les mêmes calculs existent dans `GeneratePredictionsCommand`, où ils sont
 * déjà bornés par `match_date_utc`. Ils sont repris ici tels quels pour que le
 * rejeu ne puisse pas lire une donnée postérieure (score du match lui-même,
 * matchs joués plus tard, statistiques ajoutées après coup) : c'est la
 * propriété centrale du pipeline isolé.
 */
class MatchContextService
{
    /** Ancienneté maximale d'une apparition pour décrire la forme actuelle. */
    public const PLAYER_HISTORY_DAYS = 365;

    /** Dernière apparition exigée pour considérer un joueur encore actif. */
    public const PLAYER_ACTIVE_DAYS = 120;

    /**
     * Jours de repos avant la rencontre, à partir des matchs terminés
     * strictement antérieurs.
     */
    public function restDays(FootballMatch $match, int $teamId): float
    {
        $lastMatch = FootballMatch::where('status', 'FINISHED')
            ->where('match_date_utc', '<', $match->match_date_utc)
            ->where(function ($query) use ($teamId): void {
                $query->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
            })
            ->max('match_date_utc');

        // Le contrat du moteur borne ce champ à 60 jours (le=60 dans le schéma
        // Pydantic). Une trêve estivale produit 90 à 120 jours : la valeur est
        // plafonnée à la borne plutôt que de faire échouer la requête.
        return $lastMatch
            ? min(60.0, max(0.0, Carbon::parse($lastMatch)->diffInHours($match->match_date_utc) / 24))
            : 7.0;
    }

    /**
     * Dix dernières rencontres réelles des deux équipes avant le coup d'envoi.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recentForm(FootballMatch $match): array
    {
        return FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name'])
            ->where('status', 'FINISHED')
            ->where('match_date_utc', '<', $match->match_date_utc)
            ->where(function ($query) use ($match): void {
                $query->where('home_team_id', $match->home_team_id)
                    ->orWhere('away_team_id', $match->home_team_id)
                    ->orWhere('home_team_id', $match->away_team_id)
                    ->orWhere('away_team_id', $match->away_team_id);
            })
            ->orderByDesc('match_date_utc')
            ->take(10)
            ->get()
            ->map(fn (FootballMatch $recent): array => [
                'date_utc' => $recent->match_date_utc?->toIso8601String(),
                'home_team' => $recent->homeTeam?->name,
                'away_team' => $recent->awayTeam?->name,
                'score' => [$recent->home_score, $recent->away_score],
            ])->values()->all();
    }

    /** Moyenne de buts de la compétition avant le coup d'envoi. */
    public function leagueGoalBaseline(FootballMatch $match): ?float
    {
        $average = FootballMatch::query()
            ->where('league_id', $match->league_id)
            ->where('status', 'FINISHED')
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->where('match_date_utc', '<', $match->match_date_utc)
            ->avg(DB::raw('home_score + away_score'));

        return is_numeric($average) && (float) $average >= 0.4 ? round((float) $average, 3) : null;
    }

    public function isInternational(FootballMatch $match): bool
    {
        $leagueName = strtolower((string) ($match->league?->name ?? ''));
        $leagueCode = strtoupper((string) ($match->league?->code ?? ''));

        return in_array($leagueCode, ['WC', 'EC', 'CLI', 'NL', 'UNL', 'AFCON', 'CAN', 'INT', 'FIFA'], true)
            || str_contains($leagueName, 'nation')
            || str_contains($leagueName, 'friendly')
            || str_contains($leagueName, 'amical')
            || str_contains($leagueName, 'qualif')
            || str_contains($leagueName, "coupe d'afrique")
            || str_contains($leagueName, 'africa cup');
    }

    /**
     * Part réelle des buts inscrits avant la pause dans la compétition, sur
     * les seules rencontres antérieures. Null sous 5 rencontres avec score de
     * mi-temps : la famille « périodes » n'est alors pas publiée.
     */
    public function periodShare(FootballMatch $match): ?array
    {
        $rows = FootballMatch::query()
            ->where('league_id', $match->league_id)
            ->where('status', 'FINISHED')
            ->whereNotNull('ht_home_score')
            ->whereNotNull('ht_away_score')
            ->where('match_date_utc', '<', $match->match_date_utc)
            ->orderByDesc('match_date_utc')
            ->limit(200)
            ->get(['ht_home_score', 'ht_away_score', 'home_score', 'away_score']);

        if ($rows->count() < 5) {
            return null;
        }

        $firstHalf = 0;
        $fullTime = 0;
        foreach ($rows as $row) {
            $firstHalf += (int) $row->ht_home_score + (int) $row->ht_away_score;
            $fullTime += (int) $row->home_score + (int) $row->away_score;
        }

        if ($fullTime <= 0) {
            return null;
        }

        return [
            'first_half_share' => round(min(0.62, max(0.30, $firstHalf / $fullTime)), 4),
            'sample_size' => $rows->count(),
            'first_half_goals' => $firstHalf,
            'full_time_goals' => $fullTime,
            'source' => 'observed_first_half_scores',
        ];
    }

    /**
     * Moyennes et variances réelles des comptages par équipe, sur les matchs
     * terminés avant le coup d'envoi. Une colonne sans au moins 3 valeurs
     * n'est pas transmise.
     *
     * @return array<string, mixed>
     */
    public function counts(FootballMatch $match): array
    {
        $columns = array_values(array_filter(
            ['corners', 'yellow_cards', 'red_cards', 'shots', 'shots_on_target', 'fouls', 'offsides'],
            fn (string $column): bool => $this->statColumnExists($column)
        ));

        $rows = DB::table('team_match_stats as s')
            ->join('matches as m', 'm.id', '=', 's.match_id')
            ->whereIn('s.team_id', [$match->home_team_id, $match->away_team_id])
            ->where('m.status', 'FINISHED')
            ->where('m.match_date_utc', '<', $match->match_date_utc)
            ->orderByDesc('m.match_date_utc')
            ->limit(400)
            ->get(array_merge(['s.team_id'], array_map(fn (string $column) => 's.'.$column, $columns)));

        $context = [];
        foreach (['home' => $match->home_team_id, 'away' => $match->away_team_id] as $side => $teamId) {
            $teamRows = $rows->where('team_id', $teamId)->take(30);
            foreach ($columns as $column) {
                $values = $teamRows->pluck($column)
                    ->filter(fn ($value) => $value !== null && is_numeric($value))
                    ->map(fn ($value) => (float) $value)
                    ->values();
                if ($values->count() < 3) {
                    continue;
                }
                $mean = (float) $values->avg();
                $variance = $values->count() > 1
                    ? (float) $values->map(fn (float $value) => ($value - $mean) ** 2)->sum() / ($values->count() - 1)
                    : $mean;
                $context[$column][$side] = [
                    'mean' => round(max(0.2, $mean), 3),
                    'variance' => round(max($variance, $mean + 0.01), 3),
                    'sample_size' => $values->count(),
                ];
            }

            $cards = $teamRows
                ->filter(fn ($row) => $row->yellow_cards !== null && $row->red_cards !== null)
                ->map(fn ($row) => (float) $row->yellow_cards + (float) $row->red_cards)
                ->values();
            if ($cards->count() >= 3) {
                $mean = (float) $cards->avg();
                $variance = $cards->count() > 1
                    ? (float) $cards->map(fn (float $value) => ($value - $mean) ** 2)->sum() / ($cards->count() - 1)
                    : $mean;
                $context['cards'][$side] = [
                    'mean' => round(max(0.2, $mean), 3),
                    'variance' => round(max($variance, $mean + 0.01), 3),
                    'sample_size' => $cards->count(),
                ];
            }
        }

        return $context;
    }

    /**
     * Historique individuel réel antérieur au coup d'envoi. Aucune composition
     * n'est marquée confirmée : les disponibilités ne sont pas horodatées, donc
     * elles ne peuvent pas être attribuées à l'avant-match.
     *
     * @return array<int, array<string, mixed>>
     */
    public function players(FootballMatch $match): array
    {
        $historyStart = $match->match_date_utc->copy()->subDays(self::PLAYER_HISTORY_DAYS);
        $activeStart = $match->match_date_utc->copy()->subDays(self::PLAYER_ACTIVE_DAYS);

        $rows = DB::table('player_match_stats as p')
            ->join('matches as m', 'm.id', '=', 'p.match_id')
            ->whereIn('p.team_id', [$match->home_team_id, $match->away_team_id])
            ->where('m.status', 'FINISHED')
            ->where('m.match_date_utc', '<', $match->match_date_utc)
            ->where('m.match_date_utc', '>=', $historyStart)
            ->orderByDesc('m.match_date_utc')
            ->get([
                'p.match_id', 'p.team_id', 'p.provider', 'p.player_name', 'p.is_starter',
                'p.minutes_played', 'p.goals', 'p.assists', 'p.key_passes', 'p.shots',
                'p.shots_on_target', 'p.xg', 'p.yellow_cards', 'p.red_cards', 'm.match_date_utc',
            ]);

        if ($rows->isEmpty()) {
            return [];
        }

        $players = [];
        foreach (['home' => $match->home_team_id, 'away' => $match->away_team_id] as $side => $teamId) {
            $byPlayer = $rows->where('team_id', $teamId)->groupBy(
                fn ($row) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $row->player_name)))
            );

            foreach ($byPlayer as $playerRows) {
                // Évite de compter deux fois un joueur présent dans deux sources.
                $recent = $playerRows->groupBy('match_id')
                    ->map(fn ($sameMatch) => $sameMatch->sortByDesc(fn ($row) => $row->provider === 'statsbomb' ? 1 : 0)->first())
                    ->sortByDesc('match_date_utc')->values()->take(20);
                $lastSeen = Carbon::parse($recent->first()->match_date_utc);
                if ($lastSeen->lt($activeStart)) {
                    continue;
                }

                $played = $recent->filter(fn ($row) => $row->minutes_played !== null && (int) $row->minutes_played > 0);
                $sample = $played->count();
                if ($sample < 5) {
                    continue;
                }

                $minutes = (int) $played->sum('minutes_played');
                if ($minutes <= 0) {
                    continue;
                }

                $per90 = fn (float $total): float => round($total * 90 / $minutes, 3);
                $name = (string) $recent->first()->player_name;
                $starts = $played->filter(fn ($row) => (bool) $row->is_starter)->count();
                $withXg = $played->filter(fn ($row) => $row->xg !== null);
                $xgMinutes = (int) $withXg->sum('minutes_played');

                $players[] = [
                    'name' => $name,
                    'team' => $side,
                    'sample_size' => $sample,
                    'start_probability' => round($starts / $sample, 3),
                    'lineup_confirmed' => false,
                    'expected_minutes' => round($minutes / $sample, 1),
                    'goals_per90' => $per90((float) $played->sum('goals')),
                    'assists_per90' => $per90((float) $played->sum('assists')),
                    'key_passes_per90' => $per90((float) $played->sum('key_passes')),
                    'xg_per90' => $xgMinutes > 0 ? round((float) $withXg->sum('xg') * 90 / $xgMinutes, 3) : null,
                    'xg_sample_size' => $withXg->count(),
                    'shots_per90' => $per90((float) $played->sum('shots')),
                    'shots_on_target_per90' => $per90((float) $played->sum('shots_on_target')),
                    'cards_per90' => $per90((float) $played->sum('yellow_cards') + (float) $played->sum('red_cards')),
                ];
            }
        }

        usort($players, fn (array $a, array $b) => $b['sample_size'] <=> $a['sample_size']);

        return array_slice($players, 0, 40);
    }

    /**
     * Vérifie une seule fois par processus qu'une colonne statistique existe :
     * une base antérieure à la migration `offsides` continue de fonctionner.
     */
    private function statColumnExists(string $column): bool
    {
        static $cache = [];
        if (! array_key_exists($column, $cache)) {
            $cache[$column] = Schema::hasColumn('team_match_stats', $column);
        }

        return $cache[$column];
    }
}
