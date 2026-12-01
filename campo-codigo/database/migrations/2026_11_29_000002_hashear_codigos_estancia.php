<?php

use App\Models\CodigoEstancia;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DT-07. (1) Los códigos de estancia dejan de guardarse en texto plano: se reemplaza `codigo` por `codigo_hash`
 * (HMAC-SHA256, ver CodigoEstancia::huella). (2) Los activos ya vencidos pasan a estado `vencido`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('codigos_estancia', function (Blueprint $table) {
            $table->string('codigo_hash', 64)->nullable()->unique()->after('establecimiento_id'); // NULL nunca coincide: fail-closed
        });

        // Los códigos existentes conservan su validez: se calcula la huella de cada código en claro antes de borrarlo.
        DB::table('codigos_estancia')->select(['id', 'codigo'])->chunkById(200, function ($filas) {
            foreach ($filas as $fila) {
                DB::table('codigos_estancia')->where('id', $fila->id)->update(['codigo_hash' => CodigoEstancia::huella($fila->codigo)]);
            }
        });

        Schema::table('codigos_estancia', function (Blueprint $table) {
            $table->dropUnique(['codigo']);
        });

        Schema::table('codigos_estancia', function (Blueprint $table) {
            $table->dropColumn('codigo');
        });

        DB::table('codigos_estancia')
            ->where('estado', 'activo')
            ->where(fn($q) => $q->whereNull('expira_en')->orWhere('expira_en', '<=', now()))
            ->update(['estado' => 'vencido']);
    }

    /** El texto plano no se puede recuperar: los códigos activos se revocan para que no queden filas sin código. */
    public function down(): void
    {
        DB::table('codigos_estancia')->where('estado', 'activo')->update(['estado' => 'revocado']);

        Schema::table('codigos_estancia', function (Blueprint $table) {
            $table->string('codigo', 32)->nullable()->unique()->after('establecimiento_id');
        });

        Schema::table('codigos_estancia', function (Blueprint $table) {
            $table->dropUnique(['codigo_hash']);
        });

        Schema::table('codigos_estancia', function (Blueprint $table) {
            $table->dropColumn('codigo_hash');
        });
    }
};
