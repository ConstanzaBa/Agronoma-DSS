<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Estructural: el catálogo oficial de cultivos debe ir primero (soja=1, maíz=2, trigo=3, girasol=4...).
        $this->call(TiposCultivoSeeder::class);

        // Dataset demo coordinado con Auth, Silos, Mercado y Alertas.
        $this->call(DemoSeeder::class);
    }
}
