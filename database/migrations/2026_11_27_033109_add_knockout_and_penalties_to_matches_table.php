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
        Schema::table('matches', function (Blueprint $table) {
            // Partido de eliminatoria: no puede terminar empatado y no cuenta en las tablas de grupos
            $table->boolean('decides_winner')->default(false);
            // Posición del partido en el cuadro de su ronda (los ganadores de posiciones vecinas se enfrentan después)
            $table->unsignedSmallInteger('bracket_slot')->nullable();
            // Resultado de la tanda de penales (goles convertidos por cada equipo)
            $table->unsignedTinyInteger('home_penalties')->nullable();
            $table->unsignedTinyInteger('away_penalties')->nullable();
        });

        // Tiros de la tanda de penales, en orden
        Schema::create('match_penalty_kicks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            $table->foreignId('registration_id')->constrained('tournament_registrations')->cascadeOnDelete();
            $table->foreignId('player_id')->nullable()->constrained('players')->nullOnDelete();
            $table->unsignedTinyInteger('sequence'); // 1, 2, 3... por equipo
            $table->boolean('scored');
            $table->timestamps();

            $table->unique(['match_id', 'registration_id', 'sequence']);
        });

        // Equipos que pasan directo a la siguiente ronda (cuando los clasificados no son una potencia de 2)
        Schema::create('round_byes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('round_id')->constrained('rounds')->cascadeOnDelete();
            $table->foreignId('registration_id')->constrained('tournament_registrations')->cascadeOnDelete();
            $table->unsignedSmallInteger('bracket_slot');
            $table->timestamps();

            $table->unique(['round_id', 'registration_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('round_byes');
        Schema::dropIfExists('match_penalty_kicks');

        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn(['decides_winner', 'bracket_slot', 'home_penalties', 'away_penalties']);
        });
    }
};