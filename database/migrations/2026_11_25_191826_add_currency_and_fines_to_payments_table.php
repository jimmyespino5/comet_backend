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
        // Los equipos pagan en bolívares o en divisas, y a veces combinan métodos.
        // Cada pago guarda su moneda original y su equivalente en dólares (la moneda de referencia de los montos).
        foreach (['team_payments', 'player_payments'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('currency', 3)->default('USD')->after('amount');            // USD o VES
                $table->decimal('exchange_rate', 14, 4)->nullable()->after('currency');    // Bs por cada $1 (solo pagos en Bs)
                $table->decimal('amount_usd', 10, 2)->default(0)->after('exchange_rate');  // equivalente en dólares
                $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            });

            // Los pagos que ya existían estaban expresados en la moneda de referencia
            DB::table($tableName)->update(['amount_usd' => DB::raw('amount')]);
        }

        // Multas al equipo (por ejemplo, "multa de balón"): son un cargo, a diferencia de team_payments que son abonos
        Schema::create('team_fines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_registration_id')->constrained('tournament_registrations')->cascadeOnDelete();
            $table->foreignId('match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->string('reason');
            $table->decimal('amount', 10, 2); // en dólares
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Multa por tarjeta según su tipo (se aplica sola al registrar la tarjeta en la planilla)
        Schema::table('tournaments', function (Blueprint $table) {
            $table->decimal('yellow_fine', 10, 2)->default(0);
            $table->decimal('red_fine', 10, 2)->default(0);
            $table->decimal('blue_fine', 10, 2)->default(0); // doble amarilla
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn(['yellow_fine', 'red_fine', 'blue_fine']);
        });

        Schema::dropIfExists('team_fines');

        foreach (['player_payments', 'team_payments'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('registered_by');
                $table->dropColumn(['currency', 'exchange_rate', 'amount_usd']);
            });
        }
    }
};