<?php

namespace App\Services\Import;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Connecteur TheSportsDB (clé de test publique, quota limité).
 *
 * Cette source publie `strTimestamp`, l'heure de coup d'envoi en UTC. Elle
 * n'est utilisée que pour compléter une heure inconnue : aucun horaire par
 * défaut n'est déduit d'une date, et un horodatage à 00:00 (heure non
 * annoncée) est ignoré au lieu d'être importé comme une heure réelle.
 */
class TheSportsDbConnector
{
    public const SOURCE = 'thesportsdb';

    /**
     * TheSportsDB laisse parfois un statut live (ET, P, 2H…) sans jamais le
     * passer en AET/PEN/FT. Un match de football, prolongation et tirs au but
     * compris, est terminé bien avant 5 h après le coup d'envoi.
     */
    private const LIVE_STALE_AFTER_HOURS = 5;

    public function __construct(private readonly array $config)
    {
    }

    public static function fromConfig(): self
    {
        return new self((array) config('imports.thesportsdb', []));
    }

    /**
     * @param  array<int, string>|null  $codes
     * @return array<int, array{key:string,id:int,season:string,rounds:int,team_aliases:array}>
     */
    public function plan(?array $codes = null): array
    {
        $leagues = (array) ($this->config['leagues'] ?? []);
        $selected = $codes !== null && $codes !== []
            ? array_values(array_intersect(array_map('strtoupper', $codes), array_keys($leagues)))
            : array_keys($leagues);

        $plan = [];
        foreach ($selected as $code) {
            $plan[] = ['key' => $code] + $leagues[$code];
        }

        return $plan;
    }

    /**
     * @param  array<int, string>|null  $codes
     * @return array<int, array{key:string,id:int,season:string,rounds:array,code:string,name:string,country:string,team_aliases:array}>
     */
    public function cupPlan(?array $codes = null): array
    {
        $cups = (array) ($this->config['cups'] ?? []);
        $selected = $codes !== null && $codes !== []
            ? array_values(array_intersect(array_map('strtoupper', $codes), array_keys($cups)))
            : array_keys($cups);

        $plan = [];
        foreach ($selected as $code) {
            $plan[] = ['key' => $code] + $cups[$code];
        }

        return $plan;
    }

    /**
     * Championnats sans calendrier complet dans Football-Data.co.uk.
     *
     * @param  array<int, string>|null  $codes
     * @return array<int, array{key:string,id:int,season:string,rounds:int,code:string,name:string,country:string,team_aliases:array}>
     */
    public function fixturePlan(?array $codes = null): array
    {
        $leagues = (array) ($this->config['fixture_leagues'] ?? []);
        $selected = $codes !== null && $codes !== []
            ? array_values(array_intersect(array_map('strtoupper', $codes), array_keys($leagues)))
            : array_keys($leagues);

        $plan = [];
        foreach ($selected as $code) {
            $plan[] = ['key' => $code] + $leagues[$code];
        }

        return $plan;
    }

