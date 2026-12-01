<?php

namespace App\Servicios;

use App\Excepciones\EventoInvalido;
use DateTimeImmutable;
use Illuminate\Support\Facades\Validator;

/**
 * Valida el sobre y los `datos` de un evento contra el contrato (ver ContratoEventos y
 * resources/contratos/eventos.v2.schema.json). Acepta v2 (actual) y v1 (histórica, solo para drenar lo pendiente).
 */
class ValidadorEventos
{
    private const SOBRE = [
        'tipo' => 'required|string',
        'version' => 'required|integer|in:1,2',
        'ocurrido_en' => 'required|date',
        'datos' => 'required|array',
    ];

    /** Contrato v1 (histórico): `usuario_id` obligatorio, `cuenta_id` y `establecimiento_id` opcionales. */
    private const DATOS_V1 = [
        'lectura_recibida' => [
            'datos.lote_id' => 'required|integer|min:1',
            'datos.dispositivo_id' => 'required|integer|min:1',
            'datos.usuario_id' => 'required|integer|min:1',
            'datos.humedad_suelo_pct' => 'required|numeric|between:0,100',
            'datos.dias_sin_lluvia' => 'nullable|integer|min:0',
            'datos.medido_en' => 'required|date',
            'datos.cuenta_id' => 'nullable|integer|min:1',
            'datos.establecimiento_id' => 'nullable|integer|min:1',
        ],
        'silo_temperatura' => [
            'datos.silo_id' => 'required|integer|min:1',
            'datos.usuario_id' => 'required|integer|min:1',
            'datos.temperatura_nucleo_c' => 'required|numeric',
            'datos.temperatura_limite_c' => 'required|numeric',
            'datos.cuenta_id' => 'nullable|integer|min:1',
            'datos.establecimiento_id' => 'nullable|integer|min:1',
        ],
        'indice_venta_calculado' => [
            'datos.silo_id' => 'required|integer|min:1',
            'datos.usuario_id' => 'required|integer|min:1',
            'datos.puntaje' => 'required|integer|between:0,100',
            'datos.veredicto' => 'required|in:sell,review,wait',
            'datos.cuenta_id' => 'nullable|integer|min:1',
            'datos.establecimiento_id' => 'nullable|integer|min:1',
        ],
        'cotizacion_actualizada' => [
            'datos.tipo_cultivo_id' => 'required|integer|min:1',
            'datos.fecha' => 'required|date_format:Y-m-d',
            'datos.precio_usd_tn' => 'required|numeric|gt:0',
            'datos.precio_ars_tn' => 'nullable|numeric|gt:0',
            'datos.fuente' => 'required|string',
            'datos.desactualizada' => 'nullable|boolean',
        ],
    ];

    /**
     * Contrato v2. Reglas comunes:
     *  - `actor_usuario_id`: quien originó el evento; null = sensor o sistema. Nunca decide pertenencia ni destinatario.
     *  - `destinatario_usuario_id`: usuario concreto al que va dirigida la alerta; null = toda la cuenta/estancia.
     *  - Eventos de cuenta: `cuenta_id` y `establecimiento_id` obligatorios (lo decide el productor, no el cliente).
     *  - Evento global (cotización): sin cuenta, estancia ni destinatario (se comprueba en validarGlobal()).
     *  - `usuario_id` ya no existe: si llega en v2 se ignora.
     */
    private const DATOS_V2 = [
        'lectura_recibida' => [
            'datos.lote_id' => 'required|integer|min:1',
            'datos.dispositivo_id' => 'required|integer|min:1',
            'datos.cuenta_id' => 'required|integer|min:1',
            'datos.establecimiento_id' => 'required|integer|min:1',
            'datos.actor_usuario_id' => 'nullable|integer|min:1',
            'datos.destinatario_usuario_id' => 'nullable|integer|min:1',
            'datos.humedad_suelo_pct' => 'required|numeric|between:0,100',
            'datos.dias_sin_lluvia' => 'nullable|integer|min:0',
            'datos.medido_en' => 'required|date',
            'datos.simulada' => 'nullable|boolean',   // lectura generada por la simulación; ausente o null = false
        ],
        'silo_temperatura' => [
            'datos.silo_id' => 'required|integer|min:1',
            'datos.cuenta_id' => 'required|integer|min:1',
            'datos.establecimiento_id' => 'required|integer|min:1',
            'datos.actor_usuario_id' => 'nullable|integer|min:1',
            'datos.destinatario_usuario_id' => 'nullable|integer|min:1',
            'datos.temperatura_nucleo_c' => 'required|numeric',
            'datos.temperatura_limite_c' => 'required|numeric',
            'datos.medido_en' => 'required|date',
        ],
        'indice_venta_calculado' => [
            'datos.silo_id' => 'required|integer|min:1',
            'datos.cuenta_id' => 'required|integer|min:1',
            'datos.establecimiento_id' => 'required|integer|min:1',
            'datos.actor_usuario_id' => 'nullable|integer|min:1',
            'datos.destinatario_usuario_id' => 'nullable|integer|min:1',
            'datos.puntaje' => 'required|integer|between:0,100',
            'datos.veredicto' => 'required|in:sell,review,wait',
        ],
        'cotizacion_actualizada' => [
            'datos.actor_usuario_id' => 'nullable|integer|min:1',
            'datos.tipo_cultivo_id' => 'required|integer|min:1',
            'datos.fecha' => 'required|date_format:Y-m-d',
            'datos.precio_usd_tn' => 'required|numeric|gt:0',
            'datos.precio_ars_tn' => 'nullable|numeric|gt:0',
            'datos.fuente' => 'required|string',
            'datos.desactualizada' => 'nullable|boolean',
        ],
    ];

