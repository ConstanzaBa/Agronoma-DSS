<?php

namespace App\Eventos;

/** Alertas respondió que el evento es inválido (400/422): reintentar no sirve, pasa a `fallido`. */
class EventoRechazado extends \RuntimeException
{
}
