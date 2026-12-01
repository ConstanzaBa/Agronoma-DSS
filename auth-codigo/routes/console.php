<?php

use App\Models\RestablecimientoContrasena;
use App\Models\TokenAcceso;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Purga de tokens vencidos (sesiones y recuperaciones de contraseña). Idempotente: se puede correr cuando se quiera.
// Con cron (* * * * * php artisan schedule:run) corre solo cada día; sin cron, el login hace una purga ocasional.
Artisan::command('tokens:purgar', function () {
    $sesiones = TokenAcceso::purgarVencidos();
    $recuperaciones = RestablecimientoContrasena::purgarVencidos();

    $this->info("Tokens de acceso vencidos borrados: {$sesiones}. Tokens de recuperación vencidos borrados: {$recuperaciones}.");
})->purpose('Borra los tokens de acceso y de recuperación de contraseña vencidos');

Schedule::command('tokens:purgar')->dailyAt('03:30');
