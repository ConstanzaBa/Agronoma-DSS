<?php

namespace App\Eventos;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Outbox local del servicio (B-04 / B-05).
 *
 * - registrar(): guarda el evento en la base del propio servicio, dentro de la misma transacción que el cambio de
 *   negocio. No usa la red.
 * - despachar(): entrega los pendientes con el PublicadorEventos existente (RabbitMQ y, si falla, HTTP a Alertas).
 *   Corre después de responder, o desde POST /interno/despachar-eventos (cron). Siempre reenvía el mismo event_id:
 *   Alertas deduplica por él, así que una entrega repetida es inocua.
 *
 * Estados: pendiente → enviado | fallido (inválido para Alertas, o superó EVENTOS_MAX_INTENTOS).
 *
 * Recuperación MANUAL de `fallido`: reencolarFallidos() los devuelve a `pendiente` con intentos = 0 y sin espera, de modo
 * que vuelven al flujo normal (mismo event_id, mismo backoff, mismo EVENTOS_MAX_INTENTOS). No hay reencolado automático:
 * si un evento vuelve a agotar sus intentos queda `fallido` hasta que alguien lo reencole otra vez.
 */
class Outbox
{
    /** Llamar dentro de la transacción del cambio de negocio. */
    public function registrar(string $routingKey, array $evento): void
    {
        EventoSaliente::create([
            'event_id' => $evento['event_id'],
            'routing_key' => $routingKey,
            'payload' => $evento,
            'estado' => 'pendiente',
            'intentos' => 0,
            'creado_en' => now(),
        ]);

        $this->programarDespacho();
    }

    /**
     * @param int|null $maxSegundos   tope de tiempo del despacho (por defecto EVENTOS_SEGUNDOS)
     * @param bool $ignorarEspera     true: también los que están esperando su backoff (recuperación manual)
     * @return array{omitido:bool,enviados:int,fallidos:int,reintentos:int,pendientes:int}
     */
    public function despachar(?int $maxSegundos = null, bool $ignorarEspera = false): array
    {
        $lock = Cache::lock('despacho-eventos', 55);

        if (! $lock->get()) {
            Log::info('Otro pedido está despachando eventos: no se duplica el trabajo');

            return ['omitido' => true, 'enviados' => 0, 'fallidos' => 0, 'reintentos' => 0, 'pendientes' => $this->pendientes()];
        }

        $presupuesto = $maxSegundos ?? (int) config('agrotech.eventos.segundos');
        $inicio = microtime(true);
        $enviados = $fallidos = $reintentos = 0;

        try {
            $consulta = EventoSaliente::where('estado', 'pendiente');

            if (! $ignorarEspera) {
                $consulta->where(fn($w) => $w->whereNull('proximo_intento_en')->orWhere('proximo_intento_en', '<=', now()));
            }

            $lote = $consulta->orderBy('id')->limit(max(1, (int) config('agrotech.eventos.lote')))->get();

            foreach ($lote as $evento) {
                if (microtime(true) - $inicio >= $presupuesto) {
                    break;
                }

                $resultado = $this->entregar($evento);

                if ($resultado === 'enviado') {
                    $enviados++;
                } elseif ($resultado === 'rechazado') {
                    $fallidos++;           // inválido: no es culpa de la infraestructura, se sigue con el siguiente
                } else {
                    $reintentos++;
                    $fallidos += $resultado === 'agotado' ? 1 : 0;

                    break;                 // RabbitMQ y Alertas no responden: no se insiste en este pedido
                }
            }

            $this->limpiar();
        } catch (Throwable $e) {
            Log::error('Falló el despacho de eventos', ['error' => $e->getMessage()]);
        } finally {
            $lock->release();
        }

        return ['omitido' => false, 'enviados' => $enviados, 'fallidos' => $fallidos, 'reintentos' => $reintentos, 'pendientes' => $this->pendientes()];
    }

    public function pendientes(): int
    {
        return EventoSaliente::where('estado', 'pendiente')->count();
    }

