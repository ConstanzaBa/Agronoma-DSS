<?php

use App\Http\Controllers\CotizacionController;
use App\Http\Controllers\DivisaController;
use App\Http\Controllers\EventosInternoController;
use App\Http\Controllers\IndiceVentaController;
use App\Http\Controllers\InsumoController;
use App\Http\Controllers\InternoController;
use App\Http\Controllers\MargenController;
use App\Http\Controllers\SupuestoController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::pattern('tipo_cultivo_id', '[0-9]+');
Route::pattern('silo_id', '[0-9]+');

Route::middleware('gateway')->group(function () {
    Route::middleware('usuario')->group(function () {
        // ── Globales de mercado: lectura para cualquier usuario autenticado ──
        Route::get('/cotizaciones', [CotizacionController::class, 'index']);
        Route::get('/cotizaciones/ultima', [CotizacionController::class, 'ultima']);
        Route::get('/divisas', [DivisaController::class, 'index']);
        Route::get('/divisas/ultima', [DivisaController::class, 'ultima']);
        Route::get('/insumos', [InsumoController::class, 'index']);

        // Escritura global: la bloquea para toda cuenta (ver DatoGlobalSoloSistema).
        Route::middleware('dato_global')->group(function () {
            Route::post('/cotizaciones', [CotizacionController::class, 'store']);
            Route::post('/divisas', [DivisaController::class, 'store']);
            Route::post('/insumos', [InsumoController::class, 'store']);
        });

        // ── Información privada de la cuenta (costos, margen, decisiones de venta): solo admin ──
        Route::middleware('admin')->group(function () {
            Route::get('/supuestos-margen/{tipo_cultivo_id}', [SupuestoController::class, 'show']);
            Route::put('/supuestos-margen/{tipo_cultivo_id}', [SupuestoController::class, 'update']);
            Route::get('/margen/{tipo_cultivo_id}', [MargenController::class, 'show']);
            Route::get('/silos/{silo_id}/indice-venta', [IndiceVentaController::class, 'show']);
            Route::post('/silos/{silo_id}/indice-venta', [IndiceVentaController::class, 'store']);
            Route::get('/silos/{silo_id}/indice-venta/historial', [IndiceVentaController::class, 'historial']);
        });
    });

    // Rutas internas: solo X-Gateway-Secret, sin identidad de usuario. El Gateway no las expone a los clientes.
    Route::post('/interno/actualizar-precios', [InternoController::class, 'actualizarPrecios']);
    Route::post('/interno/despachar-eventos', [EventosInternoController::class, 'despachar']);

    // Carga manual de datos globales por el sistema (operación/cron/soporte). Reutilizan los store() de siempre:
    // misma validación y mismo resultado (fuente = manual). Las rutas públicas de arriba siguen siendo 403 dato_global.
    Route::post('/interno/insumos', [InsumoController::class, 'store']);
    Route::post('/interno/divisas', [DivisaController::class, 'store']);
});

// Sin X-Gateway-Secret: lo llama un tercero y se protege con la firma HMAC.
// B-06: límite de pedidos propio (no pasa por el Gateway) + ventana temporal sobre el `timestamp` firmado.
Route::post('/webhooks/cotizaciones', [WebhookController::class, 'cotizaciones'])->middleware('limitar_webhook');
