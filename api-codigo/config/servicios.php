<?php

return [
    'secreto' => env('GATEWAY_SECRET'),
    'estado_para_admins' => (bool) env('ESTADO_PARA_ADMINS', false),
    'cors_origen' => env('CORS_ORIGEN', 'https://agronoma.site'),
    'token_ttl' => (int) env('TOKEN_CACHE_SEGUNDOS', 60),
    'token_ttl_dispositivo' => (int) env('TOKEN_CACHE_DISPOSITIVO_SEGUNDOS', 5),

    'servicios' => [
        // timeout = pedidos normales del proxy; timeout_validar = POST interno/tokens/validar (solo consulta un token).
        'auth' => ['url' => env('SERVICIO_AUTH_URL'), 'timeout' => 3, 'timeout_validar' => 3],
        'campo' => ['url' => env('SERVICIO_CAMPO_URL'), 'timeout' => 3],
        'silos' => ['url' => env('SERVICIO_SILOS_URL'), 'timeout' => 3],
        'mercado' => ['url' => env('SERVICIO_MERCADO_URL'), 'timeout' => 5],
        'alertas' => ['url' => env('SERVICIO_ALERTAS_URL'), 'timeout' => 3],
    ],

    // Timeout (segundos) de las rutas públicas de Auth, según el flujo real de cada una:
    //  - login:        sin llamadas a otros servicios (consulta + hash de contraseña).
    //  - registro:     Auth llama a Campo (5 s) y, si falla, compensa en Campo (otros 5 s) = 10 s + margen.
    //  - contratacion: Campo (5 s) + envío del correo + compensación en Campo (5 s) si algo falla.
    //  - recuperar-contrasena: Auth responde 202 y envía el correo después de responder; si el hosting no corta la
    //                  respuesta antes de terminar, el envío SMTP cuenta (MAIL_TIMEOUT): mismo margen que contratacion.
    //  - restablecer-contrasena: solo base de datos y hash de la contraseña, sin llamadas a otros servicios.
    // Un timeout menor haría responder 503 por operaciones que Auth todavía puede completar.
    'auth_publico' => [
        'login' => 8,
        'registro' => 15,
        'contratacion' => 20,
        'recuperar-contrasena' => 20,
        'restablecer-contrasena' => 8,
    ],

    'breaker' => [
        'umbral' => 5,              // fallos seguidos para abrir
        'segundos_abierto' => 30,   // tiempo abierto antes de dejar pasar una llamada de prueba
    ],

    'limites' => [
        'usuario' => (int) env('LIMITE_USUARIO', 120),
        'publico' => (int) env('LIMITE_PUBLICO', 10),
        // Autenticaciones fallidas (token inválido, no cacheado) por minuto e IP. 0 = sin límite.
        'auth_fallida' => (int) env('LIMITE_AUTH_FALLIDA', 30),
    ],
];