    /**
     * Calendrier des rencontres à venir d'un championnat, tour par tour.
     *
     * Le premier tour à lire est celui de la prochaine rencontre publiée par
     * `eventsnextleague.php`. Les tours déjà vus restent en cache local pour
     * épargner la clé publique. Seules les rencontres non passées sont
     * renvoyées : les résultats déjà importés restent la propriété de
     * Football-Data.co.uk.
     *
     * @param  array<string, mixed>  $league
     * @return array<int, NormalizedMatch>
     */
    public function fetchLeagueFixtures(array $league, bool $refresh = false, ?callable $progress = null): array
    {
        $base = rtrim((string) ($this->config['base_url'] ?? ''), '/');
        $key = (string) ($this->config['api_key'] ?? '123');
        $pause = (int) ($this->config['pause_ms'] ?? 2500);
        $season = (string) ($league['season'] ?? '');
        $lastRound = (int) ($league['rounds'] ?? 46);
        $cachePath = $this->cachePath($league);

        $cached = $refresh ? [] : $this->loadCache($cachePath);
        $stored = (array) ($cached['rounds'] ?? []);

        $startRound = (int) ($league['first_round'] ?? 0);
        if ($startRound <= 0) {
            $next = $this->request(sprintf(
                '%s/%s/eventsnextleague.php?id=%d',
                $base,
                $key,
                (int) ($league['id'] ?? 0)
            ));
            $startRound = 1;
            foreach ($next as $row) {
                if (is_array($row) && is_numeric($row['intRound'] ?? null) && (int) $row['intRound'] > 0) {
                    $startRound = (int) $row['intRound'];
                    break;
                }
            }
        }

        for ($round = $startRound; $round <= $lastRound; $round++) {
            if (! $refresh && array_key_exists((string) $round, $stored)) {
                continue;
            }

            $url = sprintf(
                '%s/%s/eventsround.php?id=%d&r=%d&s=%s',
                $base,
                $key,
                (int) ($league['id'] ?? 0),
                $round,
                urlencode($season),
            );

            $rows = $this->request($url);
            if ($rows === []) {
                // Un tour refusé n'est pas marqué comme lu : la prochaine
                // exécution le retentera.
                continue;
            }

            $stored[(string) $round] = $rows;
            $this->saveCache($cachePath, ['season' => $season, 'start_round' => $startRound, 'rounds' => $stored]);
            if ($progress !== null) {
                $progress($round, count($rows));
            }

            if ($round < $lastRound) {
                usleep($pause * 1000);
            }
        }

        if ($stored !== []) {
            $this->saveCache($cachePath, ['season' => $season, 'start_round' => $startRound, 'rounds' => $stored]);
        }

        $cutoff = CarbonImmutable::now('UTC')->subHours(6);
        $events = [];
        foreach ($stored as $rows) {
            foreach ((array) $rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $parsed = $this->normalizeCupEvent($row, $league, false);
                if ($parsed === null || $parsed->kickoffUtc->lt($cutoff)) {
                    continue;
                }

                $events[$parsed->externalId] = $parsed;
            }
        }

        if ($events === []) {
            throw new RuntimeException("TheSportsDB : aucun match à venir publié pour {$season} (ligue {$league['id']}).");
        }

        return array_values($events);
    }

