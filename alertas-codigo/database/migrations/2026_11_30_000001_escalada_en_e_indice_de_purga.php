<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Grupo Alertas/SSE.
     *  - `alertas.escalada_en`: cuándo la alerta activa subió de severidad por última vez (null = nunca). Se fija en la
     *    misma transacción que el update de la alerta (GeneradorAlertas::emitir) y la lee el feed SSE para emitir
     *    `alerta_escalada`. Es solo una marca de notificación: el estado vigente sigue siendo el de la propia fila.
     *  - Índice en `eventos_procesados.procesado_en`: la purga diaria filtra por esa columna.
     */
    public function up(): void
    {
        Schema::table('alertas', function (Blueprint $t) {
            $t->timestamp('escalada_en')->nullable()->after('resuelta_en');
            $t->index('escalada_en');
        });

        Schema::table('eventos_procesados', function (Blueprint $t) {
            $t->index('procesado_en');
        });
    }

    public function down(): void
    {
        Schema::table('eventos_procesados', function (Blueprint $t) {
            $t->dropIndex(['procesado_en']);
        });

        Schema::table('alertas', function (Blueprint $t) {
            $t->dropIndex(['escalada_en']);
            $t->dropColumn('escalada_en');
        });
    }
};
