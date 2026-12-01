<?php

namespace App\Jobs;

use App\Excepciones\EventoInvalido;
use App\Servicios\ManejadorEventos;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class ProcesarEvento implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // B-09: máximo 3 intentos con espera de 10 s, 60 s y 300 s; agotados, queda en failed_jobs.
    public $tries = 3;
    public $backoff = [10, 60, 300];

    /**
     * Routing key del transporte (HTTP o RabbitMQ), para comprobar que corresponde al tipo (B-07).
     * Propiedad con valor por defecto y no promovida: los jobs ya encolados sin ella se siguen deserializando.
     */
    public ?string $routingKey = null;

    public function __construct(public array $evento, ?string $routingKey = null)
    {
        $this->routingKey = $routingKey;
    }

    public function handle(ManejadorEventos $manejador): void
    {
        try {
            $manejador->manejar($this->evento, $this->routingKey);
        } catch (EventoInvalido $e) {
            Log::warning('Evento inválido: va a failed_jobs (cola de eventos muertos)', ['errores' => $e->errores]);
            $this->fail($e);
        }
    }

    /** Fallo final (evento inválido o intentos agotados): Laravel ya lo dejó en failed_jobs; esto lo hace visible. */
    public function failed(\Throwable $e): void
    {
        Log::error('Evento descartado definitivamente: quedó registrado en failed_jobs', [
            'event_id' => $this->evento['event_id'] ?? null,
            'tipo' => $this->evento['tipo'] ?? null,
            'error' => $e->getMessage(),
        ]);
    }
}
