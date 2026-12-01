<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * B-15. Request ID de la plataforma.
 *
 * El Gateway es la autoridad del ID externo: lo genera por cada pedido del cliente. Este servicio solo lo acepta
 * cuando el pedido trae un X-Gateway-Secret válido (ver Http\Middleware\IdSolicitud) y lo reutiliza, tal cual, en
 * las llamadas internas que hace mientras atiende ese pedido. No se reenvía a proveedores externos.
 */
final class RequestId
{
    public const CABECERA = 'X-Request-Id';

    private const CLAVE = 'agrotech.id_solicitud';

    /** UUID o similar: 8 a 64 caracteres seguros (sin saltos de línea ni espacios, para no ensuciar los logs). */
    public static function valido(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{7,63}$/D', $id) === 1;
    }

    public static function generar(): string
    {
        return (string) Str::uuid();
    }

    public static function establecer(string $id): void
    {
        app()->instance(self::CLAVE, $id);
    }

    /** ID del pedido en curso; null fuera de un pedido HTTP (consola, cron por CLI). */
    public static function actual(): ?string
    {
        return app()->bound(self::CLAVE) ? app(self::CLAVE) : null;
    }

    /** Para sumar a las cabeceras de una llamada INTERNA: ['X-Request-Id' => id] o [] si no hay pedido en curso. */
    public static function cabeceras(): array
    {
        $id = self::actual();

        return $id === null ? [] : [self::CABECERA => $id];
    }
}
