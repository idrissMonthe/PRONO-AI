<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('montante_tickets', function (Blueprint $table) {
            $table->id();
            $table->date('date_for')->index();
            // Palier réellement utilisé : strict, elargi ou repli. Il est
            // enregistré avec le coupon pour mesurer chaque palier séparément.
            $table->string('tier', 16)->index();
            $table->string('signature', 64)->comment('Empreinte des sélections, pour ne pas dupliquer une proposition');
            $table->unsignedTinyInteger('legs_count')->default(2);
            $table->decimal('combined_odds', 8, 2);
            $table->decimal('combined_probability', 6, 4);
            $table->json('selections_json');
            $table->string('status', 16)->default('PENDING')->index();
            $table->timestamp('settled_at_utc')->nullable();
            $table->decimal('profit_units', 8, 4)->nullable()->comment('Gain ou perte pour une unité misée');
            $table->timestamps();

            $table->unique(['date_for', 'signature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('montante_tickets');
    }
};
