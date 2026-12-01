<?php

namespace App\Models;

use App\Models\Concerns\FechasEs;
use Illuminate\Database\Eloquent\Model;

class Empleado extends Model
{
    use FechasEs;

    /**
     * Roles de empleado válidos (el mismo catálogo que valida Auth; nunca admin).
     *
     * B-11: la autoridad operativa del rol es esta base: `empleados.rol` (y `admin` para quien figura en `cuentas`).
     * Silos, Alertas y Mercado reciben el rol desde el contexto de Campo. `usuarios.rol` en Auth es solo un dato de
     * identidad fijado al crear el usuario (con el mismo valor que recibe este registro, en la misma operación) y
     * Auth no lo modifica: cualquier cambio de rol debe empezar aquí.
     */
    public const ROLES = ['productor', 'ingeniero_agronomo', 'asesor_tecnico', 'contratista', 'otro'];

    protected $table = 'empleados';
    protected $fillable = ['cuenta_id', 'usuario_id', 'rol', 'estado'];

    /**
     * DT-05: el rol se fija al registrar y no cambia: así ninguna edición de Campo puede alejarlo de la copia
     * inmutable que Auth guarda en `usuarios.rol`. Si algún día los roles se editan, debe ser una operación
     * coordinada con Auth que empiece aquí.
     */
    protected static function booted(): void
    {
        static::updating(function (Empleado $empleado) {
            if ($empleado->isDirty('rol')) {
                throw new \LogicException('El rol del empleado no se modifica: se fija al registrarlo.');
            }
        });
    }

    public function cuenta()
    {
        return $this->belongsTo(Cuenta::class, 'cuenta_id');
    }

    public function asignaciones()
    {
        return $this->hasMany(Asignacion::class, 'empleado_id');
    }
}