    /**
     * Recuperación MANUAL (POST /interno/despachar-eventos con `reencolar_fallidos=true`): devuelve eventos `fallido`
     * al flujo normal. Quedan `pendiente`, con intentos = 0 y proximo_intento_en = NULL: el siguiente despacho los toma
     * por orden de id y, si vuelven a fallar, rigen el backoff y EVENTOS_MAX_INTENTOS de siempre. Conserva el event_id,
     * así que Alertas sigue deduplicando. Un evento que Alertas rechaza por inválido volverá a `fallido` en el primer intento.
     *
     * @param int|null $limite   máximo de eventos a reencolar (por defecto EVENTOS_LOTE)
     * @param string|null $eventId   reencola solo ese evento (si está `fallido`)
     * @return int cuántos se reencolaron
     */
    public function reencolarFallidos(?int $limite = null, ?string $eventId = null): int
    {
        $consulta = EventoSaliente::where('estado', 'fallido')->orderBy('id');

        if ($eventId !== null) {
            $consulta->where('event_id', $eventId);
        }

        $reencolados = 0;

        foreach ($consulta->limit(max(1, $limite ?? (int) config('agrotech.eventos.lote')))->get() as $evento) {
            // La condición `estado = fallido` hace idempotente la operación: un pedido concurrente no lo cuenta dos veces.
            $cambiados = EventoSaliente::where('id', $evento->id)
                ->where('estado', 'fallido')
                ->update(['estado' => 'pendiente', 'intentos' => 0, 'proximo_intento_en' => null]);

            if ($cambiados === 0) {
                continue;
            }

            $reencolados++;
            Log::info('Evento fallido reencolado a mano', ['event_id' => $evento->event_id, 'intentos_previos' => $evento->intentos, 'ultimo_error' => $evento->ultimo_error]);
        }

        return $reencolados;
    }

    /** @return string enviado | rechazado | agotado | reintentar */
    private function entregar(EventoSaliente $evento): string
    {
        $evento->intentos++;
        $error = null;

        try {
            if (app(PublicadorEventos::class)->publicar($evento->routing_key, $evento->payload)) {
                $evento->fill(['estado' => 'enviado', 'enviado_en' => now(), 'proximo_intento_en' => null, 'ultimo_error' => null])->save();
                Log::info('Evento entregado', ['event_id' => $evento->event_id, 'intentos' => $evento->intentos]);

                return 'enviado';
            }

            $error = 'RabbitMQ y Alertas no aceptaron el evento';
        } catch (EventoRechazado $e) {
            $evento->fill(['estado' => 'fallido', 'proximo_intento_en' => null, 'ultimo_error' => mb_substr($e->getMessage(), 0, 255)])->save();
            Log::error('Evento inválido para Alertas: no se reintenta', ['event_id' => $evento->event_id, 'error' => $e->getMessage()]);

            return 'rechazado';
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 255);
        }

        if ($evento->intentos >= max(1, (int) config('agrotech.eventos.max_intentos'))) {
            $evento->fill(['estado' => 'fallido', 'proximo_intento_en' => null, 'ultimo_error' => $error])->save();
            Log::error('Evento sin entregar: superó el máximo de intentos', ['event_id' => $evento->event_id, 'intentos' => $evento->intentos, 'error' => $error]);

            return 'agotado';
        }

        $evento->fill(['proximo_intento_en' => now()->addSeconds($this->espera($evento->intentos)), 'ultimo_error' => $error])->save();
        Log::warning('Evento pendiente: se reintentará', ['event_id' => $evento->event_id, 'intentos' => $evento->intentos, 'proximo_intento_en' => $evento->proximo_intento_en->toIso8601String()]);

        return 'reintentar';
    }

    private function espera(int $intento): int
    {
        $escala = array_values((array) config('agrotech.eventos.backoff_segundos'));

        return $escala ? (int) $escala[min($intento - 1, count($escala) - 1)] : 60;
    }

    /** Los enviados no se guardan para siempre; los fallidos se conservan para revisarlos o reencolarlos. */
    private function limpiar(): void
    {
        EventoSaliente::where('estado', 'enviado')
            ->where('enviado_en', '<', now()->subDays(max(1, (int) config('agrotech.eventos.retencion_dias'))))
            ->limit(500)
            ->delete();
    }

    /** Una sola vez por pedido: el despacho corre cuando la respuesta ya se envió. */
    private function programarDespacho(): void
    {
        if (! config('agrotech.eventos.autodespacho') || app()->bound('outbox.despacho_programado')) {
            return;
        }

        app()->instance('outbox.despacho_programado', true);
        app()->terminating(fn() => app(self::class)->despachar());
    }
}
