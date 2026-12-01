<?php

namespace App\Eventos;

use Illuminate\Database\Eloquent\Model;

/** Fila de la outbox local (tabla `eventos_salida`): un evento pendiente de entregar a Alertas. */
class EventoSaliente extends Model
{
    public $timestamps = false;
    protected $table = 'eventos_salida';
    protected $fillable = ['event_id', 'routing_key', 'payload', 'estado', 'intentos', 'proximo_intento_en', 'ultimo_error', 'creado_en', 'enviado_en'];
    protected $casts = [
        'payload' => 'array',
        'intentos' => 'integer',
        'proximo_intento_en' => 'datetime',
        'creado_en' => 'datetime',
        'enviado_en' => 'datetime',
    ];
}
