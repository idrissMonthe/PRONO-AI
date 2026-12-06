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

    /** @param array<string, mixed> $league */
    private function cachePath(array $league): string
    {
        $directory = (string) ($this->config['cache_path'] ?? storage_path('app/thesportsdb'));
        $name = strtolower((string) $league['key']).'-'.preg_replace('/[^0-9A-Za-z-]+/', '-', (string) ($league['season'] ?? ''));

        return rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$name.'.json';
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
