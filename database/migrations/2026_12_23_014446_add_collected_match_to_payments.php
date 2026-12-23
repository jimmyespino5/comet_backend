<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * `collected_match_id`: el partido en cuya planilla se cobró el pago (lo registró la mesa técnica o un admin
     * desde la planilla). Permite mostrar y anular los cobros de esa planilla. Es independiente del partido
     * al que corresponde el arbitraje (`match_id`).
     */
    public function up(): void
    {
        foreach (['team_payments', 'player_payments'] as $table) {
            if (!Schema::hasColumn($table, 'collected_match_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->unsignedBigInteger('collected_match_id')->nullable()->index();
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // No se elimina: puede haber existido antes de esta migración.
    }
};