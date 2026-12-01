<?php

namespace App\Servicios;

use App\Excepciones\EventoInvalido;
use App\Jobs\ProcesarEvento;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Procesa la cola de Alertas en pasadas acotadas (sin worker permanente):
 *
 * - El Scheduler ejecuta `php artisan alertas:drenar` (routes/console.php) → drenar(20). Es lo que consume RabbitMQ cuando
 *   los productores solo publican allí. Local: `php artisan schedule:work`.
 * - Alternativa (no simultánea en el mismo entorno): el cron HTTP externo llama cada minuto a POST /interno/procesar-cola → drenar(20).
 * - POST /interno/eventos además drena después de responder (afterResponse). El cron es la recuperación periódica
 *   determinista; ya no existe el rescate aleatorio por middleware.
 * - Recuperación MANUAL y selectiva de failed_jobs: POST /interno/procesar-cola con `reintentar_fallidos=true`.
 * - Mantenimiento: purga de `eventos_procesados` como máximo una vez al día, al final del drenado (ver purgarEventosProcesados).
 */
class ProcesadorCola
{
    /** Mensajes que se piden a RabbitMQ por lectura (el broker los retira al responder: ack_requeue_false). */
    private const LOTE_RABBIT = 20;

    /** Segundos máximos para establecer la conexión con la API HTTP de RabbitMQ. */
    private const RABBIT_CONECTAR_SEGUNDOS = 3;

    /** Segundos máximos para recibir la respuesta una vez conectado. */
    private const RABBIT_RESPUESTA_SEGUNDOS = 10;

    /** Cola de la base en la que viven los eventos (y la única de la que se recuperan failed_jobs). */
    private const COLA_EVENTOS = 'alertas.eventos';

    /** Clave de cache que limita la purga de `eventos_procesados` a una vez al día. */
    private const PURGA_CLAVE = 'purga-eventos-procesados';

    /** Segundos que dura la marca de "ya purgado hoy". */
    private const PURGA_INTERVALO_SEGUNDOS = 86400;

    /** Segundos de espera tras un fallo de la purga antes de volver a intentarla. */
    private const PURGA_REINTENTO_SEGUNDOS = 3600;

    /** Filas que se borran por lote. */
    private const PURGA_LOTE = 1000;

    /** Presupuesto de tiempo de una pasada de purga (el drenado tiene un candado de 55 s). */
    private const PURGA_PRESUPUESTO_SEGUNDOS = 8;

    /** Mínimo de seguridad de la retención, aunque EVENTOS_RETENCION_DIAS pida menos. */
    private const RETENCION_MINIMA_DIAS = 7;

    /**
     * @param bool $reintentarFallidos recuperación manual de failed_jobs (ver reintentarFallidos())
     * @param string|null $uuid        con la recuperación, solo ese registro de failed_jobs
     * @param int $limite              con la recuperación, máximo de eventos a reencolar
     * @return array{omitido:bool,desde_rabbit:int,pendientes:int,recuperacion?:array}
     */
    public function drenar(int $maxSegundos = 20, bool $reintentarFallidos = false, ?string $uuid = null, int $limite = 20): array
    {
        $lock = Cache::lock('evaluador-alertas', 55);

        if (! $lock->get()) {
            Log::info('Otro pedido está procesando la cola: no se duplica el trabajo');

            return ['omitido' => true, 'desde_rabbit' => 0, 'pendientes' => $this->pendientes()];
        }

        $desdeRabbit = 0;
        $recuperacion = null;

        try {
            if ($reintentarFallidos) {
                try {
                    $recuperacion = $this->reintentarFallidos($uuid, $limite);
                } catch (\Throwable $e) {
                    Log::error('Falló la recuperación de failed_jobs: se sigue con el drenado normal', ['error' => $e->getMessage()]);
                }
            }

            if (config('agrotech.cola_driver') === 'rabbitmq') {
                $desdeRabbit = $this->tomarDeRabbit();
            }

            Artisan::call('queue:work', [
                '--queue' => 'alertas.eventos,alertas.correos',
                '--stop-when-empty' => true,
                '--max-time' => $maxSegundos,
                '--sleep' => 0,
            ]);

            $this->purgarEventosProcesados();
        } catch (\Throwable $e) {
            Log::error('Falló el procesamiento de la cola', ['error' => $e->getMessage()]);
        } finally {
            $lock->release();
        }

        $resultado = ['omitido' => false, 'desde_rabbit' => $desdeRabbit, 'pendientes' => $this->pendientes()];

        return $recuperacion === null ? $resultado : $resultado + ['recuperacion' => $recuperacion];
    }

