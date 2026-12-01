<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SaludController extends Controller
{
    public function live(): JsonResponse
    {
        return response()->json(['estado' => 'ok']);
    }

    public function ready(): JsonResponse
    {
        try {
            DB::select('select 1');

            return response()->json([
                'estado' => 'ok',
                'base' => 'ok',
                'jobs_pendientes' => DB::table('jobs')->count(),
                // Informativo: backlog que puede requerir la recuperación manual (POST /interno/procesar-cola con
                // reintentar_fallidos=true). No afecta a `estado`: por sí solo no vuelve 503 la disponibilidad.
                'failed_jobs' => $this->fallidos(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Health ready: la base no responde', ['error' => $e->getMessage()]);

            return response()->json(['estado' => 'error', 'base' => 'caida'], 503);
        }
    }

    /** Cantidad de registros en failed_jobs; null si no se pudo contar (no tumba la disponibilidad). */
    private function fallidos(): ?int
    {
        try {
            return DB::table('failed_jobs')->count();
        } catch (\Throwable $e) {
            Log::warning('Health ready: no se pudo contar failed_jobs', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
