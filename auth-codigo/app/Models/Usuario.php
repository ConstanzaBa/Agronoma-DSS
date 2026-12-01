<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Usuario extends Model
{
    const CREATED_AT = 'creado_en';
    const UPDATED_AT = 'actualizado_en';

    protected $table = 'usuarios';

    protected $fillable = [
        'nombre',
        'apellido',
        'correo',
        'contrasena',
        'rol',
        'profesion',
        'telefono',
        'activo',
    ];

    protected $hidden = ['contrasena', 'cuenta_id']; // cuenta_id solo se expone por la API interna

    /**
     * B-11 / DT-05: el rol operativo lo decide Campo (empleados.rol / cuentas). Aquí `rol` es una copia de identidad
     * fijada al crear el usuario (admin por contratación; en el registro, el mismo valor que se envía a Campo en la
     * misma operación) y no cambia después. Campo también lo hace inmutable (Empleado), así que las dos copias no
     * pueden separarse. Nadie debe consultar este rol para permisos de negocio: solo distingue admin / no admin.
     * Si algún día los roles se editan, debe hacerse como operación coordinada que empiece en Campo.
     */
    protected static function booted(): void
    {
        static::updating(function (Usuario $usuario) {
            if ($usuario->isDirty('rol')) {
                throw new \LogicException('El rol no se modifica en Auth: su autoridad operativa es Campo.');
            }
        });
    }

    protected $casts = [
        'contrasena' => 'hashed',
        'activo' => 'boolean',
        'primer_ingreso_pendiente' => 'boolean',
    ];
}
