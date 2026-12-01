<?php

namespace App\Servicios;

use App\Support\Respuesta;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response as RespuestaHttp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ClienteServicios
{
    public function existe(string $servicio): bool
    {
        return array_key_exists($servicio, config('servicios.servicios'));
    }

    public function base(string $servicio): string
    {
        return rtrim((string) config("servicios.servicios.$servicio.url"), '/');
    }

    public function url(string $servicio, string $ruta = ''): string
    {
        return $this->base($servicio) . '/api/v1/' . ltrim($ruta, '/');
    }

    public function timeout(string $servicio): int
    {
        return (int) config("servicios.servicios.$servicio.timeout", 3);
    }

    /** Se arman desde cero: nunca se copia una X-* que venga del cliente. */
    public function cabeceras(?array $identidad, ?string $idSolicitud): array
    {
        $cabeceras = [
            'X-Gateway-Secret' => config('servicios.secreto'),
            'X-Request-Id' => $idSolicitud,
            'Accept' => 'application/json',
        ];

        if ($identidad) {
            // Si el contexto fue resuelto en Campo (silos/alertas/mercado), es la autoridad de rol, cuenta y estancia.
            $contexto = $identidad['contexto'] ?? null;

            $cabeceras += [
                'X-Usuario-Id' => $identidad['usuario_id'] ?? null,
                'X-Cuenta-Id' => $contexto['cuenta_id'] ?? null,
                'X-Usuario-Rol' => $contexto['rol'] ?? $identidad['rol'] ?? null,
                'X-Establecimiento-Id' => $contexto['establecimiento_id'] ?? null,
                'X-Autenticable-Tipo' => $identidad['autenticable'] ?? null,
                'X-Autenticable-Id' => $identidad['autenticable_id'] ?? null,
            ];
        }

        return array_map(
            'strval',
            array_filter($cabeceras, fn($v) => $v !== null && $v !== '')
        );
    }

    /**
     * Clasificación única de una respuesta HTTP para el circuit breaker.
     *
     *  - 'fallo':  5xx sin `codigo` (infraestructura: proxy, excepción no controlada, cuerpo no JSON).
     *  - 'neutro': 5xx con `codigo` string no vacío (error controlado del servicio): se propaga sin llamar
     *              a exito() ni fallo(). Puede deberse a una dependencia del servicio, no al servicio mismo.
     *  - 'exito':  cualquier otra (2xx, 3xx, 4xx): el servicio está vivo.
     */
    public static function clasificar(RespuestaHttp $r): string
    {
        return self::clasificarEstado($r->status(), $r->json('codigo'));
    }

    public static function clasificarEstado(int $estado, mixed $codigo): string
    {
        if ($estado < 500) {
            return 'exito';
        }

        return self::codigoValido($codigo) ? 'neutro' : 'fallo';
    }

    public static function codigoValido(mixed $codigo): bool
    {
        return is_string($codigo) && trim($codigo) !== '';
    }

    /** Timeout de la petición (no una conexión rechazada): cURL error 28. */
    public static function esTimeout(\Throwable $e): bool
    {
        return (bool) preg_match('/cURL error 28|timed out|timeout/i', $e->getMessage());
    }

    /**
     * @param int|null    $timeout  segundos; por defecto el del servicio
     * @param string|null $circuito nombre del breaker; por defecto el servicio (las rutas públicas de Auth usan 'auth:publico')
     */
    public function reenviar(
        string $servicio,
        Request $request,
        string $ruta,
        ?array $identidad,
        ?int $timeout = null,
        ?string $circuito = null
    ): Response {
        $breaker = new CircuitBreaker($circuito ?? $servicio);

        if (! $breaker->permitido()) {
            Log::warning('Circuito abierto: no se llama al servicio', [
                'servicio' => $servicio,
                'circuito' => $circuito ?? $servicio,
            ]);

            return Respuesta::error(
                'servicio_no_disponible',
                "El servicio {$servicio} no está disponible",
                503
            );
        }

        $timeout ??= $this->timeout($servicio);
        $intentos = $request->isMethod('GET') ? 2 : 1;
        $causa = 'sin respuesta';

        for ($i = 1; $i <= $intentos; $i++) {
            $inicio = microtime(true);
            $reintentable = false;

            try {
                $cabeceras = $this->cabeceras(
                    $identidad,
                    $request->attributes->get('id_solicitud')
                );

                // Reenviar el Bearer Token al servicio auth.
                if ($servicio === 'auth' && $request->bearerToken()) {
                    $cabeceras['Authorization'] =
                        'Bearer ' . $request->bearerToken();
                }

                $pedido = Http::withHeaders($cabeceras)->timeout($timeout);

                if ($request->getContent() !== '') {
                    $pedido = $pedido->withBody(
                        $request->getContent(),
                        (string) $request->header(
                            'Content-Type',
                            'application/json'
                        )
                    );
                }

                $r = $pedido->send(
                    $request->method(),
                    $this->url($servicio, $ruta),
                    ['query' => $request->query()]
                );

                $clase = self::clasificar($r);

                if ($clase === 'exito') {
                    $breaker->exito();

                    return $this->propagar($r);
                }

                if ($clase === 'neutro') {
                    // Error controlado del servicio: se propaga tal cual, sin tocar el breaker ni reintentar.
                    Log::warning('El servicio respondió un error 5xx controlado', [
                        'servicio' => $servicio,
                        'estado' => $r->status(),
                        'codigo' => mb_substr((string) $r->json('codigo'), 0, 64),
                    ]);

                    return $this->propagar($r);
                }

                $causa = 'HTTP ' . $r->status();
                // 5xx sin código: solo se reintenta si llegó rápido (antes de la mitad del timeout).
                $reintentable = (microtime(true) - $inicio) <= ($timeout / 2);
            } catch (\Throwable $e) {
                $causa = $e->getMessage();
                // Solo ante conexión rechazada o similar: nunca después de agotar el timeout.
                $reintentable = $e instanceof ConnectionException && ! self::esTimeout($e);
            }

            Log::warning('Falló el pedido al servicio', [
                'servicio' => $servicio,
                'intento' => $i,
                'reintenta' => $reintentable && $i < $intentos,
                'causa' => mb_substr($causa, 0, 200)
            ]);

            if (! $reintentable) {
                break;
            }
        }

        $breaker->fallo();

        return Respuesta::error(
            'servicio_no_disponible',
            "El servicio {$servicio} no responde",
            503
        );
    }

    private function propagar(RespuestaHttp $r): Response
    {
        return response($r->body(), $r->status())
            ->header(
                'Content-Type',
                $r->header('Content-Type') ?: 'application/json'
            );
    }

    /**
     * Reenvía un flujo SSE a medida que llega, sin acumularlo.
     * Usa cURL directo porque el cliente HTTP de Laravel espera la respuesta completa.
     *
     * Antes de iniciar el flujo (circuito abierto, y todo lo anterior en el proxy) los errores son HTTP reales.
     * Una vez iniciado el flujo el estado ya es 200: los errores se comunican con un único `event: error`
     * terminal {codigo, mensaje, http, id_solicitud}.
     */
    public function transmitir(
        string $servicio,
        Request $request,
        string $ruta,
        ?array $identidad
    ): Response {
        $breaker = new CircuitBreaker($servicio);

        if (! $breaker->permitido()) {
            Log::warning('Circuito abierto: no se abre el flujo', [
                'servicio' => $servicio
            ]);

            return Respuesta::error(
                'servicio_no_disponible',
                "El servicio {$servicio} no está disponible",
                503
            );
        }

        $idSolicitud = (string) $request->attributes->get('id_solicitud', '');

        $cabeceras = $this->cabeceras($identidad, $idSolicitud !== '' ? $idSolicitud : null);
        unset($cabeceras['Accept']);   // se envía solo text/event-stream

        $ultimo = $request->header('Last-Event-ID');

        // Solo ASCII imprimible: el valor viene del cliente y se arma una línea de cabecera cruda.
        if (is_string($ultimo) && preg_match('/^[\x20-\x7E]{1,128}$/', $ultimo) === 1) {
            $cabeceras['Last-Event-ID'] = $ultimo;
        }

        $lineas = ['Accept: text/event-stream'];

        foreach ($cabeceras as $nombre => $valor) {
            $lineas[] = "$nombre: $valor";
        }

        $url = $this->url($servicio, $ruta)
            . ($request->getQueryString()
                ? '?' . $request->getQueryString()
                : '');

        return response()->stream(function () use (
            $url,
            $lineas,
            $breaker,
            $servicio,
            $idSolicitud
        ) {
            @set_time_limit(40);
            @ini_set('zlib.output_compression', '0');

            $estado = 0;
            $tipo = '';
            $cuerpoError = '';
            $abortado = false;
            $cola = "\n\n";   // últimos bytes enviados al cliente: indica si el flujo quedó en un límite de evento

            $ch = curl_init($url);

            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => $lineas,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 35,

                CURLOPT_HEADERFUNCTION => function ($ch, $linea) use (&$estado, &$tipo) {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $linea, $m)) {
                        $estado = (int) $m[1];
                        $tipo = '';
                    } elseif (stripos($linea, 'Content-Type:') === 0) {
                        $tipo = strtolower(trim(substr($linea, 13)));
                    }

                    return strlen($linea);
                },

                CURLOPT_WRITEFUNCTION => function ($ch, $trozo) use (&$estado, &$tipo, &$cuerpoError, &$abortado, &$cola) {
                    if ($estado >= 200 && $estado < 300 && str_starts_with($tipo, 'text/event-stream')) {
                        if (connection_aborted()) {
                            $abortado = true;

                            return 0;   // corta la transferencia: el cliente ya no está
                        }

                        echo $trozo;

                        if (ob_get_level() > 0) {
                            @ob_flush();
                        }

                        flush();
                        $cola = substr($cola . $trozo, -2);

                        return strlen($trozo);
                    }

                    // No es un flujo: no se reenvía el cuerpo; se guarda (acotado) para leer el `codigo`.
                    if (strlen($cuerpoError) < 4096) {
                        $cuerpoError .= substr($trozo, 0, 4096 - strlen($cuerpoError));
                    }

                    return strlen($trozo);
                },
            ]);

            curl_exec($ch);

            $errno = curl_errno($ch);
            $estado = $estado ?: (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

            curl_close($ch);

            if ($abortado) {
                Log::info('Flujo SSE cerrado por el cliente', ['servicio' => $servicio]);

                return;   // sin error para el cliente ni para el breaker
            }

            // Sin ninguna respuesta HTTP: no se pudo conectar o se agotó la conexión.
            if ($estado === 0) {
                $breaker->fallo();

                Log::error('No se pudo abrir el flujo SSE', [
                    'servicio' => $servicio,
                    'errno' => $errno,
                ]);

                self::emitirError('servicio_no_disponible', 'El servicio no responde', 503, $idSolicitud, $cola);

                return;
            }

            $esFlujo = $estado >= 200 && $estado < 300 && str_starts_with($tipo, 'text/event-stream');

            if ($esFlujo) {
                // errno 0: el servicio cerró el flujo. errno 28: tope total de 35 s (fin normal; el cliente reconecta).
                if ($errno === 0 || $errno === 28) {
                    $breaker->exito();

                    return;
                }

                $breaker->fallo();

                Log::error('El flujo SSE se interrumpió', [
                    'servicio' => $servicio,
                    'errno' => $errno,
                ]);

                self::emitirError('servicio_interrumpido', 'La conexión con el servicio se interrumpió', 503, $idSolicitud, $cola);

                return;
            }

            // El servicio respondió, pero no con un flujo.
            $json = json_decode($cuerpoError, true);
            $codigo = is_array($json) ? ($json['codigo'] ?? null) : null;
            $mensaje = is_array($json) ? self::textoSeguro($json['mensaje'] ?? null, 200) : null;
            $codigoSeguro = (is_string($codigo) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $codigo) === 1) ? $codigo : null;

            Log::warning('El servicio respondió algo que no es un flujo SSE', [
                'servicio' => $servicio,
                'estado' => $estado,
                'codigo' => $codigoSeguro,
            ]);

            if ($estado < 400) {
                // 2xx sin text/event-stream o 3xx: contrato roto de un servicio vivo.
                self::emitirError('respuesta_invalida', 'El servicio respondió algo que no es un flujo de eventos', 503, $idSolicitud, $cola);

                return;
            }

            if ($estado < 500) {
                $breaker->exito();
                self::emitirError($codigoSeguro ?? 'error_servicio', $mensaje ?? 'El servicio rechazó el pedido', $estado, $idSolicitud, $cola);

                return;
            }

            if (self::clasificarEstado($estado, $codigo) === 'neutro') {
                self::emitirError($codigoSeguro ?? 'error_servicio', $mensaje ?? 'El servicio respondió con un error', $estado, $idSolicitud, $cola);

                return;
            }

            $breaker->fallo();
            self::emitirError('servicio_no_disponible', 'El servicio no responde', 503, $idSolicitud, $cola);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** Un único evento `error` terminal. Si el flujo quedó a mitad de un evento, primero se lo cierra. */
    private static function emitirError(string $codigo, string $mensaje, int $http, string $idSolicitud, string $cola): void
    {
        $datos = json_encode([
            'codigo' => $codigo,
            'mensaje' => $mensaje,
            'http' => $http,
            'id_solicitud' => $idSolicitud !== '' ? $idSolicitud : null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        echo ($cola === "\n\n" ? '' : "\n\n") . "event: error\ndata: {$datos}\n\n";

        if (ob_get_level() > 0) {
            @ob_flush();
        }

        flush();
    }

    private static function textoSeguro(mixed $valor, int $max): ?string
    {
        if (! is_string($valor)) {
            return null;
        }

        $valor = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $valor));

        return $valor === '' ? null : mb_substr($valor, 0, $max);
    }
}