    public function pendientes(): int
    {
        return DB::table('jobs')->count();
    }

    /**
     * Purga de `eventos_procesados` (deduplicación por event_id). Reutiliza el drenado periódico: sin Scheduler ni workers.
     *
     * - Como máximo una vez al día (`Cache::add` atómico). Si la pasada no termina por el presupuesto de tiempo, se libera
     *   la marca y el siguiente drenado continúa; si falla, se reintenta pasada una hora.
     * - Un fallo aquí NUNCA rompe el drenado: se registra y se sigue.
     */
    private function purgarEventosProcesados(): void
    {
        $adquirida = false;

        try {
            if (! Cache::add(self::PURGA_CLAVE, now()->toIso8601String(), self::PURGA_INTERVALO_SEGUNDOS)) {
                return;
            }

            $adquirida = true;

            if (! $this->purgarLotes()) {
                Cache::forget(self::PURGA_CLAVE);   // quedó trabajo: que lo continúe el siguiente drenado
            }
        } catch (\Throwable $e) {
            Log::error('Falló la purga de eventos_procesados: el drenado sigue y se reintentará más tarde', ['error' => $e->getMessage()]);

            if ($adquirida) {
                try {
                    Cache::put(self::PURGA_CLAVE, now()->toIso8601String(), self::PURGA_REINTENTO_SEGUNDOS);
                } catch (\Throwable $f) {
                    // Sin cache no se puede espaciar el reintento: ya se registró el fallo original.
                }
            }
        }
    }

    /**
     * Borra por lotes las filas más viejas que la retención (mínimo 7 días, por defecto 30).
     *
     * Nunca borra un event_id que siga referenciado en `orden_eventos`: es el último evento aplicado de su entidad y
     * sigue siendo lo que deduplica una copia tardía que empate con él (un evento anterior ya lo descarta el orden).
     * Esas filas son pocas: una por entidad.
     *
     * @return bool true si no queda nada por purgar; false si se detuvo por el presupuesto de tiempo
     */
    private function purgarLotes(): bool
    {
        $dias = max(self::RETENCION_MINIMA_DIAS, (int) config('agrotech.eventos.retencion_dias', 30));
        $limite = now()->subDays($dias);
        $inicio = microtime(true);
        $borradas = 0;
        $completa = false;

        while (true) {
            $ids = DB::table('eventos_procesados')
                ->where('procesado_en', '<', $limite)
                ->whereNotIn('event_id', DB::table('orden_eventos')->select('event_id'))
                ->orderBy('id')
                ->limit(self::PURGA_LOTE)
                ->pluck('id');

            if ($ids->isEmpty()) {
                $completa = true;

                break;
            }

            $borradas += DB::table('eventos_procesados')->whereIn('id', $ids->all())->delete();

            if ($ids->count() < self::PURGA_LOTE) {
                $completa = true;

                break;
            }

            if (microtime(true) - $inicio >= self::PURGA_PRESUPUESTO_SEGUNDOS) {
                break;
            }
        }

        Log::info('Purga de eventos_procesados', [
            'borradas' => $borradas,
            'retencion_dias' => $dias,
            'corte' => $limite->toDateTimeString(),
            'completa' => $completa,
            'segundos' => round(microtime(true) - $inicio, 2),
        ]);

        return $completa;
    }

