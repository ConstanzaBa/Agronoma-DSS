<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Las cuentas reales se crean mediante el flujo de contratación. Esto solo agrega la cuenta demo
        // coordinada con Campo, Silos, Mercado y Alertas.
        $this->call(DemoSeeder::class);
    }
}
