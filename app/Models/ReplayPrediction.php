<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pronostic reconstitué après coup pour une rencontre qui n'avait reçu aucun
 * pronostic officiel avant son coup d'envoi.
 *
 * Ces lignes ne sont jamais lues par les statistiques officielles, le
 * règlement (`prediction_evaluations`) ni le panneau « Pronostic publié » :
 * elles vivent dans leur propre table et sont présentées comme un rejeu.
 */
class ReplayPrediction extends Model
{
    public const VERDICT_WON = 'WON';

    public const VERDICT_LOST = 'LOST';

    public const VERDICT_PUSH = 'PUSH';

    /** Sélection non réglable avec les données disponibles. */
    public const VERDICT_UNSETTLED = 'UNSETTLED';

    protected $fillable = [
        'replay_run_id',
        'match_id',
        'match_date_utc',
        'data_cutoff_utc',
        'competition_code',
        'season',
        'model_version',
        'calibration_version',
        'home_lambda',
        'away_lambda',
        'prob_home',
        'prob_draw',
        'prob_away',
        'confidence_tier',
        'quality_tier',
        'quality_score',
        'is_abstained',
        'market',
        'selection',
        'line',
        'probability',
        'label',
        'market_family',
        'verdict',
        'actual_label',
        'brier_1n2',
        'warnings_json',
        'inputs_json',
        'result_json',
    ];

    protected $casts = [
        'match_date_utc' => 'datetime',
        'data_cutoff_utc' => 'datetime',
        'is_abstained' => 'boolean',
        'home_lambda' => 'decimal:4',
        'away_lambda' => 'decimal:4',
        'prob_home' => 'decimal:4',
        'prob_draw' => 'decimal:4',
        'prob_away' => 'decimal:4',
        'quality_score' => 'decimal:2',
        'line' => 'decimal:2',
        'probability' => 'decimal:6',
        'brier_1n2' => 'decimal:6',
        'warnings_json' => 'array',
        'inputs_json' => 'array',
        'result_json' => 'array',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(ReplayRun::class, 'replay_run_id');
    }

    public function match(): BelongsTo
    {
        return $this->belongsTo(FootballMatch::class, 'match_id');
    }

    /** Le modèle s'est abstenu : aucune sélection à présenter. */
    public function isAbstention(): bool
    {
        return $this->is_abstained || $this->market === null || $this->selection === null;
    }

    public function verdictLabel(): string
    {
        return match ($this->verdict) {
            self::VERDICT_WON => 'Rejeu correct',
            self::VERDICT_LOST => 'Rejeu à revoir',
            self::VERDICT_PUSH => 'Rejeu remboursé',
            self::VERDICT_UNSETTLED => 'Rejeu non réglé',
            default => 'Rejeu en attente',
        };
    }
}
