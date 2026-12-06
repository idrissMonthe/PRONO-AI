<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Models\OddsSnapshot;
use App\Models\Prediction;
use App\Models\SystemAlert;
use App\Services\Prediction\PredictionClient;
use Carbon\Carbon;
use Illuminate\Console\Command;

class MonitorOracleCommand extends Command
{
    protected $signature = 'oracle:monitor';
    protected $description = 'Contrôle la fraîcheur des fournisseurs, du modèle et des prédictions.';

    public function handle(PredictionClient $predictionClient): int
    {
        $now = now()->utc();
        $lastMatchSync = FootballMatch::whereNotNull('last_synced_at')->max('last_synced_at');
        $lastOddsSnapshot = OddsSnapshot::max('snapshot_time_utc');
        $readiness = $predictionClient->modelReadiness();

        $this->checkFreshness(
            'provider.football-data.org.stale',
            $lastMatchSync,
            180,
            'Aucun match football-data.org n’a été synchronisé depuis plus de 3 heures.',
            'football-data.org'
        );
        if ((bool) config('services.the_odds_api.enabled', false)) {
            $this->checkFreshness(
                'provider.the-odds-api.stale',
                $lastOddsSnapshot,
                180,
                'Aucune cote récente n’a été reçue depuis plus de 3 heures.',
                'the-odds-api'
            );
        } else {
            // Flux de cotes désactivé : sans cette branche, la surveillance
            // relancerait les deux alertes à chaque tick, y compris après la
            // remise à zéro mensuelle du quota.
            SystemAlert::resolve('provider.the-odds-api.stale');
            SystemAlert::resolve('provider.the-odds-api.unavailable');
        }

        if (! ($readiness['model_loaded'] ?? false)) {
            SystemAlert::raise('model.not_ready', 'Le modèle IA n’est pas chargé ou entraîné.', 'critical', 'ai-service');
        } else {
            SystemAlert::resolve('model.not_ready');
        }

        $future = FootballMatch::whereIn('status', ['SCHEDULED', 'TIMED'])
            ->where('match_date_utc', '>=', $now)
            ->count();
        $abstained = Prediction::where('is_official', true)
            ->whereHas('match', fn ($query) => $query->whereIn('status', ['SCHEDULED', 'TIMED'])->where('match_date_utc', '>=', $now))
            ->where('is_abstained', true)
            ->count();
        if ($future >= 5 && $abstained / max(1, $future) >= 0.90) {
            SystemAlert::raise('predictions.abstention_rate', "{$abstained}/{$future} prédictions futures sont actuellement abstentionnistes.", 'warning', 'prediction-engine');
        } else {
            SystemAlert::resolve('predictions.abstention_rate');
        }

        // Trou de couverture : le générateur ne prédit que les matchs encore
        // à venir, donc un match terminé sans pronostic officiel a franchi le
        // coup d'envoi sans passer par lui. La fenêtre est courte (48 h) pour
        // signaler le trou du lendemain sans ressasser l'historique antérieur
        // au démarrage du pipeline.
        $orphanWindowHours = 48;
        $orphans = FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name'])
            ->where('status', 'FINISHED')
            ->where('match_date_utc', '>=', $now->copy()->subHours($orphanWindowHours))
            ->where('match_date_utc', '<=', $now)
            ->whereDoesntHave('officialPrediction')
            ->orderBy('match_date_utc')
            ->get(['id', 'home_team_id', 'away_team_id', 'match_date_utc', 'created_at'])
            // Un calendrier importé après le coup d'envoi (nouvelle division,
            // rattrapage historique) n'a jamais pu recevoir de pronostic : ce
            // n'est pas un trou du générateur et le signaler à chaque passage
            // masquait les vraies absences.
            // Un calendrier importé dans les heures qui suivent le coup
            // d'envoi (rattrapage du jour même) a bien manqué le générateur :
            // seuls les imports plus tardifs sont historiques.
            ->filter(fn (FootballMatch $match): bool => $match->created_at === null
                || $match->created_at->copy()->utc()->lt($match->match_date_utc->copy()->addHours(12)))
            ->values();

        if ($orphans->isNotEmpty()) {
            $count = $orphans->count();
            $sample = $orphans->take(3)
                ->map(fn (FootballMatch $match): string => trim(($match->homeTeam?->name ?? '?').' – '.($match->awayTeam?->name ?? '?'))
                    .' ('.$match->match_date_utc->format('d/m H:i').')')
                ->implode(', ');

            SystemAlert::raise(
                'predictions.official_missing',
                "{$count} match(s) terminé(s) ces dernières {$orphanWindowHours} h sans pronostic officiel : {$sample}".($count > 3 ? '…' : ''),
                'warning',
                'prediction-engine',
                [
                    'count' => $count,
                    'window_hours' => $orphanWindowHours,
                    'match_ids' => $orphans->pluck('id')->take(20)->values()->all(),
                ]
            );
        } else {
            SystemAlert::resolve('predictions.official_missing');
        }

        $this->info('Surveillance Oracle terminée.');
        return self::SUCCESS;
    }

    private function checkFreshness(string $key, mixed $lastSeen, int $maxAgeMinutes, string $message, string $source): void
    {
        if (! $lastSeen || Carbon::parse($lastSeen)->diffInMinutes(now()->utc()) > $maxAgeMinutes) {
            SystemAlert::raise($key, $message, 'warning', $source, ['last_seen' => $lastSeen]);
        } else {
            SystemAlert::resolve($key);
        }
    }
}
