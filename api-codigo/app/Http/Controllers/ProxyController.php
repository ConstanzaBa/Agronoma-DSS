<?php

namespace App\Http\Controllers;

use App\Excepciones\ServicioNoDisponible;
use App\Excepciones\SinCuenta;
use App\Servicios\ClienteServicios;
use App\Servicios\ContextoUsuario;
use App\Servicios\ValidadorToken;
use App\Support\Respuesta;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ProxyController extends Controller
{
    /** Servicios que reciben X-Cuenta-Id / X-Establecimiento-Id; el contexto lo resuelve Campo. */
    private const CON_CONTEXTO = ['silos', 'alertas', 'mercado'];

    public function __construct(private ClienteServicios $clientes, private ValidadorToken $validador, private ContextoUsuario $contexto) {}

    /** Rutas sin token: `POST /v1/auth/{registro,login,contratacion,recuperar-contrasena,restablecer-contrasena}`. */
    public function publico(Request $request, string $ruta): Response
    {
        Log::info('Pedido público', ['ruta' => $ruta]);

        // Timeout según el flujo real de cada ruta y circuito propio: una operación lenta o abusada (sin token)
        // no puede cortar la validación de tokens, que usa el circuito `auth`.
        return $this->clientes->reenviar(
            'auth',
            $request,
            $ruta,
            null,
            (int) config("servicios.auth_publico.$ruta", 8),
            'auth:publico'
        );
    }

    public function reenviar(Request $request, string $servicio, string $ruta = ''): Response
    {
        $ruta = trim($ruta, '/');

        if (! $this->clientes->existe($servicio) || $this->esInterna($ruta)) {
            Log::warning('Ruta inexistente o interna', ['servicio' => $servicio, 'ruta' => $ruta]);

            return Respuesta::error('no_encontrado', 'Recurso inexistente', 404);
        }

        $identidad = $request->attributes->get('identidad');

        // Un token de sensor solo puede hacer lo que los `permisos` que Auth le devolvió autorizan.
        if (($identidad['autenticable'] ?? 'usuario') === 'dispositivo'
            && ! $this->dispositivoPermitido($identidad, $request, $servicio, $ruta)
        ) {
            Log::warning('Token de sensor sin permiso para esta ruta', ['servicio' => $servicio, 'ruta' => $ruta, 'permisos' => $identidad['permisos'] ?? null]);

            return Respuesta::error('sin_permiso', 'Un token de sensor solo puede enviar lecturas', 403);
        }

        if (in_array($servicio, self::CON_CONTEXTO, true)) {
            try {
                $identidad = $this->contexto->resolver($identidad ?? [], $request->attributes->get('id_solicitud'));
            } catch (SinCuenta $e) {
                return Respuesta::error('sin_cuenta', 'El usuario no pertenece a ninguna cuenta', 403);
            } catch (ServicioNoDisponible $e) {
                return Respuesta::error('servicio_no_disponible', 'No se pudo resolver el contexto del usuario', 503);
            }
        }

        if ($servicio === 'alertas' && $ruta === 'alertas/feed' && $request->isMethod('GET')) {
            return $this->clientes->transmitir($servicio, $request, $ruta, $identidad);
        }

        $respuesta = $this->clientes->reenviar($servicio, $request, $ruta, $identidad);

        // El logout borra también el token de la caché del gateway.
        if ($servicio === 'auth' && $ruta === 'logout' && $respuesta->getStatusCode() === 200) {
            $this->validador->olvidar((string) $request->attributes->get('token'));
            Log::info('Token revocado y borrado de la caché');
        }

        return $respuesta;
    }

    /** permiso de un token de dispositivo => [método, servicio, ruta] que habilita. No hay otras operaciones para sensores. */
    private const PERMISOS_DISPOSITIVO = [
        'lecturas:crear' => ['POST', 'campo', 'lecturas'],
    ];

    /** Fail-closed: sin `permisos` válidos, o con permisos desconocidos (incluido '*'), un sensor no pasa. */
    private function dispositivoPermitido(array $identidad, Request $request, string $servicio, string $ruta): bool
    {
        $permisos = $identidad['permisos'] ?? null;

        if (! is_array($permisos)) {
            return false;
        }

        foreach ($permisos as $permiso) {
            $regla = is_string($permiso) ? (self::PERMISOS_DISPOSITIVO[$permiso] ?? null) : null;

            if ($regla && $request->isMethod($regla[0]) && $servicio === $regla[1] && $ruta === $regla[2]) {
                return true;
            }
        }

        return false;
    }

    private function esInterna(string $ruta): bool
    {
        // Sin distinguir mayúsculas y sin caracteres de escape (%, \) que permitan disfrazar el segmento.
        return preg_match('#(^|/)interno(/|$)#i', $ruta) === 1
            || str_contains($ruta, '/interno')
            || str_contains($ruta, '..')
            || str_contains($ruta, '%')
            || str_contains($ruta, '\\');
    }
}
