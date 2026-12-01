<?php

namespace App\Http\Controllers;

use App\Excepciones\ServicioNoDisponible;
use App\Excepciones\SinCuenta;
use App\Servicios\CircuitBreaker;
use App\Servicios\ClienteServicios;
use App\Servicios\ContextoUsuario;
use App\Support\Respuesta;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response as RespuestaHttp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ResumenController extends Controller
{
    /** bloque => [servicio, ruta interna, límite pedido (por_pagina)] */
    private const PEDIDOS = [
        'lotes' => ['campo', 'lotes?por_pagina=100', 100],
        'silos' => ['silos', 'silos?por_pagina=100', 100],
        'alertas' => ['alertas', 'alertas?estado=active&por_pagina=50', 50],
    ];

    public function __construct(private ClienteServicios $clientes, private ContextoUsuario $contexto) {}

    /**
     * Siempre 200 con {lotes, silos, alertas, parcial, omisiones}. Un bloque es el JSON del servicio o null.
     * `omisiones` explica todo lo que falta o está incompleto; `parcial` es true si hay alguna.
     */
    public function show(Request $request): JsonResponse
    {
        $identidad = $request->attributes->get('identidad');

        if (($identidad['autenticable'] ?? '') !== 'usuario') {
            return Respuesta::error('sin_permiso', 'El resumen es solo para personas', 403);
        }

        // Silos y alertas exigen cuenta/rol/estancia: se resuelven en Campo; sin contexto no se consulta a nadie.
        try {
            $identidad = $this->contexto->resolver($identidad, $request->attributes->get('id_solicitud'));
        } catch (SinCuenta $e) {
            return Respuesta::error('sin_cuenta', 'El usuario no pertenece a ninguna cuenta', 403);
        } catch (ServicioNoDisponible $e) {
            return Respuesta::error('servicio_no_disponible', 'No se pudo resolver el contexto del usuario', 503);
        }

        $cabeceras = $this->clientes->cabeceras($identidad, $request->attributes->get('id_solicitud'));
        $bloques = array_fill_keys(array_keys(self::PEDIDOS), null);
        $omisiones = [];
        $disponibles = [];

        foreach (self::PEDIDOS as $bloque => [$servicio]) {
            $breaker = new CircuitBreaker($servicio);

            if ($breaker->permitido()) {
                $disponibles[$bloque] = $breaker;
            } else {
                Log::warning('Resumen: circuito abierto, el bloque va en null', ['servicio' => $servicio]);
                $omisiones[] = ['bloque' => $bloque, 'motivo' => 'circuito_abierto'];
            }
        }

        if ($disponibles) {
            $respuestas = Http::pool(function (Pool $pool) use ($disponibles, $cabeceras) {
                $pedidos = [];

                foreach (array_keys($disponibles) as $bloque) {
                    [$servicio, $ruta] = self::PEDIDOS[$bloque];
                    $pedidos[] = $pool->as($bloque)
                        ->withHeaders($cabeceras)
                        ->timeout($this->clientes->timeout($servicio))
                        ->get($this->clientes->url($servicio, $ruta));
                }

                return $pedidos;
            });

            foreach ($disponibles as $bloque => $breaker) {
                $r = $respuestas[$bloque] ?? null;

                if (! $r instanceof RespuestaHttp) {
                    $breaker->fallo();
                    Log::warning('Resumen: el servicio no respondió', ['bloque' => $bloque]);
                    $omisiones[] = ['bloque' => $bloque, 'motivo' => 'sin_respuesta'];

                    continue;
                }

                $clase = ClienteServicios::clasificar($r);

                if ($clase === 'fallo') {
                    $breaker->fallo();
                    Log::warning('Resumen: el servicio falló', ['bloque' => $bloque, 'estado' => $r->status()]);
                    $omisiones[] = ['bloque' => $bloque, 'motivo' => 'sin_respuesta', 'http' => $r->status()];

                    continue;
                }

                if ($clase === 'exito') {
                    $breaker->exito();
                }   // 'neutro' (5xx con código): no toca el circuito

                if (! $r->successful()) {
                    Log::warning('Resumen: el servicio respondió con error', ['bloque' => $bloque, 'estado' => $r->status()]);
                    $omision = ['bloque' => $bloque, 'motivo' => 'error_servicio', 'http' => $r->status()];

                    $codigo = $r->json('codigo');

                    if (ClienteServicios::codigoValido($codigo)) {
                        $omision['codigo'] = mb_substr($codigo, 0, 64);
                    }

                    $omisiones[] = $omision;

                    continue;
                }

                $json = $r->json();

                // Forma esperada de los listados de Campo, Silos y Alertas: {data: [...], meta: {total, ...}}.
                if (! is_array($json) || ! is_array($json['data'] ?? null)) {
                    Log::warning('Resumen: respuesta con forma inesperada', ['bloque' => $bloque]);
                    $omisiones[] = ['bloque' => $bloque, 'motivo' => 'respuesta_invalida'];

                    continue;
                }

                $bloques[$bloque] = $json;

                if ($truncado = $this->truncado($json, self::PEDIDOS[$bloque][2])) {
                    Log::warning('Resumen: bloque truncado por el límite', ['bloque' => $bloque] + $truncado);
                    $omisiones[] = ['bloque' => $bloque, 'motivo' => 'truncado'] + $truncado;
                }
            }
        }

        return response()->json($bloques + [
            'parcial' => $omisiones !== [],
            'omisiones' => $omisiones,
        ]);
    }

    /**
     * Con `meta.total` se compara contra lo recibido; sin él, recibir tantos ítems como el límite pedido
     * se toma como truncado (conservador: no se puede garantizar que esté completo).
     *
     * @return array{limite:int,total?:int}|null
     */
    private function truncado(array $json, int $limite): ?array
    {
        $recibidos = count($json['data']);
        $total = $json['meta']['total'] ?? null;

        if (is_int($total)) {
            return $total > $recibidos ? ['limite' => $limite, 'total' => $total] : null;
        }

        return $recibidos >= $limite ? ['limite' => $limite] : null;
    }
}
