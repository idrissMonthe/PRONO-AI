<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Une exécution du pipeline de rejeu. Elle ne contient que des compteurs :
 * aucune statistique officielle n'est dérivée de ces lignes.
 */
class ReplayRun extends Model
{
    protected $fillable = [
        'label',
        'status',
        'model_version',
        'policy_version',
        'window_start_utc',
        'window_end_utc',
        'matches_considered',
        'replayed',
        'skipped',
        'failed',
        'context_json',
        'error_message',
        'started_at_utc',
        'finished_at_utc',
    ];

    protected $casts = [
        'window_start_utc' => 'datetime',
        'window_end_utc' => 'datetime',
        'started_at_utc' => 'datetime',
        'finished_at_utc' => 'datetime',
        'context_json' => 'array',
        'matches_considered' => 'integer',
        'replayed' => 'integer',
        'skipped' => 'integer',
        'failed' => 'integer',
    ];

    public function predictions(): HasMany
    {
        return $this->hasMany(ReplayPrediction::class);
    }
}
