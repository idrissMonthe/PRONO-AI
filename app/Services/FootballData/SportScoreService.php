<?php

namespace App\Services\FootballData;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Source gratuite de scores en direct (SportScore).
 *
 * Le flux est mis en cache côté serveur (30 s par défaut) pour respecter la
 * limite publique (~10 000 requêtes/jour) et éviter un appel externe à chaque
 * requête. Une panne du fournisseur ne bloque jamais la page : la réponse
 * vide est mise en cache brièvement et les scores locaux restent affichés.
 */
class SportScoreService
{
    public const SOURCE = 'SportScore';
    public const ATTRIBUTION_URL = 'https://sportscore.com/';

    public function enabled(): bool
    {
        return (bool) config('services.sportscore.enabled', true);
    }

    /**
     * Flux normalisé des matchs SportScore.
     *
     * @return array{matches: array<int, array<string, mixed>>, updated_at: ?string, fetched_at: ?string, available: bool, cached: bool, error?: string}
     */
    public function feed(): array
    {
        $empty = [
            'matches' => [],
            'updated_at' => null,
            'fetched_at' => null,
            'available' => false,
            'cached' => false,
        ];

        if (! $this->enabled()) {
            return $empty;
        }

        $cacheKey = (string) config('services.sportscore.cache_key', 'sportscore:live:football');
        $ttl = max(10, (int) config('services.sportscore.cache_seconds', 30));

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            $cached['cached'] = true;

            return $cached;
        }

        $result = $empty;
        $result['fetched_at'] = now()->toIso8601String();

        try {
            $url = rtrim((string) config('services.sportscore.base_url', self::ATTRIBUTION_URL), '/')
                . '/api/widget/matches/';

            $response = Http::timeout(max(3, (int) config('services.sportscore.timeout', 8)))
                ->acceptJson()
                ->get($url, [
                    'sport' => 'football',
                    'limit' => min(50, max(1, (int) config('services.sportscore.limit', 50))),
                    'src' => (string) config('services.sportscore.src', 'pronoia'),
                ]);

            if (! $response->ok()) {
                throw new \RuntimeException('SportScore HTTP '.$response->status());
            }

            $payload = $response->json();
            $matches = [];

            foreach (($payload['matches'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $home = trim((string) ($row['home'] ?? ''));
                $away = trim((string) ($row['away'] ?? ''));
                if ($home === '' || $away === '') {
                    continue;
                }

                $kickoff = null;
                if (! empty($row['time'])) {
                    try {
                        $kickoff = Carbon::parse((string) $row['time'])->utc()->toIso8601String();
                    } catch (Throwable) {
                        $kickoff = null;
                    }
                }

                $matches[] = [
                    'home' => $home,
                    'away' => $away,
                    'home_key' => $this->normalizeTeam($home),
                    'away_key' => $this->normalizeTeam($away),
                    'home_score' => is_numeric($row['home_score'] ?? null) ? (int) $row['home_score'] : null,
                    'away_score' => is_numeric($row['away_score'] ?? null) ? (int) $row['away_score'] : null,
                    'status' => strtolower(trim((string) ($row['status'] ?? ''))),
                    'status_text' => trim((string) ($row['status_text'] ?? '')),
                    'minute' => is_numeric($row['live_minute'] ?? null) ? (int) $row['live_minute'] : null,
                    'kickoff_utc' => $kickoff,
                    'competition' => trim((string) ($row['competition'] ?? '')),
                ];
            }

            $result['matches'] = $matches;
            $result['updated_at'] = $payload['updated'] ?? now()->toIso8601String();
            $result['available'] = true;
        } catch (Throwable $exception) {
            // Pas d'erreur visible côté page : on garde les scores locaux.
            $result['error'] = $exception->getMessage();
        }

        Cache::put($cacheKey, $result, $ttl);

        return $result;
    }

    /**
     * Clé insensible aux accents, à la casse et aux suffixes de club.
     */
    public function normalizeTeam(string $name): string
    {
        $ascii = strtolower(Str::ascii($name));
        $ascii = preg_replace('/[^a-z0-9]+/', ' ', $ascii) ?? '';
        $noise = [
            'fc', 'cf', 'sc', 'afc', 'club', 'football', 'soccer', 'calcio', 'sv', 'vfl', 'vfb',
            'tsg', 'fsv', 'spvgg', 'ev', 'e.v', '1', 'w', 'women', 'womens', 'femenino',
            'feminin', 'fem', 'de', 'la', 'le', 'les', 'the', 'of', 'and', 'et', 'y', 'del',
            '1899', '1900', '1904', '1905', '1907', '1909', '1913', '1927', '1934',
        ];

        $tokens = array_values(array_filter(
            explode(' ', trim($ascii)),
            static fn (string $token): bool => $token !== ''
                && ! in_array($token, $noise, true)
                && ! ctype_digit($token)
        ));

        return implode(' ', $tokens) ?: trim($ascii);
    }

    /**
     * Rapproche deux libellés d'équipe tolérants (« OGC Nice » / « Nice »).
     */
    public function teamsMatch(string $leftKey, string $rightKey): bool
    {
        if ($leftKey === '' || $rightKey === '') {
            return false;
        }

        if ($leftKey === $rightKey) {
            return true;
        }

        $leftTokens = explode(' ', $leftKey);
        $rightTokens = explode(' ', $rightKey);
        $short = count($leftTokens) <= count($rightTokens) ? $leftTokens : $rightTokens;
        $long = count($leftTokens) <= count($rightTokens) ? $rightTokens : $leftTokens;

        foreach ($short as $token) {
            if (in_array($token, $long, true)) {
                continue;
            }

            // Tolère les formes abrégées (« Lyon » / « Lyonnais », « Brest » /
            // « Brestois ») sans rapprocher deux clubs différents.
            $prefixMatch = false;
            if (strlen($token) >= 4) {
                foreach ($long as $candidate) {
                    if (strlen($candidate) >= 4
                        && (str_starts_with($candidate, $token) || str_starts_with($token, $candidate))) {
                        $prefixMatch = true;
                        break;
                    }
                }
            }

            if (! $prefixMatch) {
                return false;
            }
        }

        return true;
    }

    public static function isLiveStatus(string $status): bool
    {
        $value = strtolower(trim($status));

        if ($value === '') {
            return false;
        }

        if (in_array($value, [
            'live', 'inplay', 'in_play', 'in progress', '1h', '2h', 'ht', 'halftime',
            'half time', 'half-time', 'paused', 'extra time', 'extra_time', 'penalties',
        ], true)) {
            return true;
        }

        return str_contains($value, 'live') || str_contains($value, 'progress');
    }

    public static function isFinishedStatus(string $status): bool
    {
        return in_array(strtolower(trim($status)), [
            'finished', 'ft', 'fulltime', 'full time', 'full_time', 'aet',
            'after extra time', 'ended',
        ], true);
    }

    public static function isHalfTimeStatus(string $status): bool
    {
        return in_array(strtolower(trim($status)), ['ht', 'halftime', 'half time', 'half-time', 'paused'], true);
    }
}
