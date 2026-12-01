<?php

namespace App\Http\Controllers;

use App\Models\RegistroActualizacion;
use App\Servicios\ActualizadorMercado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class InternoController extends Controller
{
    /**
     * POST /interno/actualizar-precios: es el cron de precios (B-13). Sin parámetros fuerza la actualización, como
     * siempre. Con `forzar=0` respeta el enfriamiento y solo consulta lo que falta del día (apto para un cron frecuente).
     */
    public function actualizarPrecios(Request $request, ActualizadorMercado $actualizador): JsonResponse
    {
        $datos = $request->validate(['forzar' => 'sometimes|boolean']);
        $forzar = (bool) ($datos['forzar'] ?? true);

        Log::info($forzar ? 'Actualización forzada de precios y divisas' : 'Actualización de precios y divisas (solo lo que falta)', ['forzar' => $forzar]);
        $actualizador->asegurarHoy($forzar);

        return response()->json(['actualizaciones' => RegistroActualizacion::orderByDesc('id')->limit(2)->get()]);
    }
}
