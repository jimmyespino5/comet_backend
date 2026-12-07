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
        // La planilla en papel no anota el minuto exacto de goles y tarjetas: se registra el tiempo (1.º o 2.º).
        // El minuto pasa a ser opcional y se agrega `half`.
        Schema::table('goals', function (Blueprint $table) {
            $table->unsignedSmallInteger('minute')->nullable()->change();
            $table->unsignedTinyInteger('half')->nullable()->after('minute');
        });

        Schema::table('match_sanctions', function (Blueprint $table) {
            $table->unsignedSmallInteger('minute')->nullable()->change();
            $table->unsignedTinyInteger('half')->nullable()->after('minute');
        });

        // Datos generales de la planilla de un partido
        Schema::create('match_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->unique()->constrained('matches')->cascadeOnDelete();
            $table->string('referee_1')->nullable();
            $table->string('referee_2')->nullable();
            $table->string('table_official')->nullable(); // mesa técnica
            $table->time('first_half_start')->nullable();
            $table->time('first_half_end')->nullable();
            $table->time('second_half_start')->nullable();
            $table->time('second_half_end')->nullable();
            $table->text('observations')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Datos de cada equipo en ese partido
        Schema::create('match_team_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            $table->foreignId('registration_id')->constrained('tournament_registrations')->cascadeOnDelete();
            $table->boolean('kicks_off')->default(false);          // saque inicial
            $table->string('uniform_color')->nullable();           // colores
            $table->unsignedTinyInteger('fouls_first_half')->default(0);
            $table->unsignedTinyInteger('fouls_second_half')->default(0);
            $table->boolean('timeout_first_half')->default(false);  // solicitud de tiempo
            $table->boolean('timeout_second_half')->default(false);
            $table->string('delegate_name')->nullable();
            $table->text('pending_notes')->nullable();              // observaciones pendientes
            $table->timestamps();

            $table->unique(['match_id', 'registration_id']);
        });

        // Jugadores que participan en el partido (la lista de la planilla)
        Schema::create('match_lineups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            $table->foreignId('registration_id')->constrained('tournament_registrations')->cascadeOnDelete();
            $table->foreignId('player_id')->constrained('players')->cascadeOnDelete();
            $table->unsignedTinyInteger('jersey_number')->nullable(); // franela de ese día
            $table->boolean('is_starter')->default(false);            // inicialista
            $table->boolean('is_goalkeeper')->default(false);         // portero
            $table->timestamps();

            $table->unique(['match_id', 'player_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('match_lineups');
        Schema::dropIfExists('match_team_sheets');
        Schema::dropIfExists('match_sheets');

        Schema::table('match_sanctions', function (Blueprint $table) {
            $table->dropColumn('half');
        });

        Schema::table('goals', function (Blueprint $table) {
            $table->dropColumn('half');
        });
    }
};