    /**
     * Calendrier et résultats d'une coupe, tour par tour.
     *
     * Les tours déjà téléchargés restent en cache : la clé publique de
     * TheSportsDB est limitée en débit. Un tour sans événement n'est pas mis
     * en cache afin d'être repris quand le tirage est publié.
     *
     * @return array<int, NormalizedMatch>
     */
    public function fetchCupFixtures(array $league, bool $refresh = false, ?callable $progress = null, bool $refreshLive = false): array
    {
        $base = rtrim((string) ($this->config['base_url'] ?? ''), '/');
        $key = (string) ($this->config['api_key'] ?? '123');
        $pause = (int) ($this->config['pause_ms'] ?? 2500);
        $season = (string) ($league['season'] ?? '');
        $rounds = array_values(array_unique(array_map(
            'intval',
            array_filter(
                (array) ($league['rounds'] ?? []),
                static fn ($round): bool => $round !== null && $round !== ''
            )
        )));
        $discoverUntil = array_key_exists('discover_rounds_until', $league)
            ? max(-1, (int) $league['discover_rounds_until'])
            : null;
        $probeLimit = max(0, (int) ($this->config['discover_max_probes'] ?? 8));
        $probeRetryHours = max(1, (int) ($this->config['discover_retry_hours'] ?? 6));
        $roundRefreshHours = max(1, (int) ($this->config['round_refresh_hours'] ?? 24));
        $cachePath = $this->cupCachePath($league);

        $cached = $refresh ? [] : $this->loadCache($cachePath);
        $stored = (array) ($cached['rounds'] ?? []);
        $probed = (array) ($cached['probed'] ?? []);
        $checked = (array) ($cached['checked'] ?? []);

        // Tous les tours en cache sont relus une fois par jour : les tours
        // configurés comme les tours trouvés par découverte (ex. tour 0 de
        // TRCUP). Sans cela, un match ajouté plus tard à un tour découvert ne
        // serait jamais importé.
        $refreshRounds = $rounds;
        foreach (array_keys($stored) as $cachedKey) {
            $cachedRound = (int) $cachedKey;
            if (! in_array($cachedRound, $refreshRounds, true)) {
                $refreshRounds[] = $cachedRound;
            }
        }

        foreach ($refreshRounds as $round) {
            $cachedRound = (string) $round;
            $hasCache = array_key_exists($cachedRound, $stored);
            $needsLiveRefresh = $refreshLive && ! $refresh && $hasCache
                && $this->roundNeedsLiveRefresh((array) $stored[$cachedRound]);
            $isStale = false;
            if ($hasCache && ! $refresh && ! $refreshLive && ! $needsLiveRefresh) {
                $lastChecked = $this->parseIsoDate($checked[$cachedRound] ?? null);
                $isStale = $lastChecked === null
                    || $lastChecked->lte(CarbonImmutable::now('UTC')->subHours($roundRefreshHours));
            }

            if (! $refresh && $hasCache && ! $needsLiveRefresh && ! $isStale) {
                continue;
            }

            $url = sprintf(
                '%s/%s/eventsround.php?id=%d&r=%d&s=%s',
                $base,
                $key,
                (int) ($league['id'] ?? 0),
                $round,
                urlencode($season),
            );

            $rows = $this->request($url);
            if ($rows === []) {
                continue;
            }

            $stored[$cachedRound] = $rows;
            $checked[$cachedRound] = CarbonImmutable::now('UTC')->toIso8601String();
            $this->saveCache($cachePath, [
                'season' => $season,
                'rounds' => $stored,
                'probed' => $probed,
                'checked' => $checked,
            ]);
            if ($progress !== null) {
                $progress($round, count($rows));
            }

            usleep($pause * 1000);
        }

        // Découverte des tours publiés plus tard : les tours compris entre 0
        // et `discover_rounds_until` qui ne sont ni configurés ni déjà en
        // cache sont sondés par petits lots. Un tour vide n'est réessayé
        // qu'après `discover_retry_hours` : les tours non publiés ne coûtent
        // donc pas d'appel à chaque passage. Le rafraîchissement live ne
        // sonde aucun tour. Quand un tour est publié, ses matchs sont mis en
        // cache, traités et importés comme les tours configurés.
        if ($discoverUntil !== null && ! $refreshLive && $probeLimit > 0) {
            $candidates = [];
            for ($round = 0; $round <= $discoverUntil; $round++) {
                if (in_array($round, $rounds, true)) {
                    continue;
                }
                $roundKey = (string) $round;
                if (array_key_exists($roundKey, $stored)) {
                    continue;
                }
                if (! $refresh && isset($probed[$roundKey])) {
                    $lastProbe = $this->parseIsoDate($probed[$roundKey]);
                    if ($lastProbe !== null && $lastProbe->gt(CarbonImmutable::now('UTC')->subHours($probeRetryHours))) {
                        continue;
                    }
                }
                $candidates[] = $round;
            }

            // Les tours jamais sondés passent en premier, puis les plus
            // anciennement sondés : tous les tours sont couverts en quelques
            // passages, sans privilégier toujours les mêmes.
            usort($candidates, static function (int $a, int $b) use ($probed): int {
                $left = (string) ($probed[(string) $a] ?? '');
                $right = (string) ($probed[(string) $b] ?? '');

                return strcmp($left, $right);
            });

            foreach (array_slice($candidates, 0, $probeLimit) as $round) {
                $url = sprintf(
                    '%s/%s/eventsround.php?id=%d&r=%d&s=%s',
                    $base,
                    $key,
                    (int) ($league['id'] ?? 0),
                    $round,
                    urlencode($season),
                );

                $rows = $this->request($url);
                if ($rows === []) {
                    $probed[(string) $round] = CarbonImmutable::now('UTC')->toIso8601String();
                } else {
                    $stored[(string) $round] = $rows;
                    $checked[(string) $round] = CarbonImmutable::now('UTC')->toIso8601String();
                    unset($probed[(string) $round]);
                    if ($progress !== null) {
                        $progress($round, count($rows));
                    }
                }

                $this->saveCache($cachePath, [
                    'season' => $season,
                    'rounds' => $stored,
                    'probed' => $probed,
                    'checked' => $checked,
                ]);

                usleep($pause * 1000);
            }
        }

        if ($stored !== []) {
            $this->saveCache($cachePath, [
                'season' => $season,
                'rounds' => $stored,
                'probed' => $probed,
                'checked' => $checked,
            ]);
        }

        $events = [];
        foreach ($stored as $rows) {
            foreach ((array) $rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $parsed = $this->normalizeCupEvent($row, $league);
                if ($parsed !== null) {
                    $events[$parsed->externalId] = $parsed;
                }
            }
        }

        if ($events === []) {
            throw new RuntimeException("TheSportsDB : aucun match de coupe publié pour {$season} (ligue {$league['id']}).");
        }

        return array_values($events);
    }

