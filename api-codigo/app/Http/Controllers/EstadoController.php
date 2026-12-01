<?php

namespace App\Http\Controllers;

use App\Servicios\CircuitBreaker;
use App\Servicios\ClienteServicios;
use App\Support\Respuesta;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response as RespuestaHttp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Informe de diagnóstico (no es una sonda de balanceador: para eso están /health/live y /health/ready).
 * Combina el estado del propio Gateway (configuración y caché local) con un ping a /health/ready de cada
 * servicio y el estado del circuito LOCAL de esta instancia.
 */
class EstadoController extends Controller
{
    private const ALCANCE = 'Ping a /health/ready de cada servicio (sin secreto) y estado del circuito local de esta instancia. '
        . 'No verifica el flujo autenticado, el secreto compartido ni la lógica de negocio.';

    /** Claves del /health/ready de los servicios que se informan (solo valores escalares y cortos). */
    private const DETALLE_PERMITIDO = ['estado', 'base', 'jobs_pendientes'];

    public function __construct(private ClienteServicios $clientes) {}

    public function show(Request $request): JsonResponse
    {
        // El estado interno de la plataforma no es para el administrador de una cuenta cliente (rol=admin):
        // solo se habilita si el operador lo activa explícitamente.
        if (! config('servicios.estado_para_admins')) {
            return Respuesta::error('sin_permiso', 'Esta operación no está habilitada', 403);
        }

        $idSolicitud = (string) $request->attributes->get('id_solicitud', '');
        $nombres = array_keys(config('servicios.servicios'));

        $respuestas = Http::pool(function (Pool $pool) use ($nombres, $idSolicitud) {
            $pedidos = [];

            foreach ($nombres as $nombre) {
                $pedido = $pool->as($nombre)->timeout(3);

                if ($idSolicitud !== '') {
                    $pedido = $pedido->withHeaders(['X-Request-Id' => $idSolicitud]);
                }

                $pedidos[] = $pedido->get($this->clientes->base($nombre) . '/health/ready');
            }

            return $pedidos;
        });

        $servicios = [];

        foreach ($nombres as $nombre) {
            $r = $respuestas[$nombre] ?? null;
            $circuito = (new CircuitBreaker($nombre))->estado();
            $circuitos = [$circuito];
            $extra = [];

            if ($nombre === 'auth') {
                $publico = (new CircuitBreaker('auth:publico'))->estado();
                $circuitos[] = $publico;
                $extra['circuito_publico'] = $publico;
            }

            $cerrados = count(array_filter($circuitos, fn($c) => $c !== 'cerrado')) === 0;

            if ($r instanceof RespuestaHttp) {
                $segundos = $r->transferStats?->getTransferTime();

                if (! $r->successful()) {
                    $estado = 'degradado';
                    $motivo = 'http_' . $r->status();
                } elseif (! $cerrados) {
                    $estado = 'degradado';
                    $motivo = 'circuito_' . ($circuito !== 'cerrado' ? $circuito : $extra['circuito_publico']);
                } else {
                    $estado = 'ok';
                    $motivo = null;
                }

                $servicios[$nombre] = [
                    'estado' => $estado,
                    'motivo' => $motivo,
                    'http' => $r->status(),
                    'ms' => $segundos !== null ? (int) round($segundos * 1000) : null,
                    'circuito' => $circuito,
                ] + $extra + ['detalle' => $this->acotar($r->json())];
            } else {
                $servicios[$nombre] = [
                    'estado' => 'caido',
                    'motivo' => 'sin_respuesta',
                    'http' => null,
                    'ms' => null,
                    'circuito' => $circuito,
                ] + $extra + ['detalle' => null];
            }
        }

        $gateway = $this->gateway();
        $general = $gateway['estado'] === 'ok' && collect($servicios)->every(fn($s) => $s['estado'] === 'ok') ? 'ok' : 'degradado';
        Log::info('Estado consultado', ['general' => $general]);

        return response()->json([
            'general' => $general,
            'verificado_en' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'alcance' => self::ALCANCE,
            'gateway' => $gateway,
            'servicios' => $servicios,
        ]);
    }

    /** Salud del propio Gateway: configuración mínima y caché local (tokens, circuitos, límites). */
    private function gateway(): array
    {
        $configuracion = SaludController::configuracionFaltante() === [] ? 'ok' : 'incompleta';
        $cache = $this->cacheOperativa() ? 'ok' : 'error';

        return [
            'estado' => $configuracion === 'ok' && $cache === 'ok' ? 'ok' : 'error',
            'configuracion' => $configuracion,
            'cache' => $cache,
        ];
    }

    private function cacheOperativa(): bool
    {
        try {
            $clave = 'salud:' . Str::random(12);
            Cache::put($clave, '1', 10);
            $ok = Cache::get($clave) === '1';
            Cache::forget($clave);

            return $ok;
        } catch (\Throwable $e) {
            Log::error('Estado: la caché local no funciona', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return false;
        }
    }

    /** Solo claves conocidas con valores escalares cortos: el JSON del servicio no se reenvía crudo. */
    private function acotar(mixed $json): ?array
    {
        if (! is_array($json)) {
            return null;
        }

        $salida = [];

        foreach (self::DETALLE_PERMITIDO as $clave) {
            $valor = $json[$clave] ?? null;

            if (is_int($valor) || is_bool($valor)) {
                $salida[$clave] = $valor;
            } elseif (is_string($valor)) {
                $salida[$clave] = mb_substr($valor, 0, 32);
            }
        }

        return $salida ?: null;
    }
}
