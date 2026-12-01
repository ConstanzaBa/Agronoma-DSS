<?php

namespace App\Servicios;

/**
 * Contrato único de eventos Campo/Silos/Mercado → Alertas (B-07).
 *
 * Fuente de verdad en código de: versiones, tipos, su routing key y la forma canónica de `datos`.
 * La descripción formal está en resources/contratos/eventos.v2.schema.json y docs/CONTRATO_EVENTOS.md.
 *
 * Clase sin dependencias del framework: se puede probar con PHP solo.
 *
 * Versiones:
 *   v1 (histórica)  `datos.usuario_id` con tres significados según el productor. Solo se acepta para drenar
 *                   eventos que ya estaban en una outbox o en RabbitMQ al desplegar v2.
 *   v2 (actual)     `actor_usuario_id` / `destinatario_usuario_id` con un único significado cada uno.
 */
final class ContratoEventos
{
    public const VERSION_ACTUAL = 2;

    public const VERSIONES = [1, 2];

    /** tipo → routing key. Alertas decide por `tipo`; la routing key solo se verifica contra esta tabla. */
    public const TIPOS = [
        'lectura_recibida' => 'lectura.recibida',
        'silo_temperatura' => 'silo.temperatura',
        'indice_venta_calculado' => 'indice.venta',
        'cotizacion_actualizada' => 'cotizacion.actualizada',
    ];

    /** Tipos sin cuenta ni estancia: valen para todas las cuentas (el reparto lo decide Alertas). */
    public const TIPOS_GLOBALES = ['cotizacion_actualizada'];

    public static function tipoConocido(string $tipo): bool
    {
        return isset(self::TIPOS[$tipo]);
    }

    public static function esGlobal(string $tipo): bool
    {
        return in_array($tipo, self::TIPOS_GLOBALES, true);
    }

    public static function routingKeyDe(string $tipo): ?string
    {
        return self::TIPOS[$tipo] ?? null;
    }

    public static function tipoDe(string $routingKey): ?string
    {
        $tipo = array_search($routingKey, self::TIPOS, true);

        return $tipo === false ? null : $tipo;
    }

    /**
     * true si `routingKey` es la que corresponde al `tipo`. Un tipo desconocido nunca es compatible.
     */
    public static function compatible(string $tipo, string $routingKey): bool
    {
        return (self::TIPOS[$tipo] ?? null) === $routingKey;
    }

    /**
     * Lleva cualquier versión a la forma canónica que consume el resto de Alertas:
     *
     *   datos.cuenta_id                 ?int
     *   datos.establecimiento_id        ?int
     *   datos.actor_usuario_id          ?int   quien originó el evento (null = sensor o sistema)
     *   datos.destinatario_usuario_id   ?int   usuario concreto al que va dirigida (null = toda la cuenta/estancia)
     *
     * y sin `usuario_id`. Es idempotente: normalizar(normalizar($e)) == normalizar($e).
     *
     * v1 → canónico: `usuario_id` pasa a `destinatario_usuario_id`, que es el efecto que tenía en Alertas
     * (se guardaba como dueño de la alerta y como respaldo del correo). Además, en `indice_venta_calculado`
     * ese `usuario_id` era quien calculó el índice, así que también es `actor_usuario_id`.
     * En v2 un `usuario_id` suelto se ignora: no tiene significado.
     */
    public static function normalizar(array $evento): array
    {
        $datos = $evento['datos'] ?? [];

        if (! is_array($datos)) {
            return $evento;
        }

        $version = (int) ($evento['version'] ?? self::VERSION_ACTUAL);

        if ($version === 1 && array_key_exists('usuario_id', $datos)) {
            $legado = self::entero($datos['usuario_id']);

            if (! array_key_exists('destinatario_usuario_id', $datos)) {
                $datos['destinatario_usuario_id'] = $legado;
            }

            if (($evento['tipo'] ?? null) === 'indice_venta_calculado' && ! array_key_exists('actor_usuario_id', $datos)) {
                $datos['actor_usuario_id'] = $legado;
            }
        }

        unset($datos['usuario_id']);

        foreach (['cuenta_id', 'establecimiento_id', 'actor_usuario_id', 'destinatario_usuario_id'] as $campo) {
            $datos[$campo] = self::entero($datos[$campo] ?? null);
        }

        $evento['datos'] = $datos;

        return $evento;
    }

    private static function entero(mixed $valor): ?int
    {
        return ($valor === null || $valor === '') ? null : (int) $valor;
    }
}
