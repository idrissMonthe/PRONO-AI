<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Models\ModelVersion;
use App\Models\TeamMatchStat;
use App\Services\Prediction\PredictionClient;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

class TrainPredictionModelCommand extends Command
{
    protected $signature = 'oracle:train-model {--limit=20000 : Nombre maximal de matchs récents} {--force : Recalcule le candidat en conservant la validation stricte avant promotion}';
    protected $description = 'Entraîne le modèle Dixon-Coles sur les matchs terminés disponibles.';

    public function handle(PredictionClient $predictionClient): int
    {
        $finished = fn () => FootballMatch::with(['homeTeam', 'awayTeam', 'league:id,code', 'season:id,name'])
            ->where('status', 'FINISHED')
            // Ne jamais apprendre à partir d'un match daté dans le futur,
            // même si un fournisseur l'a marqué FINISHED avec un score.
            ->where('match_date_utc', '<=', now()->utc())
            ->whereNotNull('home_score')
            ->whereNotNull('away_score');

        $recent = $finished()
            ->orderByDesc('match_date_utc')
            ->limit(max(5, min(50000, (int) $this->option('limit'))))
            ->get();

        // L'historique des coupes (Copa del Rey, Coppa Italia, Coupe de France)
        // est plus ancien que la fenêtre des matchs récents : il est toujours
        // ajouté pour que les coupes enrichissent réellement l'entraînement,
        // y compris pour les clubs amateurs sans historique de championnat.
        $historicalCups = $finished()
            ->where(function ($query) {
                $query->where(function ($inner) {
                    $inner->where('data_source', 'openfootball-world')
                        ->whereHas('league', fn ($league) => $league->whereIn('code', ['CDR', 'CI']));
                })->orWhere(function ($inner) {
                    $inner->where('data_source', 'espn')
                        ->whereHas('league', fn ($league) => $league->where('code', 'CDF'));
                });
            })
            ->get();

        $matches = $recent
            ->concat($historicalCups)
            ->unique('id')
            ->sortByDesc(fn (FootballMatch $match) => $match->match_date_utc->getTimestamp())
            ->values();

        // Une seule requête pour toutes les statistiques : les champs xG
        // restent nuls quand aucune source ne les a mesurés.
        $stats = TeamMatchStat::query()
            ->whereIn('match_id', $matches->pluck('id')->all())
            ->get()
            ->keyBy(fn (TeamMatchStat $stat): string => $stat->match_id.':'.$stat->team_id);

        // Une source xG par compétition et par saison. Une source licenciée qui
        // ne couvre qu'une ligue n'est plus écartée au profit d'une autre
        // majoritaire ailleurs. Dans une même poule, une seule source reste
        // retenue : le modèle n'apprend jamais sur un mélange local.
        $scopeByMatch = $matches->mapWithKeys(fn (FootballMatch $match): array => [
            $match->id => ($match->league?->code ?? 'inconnu').'|'.($match->season?->name ?? 'inconnu'),
        ])->all();
        $xgByScope = TeamMatchStat::trainingXgProvidersByScope(
            $stats->values(),
            fn (TeamMatchStat $stat): string => $scopeByMatch[$stat->match_id] ?? 'inconnu|inconnu',
        );
        $this->line('Sources xG retenues : '.($xgByScope === []
            ? 'aucune'
            : collect($xgByScope)->map(fn (array $entry, string $scope): string => $scope.' → '.$entry['provider'])->implode(', ')).'.');
        foreach ($xgByScope as $scope => $entry) {
            if ($entry['dropped'] !== []) {
                $this->warn("xG de plusieurs sources pour {$scope} : {$entry['provider']} retenu, écarté : ".implode(', ', $entry['dropped']).'.');
            }
        }

        $rows = $matches->map(function (FootballMatch $match) use ($stats, $xgByScope, $scopeByMatch): array {
            $home = $stats->get($match->id.':'.$match->home_team_id);
            $away = $stats->get($match->id.':'.$match->away_team_id);
            $xgProvider = $xgByScope[$scopeByMatch[$match->id] ?? 'inconnu|inconnu']['provider'] ?? null;

            return [
                'home_team' => $match->homeTeam->name,
                'away_team' => $match->awayTeam->name,
                'home_goals' => $match->home_score,
                'away_goals' => $match->away_score,
                'ht_home_score' => $match->ht_home_score,
                'ht_away_score' => $match->ht_away_score,
                'days_ago' => max(0, (int) Carbon::parse($match->match_date_utc)->diffInDays(now())),
                'is_neutral' => (bool) $match->is_neutral_ground,
                'competition' => $match->league?->code,
                // Le xG de football-data.co.uk est exclu : ses conditions
                // interdisent l'entraînement d'un modèle d'IA. Les scores,
                // tirs et cotes de cette source restent utilisés pour les
                // autres marchés.
                'home_xg' => $home?->trainingXg($xgProvider),
                'away_xg' => $away?->trainingXg($xgProvider),
                'home_shots' => $home?->shots,
                'away_shots' => $away?->shots,
                'home_shots_on_target' => $home?->shots_on_target,
                'away_shots_on_target' => $away?->shots_on_target,
            ];
        })->values()->all();

        $matches = $rows;

        $withXg = collect($matches)->filter(fn (array $row): bool => $row['home_xg'] !== null && $row['away_xg'] !== null)->count();
        $this->line("Matchs avec xG mesuré : {$withXg} / ".count($matches).'.');

        if (count($matches) < 5) {
            $this->error('Au moins 5 matchs terminés sont nécessaires pour entraîner le modèle.');
            return self::FAILURE;
        }

        try {
            $forced = (bool) $this->option('force');
            if ($forced) {
                $this->warn('Recalcul forcé du candidat : validation et non-régression restent obligatoires si un modèle est déjà servi.');
            }

            $result = $predictionClient->train($matches, $forced);
            $this->renderValidationScope($result['validation_report'] ?? null);
            $this->renderChampionComparison($result['validation_report'] ?? null);
            if (! ($result['accepted'] ?? true)) {
                $this->warn('Candidat rejeté : le modèle existant a été conservé ('.($result['decision_reason'] ?? 'validation chronologique non concluante').').');
                if (isset($result['holdout_log_loss'], $result['baseline_log_loss'])) {
                    $this->line(sprintf(
                        'Log loss chronologique : candidat %.4f · référence Laplace du pli d’entraînement %.4f.',
                        (float) $result['holdout_log_loss'],
                        (float) $result['baseline_log_loss'],
                    ));
                }
                if (isset($result['served_model_log_loss'], $result['holdout_log_loss'])) {
                    $tolerance = $result['served_model_log_loss_tolerance'] ?? null;
                    $this->line(sprintf(
                        'Modèle servi conservé : candidat %.4f · modèle servi %.4f%s.',
                        (float) $result['holdout_log_loss'],
                        (float) $result['served_model_log_loss'],
                        is_numeric($tolerance)
                            ? sprintf(
                                ' · incertitude estimée ± %.4f (informatif; rejet dès que le candidat est supérieur)',
                                (float) $tolerance,
                            )
                            : '',
                    ));
                }

                return self::SUCCESS;
            }

            $modelLabels = [
                'dixon_coles' => 'Dixon-Coles',
                'elo' => 'Elo',
                'market_specialists' => 'Spécialistes de marchés',
            ];
            foreach ($modelLabels as $key => $label) {
                $model = $result['models'][$key] ?? null;
                if (! is_array($model) || ! ($model['trained'] ?? false)) {
                    $this->error("L’entraînement du modèle {$label} n’a pas abouti.");
                    return self::FAILURE;
                }

                if ($key === 'dixon_coles') {
                    $this->line("{$label} : entraînement réussi ({$model['item_count']} équipes modélisées sur {$model['observed_count']} observées).");
                    continue;
                }

                $unit = $key === 'market_specialists' ? 'matchs' : 'équipes';
                $this->line("{$label} : entraînement réussi ({$model['item_count']} {$unit}).");
            }

            $this->info("Modèles entraînés sur {$result['match_count']} matchs et {$result['team_count']} équipes observées.");
            $this->line('Décision de validation : '.($result['decision_reason'] ?? 'acceptée').'.');
            if (isset($result['holdout_log_loss'], $result['baseline_log_loss'])) {
                $this->line(sprintf(
                    'Log loss chronologique : candidat %.4f · référence Laplace du pli d’entraînement %.4f.',
                    (float) $result['holdout_log_loss'],
                    (float) $result['baseline_log_loss'],
                ));
            }
            $this->line("Hash d’entraînement : {$result['training_hash']}");
            $this->recordModelHashes($predictionClient, $result);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Échec de l’entraînement : '.$e->getMessage());
            return self::FAILURE;
        }
    }

