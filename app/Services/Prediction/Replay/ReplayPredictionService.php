<?php

namespace App\Services\Prediction\Replay;

use App\Models\FootballMatch;
use App\Models\ReplayPrediction;
use App\Models\ReplayRun;
use App\Services\Prediction\MarketNormalizationService;
use App\Services\Prediction\PredictionClient;
use App\Services\Prediction\PredictionRevisionService;
use App\Services\Prediction\PredictionSettlementService;

/**
 * Rejeu d'une rencontre terminée sans pronostic officiel.
 *
 * Le moteur est appelé avec la charge « avant coup d'envoi » construite par
 * `ReplayInputs`, puis la sélection que le modèle aurait publiée est réglée
 * avec le score réel. Rien n'est écrit dans `predictions`,
 * `prediction_evaluations`, `feature_snapshots` ni dans la chaîne d'intégrité :
 * le rejeu ne peut donc ni compter dans les statistiques officielles, ni
 * apparaître comme « Pronostic publié ».
 */
class ReplayPredictionService
{
    /** Identifiant stable du pipeline de rejeu (jamais une version publiée). */
    public const POLICY_VERSION = 'replay_v1';

    public function __construct(
        private readonly ReplayInputs $inputs,
        private readonly PredictionClient $client,
        private readonly PredictionRevisionService $revisions,
        private readonly PredictionSettlementService $settlements,
    ) {
    }

    /**
     * @return array{status: string, replay: ReplayPrediction|null}
     */
    public function replay(FootballMatch $match, ReplayRun $run, bool $force = false): array
    {
        $existing = ReplayPrediction::where('match_id', $match->id)->first();
        if ($existing && ! $force) {
            return ['status' => 'skipped', 'replay' => $existing];
        }

        $built = $this->inputs->build($match);
        $result = $this->client->predict($built['payload']);

        $probabilities = $result['probabilities'] ?? null;
        $hasProbabilities = is_array($probabilities)
            && isset($probabilities['home']['p'], $probabilities['draw']['p'], $probabilities['away']['p']);

        $review = $this->revisions->review($result, [
            'match_id' => (string) $match->id,
            'home_team' => $match->homeTeam->name,
            'away_team' => $match->awayTeam->name,
            'quality_score' => $built['quality']['score'],
            'quality_breakdown' => $built['quality']['breakdown'],
            'market_probabilities' => $built['traces']['market_probabilities_as_of'],
            'absence_penalty' => ['home' => 0.0, 'away' => 0.0],
            'rest_days' => [
                'home' => $built['payload']['rest_days_home'],
                'away' => $built['payload']['rest_days_away'],
            ],
            'missing_data' => $built['quality']['missing'],
            'recent_form' => $built['traces']['recent_form_as_of'],
            'odds_context' => $built['odds_context'],
        ]);

        // Le candidat Python est la sélection du modèle : la revue locale ne
        // peut pas la remplacer par une estimation produite après le match.
        $candidate = $review['python_candidate'] ?? $review['initial_candidate'] ?? null;
        $settlement = $this->settle($match, is_array($candidate) ? $candidate : null);

        $attributes = [
            'replay_run_id' => $run->id,
            'match_date_utc' => $match->match_date_utc,
            'data_cutoff_utc' => $match->match_date_utc,
            'competition_code' => $match->league?->code,
            'season' => $match->season?->name,
            'model_version' => (string) ($result['model']['version'] ?? 'unknown'),
            'calibration_version' => $result['model']['calibration_version'] ?? null,
            'home_lambda' => $hasProbabilities ? ($result['expected_goals']['home'] ?? null) : null,
            'away_lambda' => $hasProbabilities ? ($result['expected_goals']['away'] ?? null) : null,
            'prob_home' => $hasProbabilities ? $probabilities['home']['p'] : null,
            'prob_draw' => $hasProbabilities ? $probabilities['draw']['p'] : null,
            'prob_away' => $hasProbabilities ? $probabilities['away']['p'] : null,
            'confidence_tier' => $result['confidence_tier'] ?? null,
            'quality_tier' => $result['quality']['tier'] ?? $built['quality']['tier'],
            'quality_score' => $built['quality']['score'],
            'is_abstained' => $candidate === null,
            'market' => is_array($candidate) ? $candidate['market'] : null,
            'selection' => is_array($candidate) ? $candidate['selection'] : null,
            'line' => is_array($candidate) && isset($candidate['line']) ? (float) $candidate['line'] : null,
            'probability' => is_array($candidate) ? ($candidate['probability'] ?? null) : null,
            'label' => is_array($candidate) ? $this->label($match, $candidate) : null,
            'market_family' => is_array($candidate) ? ($candidate['family'] ?? null) : null,
            'verdict' => $settlement['verdict'],
            'actual_label' => $settlement['actual_label'],
            'brier_1n2' => $hasProbabilities ? $this->brier($match, $probabilities) : null,
            'warnings_json' => array_values(array_unique(array_merge(
                (array) ($result['warnings'] ?? []),
                $built['quality']['missing'],
                ['replay_isolated_from_official_stats']
            ))),
            'inputs_json' => [
                'payload' => $built['payload'],
                'odds_context' => $built['odds_context'],
                'quality' => $built['quality'],
                'traces' => $built['traces'],
                'review_policy' => PredictionRevisionService::POLICY_VERSION,
                'replay_policy' => self::POLICY_VERSION,
            ],
            'result_json' => $this->compactResult($result),
        ];

        $replay = ReplayPrediction::updateOrCreate(
            ['match_id' => $match->id],
            $attributes
        );

        return ['status' => 'replayed', 'replay' => $replay];
    }

