<?php

namespace App\Http\Controllers;

use App\Models\RestablecimientoContrasena;
use App\Models\TokenAcceso;
use App\Models\Usuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cambio de contraseña (con sesión) y recuperación (sin sesión, por correo).
 * Toda contraseña nueva revoca las sesiones abiertas y los tokens de recuperación pendientes.
 */
class ContrasenaController extends Controller
{
    private const MENSAJE_SOLICITUD = 'Si el correo está registrado, vas a recibir las instrucciones para restablecer la contraseña.';

    /**
     * POST /cambiar-contrasena (Bearer de persona): contrasena_actual + contrasena (nueva).
     * Las demás sesiones del usuario se cierran; la actual se conserva. Los fallos de la contraseña actual se
     * limitan igual que el login, para que un token robado no sirva para adivinar la contraseña.
     */
    public function cambiar(Request $request): JsonResponse
    {
        $token = $request->attributes->get('token_acceso');

        if (! $token || $token->tipo_autenticable !== 'usuario') {
            return response()->json(['codigo' => 'sin_permiso', 'mensaje' => 'Este token no pertenece a una persona'], 403);
        }

        $usuario = Usuario::find($token->autenticable_id);

        if (! $usuario || ! $usuario->activo) {
            return response()->json(['codigo' => 'no_autenticado', 'mensaje' => 'Usuario inexistente o desactivado'], 401);
        }

        // El administrador recién contratado todavía tiene la contraseña temporal: debe usar /primer-ingreso.
        if ($usuario->primer_ingreso_pendiente) {
            return response()->json(['codigo' => 'primer_ingreso_pendiente', 'mensaje' => 'Primero completá tu primer ingreso'], 403);
        }

        $llave = 'cambio-contrasena:' . $usuario->id;

        if (RateLimiter::tooManyAttempts($llave, max(1, (int) config('agrotech.login.max_intentos')))) {
            $espera = RateLimiter::availableIn($llave);
            Log::warning('Cambio de contraseña bloqueado por demasiados intentos fallidos', ['usuario_id' => $usuario->id, 'espera_s' => $espera]);

            return response()->json([
                'codigo' => 'demasiadas_solicitudes',
                'mensaje' => 'Demasiados intentos: esperá un momento antes de reintentar',
            ], 429)->header('Retry-After', (string) $espera);
        }

        $datos = $request->validate([
            'contrasena_actual' => 'required|string|max:100',
            'contrasena' => 'required|string|min:8|max:100',
        ]);

        if (! Hash::check($datos['contrasena_actual'], $usuario->contrasena)) {
            RateLimiter::hit($llave, max(1, (int) config('agrotech.login.ventana_segundos')));

            return $this->invalido('contrasena_actual', 'La contraseña actual es incorrecta');
        }

        RateLimiter::clear($llave);

        if (Hash::check($datos['contrasena'], $usuario->contrasena)) {
            return $this->invalido('contrasena', 'La nueva contraseña debe ser distinta de la actual');
        }

        // Todo o nada: hash nuevo, cierre de otras sesiones e invalidación de recuperaciones pendientes.
        DB::transaction(function () use ($usuario, $datos, $token) {
            $usuario->contrasena = $datos['contrasena']; // el cast "hashed" guarda solo el hash
            $usuario->save();

            TokenAcceso::where('tipo_autenticable', 'usuario')
                ->where('autenticable_id', $usuario->id)
                ->where('id', '!=', $token->id)
                ->delete();

            RestablecimientoContrasena::where('usuario_id', $usuario->id)->delete();
        });

        Log::info('Contraseña cambiada', ['usuario_id' => $usuario->id]);

        return response()->json(['mensaje' => 'Contraseña actualizada']);
    }

    /**
     * POST /recuperar-contrasena (público): correo. Responde siempre lo mismo exista o no el correo, y el trabajo
     * (buscar, generar token, enviar el correo) ocurre después de responder, así ni el mensaje ni el tiempo
     * revelan si la cuenta existe. El límite es por correo (la IP que ve Auth es la del Gateway) y cuenta cada
     * pedido, para que nadie use el endpoint para llenar de correos a una persona.
     */
    public function solicitar(Request $request): JsonResponse
    {
        // El token viaja en el correo: con "log" quedaría escrito en el log y con "array" se perdería.
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            Log::critical('Recuperación de contraseña rechazada: MAIL_MAILER no es un transporte real', ['mailer' => config('mail.default')]);

            return response()->json([
                'codigo' => 'servicio_no_disponible',
                'mensaje' => 'No se pudo procesar la solicitud. Reintentá más tarde.',
            ], 503);
        }

        $datos = $request->validate(['correo' => 'required|email|max:150']);
        $correo = trim($datos['correo']);
        $llave = 'recuperacion:' . sha1(Str::lower($correo));

