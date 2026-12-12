<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('player_match_stats', function (Blueprint $table) {
            $table->unsignedSmallInteger('assists')->nullable()->after('goals');
            $table->unsignedSmallInteger('key_passes')->nullable()->after('shots_on_target');
        });
    }

    public function down(): void
    {
        Schema::table('player_match_stats', function (Blueprint $table) {
            $table->dropColumn(['assists', 'key_passes']);
        });
    }
};
