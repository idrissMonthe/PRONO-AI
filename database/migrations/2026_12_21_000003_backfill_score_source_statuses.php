<?php

use App\Services\FootballData\ScoreSourceStatusService;
use Illuminate\Database\Migrations\Migration;

/**
 * Reprise initiale de la source du dernier score pour les compétitions qui ont
 * déjà des matchs terminés. Aucune source n'est inventée si elle est inconnue.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(ScoreSourceStatusService::class)->backfillFromFinishedMatches();
    }

    public function down(): void
    {
        // Reprise de données : rien à annuler sans effacer un suivi réel.
    }
};
