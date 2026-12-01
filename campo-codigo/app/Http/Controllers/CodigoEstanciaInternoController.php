<?php

namespace App\Http\Controllers;

use App\Models\CodigoEstancia;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/** API interna para el cron HTTP (protegida por el secreto del gateway, como el resto de /interno). */
class CodigoEstanciaInternoController extends Controller
{
    /**
     * POST /interno/marcar-codigos-vencidos: marca como `vencido` los códigos de estancia activos cuya fecha pasó.
     * Lo llama el cron HTTP cada hora. Idempotente: repetirlo devuelve 0 si no hay nada nuevo que marcar.
     */
    public function marcarVencidos(): JsonResponse
    {
        $marcados = CodigoEstancia::marcarVencidos();

        Log::info('Códigos de estancia marcados como vencidos', ['marcados' => $marcados]);

        return response()->json(['marcados' => $marcados]);
    }
}
