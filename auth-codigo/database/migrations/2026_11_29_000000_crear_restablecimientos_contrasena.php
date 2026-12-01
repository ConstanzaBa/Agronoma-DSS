<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tokens de recuperación de contraseña. Tabla propia (no tokens_acceso): un token de recuperación
        // nunca debe poder usarse como Bearer ni aparecer como válido en /interno/tokens/validar.
        Schema::create('restablecimientos_contrasena', function (Blueprint $table) {
            $table->id();
            // Uno vigente por usuario: pedir otro reemplaza al anterior.
            $table->foreignId('usuario_id')->unique()->constrained('usuarios')->cascadeOnDelete();
            $table->string('token', 64)->unique(); // SHA-256 del token enviado por correo; el plano no se guarda
            $table->timestamp('expira_en')->nullable(); // NULL se trata como vencido
            $table->timestamp('creado_en')->nullable();
            $table->timestamp('actualizado_en')->nullable();
            $table->index('expira_en');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restablecimientos_contrasena');
    }
};
