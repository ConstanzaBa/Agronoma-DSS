<?php

namespace App\Http\Middleware;

use App\Support\Respuesta;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * B-06. Límite de pedidos del webhook público, por IP y por minuto.
 *
 * Corre antes de calcular el HMAC y de tocar la base: cuenta todos los pedidos (válidos o no), así que una ráfaga
 * no cuesta más que una lectura de caché. Al superarse responde 429 con Retry-After. Usa el mismo almacén de
 * caché que los locks y el circuit breaker.
 */
class LimitarWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $maximo = max(1, (int) config('agrotech.webhook.limite_por_minuto'));
        $llave = 'webhook:cotizaciones:ip:' . ($request->ip() ?? 'sin-ip');

        if (RateLimiter::tooManyAttempts($llave, $maximo)) {
            $espera = max(1, RateLimiter::availableIn($llave));
            Log::warning('Webhook: límite de pedidos superado', ['ip' => $request->ip(), 'espera_s' => $espera]);

            return Respuesta::error('demasiadas_solicitudes', 'Demasiados pedidos: reintentá más tarde', 429)
                ->header('Retry-After', (string) $espera);
        }

        RateLimiter::hit($llave, 60);

        return $next($request);
    }
}
