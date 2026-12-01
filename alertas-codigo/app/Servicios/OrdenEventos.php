<?php

namespace App\Servicios;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Control de eventos fuera de orden (B-08).
 *
 * Alertas recibe eventos por RabbitMQ y por HTTP, con reintentos y backoff de las outbox de los productores, así
 * que un evento viejo puede llegar después de uno nuevo de la misma entidad. Para cada entidad se guarda el
 * instante del último evento aplicado (tabla `orden_eventos`); uno anterior se descarta sin crear ni escalar alertas.
 *
 * Entidad (clave)  lote:{lote_id} | silo_temp:{silo_id} | indice:{silo_id} | cotizacion:{tipo_cultivo_id}
 * Instante         min(datos.medido_en, ocurrido_en); sin `medido_en` (silo v1, índice, cotización), ocurrido_en.
 *                  El tope `ocurrido_en` (lo fija el servicio productor) impide que un `medido_en` adelantado
 *                  —reloj desfasado de un sensor— deje a la entidad "en el futuro" y silencie los eventos siguientes.
 * Empate           No es obsoleto (las marcas de v1 tienen precisión de segundos): se procesa.
 *
 * La comparación y la escritura son una sola sentencia `UPDATE ... WHERE ordenado_en <= :instante`, atómica en
 * MySQL y SQLite. Debe llamarse dentro de la misma transacción que genera las alertas: si esa transacción
 * se revierte, también se revierte el avance y el evento se puede reprocesar.
 */
class OrdenEventos
{
    /** Formato de almacenamiento: UTC, ancho fijo, comparable como texto y como datetime(6). */
    public const FORMATO = 'Y-m-d H:i:s.u';

    /**
     * @return string|null clave de la entidad; null si el tipo no tiene orden (no debería ocurrir tras validar)
     */
    public static function clave(array $evento): ?string
    {
        $d = $evento['datos'] ?? [];

        return match ($evento['tipo'] ?? null) {
            'lectura_recibida' => 'lote:' . (int) ($d['lote_id'] ?? 0),
            'silo_temperatura' => 'silo_temp:' . (int) ($d['silo_id'] ?? 0),
            'indice_venta_calculado' => 'indice:' . (int) ($d['silo_id'] ?? 0),
            'cotizacion_actualizada' => 'cotizacion:' . (int) ($d['tipo_cultivo_id'] ?? 0),
            default => null,
        };
    }

    /** Instante de orden en UTC (ver la regla en la descripción de la clase). */
    public static function instante(array $evento): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $ocurrido = (new DateTimeImmutable((string) $evento['ocurrido_en']))->setTimezone($utc);
        $medidoCrudo = $evento['datos']['medido_en'] ?? null;

        if ($medidoCrudo === null || $medidoCrudo === '') {
            return $ocurrido;
        }

        $medido = (new DateTimeImmutable((string) $medidoCrudo))->setTimezone($utc);

        return $medido < $ocurrido ? $medido : $ocurrido;
    }

    /**
     * Registra el evento como el más reciente de su entidad si no hay uno posterior.
     *
     * @return bool true: el evento es el más nuevo (o empata) y debe aplicarse; false: es obsoleto, descartarlo.
     */
    public function avanzar(array $evento): bool
    {
        $clave = self::clave($evento);

        if ($clave === null) {
            return true;
        }

        $instante = self::instante($evento)->format(self::FORMATO);

        for ($intento = 0; $intento < 3; $intento++) {
            // Cambia también event_id (siempre distinto): así MySQL cuenta la fila como modificada aunque el
            // instante empate y el UPDATE nunca devuelve 0 por "valores idénticos".
            $actualizadas = DB::table('orden_eventos')
                ->where('clave', $clave)
                ->where('ordenado_en', '<=', $instante)
                ->update(['ordenado_en' => $instante, 'event_id' => $evento['event_id']]);

            if ($actualizadas > 0) {
                return true;
            }

            if (DB::table('orden_eventos')->where('clave', $clave)->exists()) {
                return false;   // la fila existe y su instante es posterior
            }

            try {
                DB::table('orden_eventos')->insert([
                    'clave' => $clave,
                    'event_id' => $evento['event_id'],
                    'ordenado_en' => $instante,
                ]);

                return true;
            } catch (UniqueConstraintViolationException $e) {
                // Otro proceso la creó entre el UPDATE y el INSERT: se vuelve a comparar contra su valor.
            }
        }

        // No se descarta en silencio: la excepción hace reintentar el job (ProcesarEvento) con la transacción revertida.
        throw new \RuntimeException("No se pudo registrar el orden del evento para {$clave}");
    }
}
