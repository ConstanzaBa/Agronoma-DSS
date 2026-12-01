<?php

use App\Http\Middleware\AutenticarToken;
use App\Http\Middleware\BloquearPrimerIngreso;
use App\Http\Middleware\Cors;
use App\Http\Middleware\IdSolicitud;
use App\Http\Middleware\LimitarPedidos;
use App\Http\Middleware\RequiereAdmin;
use App\Support\Respuesta;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__ . '/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__ . '/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend([Cors::class, IdSolicitud::class]);

        $middleware->alias([
            'autenticar' => AutenticarToken::class,
            'limitar' => LimitarPedidos::class,
            'admin' => RequiereAdmin::class,
            'primer_ingreso' => BloquearPrimerIngreso::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn() => true);

        $exceptions->render(fn(NotFoundHttpException $e) => Respuesta::error('no_encontrado', 'Recurso inexistente', 404));

        // 405: conserva la cabecera Allow que arma el framework.
        $exceptions->render(fn(MethodNotAllowedHttpException $e) => Respuesta::error('metodo_no_permitido', 'Método no permitido', 405)
            ->withHeaders($e->getHeaders()));

        // Errores 5xx del framework (abort(5xx)): mismo formato y estado. Los demás 4xx conservan el formato de Laravel.
        $exceptions->render(function (HttpExceptionInterface $e) {
            if ($e->getStatusCode() < 500 || config('app.debug')) {
                return null;
            }

            return Respuesta::error('error_interno', 'No se pudo procesar el pedido', $e->getStatusCode());
        });

        // Cualquier excepción no controlada: 500 con el formato del Gateway. Con APP_DEBUG=true se mantiene la
        // respuesta de desarrollo de Laravel. El reporte a logs no cambia (lleva el id_solicitud).
        $exceptions->render(function (\Throwable $e) {
            if (
                config('app.debug')
                || $e instanceof HttpExceptionInterface
                || $e instanceof ValidationException
                || $e instanceof AuthenticationException
                || $e instanceof HttpResponseException
            ) {
                return null;
            }

            return Respuesta::error('error_interno', 'No se pudo procesar el pedido', 500);
        });
    })->create();
