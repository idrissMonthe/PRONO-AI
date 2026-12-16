<?php

namespace App\Services\Prediction;

use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class PredictionClient
{
    protected string $baseUrl;
    protected ?string $secret;
    protected int $timeout;

    public function __construct()
    {
        $this->baseUrl = config('services.ai_service.url', env('AI_SERVICE_URL', 'http://127.0.0.1:8001'));
        $this->secret = config('services.ai_service.secret');
        $this->timeout = max(1, (int) config('services.ai_service.timeout', 15));
    }

    public function checkHealth(): bool
    {
        try {
            $resp = Http::timeout(2)->get("{$this->baseUrl}/v1/health");
            return $resp->successful();
        } catch (Exception $e) {
            return false;
        }
    }

    public function modelReadiness(): ?array
    {
        // Le dashboard appelle cette méthode à chaque page : un cache court
        // évite d'ajouter jusqu'à 2 s de latence quand le service est lent.
        return \Illuminate\Support\Facades\Cache::remember('ai-service.readiness', now()->addSeconds(60), function (): ?array {
            try {
                $response = Http::timeout(2)->get("{$this->baseUrl}/v1/ready");

                return $response->successful() ? $response->json() : null;
            } catch (Exception $e) {
                return null;
            }
        });
    }

    public function predict(array $payload): array
    {
        if (empty($this->secret)) {
            throw new RuntimeException('AI_SERVICE_SECRET is not configured; Python model prediction cannot run.');
        }

        $payload = $this->withMeasuredCalibration($payload);

        try {
            $response = Http::timeout($this->timeout)
                ->withHeaders(['X-Service-Secret' => $this->secret])
                ->post("{$this->baseUrl}/v1/predict", $payload);

            if ($response->successful()) {
                $result = $response->json();
                if (is_array($result)) {
                    return $result;
                }

                throw new RuntimeException('AI Service returned an invalid prediction payload.');
            }

            Log::warning('AI Service predict non-200 response', ['status' => $response->status(), 'body' => $response->body()]);
        } catch (Exception $e) {
            Log::warning('AI Service prediction failed: '.$e->getMessage());

            if ($e instanceof RuntimeException) {
                throw $e;
            }

            throw new RuntimeException('AI Service unavailable; Python model prediction could not run.', 0, $e);
        }

        throw new RuntimeException('AI Service prediction failed with HTTP '.$response->status().'.');
    }

    /**
     * Ajoute la mesure réelle des marchés au paquet envoyé au moteur.
     *
     * `market_calibration` porte le taux de réussite observé par marché, lissé
     * vers 0,5. Sans cette valeur, le moteur applique 0,5 partout. La
     * calibration 1N2 n'est ajoutée que si elle a battu le modèle servi.
     */
    private function withMeasuredCalibration(array $payload): array
    {
        try {
            $calibration = app(MarketCalibrationService::class);
            // Un tableau PHP vide sort en `[]`, refusé par le schéma : il faut
            // un objet JSON, même sans mesure.
            $payload['market_calibration'] ??= (object) $calibration->calibrationForPayload();

            if (! array_key_exists('one_n_two_calibration', $payload)) {
                $active = $calibration->activeOneN2Calibration();
                if ($active !== null) {
                    $payload['one_n_two_calibration'] = $active['params'];
                    $payload['calibration_version'] = $active['version'];
                }
            }
        } catch (Throwable $exception) {
            // Une mesure absente ne doit jamais bloquer une prédiction.
            Log::warning('Calibration mesurée indisponible : '.$exception->getMessage());
        }

        return $payload;
    }

    /**
     * Grille de scores pour deux lambdas déjà enregistrés. Aucun recalcul de
     * marché : le service applique le même Dixon-Coles que la prédiction.
     */
    public function scoreMatrix(float $lambdaHome, float $lambdaAway): ?array
    {
        if (empty($this->secret)) {
            return null;
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders(['X-Service-Secret' => $this->secret])
                ->post("{$this->baseUrl}/v1/score-matrix", [
                    'lambda_home' => $lambdaHome,
                    'lambda_away' => $lambdaAway,
                ]);

            if ($response->successful()) {
                $grid = $response->json('matrix.grid');

                return is_array($grid) && $grid !== [] ? $grid : null;
            }

            Log::warning('AI Service score matrix non-200 response', ['status' => $response->status()]);
        } catch (Exception $e) {
            Log::warning('AI Service score matrix failed: '.$e->getMessage());
        }

        return null;
    }

    public function devig(array $odds, string $method = 'shin'): array
    {
        try {
            if (empty($this->secret)) {
                throw new RuntimeException('AI_SERVICE_SECRET is not configured.');
            }

            $response = Http::timeout($this->timeout)
                ->withHeaders(['X-Service-Secret' => $this->secret])
                ->post("{$this->baseUrl}/v1/odds/devig", [
                    'odds' => $odds,
                    'method' => $method,
                ]);

            if ($response->successful()) {
                return $response->json();
            }
        } catch (Exception $e) {
            Log::warning('AI Service devig error: ' . $e->getMessage());
        }

        // Local fallback: Proportional margin removal
        $invSum = array_sum(array_map(fn($o) => 1.0 / max(1.01, $o), $odds));
        $probs = array_map(fn($o) => round((1.0 / max(1.01, $o)) / $invSum, 4), $odds);
        return [
            'method' => 'proportional_fallback',
            'input_odds' => $odds,
            'overround' => round($invSum - 1.0, 4),
            'true_probabilities' => $probs,
            'fair_odds' => array_map(fn($p) => $p > 0 ? round(1.0 / $p, 3) : 999.0, $probs),
            'param' => [],
        ];
    }

    public function evaluate(array $items): array
    {
        if (empty($this->secret)) {
            throw new RuntimeException('AI_SERVICE_SECRET is not configured.');
        }

        try {
            $response = Http::timeout(10)
                ->withHeaders(['X-Service-Secret' => $this->secret])
                ->post("{$this->baseUrl}/v1/evaluate", ['items' => $items]);

            if ($response->successful()) {
                return $response->json();
            }
        } catch (Exception $e) {
            Log::error('Evaluation API failed: ' . $e->getMessage());
        }

        throw new RuntimeException('Le service d’évaluation est indisponible.');
    }

    /**
     * Version, hash d'entraînement et hash d'artefact du modèle réellement servi.
     */
    public function modelInfo(): ?array
    {
        if (empty($this->secret)) {
            return null;
        }

        try {
            $response = Http::timeout($this->timeout)
                ->withHeaders(['X-Service-Secret' => $this->secret])
                ->get("{$this->baseUrl}/v1/model/info");

            if ($response->successful()) {
                $payload = $response->json();

                return is_array($payload) ? $payload : null;
            }
        } catch (Exception $e) {
            Log::warning('AI Service model info failed: '.$e->getMessage());
        }

        return null;
    }

    public function train(array $matches, bool $force = false): array
    {
        if (empty($this->secret)) {
            throw new RuntimeException('AI_SERVICE_SECRET is not configured.');
        }

        try {
            $trainingTimeout = max(300, (int) config('services.ai_service.training_timeout', 1800));
            $response = Http::timeout($trainingTimeout)
                ->withHeaders(['X-Service-Secret' => $this->secret])
                ->post("{$this->baseUrl}/v1/train", ['matches' => $matches, 'force' => $force]);

            if ($response->successful()) return $response->json();

            // Un 422 vient de la validation Pydantic : sans le détail, la
            // cause réelle (champ hors bornes) reste invisible.
            Log::error('AI Service training rejected the payload.', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 2000),
            ]);
        } catch (Exception $e) {
            Log::error('AI Service training failed: '.$e->getMessage());
        }

        throw new RuntimeException('Le service d’entraînement est indisponible.');
    }
}