    /**
     * Trace compacte de la réponse du moteur : les éléments qui expliquent le
     * rejeu (probabilités, xG attendus, qualité, avertissements, scores les
     * plus probables) sont conservés ; le catalogue complet des marchés
     * calculés — 190 Ko par rencontre — n'est pas dupliqué en base.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public function compactResult(array $result): array
    {
        $probabilities = [];
        foreach (['home', 'draw', 'away'] as $outcome) {
            $probabilities[$outcome] = [
                'p' => $result['probabilities'][$outcome]['p'] ?? null,
                'ci80' => $result['probabilities'][$outcome]['ci80'] ?? null,
                'ci95' => $result['probabilities'][$outcome]['ci95'] ?? null,
            ];
        }

        return [
            'model' => $result['model'] ?? null,
            'computed_at' => $result['computed_at'] ?? null,
            'data_snapshot_hash' => $result['data_snapshot_hash'] ?? null,
            'expected_goals' => $result['expected_goals'] ?? null,
            'probabilities' => $probabilities,
            'quality' => $result['quality'] ?? null,
            'confidence_tier' => $result['confidence_tier'] ?? null,
            'abstain' => $result['abstain'] ?? null,
            'limited_data_mode' => $result['limited_data_mode'] ?? null,
            'abstain_reason' => $result['abstain_reason'] ?? null,
            'warnings' => array_values((array) ($result['warnings'] ?? [])),
            'top_scores' => array_slice((array) ($result['top_scores'] ?? []), 0, 5),
            'matrix' => $result['matrix'] ?? null,
            'market_coverage' => $result['market_coverage'] ?? null,
        ];
    }

    /**
     * Règlement de la sélection rejouée avec le score réel de la rencontre.
     * Aucun verdict n'est produit quand les données ne permettent pas de
     * trancher : le rejeu reste UNSETTLED au lieu de deviner.
     *
     * @param  array<string, mixed>|null  $candidate
     * @return array{verdict: string|null, actual_label: string|null}
     */
    private function settle(FootballMatch $match, ?array $candidate): array
    {
        if ($candidate === null || $match->home_score === null || $match->away_score === null) {
            return ['verdict' => null, 'actual_label' => null];
        }

        $homeGoals = (int) $match->home_score;
        $awayGoals = (int) $match->away_score;
        $actualResult = $homeGoals === $awayGoals ? 'draw' : ($homeGoals > $awayGoals ? 'home' : 'away');
        $home = (string) ($match->homeTeam?->short_name ?? $match->homeTeam?->name ?? 'Domicile');
        $away = (string) ($match->awayTeam?->short_name ?? $match->awayTeam?->name ?? 'Extérieur');

        $resolved = $this->settlements->selectionOutcome(
            (string) $candidate['market'],
            (string) $candidate['selection'],
            $homeGoals,
            $awayGoals,
            $actualResult,
            $home,
            $away,
            $this->settlements->matchContext($match)
        );

        if ($resolved === null) {
            return ['verdict' => ReplayPrediction::VERDICT_UNSETTLED, 'actual_label' => null];
        }

        $verdict = ! empty($resolved['push'])
            ? ReplayPrediction::VERDICT_PUSH
            : ($resolved['hit'] ? ReplayPrediction::VERDICT_WON : ReplayPrediction::VERDICT_LOST);

        return ['verdict' => $verdict, 'actual_label' => $resolved['actual_label'] ?? null];
    }

    /**
     * Brier 1N2 (somme des trois classes) : mesure le rejeu lui-même, sans
     * toucher aux métriques officielles.
     *
     * @param  array<string, array<string, mixed>>  $probabilities
     */
    private function brier(FootballMatch $match, array $probabilities): ?float
    {
        if ($match->home_score === null || $match->away_score === null) {
            return null;
        }

        $actual = $match->home_score === $match->away_score
            ? 'draw'
            : ($match->home_score > $match->away_score ? 'home' : 'away');

        $total = 0.0;
        foreach (['home', 'draw', 'away'] as $outcome) {
            $p = (float) ($probabilities[$outcome]['p'] ?? 0.0);
            $total += ($p - ($outcome === $actual ? 1.0 : 0.0)) ** 2;
        }

        return round($total, 6);
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function label(FootballMatch $match, array $candidate): ?string
    {
        $home = (string) ($match->homeTeam?->name ?? $match->homeTeam?->short_name ?? 'Domicile');
        $away = (string) ($match->awayTeam?->name ?? $match->awayTeam?->short_name ?? 'Extérieur');
        $line = isset($candidate['line']) && is_numeric($candidate['line']) ? (float) $candidate['line'] : null;

        $label = MarketNormalizationService::getSelectionLabel(
            (string) $candidate['market'],
            (string) $candidate['selection'],
            $home,
            $away,
            $line
        );

        return $label ?? ($candidate['label'] ?? null);
    }
}
