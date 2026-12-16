<?php

namespace App\Services\Import;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Connecteur du dépôt openfootball/world (licence CC0).
 *
 * Contrairement à football.json, ce dépôt n'expose pas de JSON : les saisons
 * sont au format texte « Football.TXT ». Le parseur ci-dessous ne lit que ce
 * que la source contient réellement (date, équipes, score, journée) et ignore
 * les annotations, sans en déduire de données absentes.
 */
class OpenFootballWorldConnector
{
    public const SOURCE = 'openfootball-world';

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    public function __construct(private readonly array $config)
    {
    }

    public static function fromConfig(): self
    {
        return new self((array) config('imports.openfootball_world', []));
    }

    /** @return array<int, array{key:string,path:string,code:string,name:string,country:string,season:string}> */
    public function plan(?array $keys = null): array
    {
        $leagues = (array) ($this->config['leagues'] ?? []);
        $selected = $keys !== null && $keys !== []
            ? array_values(array_intersect(array_map('strval', $keys), array_keys($leagues)))
            : array_keys($leagues);

        $plan = [];
        foreach ($selected as $key) {
            $plan[] = ['key' => $key] + $leagues[$key];
        }

        return $plan;
    }

    /** @return array<int, NormalizedMatch> */
    public function fetchAndNormalize(array $league): array
    {
        $path = (string) $league['path'];
        $baseUrl = (string) ($league['base_url'] ?? ($this->config['base_url'] ?? ''));
        $url = rtrim($baseUrl, '/').'/'.ltrim($path, '/');
        $response = Http::timeout((int) ($this->config['timeout'] ?? 20))->get($url);

        if (! $response->successful()) {
            throw new RuntimeException("OpenFootball World : téléchargement impossible ({$url}, HTTP {$response->status()}).");
        }

        $body = $response->body();
        if (trim($body) === '') {
            throw new RuntimeException("OpenFootball World : fichier vide ({$url}).");
        }

        [$yearStart, $yearEnd] = $this->seasonYears((string) $league['season']);

        $matches = [];
        $currentDate = null;
        $currentTime = null;
        $currentYear = $yearStart;
        $currentMonth = null;
        $currentRound = null;
        // Mois de la première date publiée avec son année : il sépare les
        // deux années civiles de la saison pour les dates qui n'ont pas
        // d'année (voir plus bas).
        $anchorMonth = null;
        // Affiches dont la source ne publie aucune date (journée « datum
        // TBC ») : comptées pour être signalées une fois par fichier.
        $undated = 0;

        foreach (preg_split('/\R/u', $body) ?: [] as $line) {
            if (preg_match('/^▪\s*(.+)$/u', trim($line), $roundMatch)) {
                $currentRound = trim($roundMatch[1]);
                // Une nouvelle journée ne reprend pas la date de la
                // précédente : dans les calendriers publiés par avance, les
                // journées suivantes listent leurs affiches sans date, et
                // hériter de la date du dernier match les plaçait toutes le
                // même jour, des mois avant leur vrai coup d'envoi.
                $currentDate = null;
                $currentTime = null;

                continue;
            }

            $trimmed = trim($line);
            // Date complète avec année : « Fri Nov 1 2024 »
            if (preg_match('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+([A-Z][a-z]{2})\s+(\d{1,2})\s+(\d{4})$/', $trimmed, $dateMatch)) {
                if (in_array($dateMatch[2], self::MONTHS, true)) {
                    $currentDate = $trimmed;
                    $currentYear = (int) $dateMatch[4];
                    $currentMonth = array_search($dateMatch[2], self::MONTHS, true) + 1;
                    $anchorMonth ??= $currentMonth;
                    // Une nouvelle date repart sans heure héritée.
                    $currentTime = null;
                }

                continue;
            }
            // Date sans année : « Sat Nov 2 » → l'année se déduit de la
            // position du mois dans la saison, pas de l'ordre des lignes.
            //
            // Un dépôt complète son fichier au fil des mois : les journées
            // ajoutées en fin de fichier (barrages, play-offs) portent une
            // date antérieure à la dernière lue. L'ancien passage « le mois
            // recule donc l'année avance » décalait alors ces rencontres d'un
            // ou deux ans, jusque dans le futur (des matchs déjà joués
            // apparaissaient en 2027).
            if (preg_match('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+([A-Z][a-z]{2})\s+(\d{1,2})$/', $trimmed, $dateMatch)) {
                if (in_array($dateMatch[2], self::MONTHS, true)) {
                    $month = array_search($dateMatch[2], self::MONTHS, true) + 1;
                    // Mois d'ouverture publié dans le fichier, sinon juillet
                    // (aucune compétition configurée ne démarre plus tôt).
                    $seasonStartMonth = $anchorMonth ?? 7;
                    $currentYear = $month >= $seasonStartMonth ? $yearStart : $yearEnd;
                    $currentMonth = $month;
                    $currentDate = $trimmed.' '.$currentYear;
                    $currentTime = null;
                }

                continue;
            }

            // Affiche sans aucune date publiée : la journée annonce encore
            // « datum TBC ». Sans date, la rencontre ne peut pas être
            // placée dans le calendrier, et lui donner la date d'une autre
            // journée fausse la fenêtre des pronostics.
            if ($currentDate === null && preg_match('/\s+v\s/', $line)) {
                $undated++;

                continue;
            }

            // Ligne de match : les colonnes peuvent être séparées par un ou
            // plusieurs espaces avant le « v » isolé, puis éventuellement le
            // score. Une rencontre non
            // jouée n'a pas de score, mais garde son heure de coup d'envoi.
            if ($currentDate !== null
                && preg_match('/^\s+(?:(?<hh>\d{1,2}):(?<mm>\d{2})\s{2,})?(?<home>.+?)\s+v\s+(?<away>.+?)(?:\s{2,}(?<hg>\d+)-(?<ag>\d+)(?<rest>.*?))?\s*$/u', $line, $match)) {
                $home = trim($match['home']);
                $away = trim($match['away']);
                if ($home === '' || $away === '') {
                    continue;
                }

                // Une heure n'est écrite qu'une fois par bloc : les lignes
                // suivantes de la même journée partagent le même coup d'envoi.
                if (isset($match['hh'], $match['mm']) && $match['hh'] !== '' && $match['mm'] !== '') {
                    $currentTime = str_pad((string) $match['hh'], 2, '0', STR_PAD_LEFT).':'.$match['mm'];
                }

                // Les noms publiés par le dépôt peuvent différer du nom interne
                // (« Birmingham City FC » / « Birmingham ») : le couple explicite
                // évite de créer un second club pour la même équipe.
                $home = (string) ($league['team_aliases'][$home] ?? $home);
                $away = (string) ($league['team_aliases'][$away] ?? $away);

                [$kickoff, $kickoffTimeKnown] = $this->resolveKickoff(
                    $currentDate,
                    $currentTime !== null ? explode(':', $currentTime)[0] : null,
                    $currentTime !== null ? explode(':', $currentTime)[1] : null,
                    (string) ($league['timezone'] ?? 'Europe/London'),
                );
                if ($kickoff === null) {
                    continue;
                }

                $played = isset($match['hg'], $match['ag']) && $match['hg'] !== '' && $match['ag'] !== '';
                if (! $played && $kickoff->isPast()) {
                    // Une rencontre déjà jouée sans score dans le calendrier :
                    // son résultat vient de la source de résultats, elle ne
                    // reste pas SCHEDULED en base.
                    continue;
                }
                [$hg, $ag, $htHome, $htAway] = $played
                    ? $this->parseScore($match, $currentDate)
                    : [null, null, null, null];

                $matches[] = new NormalizedMatch(
                    source: self::SOURCE,
                    externalId: self::SOURCE.':'.substr(sha1($path.'|'.$currentDate.'|'.$home.'|'.$away), 0, 24),
                    leagueCode: (string) $league['code'],
                    leagueName: (string) $league['name'],
                    country: (string) $league['country'],
                    seasonName: $yearStart.'-'.$yearEnd,
                    seasonYearStart: $yearStart,
                    seasonYearEnd: $yearEnd,
                    kickoffUtc: $kickoff,
                    kickoffTimeKnown: $kickoffTimeKnown,
                    homeTeam: $home,
                    awayTeam: $away,
                    homeScore: $hg,
                    awayScore: $ag,
                    htHomeScore: $htHome,
                    htAwayScore: $htAway,
                    round: $currentRound,
                    metadata: ['file' => $path, 'annotation' => trim((string) ($match['rest'] ?? '')) ?: null],
                    crossLeagueTeamMatch: (bool) ($league['cross_league_teams'] ?? false),
                );
            } elseif ($currentDate !== null
                && ! preg_match('/\s+v\s/', $line)
                && preg_match('/^\s+(?:(?<hh>\d{1,2}):(?<mm>\d{2})\s{2,})?(?<home>.+?)\s{2,}(?<hg>\d+)-(?<ag>\d+)(?<rest>.*?)\s{2,}(?<away>.+?)\s*$/u', $line, $match)) {
                // Ancien format Football.TXT (saisons 2020-21 à 2023-24) :
                // « Équipe A   2-1 (0-0)  Équipe B », sans « v ».
                $home = trim($match['home']);
                $away = trim($match['away']);
                if ($home === '' || $away === '') {
                    continue;
                }

                if (isset($match['hh'], $match['mm']) && $match['hh'] !== '' && $match['mm'] !== '') {
                    $currentTime = str_pad((string) $match['hh'], 2, '0', STR_PAD_LEFT).':'.$match['mm'];
                }

                $home = (string) ($league['team_aliases'][$home] ?? $home);
                $away = (string) ($league['team_aliases'][$away] ?? $away);

                [$kickoff, $kickoffTimeKnown] = $this->resolveKickoff(
                    $currentDate,
                    $currentTime !== null ? explode(':', $currentTime)[0] : null,
                    $currentTime !== null ? explode(':', $currentTime)[1] : null,
                    (string) ($league['timezone'] ?? 'Europe/London'),
                );
                if ($kickoff === null) {
                    continue;
                }

                [$hg, $ag, $htHome, $htAway] = $this->parseScore($match, $currentDate);

                $matches[] = new NormalizedMatch(
                    source: self::SOURCE,
                    externalId: self::SOURCE.':'.substr(sha1($path.'|'.$currentDate.'|'.$home.'|'.$away), 0, 24),
                    leagueCode: (string) $league['code'],
                    leagueName: (string) $league['name'],
                    country: (string) $league['country'],
                    seasonName: $yearStart.'-'.$yearEnd,
                    seasonYearStart: $yearStart,
                    seasonYearEnd: $yearEnd,
                    kickoffUtc: $kickoff,
                    kickoffTimeKnown: $kickoffTimeKnown,
                    homeTeam: $home,
                    awayTeam: $away,
                    homeScore: $hg,
                    awayScore: $ag,
                    htHomeScore: $htHome,
                    htAwayScore: $htAway,
                    round: $currentRound,
                    metadata: ['file' => $path, 'annotation' => trim((string) ($match['rest'] ?? '')) ?: null],
                    crossLeagueTeamMatch: (bool) ($league['cross_league_teams'] ?? false),
                );
            }
        }

        if ($undated > 0) {
            Log::warning('OpenFootball World : affiches sans date publiée ignorées.', [
                'file' => $path,
                'count' => $undated,
            ]);
        }

        if ($matches === []) {
            throw new RuntimeException("OpenFootball World : aucun match reconnu dans {$url} (format modifié ?).");
        }

        return $matches;
    }

