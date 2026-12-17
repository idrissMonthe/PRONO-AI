<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('montante_tickets', function (Blueprint $table) {
            // Le coupon officiel de la journée : proposé automatiquement le
            // matin, il reste affiché toute la journée. Les régénérations
            // manuelles sont enregistrées comme alternatives (is_daily = false).
            $table->boolean('is_daily')->default(false)->after('tier');
        });

        // Un seul coupon du jour par date pour l'historique existant : le
        // premier enregistré de chaque journée.
        $dates = DB::table('montante_tickets')->distinct()->pluck('date_for');
        foreach ($dates as $date) {
            $firstId = DB::table('montante_tickets')
                ->where('date_for', $date)
                ->orderBy('id')
                ->value('id');
            if ($firstId !== null) {
                DB::table('montante_tickets')->where('id', $firstId)->update(['is_daily' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('montante_tickets', function (Blueprint $table) {
            $table->dropColumn('is_daily');
        });
    }
};
