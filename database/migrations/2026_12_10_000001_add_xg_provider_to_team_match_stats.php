<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_match_stats', function (Blueprint $table) {
            // La provenance de la ligne peut changer quand un autre import
            // complète des champs vides. Le xG garde donc sa propre source :
            // deux fournisseurs de xG ne doivent jamais se mélanger.
            $table->string('xg_provider', 30)->nullable()->after('provider');
            $table->index('xg_provider');
        });

        // Rétro-remplissage : la provenance de la ligne est la seule preuve
        // disponible pour les valeurs déjà stockées.
        DB::table('team_match_stats')
            ->whereNotNull('xg')
            ->whereNull('xg_provider')
            ->update(['xg_provider' => new Expression('provider')]);
    }

    public function down(): void
    {
        Schema::table('team_match_stats', function (Blueprint $table) {
            $table->dropIndex(['xg_provider']);
            $table->dropColumn('xg_provider');
        });
    }
};
