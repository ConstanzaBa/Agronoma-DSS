<?php

namespace App\Http\Controllers;

use App\Models\RegistroActualizacion;
use App\Servicios\ActualizadorMercado;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class InternoController extends Controller
{
    public function actualizarPrecios(ActualizadorMercado $actualizador): JsonResponse
    {
        Log::info('Actualización forzada de precios y divisas');
        $actualizador->asegurarHoy(true);

        return response()->json(['actualizaciones' => RegistroActualizacion::orderByDesc('id')->limit(2)->get()]);
    }
}
