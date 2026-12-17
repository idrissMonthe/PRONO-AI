<?php

namespace App\Services\Import;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Calendrier des coupes nationales publié par l'API scoreboard publique
 * d'ESPN (sans clé). Utilisé pour les compétitions absentes de
 * football-data.org, d'API-Football (plan gratuit limité aux saisons
 * 2022-2024) et de The Odds API (ex. Taça de Portugal).
 *
 * Aucune valeur n'est inventée : seuls les événements réellement publiés
 * avec une date sont importés.
 */
class EspnCupConnector
{
    public const SOURCE = 'espn';

    public function __construct(private readonly array $config)
    {
    }

    public static function fromConfig(): self
    {
        return new self((array) config('imports.espn_cups', []));
    }

    /**
     * @param  array<int, string>|null  $codes
     * @return array<int, array{key:string,slug:string,name:string,country:string,aliases:array}>
     */
    public function plan(?array $codes = null): array
    {
        $competitions = (array) ($this->config['competitions'] ?? []);
        $selected = $codes !== null && $codes !== []
            ? array_values(array_intersect(array_map('strtoupper', $codes), array_keys($competitions)))
            : array_keys($competitions);

        $plan = [];
        foreach ($selected as $code) {
            $plan[] = ['key' => $code] + (array) $competitions[$code];
        }

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $competition
     * @return array<int, NormalizedMatch>
     */
    public function fetchFixtures(array $competition, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $slug = trim((string) ($competition['slug'] ?? ''));
        if ($slug === '') {
            return [];
        }

        $base = rtrim((string) ($this->config['base_url'] ?? 'https://site.api.espn.com/apis/site/v2/sports/soccer'), '/');
        $from = ($dateFrom ? CarbonImmutable::parse($dateFrom, 'UTC') : CarbonImmutable::now('UTC')->subDay())->startOfDay();
        $to = ($dateTo ? CarbonImmutable::parse($dateTo, 'UTC') : CarbonImmutable::now('UTC')->addDays(10))->startOfDay();
        if ($to->lt($from)) {
            return [];
        }

        // ESPN refuse une plage `dates=AAAAMMJJ-AAAAMMJJ` (HTTP 400) : une
        // requête par journée est nécessaire.
        $aliases = (array) ($competition['aliases'] ?? []);
        $matches = [];
        for ($day = $from; $day->lte($to) && $day->lte($from->addDays(14)); $day = $day->addDay()) {
            $url = sprintf('%s/%s/scoreboard?dates=%s', $base, $slug, $day->format('Ymd'));

            try {
                $response = Http::timeout((int) ($this->config['timeout'] ?? 20))->get($url);
            } catch (\Throwable $exception) {
                Log::warning('ESPN: requête interrompue.', ['url' => $url, 'error' => $exception->getMessage()]);

                continue;
            }

            if (! $response->successful()) {
                Log::warning('ESPN: requête refusée.', ['url' => $url, 'status' => $response->status()]);

                continue;
            }

            $events = $response->json('events');
            if (! is_array($events)) {
                continue;
            }

            foreach ($events as $event) {
                if (! is_array($event)) {
                    continue;
                }
                $parsed = $this->normalizeEvent($event, $competition, $aliases);
                if ($parsed !== null) {
                    $matches[$parsed->externalId] = $parsed;
                }
            }
        }

        return array_values($matches);
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $competition
     * @param  array<string, string>  $aliases
     */
    private function normalizeEvent(array $event, array $competition, array $aliases): ?NormalizedMatch
    {
        $id = trim((string) ($event['id'] ?? ''));
        $date = trim((string) ($event['date'] ?? ''));
        if ($id === '' || $date === '') {
            return null;
        }

        try {
            $kickoff = CarbonImmutable::parse($date)->utc();
        } catch (\Throwable) {
            return null;
        }

        $competitors = (array) data_get($event, 'competitions.0.competitors', []);
        $home = null;
        $away = null;
        $homeScore = null;
        $awayScore = null;
        foreach ($competitors as $competitor) {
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

        if (! $home || ! $away) {
            return null;
        }

        $state = strtolower((string) data_get($event, 'status.type.state', 'pre'));
        $description = strtolower((string) data_get($event, 'status.type.description', ''));
        $status = match (true) {
            str_contains($description, 'postponed') => 'POSTPONED',
            str_contains($description, 'canceled'), str_contains($description, 'cancelled'),
            str_contains($description, 'abandoned') => 'CANCELLED',
            $state === 'post' => 'FINISHED',
            $state === 'in' => 'LIVE',
            default => 'SCHEDULED',
        };

        if ($status !== 'FINISHED') {
            $homeScore = null;
            $awayScore = null;
        }

        // Saison de juillet à juin (ex. 2026-2027).
        $local = $kickoff->timezone('Africa/Douala');
        $year = (int) $local->year;
        $start = (int) $local->month >= 7 ? $year : $year - 1;

        $round = data_get($event, 'competitions.0.notes.0.headline')
            ?? data_get($event, 'season.slug')
            ?? null;

        return new NormalizedMatch(
            source: self::SOURCE,
            externalId: self::SOURCE.':'.(strtolower((string) ($competition['key'] ?? 'cup'))).':'.$id,
            leagueCode: (string) ($competition['key'] ?? ''),
            leagueName: (string) ($competition['name'] ?? 'Coupe'),
            country: (string) ($competition['country'] ?? 'World'),
            seasonName: $start.'-'.($start + 1),
            seasonYearStart: $start,
            seasonYearEnd: $start + 1,
            kickoffUtc: $kickoff,
            kickoffTimeKnown: $kickoff->format('H:i') !== '00:00',
            homeTeam: $home,
            awayTeam: $away,
            homeScore: $homeScore,
            awayScore: $awayScore,
            round: is_string($round) ? $round : null,
            metadata: ['espn_event_id' => $id],
            crossLeagueTeamMatch: true,
            explicitStatus: $status,
        );
    }
}
