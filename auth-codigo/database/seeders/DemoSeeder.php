<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Dataset demo de Agrónoma DSS: parte de AUTH.
 *
 * Ids coordinados con el resto de los servicios (referencias lógicas, sin FK):
 *   usuario_id 1 = administrador   -> Campo: cuentas.administrador_usuario_id
 *   usuario_id 2 = empleado        -> Campo: empleados.usuario_id
 *   cuenta_id  1                   -> Campo: cuentas.id (solo el administrador la guarda en Auth)
 *
 * No crea tokens: el login normal los genera. La contraseña se guarda con el hash de Laravel (bcrypt).
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'Agronoma2026!';

    public const ADMIN_ID = 1;
    public const EMPLEADO_ID = 2;
    public const CUENTA_ID = 1;

    public function run(): void
    {
        if (DB::table('usuarios')->whereIn('id', [self::ADMIN_ID, self::EMPLEADO_ID])->exists()) {
            $this->command?->warn('DemoSeeder (Auth): ya existen los usuarios 1 y/o 2; no se vuelve a sembrar.');

            return;
        }

        $ahora = now();
        $hash = Hash::make(self::PASSWORD);

        DB::table('usuarios')->insert([
            [
                'id' => self::ADMIN_ID,
                'nombre' => 'Valentina',
                'apellido' => 'Demo',
                'correo' => 'mercadomvalentina230@gmail.com',
                'contrasena' => $hash,
                'rol' => 'admin',                       // igual que ContratacionController
                'profesion' => 'Productora agropecuaria',
                'telefono' => null,
                'activo' => true,
                'primer_ingreso_pendiente' => false,    // ya completó el primer ingreso: puede iniciar sesión normalmente
                'cuenta_id' => self::CUENTA_ID,         // solo el administrador lleva la cuenta
                'creado_en' => $ahora->copy()->subDays(60),
                'actualizado_en' => $ahora->copy()->subDays(60),
            ],
            [
                'id' => self::EMPLEADO_ID,
                'nombre' => 'Morena',
                'apellido' => 'Demo',
                'correo' => 'mercadomorena581@gmail.com',
                'contrasena' => $hash,
                'rol' => 'productor',                   // mismo rol que empleados.rol en Campo (Empleado::ROLES)
                'profesion' => 'Productora agropecuaria',
                'telefono' => null,
                'activo' => true,
                'primer_ingreso_pendiente' => false,
                'cuenta_id' => null,                    // los empleados quedan en null
                'creado_en' => $ahora->copy()->subDays(44),
                'actualizado_en' => $ahora->copy()->subDays(44),
            ],
        ]);
    }
}
