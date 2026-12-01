<?php

namespace App\Http\Middleware;

use App\Excepciones\ServicioNoDisponible;
use App\Excepciones\TokenInvalido;
use App\Servicios\ValidadorToken;
use App\Support\Respuesta;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AutenticarToken
{
    public function __construct(private ValidadorToken $validador) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! $token) {
            Log::info('Pedido sin token', ['ruta' => $request->path()]);

            return Respuesta::error('no_autenticado', 'Falta el token', 401);
        }

        // Límite previo a la autenticación: solo cuenta las autenticaciones FALLIDAS por IP y solo se aplica a
        // tokens que no están en caché (los que sí lo están no llaman a Auth). Un usuario legítimo no lo alcanza.
        $maximo = (int) config('servicios.limites.auth_fallida');
        $llave = 'limite:auth_fallida:ip:' . $request->ip();
        $consultaAuth = ! $this->validador->enCache($token);

        if ($consultaAuth && $maximo > 0 && RateLimiter::tooManyAttempts($llave, $maximo)) {
            $espera = RateLimiter::availableIn($llave);
            Log::warning('Demasiadas autenticaciones fallidas desde la IP', ['espera_s' => $espera]);

            return Respuesta::error('demasiadas_solicitudes', 'Demasiados pedidos: esperá un momento', 429)
                ->header('Retry-After', (string) $espera);
        }

        try {
            $identidad = $this->validador->identidad($token, $request->attributes->get('id_solicitud'));
        } catch (TokenInvalido $e) {
            if ($consultaAuth && $maximo > 0) {
                RateLimiter::hit($llave, 60);
            }

            Log::info('Token inválido o vencido', ['ruta' => $request->path()]);

            return Respuesta::error('no_autenticado', 'Token inválido o vencido', 401);
        } catch (ServicioNoDisponible $e) {
            Log::error('No se pudo validar el token: auth no responde o respondió algo inesperado');

            return Respuesta::error('servicio_no_disponible', 'No se pudo validar el token', 503);
        }

        $request->attributes->set('identidad', $identidad);
        $request->attributes->set('token', $token);

        return $next($request);
    }
}
