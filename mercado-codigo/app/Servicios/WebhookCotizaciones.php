<?php

namespace App\Servicios;

use App\Models\WebhookRecibido;
use App\Proveedores\CampoCliente;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class WebhookCotizaciones
{
    /** Tope de `precio_usd_tn`: compatible con `cotizaciones_granos.precio_usd_tn` decimal(10,2) y con CotizacionController. */
    private const PRECIO_MAXIMO = 99999999;

    public function __construct(private Cotizaciones $cotizaciones, private CampoCliente $campo) {}

    /** @return array{0:int,1:array} estado HTTP y cuerpo */
    public function procesar(string $cuerpo, ?string $firma): array
    {
        // 1) Firma sobre el cuerpo crudo, antes de mirar nada más.
        $secreto = (string) config('agrotech.webhook_secret');
        $esperada = hash_hmac('sha256', $cuerpo, $secreto);

        if ($secreto === '' || ! $firma || ! hash_equals($esperada, strtolower(trim($firma)))) {
            Log::warning('Webhook rechazado: firma inválida');

            return [401, ['codigo' => 'firma_invalida', 'mensaje' => 'La firma no coincide']];
        }

        $datos = json_decode($cuerpo, true);

        // «Hoy» es siempre la fecha UTC, sin tolerancia: una cotización con fecha posterior se rechaza.
        $hoyUtc = now('UTC')->toDateString();

        $validador = Validator::make(is_array($datos) ? $datos : [], [
            'event_id' => 'required|string|max:64',
            'timestamp' => 'required',   // B-06: epoch en segundos o ISO 8601 con zona; el formato se valida abajo
            'proveedor' => 'required|string|max:40',
            'datos.tipo_cultivo_id' => 'required|integer|min:1',
            'datos.fecha' => ['bail', 'required', 'date_format:Y-m-d', function (string $atributo, mixed $valor, \Closure $falla) use ($hoyUtc) {
                if (is_string($valor) && $valor > $hoyUtc) {   // Y-m-d: el orden lexicográfico es el cronológico
                    $falla('La fecha no puede ser posterior al día actual (UTC).');
                }
            }],
            'datos.precio_usd_tn' => 'required|numeric|gt:0|max:' . self::PRECIO_MAXIMO,
            'datos.mercado_referencia' => 'required|in:CBOT,ROSARIO',
        ]);

        if ($validador->fails()) {
            Log::warning('Webhook con cuerpo inválido', ['errores' => $validador->errors()->keys()]);

            return [422, ['codigo' => 'validacion', 'mensaje' => 'Datos inválidos', 'detalles' => $validador->errors()->toArray()]];
        }

        // 1b) Ventana temporal (B-06). Va después de la firma y antes de tocar la base. Un pedido firmado y capturado
        // no sirve fuera de la ventana; dentro de ella lo frena el event_id (paso 3). Un reintento legítimo del
        // proveedor debe volver a firmarse con un timestamp nuevo; conserva el event_id y por eso se deduplica igual.
        $momento = $this->instante($datos['timestamp']);

        if ($momento === null) {
            Log::warning('Webhook con timestamp inválido', ['event_id' => $datos['event_id']]);

            return [422, ['codigo' => 'validacion', 'mensaje' => 'Datos inválidos', 'detalles' => ['timestamp' => ['Debe ser epoch en segundos o ISO 8601 con zona horaria']]]];
        }

        $edad = now()->getTimestamp() - $momento;   // positivo: del pasado; negativo: del futuro
        $ventana = max(1, (int) config('agrotech.webhook.ventana_segundos'));
        $futuro = max(0, (int) config('agrotech.webhook.tolerancia_futuro_segundos'));

        if ($edad > $ventana) {
            Log::warning('Webhook rechazado: pedido demasiado antiguo', ['event_id' => $datos['event_id'], 'edad_s' => $edad, 'ventana_s' => $ventana]);

            return [401, ['codigo' => 'webhook_expirado', 'mensaje' => 'El pedido es demasiado antiguo']];
        }

        if ($edad < -$futuro) {
            Log::warning('Webhook rechazado: timestamp en el futuro', ['event_id' => $datos['event_id'], 'adelanto_s' => -$edad, 'tolerancia_s' => $futuro]);

            return [401, ['codigo' => 'webhook_futuro', 'mensaje' => 'El timestamp está en el futuro']];
        }

        // 2) El cultivo debe existir en el catálogo de Campo (autoridad). Va ANTES de registrar el event_id: un pedido
        // rechazado aquí no consume el event_id y el proveedor puede reenviarlo corregido. CampoCliente usa su caché de
        // 10 min y, vencida, la última copia buena; solo sin ninguna copia espera a Campo.
        $d = $datos['datos'];
        $cultivoId = (int) $d['tipo_cultivo_id'];

        try {
            $catalogo = $this->campo->catalogoCultivos();
        } catch (\Throwable $e) {
            Log::error('Webhook: no se pudo determinar el catálogo de cultivos', ['event_id' => $datos['event_id'], 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return [503, ['codigo' => 'servicio_no_disponible', 'mensaje' => 'El catálogo de cultivos no responde']];
        }

        if (! isset($catalogo[$cultivoId])) {
            Log::warning('Webhook con cultivo inexistente en el catálogo', ['event_id' => $datos['event_id'], 'tipo_cultivo_id' => $cultivoId]);

            return [422, ['codigo' => 'validacion', 'mensaje' => 'Datos inválidos', 'detalles' => ['datos.tipo_cultivo_id' => ['El cultivo no existe en el catálogo de Campo']]]];
        }

        // 3) Registrar el event_id, deduplicar, guardar la cotización (con su evento de negocio en la outbox) y marcarlo
        // procesado: todo en UNA transacción. Dos reenvíos simultáneos del mismo event_id se serializan en el lockForUpdate
        // de la fila: el segundo espera, ve `procesado = true` y responde «duplicado» sin generar otro evento. Si algo
        // falla, el rollback deshace también el registro del event_id: no queda consumido y el reintento lo reprocesa.
        try {
            [$estado, $respuesta, $cotizacionId] = DB::transaction(function () use ($datos, $d, $cultivoId) {
                $insertado = WebhookRecibido::insertOrIgnore([[
                    'event_id' => $datos['event_id'],
                    'proveedor' => $datos['proveedor'],
                    'payload' => json_encode($datos),
                    'procesado' => false,
                    'recibido_en' => now(),
                ]]);

                // Lectura con bloqueo: ve lo último confirmado y retiene la fila hasta el commit.
                $registro = WebhookRecibido::where('event_id', $datos['event_id'])->lockForUpdate()->first();

                if (! $registro) {
                    throw new \RuntimeException('No se pudo registrar el event_id del webhook');
                }

                if ($registro->procesado) {
                    Log::info('Webhook repetido ignorado', ['event_id' => $datos['event_id']]);

                    return [200, ['recibido' => true, 'duplicado' => true], null];
                }

                if ($insertado === 0) {
                    Log::info('Webhook repetido que había quedado sin procesar: se reintenta', ['event_id' => $datos['event_id']]);
                }

                $c = $this->cotizaciones->guardar($cultivoId, $d['fecha'], (float) $d['precio_usd_tn'], $d['mercado_referencia'], 'webhook');
                $registro->update(['procesado' => true]);

                return [200, ['recibido' => true, 'duplicado' => false], $c->id];
            }, 3);   // 3 intentos solo ante deadlock; el cuerpo es idempotente porque todo corre bajo el mismo bloqueo
        } catch (\Throwable $e) {
            Log::error('Webhook: falló el procesamiento; el event_id no quedó consumido', ['event_id' => $datos['event_id'], 'error' => mb_substr($e->getMessage(), 0, 200)]);

            throw $e;   // 500 no controlado, como hasta ahora; el reintento del proveedor reprocesa
        }

        if ($cotizacionId !== null) {
            Log::info('Webhook procesado', ['event_id' => $datos['event_id'], 'cotizacion_id' => $cotizacionId]);
        }

        return [$estado, $respuesta];
    }

    /**
     * Epoch en segundos (entero; los milisegundos se rechazan por ambiguos) o ISO 8601 con zona horaria.
     *
     * @return int|null segundos desde epoch, o null si el formato no es válido
     */
    private function instante(mixed $valor): ?int
    {
        if (is_int($valor) || is_float($valor)) {
            return $valor >= 1_000_000_000 && $valor <= 4_102_444_800 ? (int) floor($valor) : null;   // 2001-09 a 2100-01
        }

        if (is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D', $valor) === 1) {
            try {
                return (new \DateTimeImmutable($valor))->getTimestamp();
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }
}
