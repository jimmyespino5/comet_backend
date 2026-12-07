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
        // El grupo de un equipo en un torneo vive en su inscripción (tournament_registrations)
        if (!Schema::hasColumn('tournament_registrations', 'group_id')) {
            Schema::table('tournament_registrations', function (Blueprint $table) {
                $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            });
        }

        // La migración "add_group_id_to_tournament_table" lo había agregado por error a `tournaments`
        // (un torneo tiene varios grupos, no uno). Esa columna no se usa en ningún lado.
        if (Schema::hasColumn('tournaments', 'group_id')) {
            Schema::table('tournaments', function (Blueprint $table) {
                $table->dropConstrainedForeignId('group_id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('tournament_registrations', 'group_id')) {
            Schema::table('tournament_registrations', function (Blueprint $table) {
                $table->dropConstrainedForeignId('group_id');
            });
        }
    }
};
