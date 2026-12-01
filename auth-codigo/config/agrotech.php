<?php

return [
    'gateway_secret' => env('GATEWAY_SECRET'),
    'campo_url' => env('SERVICIO_CAMPO_URL'),

    // B-01: throttle del login. Solo cuentan los intentos fallidos (por correo + IP) dentro de la ventana.
    'login' => [
        'max_intentos' => (int) env('LOGIN_MAX_INTENTOS', 5),
        'ventana_segundos' => (int) env('LOGIN_VENTANA_SEGUNDOS', 900),
    ],

    // Recuperación de contraseña por correo: token de un solo uso con vencimiento; los pedidos se limitan por correo.
    'recuperacion' => [
        'vigencia_minutos' => (int) env('RECUPERACION_VIGENCIA_MINUTOS', 60),
        'max_solicitudes' => (int) env('RECUPERACION_MAX_SOLICITUDES', 3),
        'ventana_segundos' => (int) env('RECUPERACION_VENTANA_SEGUNDOS', 900),
        // Opcional: URL de la pantalla del frontend que recibe ?token=... Si no se define, el correo trae solo el código.
        'url' => env('RECUPERACION_URL'),
    ],
];
