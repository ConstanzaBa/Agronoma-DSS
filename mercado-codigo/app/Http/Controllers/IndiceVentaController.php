<?php

namespace App\Http\Controllers;

use App\Eventos\Evento;
use App\Eventos\Outbox;
use App\Models\ResultadoIndiceVenta;
use App\Proveedores\CampoCliente;
use App\Proveedores\SilosCliente;
use App\Servicios\ActualizadorMercado;
use App\Servicios\CalculadorIndiceVenta;
use App\Support\Respuesta;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class IndiceVentaController extends Controller
{
    /**
     * GET: consulta pura. Devuelve el último índice ya calculado para el silo y la cuenta.
     * No llama a Silos, no calcula, no guarda y no publica eventos.
     */
    public function show(Request $request, int $silo_id): JsonResponse
    {
        $ultimo = ResultadoIndiceVenta::deCuenta($request->attributes->get('cuenta_id'), $request->attributes->get('usuario_id'))
            ->where('silo_id', $silo_id)
            ->orderByDesc('calculado_en')
            ->orderByDesc('id')
            ->first();

        if (! $ultimo) {
            return Respuesta::error('sin_datos', 'Todavía no se calculó un índice de venta para este silo', 404);
        }

        return response()->json([
            'silo_id' => $ultimo->silo_id,
            'puntaje' => $ultimo->puntaje,
            'veredicto' => $ultimo->veredicto,
            'reglas_aplicadas' => $ultimo->reglas_aplicadas,
            'calculado_en' => $ultimo->calculado_en->toIso8601String(),
        ]);
    }

    /**
     * POST: comando explícito e idempotente por (cuenta, clave_idempotencia).
     * - Clave nueva: consulta Silos, calcula, guarda (resultado + clave + evento de salida en una transacción) → 201.
     *   Nunca espera a los proveedores externos de precios: si falta el dato de hoy se actualiza después de responder.
     *   Si Silos no informa un `establecimiento_id` entero ≥ 1 responde 503 sin guardar nada (el evento exige ese dato).
     * - Clave ya usada en este silo: devuelve el resultado guardado → 200, sin fila nueva ni evento.
     * - Clave ya usada en otro silo → 409.
     */
    public function store(
        Request $request,
        int $silo_id,
        SilosCliente $silos,
        CampoCliente $campo,
        ActualizadorMercado $actualizador,
        CalculadorIndiceVenta $calculador,
        Outbox $outbox
    ): JsonResponse {
        $datos = $request->validate(['clave_idempotencia' => 'required|uuid']);
        $clave = strtolower($datos['clave_idempotencia']);
        $uid = $request->attributes->get('usuario_id');
        $cuenta = $request->attributes->get('cuenta_id');

        // Repetición ya conocida: se responde antes de tocar Silos, precios o eventos.
        if ($previo = $this->previo($cuenta, $clave)) {
            return $this->repetida($previo, $silo_id);
        }

        try {
            $resumen = $silos->resumen($silo_id);
        } catch (\Throwable $e) {
            Log::error('No se pudo consultar silos', ['silo_id' => $silo_id, 'error' => $e->getMessage()]);

            return Respuesta::error('servicio_no_disponible', 'El servicio de silos no responde', 503);
        }

        // La pertenencia la decide la cuenta del silo según Silos, nunca un dato del cliente (otra cuenta → 404).
        if (! $resumen || (int) ($resumen['cuenta_id'] ?? 0) !== $cuenta) {
            return Respuesta::error('no_encontrado', 'Recurso inexistente', 404);
        }

        // El evento `indice_venta_calculado` exige el establecimiento del silo. Sin un entero ≥ 1 de Silos no se
        // calcula, no se guarda el índice y no se genera un evento inválido: 503 y el cliente reintenta con la misma clave.
        $establecimientoId = $this->establecimientoValido($resumen['establecimiento_id'] ?? null);

        if ($establecimientoId === null) {
            Log::error('Silos no devolvió un establecimiento_id válido', ['silo_id' => $silo_id]);

            return Respuesta::error('servicio_no_disponible', 'El servicio de silos no devolvió el establecimiento del silo', 503);
        }

        // B-14: el límite de humedad es el del cultivo del silo según Campo (autoridad del catálogo). Se consulta
        // aquí, antes de la transacción: ninguna llamada HTTP corre con un bloqueo de la base abierto. Si Campo no
        // responde (y no hay copia previa) no se calcula con otro límite ni se guarda nada: 503, y el cliente
        // reintenta con la misma clave. Sin cultivo, o con cultivo sin límite, se usa HUMEDAD_GRANO_MAX.
        $humedadMax = null;

        if (! empty($resumen['tipo_cultivo_id'])) {
            try {
                $humedadMax = $campo->limiteHumedad((int) $resumen['tipo_cultivo_id']);
            } catch (\Throwable $e) {
                Log::error('No se pudo consultar el catálogo de cultivos en Campo', ['silo_id' => $silo_id, 'error' => $e->getMessage()]);

                return Respuesta::error('servicio_no_disponible', 'El catálogo de cultivos no responde', 503);
            }
        }

        // Este POST nunca espera a granos.ar ni a DolarAPI, ni siquiera en arranque en frío: se usa siempre la rama
        // diferida de ActualizadorMercado (`true` = «tratar como si hubiera dato guardado»). Si falta el dato de hoy se
        // actualiza DESPUÉS de enviar la respuesta, con el mismo lock, enfriamiento y circuit breaker de siempre. El
        // cálculo usa lo que haya guardado en este momento. `MERCADO_ACTUALIZACION_EN_LECTURA=desactivada` sigue
        // siendo respetada (no actualiza nada; lo hace solo el cron).
        $actualizador->paraLectura(true);

        try {
            // Un único INSERT guarda resultado y clave juntos; el índice único (cuenta_id, clave_idempotencia)
            // decide quién gana si dos pedidos con la misma clave llegan a la vez. El evento de salida se guarda
            // en la misma transacción: quien pierde la carrera hace rollback y no deja ninguna fila de outbox.
            $resultado = DB::transaction(function () use ($calculador, $outbox, $resumen, $cuenta, $uid, $clave, $silo_id, $humedadMax, $establecimientoId) {
                $r = $calculador->calcular($resumen, $cuenta, $uid, $clave, $humedadMax);

                $outbox->registrar('indice.venta', Evento::crear('indice_venta_calculado', [
                    'silo_id' => $silo_id,
                    'cuenta_id' => $cuenta,
                    'establecimiento_id' => $establecimientoId,   // entero ≥ 1, validado arriba
                    'actor_usuario_id' => $uid !== null ? (int) $uid : null,   // quien calculó el índice
                    'destinatario_usuario_id' => null,                         // Alertas la dirige a la cuenta y a la estancia
                    'puntaje' => $r['puntaje'],
                    'veredicto' => $r['veredicto'],
                ]));

                return $r;
            });
        } catch (UniqueConstraintViolationException $e) {
            $previo = $this->previo($cuenta, $clave);

            if (! $previo) {
                throw $e;
            }

            return $this->repetida($previo, $silo_id); // perdió la carrera: no publica evento
        }

        Log::info('Índice de venta calculado', ['silo_id' => $silo_id, 'puntaje' => $resultado['puntaje'], 'veredicto' => $resultado['veredicto']]);

        return response()->json($resultado, 201);
    }

    public function historial(Request $request, int $silo_id): JsonResponse
    {
        $pagina = ResultadoIndiceVenta::deCuenta($request->attributes->get('cuenta_id'), $request->attributes->get('usuario_id'))
            ->where('silo_id', $silo_id)
            ->orderByDesc('calculado_en')
            ->orderByDesc('id')
            ->paginate(Respuesta::porPagina($request));

        return Respuesta::paginado($pagina);
    }

    /** `establecimiento_id` según Silos: entero ≥ 1 (se tolera un entero decimal en texto). Cualquier otra cosa → null. */
    private function establecimientoValido(mixed $valor): ?int
    {
        if (is_string($valor) && $valor !== '' && ctype_digit($valor)) {
            $valor = (int) $valor;
        }

        return is_int($valor) && $valor >= 1 ? $valor : null;
    }

    private function previo(int $cuenta, string $clave): ?ResultadoIndiceVenta
    {
        return ResultadoIndiceVenta::where('cuenta_id', $cuenta)->where('clave_idempotencia', $clave)->first();
    }

    /** Repetición reconocida: mismo cuerpo que la primera respuesta, 200, sin efectos. */
    private function repetida(ResultadoIndiceVenta $previo, int $silo_id): JsonResponse
    {
        if ((int) $previo->silo_id !== $silo_id) {
            return Respuesta::error('conflicto', 'La clave de idempotencia ya se usó en otro silo', 409);
        }

        Log::info('Reintento de índice de venta ignorado', ['silo_id' => $silo_id, 'resultado_id' => $previo->id]);

        return response()->json([
            'silo_id' => $previo->silo_id,
            'puntaje' => $previo->puntaje,
            'veredicto' => $previo->veredicto,
            'reglas_aplicadas' => $previo->reglas_aplicadas,
            'calculado_en' => $previo->calculado_en->toIso8601String(),
        ], 200);
    }
}
