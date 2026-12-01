<?php

namespace App\Eventos;

use App\Proveedores\CircuitBreaker;
use App\Support\RequestId;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Entrega HTTP a Alertas (POST /interno/eventos).
 *
 * Circuit breaker `alertas` (el CircuitBreaker de siempre: 3 fallos seguidos abren el circuito 60 s). Fallo de
 * infraestructura = excepción de conexión/timeout o respuesta no exitosa distinta de 400/422. Un 400/422 NO cuenta:
 * Alertas respondió y el evento es inválido (EventoRechazado). Con el circuito abierto no se toca la red y se
 * devuelve false: el evento sigue `pendiente` y rige el backoff de la outbox.
 */
class AlertasHttpPublicador implements PublicadorEventos
{
    /**
     * @throws EventoRechazado si Alertas responde 400/422 (el evento es inválido: reintentar no sirve).
     *                         Cualquier otro fallo (timeout, conexión, 5xx, 401/403..., circuito abierto) devuelve false: es reintentable.
     */
    public function publicar(string $routingKey, array $evento): bool
    {
        $rechazo = null;

        try {
            $r = (new CircuitBreaker('alertas', 3, 60))->ejecutar(function () use ($routingKey, $evento) {
                $r = Http::withHeaders([
                    'X-Gateway-Secret' => config('agrotech.gateway_secret'),
                    'Accept' => 'application/json',
                ] + RequestId::cabeceras())->connectTimeout(3)->timeout(3)->post(
                    rtrim((string) config('agrotech.alertas_url'), '/') . '/api/v1/interno/eventos',
                    ['routing_key' => $routingKey, 'evento' => $evento]
                );

                if (! $r->successful() && ! in_array($r->status(), [400, 422], true)) {
                    throw new \RuntimeException('alertas respondió ' . $r->status());   // fallo de infraestructura
                }

                return $r;
            });

            if ($r->successful()) {
                return true;
            }

            $rechazo = 'Alertas rechazó el evento por inválido (HTTP ' . $r->status() . ')';

            Log::error('alertas rechazó el evento', ['estado' => $r->status(), 'event_id' => $evento['event_id']]);
        } catch (\Throwable $e) {
            Log::error('No se pudo entregar el evento a alertas; queda pendiente en la outbox', [
                'event_id' => $evento['event_id'],
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);
        }

        if ($rechazo !== null) {
            throw new EventoRechazado($rechazo);
        }

        return false;
    }
}
