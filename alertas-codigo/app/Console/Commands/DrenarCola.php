<?php

namespace App\Console\Commands;

use App\Servicios\ProcesadorCola;
use Illuminate\Console\Command;

/**
 * Una pasada acotada de ProcesadorCola::drenar(20): retira de RabbitMQ lo que haya (si COLA_DRIVER=rabbitmq) y procesa
 * la cola de la base. Termina siempre: no es un worker ni un bucle. Lo ejecuta el Scheduler (routes/console.php).
 */
class DrenarCola extends Command
{
    protected $signature = 'alertas:drenar';

    protected $description = 'Retira eventos de RabbitMQ y procesa la cola de Alertas en una pasada acotada';

    public function handle(ProcesadorCola $procesador): int
    {
        $r = $procesador->drenar(20);

        if ($r['omitido']) {
            $this->line('Otro proceso está drenando la cola: se omite esta pasada.');
        } else {
            $this->info("Drenado: {$r['desde_rabbit']} evento(s) tomados de RabbitMQ, {$r['pendientes']} pendiente(s) en la base.");
        }

        return self::SUCCESS;
    }
}
