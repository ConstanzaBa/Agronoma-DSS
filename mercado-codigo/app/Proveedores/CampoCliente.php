<?php

namespace App\Proveedores;

use App\Support\RequestId;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * B-14. Campo es la autoridad del catálogo de cultivos y de sus valores agronómicos. Mercado lo consulta por la
 * API que Campo ya expone (GET /tipos-cultivo, solo secreto del gateway); nunca por su base.
 *
 * El catálogo es chico y casi estático: se guarda 10 minutos y, además, una última copia buena. B-13: al vencer
 * los 10 minutos NO se espera a Campo si hay copia: se usa la copia y se refresca después de responder
 * (stale-while-revalidate). Solo sin ninguna copia previa se espera a Campo; si no responde, lanza.
 */
class CampoCliente
{
    private const TTL_SEGUNDOS = 600;
    private const CLAVE = 'campo:cultivos';
    private const CLAVE_ULTIMO = 'campo:cultivos:ultimo';
    private const CLAVE_FALLO = 'campo:cultivos:fallo';   // marca corta: no insistir en cada pedido si Campo está caído

    /**
     * @return array<int,array{id:int,nombre:string,limite_humedad_pct:?float}> indexado por id
     * @throws \Throwable si Campo no responde y no hay copia previa
     */
    public function catalogoCultivos(): array
    {
        $fresco = Cache::get(self::CLAVE);

        if (is_array($fresco)) {
            return $fresco;
        }

        // TTL vencido con copia previa: se sirve la copia ya y se refresca después de responder.
        $ultimo = Cache::get(self::CLAVE_ULTIMO);

        if (is_array($ultimo)) {
            $this->refrescarDespuesDeResponder();

            return $ultimo;
        }

        // Sin ninguna copia (primera vez): no hay alternativa a esperar a Campo. Si no responde, lanza.
        return $this->refrescar();
    }

    /** @throws \Throwable si Campo no responde (o el circuito está abierto) */
    private function refrescar(): array
    {
        $catalogo = (new CircuitBreaker('campo'))->ejecutar(fn() => $this->pedir());

        Cache::put(self::CLAVE, $catalogo, self::TTL_SEGUNDOS);
        Cache::forever(self::CLAVE_ULTIMO, $catalogo);
        Cache::forget(self::CLAVE_FALLO);

        return $catalogo;
    }

    /** Una sola vez por pedido y con lock: el refresco corre cuando la respuesta ya se envió. */
    private function refrescarDespuesDeResponder(): void
    {
        if (app()->bound('mercado.catalogo_programado') || Cache::has(self::CLAVE_FALLO)) {
            return;
        }

        app()->instance('mercado.catalogo_programado', true);
        app()->terminating(function () {
            $lock = Cache::lock(self::CLAVE . ':refresco', 15);

            if (! $lock->get()) {
                return;   // otro pedido ya lo está refrescando
            }

            try {
                $this->refrescar();
            } catch (\Throwable $e) {
                Cache::put(self::CLAVE_FALLO, true, 30);
                Log::warning('Campo no respondió al refrescar el catálogo de cultivos: sigo con la última copia', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            } finally {
                $lock->release();
            }
        });
    }

    /** Límite de humedad del cultivo según Campo. null si el cultivo no está en el catálogo o no tiene límite. */
    public function limiteHumedad(int $tipoCultivoId): ?float
    {
        return $this->catalogoCultivos()[$tipoCultivoId]['limite_humedad_pct'] ?? null;
    }

    /** Id del cultivo por su nombre (sin distinguir mayúsculas ni tildes: "maíz" = "maiz"). */
    public function idPorNombre(string $nombre): ?int
    {
        $buscado = $this->normalizar($nombre);

        foreach ($this->catalogoCultivos() as $cultivo) {
            if ($this->normalizar($cultivo['nombre']) === $buscado) {
                return $cultivo['id'];
            }
        }

        return null;
    }

    private function normalizar(string $nombre): string
    {
        return Str::ascii(mb_strtolower(trim($nombre)));
    }

    private function pedir(): array
    {
        $r = Http::withHeaders([
            'X-Gateway-Secret' => config('agrotech.gateway_secret'),
            'Accept' => 'application/json',
        ] + RequestId::cabeceras())->timeout(3)->get(rtrim((string) config('agrotech.campo_url'), '/') . '/api/v1/tipos-cultivo');

        $data = $r->json('data');

        if (! $r->successful() || ! is_array($data)) {
            throw new \RuntimeException('campo respondió ' . $r->status());
        }

        $catalogo = [];

        foreach ($data as $c) {
            if (! is_array($c) || ! isset($c['id'], $c['nombre'])) {
                continue;
            }

            $catalogo[(int) $c['id']] = [
                'id' => (int) $c['id'],
                'nombre' => (string) $c['nombre'],
                'limite_humedad_pct' => isset($c['limite_humedad_pct']) && is_numeric($c['limite_humedad_pct']) ? (float) $c['limite_humedad_pct'] : null,
            ];
        }

        if (! $catalogo) {
            throw new \RuntimeException('campo devolvió un catálogo de cultivos vacío');
        }

        return $catalogo;
    }
}
