<?php

namespace App\Http\Controllers;

use App\Excepciones\EventoInvalido;
use App\Jobs\ProcesarEvento;
use App\Servicios\ProcesadorCola;
use App\Servicios\ValidadorEventos;
use App\Support\Respuesta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class InternoController extends Controller
{
    public function eventos(Request $request, ValidadorEventos $validador): JsonResponse
    {
        $datos = $request->validate(['routing_key' => 'required|string|max:60', 'evento' => 'required|array']);

        try {
            $validador->validar($datos['evento'], $datos['routing_key']);
        } catch (EventoInvalido $e) {
            Log::warning('Evento rechazado en la entrada', ['routing_key' => $datos['routing_key'], 'errores' => $e->errores]);

            return Respuesta::error('validacion', 'Evento inválido', 422, $e->errores);
        }

        ProcesarEvento::dispatch($datos['evento'], $datos['routing_key'])->onQueue('alertas.eventos');
        Log::info('Evento encolado', ['routing_key' => $datos['routing_key'], 'event_id' => $datos['evento']['event_id']]);

        // Laravel responde primero y después procesa la cola en el mismo pedido (tu sección 8.7).
        dispatch(fn() => app(ProcesadorCola::class)->drenar(15))->afterResponse();

        return response()->json(['encolado' => true, 'event_id' => $datos['evento']['event_id']], 202);
    }

    /**
     * POST /interno/procesar-cola: drena la cola. Lo llama el cron HTTP cada minuto (sin parámetros) y sirve para
     * la recuperación manual.
     *
     * - `reintentar_fallidos=true`: antes de drenar, reencola de failed_jobs solo lo recuperable (ver
     *   ProcesadorCola::reintentarFallidos). Es solo manual y selectivo: no reintenta eventos inválidos ni equivale a
     *   `queue:retry all`. `limite` (por defecto 20) acota cuántos y `uuid` reencola un solo registro.
     */
    public function procesarCola(Request $request, ProcesadorCola $procesador): JsonResponse
    {
        $datos = $request->validate([
            'reintentar_fallidos' => 'sometimes|boolean',
            'limite' => 'sometimes|integer|min:1|max:100',
            'uuid' => 'sometimes|uuid',
        ]);
        $reintentar = (bool) ($datos['reintentar_fallidos'] ?? false);

        Log::info('Procesamiento manual de la cola', ['reintentar_fallidos' => $reintentar]);

        return response()->json($procesador->drenar(20, $reintentar, $datos['uuid'] ?? null, $datos['limite'] ?? 20));
    }
}
