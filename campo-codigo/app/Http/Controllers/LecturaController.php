<?php

namespace App\Http\Controllers;

use App\Models\Dispositivo;
use App\Models\Lectura;
use App\Models\Lote;
use App\Servicios\RecepcionLecturas;
use App\Support\Respuesta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LecturaController extends Controller
{
    public function store(Request $request, RecepcionLecturas $recepcion): JsonResponse
    {
        $id = $request->attributes->get('dispositivo_id');
        $dispositivo = Dispositivo::with('lote.establecimiento')->find($id);

        if (! $dispositivo || ! $dispositivo->activo) {
            Log::warning('Lectura de un dispositivo inexistente o inactivo', ['dispositivo_id' => $id]);

            return Respuesta::error('sin_permiso', 'Dispositivo inexistente o inactivo', 403);
        }

        $datos = $request->validate([
            // La secuencia empieza en 1: `ultima_secuencia = 0` significa «sin lecturas». Con 0 la lectura se guardaba
            // pero nunca actualizaba el lote ni la conexión del sensor (la comparación es `ultima_secuencia < secuencia`).
            'secuencia' => 'required|integer|min:1',
            'humedad_suelo_pct' => 'required|numeric|between:0,100',
            'humedad_aire_pct' => 'required|numeric|between:0,100',
            'temperatura_c' => 'required|numeric|between:-60,80',
            'precipitacion_mm' => 'nullable|numeric|min:0',
            'medido_en' => 'required|date',
        ]);

        [$estado, $cuerpo] = $recepcion->recibir($dispositivo, $datos);

        return response()->json($cuerpo, $estado);
    }

    /**
     * POST /lotes/{id}/sincronizar-sensores (solo administrador): simula UNA lectura por cada sensor activo del lote.
     *
     * No es un flujo paralelo: cada lectura pasa por RecepcionLecturas::recibir(), el mismo servicio que usa
     * POST /lecturas. Así valida sensor activo y estancia vigente, aplica la unicidad (dispositivo, secuencia), actualiza
     * el caché del lote y registra `lectura.recibida` en la outbox igual que una lectura real. Lo único distinto es la
     * marca `simulada = true` de la lectura.
     *
     * Secuencia: se calcula como `ultima_secuencia + 1` leída con el lote bloqueado (mismo orden de bloqueo que
     * RecepcionLecturas: primero el lote), de modo que dos pedidos simultáneos no toman la misma secuencia.
     *
     * Solo disponible si SIMULACION_SENSORES está activa (por defecto, solo en local/testing).
     */
    public function sincronizar(Request $request, int $id, RecepcionLecturas $recepcion): JsonResponse
    {
        if (! config('agrotech.simulacion_sensores')) {
            return Respuesta::error('simulacion_deshabilitada', 'La simulación de sensores no está habilitada en este entorno', 403);
        }

        $datos = $request->validate(['escenario' => 'nullable|in:normal,warning,critical']);
        $escenario = $datos['escenario'] ?? 'normal';
        $lote = Lote::delContexto($this->contexto($request))->findOrFail($id);

        $resultados = DB::transaction(function () use ($lote, $escenario, $recepcion) {
            if (Lote::where('id', $lote->id)->lockForUpdate()->value('id') === null) {
                return null; // el lote se borró mientras tanto
            }

            $dispositivos = Dispositivo::with('lote.establecimiento.cuenta')
                ->where('lote_id', $lote->id)
                ->where('activo', true)
                ->orderBy('id')
                ->get();

            $salida = [];

            foreach ($dispositivos as $d) {
                $secuencia = (int) Dispositivo::where('id', $d->id)->value('ultima_secuencia') + 1;
                $lectura = $this->lecturaSimulada($escenario, $secuencia);

                [$estado, $cuerpo] = $recepcion->recibir($d, $lectura, true);

                $salida[] = [
                    'dispositivo_id' => $d->id,
                    'nombre' => $d->nombre,
                    'secuencia' => $secuencia,
                    'humedad_suelo_pct' => $lectura['humedad_suelo_pct'],
                    'estado' => $estado,
                    'creada' => $estado === 201,
                    'lectura_id' => $cuerpo['id'] ?? null,
                    'error' => $cuerpo['codigo'] ?? null,
                ];
            }

            return $salida;
        });

        if ($resultados === null) {
            return Respuesta::error('no_encontrado', 'Lote inexistente', 404);
        }

        if ($resultados === []) {
            return Respuesta::error('sin_sensores', 'El lote no tiene sensores activos para sincronizar', 422);
        }

        $creadas = count(array_filter($resultados, fn($r) => $r['creada']));

        Log::info('Sincronización simulada de sensores', ['lote_id' => $lote->id, 'escenario' => $escenario, 'creadas' => $creadas, 'sensores' => count($resultados)]);

        if ($creadas === 0) {
            return Respuesta::error('simulacion_fallida', 'No se pudo registrar ninguna lectura simulada', 409, ['resultados' => $resultados]);
        }

        $lote->refresh();

        return response()->json([
            'simulada' => true,
            'escenario' => $escenario,
            'lecturas_creadas' => $creadas,
            'resultados' => $resultados,
            'lote' => [
                'id' => $lote->id,
                'estado' => $lote->estado,
                'ultima_humedad_suelo_pct' => $lote->ultima_humedad_suelo_pct,
            ],
        ], 201);
    }

    /**
     * Valores de una lectura simulada. La humedad del suelo cae siempre dentro del rango del escenario según los mismos
     * umbrales que usa RecepcionLecturas::estado() (HUMEDAD_CRITICA / HUMEDAD_ADVERTENCIA), así «warning» y «critical»
     * producen de verdad ese estado en el lote.
     */
    private function lecturaSimulada(string $escenario, int $secuencia): array
    {
        $critica = (float) config('agrotech.humedad_critica');
        $advertencia = (float) config('agrotech.humedad_advertencia');

        [$min, $max, $tMin, $tMax] = match ($escenario) {
            'critical' => [max(1.0, $critica - 10), $critica - 0.5, 28, 38],
            'warning' => [$critica + 0.5, $advertencia - 0.5, 22, 32],
            default => [$advertencia + 5, min(95.0, $advertencia + 35), 12, 28],
        };

        $min = min($min, $max);

        return [
            'secuencia' => $secuencia,
            'humedad_suelo_pct' => mt_rand((int) round($min * 10), (int) round($max * 10)) / 10,
            'humedad_aire_pct' => mt_rand(300, 900) / 10,
            'temperatura_c' => mt_rand($tMin * 10, $tMax * 10) / 10,
            'precipitacion_mm' => 0,
            'medido_en' => now()->toIso8601String(),
        ];
    }

    public function index(Request $request, int $id): JsonResponse
    {
        $request->validate(['desde' => 'nullable|date', 'hasta' => 'nullable|date']);
        $lote = Lote::delContexto($this->contexto($request))->findOrFail($id);
        $consulta = Lectura::where('lote_id', $lote->id);

        if ($desde = $request->query('desde')) {
            $consulta->where('medido_en', '>=', Carbon::parse($desde)->utc());
        }

        if ($hasta = $request->query('hasta')) {
            $fin = Carbon::parse($hasta);
            $fin = strlen($hasta) === 10 ? $fin->endOfDay() : $fin;
            $consulta->where('medido_en', '<=', $fin->utc());
        }

        Log::debug('Historial de lecturas consultado', ['lote_id' => $lote->id, 'desde' => $desde, 'hasta' => $hasta]);

        return Respuesta::paginado($consulta->orderByDesc('medido_en')->paginate(Respuesta::porPagina($request)));
    }
}
