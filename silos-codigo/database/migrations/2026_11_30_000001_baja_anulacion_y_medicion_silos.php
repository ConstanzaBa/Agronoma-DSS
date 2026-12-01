<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cierre funcional de Silos (DT-12 y correcciones). Solo agrega columnas nullables: los datos históricos
     * (silos, movimientos, eventos) quedan intactos.
     *
     * - silos.dado_de_baja_en: baja lógica. NULL = silo activo. No se borra ninguna fila.
     * - silos.medido_en: instante de la última medición (mismo instante que el evento `silo_temperatura`,
     *   con precisión de segundos). NULL = nunca medido. No es un historial.
     * - movimientos_silo.anula_movimiento_id: vínculo de un contramovimiento con el movimiento que anula.
     *   UNIQUE: un movimiento solo puede anularse una vez (varios NULL permitidos). Los movimientos no se editan.
     */
    public function up(): void
    {
        Schema::table('silos', function (Blueprint $t) {
            $t->timestamp('medido_en')->nullable()->after('almacenado_desde');
            $t->timestamp('dado_de_baja_en')->nullable()->after('medido_en');
        });

        Schema::table('movimientos_silo', function (Blueprint $t) {
            $t->unsignedBigInteger('anula_movimiento_id')->nullable()->after('clave_idempotencia');
            $t->unique('anula_movimiento_id', 'uq_movimientos_anula_movimiento_id');
            $t->foreign('anula_movimiento_id', 'fk_movimientos_anula_movimiento_id')->references('id')->on('movimientos_silo');
        });
    }

    public function down(): void
    {
        Schema::table('movimientos_silo', function (Blueprint $t) {
            $t->dropForeign('fk_movimientos_anula_movimiento_id');
            $t->dropUnique('uq_movimientos_anula_movimiento_id');
            $t->dropColumn('anula_movimiento_id');
        });

        Schema::table('silos', function (Blueprint $t) {
            $t->dropColumn(['medido_en', 'dado_de_baja_en']);
        });
    }
};
