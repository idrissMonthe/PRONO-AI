<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pipeline de rejeu isolé.
 *
 * Les rencontres terminées sans pronostic officiel (imports tardifs) sont
 * rejouées chronologiquement : le modèle ne reçoit que les données antérieures
 * au coup d'envoi. Les résultats vivent dans ces deux tables, jamais dans
 * `predictions` ni `prediction_evaluations` : les statistiques officielles et
 * le panneau « Pronostic publié » restent donc intacts par construction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replay_runs', function (Blueprint $table) {
            $table->id();
            $table->string('label', 120);
            $table->string('status', 20)->default('RUNNING'); // RUNNING, COMPLETED, FAILED
            $table->string('model_version', 64)->nullable();
            $table->string('policy_version', 64)->nullable();
            $table->dateTime('window_start_utc')->nullable();
            $table->dateTime('window_end_utc')->nullable();
            $table->unsignedInteger('matches_considered')->default(0);
            $table->unsignedInteger('replayed')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->json('context_json')->nullable();
            $table->text('error_message')->nullable();
            $table->dateTime('started_at_utc');
            $table->dateTime('finished_at_utc')->nullable();
            $table->timestamps();

            $table->index(['status', 'started_at_utc']);
        });

        Schema::create('replay_predictions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('replay_run_id')->constrained('replay_runs')->cascadeOnDelete();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            $table->dateTime('match_date_utc');
            // Limite d'information : tout ce qui suit cette date est ignoré.
            $table->dateTime('data_cutoff_utc');
            $table->string('competition_code', 20)->nullable();
            $table->string('season', 50)->nullable();
            $table->string('model_version', 64)->nullable();
            $table->string('calibration_version', 50)->nullable();
            $table->decimal('home_lambda', 6, 4)->nullable();
            $table->decimal('away_lambda', 6, 4)->nullable();
            $table->decimal('prob_home', 6, 4)->nullable();
            $table->decimal('prob_draw', 6, 4)->nullable();
            $table->decimal('prob_away', 6, 4)->nullable();
            $table->string('confidence_tier', 20)->nullable();
            $table->string('quality_tier', 20)->nullable();
            $table->decimal('quality_score', 5, 2)->nullable();
            $table->boolean('is_abstained')->default(false);
            // Sélection que le modèle aurait publiée, et son règlement réel.
            $table->string('market', 60)->nullable();
            $table->string('selection', 120)->nullable();
            $table->decimal('line', 6, 2)->nullable();
            $table->decimal('probability', 8, 6)->nullable();
            $table->string('label', 160)->nullable();
            $table->string('market_family', 40)->nullable();
            $table->string('verdict', 20)->nullable(); // WON, LOST, PUSH, UNSETTLED
            $table->string('actual_label', 160)->nullable();
            $table->decimal('brier_1n2', 8, 6)->nullable();
            $table->json('warnings_json')->nullable();
            // Entrées réellement transmises au moteur + provenance des données.
            $table->json('inputs_json')->nullable();
            $table->json('result_json')->nullable();
            $table->timestamps();

            // Un seul rejeu par rencontre : une seconde exécution met à jour
            // la ligne existante au lieu d'en ajouter une.
            $table->unique('match_id');
            $table->index('match_date_utc');
            $table->index('verdict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('replay_predictions');
        Schema::dropIfExists('replay_runs');
    }
};
