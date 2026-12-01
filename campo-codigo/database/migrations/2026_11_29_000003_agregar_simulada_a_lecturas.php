<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marca de origen de la lectura: `simulada` = true cuando la generó la simulación (botón «Sincronizar sensores»
     * o el simulador interno) y no un sensor físico. Las lecturas existentes quedan como reales (false).
     */
    public function up(): void
    {
        Schema::table('lecturas_sensores', function (Blueprint $table) {
            $table->boolean('simulada')->default(false)->after('recibido_en');
        });
    }

    public function down(): void
    {
        Schema::table('lecturas_sensores', function (Blueprint $table) {
            $table->dropColumn('simulada');
        });
    }
};
