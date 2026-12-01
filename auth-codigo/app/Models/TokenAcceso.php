<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TokenAcceso extends Model
{
    const CREATED_AT = 'creado_en';
    const UPDATED_AT = 'actualizado_en';

    protected $table = 'tokens_acceso';

    protected $fillable = [
        'tipo_autenticable',
        'autenticable_id',
        'nombre',
        'token',
        'permisos',
        'ultimo_uso_en',
        'expira_en',
    ];

    protected $casts = [
        'permisos' => 'array',
        'ultimo_uso_en' => 'datetime',
        'expira_en' => 'datetime',
    ];

    /**
     * Borra los tokens vencidos (solo los que tienen fecha de vencimiento: los de dispositivo no vencen).
     * Un token vencido ya se rechaza al validarlo; esto solo evita que la tabla crezca. Idempotente.
     */
    public static function purgarVencidos(): int
    {
        return static::whereNotNull('expira_en')->where('expira_en', '<', now())->delete();
    }
}
