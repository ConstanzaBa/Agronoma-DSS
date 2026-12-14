<?php

namespace App\Http\Controllers;

use App\Eventos\Evento;
use App\Eventos\Outbox;
use App\Excepciones\CampoNoDisponible;
use App\Models\Medicion;
use App\Models\Silo;
use App\Servicios\StockSilo;
use App\Servicios\ValidadorCultivo;
use App\Servicios\ValidadorEstancia;
use App\Support\Respuesta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class SiloController extends Controller
{
    private function reglas(): array
    {
        return [
            'nombre' => 'required|string|max:80',
            'tipo' => 'required|in:silo,silobolsa',
            'capacidad_tn' => 'required|numeric|gt:0|max:99999999',
            'tipo_cultivo_id' => 'nullable|integer|min:1',
            'temperatura_limite_c' => 'nullable|numeric|between:-50,99.9',
        ];
    }

    /**
     * Confirma con Campo que la estancia es de la cuenta del Gateway (nunca la del body).
     * null = pertenece, se puede continuar; si no, la respuesta de error y no se toca el silo.
     */
    private function verificarEstancia(Request $request, int $establecimientoId): ?JsonResponse
    {
        $cuenta = (int) $request->attributes->get('cuenta_id');

        try {
            if (app(ValidadorEstancia::class)->pertenece($establecimientoId, $cuenta)) {
                return null;
            }
        } catch (CampoNoDisponible $e) {
            return Respuesta::error('servicio_no_disponible', 'No se pudo validar el establecimiento con Campo', 503);
        }

        Log::warning('Establecimiento que no pertenece a la cuenta', ['establecimiento_id' => $establecimientoId, 'cuenta_id' => $cuenta, 'usuario_id' => $request->attributes->get('usuario_id')]);

        return Respuesta::error('establecimiento_invalido', 'El establecimiento no pertenece a tu cuenta', 422, ['establecimiento_id' => ['El establecimiento no pertenece a tu cuenta']]);
    }

    /**
     * B-14. Campo es la autoridad del catálogo de cultivos. null = el cultivo existe (o no se envió uno), se puede
     * continuar; si no, la respuesta de error y no se toca el silo. Distingue dato inválido (422) de Campo no
     * disponible (503). Se llama siempre fuera de las transacciones de Silos.
     */
    private function verificarCultivo(?int $tipoCultivoId): ?JsonResponse
    {
        if ($tipoCultivoId === null) {
            return null;
        }

        try {
            if (app(ValidadorCultivo::class)->existe($tipoCultivoId)) {
                return null;
            }
        } catch (CampoNoDisponible $e) {
            return Respuesta::error('servicio_no_disponible', 'No se pudo validar el cultivo con Campo', 503);
        }

        return Respuesta::error('cultivo_invalido', 'El tipo de cultivo no existe', 422, ['tipo_cultivo_id' => ['El tipo de cultivo no existe']]);
    }

    private function buscar(Request $request, int $id): Silo
    {
        return Silo::visiblesPara($request)->findOrFail($id); // otra cuenta/estancia → 404
    }

    /**
     * GET /silos/{id}/mediciones?desde=YYYY-MM-DD&hasta=YYYY-MM-DD: historial de humedad y temperatura (orden ascendente).
     * Sin parámetros: últimos 15 días. Rango máximo 92 días. Mismo aislamiento por cuenta/estancia que el resto (otro silo → 404).
     */
    public function historialMediciones(Request $request, int $id): JsonResponse
    {
        $silo = $this->buscar($request, $id);
        $datos = $request->validate(['desde' => 'nullable|date_format:Y-m-d', 'hasta' => 'nullable|date_format:Y-m-d|after_or_equal:desde']);

        $hasta = isset($datos['hasta']) ? Carbon::parse($datos['hasta'], 'UTC')->endOfDay() : now()->utc();
        $desde = isset($datos['desde']) ? Carbon::parse($datos['desde'], 'UTC')->startOfDay() : $hasta->copy()->subDays(15);

        if ($desde->diffInDays($hasta) > 92) {
            return Respuesta::error('rango_excedido', 'El rango máximo es de 92 días', 422);
        }

        $filas = Medicion::where('silo_id', $silo->id)->whereBetween('medido_en', [$desde, $hasta])->orderBy('medido_en')->get();

        return response()->json([
            'silo_id' => $silo->id,
            'desde' => $desde->toJSON(),
            'hasta' => $hasta->toJSON(),
            'temperatura_limite_c' => $silo->temperatura_limite_c,
            'total' => $filas->count(),
            'mediciones' => $filas->map(fn($m) => [
                'medido_en' => $m->medido_en->toJSON(),
                'humedad_grano_pct' => $m->humedad_grano_pct,
                'temperatura_nucleo_c' => $m->temperatura_nucleo_c,
            ])->values(),
        ]);
    }

    /** DT-12: un silo dado de baja sigue consultable pero no admite modificaciones, mediciones ni movimientos. */
    private function errorBaja(): JsonResponse
    {
        return Respuesta::error('silo_dado_de_baja', 'El silo está dado de baja', 422);
    }

    public function index(Request $request): JsonResponse
    {
        $consulta = Silo::visiblesPara($request);

        // Las bajas se excluyen por defecto; solo el administrador puede incluirlas (incluir_bajas=1).
        if (! ($request->attributes->get('es_admin') && $request->boolean('incluir_bajas'))) {
            $consulta->activos();
        }

        // El empleado ya está acotado a su estancia; el filtro solo aplica al admin.
        if ($request->attributes->get('es_admin') && $request->filled('establecimiento_id')) {
            $consulta->where('establecimiento_id', (int) $request->query('establecimiento_id'));
        }

        return Respuesta::paginado($consulta->orderBy('nombre')->paginate(Respuesta::porPagina($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglas() + ['establecimiento_id' => 'required|integer|min:1']);
        $datos['temperatura_limite_c'] = $datos['temperatura_limite_c'] ?? 25;
        $uid = $request->attributes->get('usuario_id');

        if ($rechazo = $this->verificarEstancia($request, (int) $datos['establecimiento_id'])) {
            return $rechazo;
        }

        if ($rechazo = $this->verificarCultivo(isset($datos['tipo_cultivo_id']) ? (int) $datos['tipo_cultivo_id'] : null)) {
            return $rechazo;
        }

        // La cuenta sale de la identidad del Gateway, nunca del body (solo admin llega aquí).
        $cuenta = $request->attributes->get('cuenta_id');

        $silo = Silo::create($datos + ['cuenta_id' => $cuenta, 'usuario_id' => $uid]);
        Log::info('Silo creado', ['id' => $silo->id, 'cuenta_id' => $cuenta, 'usuario_id' => $uid, 'tipo' => $silo->tipo]);

        return response()->json($silo, 201);
    }

    public function show(Request $request, int $id, StockSilo $stock): JsonResponse
    {
        $silo = $this->buscar($request, $id);

        return response()->json($silo->toArray() + $stock->calcular($silo->id));
    }
    public function update(Request $request, int $id, StockSilo $stock): JsonResponse
    {
        $silo = $this->buscar($request, $id);

        // Antes de validar y de llamar a Campo: un silo dado de baja no se edita.
        if ($silo->estaDadoDeBaja()) {
            return $this->errorBaja();
        }

        $datos = $request->validate($this->reglas());

        // Si no se envía el límite de temperatura (o viene null), se conserva el actual:
        // no se vuelve a aplicar el valor por defecto.
        if (($datos['temperatura_limite_c'] ?? null) === null) {
            unset($datos['temperatura_limite_c']);
        }

        // La estancia del silo no se cambia al editar (se ignora cualquier establecimiento_id del body);
        // se reconfirma con Campo la estancia ya guardada antes de modificar (fuera de la transacción:
        // no se mantiene el bloqueo mientras se espera a Campo).
        if ($rechazo = $this->verificarEstancia($request, (int) $silo->establecimiento_id)) {
            return $rechazo;
        }

        // Solo se consulta a Campo si el cultivo cambia: reenviar el que ya tiene el silo no depende de Campo.
        $cultivo = isset($datos['tipo_cultivo_id']) ? (int) $datos['tipo_cultivo_id'] : null;

        if ($cultivo !== null && $cultivo !== (int) $silo->tipo_cultivo_id && ($rechazo = $this->verificarCultivo($cultivo))) {
            return $rechazo;
        }

        // Misma estrategia que los movimientos: se bloquea la fila del silo y, bajo bloqueo, se calcula el
        // stock real. Así un movimiento simultáneo no puede dejar capacidad_tn < stock.
        return DB::transaction(function () use ($request, $id, $datos, $stock) {
            $silo = Silo::visiblesPara($request)->where('id', $id)->lockForUpdate()->firstOrFail();

            if ($silo->estaDadoDeBaja()) {
                return $this->errorBaja();   // la baja pudo confirmarse mientras se esperaba a Campo
            }

            $capacidad = round((float) $datos['capacidad_tn'], 2);

            if ($capacidad !== round((float) $silo->capacidad_tn, 2)) {
                $actual = $stock->calcular($silo->id)['stock_tn'];

                if ($capacidad < $actual) {
                    Log::warning('Edición rechazada: capacidad menor al stock', ['silo_id' => $silo->id, 'capacidad_tn' => $capacidad, 'stock_tn' => $actual]);

                    return Respuesta::error('capacidad_menor_al_stock', 'La capacidad no puede ser menor al stock actual del silo', 422, [
                        'stock_tn' => $actual,
                        'capacidad_tn' => $capacidad,
                    ]);
                }
            }

            $silo->update($datos);
            Log::info('Silo editado', ['id' => $silo->id]);

            return response()->json($silo);
        });
    }

    public function mediciones(Request $request, int $id, Outbox $outbox): JsonResponse
    {
        $silo = $this->buscar($request, $id);

        if ($silo->estaDadoDeBaja()) {
            return $this->errorBaja();
        }

        $datos = $request->validate([
            'humedad_grano_pct' => 'required|numeric|between:0,99.99',
            'temperatura_nucleo_c' => 'required|numeric|between:-50,99.9',
        ]);

        // Quien registra la medición (actor); el creador del silo ya no viaja en el evento (era el `usuario_id` ambiguo).
        $actor = (int) $request->attributes->get('usuario_id');
        $medidoEn = Evento::ahora();   // se fija antes de crear el evento: medido_en <= ocurrido_en
        // Mismo instante en el silo, con precisión de segundos (el evento conserva los microsegundos).
        $medidoEnSilo = Carbon::parse($medidoEn)->utc()->format('Y-m-d H:i:s');

        // La medición y su evento se confirman juntos (B-04); la entrega a Alertas ocurre después de responder (B-05).
        // Se bloquea la fila para no medir un silo que se da de baja al mismo tiempo (la baja toma el mismo bloqueo).
        $resultado = DB::transaction(function () use ($request, $id, $datos, $outbox, $actor, $medidoEn, $medidoEnSilo) {
            $silo = Silo::visiblesPara($request)->where('id', $id)->lockForUpdate()->firstOrFail();

            if ($silo->estaDadoDeBaja()) {
                return $this->errorBaja();
            }

            $silo->update($datos + ['medido_en' => $medidoEnSilo]);
            Medicion::create([
                'silo_id' => $silo->id,
                'usuario_id' => $actor,
                'humedad_grano_pct' => $datos['humedad_grano_pct'],
                'temperatura_nucleo_c' => $datos['temperatura_nucleo_c'],
                'medido_en' => $medidoEnSilo,
            ]);

            $outbox->registrar('silo.temperatura', Evento::crear('silo_temperatura', [
                'silo_id' => $silo->id,
                'cuenta_id' => $silo->cuenta_id,
                'establecimiento_id' => $silo->establecimiento_id,
                'actor_usuario_id' => $actor,
                'destinatario_usuario_id' => null,   // Alertas la dirige a la cuenta y a la estancia
                'temperatura_nucleo_c' => (float) $silo->temperatura_nucleo_c,
                'temperatura_limite_c' => (float) $silo->temperatura_limite_c,
                'medido_en' => $medidoEn,
            ]));

            return $silo;
        });

        if ($resultado instanceof JsonResponse) {
            return $resultado;
        }

        Log::info('Medición registrada', ['silo_id' => $resultado->id, 'temperatura_nucleo_c' => $resultado->temperatura_nucleo_c]);

        return response()->json($resultado);
    }

    /**
     * DT-12. Baja lógica (solo admin; no llama a Campo). Bajo el bloqueo de la fila: si ya está de baja responde 200 sin
     * cambiar nada (idempotente); si tiene stock > 0 → 422 silo_con_stock; si no, marca `dado_de_baja_en`.
     * No se borra ninguna fila: silo, movimientos, mediciones y eventos quedan como historial.
     */
    public function destroy(Request $request, int $id, StockSilo $stock): JsonResponse
    {
        return DB::transaction(function () use ($request, $id, $stock) {
            $silo = Silo::visiblesPara($request)->where('id', $id)->lockForUpdate()->firstOrFail();

            if ($silo->estaDadoDeBaja()) {
                return response()->json($silo);
            }

            $actual = $stock->calcular($silo->id)['stock_tn'];

            if ($actual > 0) {
                Log::warning('Baja rechazada: el silo tiene stock', ['silo_id' => $silo->id, 'stock_tn' => $actual]);

                return Respuesta::error('silo_con_stock', 'No se puede dar de baja un silo con stock', 422, ['stock_tn' => $actual]);
            }

            $silo->update(['dado_de_baja_en' => now()->utc()->format('Y-m-d H:i:s')]);
            Log::info('Silo dado de baja', ['id' => $silo->id, 'cuenta_id' => $silo->cuenta_id, 'usuario_id' => $request->attributes->get('usuario_id')]);

            return response()->json($silo);
        });
    }

    public function stock(Request $request, int $id, StockSilo $stock): JsonResponse
    {
        $silo = $this->buscar($request, $id);
        $calculo = $stock->calcular($silo->id);

        return response()->json([
            'silo_id' => $silo->id,
            'capacidad_tn' => $silo->capacidad_tn,
            'ocupacion_pct' => round($calculo['stock_tn'] / $silo->capacidad_tn * 100, 1),
        ] + $calculo);
    }
}
