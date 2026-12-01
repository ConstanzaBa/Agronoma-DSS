<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * cuenta_id: referencia lógica a la cuenta de Campo
     * (sin FK ni acceso a otra base). Obligatoria: siempre sale de la identidad del Gateway.
     */
    public function up(): void
    {
        Schema::table('supuestos_margen', function (Blueprint $t) {
            $t->unsignedBigInteger('cuenta_id')->after('id');
            $t->unique(['cuenta_id', 'tipo_cultivo_id']);
        });

        Schema::table('resultados_indice_venta', function (Blueprint $t) {
            $t->unsignedBigInteger('cuenta_id')->after('id');

            $t->index([
                'cuenta_id',
                'silo_id',
                'calculado_en',
            ]);

            $t->unique(
                ['cuenta_id', 'clave_idempotencia'],
                'resultados_indice_venta_cuenta_clave_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('resultados_indice_venta', function (Blueprint $t) {
            $t->dropUnique(
                'resultados_indice_venta_cuenta_clave_unique'
            );

            $t->dropIndex([
                'cuenta_id',
                'silo_id',
                'calculado_en',
            ]);

            $t->dropColumn('cuenta_id');
        });

        Schema::table('supuestos_margen', function (Blueprint $t) {
            $t->dropUnique([
                'cuenta_id',
                'tipo_cultivo_id',
            ]);

            $t->dropColumn('cuenta_id');
        });
    }
};
