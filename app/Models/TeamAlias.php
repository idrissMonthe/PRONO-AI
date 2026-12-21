<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class TeamAlias extends Model
{
    use HasFactory;

    /**
     * Heure de coup d'envoi collée au nom par un fournisseur :
     * « 12:30 », « 20h45 ». Elle ne désigne aucune équipe.
     */
    private const KICKOFF_TIME_PATTERN = '/(?<!\d)\d{1,2}[ ]?(?::|h)[ ]?\d{2}(?!\d)/iu';

    protected $fillable = [
        'team_id',
        'alias',
        'source',
        'confidence',
        'is_validated',
    ];

    protected $casts = [
        'confidence' => 'decimal:2',
        'is_validated' => 'boolean',
    ];

    /**
     * Garde-fou : aucun alias ne garde une heure de coup d'envoi, quel que
     * soit le code qui l'écrit. Un alias qui n'est qu'une heure n'est pas
     * enregistré.
     */
    protected static function booted(): void
    {
        static::saving(function (TeamAlias $alias): bool {
            $alias->alias = static::stripKickoffTime((string) $alias->alias);

            return $alias->alias !== '';
        });
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Retire une heure de coup d'envoi d'un nom fournisseur :
     * « 12:30 Milton Keynes Dons » devient « Milton Keynes Dons ».
     */
    public static function stripKickoffTime(string $alias): string
    {
        return Str::squish(trim((string) preg_replace(self::KICKOFF_TIME_PATTERN, ' ', $alias)));
    }

    public static function hasKickoffTime(string $alias): bool
    {
        return preg_match(self::KICKOFF_TIME_PATTERN, $alias) === 1;
    }
}
