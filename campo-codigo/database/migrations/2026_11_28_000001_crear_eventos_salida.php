<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('eventos_salida', function (Blueprint $t) {
            $t->id();
            $t->char('event_id', 36)->unique('uq_eventos_salida_event_id'); // el mismo en todos los intentos; Alertas deduplica por él
            $t->string('routing_key', 60);
            $t->json('payload');                                             // el sobre completo de Evento::crear()
            $t->string('estado', 10)->default('pendiente');                  // pendiente | enviado | fallido
            $t->unsignedSmallInteger('intentos')->default(0);
            $t->timestamp('proximo_intento_en')->nullable();                 // backoff; NULL = ya se puede intentar
            $t->string('ultimo_error', 255)->nullable();
            $t->timestamp('creado_en')->nullable();
            $t->timestamp('enviado_en')->nullable();
            $t->index(['estado', 'proximo_intento_en'], 'idx_eventos_salida_estado_proximo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('eventos_salida');
    }
};
