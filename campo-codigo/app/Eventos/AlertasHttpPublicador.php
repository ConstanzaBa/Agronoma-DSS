<?php

namespace App\Eventos;

use App\Support\RequestId;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AlertasHttpPublicador implements PublicadorEventos
{
    /**
     * @throws EventoRechazado si Alertas responde 400/422 (el evento es inválido: reintentar no sirve).
     *                         Cualquier otro fallo (timeout, conexión, 5xx, 401/403...) devuelve false: es reintentable.
     */
    public function publicar(string $routingKey, array $evento): bool
    {
        $rechazo = null;

        try {
            $r = Http::withHeaders([
                'X-Gateway-Secret' => config('agrotech.gateway_secret'),
                'Accept' => 'application/json',
            ] + RequestId::cabeceras())->connectTimeout(3)->timeout(3)->post(
                rtrim((string) config('agrotech.alertas_url'), '/') . '/api/v1/interno/eventos',
                ['routing_key' => $routingKey, 'evento' => $evento]
            );

            if ($r->successful()) {
                return true;
            }

            if (in_array($r->status(), [400, 422], true)) {
                $rechazo = 'Alertas rechazó el evento por inválido (HTTP ' . $r->status() . ')';
            }

            Log::error('alertas rechazó el evento', ['estado' => $r->status(), 'event_id' => $evento['event_id']]);
        } catch (\Throwable $e) {
            Log::error('No se pudo entregar el evento a alertas; queda pendiente en la outbox', [
                'event_id' => $evento['event_id'],
                'error' => $e->getMessage(),
            ]);
        }

        if ($rechazo !== null) {
            throw new EventoRechazado($rechazo);
        }

        return false;
    }
}
