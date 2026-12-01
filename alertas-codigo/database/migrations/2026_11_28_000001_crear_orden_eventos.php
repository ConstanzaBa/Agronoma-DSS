<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * B-08. `orden_eventos`: instante del último evento aplicado por entidad (una fila por lote, silo o cultivo;
     * crece con las entidades, no con los eventos, así que no necesita purga).
     * `eventos_procesados.resultado`: qué se hizo con cada evento (aplicado | obsoleto).
     */
    public function up(): void
    {
        Schema::create('orden_eventos', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 60)->unique();        // lote:{id} | silo_temp:{id} | indice:{id} | cotizacion:{id}
            $t->char('event_id', 36);                 // último evento aplicado (trazabilidad)
            $t->dateTime('ordenado_en', 6);           // UTC
        });

        Schema::table('eventos_procesados', function (Blueprint $t) {
            $t->string('resultado', 10)->default('aplicado')->after('tipo');
        });
    }

    public function down(): void
    {
        Schema::table('eventos_procesados', function (Blueprint $t) {
            $t->dropColumn('resultado');
        });

        Schema::dropIfExists('orden_eventos');
    }
};
