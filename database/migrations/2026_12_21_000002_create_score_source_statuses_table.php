<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * État par compétition de la collecte des scores : dernière source qui a
 * fourni un score et activité du repli ESPN. Alimente le Centre de diagnostic.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('score_source_statuses', function (Blueprint $table) {
            $table->id();
            $table->string('league_code', 20)->unique();
            $table->string('league_name', 120)->nullable();
            $table->string('primary_source', 50)->nullable();
            $table->string('last_score_source', 50)->nullable();
            $table->dateTime('last_score_at_utc')->nullable();
            $table->unsignedInteger('last_score_count')->default(0);
            $table->boolean('espn_fallback_active')->default(false);
            $table->string('fallback_reason', 80)->nullable();
            $table->dateTime('checked_at_utc')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('score_source_statuses');
    }
};
