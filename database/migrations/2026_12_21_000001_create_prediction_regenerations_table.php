<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trace des régénérations d'un pronostic déjà publié.
 *
 * Chaque ligne garde l'empreinte des données d'entrée, la raison de la
 * régénération et les champs qui ont changé. La dernière ligne d'un match
 * sert aussi de référence pour savoir si les données ont réellement changé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prediction_regenerations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            $table->unsignedBigInteger('previous_prediction_id')->nullable();
            $table->unsignedBigInteger('new_prediction_id')->nullable();
            $table->string('previous_fingerprint', 64)->nullable();
            $table->string('fingerprint', 64);
            $table->string('reason', 30);
            $table->json('changed_fields')->nullable();
            $table->json('input_json')->nullable();
            $table->timestamps();

            $table->index(['match_id', 'id']);
            $table->index('reason');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prediction_regenerations');
    }
};
