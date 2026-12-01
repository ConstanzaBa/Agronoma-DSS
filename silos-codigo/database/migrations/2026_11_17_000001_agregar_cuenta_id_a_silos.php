<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * cuenta_id: ref. lógica a la cuenta de Campo (sin FK ni acceso a otra base). Obligatoria: todo silo
     * se crea con la cuenta que fija el Gateway, y es el límite de aislamiento de las consultas.
     */
    public function up(): void
    {
        Schema::table('silos', function (Blueprint $t) {
            $t->unsignedBigInteger('cuenta_id')->after('id');
            $t->index(['cuenta_id', 'establecimiento_id']);
        });
    }

    public function down(): void
    {
        Schema::table('silos', function (Blueprint $t) {
            $t->dropIndex(['cuenta_id', 'establecimiento_id']);
            $t->dropColumn('cuenta_id');
        });
    }
};
