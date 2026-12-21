<?php

namespace App\Services\Odds;

use App\Models\Bookmaker;
use App\Models\FootballMatch;
use App\Models\League;
use App\Models\Market;
use App\Models\Season;
use App\Models\OddsSnapshot;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Models\TeamAlias;
use App\Services\FootballData\FootballDataService;
use App\Services\Prediction\MarketNormalizationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TheOddsApiService
{
    /** Marchés uniquement disponibles par événement, et leur code interne. */
    private const EVENT_MARKET_CODES = [
        'btts' => 'btts',
        'team_totals' => 'team_totals',
        'double_chance' => 'double_chance',
        // Marchés de période (`_h1` = 1re mi-temps) : ils alimentent les
        // pronostics de mi-temps réellement publiés. The Odds API ne publie
        // pas de BTTS 1re mi-temps : ce marché reste sans cote réelle.
        'totals_h1' => 'half_time_totals',
        'h2h_h1' => 'half_time_result',
    ];

    public function sync(
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $dryRun = false,
        ?array $only = null,
        bool $skipEventMarkets = false,
        bool $targetEventMarkets = false,
        ?int $eventBudgetOverride = null,
        ?int $eventHorizonHours = null
    ): array
    {
        $apiKey = config('services.the_odds_api.api_key');
        if (! $apiKey) {
            throw new RuntimeException('THE_ODDS_API_KEY n’est pas configurée.');
        }

        // Contrôle du quota avant tout appel payant. `/sports` ne coûte aucun
        // crédit : il renvoie dans ses en-têtes les crédits restants.
        $minimumCredits = max(0, (int) config('services.the_odds_api.min_remaining_credits', 100));
        $remainingCredits = $this->remainingCredits();
        if ($remainingCredits !== null && $remainingCredits < $minimumCredits) {
            Log::warning('The Odds API : quota trop bas, synchronisation ignorée.', [
                'remaining' => $remainingCredits,
                'minimum' => $minimumCredits,
            ]);

            return [
                'quota_blocked' => true,
                'quota_remaining' => $remainingCredits,
                'quota_minimum' => $minimumCredits,
                'received' => 0, 'matched' => 0, 'snapshots' => 0, 'unmatched' => 0, 'failed' => 0,
                'created' => 0, 'creatable' => 0, 'sports' => [], 'errors' => [],
                'event_markets' => [], 'coverage' => [],
            ];
        }

        $from = Carbon::parse($dateFrom ?? now('Africa/Douala')->toDateString(), 'Africa/Douala')->startOfDay()->utc();
        $to = Carbon::parse($dateTo ?? now('Africa/Douala')->addDays(8)->toDateString(), 'Africa/Douala')->endOfDay()->utc();
        $markets = [
            // Codes strictement identiques au seeder : une casse différente
            // créerait un second marché sur une base sensible à la casse.
            'h2h' => Market::firstOrCreate(['code' => '1N2'], ['name' => 'Résultat 1N2', 'category' => 'result']),
            'totals' => Market::firstOrCreate(['code' => 'totals'], ['name' => 'Totaux de buts', 'category' => 'goals']),
            'spreads' => Market::firstOrCreate(['code' => 'asian_handicap'], ['name' => 'Handicap asiatique', 'category' => 'handicap']),
            'btts' => Market::firstOrCreate(['code' => 'btts'], ['name' => 'Les deux équipes marquent', 'category' => 'goals']),
            'team_totals' => Market::firstOrCreate(['code' => 'team_totals'], ['name' => 'Total de buts par équipe', 'category' => 'goals']),
            'double_chance' => Market::firstOrCreate(['code' => 'double_chance'], ['name' => 'Double chance', 'category' => 'result']),
            'half_time_totals' => Market::firstOrCreate(['code' => 'half_time_totals'], ['name' => 'Total de buts en 1ère mi-temps', 'category' => 'goals']),
            'half_time_result' => Market::firstOrCreate(['code' => 'half_time_result'], ['name' => 'Résultat à la mi-temps', 'category' => 'result']),
        ];
        // L'endpoint /odds ne supporte que ces marchés. Demander un marché
        // inconnu (btts, player props…) renvoie 422 et annule tout le lot.
        $requestedMarkets = (array) config('services.the_odds_api.markets', ['h2h', 'totals', 'spreads']);
        $supportedMarkets = array_values(array_intersect($requestedMarkets, ['h2h', 'totals', 'spreads']));
        if ($supportedMarkets === []) {
            $supportedMarkets = ['h2h'];
        }
        if (count($supportedMarkets) !== count($requestedMarkets)) {
            Log::notice('The Odds API : marchés non supportés par /odds ignorés.', [
                'ignored' => array_values(array_diff($requestedMarkets, $supportedMarkets)),
            ]);
        }

        // Marchés supplémentaires (BTTS) : l'endpoint global /odds les refuse,
        // ils ne sont disponibles que par événement. On borne le nombre
        // d'appels pour maîtriser le quota du fournisseur.
        $eventMarkets = array_values(array_filter(array_map('trim', explode(',', (string) config('services.the_odds_api.event_markets', 'btts')))));
        $eventBudget = $skipEventMarkets
            ? 0
            : max(0, $eventBudgetOverride ?? (int) config('services.the_odds_api.event_market_max_events', 15));
        // En mode ciblé, chaque événement ne demande qu'un seul marché
        // (celui du pronostic publié) : un appel = au plus 1 crédit.
        $eventCreditsPerCall = $targetEventMarkets ? 1 : max(1, count($eventMarkets));
        $eventFetchLimit = $eventHorizonHours !== null
            ? now()->utc()->addHours(max(1, $eventHorizonHours))
            : null;

        $stats = [
            'quota_blocked' => false, 'quota_remaining' => $remainingCredits,
            'received' => 0, 'matched' => 0, 'snapshots' => 0, 'unmatched' => 0, 'failed' => 0,
            'created' => 0, 'creatable' => 0, 'sports' => [], 'errors' => [],
            'event_markets' => [], 'coverage' => [],
        ];

        $sports = (array) config('services.the_odds_api.sports', []);
        if ($only !== null && $only !== []) {
            // `$only` contient des clés de sport (`soccer_...`), pas des codes
            // de ligue : le filtre porte donc sur les valeurs.
            $sports = array_filter(
                $sports,
                fn (string $sport): bool => in_array($sport, array_map('strval', $only), true)
            );
        }

        // Le quota doit garder la réserve de sécurité ET couvrir le coût
        // maximal estimé de ce passage : un run ne doit jamais faire passer
        // les crédits restants sous `min_remaining_credits`.
        if ($remainingCredits !== null && ! $dryRun) {
            $estimatedCredits = count($sports) * count($supportedMarkets)
                + ($eventBudget * $eventCreditsPerCall);
            $requiredCredits = $minimumCredits + $estimatedCredits;
            if ($remainingCredits < $requiredCredits) {
                Log::warning('The Odds API : crédits insuffisants pour couvrir le passage et la réserve.', [
                    'remaining' => $remainingCredits,
                    'required' => $requiredCredits,
                    'estimated' => $estimatedCredits,
                ]);

                return [
                    'quota_blocked' => true,
                    'quota_remaining' => $remainingCredits,
                    'quota_minimum' => $requiredCredits,
                    'quota_estimated' => $estimatedCredits,
                    'received' => 0, 'matched' => 0, 'snapshots' => 0, 'unmatched' => 0, 'failed' => 0,
                    'created' => 0, 'creatable' => 0, 'sports' => [], 'errors' => [],
                    'event_markets' => [], 'coverage' => [],
                ];
            }
            $stats['quota_estimated'] = $estimatedCredits;
        }

        foreach ($sports as $leagueCode => $sport) {
            try {
                $response = Http::baseUrl(rtrim(config('services.the_odds_api.base_url'), '/'))
                    ->timeout(25)
                    ->retry(4, 1000)
                    ->withHeaders(['Accept' => 'application/json', 'Connection' => 'close'])
                    // Docker Desktop peut privilégier une route IPv6 instable vers l’API.
                    ->withOptions(['curl' => [
                        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                        CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                        CURLOPT_FORBID_REUSE => true,
                    ]])
                    ->get("/sports/{$sport}/odds", array_filter([
                        'apiKey' => $apiKey,
                        'regions' => config('services.the_odds_api.regions', 'eu'),
                        'markets' => implode(',', $supportedMarkets),
                        'oddsFormat' => 'decimal',
                        'dateFormat' => 'iso',
                        'bookmakers' => implode(',', config('services.the_odds_api.bookmakers', [])),
                        'commenceTimeFrom' => $from->format('Y-m-d\\TH:i:s\\Z'),
                        'commenceTimeTo' => $to->format('Y-m-d\\TH:i:s\\Z'),
                    ]));
            } catch (\Throwable $exception) {
                AuditEvent::log('ODDS_API_FAILURE', [
                    'sport' => $sport,
                    'error' => self::redactSecrets($exception->getMessage()),
                    'occurred_at_utc' => now()->utc()->toIso8601String(),
                ]);
                $stats['failed']++;
                $stats['errors'][$sport] = self::redactSecrets($exception->getMessage());
                Log::warning('The Odds API indisponible pour une compétition; poursuite de la synchronisation.', ['sport' => $sport]);
                continue;
            }

            if (! $response->successful()) {
                AuditEvent::log('ODDS_API_FAILURE', [
                    'sport' => $sport,
                    'status' => $response->status(),
                    'body' => substr($response->body(), 0, 500),
                    'occurred_at_utc' => now()->utc()->toIso8601String(),
                ]);
                Log::warning('The Odds API rejected odds synchronization.', ['sport' => $sport, 'status' => $response->status()]);
                $stats['failed']++;
                $stats['errors'][$sport] = "HTTP {$response->status()}";
                continue;
            }

            $events = $response->json();
            if (! is_array($events)) {
                continue;
            }
            $stats['received'] += count($events);
            $stats['sports'][$sport] = count($events);

            foreach ($events as $event) {
                $commence = Carbon::parse($event['commence_time'] ?? null)->utc();
                if ($commence->lt($from) || $commence->gt($to)) {
                    continue;
                }

                $this->countCoverage($stats, $sport);

                $match = $this->findMatch($event['home_team'] ?? '', $event['away_team'] ?? '', $commence, $leagueCode);
                if ($match) {
                    $stats['matched']++;
                    $stats['coverage'][$sport]['existing_matches']++;

                    if ($dryRun) {
                        continue;
                    }

                    $this->storeBestBookmaker($match, $event, $markets, $stats);

                    if ($eventMarkets !== [] && $eventBudget > 0
                        && ($eventFetchLimit === null || $commence->lte($eventFetchLimit))) {
                        $wantedEventMarkets = $targetEventMarkets
                            ? $this->targetedEventMarkets($match, $eventMarkets)
                            : $eventMarkets;
                        if ($wantedEventMarkets !== []) {
                            $this->syncEventMarkets($match, $sport, $event, $markets, $wantedEventMarkets, $stats, $eventBudget);
                        }
                    }

                    app(FootballDataService::class)->refreshQualityScore($match->fresh());

                    continue;
                }

                if ($dryRun) {
                    if ($this->previewMissingMatch($event, $sport, $commence, $stats)) {
                        $stats['creatable']++;
                        $stats['coverage'][$sport]['creatable']++;
                    } else {
                        $stats['unmatched']++;
                    }

                    continue;
                }

                if (! (bool) config('services.the_odds_api.create_missing_matches', true)) {
                    $stats['unmatched']++;
                    continue;
                }

                $created = $this->createMatchFromEvent($event, $sport, $commence);
                if (! $created) {
                    $stats['unmatched']++;
                    continue;
                }

                $stats['created']++;
                $stats['matched']++;
                $stats['coverage'][$sport]['creatable']++;
                $this->storeBestBookmaker($created, $event, $markets, $stats);

                if ($eventMarkets !== [] && $eventBudget > 0
                    && ($eventFetchLimit === null || $commence->lte($eventFetchLimit))) {
                    $wantedEventMarkets = $targetEventMarkets
                        ? $this->targetedEventMarkets($created, $eventMarkets)
                        : $eventMarkets;
                    if ($wantedEventMarkets !== []) {
                        $this->syncEventMarkets($created, $sport, $event, $markets, $wantedEventMarkets, $stats, $eventBudget);
                    }
                }

                app(FootballDataService::class)->refreshQualityScore($created->fresh());
            }
        }

        return $stats;
    }

    /**
     * Crédits restants sur le plan The Odds API. `/sports` est gratuit et
     * renvoie `x-requests-remaining` dans ses en-têtes. Retourne null si
     * l'information est indisponible (l'appelant décide alors de continuer).
     */
    public function remainingCredits(): ?int
    {
        $apiKey = config('services.the_odds_api.api_key');
        if (! $apiKey) {
            return null;
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('services.the_odds_api.base_url'), '/'))
                ->timeout(10)
                ->retry(2, 500)
                ->withHeaders(['Accept' => 'application/json'])
                ->withOptions(['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]])
                ->get('/sports', ['apiKey' => $apiKey]);
        } catch (\Throwable $exception) {
            Log::notice('The Odds API : quota illisible.', [
                'error' => self::redactSecrets($exception->getMessage()),
            ]);

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $header = $response->header('x-requests-remaining');

        return is_numeric($header) ? (int) $header : null;
    }

    /**
     * Marchés par événement réellement nécessaires au pronostic publié.
     * Les marchés déjà couverts par /odds (1N2, totaux, handicap) ne coûtent
     * aucun appel supplémentaire.
     */
    private function targetedEventMarkets(FootballMatch $match, array $configured): array
    {
        if ($configured === []) {
            return [];
        }

        $prediction = $match->officialPrediction()
            ->where('is_abstained', false)
            ->first();
        if (! $prediction || blank($prediction->published_market)) {
            return [];
        }

        $raw = strtolower(trim((string) $prediction->published_market));
        $canonical = MarketNormalizationService::MARKET_ALIASES[$raw] ?? $raw;
        $eventKey = match ($canonical) {
            'double_chance' => 'double_chance',
            'team_totals' => 'team_totals',
            'btts' => 'btts',
            'half_time_totals' => 'totals_h1',
            'half_time_result' => 'h2h_h1',
            default => null,
        };

        return $eventKey !== null && in_array($eventKey, $configured, true) ? [$eventKey] : [];
    }

    /**
     * Récupère les marchés complémentaires d'un événement (BTTS, etc.) via
     * l'endpoint `/sports/{sport}/events/{id}/odds`, seul à les accepter.
     */
    private function syncEventMarkets(
        FootballMatch $match,
        string $sport,
        array $event,
        array $markets,
        array $eventMarkets,
        array &$stats,
        int &$budget
    ): void {
        $eventId = $event['id'] ?? null;
        if (! $eventId || $budget <= 0) {
            return;
        }

        // Seuls les marchés connus et pas encore stockés pour cette rencontre
        // sont demandés : un second passage complète les manquants.
        $wanted = array_values(array_unique(array_intersect($eventMarkets, array_keys(self::EVENT_MARKET_CODES))));
        $wanted = array_values(array_filter($wanted, fn (string $key): bool => isset($markets[self::EVENT_MARKET_CODES[$key]])));
        if ($wanted === []) {
            return;
        }

        $alreadyStored = OddsSnapshot::where('match_id', $match->id)
            ->whereIn('market_id', array_map(fn (string $key) => $markets[self::EVENT_MARKET_CODES[$key]]->id, $wanted))
            ->where('source', 'the-odds-api')
            ->pluck('market_id')->all();
        $missing = array_values(array_filter(
            $wanted,
            fn (string $key): bool => ! in_array($markets[self::EVENT_MARKET_CODES[$key]]->id, $alreadyStored, true)
        ));
        if ($missing === []) {
            return;
        }

        $budget--;

        try {
            $response = Http::baseUrl(rtrim(config('services.the_odds_api.base_url'), '/'))
                ->timeout(20)
                ->retry(2, 800)
                ->withHeaders(['Accept' => 'application/json'])
                ->withOptions(['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]])
                ->get("/sports/{$sport}/events/{$eventId}/odds", array_filter([
                    'apiKey' => config('services.the_odds_api.api_key'),
                    'regions' => config('services.the_odds_api.regions', 'eu'),
                    'markets' => implode(',', $missing),
                    'oddsFormat' => 'decimal',
                    'dateFormat' => 'iso',
                    'bookmakers' => implode(',', (array) config('services.the_odds_api.bookmakers', [])),
                ]));
        } catch (\Throwable $exception) {
            Log::notice('The Odds API : marchés par événement indisponibles.', [
                'sport' => $sport,
                'event' => $eventId,
                'error' => self::redactSecrets($exception->getMessage()),
            ]);

            return;
        }

        if (! $response->successful()) {
            Log::notice('The Odds API : marchés par événement refusés.', [
                'sport' => $sport,
                'event' => $eventId,
                'status' => $response->status(),
            ]);

            return;
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            return;
        }

        $preferred = array_flip((array) config('services.the_odds_api.bookmakers', []));
        $bookmakers = collect($payload['bookmakers'] ?? [])->sortBy(
            fn (array $bookmaker): int => $preferred[$bookmaker['key'] ?? ''] ?? 999
        );

        // Chaque marché manquant prend le premier bookmaker (par ordre de
        // préférence) qui le publie. Un bookmaker qui ne publie pas tous les
        // marchés ne bloque pas les suivants : les marchés couverts passent
        // au bookmaker suivant.
        $remaining = $missing;
        foreach ($bookmakers as $bookmaker) {
            if ($remaining === []) {
                break;
            }

            $covered = collect($bookmaker['markets'] ?? [])
                ->filter(fn (array $market): bool => in_array($market['key'] ?? '', $remaining, true) && count($market['outcomes'] ?? []) >= 2)
                ->pluck('key')
                ->unique()
                ->values()
                ->all();
            if ($covered === []) {
                continue;
            }

            $this->persistEventMarkets($match, (string) $eventId, $payload, $bookmaker, $markets, $covered, $stats);
            $remaining = array_values(array_diff($remaining, $covered));
        }
    }

    private function persistEventMarkets(
        FootballMatch $match,
        string $eventId,
        array $payload,
        array $bookmaker,
        array $markets,
        array $wanted,
        array &$stats
    ): void {
        $bookmakerModel = Bookmaker::firstOrCreate(
            ['code' => $bookmaker['key']],
            ['name' => $bookmaker['title'] ?? $bookmaker['key'], 'type' => 'low_margin', 'is_active' => true]
        );

        // Les noms d'équipes de l'événement priment, sinon ceux du match local.
        $teams = [
            'home_team' => (string) ($payload['home_team'] ?? $match->homeTeam?->name ?? ''),
            'away_team' => (string) ($payload['away_team'] ?? $match->awayTeam?->name ?? ''),
        ];

        foreach ($bookmaker['markets'] ?? [] as $apiMarket) {
            $apiKey = $apiMarket['key'] ?? null;
            if (! $apiKey || ! in_array($apiKey, $wanted, true)) {
                continue;
            }

            $market = $markets[self::EVENT_MARKET_CODES[$apiKey]] ?? null;
            if (! $market) {
                continue;
            }

            $snapshotTime = Carbon::parse($apiMarket['last_update'] ?? now()->utc())->utc();
            foreach ($apiMarket['outcomes'] ?? [] as $outcome) {
                $price = (float) ($outcome['price'] ?? 0);
                if ($price <= 1.0) {
                    continue;
                }

                [$selection, $line] = $this->eventSelection($apiKey, $outcome, $teams);
                if ($selection === null) {
                    continue;
                }

                $rawHash = hash('sha256', json_encode([$eventId, $bookmaker['key'], $apiKey, $selection, $line, $price, $snapshotTime->toIso8601String()]));
                $snapshot = OddsSnapshot::firstOrCreate(['raw_hash' => $rawHash], [
                    'match_id' => $match->id,
                    'bookmaker_id' => $bookmakerModel->id,
                    'market_id' => $market->id,
                    'selection' => $selection,
                    'line' => $line,
                    'decimal_odds' => $price,
                    'snapshot_time_utc' => $snapshotTime,
                    'is_closing' => false,
                    'source' => 'the-odds-api',
                    'raw_hash' => $rawHash,
                ]);

                if ($snapshot->wasRecentlyCreated) {
                    $stats['snapshots']++;
                    $stats['event_markets'][$apiKey] = ($stats['event_markets'][$apiKey] ?? 0) + 1;
                }
            }
        }
    }

    /**
     * Traduit une issue du fournisseur en sélection interne stable.
     */
    private function eventSelection(string $apiKey, array $outcome, array $payload): array
    {
        $name = strtolower(trim((string) ($outcome['name'] ?? '')));
        $home = (string) ($payload['home_team'] ?? '');
        $away = (string) ($payload['away_team'] ?? '');
        $line = isset($outcome['point']) ? (float) $outcome['point'] : null;

        return match ($apiKey) {
            'btts' => [str_starts_with($name, 'yes') ? 'YES' : (str_starts_with($name, 'no') ? 'NO' : null), null],
            'team_totals' => (function () use ($outcome, $name, $line, $home, $away): array {
                $description = (string) ($outcome['description'] ?? '');
                $side = $this->nameMatches($description, $home) ? 'HOME' : ($this->nameMatches($description, $away) ? 'AWAY' : null);
                $direction = str_contains($name, 'over') ? 'OVER' : (str_contains($name, 'under') ? 'UNDER' : null);
                if (! $side || ! $direction || $line === null) {
                    return [null, null];
                }

                return [$side . '_' . $direction, $line];
            })(),
            // Total de buts de la 1re mi-temps : mêmes issues que `totals`.
            'totals_h1' => str_starts_with($name, 'over') ? ['OVER', $line] : (str_starts_with($name, 'under') ? ['UNDER', $line] : [null, null]),
            // Résultat à la mi-temps : 1, X ou 2, comme le 1N2 du match.
            'h2h_h1' => [
                $name === 'draw' ? 'DRAW' : ($this->nameMatches($name, $home) && $home !== '' ? 'HOME' : ($this->nameMatches($name, $away) && $away !== '' ? 'AWAY' : null)),
                null,
            ],
            'double_chance' => (function () use ($name, $home, $away): array {
                // Les issues double chance combinent deux équipes dans un
                // même libellé (« Ajax or Getafe ») : une équipe est citée
                // dès que tous ses jetons distinctifs figurent dans le nom.
                $hasHome = $this->nameMatches($name, $home) || $this->teamMentionedIn($name, $home);
                $hasAway = $this->nameMatches($name, $away) || $this->teamMentionedIn($name, $away);
                $hasDraw = str_contains($name, 'draw') || str_contains($name, 'nul');

                $selection = match (true) {
                    $hasHome && $hasDraw => '1X',
                    $hasAway && $hasDraw => 'X2',
                    $hasHome && $hasAway => '12',
                    default => null,
                };

                return [$selection, null];
            })(),
            default => [null, null],
        };
    }

    private function teamMentionedIn(string $candidate, string $team): bool
    {
        $ignore = ['over', 'under', 'yes', 'no', 'draw', 'nul', 'home', 'away', 'plus', 'moins', 'or', 'ou'];
        $candidateTokens = $this->distinctiveTokens($candidate, $ignore);
        $teamTokens = $this->distinctiveTokens($team, $ignore);

        return $teamTokens !== [] && array_diff($teamTokens, $candidateTokens) === [];
    }

    private function nameMatches(string $candidate, string $team): bool
    {
        $ignore = ['over', 'under', 'yes', 'no', 'draw', 'nul', 'home', 'away', 'plus', 'moins'];
        $candidateTokens = $this->distinctiveTokens($candidate, $ignore);
        $teamTokens = $this->distinctiveTokens($team, $ignore);
        if ($candidateTokens === [] || $teamTokens === []) {
            return false;
        }

        sort($candidateTokens);
        sort($teamTokens);
        if ($candidateTokens === $teamTokens) {
            return true;
        }

        // The outcome text may only add ignored betting words. Any extra
        // distinctive token means another club, so "Milan" must not match
        // "Inter Milan" and "Paris" must not match "Paris Saint-Germain".
        return array_diff($teamTokens, $candidateTokens) === []
            && array_diff($candidateTokens, $teamTokens) === [];
    }

    /**
     * @param  array<int, string>  $ignore
     * @return array<int, string>
     */
    private function distinctiveTokens(string $value, array $ignore): array
    {
        $trans = strtr(strtolower(trim(\Illuminate\Support\Str::ascii($value))), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ]);
        $words = preg_split('/[^a-z0-9]+/', $trans) ?: [];
        $stopWords = ['fc', 'cf', 'afc', 'sc', 'ac', 'as', 'club', 'de', 'the'];

        return array_values(array_unique(array_filter(
            $words,
            fn (string $word): bool => $word !== '' && strlen($word) >= 3 && ! in_array($word, $stopWords, true) && ! in_array($word, $ignore, true)
        )));
    }

    /**
     * Masque la clé avant journalisation : cURL recopie l'URL demandée dans
     * son message d'erreur, `apiKey` compris.
     */
    public static function redactSecrets(string $message): string
    {
        return (string) preg_replace('/(apiKey=)[^&\s]+/i', '$1[REDACTED]', $message);
    }

    /**
     * Compétition de coupe associée à une clé de sport The Odds API, si
     * configurée. Sans correspondance, aucun match n'est inventé.
     *
     * @return array{code:string,name:string,country:string}|null
     */
    private function competitionFor(string $sport): ?array
    {
        $competitions = (array) config('services.the_odds_api.competitions', []);
        $entry = $competitions[$sport] ?? null;

        return is_array($entry) && isset($entry['code'], $entry['name'], $entry['country']) ? $entry : null;
    }

    /** @return array{0:string,1:int,2:int} Nom de saison, années de début et de fin */
    private function seasonNameFor(Carbon $commence): array
    {
        $local = $commence->copy()->timezone('Africa/Douala');
        $year = (int) $local->year;
        $start = (int) $local->month >= 7 ? $year : $year - 1;

        return [$start.'-'.($start + 1), $start, $start + 1];
    }

    /** Initialise et compte un événement dans la couverture d'une compétition. */
    private function countCoverage(array &$stats, string $sport): void
    {
        if (! isset($stats['coverage'][$sport])) {
            $stats['coverage'][$sport] = [
                'events' => 0, 'existing_matches' => 0, 'creatable' => 0,
                'leagues_missing' => 0, 'seasons_missing' => 0,
                'known_clubs' => 0, 'new_clubs' => 0, 'missing_clubs' => [],
            ];
        }

        $stats['coverage'][$sport]['events']++;
    }

    /**
     * Mesure, sans rien écrire, ce qu'un événement absent créerait : ligue,
     * saison, équipes déjà connues ou à créer. Aucun appel d'écriture ici.
     */
    private function previewMissingMatch(array $event, string $sport, Carbon $commence, array &$stats): bool
    {
        $competition = $this->competitionFor($sport);
        if ($competition === null) {
            return false;
        }

        $league = League::where('code', $competition['code'])->first();
        [$seasonName] = $this->seasonNameFor($commence);

        if ($league === null) {
            $stats['coverage'][$sport]['leagues_missing']++;
        } elseif (! Season::where('league_id', $league->id)->where('name', $seasonName)->exists()) {
            $stats['coverage'][$sport]['seasons_missing']++;
        }

        $service = app(FootballDataService::class);
        foreach (['home_team', 'away_team'] as $key) {
            $name = (string) ($event[$key] ?? '');
            if ($service->findKnownTeam($name, $league, true, false)) {
                $stats['coverage'][$sport]['known_clubs']++;
                continue;
            }

            $stats['coverage'][$sport]['new_clubs']++;
            if (count($stats['coverage'][$sport]['missing_clubs']) < 40) {
                $stats['coverage'][$sport]['missing_clubs'][] = $name;
            }
        }

        return true;
    }

    /**
     * Crée la rencontre et ses entités avec les seules valeurs de l'événement
     * (équipes, heure et compétition réelles). Aucun score n'est inventé.
     */
    private function createMatchFromEvent(array $event, string $sport, Carbon $commence): ?FootballMatch
    {
        $externalId = 'the-odds-api:'.(string) ($event['id'] ?? substr(sha1(
            (string) ($event['home_team'] ?? '').'|'.(string) ($event['away_team'] ?? '').'|'.$commence->toIso8601String()
        ), 0, 24));
        $existingByExternalId = FootballMatch::query()
            ->where('external_id', substr($externalId, 0, 64))
            ->first();
        if ($existingByExternalId) {
            return $existingByExternalId;
        }

        $competition = $this->competitionFor($sport);
        if ($competition === null) {
            return null;
        }

        $league = League::firstOrCreate(
            ['code' => $competition['code']],
            [
                'name' => $competition['name'],
                'country' => $competition['country'],
                'tier' => '1',
                'is_active' => true,
            ]
        );

        [$seasonName, $seasonStart, $seasonEnd] = $this->seasonNameFor($commence);
        $season = Season::firstOrCreate(
            ['league_id' => $league->id, 'name' => $seasonName],
            ['year_start' => $seasonStart, 'year_end' => $seasonEnd, 'is_current' => true]
        );

        $service = app(FootballDataService::class);
        $homeName = (string) ($event['home_team'] ?? '');
        $awayName = (string) ($event['away_team'] ?? '');
        if ($homeName === '' || $awayName === '') {
            return null;
        }

        // Alias de la compétition : le nom du fournisseur est ramené au nom
        // de l'équipe interne qui possède l'historique avant résolution. Sans
        // cela, « SC Braga » créait un nouveau club sans aucun match passé.
        $aliases = (array) config('services.the_odds_api.team_aliases.'.$competition['code'], []);
        $homeName = (string) ($aliases[$homeName] ?? $homeName);
        $awayName = (string) ($aliases[$awayName] ?? $awayName);

        $home = $service->resolveTeam($homeName, $league, true);
        $away = $service->resolveTeam($awayName, $league, true);
        if ($home->id === $away->id) {
            Log::warning('The Odds API : affiche ignorée, les deux équipes se résolvent sur la même entrée.', [
                'event' => $event['id'] ?? null,
            ]);

            return null;
        }

        // L'event peut ne pas avoir été rapproché avant la résolution (alias
        // incomplet). Une fois les équipes canoniques connues, refaire une
        // recherche exacte évite de créer une seconde ligne pour la même affiche.
        $existingFixture = FootballMatch::query()
            ->where('league_id', $league->id)
            ->where('home_team_id', $home->id)
            ->where('away_team_id', $away->id)
            ->whereBetween('match_date_utc', [$commence->copy()->subHours(24), $commence->copy()->addHours(24)])
            ->get()
            ->sortBy(fn (FootballMatch $candidate): int => abs(
                $candidate->match_date_utc->getTimestamp() - $commence->getTimestamp()
            ))
            ->first();
        if ($existingFixture) {
            return $existingFixture;
        }

        return FootballMatch::create([
            'external_id' => substr($externalId, 0, 64),
            'data_source' => 'the-odds-api',
            'last_synced_at' => now()->utc(),
            'league_id' => $league->id,
            'season_id' => $season->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date_utc' => $commence,
            'status' => 'SCHEDULED',
            'is_neutral_ground' => false,
        ]);
    }

    /**
     * Retrouve la rencontre interne correspondant à une affiche externe.
     * `$leagueCode` null autorise une recherche tous championnats confondus
     * (utilisé par la source Bzzoiro, qui ne partage pas les codes de ligue).
     */
    public function findMatch(string $home, string $away, Carbon $commence, ?string $leagueCode = null, string $source = 'the-odds-api'): ?FootballMatch
    {
        $matches = FootballMatch::with(['homeTeam.aliases', 'awayTeam.aliases', 'league'])
            ->when($leagueCode !== null, fn ($query) => $query->whereHas('league', fn ($query) => $query->where('code', $leagueCode)))
            ->whereBetween('match_date_utc', [$commence->copy()->subHours(24), $commence->copy()->addHours(24)])
            ->get();

        $matched = $matches
            ->filter(fn (FootballMatch $match): bool => $this->matchesTeam($match->homeTeam, $home, $leagueCode)
                && $this->matchesTeam($match->awayTeam, $away, $leagueCode))
            ->sortBy(fn (FootballMatch $match): int => abs($match->match_date_utc->getTimestamp() - $commence->getTimestamp()))
            ->first();

        if ($matched) {
            $this->rememberAlias($matched->homeTeam, $home, $source);
            $this->rememberAlias($matched->awayTeam, $away, $source);
        }

        return $matched;
    }

    /**
     * N'enregistre un alias que si le nom est identique une fois normalisé.
     * Une correspondance approximative ne doit jamais devenir une vérité
     * persistante : elle figerait une erreur sur le mauvais match.
     */
    private function rememberAlias(?Team $team, string $externalName, string $source = 'the-odds-api'): void
    {
        // L'heure de coup d'envoi n'appartient pas au nom de l'équipe :
        // « 12:30 Milton Keynes Dons » donne l'alias « Milton Keynes Dons ».
        $externalName = TeamAlias::stripKickoffTime($externalName);

        if (! $team || $externalName === '') {
            return;
        }

        $cleanStored = $this->cleanTeamName($team->name);
        $cleanExternal = $this->cleanTeamName($externalName);

        // Égalité normalisée ou synonyme canonique explicite uniquement :
        // jamais une similarité approximative.
        if ($cleanStored !== $cleanExternal
            && ! $this->checkCanonicalDivergences($cleanStored, $cleanExternal)) {
            return;
        }

        // Alias déjà présent (même pour une autre équipe) : on ne crée pas
        // d'ambiguïté supplémentaire.
        if (TeamAlias::where('alias', $externalName)->exists()) {
            return;
        }

        TeamAlias::firstOrCreate(
            ['team_id' => $team->id, 'alias' => $externalName],
            ['source' => $source, 'confidence' => 0.95, 'is_validated' => true]
        );
    }

    private function matchesTeam(?Team $team, string $externalName, ?string $leagueCode = null): bool
    {
        if (! $team) {
            return false;
        }

        // Alias explicites configurés : noms abrégés internes (Football-Data UK)
        // face aux noms complets publiés par The Odds API (Burton Albion,
        // Stade de Reims…). Un alias ne vaut que pour la ligue concernée.
        if ($leagueCode !== null) {
            $aliases = (array) config('services.the_odds_api.team_aliases.'.$leagueCode, []);
            foreach ($aliases as $source => $internal) {
                if (strcasecmp((string) $source, $externalName) !== 0) {
                    continue;
                }
                if (strcasecmp($team->name, (string) $internal) === 0
                    || ($team->short_name && strcasecmp($team->short_name, (string) $internal) === 0)
                    || $this->cleanTeamName($team->name) === $this->cleanTeamName((string) $internal)
                    || ($team->short_name && $this->cleanTeamName($team->short_name) === $this->cleanTeamName((string) $internal))) {
                    return true;
                }
            }
        }

        $cleanExternal = $this->cleanTeamName($externalName);
        $cleanStoredName = $this->cleanTeamName($team->name);
        $cleanStoredShort = $team->short_name ? $this->cleanTeamName($team->short_name) : '';

        // 1. Égalité directe brute ou normalisée
        if (strcasecmp($team->name, $externalName) === 0 || ($team->short_name && strcasecmp($team->short_name, $externalName) === 0)) {
            return true;
        }
        if ($cleanStoredName === $cleanExternal || ($cleanStoredShort && $cleanStoredShort === $cleanExternal)) {
            return true;
        }

        // 2. Vérification dans les alias enregistrés en base
        if ($team->relationLoaded('aliases') && $team->aliases->isNotEmpty()) {
            foreach ($team->aliases as $aliasObj) {
                $aliasClean = $this->cleanTeamName($aliasObj->alias);
                if ($aliasClean === $cleanExternal || strcasecmp($aliasObj->alias, $externalName) === 0) {
                    return true;
                }
            }
        }

        // 3. Dictionnaire de divergences canoniques (noms internationaux vs locaux)
        if ($this->checkCanonicalDivergences($cleanStoredName, $cleanExternal)) {
            return true;
        }
        if ($cleanStoredShort && $this->checkCanonicalDivergences($cleanStoredShort, $cleanExternal)) {
            return true;
        }

        // 4. Sous-chaîne significative : au moins 6 caractères et au moins 60 %
        // de la longueur de l'autre nom (évite « Milan » ⊂ « Inter Milan »).
        foreach ([$cleanStoredName, $cleanStoredShort] as $candidate) {
            if ($candidate === '' || strlen($candidate) < 6 || strlen($cleanExternal) < 6) {
                continue;
            }
            if (! str_contains($candidate, $cleanExternal) && ! str_contains($cleanExternal, $candidate)) {
                continue;
            }
            $short = min(strlen($candidate), strlen($cleanExternal));
            $long = max(strlen($candidate), strlen($cleanExternal));
            if ($long > 0 && ($short / $long) >= 0.6) {
                return true;
            }
        }

        // 5. Similarité textuelle pour les légères variations d'orthographe
        similar_text($cleanStoredName, $cleanExternal, $percent);
        if ($percent >= 88.0) {
            return true;
        }

        return false;
    }

    private function cleanTeamName(string $value): string
    {
        $trans = strtr(strtolower(trim($value)), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ]);

        $spaced = preg_replace('/[^a-z0-9]+/', ' ', $trans);
        $stopWords = ['fc', 'cf', 'afc', 'sc', 'osc', 'rcd', 'rc', 'ac', 'as', 'ss', 'us', 'bsc', 'sv', 'vfb', 'tsg', 'rb', 'cd', 'sd', 'ud', 'sp', 'ec', 'cr', 'ca', 'se', 'fbc', 'fbpa', 'club', 'de', 'du', 'la', 'le', 'the'];
        $words = array_filter(explode(' ', (string) $spaced), fn (string $w): bool => ! in_array($w, $stopWords, true) && strlen($w) > 0);

        return implode('', $words);
    }

    private function checkCanonicalDivergences(string $a, string $b): bool
    {
        // Uniquement des synonymes propres à une seule équipe. Les groupes
        // recouvrants (« inter »/« milan », « espanyol »/« barcelona »)
        // fusionnaient des clubs distincts.
        $pairs = [
            ['bayern', 'munchen', 'munich'],
            ['paris', 'parissaintgermain', 'psg'],
            ['internazionale', 'intermilan'],
            ['athletic', 'bilbao', 'athleticclub'],
            ['sporting', 'sportingcp', 'sportinglisbon'],
            ['atletico', 'atleticomadrid'],
            ['betis', 'realbetis'],
            ['celta', 'celtavigo'],
            ['dortmund', 'borussiadortmund', 'bvb'],
            ['gladbach', 'monchengladbach'],
            ['leverkusen', 'bayerleverkusen'],
            ['frankfurt', 'eintracht'],
            ['leipzig', 'rbleipzig'],
            ['wolves', 'wolverhampton'],
            ['spurs', 'tottenham'],
            ['newcastle', 'newcastleunited'],
            ['westham', 'westhamunited'],
            ['brighton', 'hovealbion'],
            ['roma', 'asroma'],
            ['lazio', 'sslazio'],
            ['napoli', 'sscnapoli'],
            ['juve', 'juventus'],
            ['atalanta', 'atalantabc'],
            ['lyon', 'olympiquelyonnais'],
            ['marseille', 'olympiquemarseille'],
            ['rennes', 'staderennais'],
            ['lille', 'losc'],
            ['nice', 'ogcnice'],
            ['lens', 'rclens'],
            ['monaco', 'asmonaco'],
        ];

        foreach ($pairs as $group) {
            $matchA = false;
            $matchB = false;
            foreach ($group as $term) {
                if (str_contains($a, $term)) {
                    $matchA = true;
                }
                if (str_contains($b, $term)) {
                    $matchB = true;
                }
            }
            if ($matchA && $matchB) {
                return true;
            }
        }

        return false;
    }

    private function storeBestBookmaker(FootballMatch $match, array $event, array $markets, array &$stats): void
    {
        $preferred = array_flip(config('services.the_odds_api.bookmakers', []));
        $bookmakers = collect($event['bookmakers'] ?? [])->sortBy(function (array $bookmaker) use ($preferred): int {
            return array_key_exists($bookmaker['key'] ?? '', $preferred) ? $preferred[$bookmaker['key']] : 999;
        });

        $selected = $bookmakers->first(function (array $bookmaker): bool {
            return collect($bookmaker['markets'] ?? [])->contains(fn (array $market): bool => in_array(($market['key'] ?? ''), ['h2h', 'totals', 'spreads', 'btts'], true) && count($market['outcomes'] ?? []) >= 2);
        });
        if (! $selected) {
            return;
        }

        $homeName = $event['home_team'] ?? '';
        $awayName = $event['away_team'] ?? '';

        $bookmaker = Bookmaker::firstOrCreate(
            ['code' => $selected['key']],
            ['name' => $selected['title'] ?? $selected['key'], 'type' => 'low_margin', 'is_active' => true]
        );
        foreach ($selected['markets'] ?? [] as $apiMarket) {
            $apiKey = $apiMarket['key'] ?? null;
            if (! $apiKey || ! isset($markets[$apiKey])) {
                continue;
            }

            $snapshotTime = Carbon::parse($apiMarket['last_update'] ?? $event['commence_time'])->utc();
            foreach ($apiMarket['outcomes'] ?? [] as $outcome) {
                $price = (float) ($outcome['price'] ?? 0);
                if ($price <= 1.0) {
                    continue;
                }
                $name = (string) ($outcome['name'] ?? '');
                $selection = match ($apiKey) {
                    'h2h' => $name === 'Draw' ? 'DRAW' : ($name === $homeName ? 'HOME' : ($name === $awayName ? 'AWAY' : null)),
                    'totals' => str_starts_with(strtolower($name), 'over') ? 'OVER' : (str_starts_with(strtolower($name), 'under') ? 'UNDER' : null),
                    'spreads' => $name === $homeName ? 'HOME' : ($name === $awayName ? 'AWAY' : null),
                    'btts' => str_starts_with(strtolower($name), 'yes') ? 'YES' : 'NO',
                    default => null,
                };
                if (! $selection) {
                    continue;
                }

                $line = isset($outcome['point']) ? (float) $outcome['point'] : null;
                $rawHash = hash('sha256', json_encode([$event['id'] ?? null, $selected['key'], $apiKey, $selection, $line, $price, $snapshotTime->toIso8601String()]));
                OddsSnapshot::firstOrCreate(['raw_hash' => $rawHash], [
                    'match_id' => $match->id,
                    'bookmaker_id' => $bookmaker->id,
                    'market_id' => $markets[$apiKey]->id,
                    'selection' => $selection,
                    'line' => $line,
                    'decimal_odds' => $price,
                    'snapshot_time_utc' => $snapshotTime,
                    'is_closing' => false,
                    'source' => 'the-odds-api',
                    'raw_hash' => $rawHash,
                ]);
                $stats['snapshots']++;
            }
        }
    }
}