    /** Détaille la comparaison appariée au champion et le sous-échantillon CDF. */
    private function renderChampionComparison(mixed $report): void
    {
        if (! is_array($report)) {
            return;
        }

        $champion = $report['production_champion_comparison'] ?? null;
        if (is_array($champion) && ($champion['available'] ?? false)) {
            $candidateLoss = $champion['candidate']['one_x_two']['log_loss'] ?? null;
            $championLoss = $champion['production_champion']['one_x_two']['log_loss'] ?? null;
            $delta = $champion['delta_log_loss'] ?? null;
            if (is_numeric($candidateLoss) && is_numeric($championLoss)) {
                $this->line(sprintf(
                    'Comparaison appariée au champion : candidat %.4f · champion %.4f%s · plis %s · %s matchs.',
                    (float) $candidateLoss,
                    (float) $championLoss,
                    is_numeric($delta) ? sprintf(' · écart %+.4f', (float) $delta) : '',
                    implode(',', (array) ($champion['folds'] ?? [])),
                    (int) ($champion['sample_size'] ?? 0),
                ));
            }
        }

        $elc = $report['competition_comparisons']['ELC'] ?? null;
        if (is_array($elc) && isset($elc['candidate']['one_x_two']['log_loss'])) {
            $this->line(sprintf(
                'Validation ELC : %d matchs · avec offset %.4f · sans offset %.4f · écart %+.4f.',
                (int) ($elc['sample_size'] ?? 0),
                (float) $elc['candidate']['one_x_two']['log_loss'],
                (float) ($elc['candidate_pooled']['one_x_two']['log_loss'] ?? 0),
                (float) ($elc['delta_log_loss'] ?? 0),
            ));
        }

        $cdf = $report['competition_comparisons']['CDF'] ?? null;
        if (is_array($cdf) && isset($cdf['candidate']['one_x_two']['log_loss'])) {
            $this->line(sprintf(
                'Validation CDF : %d matchs · candidat %.4f · candidat sans offset %.4f · écart %+.4f (erreur-type %.4f).',
                (int) ($cdf['sample_size'] ?? 0),
                (float) $cdf['candidate']['one_x_two']['log_loss'],
                (float) ($cdf['candidate_pooled']['one_x_two']['log_loss'] ?? 0),
                (float) ($cdf['delta_log_loss'] ?? 0),
                (float) ($cdf['delta_stderr'] ?? 0),
            ));
        }
    }