    /**
     * Recuperación MANUAL y SELECTIVA de failed_jobs (solo la cola de eventos). No es `queue:retry all`.
     *
     * Se reencola únicamente lo recuperable, con el mecanismo de siempre (ProcesarEvento en `alertas.eventos`): la
     * idempotencia por event_id (eventos_procesados) y el control de orden (orden_eventos) siguen decidiendo en el
     * ProcesarEvento si el evento se aplica, es duplicado u obsoleto.
     *
     * - Recuperable: un ProcesarEvento que falló por un motivo que no es el evento mismo (base caída, intentos agotados…)
     *   y un evento de RabbitMQ que no pudo pasar a la cola de la base (`EventoDeRabbitMQSinEncolar`).
     * - No se reintenta: los eventos inválidos (EventoInvalido, incluidos `EventoInvalidoDeRabbitMQ`), que fallarían igual;
     *   los correos (`alertas.correos`) y cualquier registro con un formato que no se reconozca.
     * - Cada registro se borra de failed_jobs solo si su reencolado salió bien (en una misma transacción cuando la cola y
     *   failed_jobs comparten conexión). Si el reencolado falla, el registro queda donde estaba.
     * - Los inválidos y no recuperables no consumen el `limite`: se saltan y se cuentan.
     *
     * @return array{reencolados:int,invalidos:int,no_recuperables:int,errores:int}
     */
    private function reintentarFallidos(?string $uuid, int $limite): array
    {
        $limite = max(1, $limite);
        $r = ['reencolados' => 0, 'invalidos' => 0, 'no_recuperables' => 0, 'errores' => 0];

        $consulta = DB::table('failed_jobs')->where('queue', self::COLA_EVENTOS);

        if ($uuid !== null) {
            $consulta->where('uuid', $uuid);
        }

        $consulta->chunkById(100, function ($filas) use (&$r, $limite) {
            foreach ($filas as $fila) {
                if ($r['reencolados'] >= $limite) {
                    return false;
                }

                $recuperable = $this->eventoRecuperable($fila);

                if ($recuperable === 'invalido') {
                    $r['invalidos']++;

                    continue;
                }

                if ($recuperable === 'no_recuperable') {
                    $r['no_recuperables']++;

                    continue;
                }

                [$evento, $routingKey] = $recuperable;

                try {
                    DB::transaction(function () use ($fila, $evento, $routingKey) {
                        // Bus::dispatch empuja a la cola en el acto (no al destruirse un PendingDispatch): un fallo se ve aquí.
                        Bus::dispatch((new ProcesarEvento($evento, $routingKey))->onQueue(self::COLA_EVENTOS));

                        if (! app('queue.failer')->forget($fila->uuid)) {
                            throw new \RuntimeException('El registro ya no estaba en failed_jobs (lo recuperó otro pedido)');
                        }
                    });

                    $r['reencolados']++;
                    Log::info('Evento de failed_jobs reencolado a mano', ['uuid' => $fila->uuid, 'event_id' => $evento['event_id'] ?? null]);
                } catch (\Throwable $e) {
                    $r['errores']++;
                    Log::error('No se pudo reencolar un registro de failed_jobs: se deja donde estaba', ['uuid' => $fila->uuid, 'error' => $e->getMessage()]);
                }
            }

            return true;
        });

        Log::info('Recuperación manual de failed_jobs', $r + ['uuid' => $uuid, 'limite' => $limite]);

        return $r;
    }

    /** @return array{0:array,1:?string}|string  [evento, routing_key] si se puede reencolar; 'invalido' | 'no_recuperable' si no */
    private function eventoRecuperable(object $fila): array|string
    {
        if (str_starts_with(ltrim((string) $fila->exception), EventoInvalido::class)) {
            return 'invalido';
        }

        $payload = json_decode((string) $fila->payload, true);

        if (! is_array($payload)) {
            return 'no_recuperable';
        }

        try {
            $nombre = $payload['displayName'] ?? null;

            if ($nombre === ProcesarEvento::class) {
                $comando = $payload['data']['command'] ?? null;

                if (! is_string($comando) || ! str_starts_with($comando, 'O:')) {
                    return 'no_recuperable';     // comando cifrado o de otro formato: no se inventa
                }

                $job = unserialize($comando, ['allowed_classes' => [ProcesarEvento::class]]);

                return $job instanceof ProcesarEvento && is_array($job->evento) ? [$job->evento, $job->routingKey] : 'no_recuperable';
            }

            if ($nombre === 'EventoDeRabbitMQSinEncolar') {
                $evento = json_decode((string) ($payload['data']['evento'] ?? ''), true);
                $routingKey = $payload['data']['routing_key'] ?? null;      // los registros anteriores no la guardaban

                return is_array($evento) ? [$evento, is_string($routingKey) ? $routingKey : null] : 'no_recuperable';
            }
        } catch (\Throwable $e) {
            Log::warning('Registro de failed_jobs ilegible: no se reencola', ['uuid' => $fila->uuid, 'error' => $e->getMessage()]);
        }

        return 'no_recuperable';
    }

