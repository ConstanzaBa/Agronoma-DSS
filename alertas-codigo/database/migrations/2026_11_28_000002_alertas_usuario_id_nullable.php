<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * B-07. Con el contrato v2 `alertas.usuario_id` es el destinatario concreto (`destinatario_usuario_id`);
     * null significa "toda la cuenta o estancia". Las alertas existentes conservan su valor.
     */
    public function up(): void
    {
        Schema::table('alertas', function (Blueprint $t) {
            $t->unsignedBigInteger('usuario_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Las filas sin destinatario no caben en una columna NOT NULL: se les pone 0 (no existe un usuario 0).
        DB::table('alertas')->whereNull('usuario_id')->update(['usuario_id' => 0]);

        Schema::table('alertas', function (Blueprint $t) {
            $t->unsignedBigInteger('usuario_id')->nullable(false)->change();
        });
    }
};
