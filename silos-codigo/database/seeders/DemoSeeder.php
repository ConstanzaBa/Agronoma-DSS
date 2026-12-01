<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Dataset demo de Agrónoma DSS: parte de SILOS.
 *
 * Referencias lógicas (sin FK entre servicios):
 *   cuenta_id 1 · establecimiento_id 1 · usuario_id 1 (dueño del silo) y 2 (empleado)
 *   tipo_cultivo_id: soja 1, maíz 2 (catálogo oficial de Campo, TiposCultivoSeeder)
 *
 * El stock NO se guarda: se deriva de los movimientos (StockSilo). Los movimientos se insertan en orden
 * cronológico respetando las reglas de MovimientoController: salida <= stock, stock <= capacidad, fecha <= hoy.
 * Stock final: silo 1 = 320,00 tn; silo 2 = 140,00 tn.
 * La outbox (eventos_salida) queda vacía.
 */
class DemoSeeder extends Seeder
{
    private const CUENTA_ID = 1;
    private const ESTANCIA_ID = 1;

    private const SOJA = 1;
    private const MAIZ = 2;

    public function run(): void
    {
        if (DB::table('silos')->exists()) {
            $this->command?->warn('DemoSeeder (Silos): ya hay silos; no se vuelve a sembrar.');

            return;
        }

        $ahora = CarbonImmutable::now()->startOfSecond();
        $hoy = $ahora->startOfDay();

        // [id, nombre, tipo, capacidad, cultivo, humedad %, temp núcleo °C, límite °C, creado hace (días), [movimientos]]
        // movimiento: [dirección, tn, hace (días), usuario, observación]
        $silos = [
            [
                1,
                'Silo Metálico Soja',
                'silo',
                500.00,
                self::SOJA,
                12.80,
                19.5,
                25.0,
                115,
                [
                    ['in', 180.00, 110, 1, 'Cosecha Lote Norte, primeros camiones'],
                    ['in', 150.00, 104, 1, 'Cosecha Lote Norte'],
                    ['in', 120.00, 98, 2, 'Cosecha Lote Norte, cierre de cosecha'],
                    ['out', 90.00, 60, 1, 'Entrega a cooperativa'],
                    ['out', 40.00, 25, 1, 'Venta parcial a exportador'],
                ],
            ],
            [
                2,
                'Silobolsa Maíz',
                'silobolsa',
                220.00,
                self::MAIZ,
                13.60,
                22.8,
                25.0,
                85,
                [
                    ['in', 120.00, 80, 1, 'Cosecha Lote Loma'],
                    ['in', 80.00, 74, 1, 'Cosecha Lote Loma, cierre'],
                    ['out', 45.00, 30, 1, 'Entrega al acopio'],
                    ['out', 15.00, 12, 2, 'Retiro para alimento de hacienda'],
                ],
            ],
        ];

        DB::transaction(function () use ($silos, $ahora, $hoy) {
            $n = 0;

            foreach ($silos as [$id, $nombre, $tipo, $capacidad, $cultivo, $humedad, $temperatura, $limite, $creadoHace, $movimientos]) {
                $stock = 0.0;
                $primeraEntrada = null;
                $filas = [];

                foreach ($movimientos as [$direccion, $tn, $hace, $usuario, $observacion]) {
                    $fecha = $hoy->subDays($hace);
                    $stock = round($direccion === 'in' ? $stock + $tn : $stock - $tn, 2);

                    if ($stock < 0 || $stock > $capacidad) {
                        throw new RuntimeException("Movimiento inválido en el silo {$id}: stock {$stock} fuera de 0..{$capacidad}.");
                    }

                    $primeraEntrada ??= $fecha;
                    $n++;

                    $filas[] = [
                        'silo_id' => $id,
                        'usuario_id' => $usuario,
                        'direccion' => $direccion,
                        'toneladas' => $tn,
                        'fecha_movimiento' => $fecha->toDateString(),
                        'observacion' => $observacion,
                        'clave_idempotencia' => sprintf('00000002-0000-4000-8000-%012d', $n),
                        'creado_en' => $fecha->setTime(14, 0),
                    ];
                }

                DB::table('silos')->insert([
                    'id' => $id,
                    'cuenta_id' => self::CUENTA_ID,
                    'usuario_id' => 1,
                    'establecimiento_id' => self::ESTANCIA_ID,
                    'nombre' => $nombre,
                    'tipo' => $tipo,
                    'capacidad_tn' => $capacidad,
                    'tipo_cultivo_id' => $cultivo,
                    'humedad_grano_pct' => $humedad,           // última medición válida
                    'temperatura_nucleo_c' => $temperatura,
                    'temperatura_limite_c' => $limite,
                    'almacenado_desde' => $primeraEntrada->toDateString(),   // primera entrada con stock en cero
                    'medido_en' => $ahora->subHours(5),         // instante de la medición de humedad/temperatura
                    'dado_de_baja_en' => null,                  // silo activo
                    'creado_en' => $hoy->subDays($creadoHace),
                    'actualizado_en' => $ahora->subHours(5),
                ]);

                DB::table('movimientos_silo')->insert($filas);
            }
        });
    }
}