    /**
     * Consume `alertas.eventos` por la API HTTP de CloudAMQP (sin probar: necesita una cuenta).
     *
     * LIMITACIÓN CONOCIDA: con `ack_requeue_false` el broker da los mensajes por entregados al armar la respuesta. Si
     * la respuesta no llega (corte, timeout de respuesta, 5xx de un intermediario) o la base local falla antes de
     * persistir, ese lote puede perderse. La ventana RabbitMQ → persistencia local NO está eliminada: está reducida
     * (lote acotado, timeouts separados, el payload se deja en failed_jobs o en el log) y es observable (logs de abajo).
     * El HTTP directo de los productores y la outbox son el respaldo de esa pérdida.
     */
    private function tomarDeRabbit(): int
    {
        $base = rtrim((string) config('rabbit.url'), '/') . '/api';
        $vhost = urlencode((string) config('rabbit.vhost'));
        $inicio = microtime(true);
        $procesados = 0;
        $contexto = [
            'cola' => self::COLA_EVENTOS,
            'lote_maximo' => self::LOTE_RABBIT,
            'connect_timeout' => self::RABBIT_CONECTAR_SEGUNDOS,
            'timeout' => self::RABBIT_RESPUESTA_SEGUNDOS,
        ];

        try {
            $r = Http::withBasicAuth((string) config('rabbit.user'), (string) config('rabbit.pass'))
                ->connectTimeout(self::RABBIT_CONECTAR_SEGUNDOS)
                ->timeout(self::RABBIT_RESPUESTA_SEGUNDOS)
                ->post("$base/queues/$vhost/" . self::COLA_EVENTOS . '/get', [
                    'count' => self::LOTE_RABBIT,
                    'ackmode' => 'ack_requeue_false',
                    'encoding' => 'auto',
                ]);
        } catch (ConnectionException $e) {
            $fase = $this->faseDelFallo($e->getMessage());
            $detalle = $contexto + ['fase' => $fase, 'segundos' => round(microtime(true) - $inicio, 2), 'error' => $e->getMessage()];

            if ($fase === 'conexion') {
                Log::warning('RabbitMQ no responde: no se pudo conectar, no se retiró ningún mensaje. Se sigue con lo que haya en la base', $detalle);
            } else {
                Log::error('RabbitMQ: la petición pudo llegar al broker pero no hubo respuesta. Pudo haberse retirado un lote de hasta ' . self::LOTE_RABBIT . ' mensajes sin poder confirmar su persistencia', $detalle);
            }

            return 0;
        } catch (\Throwable $e) {
            Log::error('RabbitMQ: fallo inesperado al pedir mensajes. No se puede descartar que se haya retirado un lote sin poder confirmar su persistencia', $contexto + [
                'segundos' => round(microtime(true) - $inicio, 2),
                'error' => $e->getMessage(),
            ]);

            return 0;
        }

        $detalle = $contexto + ['estado' => $r->status(), 'segundos' => round(microtime(true) - $inicio, 2)];

        if (! $r->successful()) {
            $detalle['cuerpo'] = mb_substr($r->body(), 0, 300);

            if ($r->status() >= 500) {
                Log::error('RabbitMQ respondió con error de servidor: no se puede descartar que se haya retirado un lote sin poder confirmar su persistencia', $detalle);
            } else {
                Log::warning('RabbitMQ rechazó el pedido de mensajes (revisar credenciales, vhost o cola): no se retiró nada', $detalle);
            }

            return 0;
        }

        $mensajes = $r->json();

        if (! is_array($mensajes) || ! array_is_list($mensajes)) {
            Log::error('RabbitMQ respondió con éxito pero el cuerpo no es la lista JSON esperada: si el broker retiró mensajes, no se pudieron persistir', $detalle + [
                'content_type' => $r->header('Content-Type'),
                'bytes' => strlen($r->body()),
                'json_error' => json_last_error_msg(),
                'cuerpo' => mb_substr($r->body(), 0, 500),
            ]);

            return 0;
        }

        $aFailedJobs = 0;
        $soloEnLog = 0;

        foreach ($mensajes as $mensaje) {
            $mensaje = is_array($mensaje) ? $mensaje : [];
            $payload = (string) ($mensaje['payload'] ?? '');
            $evento = json_decode($payload, true);
            $routingKey = isset($mensaje['routing_key']) ? (string) $mensaje['routing_key'] : null;

            try {
                if (! is_array($evento)) {
                    throw new EventoInvalido(['payload' => ['No es un JSON válido']]);
                }

                // Pasa a la cola de la base: ahí rigen el máximo de intentos, el backoff y failed_jobs
                // (ver ProcesarEvento). Ya no se republica en RabbitMQ.
                // La routing key del mensaje viaja al job: ahí se comprueba que corresponde al tipo (B-07).
                ProcesarEvento::dispatch($evento, $routingKey)->onQueue(self::COLA_EVENTOS);
                $procesados++;
            } catch (EventoInvalido $e) {
                Log::warning('Evento inválido de RabbitMQ: va a failed_jobs', ['errores' => $e->errores]);

                $this->registrarFallido('EventoInvalidoDeRabbitMQ', $payload, $routingKey, $e) ? $aFailedJobs++ : $soloEnLog++;
            } catch (\Throwable $e) {
                // El mensaje ya se retiró de RabbitMQ y no se republica. Se deja el payload en el log y,
                // si la base lo permite, en failed_jobs para poder recuperarlo a mano (reintentar_fallidos).
                Log::error('No se pudo pasar un evento de RabbitMQ a la cola de la base', ['error' => $e->getMessage(), 'payload' => $payload]);

                $this->registrarFallido('EventoDeRabbitMQSinEncolar', $payload, $routingKey, $e) ? $aFailedJobs++ : $soloEnLog++;
            }
        }

        if ($mensajes) {
            Log::info('RabbitMQ: lote retirado', $detalle + [
                'recibidos' => count($mensajes),
                'encolados' => $procesados,
                'a_failed_jobs' => $aFailedJobs,
                'solo_en_log' => $soloEnLog,
                'puede_haber_mas' => count($mensajes) >= self::LOTE_RABBIT,
            ]);
        }

        if ($soloEnLog > 0) {
            Log::critical('RabbitMQ: mensajes retirados que NO quedaron persistidos (ni en la cola de la base ni en failed_jobs); su payload está solo en el log', [
                'cantidad' => $soloEnLog,
            ]);
        }

        return $procesados;
    }

