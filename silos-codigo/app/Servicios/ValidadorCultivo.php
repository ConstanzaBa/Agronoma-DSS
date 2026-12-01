<?php

namespace App\Servicios;

use App\Excepciones\CampoNoDisponible;
use App\Support\RequestId;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * B-14. Confirma con Campo (autoridad del catálogo de cultivos, por su API: nunca por su base) que un
 * `tipo_cultivo_id` existe. Reutiliza GET /tipos-cultivo, que solo pide el secreto del gateway.
 */
class ValidadorCultivo
{
    /**
     * @return bool true si el cultivo existe en Campo; false si Campo respondió y el id no está en el catálogo.
     * @throws CampoNoDisponible si no se puede confirmar (timeout, error o respuesta inválida): jamás se asume que existe.
     */
    public function existe(int $tipoCultivoId): bool
    {
        try {
            $r = Http::withHeaders([
                'X-Gateway-Secret' => config('agrotech.gateway_secret'),
                'Accept' => 'application/json',
            ] + RequestId::cabeceras())->timeout(3)->get(rtrim((string) config('agrotech.campo_url'), '/') . '/api/v1/tipos-cultivo');
        } catch (\Throwable $e) {
            Log::error('campo no respondió al validar el cultivo', ['tipo_cultivo_id' => $tipoCultivoId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            throw new CampoNoDisponible();
        }

        $catalogo = $r->json('data');

        if (! $r->successful() || ! is_array($catalogo)) {
            Log::error('Respuesta inesperada de campo al validar el cultivo', ['tipo_cultivo_id' => $tipoCultivoId, 'estado' => $r->status()]);

            throw new CampoNoDisponible();
        }

        foreach ($catalogo as $cultivo) {
            if (is_array($cultivo) && (int) ($cultivo['id'] ?? 0) === $tipoCultivoId) {
                return true;
            }
        }

        return false;
    }
}
