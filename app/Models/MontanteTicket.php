<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MontanteTicket extends Model
{
    public const TIERS = [
        'strict' => 'strict',
        'elargi' => 'élargi',
        'repli' => 'repli',
    ];

    protected $fillable = [
        'date_for',
        'tier',
        'signature',
        'legs_count',
        'combined_odds',
        'combined_probability',
        'selections_json',
        'status',
        'settled_at_utc',
        'profit_units',
    ];

    protected $casts = [
        'date_for' => 'date',
        'legs_count' => 'int',
        'combined_odds' => 'float',
        'combined_probability' => 'float',
        'selections_json' => 'array',
        'settled_at_utc' => 'datetime',
        'profit_units' => 'float',
    ];

    public function tierLabel(): string
    {
        return self::TIERS[$this->tier] ?? $this->tier;
    }
}