    /**
     * Coup d'envoi en UTC. L'heure publiée par les dépôts anglais est locale
     * (Europe/London) : elle n'est interprétée en UTC que si l'heure existe.
     *
     * @return array{0:?CarbonImmutable,1:bool}
     */
    private function resolveKickoff(string $date, ?string $hour, ?string $minute, string $timezone = 'Europe/London'): array
    {
        // Le jour de semaine écrit dans la source n'apporte rien : Carbon
        // décale la date vers le prochain jour identique quand les deux ne
        // concordent pas (une coquille de calendrier transformait alors le
        // 10 mai en 16 mai). Seul le jour du mois fait foi.
        $date = (string) preg_replace('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+/', '', $date);

        if ($hour !== null && $minute !== null) {
            try {
                return [
                    CarbonImmutable::parse($date.' '.$hour.':'.$minute, $timezone)->utc(),
                    true,
                ];
            } catch (\Throwable) {
                Log::warning('OpenFootball World: heure de coup d\'envoi illisible.', [
                    'date' => $date,
                    'time' => $hour.':'.$minute,
                ]);
            }
        }

        try {
            return [CarbonImmutable::parse($date, 'UTC')->startOfDay(), false];
        } catch (\Throwable) {
            Log::warning('OpenFootball World: date illisible ignorée.', ['date' => $date]);

            return [null, false];
        }
    }

