<?php

return [
    'gateway_secret' => env('GATEWAY_SECRET'),
    'auth_url' => env('SERVICIO_AUTH_URL'),
    'alertas_url' => env('SERVICIO_ALERTAS_URL'),
    'codigo_estancia_dias' => (int) env('CODIGO_ESTANCIA_DIAS', 7),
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

    // Simulación de sensores (botón «Sincronizar sensores»). Por defecto solo en local/testing; en otros entornos se
    // habilita explícitamente con SIMULACION_SENSORES=true. Las lecturas generadas quedan marcadas `simulada = true`.
    'simulacion_sensores' => filter_var(
        env('SIMULACION_SENSORES', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
        FILTER_VALIDATE_BOOLEAN
    ),
    'humedad_critica' => (float) env('HUMEDAD_CRITICA', 15),
    'humedad_advertencia' => (float) env('HUMEDAD_ADVERTENCIA', 25),
];
