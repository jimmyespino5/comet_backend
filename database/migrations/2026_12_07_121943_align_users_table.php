<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Algunas columnas de `users` se agregaron a mano en la base local y nunca quedaron en una migración,
     * por lo que una base nueva (la del servidor) no las tiene. Aquí se completan SOLO las que falten:
     * donde ya existen, esta migración no cambia nada.
     */
    public function up(): void
    {
        $missing = fn (string $column) => !Schema::hasColumn('users', $column);

        Schema::table('users', function (Blueprint $table) use ($missing) {
            if ($missing('last_name')) {
                $table->string('last_name')->nullable();
            }
            if ($missing('dni')) {
                $table->unsignedBigInteger('dni')->nullable()->unique();
            }
            if ($missing('phone')) {
                $table->string('phone')->nullable();
            }
            if ($missing('is_active')) {
                $table->boolean('is_active')->default(true);
            }
            if ($missing('role_id')) {
                // Rol "heredado": hoy los permisos los manejan los roles de Spatie, pero el código aún lo rellena
                $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
            }
            if ($missing('must_change_password')) {
                $table->boolean('must_change_password')->default(false);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // No se elimina nada: estas columnas pueden haber existido antes de esta migración.
    }
};