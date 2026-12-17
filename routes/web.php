<?php

use App\Http\Controllers\ComparatorController;
use App\Http\Controllers\AdminAccessController;
use App\Http\Controllers\CouponBuilderController;
use App\Http\Controllers\CouponController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataManagementController;
use App\Http\Controllers\MatchController;
use App\Http\Controllers\MontanteController;
use App\Http\Controllers\OddsMarketController;
use App\Http\Controllers\ParlayController;
use App\Http\Controllers\PredictionPerformanceController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/login', [AdminAccessController::class, 'showLogin'])->name('admin.login');
Route::post('/admin/login', [AdminAccessController::class, 'login'])->middleware('throttle:5,1')->name('admin.login.submit');
Route::post('/admin/logout', [AdminAccessController::class, 'logout'])->middleware('admin.session')->name('admin.logout');

// 1. Dashboard (Aujourd'hui)
Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
Route::get('/results', [DashboardController::class, 'results'])->name('results');
Route::get('/performance', [PredictionPerformanceController::class, 'index'])->name('performance.index');
Route::get('/montante', [MontanteController::class, 'index'])->name('montante.index');
Route::post('/montante/regenerate', [MontanteController::class, 'regenerate'])->middleware('throttle:heavy')->name('montante.regenerate');
Route::get('/coupon-builder', [CouponBuilderController::class, 'index'])->name('coupon-builder.index');
Route::post('/coupon-builder/generate', [CouponBuilderController::class, 'generate'])->middleware('throttle:writes')->name('coupon-builder.generate');
Route::post('/coupon-builder/regenerate', [CouponBuilderController::class, 'regenerate'])->middleware('throttle:writes')->name('coupon-builder.regenerate');
Route::get('/coupon', [CouponController::class, 'index'])->name('coupon.index');

// 2. Matches & Exploration
Route::prefix('matches')->name('matches.')->group(function () {
    Route::get('/', [MatchController::class, 'index'])->name('index');
    Route::get('/{id}/modal-data', [MatchController::class, 'modalData'])->middleware('throttle:heavy')->name('modal-data');
    Route::get('/{id}', [MatchController::class, 'show'])->name('show');
    Route::post('/{id}/whatif', [MatchController::class, 'simulateWhatIf'])->middleware('throttle:heavy')->name('whatif');
});

// 3. Team Comparator
Route::prefix('comparator')->name('comparator.')->group(function () {
    Route::get('/', [ComparatorController::class, 'index'])->name('index');
});

// 4. Odds & Markets (v2.0)
Route::prefix('odds')->name('odds.')->group(function () {
    Route::get('/', [OddsMarketController::class, 'index'])->name('index');
    Route::post('/paper-bet', [OddsMarketController::class, 'recordPaperBet'])->middleware(['throttle:writes', 'admin.session'])->name('paper-bet');
});

// 5. Combinés & Parlays Probabilistes (Section 9 & 28)
Route::prefix('parlays')->name('parlays.')->group(function () {
    Route::get('/', [ParlayController::class, 'index'])->middleware('throttle:heavy')->name('index');
    Route::post('/generate', [ParlayController::class, 'generate'])->middleware(['throttle:heavy', 'admin.session'])->name('generate');
    Route::get('/{id}', [ParlayController::class, 'show'])->name('show');
});

// 6. Evaluation Laboratory — désactivé, redirigé vers le tableau de bord
Route::prefix('laboratory')->name('laboratory.')->group(function () {
    Route::get('/', fn () => redirect()->route('dashboard'))->name('index');
    Route::post('/run-backtest', fn () => redirect()->route('dashboard'))->name('run-backtest');
    Route::post('/promote', fn () => redirect()->route('dashboard'))->name('promote');
});

// 6. Data Management & Entity Resolution
Route::prefix('data')->name('data.')->group(function () {
    Route::get('/', [DataManagementController::class, 'index'])->name('index');
    Route::post('/add-alias', [DataManagementController::class, 'addAlias'])->middleware(['throttle:writes', 'admin.session'])->name('add-alias');
    Route::post('/sync-api', [DataManagementController::class, 'syncApi'])->middleware(['throttle:heavy', 'admin.session'])->name('sync-api');
});

// 7. Settings & Diagnostic Center
Route::prefix('settings')->name('settings.')->group(function () {
    Route::get('/', [SettingsController::class, 'index'])->name('index');
    Route::post('/update', [SettingsController::class, 'update'])->middleware('admin.session')->name('update');
    Route::post('/verify-ledger', [SettingsController::class, 'verifyLedger'])->middleware(['throttle:heavy', 'admin.session'])->name('verify-ledger');
});