    /** Affiche clairement ce que le rapport walk-forward mesure et exclut. */
    private function renderValidationScope(mixed $report): void
    {
        if (! is_array($report)) {
            $this->warn('Rapport walk-forward absent : la portée de validation ne peut pas être vérifiée.');

            return;
        }

        $scope = $report['forecast_scope'] ?? [];
        $validated = $scope['validated_components'] ?? [];
        $excluded = $scope['excluded_components'] ?? [];
        $this->line('Portée validée : '.($validated ? implode(', ', $validated) : 'non précisée').'.');
        $this->line('Composants hors validation : '.($excluded ? implode(', ', $excluded) : 'aucun déclaré').'.');

        if (($report['available'] ?? false) !== true) {
            $this->warn('Validation chronologique indisponible : '.($report['reason'] ?? 'cause non précisée').'.');
        }

        if (($report['promotion_eligible'] ?? true) !== true) {
            $this->warn('Promotion bloquée : '.($report['promotion_block_reason'] ?? 'la validation ne couvre pas toute la prédiction publiée').'.');
        }
    }

    /**
     * Trace le modèle réellement servi : data_hash (les données d'entraînement)
     * et artifact_hash (le fichier d'état écrit par le service). La comparaison
     * avec /v1/model/info permet de détecter un artefact plus ancien que la base.
     */
    private function recordModelHashes(PredictionClient $predictionClient, array $result): void
    {
        $info = $predictionClient->modelInfo();
        $versionName = (string) ($info['version'] ?? 'M3_MARKET_SPECIALISTS_v6');
        $trainingHash = $result['training_hash'] ?? ($info['training_hash'] ?? null);
        $artifactHash = $result['artifact_hash'] ?? ($info['artifact_hash'] ?? null);

        if (! is_string($trainingHash) || $trainingHash === '') {
            $this->warn('Hash d’entraînement absent : la version en base n’a pas été mise à jour.');

            return;
        }

        $model = ModelVersion::firstOrCreate(
            ['version_name' => $versionName],
            ['family' => 'hybrid', 'algorithm' => 'Dixon-Coles + marché calibré', 'status' => 'candidate']
        );

        $attributes = ['data_hash' => $trainingHash];
        if (is_string($artifactHash) && $artifactHash !== '') {
            $attributes['artifact_hash'] = $artifactHash;
        }
        $model->forceFill($attributes)->save();

        $this->line("Modèle servi : {$versionName} — data_hash enregistré dans model_versions.");
        if (! isset($attributes['artifact_hash'])) {
            $this->warn('Hash d’artefact indisponible : impossible de vérifier le fichier servi.');

            return;
        }

        $this->line("Hash d’artefact : {$attributes['artifact_hash']}");
        if (isset($info['artifact_hash']) && $info['artifact_hash'] !== $attributes['artifact_hash']) {
            $this->warn('Le hash relu via /v1/model/info diffère de celui du train : artefact suspect.');
        }
    }
}
