<?php

namespace App\Servicios;

use App\Models\CotizacionGrano;
use App\Models\Divisa;
use App\Models\RegistroActualizacion;
use App\Proveedores\CircuitBreaker;
use App\Proveedores\ProveedorDivisas;
use App\Proveedores\ProveedorPrecios;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ActualizadorMercado
{
    private const ENFRIAMIENTO_MINUTOS = 30;

    public function __construct(
        private ProveedorPrecios $precios,
        private ProveedorDivisas $divisas,
        private Cotizaciones $cotizaciones,
    ) {}

    public function asegurarHoy(bool $forzar = false): void
    {
        $hoy = now()->toDateString();

        if (! $forzar && ! $this->hayQueActualizar($hoy)) {
            return;
        }

        $lock = Cache::lock('actualizar-precios', 30);

        if (! $lock->get()) {
            Log::info('Otro pedido está actualizando precios; sirvo el último dato');

            return;
        }

        try {
            $this->actualizarDivisas($forzar);   // primero el dólar, para pesificar bien
            $this->actualizarGranos($hoy, $forzar);
        } finally {
            $lock->release();
        }
    }

    /**
     * Camino de las LECTURAS (B-13). Una lectura no espera a un proveedor si ya hay un dato guardado que pueda servir:
     * responde con lo persistido (las respuestas ya informan `desactualizada`) y, si falta el dato de hoy, la
     * actualización corre después de enviar la respuesta, con el mismo lock, enfriamiento y circuit breaker de siempre.
     * Solo si no hay ningún dato guardado la lectura espera al proveedor (arranque en frío).
     */
    public function paraLectura(bool $hayDatoGuardado): void
    {
        if (config('agrotech.actualizacion.en_lectura') === 'desactivada') {
            return;   // actualiza solo el cron
        }

        if (! $hayDatoGuardado) {
            $this->asegurarHoy();

            return;
        }

        $this->actualizarDespuesDeResponder();
    }

    /** Una sola vez por pedido: el trabajo corre cuando la respuesta ya se envió (igual que la outbox). */
    private function actualizarDespuesDeResponder(): void
    {
        if (app()->bound('mercado.actualizacion_programada') || ! $this->hayQueActualizar(now()->toDateString())) {
            return;
        }

        app()->instance('mercado.actualizacion_programada', true);
        app()->terminating(function () {
            try {
                $this->asegurarHoy();
            } catch (\Throwable $e) {
                Log::warning('Falló la actualización diferida de precios', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        });
    }

    private function faltanGranos(string $hoy): bool
    {
        return CotizacionGrano::where('fecha_cotizacion', $hoy)->distinct()->count('tipo_cultivo_id') < count(config('agrotech.cultivos'));
    }

    private function faltaDolar(string $hoy): bool
    {
        return ! Divisa::where('fecha', $hoy)->where('tipo', config('agrotech.dolar_pesificacion'))->exists();
    }

    /** B-13: hay algo del día por consultar y su recurso no está en enfriamiento (si no, no vale la pena ni tomar el lock). */
    private function hayQueActualizar(string $hoy): bool
    {
        return ($this->faltanGranos($hoy) && ! $this->enEnfriamiento('granos'))
            || ($this->faltaDolar($hoy) && ! $this->enEnfriamiento('divisas'));
    }

    private function actualizarDivisas(bool $forzar): void
    {
        if (! $forzar && ! $this->faltaDolar(now()->toDateString())) {
            return;   // B-13: el dólar de hoy ya está; no se vuelve a consultar solo porque falte otro recurso
        }

        if (! $forzar && $this->enEnfriamiento('divisas')) {
            Log::info('Divisas en enfriamiento: no se consulta');

            return;
        }

        $proveedor = 'api';

        try {
            $dtos = (new CircuitBreaker('divisas'))->ejecutar(fn() => $this->divisas->obtener(now()));

            foreach ($dtos as $d) {
                Divisa::updateOrCreate(
                    ['fecha' => $d->fecha, 'tipo' => $d->tipo, 'fuente' => $proveedor],
                    ['valor_ars_usd' => $d->valor]
                );
            }

            $this->registrar('divisas', $proveedor, true, count($dtos) . ' valores');
        } catch (\Throwable $e) {
            Log::warning('Falló la actualización de divisas', ['proveedor' => $proveedor, 'error' => $e->getMessage()]);
            $this->registrar('divisas', $proveedor, false, $e->getMessage());
        }
    }

    private function actualizarGranos(string $hoy, bool $forzar): void
    {
        if (! $forzar && ! $this->faltanGranos($hoy)) {
            return;   // B-13: los granos de hoy ya están completos; no se vuelven a consultar solo porque falte el dólar
        }

        if (! $forzar && $this->enEnfriamiento('granos')) {
            Log::info('Granos en enfriamiento: no se consulta');

            return;
        }

        $proveedor = 'api';

        try {
            $dtos = (new CircuitBreaker('precios'))->ejecutar(fn() => $this->precios->obtener([], now()));

            foreach ($dtos as $d) {
                $this->cotizaciones->guardar($d->tipoCultivoId, $d->fecha, $d->precioUsdTn, $d->mercadoReferencia, $proveedor);
            }

            $this->registrar('granos', $proveedor, true, count($dtos) . ' cotizaciones');
        } catch (\Throwable $e) {
            Log::warning('Falló la actualización de precios; sirvo el último dato', ['proveedor' => $proveedor, 'error' => $e->getMessage()]);
            $this->registrar('granos', $proveedor, false, $e->getMessage());
        }
    }

    private function enEnfriamiento(string $recurso): bool
    {
        $ultimo = RegistroActualizacion::where('recurso', $recurso)
            ->orderByDesc('intentado_en')
            ->orderByDesc('id')
            ->first();

        // B-13: cuenta el último intento, salga bien o mal. Antes solo se enfriaba tras un fallo, y una respuesta
        // "ok" pero incompleta (falta un cultivo, o el otro recurso falló) repetía la consulta a los proveedores
        // en cada pedido.
        return $ultimo && $ultimo->intentado_en->gt(now()->subMinutes(self::ENFRIAMIENTO_MINUTOS));
    }

    private function registrar(string $recurso, string $proveedor, bool $ok, string $detalle): void
    {
        RegistroActualizacion::create([
            'recurso' => $recurso,
            'proveedor' => $proveedor,
            'intentado_en' => now(),
            'ok' => $ok,
            'detalle' => mb_substr($detalle, 0, 255),
        ]);
    }
}
