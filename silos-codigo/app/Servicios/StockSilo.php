<?php

namespace App\Servicios;

use Illuminate\Support\Facades\DB;

class StockSilo
{
    /**
     * `stock_tn` sale de TODOS los movimientos (SUM(in) − SUM(out)); una anulación y su movimiento anulado se
     * compensan, así que no altera el resultado.
     *
     * `entradas_tn` y `salidas_tn` son totales efectivos: excluyen el movimiento anulado y su contramovimiento
     * (el que lleva `anula_movimiento_id`). El historial almacenado no se modifica.
     *
     * @return array{entradas_tn:float,salidas_tn:float,stock_tn:float}
     */
    public function calcular(int $siloId): array
    {
        // `a` es, si existe, la anulación de `m` (anula_movimiento_id es UNIQUE: a lo sumo una fila por movimiento).
        $efectivo = 'm.anula_movimiento_id IS NULL AND a.id IS NULL';

        $fila = DB::table('movimientos_silo as m')
            ->leftJoin('movimientos_silo as a', 'a.anula_movimiento_id', '=', 'm.id')
            ->where('m.silo_id', $siloId)
            ->selectRaw("COALESCE(SUM(CASE WHEN m.direccion = 'in' AND {$efectivo} THEN m.toneladas ELSE 0 END), 0) AS entradas")
            ->selectRaw("COALESCE(SUM(CASE WHEN m.direccion = 'out' AND {$efectivo} THEN m.toneladas ELSE 0 END), 0) AS salidas")
            ->selectRaw("COALESCE(SUM(CASE WHEN m.direccion = 'in' THEN m.toneladas ELSE -m.toneladas END), 0) AS neto")
            ->first();

        return [
            'entradas_tn' => round((float) $fila->entradas, 2),
            'salidas_tn' => round((float) $fila->salidas, 2),
            'stock_tn' => round((float) $fila->neto, 2),
        ];
    }
}
