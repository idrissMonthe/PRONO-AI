<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Un seul coupon par date et par titre.
     *
     * La migration liste d'abord les doublons, puis garde une seule ligne par
     * couple (date_for, title). Elle garde de préférence un coupon déjà réglé
     * (WON, LOST, VOID, EXPIRED), sinon la ligne la plus ancienne.
     */
    public function up(): void
    {
        $duplicates = DB::table('parlays')
            ->select('date_for', 'title', DB::raw('COUNT(*) as total'))
            ->groupBy('date_for', 'title')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('date_for')
            ->get();

        if ($duplicates->isEmpty()) {
            echo "parlays: aucun doublon (date_for, title).\n";
            Log::info('Migration parlays: aucun doublon (date_for, title).');
        } else {
            echo "parlays: ".$duplicates->count()." couple(s) (date_for, title) en double.\n";

            foreach ($duplicates as $duplicate) {
                $rows = DB::table('parlays')
                    ->where('date_for', $duplicate->date_for)
                    ->where('title', $duplicate->title)
                    ->orderByRaw("CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END")
                    ->orderBy('id')
                    ->get(['id', 'status']);

                $keep = $rows->first();
                $removed = $rows->slice(1)->pluck('id')->all();

                echo sprintf(
                    "  %s | %s | %d ligne(s) — garde id %d (%s), supprime %s\n",
                    $duplicate->date_for,
                    $duplicate->title,
                    $rows->count(),
                    $keep->id,
                    $keep->status,
                    implode(', ', $removed)
                );

                Log::warning('Migration parlays: doublon supprimé', [
                    'date_for' => $duplicate->date_for,
                    'title' => $duplicate->title,
                    'kept_id' => $keep->id,
                    'kept_status' => $keep->status,
                    'removed_ids' => $removed,
                ]);

                DB::table('parlays')->whereIn('id', $removed)->delete();
            }
        }

        Schema::table('parlays', function (Blueprint $table) {
            $table->unique(['date_for', 'title'], 'parlays_date_for_title_unique');
        });

        echo "parlays: contrainte unique (date_for, title) ajoutée.\n";
    }

    public function down(): void
    {
        Schema::table('parlays', function (Blueprint $table) {
            $table->dropUnique('parlays_date_for_title_unique');
        });
    }
};
