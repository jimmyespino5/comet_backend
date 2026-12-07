<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('rounds', function (Blueprint $table) {
            // null = borrador (solo lo ve el admin); con fecha = jornada liberada para los delegados
            $table->timestamp('published_at')->nullable()->after('name');
        });

        // Las jornadas que ya existían se mantienen visibles
        DB::table('rounds')->update(['published_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('rounds', function (Blueprint $table) {
            $table->dropColumn('published_at');
        });
    }
};