<?php

namespace App\Eventos;

use App\Proveedores\CircuitBreaker;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Publica por la API HTTP de gestión de RabbitMQ y, si no se puede, delega en el respaldo HTTP a Alertas.
 *
 * Circuit breaker `rabbit` (el CircuitBreaker de siempre: 3 fallos seguidos abren el circuito 60 s). Cuenta como fallo
 * de infraestructura: excepción de conexión/timeout, cualquier respuesta no exitosa salvo 400/422, y una respuesta 2xx
 * que no enruta el evento (`routed` distinto de `true`). Un 400/422 significa que RabbitMQ respondió y rechazó ese
 * pedido: no cuenta como fallo, pero igualmente se usa el respaldo. Con el circuito abierto no se toca la red y se pasa
 * directo al respaldo: el fallback a Alertas se conserva.
 */
class RabbitPublicador implements PublicadorEventos
{
    public function __construct(private AlertasHttpPublicador $respaldo) {}

    public function publicar(string $routingKey, array $evento): bool
    {
        try {
            $r = (new CircuitBreaker('rabbit', 3, 60))->ejecutar(function () use ($routingKey, $evento) {
                $url = rtrim((string) config('rabbit.url'), '/')
                    . '/api/exchanges/' . urlencode((string) config('rabbit.vhost')) . '/agrotech.eventos/publish';

                $r = Http::withBasicAuth((string) config('rabbit.user'), (string) config('rabbit.pass'))
                    ->timeout(3)
                    ->post($url, [
                        'properties' => ['delivery_mode' => 2],
                        'routing_key' => $routingKey,
                        'payload' => json_encode($evento),
                        'payload_encoding' => 'string',
                    ]);

                if (! $r->successful() && ! in_array($r->status(), [400, 422], true)) {
                    throw new \RuntimeException('rabbitmq respondió ' . $r->status());   // fallo de infraestructura
                }

                if ($r->successful() && $r->json('routed') !== true) {
                    throw new \RuntimeException('rabbitmq no enrutó el evento');          // aceptó pero no lo dejó en ninguna cola
                }

                return $r;
            });

            if ($r->successful()) {
                return true;
            }

            Log::warning('RabbitMQ rechazó el evento por inválido; uso el respaldo HTTP', ['estado' => $r->status(), 'event_id' => $evento['event_id']]);
        } catch (\Throwable $e) {
            Log::warning('RabbitMQ no disponible; uso el respaldo HTTP', ['error' => mb_substr($e->getMessage(), 0, 200), 'event_id' => $evento['event_id']]);
        }

        return $this->respaldo->publicar($routingKey, $evento);
    }
}
