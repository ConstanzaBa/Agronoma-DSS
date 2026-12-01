<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Drenado periódico de la cola de Alertas (RabbitMQ → jobs → alertas). Cada ejecución es acotada (alertas:drenar
 * termina siempre) y no se solapa consigo misma.
 *
 * Use UN solo mecanismo de ejecución por entorno (no ambos a la vez):
 *   - Scheduler: local `php artisan schedule:work`; producción, cron del sistema cada minuto `php artisan schedule:run`.
 *   - o cron HTTP a POST /interno/procesar-cola (entonces no dispare el Scheduler en ese entorno).
 */
$drenado = Schedule::command('alertas:drenar')
    ->withoutOverlapping(2);    // si un proceso muere, el candado caduca a los 2 minutos (por defecto serían 24 h)

match (max(5, (int) config('agrotech.drenado.intervalo_segundos'))) {
    5 => $drenado->everyFiveSeconds(),
    10 => $drenado->everyTenSeconds(),
    15 => $drenado->everyFifteenSeconds(),
    20 => $drenado->everyTwentySeconds(),
    30 => $drenado->everyThirtySeconds(),
    default => $drenado->everyMinute(),
};
