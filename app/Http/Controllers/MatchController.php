<?php

namespace App\Http\Controllers;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\OddsSnapshot;
use App\Models\Prediction;
use App\Services\FootballData\EspnLiveScoresService;
use App\Services\FootballData\SportScoreService;
use App\Services\Odds\OddsService;
use App\Services\Prediction\MarketNormalizationService;
use App\Services\Prediction\PredictionClient;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;

class MatchController extends Controller
{
    /**
     * Liste des rencontres avec filtrage par date/fuseau horaire (Africa/Douala - UTC+1).
     */
    public function index(Request $request)
    {
        $tz = 'Africa/Douala';
        $nowDouala = Carbon::now($tz);

        // Date filter tab: 'today' (default), 'tomorrow', 'upcoming', 'live', 'finished', 'all'
        $dateFilter = $request->get('date_filter', ($request->filled('status') || $request->filled('search')) ? 'all' : 'today');

        $query = FootballMatch::with(['homeTeam', 'awayTeam', 'league', 'officialPrediction.evaluations', 'oddsSnapshots.bookmaker']);

        // Intervalles temporels stricts calculés en Africa/Douala et convertis en UTC
        $todayStartUtc = $nowDouala->copy()->startOfDay()->utc();
        $todayEndUtc   = $nowDouala->copy()->endOfDay()->utc();

        $tomorrowStartUtc = $nowDouala->copy()->addDay()->startOfDay()->utc();
        $tomorrowEndUtc   = $nowDouala->copy()->addDay()->endOfDay()->utc();

        // Application du filtre de date / statut principal
        switch ($dateFilter) {
            case 'today':
                $query->whereBetween('match_date_utc', [$todayStartUtc, $todayEndUtc]);
                break;

            case 'tomorrow':
                $query->whereBetween('match_date_utc', [$tomorrowStartUtc, $tomorrowEndUtc]);
                break;

            case 'upcoming':
                $query->where('match_date_utc', '>=', now()->utc())
                      ->whereIn('status', ['SCHEDULED', 'TIMED']);
                break;

            case 'live':
                $query->whereIn('status', ['LIVE', 'IN_PLAY', 'PAUSED']);
                break;

            case 'finished':
                $query->whereIn('status', ['FINISHED', 'AWARDED']);
                break;

            case 'all':
            default:
                // Pas de restriction temporelle globale
                break;
        }

        // Filtre spécifique de statut si précisé en plus
        if ($request->filled('status')) {
            $statusVal = $request->status;
            if ($statusVal === 'SCHEDULED') {
                $query->whereIn('status', ['SCHEDULED', 'TIMED']);
            } elseif ($statusVal === 'FINISHED') {
                $query->whereIn('status', ['FINISHED', 'AWARDED']);
            } elseif ($statusVal === 'LIVE') {
                $query->whereIn('status', ['LIVE', 'IN_PLAY', 'PAUSED']);
            } else {
                $query->where('status', $statusVal);
            }
        }

        // Exclusion des matchs obsolètes dans les vues à venir
        if (in_array($dateFilter, ['today', 'tomorrow', 'upcoming']) && ! $request->filled('status')) {
            $query->whereNotIn('status', ['CANCELLED', 'POSTPONED', 'SUSPENDED']);
        }

        // Filtre championnat
        if ($request->filled('league_id')) {
            $query->where('league_id', $request->league_id);
        }

        // Recherche par équipe
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->whereHas('homeTeam', fn ($t) => $t->where('name', 'like', "%{$s}%"))
                  ->orWhereHas('awayTeam', fn ($t) => $t->where('name', 'like', "%{$s}%"));
            });
        }

        $reliableQuery = clone $query;
        $reliableQuery->whereHas('officialPrediction', function ($predictionQuery) {
                $predictionQuery->where('is_official', true)
                    ->where('is_abstained', false)
                    ->whereNotNull('published_market')
                    ->whereIn('confidence_tier', ['medium', 'high']);
            });
        $reliableCount = $reliableQuery->count();

        if ($request->boolean('reliable')) {
            $query->whereHas('officialPrediction', function ($predictionQuery) {
                $predictionQuery->where('is_official', true)
                    ->where('is_abstained', false)
                    ->whereNotNull('published_market')
                    ->whereIn('confidence_tier', ['medium', 'high']);
            });
        }

        // Tri
        $sort = $request->get('sort', 'date_asc');
        if ($sort === 'date_asc') {
            $query->orderBy('match_date_utc', 'asc');
        } elseif ($sort === 'date_desc') {
            $query->orderBy('match_date_utc', 'desc');
        }

        // “À venir” regroupe plusieurs journées. Avec 20 lignes, une journée
        // peut être coupée par la pagination (ex. 4 matchs demain en page 1
        // et le 5e en page 2), ce qui donne l'impression qu'il manque un match.
        // On affiche donc toute la fenêtre à venir sur une page raisonnable.
        $perPage = $dateFilter === 'upcoming' ? 50 : 20;
        $matches = $query->paginate($perPage)->withQueryString();
        $leagues = League::where('is_active', true)->orderBy('name')->get();

        // Comptages en temps réel pour les pastilles d'onglets
        $counts = [
            'today' => FootballMatch::whereBetween('match_date_utc', [$todayStartUtc, $todayEndUtc])
                ->whereNotIn('status', ['CANCELLED', 'POSTPONED'])
                ->count(),
            'tomorrow' => FootballMatch::whereBetween('match_date_utc', [$tomorrowStartUtc, $tomorrowEndUtc])
                ->whereNotIn('status', ['CANCELLED', 'POSTPONED'])
                ->count(),
            'upcoming' => FootballMatch::where('match_date_utc', '>=', now()->utc())
                ->whereIn('status', ['SCHEDULED', 'TIMED'])
                ->count(),
            'live' => FootballMatch::whereIn('status', ['LIVE', 'IN_PLAY', 'PAUSED'])->count(),
            'finished' => FootballMatch::whereIn('status', ['FINISHED', 'AWARDED'])->count(),
            'reliable' => $reliableCount,
        ];

        // Indicateur de dernière synchronisation depuis l'API
        $lastSync = FootballMatch::whereNotNull('last_synced_at')->max('last_synced_at');
        $lastSyncFormatted = $lastSync ? Carbon::parse($lastSync)->timezone($tz)->format('d/m/Y à H:i') : null;

        // Pronostic publié + cote bookmaker réelle par rencontre : alimente le
        // bouton « Ajouter au coupon » de la liste (même sélection que la fiche).
        $publishedPicks = [];
        foreach ($matches as $match) {
            $prediction = $match->officialPrediction;
            if ($prediction && ! $prediction->is_abstained) {
                $pick = $this->publishedPick($match, $prediction);
                if ($pick) {
                    $publishedPicks[$match->id] = $pick;
                }
            }
        }

        return view('matches.index', compact(
            'matches',
            'leagues',
            'dateFilter',
            'counts',
            'nowDouala',
            'lastSyncFormatted'
            ,'reliableCount'
            ,'publishedPicks'
        ));
    }

    /**
     * État court des matchs récents et à venir pour le rafraîchissement live.
     * Les scores viennent de football-data.org, complétés par le flux gratuit
     * SportScore (mis en cache côté serveur) quand une rencontre correspond.
     */
    public function liveScores(SportScoreService $sportScore, EspnLiveScoresService $espn): JsonResponse
    {
        $now = Carbon::now('Africa/Douala');
        $feed = $sportScore->feed();

        $matches = FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name', 'league:id,code'])
            ->whereBetween('match_date_utc', [
                $now->copy()->subDay()->utc(),
                $now->copy()->addDays(2)->utc(),
            ])
            ->whereIn('status', ['SCHEDULED', 'TIMED', 'LIVE', 'IN_PLAY', 'PAUSED', 'FINISHED', 'POSTPONED', 'CANCELLED'])
            ->orderBy('match_date_utc')
            ->get();

        // ESPN est interrogé uniquement pour les compétitions couvertes qui
        // ont des matchs aujourd'hui ou proches de l'heure actuelle.
        $espnRequests = [];
        $espnLeagues = $espn->leagues();
        $todayLocal = $now->toDateString();
        $nearStart = $now->copy()->subHours(6)->utc();
        $nearEnd = $now->copy()->addHours(2)->utc();
        foreach ($matches as $match) {
            $code = (string) ($match->league->code ?? '');
            if ($code === '' || ! isset($espnLeagues[$code])) {
                continue;
            }
            if ($match->status === 'FINISHED' && $match->home_score !== null && $match->away_score !== null) {
                continue;
            }
            $localDate = $match->match_date_utc->copy()->timezone('Africa/Douala')->toDateString();
            $nearNow = $match->match_date_utc->greaterThanOrEqualTo($nearStart)
                && $match->match_date_utc->lessThanOrEqualTo($nearEnd);
            if ($localDate === $todayLocal || $nearNow) {
                $espnRequests[$code][] = $localDate;
                if ($nearNow) {
                    $espnRequests[$code][] = $match->match_date_utc->copy()->utc()->toDateString();
                }
            }
        }
        $espnFeed = $espn->feed($espnRequests);
        $espnMatches = $espnFeed['matches'] ?? [];
        $feedMatches = $feed['matches'] ?? [];
        $matchedLiveEspn = 0;
        $matchedLiveSportScore = 0;

        $matches = $matches
            ->map(function (FootballMatch $match) use ($now, $feedMatches, $espnMatches, $sportScore, &$matchedLiveEspn, &$matchedLiveSportScore): array {
                $status = $match->status;
                $homeScore = $match->home_score;
                $awayScore = $match->away_score;
                $minute = null;
                $scoreSource = $match->data_source ?? 'football-data.org';
                $leagueCode = (string) ($match->league->code ?? '');
                $homeKey = $sportScore->normalizeTeam((string) ($match->homeTeam->name ?? ''));
                $awayKey = $sportScore->normalizeTeam((string) ($match->awayTeam->name ?? ''));

                // Les résultats déjà réglés (FINISHED avec score) restent
                // ceux de la source officielle : les flux live ne les écrasent pas.
                $canOverlay = ! ($match->status === 'FINISHED' && $match->home_score !== null && $match->away_score !== null);
                $applied = false;

                // ESPN d'abord (grands championnats et coupes), puis SportScore.
                if ($canOverlay && $espnMatches !== []) {
                    $best = null;
                    $bestDelta = null;
                    foreach ($espnMatches as $candidate) {
                        if (($candidate['league_code'] ?? '') !== $leagueCode || empty($candidate['kickoff_utc'])) {
                            continue;
                        }
                        if (! $sportScore->teamsMatch($homeKey, (string) ($candidate['home_key'] ?? ''))
                            || ! $sportScore->teamsMatch($awayKey, (string) ($candidate['away_key'] ?? ''))) {
                            continue;
                        }
                        $delta = abs($match->match_date_utc->timestamp - Carbon::parse($candidate['kickoff_utc'])->timestamp);
                        if ($delta > 6 * 3600) {
                            continue;
                        }
                        if ($bestDelta === null || $delta < $bestDelta) {
                            $best = $candidate;
                            $bestDelta = $delta;
                        }
                    }

                    if ($best !== null) {
                        $candidateStatus = (string) ($best['status'] ?? '');
                        $isCandidateLive = SportScoreService::isLiveStatus($candidateStatus);
                        $isCandidateFinished = SportScoreService::isFinishedStatus($candidateStatus);

                        if ($isCandidateLive || $isCandidateFinished) {
                            if ($isCandidateLive) {
                                $status = SportScoreService::isHalfTimeStatus($candidateStatus) ? 'PAUSED' : 'LIVE';
                                $matchedLiveEspn++;
                            } else {
                                $status = 'FINISHED';
                            }

                            if (($best['home_score'] ?? null) !== null && ($best['away_score'] ?? null) !== null) {
                                $homeScore = $best['home_score'];
                                $awayScore = $best['away_score'];
                            }

                            if ($isCandidateLive && ($best['minute'] ?? null) !== null) {
                                $minute = max(1, min(120, (int) $best['minute']));
                            }

                            $scoreSource = EspnLiveScoresService::SOURCE;
                            $applied = true;
                        }
                    }
                }

                if (! $applied && $canOverlay && $feedMatches !== []) {
                    $best = null;
                    $bestDelta = null;
                    foreach ($feedMatches as $candidate) {
                        if (empty($candidate['kickoff_utc'])) {
                            continue;
                        }
                        if (! $sportScore->teamsMatch($homeKey, (string) ($candidate['home_key'] ?? ''))
                            || ! $sportScore->teamsMatch($awayKey, (string) ($candidate['away_key'] ?? ''))) {
                            continue;
                        }
                        $delta = abs($match->match_date_utc->timestamp - Carbon::parse($candidate['kickoff_utc'])->timestamp);
                        if ($delta > 6 * 3600) {
                            continue;
                        }
                        if ($bestDelta === null || $delta < $bestDelta) {
                            $best = $candidate;
                            $bestDelta = $delta;
                        }
                    }

                    if ($best !== null) {
                        $candidateStatus = (string) ($best['status'] ?? '');
                        $isCandidateLive = SportScoreService::isLiveStatus($candidateStatus);
                        $isCandidateFinished = SportScoreService::isFinishedStatus($candidateStatus);

                        if ($isCandidateLive || $isCandidateFinished) {
                            if ($isCandidateLive) {
                                $status = SportScoreService::isHalfTimeStatus($candidateStatus) ? 'PAUSED' : 'LIVE';
                                $matchedLiveSportScore++;
                            } else {
                                $status = 'FINISHED';
                            }

                            if ($best['home_score'] !== null && $best['away_score'] !== null) {
                                $homeScore = $best['home_score'];
                                $awayScore = $best['away_score'];
                            }

                            if ($isCandidateLive && $best['minute'] !== null) {
                                $minute = max(1, min(120, (int) $best['minute']));
                            }

                            $scoreSource = SportScoreService::SOURCE;
                        }
                    }
                }

                $isLive = in_array($status, ['LIVE', 'IN_PLAY', 'PAUSED'], true);
                if ($isLive && $minute === null && in_array($status, ['LIVE', 'IN_PLAY'], true)) {
                    $elapsedSeconds = max(0, $now->timestamp - $match->match_date_utc->timestamp);
                    $minute = max(1, min(120, (int) floor($elapsedSeconds / 60)));
                }

                return [
                    'id' => $match->id,
                    'status' => $status,
                    'status_label' => match ($status) {
                        'LIVE', 'IN_PLAY' => 'DIRECT',
                        'PAUSED' => 'MI-TEMPS',
                        'FINISHED' => 'TERMINE',
                        'POSTPONED' => 'REPORTÉ',
                        'CANCELLED' => 'ANNULÉ',
                        default => 'À VENIR',
                    },
                    'home_score' => $homeScore,
                    'away_score' => $awayScore,
                    'minute' => $minute,
                    'is_live' => $isLive,
                    'score_source' => $scoreSource,
                    'updated_at' => $match->last_synced_at?->timezone('Africa/Douala')?->toIso8601String(),
                ];
            });

        $espnEnabled = $espn->enabled();
        $sportScoreEnabled = $sportScore->enabled();
        $espnAvailable = (bool) ($espnFeed['available'] ?? false);
        $sportScoreAvailable = (bool) ($feed['available'] ?? false);
        $espnCached = (bool) ($espnFeed['cached'] ?? false);
        $sportScoreCached = (bool) ($feed['cached'] ?? false);
        $sourceParts = ['football-data.org'];
        if ($espnAvailable) {
            $sourceParts[] = EspnLiveScoresService::SOURCE;
        }
        if ($sportScoreAvailable) {
            $sourceParts[] = SportScoreService::SOURCE;
        }
        $liveNames = [];
        if ($espnEnabled) {
            $liveNames[] = EspnLiveScoresService::SOURCE;
        }
        if ($sportScoreEnabled) {
            $liveNames[] = SportScoreService::SOURCE;
        }
        $overallCached = (! $espnEnabled || $espnCached) && (! $sportScoreEnabled || $sportScoreCached);

        return response()->json([
            'data' => $matches,
            'source' => implode(' + ', $sourceParts),
            'live_source' => [
                'name' => implode(' + ', $liveNames) ?: 'aucune',
                'available' => $espnAvailable || $sportScoreAvailable,
                'cached' => $overallCached,
                'updated_at' => $espnFeed['updated_at'] ?? $feed['updated_at'] ?? null,
                'matched_live' => $matchedLiveEspn + $matchedLiveSportScore,
                'cache_seconds' => max(10, (int) config('services.sportscore.cache_seconds', 30)),
                'sources' => [
                    'espn' => [
                        'name' => EspnLiveScoresService::SOURCE,
                        'enabled' => $espnEnabled,
                        'available' => $espnAvailable,
                        'cached' => $espnCached,
                        'matched_live' => $matchedLiveEspn,
                        'leagues' => $espnFeed['leagues'] ?? [],
                        'updated_at' => $espnFeed['updated_at'] ?? null,
                        'cache_seconds' => max(10, (int) config('services.espn_live.cache_seconds', 30)),
                    ],
                    'sportscore' => [
                        'name' => SportScoreService::SOURCE,
                        'enabled' => $sportScoreEnabled,
                        'available' => $sportScoreAvailable,
                        'cached' => $sportScoreCached,
                        'matched_live' => $matchedLiveSportScore,
                        'updated_at' => $feed['updated_at'] ?? null,
                        'cache_seconds' => max(10, (int) config('services.sportscore.cache_seconds', 30)),
                    ],
                ],
            ],
            'attribution' => [
                'label' => 'Scores live : ESPN · Powered by SportScore',
                'url' => SportScoreService::ATTRIBUTION_URL,
                'sources' => [
                    ['name' => EspnLiveScoresService::SOURCE, 'url' => EspnLiveScoresService::ATTRIBUTION_URL],
                    ['name' => SportScoreService::SOURCE, 'url' => SportScoreService::ATTRIBUTION_URL],
                ],
            ],
            'checked_at' => $now->toIso8601String(),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    /**
     * Endpoint API pour alimenter l'overlay modal d'analyse en 4 onglets (AJAX instantané).
     */
    public function modalData(
        int $id,
        OddsService $oddsService,
        PredictionClient $predictionClient
    ): JsonResponse {
        $data = $this->prepareMatchFullData($id, $oddsService, $predictionClient);

        return response()->json($data);
    }

    /**
     * Affichage complet de la fiche match.
     */
    public function show(
        int $id,
        OddsService $oddsService,
        PredictionClient $predictionClient
    ) {
        $data = $this->prepareMatchFullData($id, $oddsService, $predictionClient);

        return view('matches.show', [
            'match'         => $data['match_model'],
            'prediction'    => $data['match_model']->officialPrediction,
            'publishedPick' => $this->publishedPick($data['match_model'], $data['match_model']->officialPrediction),
            'replayPick'    => $this->replayPick($data['match_model']),
            'predData'      => $data['pronostic'],
            'scoreMatrix'   => $data['score_matrix'],
            'devigAnalysis' => $data['cotes']['devig_analysis'] ?? null,
            'marketOdds'    => $data['cotes']['markets'] ?? [],
            'homeRating'    => $data['forme']['home_elo'] ?? null,
            'awayRating'    => $data['forme']['away_elo'] ?? null,
            'homeForm'      => $data['forme']['home_form_string'] ?? 'Non mesurée',
            'awayForm'      => $data['forme']['away_form_string'] ?? 'Non mesurée',
        ]);
    }

    /**
     * Sélection réellement publiée avant le coup d'envoi, telle qu'elle a été
     * enregistrée : la fiche match n'affichait que les probabilités recalculées,
     * jamais le pronostic qui a produit le verdict de la page résultats.
     */
    private function publishedPick(FootballMatch $match, ?Prediction $prediction): ?array
    {
        if (! $prediction) {
            return null;
        }

        $market = (string) ($prediction->published_market ?? '');
        $selection = (string) ($prediction->published_selection ?? '');

        if ($market === '' || $selection === '') {
            return null;
        }

        // Tirs et fautes sont retirés du catalogue de pronostics.
        if (MarketNormalizationService::isRetiredMarket($market, $prediction->published_family ?? null)) {
            return null;
        }

        $home = (string) ($match->homeTeam->name ?? $match->homeTeam->short_name ?? 'Domicile');
        $away = (string) ($match->awayTeam->name ?? $match->awayTeam->short_name ?? 'Extérieur');
        $line = $prediction->published_line !== null ? (float) $prediction->published_line : null;

        $label = MarketNormalizationService::getSelectionLabel($market, $selection, $home, $away, $line)
            ?? ucfirst(str_replace(['_', ':'], ' ', $market.' '.$selection));

        $evaluation = $prediction->evaluations->firstWhere('market_key', 'published');
        $status = $evaluation && in_array($evaluation->status, ['WON', 'LOST', 'PUSH'], true)
            ? (string) $evaluation->status
            : null;

        $probability = $prediction->published_probability !== null
            ? (float) $prediction->published_probability
            : null;

        // Cote réelle du relevé bookmaker, jamais une cote inventée. Sans
        // relevé correspondant, l'odds reste null (affiché « Cote indisponible »).
        $quote = app(\App\Services\Odds\PublishedPickOddsResolver::class)
            ->resolve($match, $market, $selection, $line);

        return [
            'label' => $label,
            'market' => $market,
            'selection' => $selection,
            'probability' => ($probability !== null && $probability > 0 && $probability < 1) ? $probability : null,
            'odds' => $quote['odds'] ?? null,
            'odds_source' => $quote['source'] ?? null,
            'odds_updated_at' => $quote['updated_at'] ?? null,
            'status' => $status,
            'actual_label' => $evaluation->actual_label ?? null,
            'published_at' => $prediction->created_at,
        ];
    }

    /**
     * Pronostic reconstitué après coup pour une rencontre qui n'avait reçu
     * aucun pronostic officiel. Il est présenté séparément : ce n'est ni une
     * publication d'avant-match, ni une ligne des statistiques officielles.
     */
    private function replayPick(FootballMatch $match): ?array
    {
        $replay = $match->replayPrediction;

        if (! $replay) {
            return null;
        }

        $probability = $replay->probability !== null ? (float) $replay->probability : null;

        return [
            'label' => $replay->label,
            'market' => $replay->market,
            'selection' => $replay->selection,
            'probability' => ($probability !== null && $probability > 0 && $probability < 1) ? $probability : null,
            'verdict' => $replay->verdict,
            'verdict_label' => $replay->verdictLabel(),
            'actual_label' => $replay->actual_label,
            'is_abstention' => $replay->isAbstention(),
            'model_version' => $replay->model_version,
            'quality_tier' => $replay->quality_tier,
            'confidence_tier' => $replay->confidence_tier,
            'cutoff' => $replay->data_cutoff_utc,
            'replayed_at' => $replay->created_at,
        ];
    }

    /**
     * Prépare l'ensemble des données d'un match réparties sur les 4 onglets fonctionnels.
     */
    protected function prepareMatchFullData(
        int $id,
        OddsService $oddsService,
        PredictionClient $predictionClient
    ): array {
        $tz = 'Africa/Douala';

        $match = FootballMatch::with([
            'homeTeam.ratings',
            'awayTeam.ratings',
            'league',
            'season',
            'officialPrediction.hashChain',
            'officialPrediction.modelVersion',
            'officialPrediction.evaluations',
            'replayPrediction',
            'oddsSnapshots.bookmaker',
            'oddsSnapshots.market',
            'stats',
        ])->findOrFail($id);

        $prediction = $match->officialPrediction;

        // Les JSON internes de la prédiction et les métriques historiques de
        // version ne sont pas des données d'affichage : ils ne sont jamais
        // sérialisés dans la charge du modal.
        $prediction?->makeHidden(['market_metrics_json']);
        $prediction?->modelVersion?->makeHidden(['validation_metrics']);

        // ─────────────────────────────────────────────────────────────────────
        // TAB 1: PRONOSTIC (Calculs modèles Python Dixon-Coles / Poisson)
        // ─────────────────────────────────────────────────────────────────────
        if (! $prediction) {
            $predData = $predictionClient->predict([
                'match_id'          => (string) $match->id,
                'home_team'         => $match->homeTeam->name,
                'away_team'         => $match->awayTeam->name,
                'is_neutral_ground' => (bool) $match->is_neutral_ground,
                'quality_score'     => (float) $match->quality_score,
            ]);
        } else {
            $predData = [
                'expected_goals' => [
                    'home'  => $this->nonNegativeNumber($prediction->home_lambda),
                    'away'  => $this->nonNegativeNumber($prediction->away_lambda),
                    'total' => ($this->nonNegativeNumber($prediction->home_lambda) !== null && $this->nonNegativeNumber($prediction->away_lambda) !== null)
                        ? round((float) $prediction->home_lambda + (float) $prediction->away_lambda, 3)
                        : null,
                ],
                'probabilities' => [
                    'home' => [
                        'p'    => $this->unitProbability($prediction->prob_home),
                        'ci80' => $prediction->intervals_json['ci80']['home'] ?? [],
                        'ci95' => $prediction->intervals_json['ci95']['home'] ?? [],
                    ],
                    'draw' => [
                        'p'    => $this->unitProbability($prediction->prob_draw),
                        'ci80' => $prediction->intervals_json['ci80']['draw'] ?? [],
                        'ci95' => $prediction->intervals_json['ci95']['draw'] ?? [],
                    ],
                    'away' => [
                        'p'    => $this->unitProbability($prediction->prob_away),
                        'ci80' => $prediction->intervals_json['ci80']['away'] ?? [],
                        'ci95' => $prediction->intervals_json['ci95']['away'] ?? [],
                    ],
                ],
                'markets'         => $this->sanitizedDerivedMarkets($prediction->derived_markets_json ?? []),
                'top_scores'      => $prediction->top_scores_json ?? [],
                'quality'         => ['score' => (float) $prediction->quality_score, 'tier' => $prediction->quality_tier],
                'confidence_tier' => $prediction->confidence_tier,
                'abstain'         => (bool) $prediction->is_abstained,
                'status'          => $prediction->is_abstained ? 'insufficient_data' : 'ok',
                'availability_status' => $match->analysis_status ?? 'LIMITED_DATA',
                'prediction_origin' => $prediction->prediction_origin ?? 'PYTHON_ESTIMATE',
                'review' => \App\Services\Prediction\PredictionRevisionService::presentationFromPrediction($prediction),
                'source_model' => $prediction->source_model,
                'missing_data' => $prediction->missing_data_json ?? [],
                'uncertainty' => $prediction->uncertainty_tier ?? 'low',
                'model'           => [
                    'version'             => $prediction->modelVersion?->version_name ?? 'M3_DIXON_COLES',
                    'calibration_version' => $prediction->calibration_version ?? 'calib_v2',
                ],
            ];
        }

        // La grille n'est affichée que si le moteur l'a réellement fournie.
        // Aucun xG de repli et aucun rho inventé ne servent à la reconstruire.
        $scoreMatrix = $this->providedScoreMatrix($predData);

        // La grille n'est pas stockée avec la prédiction : elle se déduit des
        // lambdas enregistrés par le même Dixon-Coles que la prédiction.
        if ($scoreMatrix === null && $prediction && $prediction->home_lambda !== null && $prediction->away_lambda !== null) {
            $homeLambda = round((float) $prediction->home_lambda, 4);
            $awayLambda = round((float) $prediction->away_lambda, 4);
            $scoreMatrix = Cache::remember(
                'score-matrix:'.($prediction->model_version_id ?? 0).':'.$homeLambda.':'.$awayLambda,
                now()->addHours(6),
                fn () => $predictionClient->scoreMatrix($homeLambda, $awayLambda)
            );
        }

        // ─────────────────────────────────────────────────────────────────────
        // TAB 3: COTES RÉELLES & DÉVIGEAGE (Shin / Multiplicatif)
        // ─────────────────────────────────────────────────────────────────────
        $oddsSnapshots = $match->oddsSnapshots;
        $activeOdds = $oddsSnapshots->where('is_closing', false)
            ->sortByDesc(fn ($odd) => ($odd->source === 'the-odds-api' ? 10000000000 : 0) + ($odd->snapshot_time_utc?->timestamp ?? 0));
        if ($activeOdds->isEmpty()) {
            $activeOdds = $oddsSnapshots;
        }

        $homeOdds = $activeOdds->where('selection', 'HOME')->first();
        $drawOdds = $activeOdds->where('selection', 'DRAW')->first();
        $awayOdds = $activeOdds->where('selection', 'AWAY')->first();

        $devigAnalysis = null;
        $oddsSummary = [];

        if ($homeOdds && $drawOdds && $awayOdds) {
            $decimalOdds = [
                (float) $homeOdds->decimal_odds,
                (float) $drawOdds->decimal_odds,
                (float) $awayOdds->decimal_odds,
            ];
            $devigAnalysis = $oddsService->removeMargin($decimalOdds, 'shin');

            $pHomeMod = $this->unitProbability($predData['probabilities']['home']['p'] ?? null);
            $pDrawMod = $this->unitProbability($predData['probabilities']['draw']['p'] ?? null);
            $pAwayMod = $this->unitProbability($predData['probabilities']['away']['p'] ?? null);

            $oddsSummary = [
                'home' => $this->oddsComparison($homeOdds, $pHomeMod, $tz),
                'draw' => $this->oddsComparison($drawOdds, $pDrawMod, $tz),
                'away' => $this->oddsComparison($awayOdds, $pAwayMod, $tz),
            ];
        }

        // Catalogue normalisé des marchés réellement reçus d'un fournisseur.
        // Une absence de cote reste une absence : aucune cote synthétique n'est
        // présentée comme une cote bookmaker.
        $marketOdds = $oddsSnapshots
            ->where('is_closing', false)
            ->sortByDesc(fn ($odd) => ($odd->snapshot_time_utc?->timestamp ?? 0))
            ->groupBy(fn ($odd) => $odd->market?->code ?? 'UNKNOWN')
            ->map(fn ($rows) => $rows->unique(fn ($odd) => ($odd->selection ?? '').'|'.($odd->line ?? ''))->values()->map(fn ($odd) => [
                'selection' => $odd->selection,
                'line' => $odd->line !== null ? (float) $odd->line : null,
                'odds' => (float) $odd->decimal_odds,
                'bookmaker' => $odd->bookmaker?->name ?? $odd->source,
                'updated_at' => $odd->snapshot_time_utc?->timezone($tz)->format('d/m/Y H:i'),
            ])->all())->all();

        // ─────────────────────────────────────────────────────────────────────
        // TAB 4: FORME & HISTORIQUE (5 derniers matchs réels de chaque équipe)
        // ─────────────────────────────────────────────────────────────────────
        $recentMatches = FootballMatch::with(['homeTeam', 'awayTeam', 'league'])
            ->where('status', 'FINISHED')
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->where(function ($q) use ($match) {
                $q->whereIn('home_team_id', [$match->home_team_id, $match->away_team_id])
                  ->orWhereIn('away_team_id', [$match->home_team_id, $match->away_team_id]);
            })
            ->orderByDesc('match_date_utc')
            ->get();

        $buildTeamForm = function (int $teamId) use ($recentMatches, $tz) {
            $teamMatches = $recentMatches
                ->filter(fn ($m) => $m->home_team_id === $teamId || $m->away_team_id === $teamId)
                ->take(5);

            $formLetters = [];
            $matchDetails = [];

            foreach ($teamMatches as $rm) {
                $isHome = ($rm->home_team_id === $teamId);
                $myGoals  = $isHome ? $rm->home_score : $rm->away_score;
                $oppGoals = $isHome ? $rm->away_score : $rm->home_score;
                $oppName  = $isHome ? $rm->awayTeam->name : $rm->homeTeam->name;

                $letter = ($myGoals > $oppGoals) ? 'V' : (($myGoals < $oppGoals) ? 'D' : 'N');
                $formLetters[] = $letter;

                $matchDetails[] = [
                    'date'     => $rm->match_date_utc->timezone($tz)->format('d/m/Y'),
                    'opponent' => $oppName,
                    'is_home'  => $isHome,
                    'score'    => "{$rm->home_score} - {$rm->away_score}",
                    'result'   => $letter,
                ];
            }

            return [
                'letters' => $formLetters,
                'string'  => ! empty($formLetters) ? implode(' ', $formLetters) : 'Non mesurée',
                'matches' => $matchDetails,
            ];
        };

        $homeForm = $buildTeamForm($match->home_team_id);
        $awayForm = $buildTeamForm($match->away_team_id);

        // Confrontations directes (H2H)
        // Les deux orientations doivent être regroupées : sans parenthèses,
        // SQL lisait « A OR (B AND status = FINISHED) » et laissait remonter
        // la rencontre en cours dans l'historique des confrontations.
        $h2hMatches = FootballMatch::where(function ($q) use ($match) {
            $q->where(function ($oriented) use ($match) {
                $oriented->where('home_team_id', $match->home_team_id)->where('away_team_id', $match->away_team_id);
            })->orWhere(function ($oriented) use ($match) {
                $oriented->where('home_team_id', $match->away_team_id)->where('away_team_id', $match->home_team_id);
            });
        })
        ->where('id', '!=', $match->id)
        ->where('status', 'FINISHED')
        ->whereNotNull('home_score')
        ->whereNotNull('away_score')
        ->orderByDesc('match_date_utc')
        ->take(5)
        ->get()
        ->map(fn ($m) => [
            'date'  => $m->match_date_utc->timezone($tz)->format('d/m/Y'),
            'score' => "{$m->homeTeam->short_name} {$m->home_score} - {$m->away_score} {$m->awayTeam->short_name}",
        ]);

        $homeRating = $match->homeTeam->ratings->sortByDesc('as_of_date')->first();
        $awayRating = $match->awayTeam->ratings->sortByDesc('as_of_date')->first();

        return [
            'match_model' => $match,
            'match_info'  => [
                'id'                 => $match->id,
                'home_team'          => $match->homeTeam->name,
                'away_team'          => $match->awayTeam->name,
                'home_short'         => $match->homeTeam->short_name,
                'away_short'         => $match->awayTeam->short_name,
                'league'             => $match->league->name ?? 'Compétition',
                'country'            => $match->league->country ?? 'Europe',
                'match_date_utc'     => $match->match_date_utc->toIso8601String(),
                'match_date_douala'  => $match->match_date_utc->timezone($tz)->translatedFormat('l d F Y à H:i') . ' (WAT)',
                'match_time_douala'  => $match->match_date_utc->timezone($tz)->format('H:i'),
                'status'             => $match->status,
                'home_score'         => $match->home_score,
                'away_score'         => $match->away_score,
                'quality_score'      => (float) $match->quality_score,
                'quality_tier'       => $match->quality_tier,
                'data_source'        => $match->data_source ?? 'football-data.org',
                'last_synced_at'     => $match->last_synced_at ? Carbon::parse($match->last_synced_at)->timezone($tz)->format('d/m/Y H:i') : null,
            ],
            'pronostic'    => $predData,
            'official_prediction' => $prediction ? [
                'is_official' => (bool) $prediction->is_official,
                'published_pick' => $this->publishedPick($match, $prediction),
                'is_abstained' => (bool) $prediction->is_abstained,
                'confidence_tier' => $prediction->confidence_tier,
                'quality_score' => (float) $prediction->quality_score,
                'model_version' => $prediction->modelVersion?->version_name ?? 'Modèle Python',
                'source_model' => $prediction->source_model,
            ] : null,
            'score_matrix' => $scoreMatrix,
            'cotes'        => [
                'has_odds'       => ($homeOdds && $drawOdds && $awayOdds),
                'summary'        => $oddsSummary,
                'devig_analysis' => $devigAnalysis,
                'markets'        => $marketOdds,
            ],
            'forme' => [
                'home_form_letters' => $homeForm['letters'],
                'home_form_string'  => $homeForm['string'],
                'home_matches'      => $homeForm['matches'],
                'away_form_letters' => $awayForm['letters'],
                'away_form_string'  => $awayForm['string'],
                'away_matches'      => $awayForm['matches'],
                'home_elo'          => $homeRating?->elo_rating ? round($homeRating->elo_rating) : null,
                'away_elo'          => $awayRating?->elo_rating ? round($awayRating->elo_rating) : null,
                'h2h'               => $h2hMatches,
            ],
        ];
    }

    public function simulateWhatIf(Request $request, int $id, PredictionClient $predictionClient)
    {
        $data = $request->validate([
            'lambda_home' => 'required|numeric|between:0.1,8',
            'lambda_away' => 'required|numeric|between:0.1,8',
            'is_neutral'  => 'sometimes|boolean',
        ]);
        $match = FootballMatch::with(['homeTeam', 'awayTeam'])->findOrFail($id);

        $lh = (float) $data['lambda_home'];
        $la = (float) $data['lambda_away'];
        $isNeutral = (bool) ($data['is_neutral'] ?? false);

        $simResult = $predictionClient->predict([
            'match_id'             => 'sim_' . $match->id,
            'home_team'            => $match->homeTeam->name,
            'away_team'            => $match->awayTeam->name,
            'is_neutral_ground'    => $isNeutral,
            'lambda_home_override' => $lh,
            'lambda_away_override' => $la,
        ]);

        return response()->json($simResult);
    }

    private function providedScoreMatrix(array $predData): ?array
    {
        $matrix = $predData['score_matrix'] ?? null;

        // Le service renvoie la grille dans `matrix.grid` ; `matrix` peut aussi
        // être la grille brute. On accepte les deux formes et l'ancienne clé.
        if (! is_array($matrix) || $matrix === []) {
            $meta = $predData['matrix'] ?? null;
            if (is_array($meta)) {
                if (isset($meta['grid']) && is_array($meta['grid'])) {
                    $matrix = $meta['grid'];
                } elseif (array_is_list($meta) && $meta !== []) {
                    $matrix = $meta;
                }
            }
        }

        if (! is_array($matrix) || $matrix === []) {
            return null;
        }

        foreach ($matrix as $row) {
            if (! is_array($row)) {
                return null;
            }
            foreach ($row as $cell) {
                if (! is_numeric($cell)) {
                    return null;
                }
            }
        }

        return $matrix;
    }

    private function unitProbability(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }
        $number = (float) $value;

        return ($number >= 0.0 && $number <= 1.0) ? $number : null;
    }

    private function nonNegativeNumber(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }
        $number = (float) $value;

        return $number >= 0.0 ? $number : null;
    }

    private function oddsComparison(object $odd, ?float $modelProbability, string $timezone): array
    {
        $bookmakerOdds = (float) $odd->decimal_odds;
        $comparable = $modelProbability !== null && $modelProbability > 0.0 && $bookmakerOdds > 1.0;

        return [
            'bookmaker_odds' => $bookmakerOdds,
            'fair_odds' => $comparable ? round(1.0 / $modelProbability, 2) : null,
            'ev_pct' => $comparable ? round(($modelProbability * $bookmakerOdds - 1.0) * 100, 2) : null,
            'bookmaker' => $odd->source === 'the-odds-api' ? ($odd->bookmaker?->name ?? 'The Odds API') : 'Historique local',
            'updated_at' => $odd->snapshot_time_utc ? Carbon::parse($odd->snapshot_time_utc)->timezone($timezone)->format('d/m/Y H:i') : null,
        ];
    }

    /**
     * Masque les marchés retirés (tirs, fautes, corners, cartons) dans les
     * données dérivées exposées à la modale, même sur d'anciens enregistrements.
     */
    private function sanitizedDerivedMarkets(array $markets): array
    {
        $retired = static fn ($market, $family = null): bool => MarketNormalizationService::isRetiredMarket(
            is_string($market) ? $market : null,
            is_string($family) ? $family : null
        );

        foreach (array_keys($markets) as $key) {
            if (is_string($key) && $retired($key, $key)) {
                unset($markets[$key]);
            }
        }

        if (is_array($markets['market_predictions'] ?? null)) {
            $markets['market_predictions'] = array_values(array_filter(
                $markets['market_predictions'],
                fn ($item): bool => ! is_array($item) || ! $retired($item['market_id'] ?? null, $item['family'] ?? null)
            ));
        }

        if (is_array($markets['market_categories'] ?? null)) {
            foreach ($markets['market_categories'] as $tier => $items) {
                if (! is_array($items)) {
                    continue;
                }
                $markets['market_categories'][$tier] = array_values(array_filter(
                    $items,
                    fn ($item): bool => ! is_array($item) || ! $retired($item['market_id'] ?? null, $item['family'] ?? null)
                ));
            }
        }

        if (is_array($markets['market_coverage']['families'] ?? null)) {
            foreach (array_keys($markets['market_coverage']['families']) as $family) {
                if ($retired(null, (string) $family)) {
                    unset($markets['market_coverage']['families'][$family]);
                }
            }
        }

        return $markets;
    }
}