        if (RateLimiter::tooManyAttempts($llave, max(1, (int) config('agrotech.recuperacion.max_solicitudes')))) {
            $espera = RateLimiter::availableIn($llave);

            return response()->json([
                'codigo' => 'demasiadas_solicitudes',
                'mensaje' => 'Demasiados intentos: esperá un momento antes de reintentar',
            ], 429)->header('Retry-After', (string) $espera);
        }

        RateLimiter::hit($llave, max(1, (int) config('agrotech.recuperacion.ventana_segundos')));

        app()->terminating(fn() => $this->emitir($correo));

        return response()->json(['mensaje' => self::MENSAJE_SOLICITUD], 202);
    }

    /**
     * POST /restablecer-contrasena (público): token + contrasena (nueva). El token es de un solo uso, vence y se
     * guarda hasheado. Al restablecer se cierran todas las sesiones del usuario. Con 48 caracteres aleatorios
     * el token no se puede adivinar, por eso no hace falta limitar los intentos fallidos.
     */
    public function restablecer(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'token' => 'required|string|min:20|max:128',
            'contrasena' => 'required|string|min:8|max:100',
        ]);

        $hash = hash('sha256', $datos['token']);

        try {
            $resultado = DB::transaction(function () use ($hash, $datos) {
                $registro = RestablecimientoContrasena::where('token', $hash)->lockForUpdate()->first();

                if (! $registro) {
                    return 'invalido';
                }

                $usuario = Usuario::lockForUpdate()->find($registro->usuario_id);

                if ($registro->vencido() || ! $usuario || ! $usuario->activo) {
                    $registro->delete();

                    return 'invalido';
                }

                // No consume el token: la persona puede reintentar con otra contraseña.
                if (Hash::check($datos['contrasena'], $usuario->contrasena)) {
                    return 'igual';
                }

                $usuario->contrasena = $datos['contrasena']; // el cast "hashed" guarda solo el hash
                $usuario->save();

                $registro->delete(); // un solo uso

                TokenAcceso::where('tipo_autenticable', 'usuario')->where('autenticable_id', $usuario->id)->delete();

                Log::info('Contraseña restablecida por recuperación', ['usuario_id' => $usuario->id]);

                return 'ok';
            });
        } catch (Throwable $e) {
            Log::error('Error inesperado al restablecer la contraseña', ['tipo' => get_class($e)]);

            return response()->json(['codigo' => 'error_interno', 'mensaje' => 'No se pudo restablecer la contraseña'], 500);
        }

        return match ($resultado) {
            'ok' => response()->json(['mensaje' => 'Contraseña restablecida. Iniciá sesión con la nueva.']),
            'igual' => $this->invalido('contrasena', 'La nueva contraseña debe ser distinta de la actual'),
            default => $this->invalido('token', 'Token inválido o vencido'),
        };
    }

    /** Trabajo diferido de la solicitud. Nunca lanza: lo que pase solo queda en el log. */
    private function emitir(string $correo): void
    {
        try {
            $usuario = Usuario::where('correo', $correo)->first();

            if (! $usuario || ! $usuario->activo) {
                return;
            }

            $plano = Str::random(48);
            $minutos = max(1, (int) config('agrotech.recuperacion.vigencia_minutos'));

            // Un solo token vigente por usuario: el nuevo reemplaza al anterior.
            DB::transaction(function () use ($usuario, $plano, $minutos) {
                RestablecimientoContrasena::where('usuario_id', $usuario->id)->delete();
                RestablecimientoContrasena::create([
                    'usuario_id' => $usuario->id,
                    'token' => hash('sha256', $plano),
                    'expira_en' => now()->addMinutes($minutos),
                ]);
            });

            $url = (string) config('agrotech.recuperacion.url');
            $enlace = $url !== ''
                ? "Enlace: {$url}" . (str_contains($url, '?') ? '&' : '?') . 'token=' . urlencode($plano) . "\n"
                : '';

            $cuerpo = "Hola, {$usuario->nombre}:\n\n"
                . "Recibimos una solicitud para restablecer la contraseña de tu cuenta en Agrónoma.\n\n"
                . "Código de recuperación: {$plano}\n"
                . $enlace
                . "\nVence en {$minutos} minutos y solo se puede usar una vez. "
                . "Si no lo pediste, ignorá este correo: tu contraseña no cambia.\n\n"
                . "Saludos,\n"
                . 'Agrónoma';

            try {
                Mail::raw($cuerpo, function ($mensaje) use ($usuario) {
                    $mensaje->to($usuario->correo)->subject('Agrónoma: restablecé tu contraseña');
                });
            } catch (Throwable $e) {
                RestablecimientoContrasena::where('usuario_id', $usuario->id)->delete(); // nadie lo recibió

                throw $e;
            }
        } catch (Throwable $e) {
            Log::error('No se pudo emitir la recuperación de contraseña', ['tipo' => get_class($e), 'error' => $e->getMessage()]);
        }
    }

    private function invalido(string $campo, string $mensaje): JsonResponse
    {
        return response()->json([
            'codigo' => 'validacion',
            'mensaje' => 'Datos inválidos',
            'detalles' => [$campo => [$mensaje]],
        ], 422);
    }
}
