<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScoreSourceStatus extends Model
{
    protected $fillable = [
        'league_code',
        'league_name',
        'primary_source',
        'last_score_source',
        'last_score_at_utc',
        'last_score_count',
        'espn_fallback_active',
        'fallback_reason',
        'checked_at_utc',
    ];

    protected $casts = [
        'last_score_at_utc' => 'datetime',
        'checked_at_utc' => 'datetime',
        'espn_fallback_active' => 'boolean',
        'last_score_count' => 'integer',
    ];
}
