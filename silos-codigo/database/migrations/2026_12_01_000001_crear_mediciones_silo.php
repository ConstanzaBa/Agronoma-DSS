<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Historial de mediciones de humedad y temperatura. `silos` sigue guardando solo la última (caché);
     * cada PUT /silos/{id}/mediciones agrega además una fila aquí.
     */
    public function up(): void
    {
        Schema::create('mediciones_silo', function (Blueprint $t) {
            $t->id();
            $t->foreignId('silo_id')->constrained('silos');
            $t->unsignedBigInteger('usuario_id')->nullable();   // quien midió (ref. lógica a auth)
            $t->decimal('humedad_grano_pct', 4, 2);
            $t->decimal('temperatura_nucleo_c', 4, 1);
            $t->timestamp('medido_en');
            $t->unique(['silo_id', 'medido_en'], 'uq_mediciones_silo_instante');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mediciones_silo');
    }
};
