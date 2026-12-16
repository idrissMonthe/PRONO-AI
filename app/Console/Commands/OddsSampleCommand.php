<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Mesure l'échantillon de cotes pré-match disponible pour le réglage du 1N2.
 *
 * Les cotes sont déjà archivées par `oracle:sync-odds` (3 fois par jour) et
 * `oracle:sync-football-data-uk-fixtures` (2 fois par jour). Cette commande ne
 * collecte rien : elle applique la règle de sélection unique du produit
 * (dernière série complète HOME/DRAW/AWAY strictement avant le coup d'envoi)
 * et dit combien de prédictions sont disponibles, vers l'objectif de 500.
 */
class OddsSampleCommand extends Command
{
    protected $signature = 'oracle:odds-sample
        {--output=backtest/odds-sample.json : Rapport JSON, relatif à storage/app}
        {--target=500 : Nombre de prédictions pré-match visé}';

    protected $description = 'Compte les prédictions pré-match disponibles pour le réglage du 1N2.';

    public function handle(): int
    {
        $target = max(1, (int) $this->option('target'));

        // Une seule lecture : les snapshots 1N2 non-closing des matchs terminés,
        // avec leur coup d'envoi et leur championnat.
        $rows = DB::table('odds_snapshots as o')
            ->join('matches as m', 'm.id', '=', 'o.match_id')
            ->join('markets as mk', 'mk.id', '=', 'o.market_id')
            ->leftJoin('leagues as l', 'l.id', '=', 'm.league_id')
            ->where('mk.code', '1N2')
            ->whereIn('o.selection', ['HOME', 'DRAW', 'AWAY'])
            ->where('o.is_closing', false)
            ->where('m.status', 'FINISHED')
            ->whereColumn('o.snapshot_time_utc', '<', 'm.match_date_utc')
            ->get([
                'o.match_id',
                'o.bookmaker_id',
                'o.decimal_odds',
                'o.selection',
                'o.snapshot_time_utc',
                'm.match_date_utc',
                'l.code as league_code',
            ]);

        $series = [];
        foreach ($rows as $row) {
            $key = $row->match_id.'|'.$row->bookmaker_id.'|'.$row->snapshot_time_utc;
            $series[$key]['match_id'] = (int) $row->match_id;
            $series[$key]['kickoff'] = (string) $row->match_date_utc;
            $series[$key]['league'] = $row->league_code !== null ? (string) $row->league_code : 'inconnu';
            $series[$key]['selections'][(string) $row->selection] = (float) $row->decimal_odds;
        }

        $matches = [];
        foreach ($series as $entry) {
            if (count($entry['selections']) !== 3 || min($entry['selections']) <= 1.0) {
                continue;
            }
            $matches[$entry['match_id']] = [
                'kickoff' => $entry['kickoff'],
                'league' => $entry['league'],
            ];
        }

        $byMonth = [];
        $byLeague = [];
        foreach ($matches as $match) {
            $month = CarbonImmutable::parse($match['kickoff'], 'UTC')->format('Y-m');
            $byMonth[$month] = ($byMonth[$month] ?? 0) + 1;
            $byLeague[$match['league']] = ($byLeague[$match['league']] ?? 0) + 1;
        }
        ksort($byMonth);
        arsort($byLeague);

        $cadence = DB::table('odds_snapshots')
            ->selectRaw('DATE(snapshot_time_utc) as day, COUNT(*) as snapshots')
            ->where('is_closing', false)
            ->where('snapshot_time_utc', '>=', CarbonImmutable::now('UTC')->subDays(14))
            ->groupByRaw('DATE(snapshot_time_utc)')
            ->orderBy('day')
            ->get()
            ->map(fn ($row): array => ['day' => (string) $row->day, 'snapshots' => (int) $row->snapshots])
            ->all();

        $available = count($matches);
        $report = [
            'generated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'target' => $target,
            'available' => $available,
            'remaining' => max(0, $target - $available),
            'first_month' => $byMonth === [] ? null : array_key_first($byMonth),
            'by_month' => $byMonth,
            'by_league' => $byLeague,
            'snapshot_cadence' => $cadence,
            'rule' => 'dernière série complète de 1N2, même bookmaker et même horodatage, strictement avant le coup d\'envoi',
        ];

        $path = storage_path('app/'.ltrim((string) $this->option('output'), '/'));
        $directory = dirname($path);
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL);

        $this->info(sprintf(
            'Prédictions pré-match : %d / %d (reste %d).',
            $available,
            $target,
            max(0, $target - $available)
        ));

        if ($byMonth !== []) {
            $this->line('Par mois :');
            foreach ($byMonth as $month => $count) {
                $this->line(sprintf('  %s : %d', $month, $count));
            }
        } else {
            $this->warn('Aucune série pré-match complète pour un match terminé.');
        }

        if ($byLeague !== []) {
            $this->line('Par championnat :');
            foreach ($byLeague as $league => $count) {
                $this->line(sprintf('  %s : %d', $league, $count));
            }
        }

        $this->line('Snapshots non-closing des 14 derniers jours :');
        foreach ($cadence as $day) {
            $this->line(sprintf('  %s : %d', $day['day'], $day['snapshots']));
        }

        $this->line('Rapport : '.$path);

        return self::SUCCESS;
    }
}
