<?php

namespace App\Servicios;

use App\Jobs\EnviarCorreoAlerta;
use App\Models\Alerta;
use App\Models\EventoProcesado;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManejadorEventos
{
    public function __construct(
        private ValidadorEventos $validador,
        private GeneradorAlertas $generador,
        private OrdenEventos $orden,
    ) {}

    /**
     * @param string|null $routingKey la del transporte, si se conoce (debe corresponder al tipo del evento)
     * @throws \App\Excepciones\EventoInvalido
     */
    public function manejar(array $evento, ?string $routingKey = null): void
    {
        $this->validador->validar($evento, $routingKey);

        // v1 sigue aceptándose deliberadamente (ver docs/CONTRATO_EVENTOS.md); este aviso deja evidencia operativa de si aún llega.
        if ((int) ($evento['version'] ?? 0) === 1) {
            Log::warning('Evento v1 aceptado (contrato histórico)', [
                'event_id' => $evento['event_id'] ?? null,
                'tipo' => $evento['tipo'] ?? null,
                'routing_key' => $routingKey,
            ]);
        }

        // A partir de aquí todo trabaja con la forma canónica (v1 y v2 se vuelven iguales).
        $evento = ContratoEventos::normalizar($evento);

        $alertas = DB::transaction(function () use ($evento) {
            try {
                $registro = EventoProcesado::create([
                    'event_id' => $evento['event_id'],
                    'tipo' => $evento['tipo'],
                    'resultado' => 'aplicado',
                    'procesado_en' => now(),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                Log::info('Evento duplicado descartado', ['event_id' => $evento['event_id']]);

                return null;
            }

            // B-08: el avance del orden y las alertas se confirman (o se revierten) juntos.
            if (! $this->orden->avanzar($evento)) {
                $registro->update(['resultado' => 'obsoleto']);
                Log::warning('Evento obsoleto descartado: ya se procesó uno más reciente de la misma entidad', [
                    'event_id' => $evento['event_id'],
                    'tipo' => $evento['tipo'],
                    'entidad' => OrdenEventos::clave($evento),
                    'instante' => OrdenEventos::instante($evento)->format(OrdenEventos::FORMATO),
                ]);

                return [];
            }

            return $this->generador->desdeEvento($evento);
        });

        // Una lectura simulada genera y guarda sus alertas como cualquier otra, pero no avisa por correo real.
        $simulada = $evento['tipo'] === 'lectura_recibida' && ! empty($evento['datos']['simulada']);

        foreach ($alertas ?? [] as $alerta) {
            if ($simulada) {
                Log::info('Correo omitido: la alerta proviene de una lectura simulada', [
                    'alerta_id' => $alerta->id,
                    'event_id' => $evento['event_id'],
                ]);

                continue;
            }

            $this->avisarPorCorreo($alerta);
        }
    }

    private function avisarPorCorreo(Alerta $alerta): void
    {
        if (! config('agrotech.correo_activo') || ! in_array($alerta->severidad, config('agrotech.correo_severidades'), true)) {
            return;
        }

        EnviarCorreoAlerta::dispatch($alerta->id, $alerta->usuario_id, $alerta->titulo)->onQueue('alertas.correos');
        Log::info('Comando EnviarCorreoAlerta encolado', ['alerta_id' => $alerta->id]);
    }
}
