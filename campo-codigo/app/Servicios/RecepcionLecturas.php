<?php

namespace App\Servicios;

use App\Eventos\Evento;
use App\Eventos\Outbox;
use App\Models\Dispositivo;
use App\Models\Lectura;
use App\Models\Lote;
use App\Models\RegistroLluvia;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RecepcionLecturas
{
    public function __construct(private Outbox $outbox) {}

    /**
     * Único punto de entrada de lecturas: lo usan POST /lecturas (sensor real), la simulación de sensores
     * (POST /lotes/{id}/sincronizar-sensores) y el simulador interno. `$simulada` solo marca el origen de la
     * lectura: se guarda en la columna `simulada` y viaja como `datos.simulada` en el mismo evento `lectura.recibida`
     * (campo opcional del contrato v2), para que Alertas genere la alerta con normalidad pero no envíe correo real.
     * No cambia ninguna regla de secuencia ni de caché del lote, ni el tipo, la routing key o el flujo del evento.
     *
     * @return array{0:int,1:array} estado HTTP y cuerpo
     */
    public function recibir(Dispositivo $d, array $datos, bool $simulada = false): array
    {
        if (! $d->activo) {
            return [403, [
                'codigo' => 'sin_permiso',
                'mensaje' => 'Dispositivo inexistente o inactivo',
            ]];
        }

        // Una estancia dada de baja, una jerarquía incompleta o una cuenta que no está `activa` no aceptan lecturas.
        // Esta validación aplica tanto a POST /lecturas como al simulador.
        $estancia = $d->lote?->establecimiento;

        if (! $estancia || ! $estancia->cuenta?->administrador_usuario_id || $estancia->cuenta->estado !== 'activa') {
            Log::warning(
                'Lectura rechazada: el dispositivo no pertenece a una estancia activa',
                ['dispositivo_id' => $d->id]
            );

            return [403, [
                'codigo' => 'sin_permiso',
                'mensaje' => 'El dispositivo no pertenece a una estancia activa',
            ]];
        }

        $secuencia = (int) $datos['secuencia'];
        $medido = Carbon::parse($datos['medido_en'])->utc();

        // Lectura, caché del lote y evento de salida se confirman juntos (B-04); la entrega a Alertas
        // ocurre después de responder (B-05).
        return DB::transaction(fn() => $this->guardar($d, $datos, $secuencia, $medido, $simulada));
    }

    /** @return array{0:int,1:array} estado HTTP y cuerpo */
    private function guardar(Dispositivo $d, array $datos, int $secuencia, Carbon $medido, bool $simulada): array
    {
        // B-10. Primero se bloquea la fila del lote y recién después se escribe. Sin este orden, dos lecturas
        // simultáneas del mismo lote toman cada una el lock compartido de las claves foráneas (lote y sensor) al
        // insertar y luego ambas piden el exclusivo en el UPDATE: deadlock y un 500 evitable. Serializar por lote
        // dura lo que dura esta transacción (unas pocas sentencias, sin red).
        if (Lote::where('id', $d->lote_id)->lockForUpdate()->value('id') === null) {
            return [403, [
                'codigo' => 'sin_permiso',
                'mensaje' => 'El dispositivo no pertenece a una estancia activa',
            ]];
        }

        try {
            $lectura = Lectura::create([
                'dispositivo_id' => $d->id,
                'lote_id' => $d->lote_id,
                'secuencia' => $secuencia,
                'humedad_suelo_pct' => $datos['humedad_suelo_pct'],
                'humedad_aire_pct' => $datos['humedad_aire_pct'],
                'temperatura_c' => $datos['temperatura_c'],
                'precipitacion_mm' => $datos['precipitacion_mm'] ?? null,
                'medido_en' => $medido,
                'recibido_en' => now(),
                'simulada' => $simulada,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            $previa = Lectura::where('dispositivo_id', $d->id)
                ->where('secuencia', $secuencia)
                ->first();

            $distinta = $previa && (
                abs($previa->humedad_suelo_pct - (float) $datos['humedad_suelo_pct']) > 0.001
                || ! $previa->medido_en->equalTo($medido)
            );

            if ($distinta) {
                Log::warning('Secuencia repetida con datos distintos', [
                    'dispositivo_id' => $d->id,
                    'secuencia' => $secuencia,
                ]);

                return [409, [
                    'codigo' => 'secuencia_conflicto',
                    'mensaje' => 'Esa secuencia ya existe con otros datos',
                ]];
            }

            Log::info('Lectura duplicada ignorada', [
                'dispositivo_id' => $d->id,
                'secuencia' => $secuencia,
            ]);

            return [200, [
                'duplicada' => true,
                'secuencia' => $secuencia,
            ]];
        }

        $esNueva = Dispositivo::where('id', $d->id)
            ->where('ultima_secuencia', '<', $secuencia)
            ->update([
                'ultima_secuencia' => $secuencia,
                'ultima_conexion_en' => now(),
            ]) === 1;

        if ($esNueva) {
            Lote::where('id', $d->lote_id)->update([
                'ultima_humedad_suelo_pct' => $datos['humedad_suelo_pct'],
                'estado' => $this->estado((float) $datos['humedad_suelo_pct']),
            ]);
        } else {
            Dispositivo::where('id', $d->id)->update([
                'ultima_conexion_en' => now(),
            ]);

            Log::info('Lectura vieja guardada sin tocar el caché', [
                'dispositivo_id' => $d->id,
                'secuencia' => $secuencia,
            ]);
        }

        // Cuenta y estancia salen de la jerarquía propia de Campo
        // (dispositivo → lote → establecimiento), nunca del pedido del sensor.
        $establecimiento = $d->lote->establecimiento;

        $this->outbox->registrar(
            'lectura.recibida',
            Evento::crear('lectura_recibida', [
                'lote_id' => $d->lote_id,
                'dispositivo_id' => $d->id,
                'cuenta_id' => $establecimiento?->cuenta_id,
                'establecimiento_id' => $d->lote->establecimiento_id,
                'actor_usuario_id' => null,          // la origina un sensor, no una persona
                'destinatario_usuario_id' => null,   // Alertas la dirige a la cuenta y a la estancia
                'humedad_suelo_pct' => (float) $datos['humedad_suelo_pct'],
                'dias_sin_lluvia' => $this->diasSinLluvia($d->lote_id),
                'medido_en' => $medido->toIso8601String(),
                'simulada' => $simulada,             // origen de la lectura; Alertas no envía correo si es true
            ])
        );

        return [201, [
            'id' => $lectura->id,
            'duplicada' => false,
            'actualiza_cache' => $esNueva,
        ]];
    }

    private function estado(float $humedad): string
    {
        if ($humedad < config('agrotech.humedad_critica')) {
            return 'critical';
        }

        return $humedad < config('agrotech.humedad_advertencia')
            ? 'warning'
            : 'optimal';
    }

    private function diasSinLluvia(int $loteId): ?int
    {
        $ultima = RegistroLluvia::where('lote_id', $loteId)
            ->where('milimetros', '>', 0)
            ->max('fecha_registro');

        return $ultima
            ? (int) Carbon::parse($ultima)
                ->startOfDay()
                ->diffInDays(now()->startOfDay())
            : null;
    }
}
