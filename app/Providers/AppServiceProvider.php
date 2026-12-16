<?php

namespace App\Providers;

use App\Services\FootballData\FootballDataService;
use App\Services\Integrity\HashChainService;
use App\Services\Odds\OddsService;
use App\Services\Parlay\MarketDiversitySelector;
use App\Services\Parlay\ParlayService;
use App\Services\Prediction\MarketCalibrationService;
use App\Services\Prediction\PredictionClient;
use App\Services\Prediction\PredictionRevisionService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * Bind all core Oracle Foot services as singletons so their constructors
     * are only called once per request and config() values are resolved once.
     */
    public function register(): void
    {
        // Statistical engine client (FastAPI bridge)
        $this->app->singleton(PredictionClient::class, function ($app) {
            return new PredictionClient();
        });

        // Mesure réelle par marché : une seule lecture de la base par requête.
        $this->app->singleton(MarketCalibrationService::class, fn () => new MarketCalibrationService());

        // Odds devigging + EV calculation (depends on PredictionClient)
        $this->app->singleton(OddsService::class, function ($app) {
            return new OddsService($app->make(PredictionClient::class));
        });

        // Combinés & parlays probabilistes
        $this->app->singleton(ParlayService::class, function ($app) {
            return new ParlayService(
                $app->make(PredictionRevisionService::class),
                $app->make(MarketDiversitySelector::class)
            );
        });

        // SHA-256 hash-chain integrity service
        $this->app->singleton(HashChainService::class, function ($app) {
            return new HashChainService();
        });

        // Football data ingestion & entity resolution
        $this->app->singleton(FootballDataService::class, function ($app) {
            return new FootballDataService();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Les routes qui lancent un calcul lourd sont bornées par IP.
        RateLimiter::for('ai', fn (Request $request) => Limit::perMinute(8)->by($request->ip()));
        RateLimiter::for('heavy', fn (Request $request) => Limit::perMinute(4)->by($request->ip()));
        RateLimiter::for('writes', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
    }
}
