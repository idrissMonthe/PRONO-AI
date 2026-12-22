<?php

namespace App\Services\FootballData;

use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Scores en direct gratuits via l'API scoreboard publique d'ESPN (sans clé).
 *
 * Complète SportScore, dont le flux public est limité aux 50 matchs les plus
 * récents : ESPN expose un scoreboard par compétition et par journée, ce qui
 * couvre les grands championnats européens et les coupes. Chaque couple
 * compétition/journée est mis en cache côté serveur pour limiter les appels.
 */
class EspnLiveScoresService
{
    public const SOURCE = 'ESPN';
    public const ATTRIBUTION_URL = 'https://www.espn.com/soccer/';

    public function __construct(private readonly SportScoreService $normalizer) {}

    public function enabled(): bool
    {
        return (bool) config('services.espn_live.enabled', true);
    }

    /**
     * @return array<string, string> code interne => slug ESPN
     */
    public function leagues(): array
    {
        $leagues = (array) config('services.espn_live.leagues', []);

        // Les coupes ESPN sont aussi configurées dans imports.espn_cups.
        // Les fusionner ici évite qu'un calendrier soit importé sans être
        // repris automatiquement par le flux live et le repli des résultats.
        foreach ((array) config('imports.espn_cups.competitions', []) as $code => $competition) {
            $code = strtoupper(trim((string) $code));
            $slug = trim((string) ($competition['slug'] ?? ''));
            if ($code !== '' && $slug !== '' && ! isset($leagues[$code])) {
                $leagues[$code] = $slug;
            }
        }

        return $leagues;
    }

    /**
     * Flux normalisé pour les compétitions et journées demandées.
     *
     * @param  array<string, array<int, string>>  $requests  code interne => dates Y-m-d
     * @param  bool  $writeCache  false en dry-run : lit ESPN sans écrire dans le cache (stocké en base)
     * @return array{matches: array<int, array<string, mixed>>, available: bool, cached: bool, updated_at: ?string, leagues: array<int, string>, errors: array<int, string>}
     */
    public function feed(array $requests, bool $writeCache = true): array
    {
        $empty = [
            'matches' => [],
            'available' => false,
            'cached' => true,
            'updated_at' => null,
            'leagues' => [],
            'errors' => [],
        ];

        if (! $this->enabled()) {
            return $empty;
        }

        $leagues = $this->leagues();
        $ttl = max(10, (int) config('services.espn_live.cache_seconds', 30));
        $timeout = max(3, (int) config('services.espn_live.timeout', 8));
        $base = rtrim((string) config('services.espn_live.base_url', 'https://site.api.espn.com/apis/site/v2/sports/soccer'), '/');
        $prefix = (string) config('services.espn_live.cache_key', 'espn:live:football');
        $aliases = $this->aliases();

        $matches = [];
        $available = false;
        $allCached = true;
        $anyRequest = false;
        $leaguesOk = [];
        $errors = [];
        $pending = [];

        foreach ($requests as $code => $dates) {
            $slug = $leagues[$code] ?? null;
            if (! is_string($slug) || $slug === '') {
                continue;
            }

            $days = [];
            foreach ((array) $dates as $date) {
                try {
                    $days[] = Carbon::parse((string) $date)->format('Ymd');
                } catch (Throwable) {
                    continue;
                }
            }
            $days = array_values(array_unique($days));

            foreach ($days as $day) {
                $anyRequest = true;
                $cacheKey = $prefix.':'.$slug.':'.$day;
                $cached = Cache::get($cacheKey);

                if (is_array($cached)) {
                    if (($cached['available'] ?? false) === true) {
                        $available = true;
                        $leaguesOk[$code] = true;
                    }
                    foreach (($cached['matches'] ?? []) as $match) {
                        if (is_array($match)) {
                            $matches[] = $match;
                        }
                    }

                    continue;
                }

                $allCached = false;
                $pending[] = [
                    'code' => $code,
                    'slug' => $slug,
                    'day' => $day,
                    'cache_key' => $cacheKey,
                ];
            }
        }

        // Les scoreboards manquants sont demandés en parallèle : la première
        // requête ne doit pas attendre une dizaine d'appels HTTP en série.
        if ($pending !== []) {
            $responses = Http::pool(function (Pool $pool) use ($pending, $base, $timeout): void {
                foreach ($pending as $index => $item) {
                    $pool->as((string) $index)
                        ->timeout($timeout)
                        ->acceptJson()
                        ->get($base.'/'.$item['slug'].'/scoreboard', ['dates' => $item['day']]);
                }
            }, 12);

            foreach ($pending as $index => $item) {
                $result = ['available' => false, 'matches' => []];
                $response = $responses[(string) $index] ?? $responses[$index] ?? null;

                try {
                    if ($response instanceof Throwable) {
                        throw $response;
                    }
                    if (! $response || ! $response->ok()) {
                        throw new \RuntimeException('ESPN HTTP '.($response?->status() ?? 'erreur'));
                    }

                    $payload = $response->json();
                    $leagueName = (string) data_get($payload, 'leagues.0.name', $item['slug']);

                    foreach (($payload['events'] ?? []) as $event) {
                        if (! is_array($event)) {
                            continue;
                        }
                        $normalized = $this->normalizeEvent($event, $item['code'], $leagueName, $aliases);
                        if ($normalized !== null) {
                            $result['matches'][] = $normalized;
                        }
                    }

                    $result['available'] = true;
                    $available = true;
                    $leaguesOk[$item['code']] = true;
                } catch (Throwable $exception) {
                    $errors[] = $item['code'].': '.$exception->getMessage();
                }

                if ($writeCache) {
                    Cache::put($item['cache_key'], $result, $ttl);
                }

                foreach ($result['matches'] as $match) {
                    $matches[] = $match;
                }
            }
        }

        if (! $anyRequest) {
            return $empty;
        }

        return [
            'matches' => $matches,
            'available' => $available,
            'cached' => $available && $allCached,
            'updated_at' => $available ? now()->toIso8601String() : null,
            'leagues' => array_keys($leaguesOk),
            'errors' => $errors,
        ];
    }

