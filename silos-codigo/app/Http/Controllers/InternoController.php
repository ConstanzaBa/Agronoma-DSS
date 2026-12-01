<?php

namespace App\Http\Controllers;

use App\Models\Silo;
use App\Servicios\StockSilo;
use App\Support\Respuesta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class InternoController extends Controller
{
    /**
     * Resumen de un silo para otros servicios. Además del secreto del Gateway (middleware `gateway`) exige `X-Cuenta-Id`:
     * el silo se busca dentro de esa cuenta (scope `deLaCuenta`), así que Silos decide la pertenencia sin depender del
     * consumidor. Sin cabecera válida → 401 no_autenticado (falla cerrado); silo de otra cuenta o inexistente → 404.
     * Un silo dado de baja se devuelve igual, con `dado_de_baja_en` informado.
     */
    public function resumen(Request $request, int $id, StockSilo $stock): JsonResponse
    {
        $valor = (string) $request->header('X-Cuenta-Id', '');

        if (! ctype_digit($valor) || (int) $valor <= 0) {
            Log::warning('Resumen interno sin X-Cuenta-Id válido', ['silo_id' => $id]);

            return Respuesta::error('no_autenticado', 'Falta la cuenta del pedido', 401);
        }

        $cuenta = (int) $valor;
        $silo = Silo::deLaCuenta($cuenta)->findOrFail($id);
        Log::debug('Resumen de silo pedido por otro servicio', ['silo_id' => $silo->id, 'cuenta_id' => $cuenta]);

        return response()->json([
            'silo_id' => $silo->id,
            'cuenta_id' => $silo->cuenta_id,
            'establecimiento_id' => $silo->establecimiento_id,
            'usuario_id' => $silo->usuario_id,
            'tipo_cultivo_id' => $silo->tipo_cultivo_id,
            'humedad_grano_pct' => $silo->humedad_grano_pct,
            'temperatura_nucleo_c' => $silo->temperatura_nucleo_c,
            'temperatura_limite_c' => $silo->temperatura_limite_c,
            'capacidad_tn' => $silo->capacidad_tn,
            'almacenado_desde' => $silo->almacenado_desde?->format('Y-m-d'),
            'stock_tn' => $stock->calcular($silo->id)['stock_tn'],
            'medido_en' => $silo->medido_en?->toJSON(),
            'dado_de_baja_en' => $silo->dado_de_baja_en?->toJSON(),
        ]);
    }
}
