<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Models\ReplayPrediction;
use App\Models\ReplayRun;
use App\Services\Prediction\Replay\ReplayPredictionService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Rejoue les rencontres terminées qui n'ont jamais reçu de pronostic officiel
 * (calendrier importé après le coup d'envoi) et enregistre le résultat dans
 * les tables de rejeu.
 *
 * Ordre strictement chronologique : un match n'est rejoué qu'après ceux qui le
 * précèdent, avec les seules données antérieures à son coup d'envoi. Rien de
 * ce pipeline n'alimente les statistiques officielles.
 */
class ReplayPredictionsCommand extends Command
{
    protected $signature = 'oracle:replay-predictions
                            {--since=2026-07-01 : Date de début (UTC) des rencontres à rejouer}
                            {--limit=200 : Nombre de rencontres traitées dans cette exécution}
                            {--match=* : Identifiants précis de rencontres (Asteras-Aris, Buyuksehyr-Corum…)}
                            {--force : Recalcule un rejeu déjà enregistré}
                            {--dry-run : Liste les rencontres sans appeler le modèle}';

    protected $description = 'Rejoue chronologiquement les matchs terminés sans pronostic officiel, avec les données d’avant-match uniquement.';

    public function handle(ReplayPredictionService $service): int
    {
        $since = Carbon::parse((string) $this->option('since'), 'UTC')->startOfDay();
        $limit = max(1, min(2000, (int) $this->option('limit')));
        $matchIds = array_values(array_filter(array_map('intval', (array) $this->option('match'))));
        $force = (bool) $this->option('force');

        $query = FootballMatch::with(['homeTeam', 'awayTeam', 'league', 'season', 'oddsSnapshots.market'])
            ->where('status', 'FINISHED')
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->whereDoesntHave('officialPrediction')
            ->where('match_date_utc', '>=', $since)
            ->when($matchIds !== [], fn ($builder) => $builder->whereIn('id', $matchIds))
            ->when(! $force, fn ($builder) => $builder->whereDoesntHave('replayPrediction'))
            // Chronologie : le rejeu d'une rencontre ne peut pas dépendre d'un
            // match joué plus tard.
            ->orderBy('match_date_utc')
            ->orderBy('id');

        $considered = (clone $query)->count();
        $matches = $query->limit($limit)->get();

        if ($matches->isEmpty()) {
            $this->info('Aucune rencontre à rejouer sur cette fenêtre.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->table(
                ['Match', 'Coup d’envoi (UTC)', 'Compétition', 'Score'],
                $matches->map(fn (FootballMatch $match): array => [
                    $match->id,
                    $match->match_date_utc->toDateTimeString(),
                    $match->league?->code ?? '—',
                    ($match->home_score ?? '?').'–'.($match->away_score ?? '?'),
                ])->all()
            );
            $this->info(sprintf('%d rencontre(s) rejouable(s), %d au-delà de la limite.', $considered, max(0, $considered - $matches->count())));

            return self::SUCCESS;
        }

        $run = ReplayRun::create([
            'label' => sprintf('Rejeu des rencontres sans pronostic — %s', now()->utc()->format('Y-m-d H:i')),
            'status' => 'RUNNING',
            'policy_version' => ReplayPredictionService::POLICY_VERSION,
            'model_version' => 'engine_reported',
            'window_start_utc' => $matches->first()->match_date_utc,
            'window_end_utc' => $matches->last()->match_date_utc,
            'matches_considered' => $considered,
            'context_json' => [
                'since' => $since->toDateString(),
                'limit' => $limit,
                'match_ids' => $matchIds,
                'force' => $force,
            ],
            'started_at_utc' => now()->utc(),
        ]);

        $replayed = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($matches as $match) {
            try {
                $outcome = $service->replay($match, $run, $force);

                if ($outcome['status'] === 'skipped') {
                    $skipped++;
                    continue;
                }

                $replayed++;
                $replay = $outcome['replay'];
                $this->line(sprintf(
                    '✓ %s – %s [%s] %s',
                    $match->homeTeam->short_name ?? $match->homeTeam->name,
                    $match->awayTeam->short_name ?? $match->awayTeam->name,
                    $replay?->label ?? 'abstention',
                    $replay?->verdict ?? '—'
                ));
            } catch (Throwable $exception) {
                $failed++;
                Log::error('oracle:replay-predictions failed', [
                    'match_id' => $match->id,
                    'exception' => $exception->getMessage(),
                ]);
                $this->warn("Échec match #{$match->id} : {$exception->getMessage()}");
            }
        }

        $run->forceFill([
            'status' => $failed === 0 ? 'COMPLETED' : 'FAILED',
            'replayed' => $replayed,
            'skipped' => $skipped,
            'failed' => $failed,
            'finished_at_utc' => now()->utc(),
            'error_message' => $failed === 0 ? null : "{$failed} rencontre(s) en échec — voir les logs.",
        ])->save();

        $this->table(
            ['Considérées', 'Rejouées', 'Ignorées', 'Échecs'],
            [[$considered, $replayed, $skipped, $failed]]
        );

        if ($considered > $matches->count()) {
            $this->info(sprintf('Reste %d rencontre(s) à traiter : relancer la commande.', $considered - $matches->count()));
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
