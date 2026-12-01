<?php

namespace App\Proveedores;

use App\Support\RequestId;
use Illuminate\Support\Facades\Http;

class SilosCliente
{
    public function resumen(int $siloId): ?array
    {
        return (new CircuitBreaker('silos'))->ejecutar(function () use ($siloId) {
            // Silos exige X-Cuenta-Id para validar el aislamiento por cuenta: es la cuenta ya autenticada del pedido en
            // curso (la que RequiereUsuario dejó en la request a partir de X-Cuenta-Id del Gateway), nunca un dato del cliente.
            $cuentaId = request()->attributes->get('cuenta_id');

            $r = Http::withHeaders([
                'X-Gateway-Secret' => config('agrotech.gateway_secret'),
                'Accept' => 'application/json',
            ] + ($cuentaId !== null ? ['X-Cuenta-Id' => (string) $cuentaId] : []) + RequestId::cabeceras())->timeout(3)->get(rtrim((string) config('agrotech.silos_url'), '/') . "/api/v1/interno/silos/{$siloId}/resumen");

            if ($r->status() === 404) {
                return null;
            }

            if (! $r->successful()) {
                throw new \RuntimeException('silos respondió ' . $r->status());
            }

            return $r->json();
        });
    }
}
