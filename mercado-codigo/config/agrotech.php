<?php

return [
    'gateway_secret' => env('GATEWAY_SECRET'),
    'silos_url' => env('SERVICIO_SILOS_URL'),
    'campo_url' => env('SERVICIO_CAMPO_URL'),   // catálogo de cultivos (B-14)
    'alertas_url' => env('SERVICIO_ALERTAS_URL'),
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

    'precios_api_url' => env('PRECIOS_API_URL'),                // granos.ar
    'precios_api_key' => env('PRECIOS_API_KEY'),                // opcional en granos.ar
    'webhook_secret' => env('WEBHOOK_HMAC_SECRET'),

    // B-06: el webhook de cotizaciones no pasa por el Gateway, así que Mercado se protege solo.
    // `timestamp` viaja dentro del cuerpo firmado: el HMAC lo cubre y no se puede renovar sin la clave.
    // Estos valores NO tienen relación con EVENTOS_TOLERANCIA_FUTURO_SEGUNDOS (eventos internos de Alertas, G3).
    'webhook' => [
        'ventana_segundos' => (int) env('WEBHOOK_VENTANA_SEGUNDOS', 300),                   // antigüedad máxima aceptada
        'tolerancia_futuro_segundos' => (int) env('WEBHOOK_TOLERANCIA_FUTURO_SEGUNDOS', 60), // desfase de reloj hacia adelante
        'limite_por_minuto' => (int) env('WEBHOOK_LIMITE_POR_MINUTO', 60),                  // pedidos por IP y por minuto
    ],
    'dolar_pesificacion' => env('DOLAR_PESIFICACION', 'oficial_bna'),

    // B-13: qué hace una LECTURA (GET ultima / margen / índice) cuando falta el dato de hoy.
    //   diferida (por defecto): responde con lo guardado y actualiza DESPUÉS de enviar la respuesta. Solo si no hay
    //     ningún dato guardado (arranque en frío) la lectura espera al proveedor.
    //   desactivada: la lectura nunca toca a los proveedores; actualiza solo el cron (POST /interno/actualizar-precios).
    'actualizacion' => [
        'en_lectura' => env('MERCADO_ACTUALIZACION_EN_LECTURA', 'diferida'),
    ],

    // B-14: el límite de humedad lo define Campo por cultivo (tipos_cultivo.limite_humedad_pct). Este valor solo
    // se usa de respaldo: silo sin cultivo o cultivo sin límite en Campo (vid, frutales).
    'humedad_grano_max' => (float) env('HUMEDAD_GRANO_MAX', 14.0),

    // Cultivos que cotiza el proveedor. Los ids ya no se duplican aquí: se resuelven por nombre desde el catálogo
    // de Campo (autoridad). `nombre` debe existir en Campo (sin distinguir tildes); clave_api es el nombre del
    // grano en granos.ar (maiz va sin tilde).
    'cultivos' => [
        ['nombre' => 'soja', 'clave_api' => 'soja'],
        ['nombre' => 'maíz', 'clave_api' => 'maiz'],
        ['nombre' => 'trigo', 'clave_api' => 'trigo'],
    ],
];