    /**
     * Horaires publiés pour une compétition, une requête par journée.
     *
     * Les journées déjà téléchargées sont conservées dans un cache local :
     * le quota gratuit ne supporte pas de relire 46 journées à chaque
     * exécution. Un cache complet évite tout appel réseau.
     *
     * @return array<int, array{external_id:string, kickoff_utc:CarbonImmutable, home:string, away:string, round:?string}>
     */
    public function fetchKickoffs(array $league, ?callable $progress = null, bool $refresh = false): array
    {
        $base = rtrim((string) ($this->config['base_url'] ?? ''), '/');
        $key = (string) ($this->config['api_key'] ?? '123');
        $pause = (int) ($this->config['pause_ms'] ?? 2500);
        $rounds = (int) ($league['rounds'] ?? 46);
        $season = (string) ($league['season'] ?? '');
        $cachePath = $this->cachePath($league);

        $cached = $refresh ? [] : $this->loadCache($cachePath);
        $stored = (array) ($cached['rounds'] ?? []);

        for ($round = 1; $round <= $rounds; $round++) {
            if (! $refresh && array_key_exists((string) $round, $stored)) {
                continue;
            }

            $url = sprintf(
                '%s/%s/eventsround.php?id=%d&r=%d&s=%s',
                $base,
                $key,
                (int) ($league['id'] ?? 0),
                $round,
                urlencode($season),
            );

            $rows = $this->request($url);
            if ($rows === []) {
                // Une journée refusée n'est pas marquée comme lue : la
                // prochaine exécution la retentera.
                continue;
            }

            $stored[(string) $round] = $rows;
            $this->saveCache($cachePath, ['season' => $season, 'rounds' => $stored]);
            $progress?->call($round, count($rows));

            if ($round < $rounds) {
                usleep($pause * 1000);
            }
        }

        if ($stored !== []) {
            $this->saveCache($cachePath, ['season' => $season, 'rounds' => $stored]);
        }

        $events = [];
        foreach ($stored as $rows) {
            foreach ((array) $rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $parsed = $this->normalizeEvent($row, $league);
                if ($parsed !== null) {
                    $events[$parsed['external_id']] = $parsed;
                }
            }
        }

        if ($events === []) {
            throw new RuntimeException("TheSportsDB : aucun horaire publié pour {$season} (ligue {$league['id']}).");
        }

        return array_values($events);
    }

