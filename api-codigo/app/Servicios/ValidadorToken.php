<?php

namespace App\Servicios;

use App\Excepciones\ServicioNoDisponible;
use App\Excepciones\TokenInvalido;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ValidadorToken
{
    /** ¿Hay una identidad cacheada para este token? (no consulta a Auth). */
    public function enCache(string $token): bool
    {
        return Cache::has($this->clave($token));
    }

    /**
     * @return array{usuario_id:?int,autenticable:string,autenticable_id:int,rol:?string,permisos:?array}
     *
     * @throws TokenInvalido          solo si Auth respondió 401 con codigo `token_invalido`
     * @throws ServicioNoDisponible   timeout, circuito abierto, 5xx o cualquier respuesta inesperada de Auth
     *                                (403 acceso_directo, 404, 429, 401 sin código...): es un problema de
     *                                infraestructura o configuración, no un token inválido.
     */
    public function identidad(string $token, ?string $idSolicitud = null): array
    {
        $clave = $this->clave($token);

        if ($enCache = Cache::get($clave)) {
            return $enCache;
        }

        $breaker = new CircuitBreaker('auth');

        if (! $breaker->permitido()) {
            throw new ServicioNoDisponible('auth');
        }

        try {
            $r = Http::withHeaders([
                'X-Gateway-Secret' => config('servicios.secreto'),
                'Accept' => 'application/json',
            ] + ($idSolicitud ? ['X-Request-Id' => $idSolicitud] : []))
                ->timeout((int) config('servicios.servicios.auth.timeout_validar', 3))
                ->post(
                    rtrim((string) config('servicios.servicios.auth.url'), '/') . '/api/v1/interno/tokens/validar',
                    ['token' => $token]
                );
        } catch (\Throwable $e) {
            $breaker->fallo();
            Log::error('auth no respondió al validar un token', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            throw new ServicioNoDisponible('auth');
        }

        $clase = ClienteServicios::clasificar($r);

        if ($clase === 'fallo') {
            $breaker->fallo();
        } elseif ($clase === 'exito') {
            $breaker->exito();
        }   // 'neutro' (5xx con código): ni éxito ni fallo

        // Único caso que invalida la sesión: Auth dice, con su código, que el token no sirve.
        if ($r->status() === 401 && $r->json('codigo') === 'token_invalido') {
            throw new TokenInvalido();
        }

        $identidad = $r->successful() ? $r->json() : null;

        if (! is_array($identidad) || ! isset($identidad['autenticable_id'])) {
            Log::error('Respuesta inesperada de auth al validar un token', [
                'estado' => $r->status(),
                'codigo' => is_string($r->json('codigo')) ? mb_substr($r->json('codigo'), 0, 64) : null,
            ]);

            throw new ServicioNoDisponible('auth');
        }

        // Con el primer ingreso pendiente no se cachea: al completarlo, cualquier pedido siguiente lo ve de inmediato.
        if (($identidad['primer_ingreso_pendiente'] ?? false) === true) {
            return $identidad;
        }

        // Los tokens de dispositivo se cachean poco tiempo: al regenerarse en auth, el viejo deja de servir casi enseguida.
        $ttl = ($identidad['autenticable'] ?? null) === 'dispositivo'
            ? (int) config('servicios.token_ttl_dispositivo')
            : (int) config('servicios.token_ttl');
        Cache::put($clave, $identidad, $ttl);

        return $identidad;
    }

    public function olvidar(string $token): void
    {
        Cache::forget($this->clave($token));
    }

    private function clave(string $token): string
    {
        return 'token:' . hash('sha256', $token);
    }
}
