<?php

namespace App\Eventos;

use Illuminate\Support\Str;

/**
 * Sobre de los eventos hacia Alertas. Contrato v2 (B-07): ver docs/CONTRATO_EVENTOS.md de Alertas.
 *
 * `datos` lleva, según el tipo: cuenta_id, establecimiento_id, actor_usuario_id (quien originó el evento; null si es
 * un sensor o el sistema) y destinatario_usuario_id (usuario concreto al que va dirigida; null = toda la cuenta).
 * Ya no se envía `usuario_id`.
 */
final class Evento
{
    public const VERSION = 2;

    public static function crear(string $tipo, array $datos, int $version = self::VERSION): array
    {
        return [
            'event_id' => (string) Str::uuid(),
            'tipo' => $tipo,
            'version' => $version,
            'ocurrido_en' => self::ahora(),
            'datos' => $datos,
        ];
    }

    /** UTC con microsegundos: Alertas ordena los eventos de una misma entidad por esta marca (B-08). */
    public static function ahora(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s.u\Z');
    }
}
