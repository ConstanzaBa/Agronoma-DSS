<?php

namespace App\Http\Middleware;

use App\Support\RequestId;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * B-15. Adopta el X-Request-Id que viene del Gateway (u otro servicio autorizado) para que todos los logs de la
 * cadena lleven el mismo `id_solicitud`.
 *
 * Solo es confiable si el pedido trae un X-Gateway-Secret válido y el ID tiene un formato seguro. Cualquier otro
 * caso (acceso directo, health, webhook público, ID mal formado) genera un ID propio: un cliente anónimo no puede
 * elegir el ID que aparece en los logs.
 */
class IdSolicitud
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $this->recibidoDeConfianza($request) ?? RequestId::generar();

        $request->attributes->set('id_solicitud', $id);
        RequestId::establecer($id);
        Log::shareContext(['id_solicitud' => $id]);

        $respuesta = $next($request);
        $respuesta->headers->set(RequestId::CABECERA, $id);

        return $respuesta;
    }

    private function recibidoDeConfianza(Request $request): ?string
    {
        $esperado = (string) config('agrotech.gateway_secret');
        $recibido = (string) $request->header('X-Gateway-Secret', '');
        $id = $request->header(RequestId::CABECERA);

        if ($esperado === '' || ! hash_equals($esperado, $recibido) || ! RequestId::valido($id)) {
            return null;
        }

        return $id;
    }
}
