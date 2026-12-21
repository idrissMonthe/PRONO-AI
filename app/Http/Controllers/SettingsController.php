<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\AuditEvent;
use App\Models\PredictionHashChain;
use App\Services\FootballData\ApiFootballService;
use App\Services\FootballData\ScoreSourceStatusService;
use App\Services\Integrity\HashChainService;
use App\Services\Prediction\PredictionClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SettingsController extends Controller
{
    public function index(PredictionClient $predictionClient)
    {
        $settings = AppSetting::all()->pluck('value_json', 'key')->toArray();

        // La vérification complète coûte plusieurs secondes sur 34 000 blocs :
        // elle n'est plus lancée à chaque ouverture. La page affiche le dernier
        // résultat connu, et le bouton dédié lance le contrôle à la demande.
        $cachedIntegrity = Cache::get('ledger.integrity.result');
        $integrity = is_array($cachedIntegrity)
            ? $cachedIntegrity
            : [
                'status' => 'not_run',
                'total_blocks' => PredictionHashChain::count(),
                'message' => 'Aucune vérification lancée depuis la dernière purge du cache.',
                'broken_at_id' => null,
                'checked_at' => null,
            ];

        // System health checks (CDC 14.3 & 15.2)
        $aiServiceOnline = $predictionClient->checkHealth();
        $aiModelLoaded = (bool) ($predictionClient->modelReadiness()['model_loaded'] ?? false);
        $oddsApiFailure = AuditEvent::where('event_type', 'ODDS_API_FAILURE')
            ->latest('occurred_at_utc')
            ->first();
        $oddsApiAlert = $oddsApiFailure && $oddsApiFailure->occurred_at_utc->gt(now()->utc()->subHours(2));

        $apiFootballService = app(ApiFootballService::class);
        $apiFootballPause = $apiFootballService->pauseInfo();

        // Provider configs (presence only, no secret displayed per CDC 15.2)
        $providers = [
            'football_data_org' => [
                'name' => 'football-data.org',
                'configured' => !empty(config('services.football_data.api_key')),
                'status' => !empty(config('services.football_data.api_key')) ? 'Clé présente · connexion à tester' : 'Non configuré',
            ],
            'the_odds_api' => [
                'name' => 'The Odds API',
                'configured' => !empty(config('services.the_odds_api.api_key')),
                'status' => $oddsApiAlert
                    ? 'Alerte : dernière synchronisation en échec'
                    : (!empty(config('services.the_odds_api.api_key')) ? 'Actif · snapshots conservés' : 'Non configuré'),
            ],
            'bzzoiro' => [
                'name' => 'Bzzoiro (cotes optionnelles)',
                'configured' => !empty(config('services.bzzoiro.api_key')),
                'status' => !empty(config('services.bzzoiro.api_key'))
                    ? ((bool) config('services.bzzoiro.enabled', true) ? 'Actif · cotes consensus' : 'Désactivé dans .env')
                    : 'Non configuré · aucune cote importée',
            ],
            'api_football' => [
                'name' => 'API-Football',
                'configured' => !empty(config('services.api_football.api_key')),
                'paused' => $apiFootballPause !== null,
                'status' => $apiFootballPause !== null
                    ? 'En pause · plan gratuit sans catalogue'
                    : (!empty(config('services.api_football.api_key')) ? 'Actif · quotas suivis' : 'Non configuré'),
            ],
            'ai_service_local' => [
                'name' => 'FastAPI Moteur IA Local (127.0.0.1:8001)',
                'configured' => $aiServiceOnline,
                'status' => !$aiServiceOnline
                    ? 'Hors ligne'
                    : ($aiModelLoaded ? 'Connecté · modèle chargé' : 'Connecté · modèle non entraîné, abstention active'),
            ],
        ];

        // Source des derniers scores par compétition et état du repli ESPN.
        $scoreSources = app(ScoreSourceStatusService::class)->diagnostics();

        // Audit Trail (CDC 16.1 & 15.8)
        $auditLogs = AuditEvent::orderBy('occurred_at_utc', 'desc')->take(10)->get();

        return view('settings.index', compact(
            'settings',
            'integrity',
            'aiServiceOnline',
            'aiModelLoaded',
            'oddsApiAlert',
            'apiFootballPause',
            'providers',
            'scoreSources',
            'auditLogs'
        ));
    }

    public function update(Request $request)
    {
        // Les valeurs alimentent des calculs (qualité, décote, gel des cotes) :
        // elles sont validées au lieu d'être enregistrées telles quelles.
        $request->validate([
            'display_odds_format' => ['sometimes', 'in:decimal,fractional,american'],
            'active_model_family' => ['sometimes', 'string', 'max:50'],
            'time_decay_half_life_days' => ['sometimes', 'numeric', 'between:1,120'],
            'freeze_time_minutes_before_kickoff' => ['sometimes', 'numeric', 'between:0,1440'],
            'data_quality_min_score' => ['sometimes', 'numeric', 'between:0,100'],
            'min_edge_alert_pct' => ['sometimes', 'numeric', 'between:0,100'],
            'devig_method' => ['sometimes', 'in:proportional,shin,logarithmic'],
            'analysis_only_mode' => ['sometimes', 'boolean'],
        ]);

        $fields = [
            'display_odds_format',
            'active_model_family',
            'time_decay_half_life_days',
            'freeze_time_minutes_before_kickoff',
            'data_quality_min_score',
            'min_edge_alert_pct',
            'devig_method',
            'analysis_only_mode',
        ];

        foreach ($fields as $field) {
            if ($request->has($field)) {
                $val = $request->input($field);
                if ($field === 'analysis_only_mode') {
                    $val = (bool) $val;
                } elseif (is_numeric($val)) {
                    $val = (float) $val;
                } elseif (is_string($val)) {
                    $val = trim($val);
                }
                AppSetting::set($field, $val);
            }
        }

        AuditEvent::log('SETTINGS_UPDATED', [
            'updated_by' => 'analyste_local',
            'timestamp' => now()->utc()->toIso8601String(),
        ]);

        return redirect()->route('settings.index')->with('success', 'Paramètres mis à jour et consignés dans le journal d\'audit.');
    }

    public function verifyLedger(HashChainService $hashService)
    {
        $res = $hashService->verifyLedgerIntegrity();
        $res['checked_at'] = now()->utc()->toIso8601String();
        Cache::forever('ledger.integrity.result', $res);

        return redirect()->route('settings.index')->with(
            $res['status'] === 'valid' ? 'success' : 'error',
            $res['message']
        );
    }
}

