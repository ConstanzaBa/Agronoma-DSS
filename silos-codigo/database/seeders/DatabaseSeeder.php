<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Dataset demo coordinado con Auth, Campo, Mercado y Alertas.
        $this->call(DemoSeeder::class);
    }
}
