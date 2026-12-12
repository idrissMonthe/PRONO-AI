<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamMatchStat extends Model
{
    use HasFactory;

    /**
     * Sources dont le xG ne peut pas servir à entraîner le modèle.
     *
     * Les conditions d'utilisation de football-data.co.uk interdisent
     * l'usage de leurs données pour entraîner un modèle d'IA. Leurs scores,
     * tirs et cotes restent importés et servent les autres marchés ; seul leur
     * xG est écarté de l'entraînement, du backtest et de l'état du modèle.
     *
     * @var array<int, string>
     */
    public const XG_TRAINING_EXCLUDED_PROVIDERS = ['football-data-uk'];

    /**
     * Fournisseur de la valeur xG stockée. `xg_provider` fait foi ; la
     * provenance de la ligne n'est qu'un repli pour les anciennes données.
     */
    public function xgProvider(): ?string
    {
        if ($this->xg === null) {
            return null;
        }

        $provider = $this->xg_provider ?: $this->provider;

        return $provider === null || $provider === '' ? null : (string) $provider;
    }

    /**
     * xG utilisable pour l'entraînement.
     *
     * Null si la source l'interdit, ou si un fournisseur précis est demandé et
     * que cette valeur vient d'un autre. Le second cas garantit qu'un modèle
     * n'apprend jamais sur deux sources de xG à la fois.
     */
    public function trainingXg(?string $onlyProvider = null): ?float
    {
        $provider = $this->xgProvider();
        if ($provider === null) {
            return null;
        }

        if (in_array($provider, self::XG_TRAINING_EXCLUDED_PROVIDERS, true)) {
            return null;
        }

        if ($onlyProvider !== null && $provider !== $onlyProvider) {
            return null;
        }

        return (float) $this->xg;
    }

    /**
     * Fournisseur de xG retenu pour chaque portée (compétition + saison, par
     * exemple). Deux compétitions peuvent donc utiliser deux sources
     * différentes : une source licenciée qui ne couvre qu'une ligue n'est plus
     * écartée parce qu'une autre source est majoritaire ailleurs.
     *
     * À l'intérieur d'une portée, la règle reste stricte : une seule source,
     * la plus fréquente ; les autres valeurs sont signalées comme écartées.
     *
     * @param  iterable<int, TeamMatchStat>  $stats
     * @param  callable(TeamMatchStat): string  $scopeOf  Portée d'une statistique
     * @return array<string, array{provider: string, dropped: array<int, string>}>
     */
    public static function trainingXgProvidersByScope(iterable $stats, callable $scopeOf): array
    {
        $byScope = [];
        foreach ($stats as $stat) {
            $provider = $stat->xgProvider();
            if ($provider === null || in_array($provider, self::XG_TRAINING_EXCLUDED_PROVIDERS, true)) {
                continue;
            }
            $scope = $scopeOf($stat);
            $byScope[$scope][$provider] = ($byScope[$scope][$provider] ?? 0) + 1;
        }

        $retained = [];
        foreach ($byScope as $scope => $counts) {
            $provider = self::pickProvider($counts);
            if ($provider === null) {
                continue;
            }
            $retained[$scope] = [
                'provider' => $provider,
                'dropped' => array_values(array_diff(array_keys($counts), [$provider])),
            ];
        }

        return $retained;
    }

    /**
     * @param  iterable<int, TeamMatchStat>  $stats
     * @return array<string, int>
     */
    private static function providerCounts(iterable $stats): array
    {
        $counts = [];
        foreach ($stats as $stat) {
            $provider = $stat->xgProvider();
            if ($provider === null || in_array($provider, self::XG_TRAINING_EXCLUDED_PROVIDERS, true)) {
                continue;
            }
            $counts[$provider] = ($counts[$provider] ?? 0) + 1;
        }

        return $counts;
    }

    /** @param array<string, int> $counts */
    private static function pickProvider(array $counts): ?string
    {
        if ($counts === []) {
            return null;
        }

        ksort($counts);
        arsort($counts);

        return (string) array_key_first($counts);
    }

    protected $fillable = [
        'match_id',
        'team_id',
        'provider',
        'xg_provider',
        'is_home',
        'shots',
        'shots_on_target',
        'corners',
        'fouls',
        'offsides',
        'yellow_cards',
        'red_cards',
        'xg',
        'possession_pct',
    ];

    protected $casts = [
        'is_home' => 'boolean',
        'xg' => 'decimal:2',
        'possession_pct' => 'decimal:2',
    ];

    public function match(): BelongsTo
    {
        return $this->belongsTo(FootballMatch::class, 'match_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
