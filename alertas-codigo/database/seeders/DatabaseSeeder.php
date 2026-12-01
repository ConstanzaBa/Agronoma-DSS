<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Estructural: reglas oficiales de alerta (deben ir primero: las alertas demo las referencian).
        $this->call(ReglasAlertaSeeder::class);

        // Dataset demo coordinado con Auth, Campo, Silos y Mercado.
        $this->call(DemoSeeder::class);
    }
}
