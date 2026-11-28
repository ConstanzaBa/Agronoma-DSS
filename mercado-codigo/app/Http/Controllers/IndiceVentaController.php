<?php

namespace App\Http\Controllers;

use App\Eventos\Evento;
use App\Eventos\PublicadorEventos;
use App\Models\ResultadoIndiceVenta;
use App\Proveedores\SilosCliente;
use App\Servicios\ActualizadorMercado;
use App\Servicios\CalculadorIndiceVenta;
use App\Support\Respuesta;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
     * - Clave nueva: consulta Silos, calcula, guarda (resultado + clave en la misma fila) y publica el evento → 201.
     * - Clave ya usada en este silo: devuelve el resultado guardado → 200, sin fila nueva ni evento.
     * - Clave ya usada en otro silo → 409.
     */
    public function store(
        Request $request,
        int $silo_id,
        SilosCliente $silos,
        ActualizadorMercado $actualizador,
        CalculadorIndiceVenta $calculador,
        PublicadorEventos $publicador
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

        $actualizador->asegurarHoy();

        try {
            // Un único INSERT guarda resultado y clave juntos; el índice único (cuenta_id, clave_idempotencia)
            // decide quién gana si dos pedidos con la misma clave llegan a la vez.
            $resultado = $calculador->calcular($resumen, $cuenta, $uid, $clave);
        } catch (UniqueConstraintViolationException $e) {
            $previo = $this->previo($cuenta, $clave);

            if (! $previo) {
                throw $e;
            }

            return $this->repetida($previo, $silo_id); // perdió la carrera: no publica evento
        }

        Log::info('Índice de venta calculado', ['silo_id' => $silo_id, 'puntaje' => $resultado['puntaje'], 'veredicto' => $resultado['veredicto']]);

        // Solo quien insertó la fila publica el evento: una vez por clave.
        $publicador->publicar('indice.venta', Evento::crear('indice_venta_calculado', [
            'silo_id' => $silo_id,
            'cuenta_id' => $cuenta,
            'establecimiento_id' => isset($resumen['establecimiento_id']) ? (int) $resumen['establecimiento_id'] : null,
            'usuario_id' => $uid,
            'puntaje' => $resultado['puntaje'],
            'veredicto' => $resultado['veredicto'],
        ]));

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
