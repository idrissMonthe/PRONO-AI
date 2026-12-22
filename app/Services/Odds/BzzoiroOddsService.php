<?php

namespace App\Services\Odds;

use App\Models\Bookmaker;
use App\Models\FootballMatch;
use App\Models\Market;
use App\Models\OddsSnapshot;
use App\Services\FootballData\FootballDataService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class BzzoiroOddsService
{
    private const SOURCE = 'bzzoiro';

    /**
     * Vrai seulement si la source est activée et qu'une clé API est présente.
     */
    public function configured(): bool
    {
        return (bool) config('services.bzzoiro.enabled', true)
            && filled((string) config('services.bzzoiro.api_key'));
    }

    /**
     * Importe les cotes consensus Bzzoiro pour les matchs à venir rapprochés.
     *
     * Sans clé API (ou source désactivée), aucun appel HTTP n'est effectué et
     * aucune cote n'est écrite. Un match sans prix dans la réponse reste sans
     * cote : aucun prix n'est inventé.
     */
    public function sync(?string $dateFrom = null, ?string $dateTo = null, bool $dryRun = false): array
    {
        $stats = [
            'configured' => false,
            'skipped' => null,
            'events' => 0,
            'matched' => 0,
            'snapshots' => 0,
            'unmatched' => 0,
            'failed' => 0,
            'markets' => [],
            'errors' => [],
        ];

        if (blank((string) config('services.bzzoiro.api_key'))) {
            $stats['skipped'] = 'missing_api_key';

            return $stats;
        }

        if (! (bool) config('services.bzzoiro.enabled', true)) {
            $stats['skipped'] = 'disabled';

            return $stats;
        }

        $stats['configured'] = true;
        $baseUrl = rtrim((string) config('services.bzzoiro.base_url', 'https://sports.bzzoiro.com/api/v2'), '/');
        $apiKey = (string) config('services.bzzoiro.api_key');
        $timeout = max(5, (int) config('services.bzzoiro.timeout', 20));
        $maxEvents = max(1, (int) config('services.bzzoiro.max_events', 100));
        $maxPages = max(1, (int) config('services.bzzoiro.max_pages', 3));

        $from = Carbon::parse($dateFrom ?? now('Africa/Douala')->toDateString(), 'Africa/Douala')->startOfDay();
        $to = Carbon::parse(
            $dateTo ?? now('Africa/Douala')->addDays(max(1, (int) config('services.bzzoiro.days_ahead', 7)))->toDateString(),
            'Africa/Douala'
        )->endOfDay();

        $markets = [];
        if (! $dryRun) {
            $markets = [
                '1N2' => Market::firstOrCreate(['code' => '1N2'], ['name' => 'Résultat 1N2', 'category' => 'result']),
                'totals' => Market::firstOrCreate(['code' => 'totals'], ['name' => 'Totaux de buts', 'category' => 'goals']),
                'btts' => Market::firstOrCreate(['code' => 'btts'], ['name' => 'Les deux équipes marquent', 'category' => 'goals']),
                'double_chance' => Market::firstOrCreate(['code' => 'double_chance'], ['name' => 'Double chance', 'category' => 'result']),
                'asian_handicap' => Market::firstOrCreate(['code' => 'asian_handicap'], ['name' => 'Handicap asiatique', 'category' => 'handicap']),
            ];
        }

        $matcher = app(TheOddsApiService::class);
        $processedEvents = 0;
        $bookmakers = [];

        for ($page = 0; $page < $maxPages; $page++) {
            try {
                $response = $this->request($baseUrl, $apiKey, $timeout)
                    ->get('/events/', [
                        'date_from' => $from->toDateString(),
                        'date_to' => $to->toDateString(),
                        'status' => 'upcoming',
                        'limit' => 200,
                        'offset' => $page * 200,
                    ]);
            } catch (Throwable $exception) {
                $stats['failed']++;
                $stats['errors'][] = self::redactSecrets($exception->getMessage());
                Log::warning('Bzzoiro : liste des matchs indisponible.', [
                    'error' => self::redactSecrets($exception->getMessage()),
                ]);
                break;
            }

            if (! $response->successful()) {
                $stats['failed']++;
                $stats['errors'][] = 'HTTP '.$response->status();
                Log::warning('Bzzoiro : liste des matchs refusée.', ['status' => $response->status()]);
                break;
            }

            $payload = $response->json();
            $events = $this->rows($payload);
            $stats['events'] += count($events);

            foreach ($events as $event) {
                if (! is_array($event)) {
                    continue;
                }
                if ($processedEvents >= $maxEvents) {
                    break 2;
                }

                $eventId = $event['id'] ?? null;
                $home = trim((string) data_get($event, 'home_team', data_get($event, 'home_team_name', '')));
                $away = trim((string) data_get($event, 'away_team', data_get($event, 'away_team_name', '')));
                $eventDate = $event['event_date'] ?? $event['commence_time'] ?? null;
                if (! $eventId || $home === '' || $away === '' || ! $eventDate) {
                    continue;
                }

                try {
                    $commence = Carbon::parse($eventDate)->utc();
                } catch (Throwable) {
                    continue;
                }
                if ($commence->lt($from->copy()->utc()->subHours(12))
                    || $commence->gt($to->copy()->utc()->addHours(12))) {
                    continue;
                }

                $match = $matcher->findMatch($home, $away, $commence, null, self::SOURCE);
                if (! $match) {
                    $stats['unmatched']++;

                    continue;
                }

                $stats['matched']++;
                $processedEvents++;

                if ($dryRun) {
                    continue;
                }

                $processedEvents = $this->syncEventOdds(
                    $match,
                    (string) $eventId,
                    $baseUrl,
                    $apiKey,
                    $timeout,
                    $markets,
                    $bookmakers,
                    $stats,
                    $processedEvents
                );

                app(FootballDataService::class)->refreshQualityScore($match->fresh());
            }

            if (count($events) < 200 || ! $this->hasNextPage($payload)) {
                break;
            }
        }

        return $stats;
    }

    /**
     * Récupère les lignes de cotes d'un événement (endpoint /odds/ filtré par
     * event_id, pré-match uniquement) et enregistre les prix réels.
     */
    private function syncEventOdds(
        FootballMatch $match,
        string $eventId,
        string $baseUrl,
        string $apiKey,
        int $timeout,
        array $markets,
        array &$bookmakers,
        array &$stats,
        int $processedEvents
    ): int {
        $rows = [];
        for ($page = 0; $page < 5; $page++) {
            try {
                $response = $this->request($baseUrl, $apiKey, $timeout)
                    ->get('/odds/', [
                        'event_id' => $eventId,
                        'is_live' => 'false',
                        'limit' => 200,
                        'offset' => $page * 200,
                    ]);
            } catch (Throwable $exception) {
                $stats['failed']++;
                $stats['errors'][] = self::redactSecrets($exception->getMessage());

                return $processedEvents;
            }

            if (! $response->successful()) {
                $stats['failed']++;
                $stats['errors'][] = 'HTTP '.$response->status();
                Log::notice('Bzzoiro : cotes indisponibles pour un match.', [
                    'event_id' => $eventId,
                    'status' => $response->status(),
                ]);

                return $processedEvents;
            }

            $payload = $response->json();
            $pageRows = $this->rows($payload);
            $rows = array_merge($rows, $pageRows);

            if (count($pageRows) < 200 || ! $this->hasNextPage($payload)) {
                break;
            }
        }

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            // Une ligne live n'est jamais importée comme cote pré-match.
            if (($row['is_live'] ?? false) === true) {
                continue;
            }

            $price = $row['decimal_odds'] ?? null;
            if (! is_numeric($price) || (float) $price <= 1.0 || (float) $price > 1000) {
                continue;
            }

            $mapped = $this->mapRow($row);
            if ($mapped === null) {
                continue;
            }
            [$marketCode, $selection, $line] = $mapped;
            $market = $markets[$marketCode] ?? null;
            if (! $market) {
                continue;
            }

            $slug = trim((string) ($row['bookmaker_slug'] ?? 'consensus'));
            if ($slug === '' || strtolower($slug) === 'consensus') {
                $bookmakerCode = 'bzzoiro_consensus';
                $bookmakerName = 'Bzzoiro Consensus';
            } else {
                $bookmakerCode = $slug;
                $bookmakerName = (string) ($row['bookmaker_name'] ?? $slug);
            }
            $bookmakers[$bookmakerCode] ??= Bookmaker::firstOrCreate(
                ['code' => $bookmakerCode],
                ['name' => $bookmakerName, 'type' => 'low_margin', 'is_active' => true]
            );

            try {
                $snapshotTime = filled($row['updated_at'] ?? null)
                    ? Carbon::parse($row['updated_at'])->utc()
                    : now()->utc();
            } catch (Throwable) {
                $snapshotTime = now()->utc();
            }

            $rawHash = hash('sha256', json_encode([
                self::SOURCE,
                $eventId,
                $bookmakerCode,
                $marketCode,
                $selection,
                $line,
                (float) $price,
                $snapshotTime->toIso8601String(),
            ]));

            $snapshot = OddsSnapshot::firstOrCreate(['raw_hash' => $rawHash], [
                'match_id' => $match->id,
                'bookmaker_id' => $bookmakers[$bookmakerCode]->id,
                'market_id' => $market->id,
                'selection' => $selection,
                'line' => $line,
                'decimal_odds' => (float) $price,
                'snapshot_time_utc' => $snapshotTime,
                'is_closing' => false,
                'source' => self::SOURCE,
                'raw_hash' => $rawHash,
            ]);

            if ($snapshot->wasRecentlyCreated) {
                $stats['snapshots']++;
                $stats['markets'][$marketCode] = ($stats['markets'][$marketCode] ?? 0) + 1;
            }
        }

        return $processedEvents;
    }

    /**
     * Traduit une ligne Bzzoiro vers (code marché interne, sélection, ligne).
     * Les marchés non gérés sont ignorés.
     *
     * @return array{0:string,1:string,2:float|null}|null
     */
    private function mapRow(array $row): ?array
    {
        $market = strtolower(trim((string) ($row['market'] ?? '')));
        $outcome = strtoupper(trim((string) ($row['outcome'] ?? '')));
        $line = isset($row['line']) && is_numeric($row['line']) ? (float) $row['line'] : null;

        if ($market === '1x2') {
            return in_array($outcome, ['HOME', 'DRAW', 'AWAY'], true)
                ? ['1N2', $outcome, null]
                : null;
        }

        if (preg_match('/^over_under_?(\d)_?(\d)$/', $market, $parts)) {
            $parsedLine = (float) ($parts[1].'.'.$parts[2]);
            $line ??= $parsedLine;
            if (! in_array($outcome, ['OVER', 'UNDER'], true) || $line <= 0.0) {
                return null;
            }

            return ['totals', $outcome, $line];
        }

        if ($market === 'btts') {
            return $outcome === 'YES' ? ['btts', 'YES', null] : null;
        }

        if ($market === 'double_chance') {
            $selection = match ($outcome) {
                '1X', 'HOME_DRAW' => '1X',
                'X2', 'DRAW_AWAY' => 'X2',
                '12', 'HOME_AWAY' => '12',
                default => null,
            };

            return $selection !== null ? ['double_chance', $selection, null] : null;
        }

        if ($market === 'asian_handicap') {
            if (! in_array($outcome, ['HOME', 'AWAY'], true) || $line === null) {
                return null;
            }
            // Bzzoiro publie une ligne relative au domicile pour les deux
            // issues ; l'application stocke la ligne relative à l'équipe.
            return ['asian_handicap', $outcome, $outcome === 'AWAY' ? -$line : $line];
        }

        return null;
    }

    private function request(string $baseUrl, string $apiKey, int $timeout)
    {
        return Http::baseUrl($baseUrl)
            ->timeout($timeout)
            ->retry(2, 500)
            ->withHeaders([
                'Accept' => 'application/json',
                'Authorization' => 'Token '.$apiKey,
            ])
            ->withOptions(['curl' => [
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_FORBID_REUSE => true,
            ]]);
    }

    private function rows(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }
        if (array_is_list($payload)) {
            return $payload;
        }

        return is_array($payload['results'] ?? null) ? $payload['results'] : [];
    }

    private function hasNextPage(mixed $payload): bool
    {
        return is_array($payload) && filled($payload['next'] ?? null);
    }

    public static function redactSecrets(string $message): string
    {
        return (string) preg_replace('/(Token\s+|token=)[^\s&]+/i', '$1[REDACTED]', $message);
    }
}
