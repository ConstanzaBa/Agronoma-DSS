<?php

use App\Models\CodigoEstancia;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Marca como `vencido` los códigos de estancia activos cuya fecha pasó. Idempotente. No es imprescindible para la
// corrección (los listados y el registro ya tratan esos códigos como vencidos); solo deja el estado guardado al día.
// Uso manual. La ejecución periódica es el cron HTTP cada hora a POST /interno/marcar-codigos-vencidos (no hay Scheduler).
Artisan::command('codigos:marcar-vencidos', function () {
    $this->info('Códigos de estancia marcados como vencidos: ' . CodigoEstancia::marcarVencidos());
})->purpose('Marca como vencidos los códigos de estancia activos cuya fecha de vencimiento pasó');
