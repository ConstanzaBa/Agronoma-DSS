<?php

namespace App\Http\Controllers;

use App\Eventos\Outbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class EventosInternoController extends Controller
{
    /**
     * POST /interno/despachar-eventos: entrega los eventos pendientes de la outbox. Lo llama el cron HTTP (cada minuto,
     * sin parámetros) y sirve también para la recuperación manual.
     *
     * - `ahora=true` ignora la espera del backoff (solo manual; el cron no lo usa).
     * - `reencolar_fallidos=true` devuelve eventos `fallido` al flujo normal de reintentos (intentos = 0) y despacha en el
     *   mismo pedido. Es solo manual: nada los reencola automáticamente. `limite` (por defecto EVENTOS_LOTE) acota cuántos
     *   y `event_id` reencola solo uno.
     */
    public function despachar(Request $request, Outbox $outbox): JsonResponse
    {
        $datos = $request->validate([
            'ahora' => 'sometimes|boolean',
            'reencolar_fallidos' => 'sometimes|boolean',
            'limite' => 'sometimes|integer|min:1|max:100',
            'event_id' => 'sometimes|uuid',
        ]);
        $ahora = (bool) ($datos['ahora'] ?? false);
        $reencolar = (bool) ($datos['reencolar_fallidos'] ?? false);

        Log::info('Despacho manual de eventos pendientes', ['ahora' => $ahora, 'reencolar_fallidos' => $reencolar]);

        $reencolados = $reencolar ? $outbox->reencolarFallidos($datos['limite'] ?? null, $datos['event_id'] ?? null) : null;
        $resultado = $outbox->despachar(null, $ahora);

        return response()->json($reencolar ? ['reencolados' => $reencolados] + $resultado : $resultado);
    }
}
