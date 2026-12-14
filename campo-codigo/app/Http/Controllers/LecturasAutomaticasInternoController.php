<?php

namespace App\Http\Controllers;

use App\Models\Dispositivo;
use App\Models\Lectura;
use App\Models\Lote;
use App\Servicios\RecepcionLecturas;
use App\Support\Respuesta;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** API interna para el cron HTTP (protegida por el secreto del gateway, como el resto de /interno). */
class LecturasAutomaticasInternoController extends Controller
{
    /**
     * POST /interno/generar-lecturas: genera UNA lectura simulada por cada sensor activo. Lo llama el cron HTTP cada 15 min.
     *
     * Reutiliza la misma lógica que «Sincronizar sensores»: LecturaController::lecturaSimulada() (valores) y
     * RecepcionLecturas::recibir() (validación, secuencia, caché del lote, última conexión, outbox).
     * Idempotente por franja de 15 min: `medido_en` es el inicio de la franja y, si el sensor ya tiene una lectura
     * simulada en esa franja, se omite (la comprobación se hace con el lote bloqueado, igual que RecepcionLecturas).
     * Requiere SIMULACION_SENSORES=true, igual que la sincronización manual.
     */
    public function generar(LecturaController $simulador, RecepcionLecturas $recepcion): JsonResponse
    {
        if (! config('agrotech.simulacion_sensores')) {
            return Respuesta::error('simulacion_deshabilitada', 'La simulación de sensores no está habilitada en este entorno', 403);
        }

        $ahora = now();
        $utc = $ahora->copy()->utc();
        $franja = $utc->copy()->setTime($utc->hour, intdiv($utc->minute, 15) * 15, 0);

        $creadas = $omitidas = $fallidas = 0;

        $ids = Dispositivo::where('activo', true)->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            try {
                $estado = DB::transaction(function () use ($id, $franja, $simulador, $recepcion) {
                    $lote = Dispositivo::where('id', $id)->value('lote_id');

                    if ($lote === null || Lote::where('id', $lote)->lockForUpdate()->value('id') === null) {
                        return 'omitida';
                    }

                    $d = Dispositivo::with('lote.establecimiento.cuenta')->where('activo', true)->find($id);

                    if (! $d || Lectura::where('dispositivo_id', $id)->where('simulada', true)->where('medido_en', $franja)->exists()) {
                        return 'omitida';
                    }

                    $lectura = $simulador->lecturaSimulada('normal', (int) $d->ultima_secuencia + 1);
                    $lectura['medido_en'] = $franja->toIso8601String();

                    [$http] = $recepcion->recibir($d, $lectura, true);

                    return $http === 201 ? 'creada' : 'omitida';
                });
            } catch (Throwable $e) {
                Log::error('Lectura automática fallida', ['dispositivo_id' => $id, 'error' => $e->getMessage()]);
                $estado = 'fallida';
            }

            match ($estado) {
                'creada' => $creadas++,
                'fallida' => $fallidas++,
                default => $omitidas++,
            };
        }

        Log::info('Lecturas automáticas generadas', ['franja' => $franja->toIso8601String(), 'creadas' => $creadas, 'omitidas' => $omitidas, 'fallidas' => $fallidas]);

        return response()->json([
            'franja' => $franja->toIso8601String(),
            'sensores_activos' => count($ids),
            'creadas' => $creadas,
            'omitidas' => $omitidas,
            'fallidas' => $fallidas,
        ]);
    }
}
