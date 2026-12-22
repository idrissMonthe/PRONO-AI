<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Models\FeatureSnapshot;
use App\Models\Market;
use App\Models\ModelVersion;
use App\Models\Prediction;
use App\Services\Integrity\HashChainService;
use App\Services\FootballData\FootballDataService;
use App\Services\Odds\OddsService;
use App\Services\Prediction\MarketNormalizationService;
use App\Services\Prediction\PlayerAvailabilityContext;
use App\Services\Prediction\PredictionClient;
use App\Services\Prediction\PredictionRevisionService;
use App\Models\PredictionRegeneration;
use App\Models\PredictionRevision;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class GeneratePredictionsCommand extends Command
{
    /** @var array<string, array<int, int>> */
    private array $standingsCache = [];

    protected $signature = 'oracle:generate-predictions {--limit=250 : Nombre maximal de matchs à analyser} {--match=* : IDs de matchs à régénérer uniquement} {--league=* : Codes de ligue à traiter} {--force : Force la régénération de toutes les prédictions sans vérification du cache}';
    protected $description = 'Génère les prédictions officielles des prochains matchs.';

    public function handle(PredictionClient $client, HashChainService $chain, OddsService $oddsService, FootballDataService $footballDataService, PredictionRevisionService $revisionService, PlayerAvailabilityContext $availabilityContext): int
    {
        $model = ModelVersion::firstOrCreate(
            ['version_name' => 'M3_MARKET_SPECIALISTS_v6'],
            ['family' => 'hybrid', 'algorithm' => 'Dixon-Coles + marché calibré', 'status' => 'champion']
        );

        $matchIds = array_values(array_unique(array_filter(array_map(
            static fn ($id): int => (int) $id,
            (array) $this->option('match')
        ))));

        // Les deux fournisseurs alimentent le même pipeline : une rencontre
        // découverte via API-Football doit être prédite comme les autres.
        $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league', 'oddsSnapshots.market', 'playerAvailabilities', 'officialPrediction.featureSnapshot'])
            ->when($matchIds !== [], fn ($query) => $query->whereIn('id', $matchIds))
            ->whereNotNull('external_id')
            // Football-Data.co.uk fournit aussi les rencontres à venir et leurs
            // cotes 1N2 non-closing : elles doivent être prédites comme les
            // autres, sans dépendre d'un autre fournisseur de calendrier.
            // Une affiche créée depuis The Odds API (coupes) est prédite comme
            // les autres, avec sa source réelle.
            ->whereIn('data_source', ['football-data.org', 'api-football', 'football-data-uk', 'openfootball-world', 'openligadb', 'thesportsdb', 'the-odds-api', 'espn'])
            ->when(($leagueCodes = array_values(array_filter((array) $this->option('league')))) !== [], fn ($query) => $query->whereHas('league', fn ($league) => $league->whereIn('code', $leagueCodes)))
            ->whereIn('status', ['SCHEDULED', 'TIMED'])
            ->where('match_date_utc', '>=', now()->utc())
            ->withExists('officialPrediction')
            ->orderBy('official_prediction_exists')
            ->orderBy('match_date_utc')
            ->limit(max(1, min(5000, (int) $this->option('limit'))))
            ->get();

        $marketId = Market::where('code', '1N2')->value('id');
        $generated = 0;
        $kept = 0;
        $familyStats = [];
        foreach ($matches as $match) {
            // Un pronostic déjà publié n'est régénéré que si les données qui
            // alimentent le moteur changent réellement (voir l'empreinte plus
            // bas) ou sur demande explicite (--force, --match).
            $publishedPrediction = $this->hasPublishedPrediction($match) ? $match->officialPrediction : null;

            try {
                // La qualité doit refléter la fraîcheur des cotes et des
                // données à l'instant de la prédiction, jamais une valeur figée.
                $quality = $footballDataService->refreshQualityScore($match->fresh());
                $latestOddsSet = $marketId
                    ? $oddsService->latestComplete1N2Set($match->oddsSnapshots, (int) $marketId)
                    : null;
                $marketProbabilities = null;
                if ($latestOddsSet) {
                    $marketProbabilities = $oddsService->proportionalProbabilities(
                        collect(['HOME', 'DRAW', 'AWAY'])
                            ->map(fn ($selection) => (float) $latestOddsSet[$selection]->decimal_odds)
                            ->all()
                    );
                }

                $absencePenalty = $availabilityContext->penalties($match, now()->utc());

                $restDays = function (int $teamId) use ($match): float {
                    $lastMatch = FootballMatch::where('status', 'FINISHED')
                        ->where('match_date_utc', '<', $match->match_date_utc)
                        ->where(function ($query) use ($teamId) {
                            $query->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
                        })
                        ->max('match_date_utc');
                    return $lastMatch ? max(0.0, Carbon::parse($lastMatch)->diffInHours($match->match_date_utc) / 24) : 7.0;
                };

                // Le schéma du service Python borne le repos à 60 jours : une
                // reprise après une longue pause (coup de Coupe, intersaison)
                // est plafonnée au lieu de faire échouer la prédiction (422).
                $homeRestDays = min(60.0, $restDays($match->home_team_id));
                $awayRestDays = min(60.0, $restDays($match->away_team_id));

                $recentForm = FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name'])
                    ->where('status', 'FINISHED')
                    ->where('match_date_utc', '<', $match->match_date_utc)
                    ->where(function ($query) use ($match) {
                        $query->where('home_team_id', $match->home_team_id)
                            ->orWhere('away_team_id', $match->home_team_id)
                            ->orWhere('home_team_id', $match->away_team_id)
                            ->orWhere('away_team_id', $match->away_team_id);
                    })
                    ->orderByDesc('match_date_utc')
                    ->take(10)
                    ->get()
                    ->map(fn (FootballMatch $recent): array => [
                        'date_utc' => $recent->match_date_utc?->toIso8601String(),
                        'home_team' => $recent->homeTeam?->name,
                        'away_team' => $recent->awayTeam?->name,
                        'score' => [$recent->home_score, $recent->away_score],
                    ])->values()->all();

                $leagueBaselines ??= [];
                $leagueId = (int) $match->league_id;
                if (! array_key_exists($leagueId, $leagueBaselines)) {
                    $leagueBaselines[$leagueId] = FootballMatch::query()
                        ->where('league_id', $leagueId)
                        ->where('status', 'FINISHED')
                        ->whereNotNull('home_score')
                        ->whereNotNull('away_score')
                        ->avg(DB::raw('home_score + away_score'));
                }
                $leagueName = strtolower((string) ($match->league?->name ?? ''));
                $leagueCode = strtoupper((string) ($match->league?->code ?? ''));
                $isInternational = in_array($leagueCode, ['WC', 'EC', 'CLI', 'NL', 'UNL', 'AFCON', 'CAN', 'INT', 'FIFA'], true)
                    || str_contains($leagueName, 'nation')
                    || str_contains($leagueName, 'friendly')
                    || str_contains($leagueName, 'amical')
                    || str_contains($leagueName, 'qualif')
                    || str_contains($leagueName, 'coupe d\'afrique')
                    || str_contains($leagueName, 'africa cup');

                $standings = $this->standingsContext($match);

                $modelPayload = [
                    'match_id' => (string) $match->id,
                    'home_team' => $match->homeTeam->name,
                    'away_team' => $match->awayTeam->name,
                    'is_neutral_ground' => (bool) $match->is_neutral_ground,
                    'quality_score' => (float) $quality['score'],
                    'market_probabilities' => $marketProbabilities,
                    'absence_penalty_home' => $absencePenalty['home'],
                    'absence_penalty_away' => $absencePenalty['away'],
                    'rest_days_home' => $homeRestDays,
                    'rest_days_away' => $awayRestDays,
                    'is_international' => $isInternational,
                    'home_rank' => $standings['home_rank'] ?? null,
                    'away_rank' => $standings['away_rank'] ?? null,
                    'league_size' => $standings['league_size'] ?? null,
                    'standings' => $standings['standings'] ?? null,
                    'competition_goals_per_match' => is_numeric($leagueBaselines[$leagueId] ?? null) && (float) $leagueBaselines[$leagueId] >= 0.4
                        ? round((float) $leagueBaselines[$leagueId], 3)
                        : null,
                    // Référence xG de la compétition ; le service se rabat sur
                    // la référence globale si elle est trop peu échantillonnée.
                    'competition' => $match->league?->code,
                    // Contexte réel des marchés étendus. Absent = famille non
                    // calculée ; aucune moyenne n'est inventée côté Python.
                    'period_share' => $this->periodContext($match),
                    // Un tableau PHP vide se sérialise en `[]`, que Pydantic
                    // refuse pour un champ dictionnaire : un match sans
                    // comptage doit envoyer un objet vide, pas une liste.
                    'counts' => (object) $this->countContext($match),
                    'players' => $this->playerContext($match),
                ];

                // Sélections plutôt qu'identifiants de marché : ces ids sont
                // propres au catalogue du fournisseur (15/18/21/…).
                $totalsMarketId = \App\Models\Market::where('code', 'totals')->value('id');
                $bttsMarketId = \App\Models\Market::where('code', 'btts')->value('id');
                $teamTotalsMarketId = \App\Models\Market::where('code', 'team_totals')->value('id');
                $doubleChanceMarketId = \App\Models\Market::where('code', 'double_chance')->value('id');

                $totalsOdds = $match->oddsSnapshots
                    ->whereIn('selection', ['OVER', 'UNDER'])
                    ->whereNotNull('line')
                    ->when($totalsMarketId !== null, fn ($collection) => $collection->where('market_id', $totalsMarketId))
                    ->groupBy(fn ($o) => (string) (float) $o->line)
                    ->map(fn ($group) => [
                        'over' => (float) ($group->firstWhere('selection', 'OVER')?->decimal_odds ?? null),
                        'under' => (float) ($group->firstWhere('selection', 'UNDER')?->decimal_odds ?? null),
                    ])->all();

                $bttsOdds = $match->oddsSnapshots
                    ->where('selection', 'YES')
                    ->when($bttsMarketId !== null, fn ($collection) => $collection->where('market_id', $bttsMarketId))
                    ->mapWithKeys(fn ($o) => [strtolower($o->selection) => (float) $o->decimal_odds])
                    ->all();

                $teamTotalsOdds = $match->oddsSnapshots
                    ->whereNotNull('line')
                    ->when($teamTotalsMarketId !== null, fn ($collection) => $collection->where('market_id', $teamTotalsMarketId))
                    ->mapWithKeys(fn ($o) => [strtolower((string) $o->selection).'@'.(float) $o->line => (float) $o->decimal_odds])
                    ->all();

                $doubleChanceOdds = $match->oddsSnapshots
                    ->whereIn('selection', ['1X', 'X2', '12'])
                    ->when($doubleChanceMarketId !== null, fn ($collection) => $collection->where('market_id', $doubleChanceMarketId))
                    ->mapWithKeys(fn ($o) => [(string) $o->selection => (float) $o->decimal_odds])
                    ->all();

                $handicapOdds = $match->oddsSnapshots
                    ->filter(fn ($odd) => ($odd->market?->code) === 'asian_handicap')
                    ->map(fn ($odd) => [
                        'selection' => (string) $odd->selection,
                        'line' => (float) $odd->line,
                        'odds' => (float) $odd->decimal_odds,
                    ])->values()->all();

                // Marchés de mi-temps : une cote n'est lue que dans son propre
                // marché, jamais dans les sélections HOME/DRAW/AWAY du 1N2.
                $halfTimeResultMarketId = \App\Models\Market::where('code', 'half_time_result')->value('id');
                $halfTimeTotalsMarketId = \App\Models\Market::where('code', 'half_time_totals')->value('id');

                $halfTimeResultOdds = $halfTimeResultMarketId === null ? [] : $match->oddsSnapshots
                    ->where('market_id', $halfTimeResultMarketId)
                    ->whereIn('selection', ['HOME', 'DRAW', 'AWAY'])
                    ->mapWithKeys(fn ($o) => [strtolower((string) $o->selection) => (float) $o->decimal_odds])
                    ->all();

                $halfTimeTotalsOdds = $halfTimeTotalsMarketId === null ? [] : $match->oddsSnapshots
                    ->where('market_id', $halfTimeTotalsMarketId)
                    ->whereIn('selection', ['OVER', 'UNDER'])
                    ->whereNotNull('line')
                    ->groupBy(fn ($o) => (string) (float) $o->line)
                    ->map(fn ($group) => [
                        'over' => (float) ($group->firstWhere('selection', 'OVER')?->decimal_odds ?? null),
                        'under' => (float) ($group->firstWhere('selection', 'UNDER')?->decimal_odds ?? null),
                    ])->all();

                $oddsContext = [
                    'match_id' => (string) $match->id,
                    'home_team' => $match->homeTeam->name,
                    'away_team' => $match->awayTeam->name,
                    'handicap' => $handicapOdds,
                    '1N2' => $latestOddsSet ? [
                        'home' => (float) ($latestOddsSet['HOME']->decimal_odds ?? 0),
                        'draw' => (float) ($latestOddsSet['DRAW']->decimal_odds ?? 0),
                        'away' => (float) ($latestOddsSet['AWAY']->decimal_odds ?? 0),
                    ] : null,
                    'totals' => $totalsOdds,
                    'btts' => $bttsOdds,
                    'team_totals' => $teamTotalsOdds,
                    'double_chance' => $doubleChanceOdds,
                    'half_time_result' => $halfTimeResultOdds,
                    'half_time_totals' => $halfTimeTotalsOdds,
                ];

                // Empreinte des données réellement envoyées au moteur. La
                // fraîcheur (quality_score, heures écoulées) n'en fait pas
                // partie : seule une donnée nouvelle justifie de remplacer un
                // pronostic déjà publié, pas le simple passage du temps.
                $fingerprintInput = $modelPayload;
                unset($fingerprintInput['quality_score']);
                $fingerprintInput['odds_context'] = $oddsContext;
                $fingerprintInput['kickoff_utc'] = $match->match_date_utc?->toIso8601String();
                $fingerprintInput['is_neutral_ground'] = (bool) $match->is_neutral_ground;
                $dataFingerprint = hash('sha256', json_encode($fingerprintInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

                $explicitRegeneration = $matchIds !== [] || (bool) $this->option('force');
                $lastTrace = $publishedPrediction
                    ? PredictionRegeneration::query()->where('match_id', $match->id)->orderByDesc('id')->first()
                    : null;
                $previousFingerprint = $lastTrace?->fingerprint;

                if ($publishedPrediction && ! $explicitRegeneration) {
                    if ($previousFingerprint === null) {
                        // Publication antérieure à la trace : on enregistre la
                        // référence sans régénérer, pour ne pas tout réécrire.
                        PredictionRegeneration::create([
                            'match_id' => $match->id,
                            'previous_prediction_id' => $publishedPrediction->id,
                            'new_prediction_id' => $publishedPrediction->id,
                            'previous_fingerprint' => null,
                            'fingerprint' => $dataFingerprint,
                            'reason' => PredictionRegeneration::REASON_BASELINE,
                            'changed_fields' => [],
                            'input_json' => $fingerprintInput,
                        ]);
                        $kept++;
                        continue;
                    }
                    if ($previousFingerprint === $dataFingerprint) {
                        $kept++;
                        continue;
                    }
                }

                $result = $this->stripRetiredMarkets($client->predict($modelPayload));

                $probabilities = $result['probabilities'] ?? null;
                $review =                 $revisionService->review($result, [
                    'match_id' => (string) $match->id,
                    'home_team' => $match->homeTeam->name,
                    'away_team' => $match->awayTeam->name,
                    'quality_score' => (float) $quality['score'],
                    'quality_breakdown' => $quality['breakdown'] ?? [],
                    'market_probabilities' => $marketProbabilities,
                    'absence_penalty' => $absencePenalty,
                    'rest_days' => ['home' => $homeRestDays, 'away' => $awayRestDays],
                    'missing_data' => $quality['missing'] ?? [],
                    'recent_form' => $recentForm,
                    'odds_context' => $oddsContext,
                    'odds_snapshot' => $latestOddsSet ? $latestOddsSet->map(fn ($odd) => [
                        'selection' => $odd->selection,
                        'decimal_odds' => (float) $odd->decimal_odds,
                        'source' => $odd->source,
                        'snapshot_time_utc' => $odd->snapshot_time_utc?->toIso8601String(),
                    ])->values()->all() : [],
                    'initial_candidate' => null,
                    'candidates' => $revisionService->candidatesFromResult($result, $oddsContext),
                ]);
                $review['initial_candidate'] = $review['initial_candidate'] ?? $review['final_candidate'];
                $snapshotVariables = [
                    'as_of_utc' => now()->utc()->toIso8601String(),
                    'quality' => $quality,
                    'market_probabilities' => $marketProbabilities,
                    // Cotes exactes ayant alimenté ces probabilités. Garder
                    // leur horodatage source permet au test prospectif de
                    // prouver qu'elles étaient connues avant le coup d'envoi.
                    'odds_snapshot' => $latestOddsSet
                        ? $latestOddsSet->map(fn ($odd) => [
                            'selection' => (string) $odd->selection,
                            'decimal_odds' => (float) $odd->decimal_odds,
                            'source' => (string) $odd->source,
                            'bookmaker_id' => (int) $odd->bookmaker_id,
                            'snapshot_time_utc' => $odd->snapshot_time_utc?->toIso8601String(),
                        ])->values()->all()
                        : [],
                    'model_probabilities' => is_array($probabilities) ? [
                        'home' => $probabilities['home']['p'],
                        'draw' => $probabilities['draw']['p'],
                        'away' => $probabilities['away']['p'],
                    ] : null,
                    'expected_goals' => $result['expected_goals'] ?? [],
                    'absence_penalty' => $absencePenalty,
                    'rest_days' => ['home' => $homeRestDays, 'away' => $awayRestDays],
                    'recent_form' => $recentForm,
                    'warnings' => $result['warnings'] ?? [],
                    'revision_policy' => PredictionRevisionService::POLICY_VERSION,
                ];
                $fingerprintVariables = $snapshotVariables;
                unset($fingerprintVariables['as_of_utc']);
                $snapshotHash = hash('sha256', json_encode($fingerprintVariables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                if (! $this->option('force') && $match->officialPrediction?->featureSnapshot?->snapshot_hash === $snapshotHash) {
                    continue;
                }

                $latestPredictionId = $match->officialPrediction?->id;
                $orderedProbabilities = collect($snapshotVariables['model_probabilities'] ?? [])->sortDesc()->values();
                $probabilityMargin = (float) $orderedProbabilities->get(0, 0) - (float) $orderedProbabilities->get(1, 0);
                if (! is_array($probabilities) || ! isset($probabilities['home']['p'], $probabilities['draw']['p'], $probabilities['away']['p'])) {
                    $match->forceFill([
                        'analysis_status' => 'LIMITED_DATA',
                        'analysis_source' => $review['provider'] ?? 'python_unavailable',
                        'analysis_reason' => $review['reasoning'] ?? 'Le modèle Python ne peut pas calculer ce match.',
                        'analysis_missing_json' => array_values(array_unique(array_merge($quality['missing'] ?? [], $review['missing_data'] ?? [], $result['warnings'] ?? []))),
                        'analysis_updated_at' => now()->utc(),
                    ])->saveQuietly();
                    continue;
                }

                $prediction = DB::transaction(function () use ($match, $model, $result, $review, $chain, $quality, $marketProbabilities, $snapshotVariables, $snapshotHash, $latestPredictionId, $probabilityMargin, $revisionService) {
                    $probabilities = $result['probabilities'];
                    $initialPrediction = Prediction::create([
                        'match_id' => $match->id,
                        'model_version_id' => $model->id,
                        'calibration_version' => $result['model']['calibration_version'] ?? null,
                        'is_official' => false,
                        'prediction_stage' => 'initial',
                        'prediction_origin' => 'PYTHON_ESTIMATE',
                        'source_model' => $result['model']['version'] ?? 'python',
                        'missing_data_json' => $quality['missing'] ?? [],
                        'uncertainty_tier' => $result['confidence_tier'] ?? 'low',
                        'freeze_time_utc' => now()->utc(),
                        'supersedes_id' => $latestPredictionId,
                        'content_hash' => str_repeat('0', 64),
                        'home_lambda' => $result['expected_goals']['home'],
                        'away_lambda' => $result['expected_goals']['away'],
                        'truncated_residual_mass' => $result['matrix']['truncated_mass'] ?? 0,
                        'prob_home' => $probabilities['home']['p'],
                        'prob_draw' => $probabilities['draw']['p'],
                        'prob_away' => $probabilities['away']['p'],
                        'intervals_json' => [
                            'ci80' => ['home' => $probabilities['home']['ci80'], 'draw' => $probabilities['draw']['ci80'], 'away' => $probabilities['away']['ci80']],
                            'ci95' => ['home' => $probabilities['home']['ci95'], 'draw' => $probabilities['draw']['ci95'], 'away' => $probabilities['away']['ci95']],
                            'method' => $result['uncertainty_method'] ?? 'unavailable',
                            'valid_replicates' => (int) ($result['uncertainty_replicates'] ?? 0),
                        ],
                        'derived_markets_json' => array_merge($result['markets'] ?? [], [
                            'market_categories' => $result['market_categories'] ?? [],
                            'market_predictions' => $result['market_predictions'] ?? [],
                            'market_coverage' => $result['market_coverage'] ?? [],
                            'combinations' => $result['combinations'] ?? [],
                            'period_profile' => $result['period_profile'] ?? null,
                        ]),
                        'top_scores_json' => $result['top_scores'] ?? [],
                        'quality_score' => $result['quality']['score'] ?? 0,
                        'quality_tier' => $result['quality']['tier'] ?? 'insufficient',
                        'confidence_tier' => $result['confidence_tier'] ?? 'low',
                        'is_abstained' => (bool) ($result['abstain'] ?? true),
                        'warnings_json' => $result['warnings'] ?? [],
                        'market_metrics_json' => [
                            'market_probabilities' => $marketProbabilities,
                            'model_probabilities' => $snapshotVariables['model_probabilities'],
                            'max_probability' => max($snapshotVariables['model_probabilities']),
                            'probability_margin' => $probabilityMargin,
                        ],
                        'execution_time_ms' => $result['duration_ms'] ?? null,
                    ]);
                    FeatureSnapshot::create([
                        'prediction_id' => $initialPrediction->id,
                        'as_of' => now()->utc(),
                        'variables' => $snapshotVariables,
                        'snapshot_hash' => $snapshotHash,
                        'missing_indicators' => $quality['missing'] ?? [],
                    ]);
                    $pythonCandidate = $review['python_candidate'] ?? $review['initial_candidate'] ?? null;
                    $alternative = $review['alternative'] ?? null;
                    // Publication = sélection principale Python, jamais
                    // l'alternative de la revue (même lorsque la revue valide).
                    $finalCandidate = $revisionService->publishedCandidate($review);
                    $decision = $review['review_status'] ?? PredictionRevisionService::STATUS_FAILED;
                    $finalOrigin = 'PYTHON_ESTIMATE';
                    $finalIsAbstained = ! is_array($finalCandidate);
                    $storedReview = $revisionService->storedReview($review);
                    // Une seule prédiction officielle par rencontre : les
                    // précédentes restent en base comme historique, mais sont
                    // démises avant l'enregistrement de la nouvelle.
                    Prediction::where('match_id', $match->id)
                        ->where('is_official', true)
                        ->update(['is_official' => false]);

                    $finalPrediction = $initialPrediction->replicate();
                    $finalPrediction->fill([
                        'is_official' => true,
                        'prediction_stage' => 'final',
                        'prediction_origin' => $finalOrigin,
                        'source_model' => $result['model']['version'] ?? 'python',
                        'ai_estimate_json' => is_array($alternative) ? $alternative : null,
                        'missing_data_json' => array_values(array_unique(array_merge($quality['missing'] ?? [], $review['missing_data'] ?? []))),
                        'uncertainty_tier' => $review['confidence_in_revision'] ?? ($result['confidence_tier'] ?? 'low'),
                        'supersedes_id' => $initialPrediction->id,
                        'content_hash' => str_repeat('0', 64),
                        'prev_hash' => null,
                        'published_market' => $finalCandidate['market'] ?? null,
                        'published_selection' => $finalCandidate['selection'] ?? null,
                        'published_line' => $finalCandidate['line'] ?? null,
                        'published_probability' => $finalCandidate['probability'] ?? null,
                        'review_decision' => $decision,
                        'review_confidence' => $review['confidence_in_revision'] ?? 'low',
                        'reviewed_at_utc' => now()->utc(),
                        'is_abstained' => $finalIsAbstained,
                        'warnings_json' => array_values(array_unique(array_merge($result['warnings'] ?? [], ['revision_'.$decision]))),
                        'market_metrics_json' => array_merge($initialPrediction->market_metrics_json ?? [], [
                            'revision' => ['decision' => $decision, 'provider' => $review['provider'] ?? 'local_revision_rules'],
                            'review' => $storedReview,
                            'published_odds' => isset($finalCandidate['odds']) ? (float) $finalCandidate['odds'] : null,
                            // Sans provenance bookmaker, le prix ne doit jamais
                            // être présenté comme une cote de marché.
                            'published_odds_source' => ($finalCandidate['odds_source'] ?? null) === 'bookmaker' ? 'bookmaker' : null,
                            // Traçabilité du mode données limitées, sans nouvelle migration.
                            'limited_data' => [
                                'mode' => (bool) ($result['limited_data_mode'] ?? false),
                                'abstain_reason' => $result['abstain_reason'] ?? null,
                                'quality_tier' => $result['quality']['tier'] ?? null,
                            ],
                        ]),
                    ]);
                    $finalPrediction->save();
                    FeatureSnapshot::create([
                        'prediction_id' => $finalPrediction->id,
                        'as_of' => now()->utc(),
                        'variables' => array_merge($snapshotVariables, ['revision' => $review]),
                        'snapshot_hash' => $snapshotHash,
                        'missing_indicators' => $quality['missing'] ?? [],
                    ]);
                    $chain->chainPrediction($initialPrediction);
                    $chain->chainPrediction($finalPrediction);
                    // Snapshot immuable du pronostic réellement publié : la
                    // probabilité annoncée reste consultable même après une
                    // nouvelle génération.
                    app(\App\Services\Prediction\PredictionHistoryService::class)
                        ->recordPrediction($match, $finalPrediction);
                    PredictionRevision::create([
                        'initial_prediction_id' => $initialPrediction->id,
                        'final_prediction_id' => $finalPrediction->id,
                        'decision' => $decision,
                        'provider' => $review['provider'] ?? 'local_revision_rules',
                        'ai_model' => $review['model'] ?? PredictionRevisionService::POLICY_VERSION,
                        'initial_candidate' => $review['initial_candidate'] ?? null,
                        'ai_recommendation' => $alternative,
                        'recalculated_candidate' => ($alternative['origin'] ?? null) === 'PYTHON' ? $alternative : null,
                        'final_candidate' => $finalCandidate,
                        'reasoning' => $review['reasoning'] ?? null,
                        'supporting_factors' => $review['supporting_factors'] ?? [],
                        'risk_factors' => $review['risk_factors'] ?? [],
                        'validation' => [
                            'accepted' => $decision === PredictionRevisionService::STATUS_VALIDATED,
                            'review_status' => $decision,
                            'python_preserved' => is_array($pythonCandidate),
                            'alternative_origin' => $alternative['origin'] ?? null,
                            'published_selection' => $storedReview['published_selection'] ?? null,
                            'policy' => PredictionRevisionService::POLICY_VERSION,
                        ],
                        'reviewed_at_utc' => now()->utc(),
                    ]);
                    return $finalPrediction;
                });
                $reviewStatus = $review['review_status'] ?? PredictionRevisionService::STATUS_FAILED;
                $analysisStatus = $prediction->is_abstained
                    ? 'LIMITED_DATA'
                    : ($reviewStatus === PredictionRevisionService::STATUS_VALIDATED
                        ? 'HYBRID_READY'
                        : 'PYTHON_READY');
                $match->forceFill([
                    'analysis_status' => $analysisStatus,
                    'analysis_source' => $prediction->prediction_origin,
                    'analysis_reason' => $review['reasoning'] ?? null,
                    'analysis_missing_json' => $prediction->missing_data_json ?? [],
                    'analysis_updated_at' => now()->utc(),
                ])->saveQuietly();
                if ($publishedPrediction) {
                    $reason = $matchIds !== []
                        ? PredictionRegeneration::REASON_MATCH_REQUESTED
                        : ($this->option('force') ? PredictionRegeneration::REASON_FORCED : PredictionRegeneration::REASON_DATA_CHANGED);
                    PredictionRegeneration::create([
                        'match_id' => $match->id,
                        'previous_prediction_id' => $publishedPrediction->id,
                        'new_prediction_id' => $prediction->id,
                        'previous_fingerprint' => $previousFingerprint,
                        'fingerprint' => $dataFingerprint,
                        'reason' => $reason,
                        'changed_fields' => $this->changedFingerprintFields($lastTrace?->input_json ?? [], $fingerprintInput),
                        'input_json' => $fingerprintInput,
                    ]);
                }
                $generated++;
                $fam = $prediction->published_market
                    ? $revisionService->marketFamily((string) $prediction->published_market, (string) $prediction->published_selection)
                    : 'unknown';
                $familyStats[$fam] = ($familyStats[$fam] ?? 0) + 1;
                $this->line("✓ {$match->homeTeam->short_name} – {$match->awayTeam->short_name} [{$fam}] ({$prediction->confidence_tier})");
            } catch (Throwable $e) {
                \Illuminate\Support\Facades\Log::error('oracle:generate-predictions failed', [
                    'match_id' => $match->id,
                    'exception' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
                $match->forceFill([
                    'analysis_status' => 'NO_ANALYSIS',
                    'analysis_source' => 'system_error',
                    'analysis_reason' => 'Analyse indisponible temporairement : '.$e->getMessage(),
                    'analysis_missing_json' => ['analysis_exception'],
                    'analysis_updated_at' => now()->utc(),
                ])->saveQuietly();
                $this->warn("Échec match #{$match->id} : {$e->getMessage()}");
            }
        }

        $this->info("{$generated} prédiction(s) officielle(s) générée(s).");
        if ($kept > 0) {
            $this->line("{$kept} pronostic(s) publié(s) conservé(s) sans changement.");
        }
        if ($familyStats !== []) {
            $this->line("Répartition par famille de marché :");
            foreach ($familyStats as $fam => $count) {
                $this->line("  - {$fam} : {$count}");
            }
        }
        return self::SUCCESS;
    }

    /**
     * Vrai quand la rencontre porte déjà un pronostic publié (sélection
     * choisie et non en abstention). Un pronostic abstentionniste reste
     * régénérable quand de nouvelles données arrivent.
     */
    private function hasPublishedPrediction(FootballMatch $match): bool
    {
        $official = $match->officialPrediction;

        return $official !== null
            && ! $official->is_abstained
            && $official->published_market !== null;
    }

    /**
     * Champs de l'empreinte dont la valeur a changé entre deux générations.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<int, string>
     */
    private function changedFingerprintFields(array $before, array $after): array
    {
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        $changed = [];
        foreach ($keys as $key) {
            $left = json_encode($before[$key] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $right = json_encode($after[$key] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($left !== $right) {
                $changed[] = (string) $key;
            }
        }
        sort($changed);

        return $changed;
    }

    /**
     * Retire les marchés de tirs et de fautes du résultat Python avant la
     * revue, le stockage et la publication : ils ne font plus partie du
     * catalogue de pronostics.
     */
    /**
     * Classement courant du championnat et features associées, calculés
     * uniquement sur les matchs terminés avant la rencontre : position, points
     * par match, différence de buts par match, écart de points avec
     * l'adversaire et table domicile/extérieur. Le cache est borné à la date
     * du match pour ne jamais réutiliser un classement plus tardif.
     *
     * @return array{home_rank:int,away_rank:int,league_size:int,standings:array<string,mixed>}|null
     */
    private function standingsContext(FootballMatch $match): ?array
    {
        if (! $match->league_id || ! $match->season_id) {
            return null;
        }

        $key = $match->league_id.':'.$match->season_id.':'.$match->match_date_utc->toDateTimeString();
        if (! array_key_exists($key, $this->standingsCache)) {
            $rows = DB::table('matches')
                ->where('league_id', $match->league_id)
                ->where('season_id', $match->season_id)
                ->where('status', 'FINISHED')
                ->whereNotNull('home_score')
                ->whereNotNull('away_score')
                ->where('match_date_utc', '<', $match->match_date_utc)
                ->get(['home_team_id', 'away_team_id', 'home_score', 'away_score']);

            $empty = ['played' => 0, 'points' => 0, 'gf' => 0, 'ga' => 0,
                'home_played' => 0, 'home_points' => 0, 'away_played' => 0, 'away_points' => 0];
            $table = [];
            foreach ($rows as $row) {
                $home = (int) $row->home_team_id;
                $away = (int) $row->away_team_id;
                $homeGoals = (int) $row->home_score;
                $awayGoals = (int) $row->away_score;
                $table[$home] ??= $empty;
                $table[$away] ??= $empty;
                $table[$home]['played']++;
                $table[$away]['played']++;
                $table[$home]['gf'] += $homeGoals;
                $table[$away]['gf'] += $awayGoals;
                $table[$home]['ga'] += $awayGoals;
                $table[$away]['ga'] += $homeGoals;
                $table[$home]['home_played']++;
                $table[$away]['away_played']++;
                if ($homeGoals > $awayGoals) {
                    $homePoints = 3;
                    $awayPoints = 0;
                } elseif ($homeGoals < $awayGoals) {
                    $homePoints = 0;
                    $awayPoints = 3;
                } else {
                    $homePoints = 1;
                    $awayPoints = 1;
                }
                $table[$home]['points'] += $homePoints;
                $table[$home]['home_points'] += $homePoints;
                $table[$away]['points'] += $awayPoints;
                $table[$away]['away_points'] += $awayPoints;
            }

            uasort($table, fn (array $a, array $b): int => [
                $b['points'], $b['gf'] - $b['ga'], $b['gf'],
            ] <=> [$a['points'], $a['gf'] - $a['ga'], $a['gf']]);
            $this->standingsCache[$key] = $table;
        }

        $table = $this->standingsCache[$key];
        $homeTeam = (int) $match->home_team_id;
        $awayTeam = (int) $match->away_team_id;
        $size = count($table);
        $ranks = [];
        $rank = 1;
        foreach (array_keys($table) as $teamId) {
            $ranks[$teamId] = $rank++;
        }
        $homeRank = $ranks[$homeTeam] ?? null;
        $awayRank = $ranks[$awayTeam] ?? null;
        // Un championnat compte moins de 30 clubs. Au-delà (coupe nationale
        // avec des centaines de clubs), le « classement » n'a pas de sens et
        // dépassait la borne du schéma Python (422).
        if ($homeRank === null || $awayRank === null || $size < 2 || $size > 30 || $homeRank > 30 || $awayRank > 30) {
            return null;
        }

        $home = $table[$homeTeam];
        $away = $table[$awayTeam];
        // Moins de 3 rencontres : le classement ne décrit pas encore l'équipe.
        if ($home['played'] < 3 || $away['played'] < 3 || $home['home_played'] < 1 || $away['away_played'] < 1) {
            return null;
        }

        $standings = [
            'home_position' => $homeRank,
            'away_position' => $awayRank,
            'league_size' => $size,
            'home_points_per_match' => round($home['points'] / $home['played'], 4),
            'away_points_per_match' => round($away['points'] / $away['played'], 4),
            'home_goal_diff_per_match' => round(($home['gf'] - $home['ga']) / $home['played'], 4),
            'away_goal_diff_per_match' => round(($away['gf'] - $away['ga']) / $away['played'], 4),
            'points_gap' => $home['points'] - $away['points'],
            'min_played' => min($home['played'], $away['played']),
            'home_home_points_per_match' => round($home['home_points'] / $home['home_played'], 4),
            'away_away_points_per_match' => round($away['away_points'] / $away['away_played'], 4),
        ];

        return [
            'home_rank' => $homeRank,
            'away_rank' => $awayRank,
            'league_size' => $size,
            'standings' => $standings,
        ];
    }

    private function stripRetiredMarkets(array $result): array
    {
        $retired = static fn ($market, $family = null): bool => MarketNormalizationService::isRetiredMarket(
            is_string($market) ? $market : null,
            is_string($family) ? $family : null
        );

        foreach (array_keys((array) ($result['markets'] ?? [])) as $key) {
            if ($retired($key)) {
                unset($result['markets'][$key]);
            }
        }
        if (isset($result['markets']['btts']) && is_array($result['markets']['btts'])) {
            unset($result['markets']['btts']['no']);
        }

        foreach (($result['market_categories'] ?? []) as $risk => $items) {
            if (! is_array($items)) {
                continue;
            }
            $result['market_categories'][$risk] = array_values(array_filter(
                $items,
                fn ($item): bool => ! is_array($item)
                    || (! $retired($item['market_id'] ?? null, $item['family'] ?? null)
                        && ! (strtolower((string) ($item['market_id'] ?? '')) === 'btts'
                            && strtolower((string) ($item['selection'] ?? '')) === 'no'))
            ));
        }

        if (is_array($result['market_predictions'] ?? null)) {
            $result['market_predictions'] = array_values(array_filter(
                $result['market_predictions'],
                fn ($item): bool => ! is_array($item)
                    || (! $retired($item['market_id'] ?? null, $item['family'] ?? null)
                        && ! (strtolower((string) ($item['market_id'] ?? '')) === 'btts'
                            && strtolower((string) ($item['selection'] ?? '')) === 'no'))
            ));
        }

        foreach (array_keys((array) ($result['market_coverage'] ?? [])) as $key) {
            if ($retired($key)) {
                unset($result['market_coverage'][$key]);
            }
        }

        return $result;
    }

    /**
     * Part réelle des buts inscrits avant la pause dans la compétition.
     * Retourne null sous 5 rencontres avec score de mi-temps : la famille
     * « périodes » n'est alors pas publiée.
     */
    private function periodContext(FootballMatch $match): ?array
    {
        $rows = FootballMatch::query()
            ->where('league_id', $match->league_id)
            ->where('status', 'FINISHED')
            ->whereNotNull('ht_home_score')
            ->whereNotNull('ht_away_score')
            ->where('match_date_utc', '<', $match->match_date_utc)
            ->orderByDesc('match_date_utc')
            ->limit(200)
            ->get(['ht_home_score', 'ht_away_score', 'home_score', 'away_score']);

        if ($rows->count() < 5) {
            return null;
        }

        $firstHalf = 0;
        $fullTime = 0;
        foreach ($rows as $row) {
            $firstHalf += (int) $row->ht_home_score + (int) $row->ht_away_score;
            $fullTime += (int) $row->home_score + (int) $row->away_score;
        }
        if ($fullTime <= 0) {
            return null;
        }

        return [
            'first_half_share' => round(min(0.62, max(0.30, $firstHalf / $fullTime)), 4),
            'sample_size' => $rows->count(),
            'first_half_goals' => $firstHalf,
            'full_time_goals' => $fullTime,
            'source' => 'observed_first_half_scores',
        ];
    }

    /**
     * Moyennes et variances réelles des comptages par équipe (30 derniers
     * matchs). Une colonne sans au moins 3 valeurs n'est pas transmise.
     */
    private function countContext(FootballMatch $match): array
    {
        // Colonnes réellement présentes dans team_match_stats. Les lignes où
        // elles sont NULL (source sans l'information) ne comptent pas : aucune
        // valeur absente n'est convertie en zéro.
        $columns = array_values(array_filter(
            ['corners', 'yellow_cards', 'red_cards', 'shots', 'shots_on_target', 'fouls', 'offsides'],
            fn (string $column): bool => $this->statColumnExists($column)
        ));
        $rows = DB::table('team_match_stats as s')
            ->join('matches as m', 'm.id', '=', 's.match_id')
            ->whereIn('s.team_id', [$match->home_team_id, $match->away_team_id])
            ->where('m.status', 'FINISHED')
            ->where('m.match_date_utc', '<', $match->match_date_utc)
            ->orderByDesc('m.match_date_utc')
            ->limit(400)
            ->get(array_merge(['s.team_id'], array_map(fn (string $column) => 's.'.$column, $columns)));

        $context = [];
        foreach (['home' => $match->home_team_id, 'away' => $match->away_team_id] as $side => $teamId) {
            $teamRows = $rows->where('team_id', $teamId)->take(30);
            foreach ($columns as $column) {
                $values = $teamRows->pluck($column)
                    ->filter(fn ($value) => $value !== null && is_numeric($value))
                    ->map(fn ($value) => (float) $value)
                    ->values();
                if ($values->count() < 3) {
                    continue;
                }
                $mean = (float) $values->avg();
                $variance = $values->count() > 1
                    ? (float) $values->map(fn (float $value) => ($value - $mean) ** 2)->sum() / ($values->count() - 1)
                    : $mean;
                $context[$column][$side] = [
                    'mean' => round(max(0.2, $mean), 3),
                    'variance' => round(max($variance, $mean + 0.01), 3),
                    'sample_size' => $values->count(),
                ];
            }

            // Total cartons = jaunes + rouges, uniquement sur les lignes où
            // les deux valeurs sont réellement présentes.
            $cards = $teamRows
                ->filter(fn ($row) => $row->yellow_cards !== null && $row->red_cards !== null)
                ->map(fn ($row) => (float) $row->yellow_cards + (float) $row->red_cards)
                ->values();
            if ($cards->count() >= 3) {
                $mean = (float) $cards->avg();
                $variance = $cards->count() > 1
                    ? (float) $cards->map(fn (float $value) => ($value - $mean) ** 2)->sum() / ($cards->count() - 1)
                    : $mean;
                $context['cards'][$side] = [
                    'mean' => round(max(0.2, $mean), 3),
                    'variance' => round(max($variance, $mean + 0.01), 3),
                    'sample_size' => $cards->count(),
                ];
            }
        }

        return $context;
    }

    /**
     * Vérifie une seule fois par processus qu'une colonne statistique existe.
     * Une base antérieure à la migration `offsides` continue de fonctionner
     * sans publier de marchés hors-jeu, au lieu de lever une erreur SQL.
     */
    private function statColumnExists(string $column): bool
    {
        static $cache = [];
        if (! array_key_exists($column, $cache)) {
            $cache[$column] = Schema::hasColumn('team_match_stats', $column);
        }

        return $cache[$column];
    }

    /**
     * Ancienneté maximale d'une apparition pour décrire la forme actuelle.
     * Sans cette borne, un joueur parti ou retraité depuis des années reste
     * proposé indéfiniment : c'est ainsi que Rooney (dernière ligne le
     * 17 mai 2016) apparaissait encore sur un match de novembre 2026.
     */
    private const PLAYER_HISTORY_DAYS = 365;

    /**
     * Dernière apparition exigée pour considérer le joueur encore actif :
     * au-delà, il a quitté le club ou n'est plus sélectionnable. La valeur
     * couvre une trêve estivale longue (Coupe du monde comprise) sans
     * écarter tout l'effectif au premier match de la saison suivante.
     */
    private const PLAYER_ACTIVE_DAYS = 120;

    /**
     * Historique individuel réel (compositions, titularisations, minutes,
     * buts, tirs, cartons) sur les 20 dernières rencontres de chaque équipe,
     * limité aux apparitions des 365 derniers jours.
     *
     * Un joueur n'est transmis qu'à partir de 5 matchs avec un temps de jeu
     * connu ; les taux sont calculés par 90 minutes réellement jouées. La
     * titularisation n'est marquée confirmée que si une composition officielle
     * existe pour cette rencontre. Un joueur sans apparition récente n'est
     * pas transmis : le moteur ne publie jamais de marché sur un historique
     * qui ne décrit plus l'effectif actuel.
     *
     * @return array<int, array<string, mixed>>
     */
    private function playerContext(FootballMatch $match): array
    {
        $historyStart = $match->match_date_utc->copy()->subDays(self::PLAYER_HISTORY_DAYS);
        $activeStart = $match->match_date_utc->copy()->subDays(self::PLAYER_ACTIVE_DAYS);

        $rows = DB::table('player_match_stats as p')
            ->join('matches as m', 'm.id', '=', 'p.match_id')
            ->whereIn('p.team_id', [$match->home_team_id, $match->away_team_id])
            ->where('m.status', 'FINISHED')
            ->where('m.match_date_utc', '<', $match->match_date_utc)
            ->where('m.match_date_utc', '>=', $historyStart)
            ->orderByDesc('m.match_date_utc')
            ->get([
                'p.match_id', 'p.team_id', 'p.provider', 'p.player_name', 'p.is_starter',
                'p.minutes_played', 'p.goals', 'p.assists', 'p.key_passes', 'p.shots',
                'p.shots_on_target', 'p.xg', 'p.yellow_cards', 'p.red_cards', 'm.match_date_utc',
            ]);

        if ($rows->isEmpty()) {
            return [];
        }

        $confirmed = $match->playerAvailabilities
            ->where('status', 'confirmed_starting')
            ->mapWithKeys(fn ($availability) => [
                strtolower(trim((string) $availability->player_name)).'|'.$availability->team_id => true,
            ]);

        $players = [];
        foreach (['home' => $match->home_team_id, 'away' => $match->away_team_id] as $side => $teamId) {
            $byPlayer = $rows->where('team_id', $teamId)->groupBy(
                fn ($row) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $row->player_name)))
            );

            foreach ($byPlayer as $playerRows) {
                // Un même joueur peut venir de 11footy et de StatsBomb pour le
                // même match. Garder une seule apparition, en préférant StatsBomb.
                $recent = $playerRows->groupBy('match_id')
                    ->map(fn ($sameMatch) => $sameMatch->sortByDesc(fn ($row) => $row->provider === 'statsbomb' ? 1 : 0)->first())
                    ->sortByDesc('match_date_utc')->values()->take(20);
                // La collection est triée par date décroissante : la première
                // ligne est la dernière apparition réelle du joueur.
                $lastSeen = Carbon::parse($recent->first()->match_date_utc);
                if ($lastSeen->lt($activeStart)) {
                    continue;
                }

                $played = $recent->filter(fn ($row) => $row->minutes_played !== null && (int) $row->minutes_played > 0);
                $sample = $played->count();
                if ($sample < 5) {
                    continue;
                }

                $minutes = (int) $played->sum('minutes_played');
                if ($minutes <= 0) {
                    continue;
                }

                $per90 = fn (float $total): float => round($total * 90 / $minutes, 3);
                $name = (string) $recent->first()->player_name;
                $starts = $played->filter(fn ($row) => (bool) $row->is_starter)->count();
                $withXg = $played->filter(fn ($row) => $row->xg !== null);
                $xgMinutes = (int) $withXg->sum('minutes_played');

                $players[] = [
                    'name' => $name,
                    'team' => $side,
                    'sample_size' => $sample,
                    'start_probability' => round($starts / $sample, 3),
                    'lineup_confirmed' => $confirmed->has(strtolower(trim($name)).'|'.$teamId),
                    'expected_minutes' => round($minutes / $sample, 1),
                    'goals_per90' => $per90((float) $played->sum('goals')),
                    'assists_per90' => $per90((float) $played->sum('assists')),
                    'key_passes_per90' => $per90((float) $played->sum('key_passes')),
                    'xg_per90' => $xgMinutes > 0 ? round((float) $withXg->sum('xg') * 90 / $xgMinutes, 3) : null,
                    'xg_sample_size' => $withXg->count(),
                    'shots_per90' => $per90((float) $played->sum('shots')),
                    'shots_on_target_per90' => $per90((float) $played->sum('shots_on_target')),
                    'cards_per90' => $per90((float) $played->sum('yellow_cards') + (float) $played->sum('red_cards')),
                ];
            }
        }

        usort($players, fn (array $a, array $b) => $b['sample_size'] <=> $a['sample_size']);

        return array_slice($players, 0, 40);
    }
}