    /**
     * Alias ESPN => nom interne : ceux des coupes déjà configurées, complétés
     * par les alias des championnats.
     *
     * @return array<string, string>
     */
    private function aliases(): array
    {
        $aliases = [];
        foreach ((array) config('imports.espn_cups.competitions', []) as $competition) {
            foreach ((array) ($competition['aliases'] ?? []) as $from => $to) {
                if (is_string($from) && is_string($to) && $from !== '' && $to !== '') {
                    $aliases[$from] = $to;
                }
            }
        }
        foreach ((array) config('services.espn_live.aliases', []) as $from => $to) {
            if (is_string($from) && is_string($to) && $from !== '' && $to !== '') {
                $aliases[$from] = $to;
            }
        }

        return $aliases;
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, string>  $aliases
     * @return array<string, mixed>|null
     */
    private function normalizeEvent(array $event, string $leagueCode, string $leagueName, array $aliases): ?array
    {
        $id = trim((string) ($event['id'] ?? ''));
        $date = trim((string) ($event['date'] ?? ''));
        if ($id === '' || $date === '') {
            return null;
        }

        try {
            $kickoff = Carbon::parse($date)->utc();
        } catch (Throwable) {
            return null;
        }

        $home = null;
        $away = null;
        $homeScore = null;
        $awayScore = null;

        foreach ((array) data_get($event, 'competitions.0.competitors', []) as $competitor) {
            if (! is_array($competitor)) {
                continue;
            }
            $name = trim((string) (data_get($competitor, 'team.displayName')
                ?? data_get($competitor, 'team.name')
                ?? data_get($competitor, 'team.shortDisplayName')
                ?? ''));
            $name = (string) ($aliases[$name] ?? $name);
            $score = data_get($competitor, 'score');
            $score = is_numeric($score) ? (int) $score : null;

            if (($competitor['homeAway'] ?? null) === 'home') {
                $home = $name;
                $homeScore = $score;
            } elseif (($competitor['homeAway'] ?? null) === 'away') {
                $away = $name;
                $awayScore = $score;
            }
        }

        if ($home === null || $away === null || $home === '' || $away === '') {
            return null;
        }

        $state = strtolower((string) data_get($event, 'status.type.state', 'pre'));
        $typeName = strtolower((string) data_get($event, 'status.type.name', ''));
        $description = strtolower((string) data_get($event, 'status.type.description', ''));

        $status = match (true) {
            str_contains($description, 'postponed'), str_contains($typeName, 'postponed') => 'postponed',
            str_contains($description, 'canceled'),
            str_contains($description, 'cancelled'),
            str_contains($description, 'abandoned'),
            str_contains($typeName, 'canceled'),
            str_contains($typeName, 'cancelled') => 'cancelled',
            $state === 'post' => 'finished',
            $state === 'in' => (str_contains($description, 'halftime')
                || str_contains($description, 'half time')
                || str_contains($typeName, 'halftime')) ? 'ht' : 'live',
            default => 'scheduled',
        };

        $minute = null;
        if ($status === 'live' || $status === 'ht') {
            $clock = (string) data_get($event, 'status.displayClock', '');
            if (preg_match('/(\d+)/', $clock, $matches)) {
                $minute = (int) $matches[1];
            }
            if ($status === 'ht' && ($minute === null || $minute < 45)) {
                $minute = 45;
            }
        }

        if (! in_array($status, ['live', 'ht', 'finished'], true)) {
            $homeScore = null;
            $awayScore = null;
        }

        return [
            'id' => 'espn:'.$id,
            'league_code' => $leagueCode,
            'competition' => $leagueName,
            'home' => $home,
            'away' => $away,
            'home_key' => $this->normalizer->normalizeTeam($home),
            'away_key' => $this->normalizer->normalizeTeam($away),
            'home_score' => $homeScore,
            'away_score' => $awayScore,
            'status' => $status,
            'status_text' => (string) data_get($event, 'status.type.description', ''),
            'minute' => $minute,
            'kickoff_utc' => $kickoff->toIso8601String(),
        ];
    }
}
