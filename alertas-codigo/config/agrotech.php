<?php

return [
    'gateway_secret' => env('GATEWAY_SECRET'),
    'auth_url' => env('SERVICIO_AUTH_URL'),
    'cola_driver' => env('COLA_DRIVER', 'database'),

    // Frecuencia del drenado programado (Scheduler): 5, 10, 15, 20 o 30 segundos; cualquier otro valor = cada minuto.
    'drenado' => [
        'intervalo_segundos' => (int) env('ALERTAS_DRENADO_INTERVALO', 10),
    ],

    'correo_activo' => (bool) env('CORREO_ACTIVO', false),
    'correo_severidades' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORREO_SEVERIDADES', 'critical'))))),

    // Eventos (B-07/B-08): `ocurrido_en` no puede adelantarse más que esto al reloj de Alertas (desfase entre servidores).
    'eventos' => [
        'tolerancia_futuro_segundos' => (int) env('EVENTOS_TOLERANCIA_FUTURO_SEGUNDOS', 300),

        // Purga diaria de `eventos_procesados` (ver ProcesadorCola). El código aplica un mínimo de 7 días.
        'retencion_dias' => (int) env('EVENTOS_RETENCION_DIAS', 30),
    ],

    // Los ids tienen que coincidir con campo.tipos_cultivo.
    'cultivos' => [1 => 'soja', 2 => 'maíz', 3 => 'trigo'],
];
