<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PredictionRegeneration extends Model
{
    /** Première référence enregistrée pour une publication antérieure à la trace. */
    public const REASON_BASELINE = 'baseline';

    /** Les données envoyées au moteur ont changé. */
    public const REASON_DATA_CHANGED = 'data_changed';

    /** Régénération demandée avec --force. */
    public const REASON_FORCED = 'forced';

    /** Régénération demandée avec --match=ID. */
    public const REASON_MATCH_REQUESTED = 'match_requested';

    protected $fillable = [
        'match_id',
        'previous_prediction_id',
        'new_prediction_id',
        'previous_fingerprint',
        'fingerprint',
        'reason',
        'changed_fields',
        'input_json',
    ];

    protected $casts = [
        'changed_fields' => 'array',
        'input_json' => 'array',
    ];

    public function match(): BelongsTo
    {
        return $this->belongsTo(FootballMatch::class, 'match_id');
    }
}
