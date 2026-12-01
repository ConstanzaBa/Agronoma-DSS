<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Dataset demo coordinado con Auth, Campo, Silos y Alertas (sin llamadas a proveedores externos).
        $this->call(DemoSeeder::class);
    }
}
