<?php

return [
    'gateway_secret' => env('GATEWAY_SECRET'),
    'alertas_url' => env('SERVICIO_ALERTAS_URL'),
    'campo_url' => env('SERVICIO_CAMPO_URL'),
    'cola_driver' => env('COLA_DRIVER', 'database'),

    // Outbox de eventos (B-04/B-05/B-09): reintentos acotados y despacho fuera del pedido.
    'eventos' => [
        'max_intentos' => (int) env('EVENTOS_MAX_INTENTOS', 8),
        'backoff_segundos' => array_values(array_filter(array_map('intval', explode(',', (string) env('EVENTOS_BACKOFF_SEGUNDOS', '30,120,600,1800,3600,7200,14400'))))),
        'lote' => (int) env('EVENTOS_LOTE', 20),
        'segundos' => (int) env('EVENTOS_SEGUNDOS', 15),
        'retencion_dias' => (int) env('EVENTOS_RETENCION_DIAS', 7),
        'autodespacho' => (bool) env('EVENTOS_AUTODESPACHO', true),
    ],
];
