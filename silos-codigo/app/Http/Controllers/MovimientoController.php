<?php

namespace App\Http\Controllers;

use App\Models\Movimiento;
use App\Models\Silo;
use App\Servicios\StockSilo;
use App\Support\Respuesta;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MovimientoController extends Controller
{
    public function __construct(private StockSilo $stock) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $request->validate(['desde' => 'nullable|date_format:Y-m-d', 'hasta' => 'nullable|date_format:Y-m-d']);
        $silo = Silo::visiblesPara($request)->findOrFail($id);
        $consulta = Movimiento::where('silo_id', $silo->id);

        if ($desde = $request->query('desde')) {
            $consulta->where('fecha_movimiento', '>=', $desde);
        }

        if ($hasta = $request->query('hasta')) {
            $consulta->where('fecha_movimiento', '<=', $hasta);
        }

        return Respuesta::paginado(
            $consulta->orderByDesc('fecha_movimiento')->orderByDesc('id')->paginate(Respuesta::porPagina($request))
        );
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $uid = $request->attributes->get('usuario_id');
        $datos = $request->validate([
            'direccion' => 'required|in:in,out',
            'toneladas' => 'required|numeric|min:0.01|max:99999999',
            'fecha_movimiento' => 'required|date_format:Y-m-d|before_or_equal:today',
            'observacion' => 'nullable|string|max:255',
            'clave_idempotencia' => 'required|uuid',
        ]);
        $toneladas = round((float) $datos['toneladas'], 2);
        $observacion = $this->normalizarObservacion($datos['observacion'] ?? null);

        // La operación que representa la clave de idempotencia (lo mismo que se guardaría en la fila).
        $operacion = [
            'direccion' => $datos['direccion'],
            'toneladas' => $toneladas,
            'fecha_movimiento' => $datos['fecha_movimiento'],
            'observacion' => $observacion,
            'anula_movimiento_id' => null,
        ];

        try {
            [$estado, $cuerpo] = DB::transaction(function () use ($request, $id, $uid, $datos, $toneladas, $observacion, $operacion) {
                // 1) Bloqueo de la fila del silo: los demás movimientos del mismo silo esperan acá.
                // El alcance (cuenta y, para empleados, estancia) se aplica en la misma consulta del bloqueo.
                $silo = Silo::visiblesPara($request)->where('id', $id)->lockForUpdate()->firstOrFail();

                // 2) Idempotencia: la misma clave con la misma operación devuelve el movimiento ya registrado;
                // con otra operación o en otro silo → 409. (Solo lectura: un reintento no modifica nada.)
                $previo = Movimiento::where('clave_idempotencia', $datos['clave_idempotencia'])->first();

                if ($previo) {
                    return $this->resolverReintento($previo, $silo, $operacion);
                }

                // 3) DT-12: un silo dado de baja no admite movimientos nuevos.
                if ($silo->estaDadoDeBaja()) {
                    return [422, ['codigo' => 'silo_dado_de_baja', 'mensaje' => 'El silo está dado de baja']];
                }

                // 4) Reglas de negocio con el stock real, ya bajo bloqueo.
                if ($rechazo = $this->rechazoFisico($silo, $datos['direccion'], $toneladas)) {
                    return $rechazo;
                }

                $stock = $this->stock->calcular($silo->id)['stock_tn'];

                // 5) Registro y fecha de almacenamiento.
                $movimiento = Movimiento::create([
                    'silo_id' => $silo->id,
                    'usuario_id' => $uid,
                    'direccion' => $datos['direccion'],
                    'toneladas' => $toneladas,
                    'fecha_movimiento' => $datos['fecha_movimiento'],
                    'observacion' => $observacion,
                    'clave_idempotencia' => $datos['clave_idempotencia'],
                ]);

                $nuevoStock = $datos['direccion'] === 'in' ? round($stock + $toneladas, 2) : round($stock - $toneladas, 2);
                $this->actualizarAlmacenadoDesde($silo, $datos['direccion'], $datos['fecha_movimiento'], $nuevoStock);

                Log::info('Movimiento registrado', [
                    'silo_id' => $silo->id,
                    'direccion' => $datos['direccion'],
                    'toneladas' => $toneladas,
                    'stock_tn' => $nuevoStock,
                ]);

                return [201, $movimiento];
            });
        } catch (UniqueConstraintViolationException $e) {
            Log::warning('Clave de idempotencia repetida en otro silo', ['clave' => $datos['clave_idempotencia']]);

            return $this->conflictoOtroSilo();
        }

        return response()->json($cuerpo, $estado);
    }

    /**
     * Corrección mediante contramovimiento vinculado (solo admin). El movimiento original no se toca: se registra uno de
     * dirección opuesta, misma cantidad y fecha de hoy (UTC), con `anula_movimiento_id` apuntando al original.
     * Rechaza: silo dado de baja, anular una anulación o anular dos veces el mismo movimiento (422 movimiento_no_anulable),
     * y lo que físicamente no cabe (stock_insuficiente / capacidad_excedida), igual que un movimiento normal.
     */
    public function anular(Request $request, int $id, int $mid): JsonResponse
    {
        $uid = $request->attributes->get('usuario_id');
        $datos = $request->validate([
            'observacion' => 'nullable|string|max:255',
            'clave_idempotencia' => 'required|uuid',
        ]);
        $observacion = $this->normalizarObservacion($datos['observacion'] ?? null);

        try {
            [$estado, $cuerpo] = DB::transaction(function () use ($request, $id, $mid, $uid, $datos, $observacion) {
                // 1) Mismo bloqueo por silo que los movimientos (y que la baja).
                $silo = Silo::visiblesPara($request)->where('id', $id)->lockForUpdate()->firstOrFail();

                // El movimiento debe ser de este silo (ajeno o inexistente → 404).
                $original = Movimiento::where('silo_id', $silo->id)->where('id', $mid)->firstOrFail();

                $direccion = $original->direccion === 'in' ? 'out' : 'in';
                $toneladas = round((float) $original->toneladas, 2);

                // La fecha la fija el servidor (hoy): no forma parte de la operación que se compara en un reintento.
                $operacion = [
                    'direccion' => $direccion,
                    'toneladas' => $toneladas,
                    'fecha_movimiento' => null,
                    'observacion' => $observacion,
                    'anula_movimiento_id' => (int) $original->id,
                ];

                // 2) Idempotencia (igual que en los movimientos).
                $previo = Movimiento::where('clave_idempotencia', $datos['clave_idempotencia'])->first();

                if ($previo) {
                    return $this->resolverReintento($previo, $silo, $operacion);
                }

                // 3) DT-12.
                if ($silo->estaDadoDeBaja()) {
                    return [422, ['codigo' => 'silo_dado_de_baja', 'mensaje' => 'El silo está dado de baja']];
                }

                // 4) Una anulación no se anula, y un movimiento se anula una sola vez.
                if ($original->anula_movimiento_id !== null) {
                    return [422, [
                        'codigo' => 'movimiento_no_anulable',
                        'mensaje' => 'No se puede anular una anulación',
                        'detalles' => ['motivo' => 'es_anulacion'],
                    ]];
                }

                if (Movimiento::where('anula_movimiento_id', $original->id)->exists()) {
                    return $this->yaAnulado();
                }

                // 5) Límites físicos con el stock real bajo bloqueo.
                if ($rechazo = $this->rechazoFisico($silo, $direccion, $toneladas)) {
                    return $rechazo;
                }

                $stock = $this->stock->calcular($silo->id)['stock_tn'];
                $fecha = now()->utc()->format('Y-m-d');

                // 6) Registro del contramovimiento.
                $movimiento = Movimiento::create([
                    'silo_id' => $silo->id,
                    'usuario_id' => $uid,
                    'direccion' => $direccion,
                    'toneladas' => $toneladas,
                    'fecha_movimiento' => $fecha,
                    'observacion' => $observacion,
                    'clave_idempotencia' => $datos['clave_idempotencia'],
                    'anula_movimiento_id' => $original->id,
                ]);

                $nuevoStock = $direccion === 'in' ? round($stock + $toneladas, 2) : round($stock - $toneladas, 2);
                $this->actualizarAlmacenadoDesde($silo, $direccion, $fecha, $nuevoStock);

                Log::info('Movimiento anulado por contramovimiento', [
                    'silo_id' => $silo->id,
                    'movimiento_id' => $original->id,
                    'contramovimiento_id' => $movimiento->id,
                    'stock_tn' => $nuevoStock,
                ]);

                return [201, $movimiento];
            });
        } catch (UniqueConstraintViolationException $e) {
            // Dos causas posibles: la clave ya existe (en otro silo) o el movimiento ya tiene su anulación.
            if (Movimiento::where('clave_idempotencia', $datos['clave_idempotencia'])->exists()) {
                Log::warning('Clave de idempotencia repetida en otro silo', ['clave' => $datos['clave_idempotencia']]);

                return $this->conflictoOtroSilo();
            }

            [$estado, $cuerpo] = $this->yaAnulado();
        }

        return response()->json($cuerpo, $estado);
    }

    /**
     * Reintento con una clave ya registrada. Se compara la operación normalizada (no el usuario):
     * otro silo → 409 (motivo otro_silo); otra operación → 409 (motivo otra_operacion); la misma → 200 con el original.
     *
     * @return array{0:int,1:mixed}
     */
    private function resolverReintento(Movimiento $previo, Silo $silo, array $operacion): array
    {
        if ((int) $previo->silo_id !== (int) $silo->id) {
            return [409, [
                'codigo' => 'conflicto',
                'mensaje' => 'La clave de idempotencia ya se usó en otro silo',
                'detalles' => ['motivo' => 'otro_silo'],
            ]];
        }

        if (! $this->mismaOperacion($previo, $operacion)) {
            Log::warning('Clave de idempotencia reutilizada con otra operación', ['movimiento_id' => $previo->id, 'silo_id' => $silo->id]);

            return [409, [
                'codigo' => 'conflicto',
                'mensaje' => 'La clave de idempotencia ya se usó con otra operación',
                'detalles' => ['motivo' => 'otra_operacion'],
            ]];
        }

        Log::info('Reintento de movimiento ignorado', ['movimiento_id' => $previo->id]);

        return [200, $previo];
    }

    /** `fecha_movimiento` null en $operacion = no se compara (la fija el servidor, como en las anulaciones). */
    private function mismaOperacion(Movimiento $m, array $op): bool
    {
        return $m->direccion === $op['direccion']
            && abs(round((float) $m->toneladas, 2) - (float) $op['toneladas']) < 0.005
            && ($op['fecha_movimiento'] === null || $m->fecha_movimiento->format('Y-m-d') === $op['fecha_movimiento'])
            && $this->normalizarObservacion($m->observacion) === $op['observacion']
            && ($m->anula_movimiento_id === null ? null : (int) $m->anula_movimiento_id) === $op['anula_movimiento_id'];
    }

    private function normalizarObservacion(?string $observacion): ?string
    {
        $observacion = $observacion === null ? null : trim($observacion);

        return $observacion === '' ? null : $observacion;
    }

    /**
     * Límites físicos (ya bajo bloqueo): una salida no supera el stock y una entrada no supera la capacidad.
     *
     * @return array{0:int,1:array}|null  null = se puede registrar
     */
    private function rechazoFisico(Silo $silo, string $direccion, float $toneladas): ?array
    {
        $stock = $this->stock->calcular($silo->id)['stock_tn'];

        if ($direccion === 'out' && $toneladas > $stock) {
            Log::warning('Salida rechazada por stock insuficiente', ['silo_id' => $silo->id, 'pedido_tn' => $toneladas, 'stock_tn' => $stock]);

            return [422, [
                'codigo' => 'stock_insuficiente',
                'mensaje' => 'La salida supera el stock del silo',
                'detalles' => ['stock_tn' => $stock],
            ]];
        }

        if ($direccion === 'in' && round($stock + $toneladas, 2) > (float) $silo->capacidad_tn) {
            Log::warning('Entrada rechazada por capacidad', ['silo_id' => $silo->id, 'pedido_tn' => $toneladas, 'stock_tn' => $stock]);

            return [422, [
                'codigo' => 'capacidad_excedida',
                'mensaje' => 'La entrada supera la capacidad del silo',
                'detalles' => ['stock_tn' => $stock, 'capacidad_tn' => (float) $silo->capacidad_tn],
            ]];
        }

        return null;
    }

    private function actualizarAlmacenadoDesde(Silo $silo, string $direccion, string $fecha, float $nuevoStock): void
    {
        if ($direccion === 'in' && $silo->almacenado_desde === null) {
            $silo->update(['almacenado_desde' => $fecha]);
        } elseif ($nuevoStock <= 0) {
            $silo->update(['almacenado_desde' => null]);
        }
    }

    private function conflictoOtroSilo(): JsonResponse
    {
        return Respuesta::error('conflicto', 'La clave de idempotencia ya se usó en otro silo', 409, ['motivo' => 'otro_silo']);
    }

    /** @return array{0:int,1:array} */
    private function yaAnulado(): array
    {
        return [422, [
            'codigo' => 'movimiento_no_anulable',
            'mensaje' => 'El movimiento ya fue anulado',
            'detalles' => ['motivo' => 'ya_anulado'],
        ]];
    }
}
