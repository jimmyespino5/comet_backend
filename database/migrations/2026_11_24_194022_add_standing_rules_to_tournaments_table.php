<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            // Cuántos equipos de cada grupo clasifican directamente
            $table->unsignedTinyInteger('advance_per_group')->default(2);
            // Cuántos "mejores de la siguiente posición" (p. ej. mejores terceros) también clasifican
            $table->unsignedTinyInteger('wildcard_count')->default(0);
            // Criterios de desempate después de los puntos, en orden. null = valores por defecto
            $table->json('tiebreakers')->nullable();
        });

        Schema::table('tournament_registrations', function (Blueprint $table) {
            // Orden manual (último recurso): 1 = mejor. Uno para empates dentro del grupo...
            $table->unsignedSmallInteger('tiebreak_rank')->nullable();
            // ...y otro para empates en la comparación entre grupos (mejores terceros)
            $table->unsignedSmallInteger('wildcard_rank')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournament_registrations', function (Blueprint $table) {
            $table->dropColumn(['tiebreak_rank', 'wildcard_rank']);
        });

        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn(['advance_per_group', 'wildcard_count', 'tiebreakers']);
        });
    }
};
