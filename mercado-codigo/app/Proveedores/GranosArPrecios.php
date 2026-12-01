<?php

namespace App\Proveedores;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GranosArPrecios implements ProveedorPrecios
{
    public function __construct(private CampoCliente $campo) {}

    public function obtener(array $tiposCultivo, \DateTimeInterface $fecha): array
    {
        $base = rtrim((string) config('agrotech.precios_api_url'), '/');
        $cabeceras = ['Accept' => 'application/json'];

        if ($clave = config('agrotech.precios_api_key')) {
            $cabeceras['X-API-Key'] = $clave;   // opcional: solo suma tu uso al contador
        }

        $r = Http::withHeaders($cabeceras)->timeout(3)->get("$base/pizarra");

        if (! $r->successful()) {
            throw new \RuntimeException('granos.ar respondió ' . $r->status());
        }

        // La documentación dice que el contenido viene dentro de "data"; acepto ambas formas.
        $granos = $r->json('data.granos') ?? $r->json('granos') ?? [];
        $resultado = [];

        foreach (config('agrotech.cultivos') as $c) {
            // El id sale del catálogo de Campo (B-14). Si Campo no responde y no hay copia, esto lanza y la
            // actualización cuenta como fallida: se sirve el último dato guardado.
            $id = $this->campo->idPorNombre($c['nombre']);

            if ($id === null) {
                Log::warning('Cultivo configurado sin equivalente en el catálogo de Campo', ['nombre' => $c['nombre']]);

                continue;
            }

            if ($tiposCultivo && ! in_array($id, $tiposCultivo, true)) {
                continue;
            }

            $usd = $granos[$c['clave_api']]['usd_tn'] ?? null;

            if (! is_numeric($usd)) {
                continue;   // sin cotización ese día
            }

            // Se guarda con la fecha de la consulta, como el resto de la guía.
            $resultado[] = new CotizacionDto($id, $fecha->format('Y-m-d'), round((float) $usd, 2), 'ROSARIO');
        }

        if (! $resultado) {
            throw new \RuntimeException('granos.ar no devolvió precios utilizables');
        }

        return $resultado;
    }
}
