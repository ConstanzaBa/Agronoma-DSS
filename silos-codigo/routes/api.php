<?php

use App\Http\Controllers\EventosInternoController;
use App\Http\Controllers\InternoController;
use App\Http\Controllers\MovimientoController;
use App\Http\Controllers\SiloController;
use Illuminate\Support\Facades\Route;

Route::pattern('id', '[0-9]+');
Route::pattern('mid', '[0-9]+');

Route::middleware('gateway')->group(function () {
    Route::middleware('usuario')->group(function () {
        Route::get('/silos', [SiloController::class, 'index']);
        Route::post('/silos', [SiloController::class, 'store'])->middleware('admin');
        Route::get('/silos/{id}', [SiloController::class, 'show']);
        Route::put('/silos/{id}', [SiloController::class, 'update'])->middleware('admin');
        Route::delete('/silos/{id}', [SiloController::class, 'destroy'])->middleware('admin');
        Route::put('/silos/{id}/mediciones', [SiloController::class, 'mediciones']);
        Route::get('/silos/{id}/mediciones', [SiloController::class, 'historialMediciones']);
        Route::get('/silos/{id}/stock', [SiloController::class, 'stock']);
        Route::get('/silos/{id}/movimientos', [MovimientoController::class, 'index']);
        Route::post('/silos/{id}/movimientos', [MovimientoController::class, 'store']);
        Route::post('/silos/{id}/movimientos/{mid}/anulacion', [MovimientoController::class, 'anular'])->middleware('admin');
    });

    Route::get('/interno/silos/{id}/resumen', [InternoController::class, 'resumen']);
    Route::post('/interno/despachar-eventos', [EventosInternoController::class, 'despachar']);
});