    /**
     * Un tour en cache doit être relu si un match est en cours (mi-temps ou
     * seconde période) ou si son coup d'envoi vient de passer. Les matchs
     * terminés ne déclenchent plus aucun appel réseau.
     *
     * @param  array<int, mixed>  $rows
     */
    private function roundNeedsLiveRefresh(array $rows): bool
    {
        $now = CarbonImmutable::now('UTC');
        $oldest = $now->subHours(48);

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $stamp = trim((string) ($row['strTimestamp'] ?? ''));
            $dateEvent = trim((string) ($row['dateEvent'] ?? ''));
            try {
                $kickoff = $stamp !== ''
                    ? CarbonImmutable::parse($stamp, 'UTC')->utc()
                    : ($dateEvent !== '' ? CarbonImmutable::parse($dateEvent, 'UTC')->startOfDay() : null);
            } catch (\Throwable) {
                $kickoff = null;
            }

            if ($kickoff === null || $kickoff->lt($oldest)) {
                continue;
            }

            $status = strtoupper(trim((string) ($row['strStatus'] ?? '')));
            $hasScore = is_numeric($row['intHomeScore'] ?? null) && is_numeric($row['intAwayScore'] ?? null);
            $mapped = $this->mapEventStatus($status, $hasScore);
            if ($mapped === 'LIVE' && $kickoff->lte($now->subHours(self::LIVE_STALE_AFTER_HOURS))) {
                $mapped = 'FINISHED';
            }

            if (in_array($mapped, ['LIVE', 'PAUSED'], true)) {
                return true;
            }

            if ($mapped === 'SCHEDULED' && $kickoff->lte($now->addMinutes(5))) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $league */
    private function cupCachePath(array $league): string
    {
        $directory = (string) ($this->config['cache_path'] ?? storage_path('app/thesportsdb'));
        $name = 'cup-'.strtolower((string) ($league['key'] ?? $league['code'] ?? 'cup'))
            .'-'.preg_replace('/[^0-9A-Za-z-]+/', '-', (string) ($league['season'] ?? ''));

        return rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$name.'.json';
    }

    /** @param array<string, mixed> $league */
    private function cachePath(array $league): string
    {
        $directory = (string) ($this->config['cache_path'] ?? storage_path('app/thesportsdb'));
        $name = strtolower((string) $league['key']).'-'.preg_replace('/[^0-9A-Za-z-]+/', '-', (string) ($league['season'] ?? ''));

        return rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$name.'.json';
    }

    private function parseIsoDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function loadCache(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            Log::warning('TheSportsDB: cache illisible ignoré.', ['path' => $path, 'error' => $exception->getMessage()]);

            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $cache */
    private function saveCache(string $path, array $cache): void
    {
        $directory = dirname($path);
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        file_put_contents($path, json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $league
     */
    private function normalizeCupEvent(array $row, array $league, bool $crossLeague = true): ?NormalizedMatch
    {
        $home = trim((string) ($row['strHomeTeam'] ?? ''));
        $away = trim((string) ($row['strAwayTeam'] ?? ''));
        if ($home === '' || $away === '') {
            return null;
        }

        $stamp = trim((string) ($row['strTimestamp'] ?? ''));
        $dateEvent = trim((string) ($row['dateEvent'] ?? ''));
        $kickoff = null;
        $timeKnown = false;

        if ($stamp !== '') {
            try {
                $kickoff = CarbonImmutable::parse($stamp, 'UTC')->utc();
                $timeKnown = $kickoff->format('H:i') !== '00:00';
                if (! $timeKnown) {
                    $kickoff = $kickoff->startOfDay();
                }
            } catch (\Throwable) {
                $kickoff = null;
            }
        }

        if ($kickoff === null && $dateEvent !== '') {
            try {
                $kickoff = CarbonImmutable::parse($dateEvent, 'UTC')->startOfDay();
            } catch (\Throwable) {
                $kickoff = null;
            }
        }

        if ($kickoff === null) {
            Log::warning('TheSportsDB: date de coupe illisible ignorée.', [
                'event' => $row['strEvent'] ?? null,
                'timestamp' => $stamp,
            ]);

            return null;
        }

        $aliases = (array) ($league['team_aliases'] ?? []);
        $home = (string) ($aliases[$home] ?? $home);
        $away = (string) ($aliases[$away] ?? $away);

        $status = strtoupper(trim((string) ($row['strStatus'] ?? '')));
        $homeScore = is_numeric($row['intHomeScore'] ?? null) ? (int) $row['intHomeScore'] : null;
        $awayScore = is_numeric($row['intAwayScore'] ?? null) ? (int) $row['intAwayScore'] : null;
        $matchStatus = $this->mapEventStatus($status, $homeScore !== null && $awayScore !== null);
        if ($matchStatus === 'LIVE' && $kickoff->lte(CarbonImmutable::now('UTC')->subHours(self::LIVE_STALE_AFTER_HOURS))) {
            $matchStatus = 'FINISHED';
        }
        if ($matchStatus === 'SCHEDULED' || $matchStatus === 'POSTPONED' || $matchStatus === 'CANCELLED') {
            $homeScore = null;
            $awayScore = null;
        }

        $season = (string) ($league['season'] ?? '');
        $years = array_values(array_filter(array_map(
            'intval',
            explode('-', $season)
        )));
        $yearStart = $years[0] ?? (int) now('Africa/Douala')->year;
        $yearEnd = $years[1] ?? ($yearStart + 1);

        return new NormalizedMatch(
            source: self::SOURCE,
            externalId: self::SOURCE.':'.(string) ($row['idEvent'] ?? sha1($stamp.'|'.$home.'|'.$away)),
            leagueCode: (string) ($league['code'] ?? $league['key']),
            leagueName: (string) ($league['name'] ?? $league['key']),
            country: (string) ($league['country'] ?? ''),
            seasonName: $season,
            seasonYearStart: $yearStart,
            seasonYearEnd: $yearEnd,
            kickoffUtc: $kickoff,
            kickoffTimeKnown: $timeKnown,
            homeTeam: $home,
            awayTeam: $away,
            homeScore: $homeScore,
            awayScore: $awayScore,
            round: isset($row['intRound']) ? (string) $row['intRound'] : null,
            metadata: [
                'external_team_ids' => [
                    'home' => isset($row['idHomeTeam']) ? (string) $row['idHomeTeam'] : null,
                    'away' => isset($row['idAwayTeam']) ? (string) $row['idAwayTeam'] : null,
                ],
                'thesportsdb_status' => $status,
            ],
            crossLeagueTeamMatch: $crossLeague,
            explicitStatus: $matchStatus,
        );
    }

    private function mapEventStatus(string $status, bool $hasScore): string
    {
        $normalized = preg_replace('/[^A-Z0-9]+/', ' ', $status) ?? '';
        $normalized = trim($normalized);

        if (in_array($normalized, ['FT', 'AET', 'PEN', 'AP', 'FINISHED', 'MATCH FINISHED', 'FULL TIME', 'AFTER EXTRA TIME', 'AFTER PENALTIES', 'AFTER PENALTY SHOOTOUT'], true)) {
            return 'FINISHED';
        }

        if (in_array($normalized, ['HT', 'HALF TIME', 'HALF TIME BREAK', 'BREAK'], true)) {
            return 'PAUSED';
        }

        if (in_array($normalized, ['LIVE', 'IN PLAY', 'IN PROGRESS', '1H', '2H', 'ET', '1ST HALF', '2ND HALF', 'EXTRA TIME', 'PENALTIES'], true)) {
            return 'LIVE';
        }

        if (in_array($normalized, ['PST', 'POSTPONED'], true)) {
            return 'POSTPONED';
        }

        if (in_array($normalized, ['CANC', 'CANCELLED', 'CANCELED', 'ABD', 'ABANDONED', 'AWD', 'WO'], true)) {
            return 'CANCELLED';
        }

        // Un score seul ne prouve pas que le match est terminé : certains
        // flux publient le score courant pendant la rencontre.
        return $hasScore ? 'LIVE' : 'SCHEDULED';
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $league
     * @return array{external_id:string, kickoff_utc:CarbonImmutable, home:string, away:string, round:?string}|null
     */
    private function normalizeEvent(array $row, array $league): ?array
    {
        $stamp = trim((string) ($row['strTimestamp'] ?? ''));
        if ($stamp === '') {
            return null;
        }

        try {
            $kickoff = CarbonImmutable::parse($stamp, 'UTC')->utc();
        } catch (\Throwable) {
            Log::warning('TheSportsDB: horodatage illisible ignoré.', [
                'event' => $row['strEvent'] ?? null,
                'timestamp' => $stamp,
            ]);

            return null;
        }

        // Un horodatage à minuit n'est pas une heure annoncée : elle est
        // ignorée plutôt qu'importée comme coup d'envoi réel.
        if ($kickoff->format('H:i') === '00:00') {
            return null;
        }

        $home = trim((string) ($row['strHomeTeam'] ?? ''));
        $away = trim((string) ($row['strAwayTeam'] ?? ''));
        if ($home === '' || $away === '') {
            return null;
        }

        $aliases = (array) ($league['team_aliases'] ?? []);

        return [
            'external_id' => self::SOURCE.':'.(string) ($row['idEvent'] ?? sha1($stamp.'|'.$home.'|'.$away)),
            'kickoff_utc' => $kickoff,
            'home' => (string) ($aliases[$home] ?? $home),
            'away' => (string) ($aliases[$away] ?? $away),
            'round' => isset($row['intRound']) ? (string) $row['intRound'] : null,
        ];
    }

    /**
     * Requête avec temporisation : le quota gratuit renvoie HTTP 429 et
     * coupe parfois la connexion. Une journée manquante n'annule pas l'import.
     *
     * @return array<int, array<string, mixed>>
     */
    private function request(string $url): array
    {
        $attempts = 4;
        $pause = (int) ($this->config['retry_pause_ms'] ?? 20000);

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::timeout((int) ($this->config['timeout'] ?? 25))->get($url);

                if ($response->successful()) {
                    return (array) ($response->json('events') ?? []);
                }

                Log::warning('TheSportsDB: requête refusée.', [
                    'url' => $url,
                    'status' => $response->status(),
                    'attempt' => $attempt,
                ]);
            } catch (\Throwable $exception) {
                Log::warning('TheSportsDB: requête interrompue.', [
                    'url' => $url,
                    'error' => $exception->getMessage(),
                    'attempt' => $attempt,
                ]);
            }

            if ($attempt < $attempts) {
                usleep($pause * 1000);
            }
        }

        return [];
    }
}
