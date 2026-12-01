<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RestablecimientoContrasena extends Model
{
    const CREATED_AT = 'creado_en';
    const UPDATED_AT = 'actualizado_en';

    protected $table = 'restablecimientos_contrasena';

    protected $fillable = ['usuario_id', 'token', 'expira_en'];

    protected $hidden = ['token'];

    protected $casts = [
        'expira_en' => 'datetime',
    ];

    /** Vencido o sin fecha de vencimiento (fail-closed). */
    public function vencido(): bool
    {
        return $this->expira_en === null || $this->expira_en->isPast();
    }

    /** Borra los tokens de recuperación vencidos. Idempotente; devuelve cuántos borró. */
    public static function purgarVencidos(): int
    {
        return static::where(fn($q) => $q->whereNull('expira_en')->orWhere('expira_en', '<', now()))->delete();
    }
}
