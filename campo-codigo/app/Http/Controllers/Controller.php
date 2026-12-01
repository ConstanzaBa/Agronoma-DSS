<?php

namespace App\Http\Controllers;

use App\Models\Cuenta;
use App\Support\ContextoCuenta;
use App\Support\Respuesta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

abstract class Controller
{
    protected function contexto(Request $request): ContextoCuenta
    {
        return $request->attributes->get('contexto');
    }

    /**
     * B-10. Comprueba el cupo del plan y crea el recurso en una misma transacción corta, serializada por cuenta:
     * se bloquea la fila de `cuentas` (entidad estable que ya existe), así dos pedidos simultáneos no pueden
     * pasar ambos el límite. Sin contadores persistidos: el uso se sigue calculando con COUNT.
     *
     * $crear corre con el bloqueo tomado y el cupo verificado: debe ser breve y sin red (ni HTTP) ni validación.
     *
     * @return mixed lo que devuelva $crear, o la respuesta 403 `limite_plan` (JsonResponse) si no hay cupo
     */
    protected function conCupo(Request $request, string $recurso, callable $crear): mixed
    {
        $cuentaId = $this->contexto($request)->cuentaId;

        return DB::transaction(function () use ($cuentaId, $recurso, $crear) {
            $cuenta = Cuenta::lockForUpdate()->findOrFail($cuentaId);

            if ($cuenta->limiteAlcanzado($recurso)) {
                return Respuesta::error('limite_plan', "El plan {$cuenta->plan} no admite más $recurso", 403);
            }

            return $crear();
        });
    }
}
