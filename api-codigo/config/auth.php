<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | El Gateway no utiliza la autenticación nativa de Laravel.
    | La autenticación se delega al microservicio Auth y el Gateway valida
    | los tokens mediante su integración con dicho servicio.
    |
    */

    'defaults' => [
        'guard' => null,
        'passwords' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | El Gateway no mantiene sesiones ni usuarios propios.
    |
    */

    'guards' => [],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | No hay un modelo User ni una tabla de usuarios en el Gateway.
    |
    */

    'providers' => [],

    /*
    |--------------------------------------------------------------------------
    | Password Resets
    |--------------------------------------------------------------------------
    |
    | La recuperación y gestión de credenciales pertenece a Auth.
    |
    */

    'passwords' => [],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    */

    'password_timeout' => 10800,

];