    /** Deja el mensaje en failed_jobs; devuelve false si ni eso se pudo (queda solo en el log). */
    private function registrarFallido(string $nombre, string $payload, ?string $routingKey, \Throwable $causa): bool
    {
        try {
            app('queue.failer')->log('rabbitmq', self::COLA_EVENTOS, json_encode([
                'uuid' => (string) Str::uuid(),
                'displayName' => $nombre,
                'data' => ['evento' => $payload, 'routing_key' => $routingKey],
            ]), $causa);

            return true;
        } catch (\Throwable $f) {
            Log::error('Tampoco se pudo registrar en failed_jobs', ['error' => $f->getMessage(), 'payload' => $payload]);

            return false;
        }
    }

    /**
     * Distingue, por el texto del error de cURL, si el fallo fue al conectar (el pedido no llegó al broker) o después
     * de conectar (pudo llegar y procesarse). Es una heurística: si no se reconoce, se trata como la peor hipótesis.
     *
     * @return string conexion | respuesta | indeterminada
     */
    private function faseDelFallo(string $mensaje): string
    {
        $m = strtolower($mensaje);

        foreach (['connection timed out', 'resolving timed out', 'could not resolve host', 'failed to connect', 'connection refused', 'could not connect', 'ssl connect', 'ssl connection'] as $clave) {
            if (str_contains($m, $clave)) {
                return 'conexion';
            }
        }

        foreach (['operation timed out', 'empty reply', 'recv failure', 'send failure', 'connection reset', 'ssl_read'] as $clave) {
            if (str_contains($m, $clave)) {
                return 'respuesta';
            }
        }

        return 'indeterminada';
    }
}