    /**
     * @param string|null $routingKey la del transporte (HTTP: `routing_key` del cuerpo; RabbitMQ: la del mensaje).
     *                                Si se conoce, debe corresponder al `tipo`; si es null no se comprueba.
     * @throws EventoInvalido
     */
    public function validar(array $evento, ?string $routingKey = null): void
    {
        $version = (int) ($evento['version'] ?? 0);

        $sobre = Validator::make($evento, self::SOBRE + [
            'event_id' => $version === 2 ? 'required|uuid' : 'required|string|size:36',
        ]);

        if ($sobre->fails()) {
            throw new EventoInvalido($sobre->errors()->toArray());
        }

        $tipo = (string) $evento['tipo'];

        if (! ContratoEventos::tipoConocido($tipo)) {
            throw new EventoInvalido(['tipo' => ["Tipo de evento desconocido: {$tipo}"]]);
        }

        if ($routingKey !== null && ! ContratoEventos::compatible($tipo, $routingKey)) {
            throw new EventoInvalido(['routing_key' => [
                "La routing key '{$routingKey}' no corresponde al tipo '{$tipo}' (esperada: " . ContratoEventos::routingKeyDe($tipo) . ')',
            ]]);
        }

        $reglas = $version === 1 ? self::DATOS_V1[$tipo] : self::DATOS_V2[$tipo];
        $datos = Validator::make($evento, $reglas);

        if ($datos->fails()) {
            throw new EventoInvalido($datos->errors()->toArray());
        }

        if ($version === 2 && ContratoEventos::esGlobal($tipo)) {
            $this->validarGlobal($evento['datos']);
        }

        $this->validarNoFuturo($evento['ocurrido_en']);
    }

    /** Un evento global no pertenece a ninguna cuenta: si trae cuenta, estancia o destinatario el contrato está mal usado. */
    private function validarGlobal(array $datos): void
    {
        $errores = [];

        foreach (['cuenta_id', 'establecimiento_id', 'destinatario_usuario_id'] as $campo) {
            if (($datos[$campo] ?? null) !== null) {
                $errores["datos.{$campo}"] = ["Un evento global no admite {$campo}"];
            }
        }

        if ($errores) {
            throw new EventoInvalido($errores);
        }
    }

    /**
     * `ocurrido_en` es el tope del instante de orden (ver OrdenEventos). Un valor muy adelantado dejaría a la
     * entidad "en el futuro" y haría descartar como obsoletos los eventos legítimos siguientes.
     */
    private function validarNoFuturo(string $ocurridoEn): void
    {
        $tolerancia = max(0, (int) config('agrotech.eventos.tolerancia_futuro_segundos', 300));

        if ((new DateTimeImmutable($ocurridoEn))->getTimestamp() > time() + $tolerancia) {
            throw new EventoInvalido(['ocurrido_en' => ["ocurrido_en está más de {$tolerancia} s en el futuro"]]);
        }
    }
}