    /**
     * Renvoie le score à 90 minutes et, si disponible, le score à la pause.
     *
     * Les coupes jouées en prolongation / tirs au but annotent le score final
     * (« 0-2 a.e.t. », « 5-4 pen. 0-0 a.e.t. ») ; le résultat à 90 minutes
     * est alors la première paire entre parenthèses. Sans annotation, le score
     * principal est le résultat à 90 minutes et la parenthèse est le score à
     * la pause.
     *
     * @return array{0:int,1:int,2:?int,3:?int}
     */
    private function parseScore(array $match, string $currentDate): array
    {
        $mainHome = (int) $match['hg'];
        $mainAway = (int) $match['ag'];
        $rest = (string) ($match['rest'] ?? '');

        $isExtraTimeOrPenalties = preg_match('/a\.e\.t\.|pen\./i', $rest) === 1;

        $parenPairs = [];
        if (preg_match('/\(\s*(\d+)-(\d+)(?:\s*,\s*(\d+)-(\d+))?\s*\)/', $rest, $p)) {
            $parenPairs[] = [(int) $p[1], (int) $p[2]];
            if (isset($p[3], $p[4])) {
                $parenPairs[] = [(int) $p[3], (int) $p[4]];
            }
        }

        if ($isExtraTimeOrPenalties) {
            // La première paire entre parenthèses est le résultat à 90 minutes.
            $fullTimeHome = $parenPairs[0][0] ?? $mainHome;
            $fullTimeAway = $parenPairs[0][1] ?? $mainAway;
            $halfTimeHome = $parenPairs[1][0] ?? null;
            $halfTimeAway = $parenPairs[1][1] ?? null;

            return [$fullTimeHome, $fullTimeAway, $halfTimeHome, $halfTimeAway];
        }

        $halfTimeHome = $parenPairs[0][0] ?? null;
        $halfTimeAway = $parenPairs[0][1] ?? null;

        return [$mainHome, $mainAway, $halfTimeHome, $halfTimeAway];
    }

    /** @return array{0:int,1:int} */
    private function seasonYears(string $season): array
    {
        if (preg_match('/^(\d{4})-(\d{4})$/', $season, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }

        $year = (int) substr($season, 0, 4);

        return [$year, $year + 1];
    }
}
