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

            $this->historico($ahora, $hoy);
        });
    }

    /**
     * Histórico de 15 días (requiere la migración mediciones_silo). Stock final intacto (silo 1 = 320 tn; silo 2 = 140 tn).
     *  - Silo 1: una salida de 20 tn (día -9) anulada al día siguiente con su contramovimiento (el stock vuelve a 320).
     *  - Mediciones: `mediciones_silo` (humedad + temperatura) y, en paralelo, los eventos `silo.temperatura` de la outbox
     *    (ya entregados), a las 07:30 y 15:30 de cada día, más las de control del silo 2 tras sus dos episodios de calor
     *    (días -13 y -8 → alertas de Alertas) y la medición actual (hace 5 h, la misma que está en `silos`).
     */
    private function historico(CarbonImmutable $ahora, CarbonImmutable $hoy): void
    {
        $h = fn(int $d, string $hms) => $hoy->subDays($d)->setTimeFromTimeString($hms);
        $a = fn(int $s) => $ahora->subSeconds($s);

        $salida = DB::table('movimientos_silo')->insertGetId([
            'silo_id' => 1, 'usuario_id' => 1, 'direccion' => 'out', 'toneladas' => 20.00,
            'fecha_movimiento' => $hoy->subDays(9)->toDateString(), 'observacion' => 'Despacho a cooperativa (camión rechazado en balanza)',
            'clave_idempotencia' => '00000002-0000-4000-8000-000000000101', 'creado_en' => $h(9, '14:00:00'),
        ]);

        DB::table('movimientos_silo')->insert([
            'silo_id' => 1, 'usuario_id' => 1, 'direccion' => 'in', 'toneladas' => 20.00,
            'fecha_movimiento' => $hoy->subDays(8)->toDateString(), 'observacion' => 'Anulación: camión rechazado en balanza, el grano volvió al silo',
            'clave_idempotencia' => '00000002-0000-4000-8000-000000000102', 'anula_movimiento_id' => $salida, 'creado_en' => $h(8, '14:00:00'),
        ]);

        // [event_id, silo_id, medido_en, temperatura_nucleo_c, humedad_grano_pct]
        $mediciones = [
    [
        '00000004-0000-4000-8000-000000000001',
        1,
        $h(14, '07:30:00'),
        17.5,
        13.9,
    ],
    [
        '00000004-0000-4000-8000-000000000002',
        2,
        $h(14, '07:30:00'),
        21.4,
        13.0,
    ],
    [
        '00000004-0000-4000-8000-000000000003',
        1,
        $h(14, '15:30:00'),
        18.9,
        13.9,
    ],
    [
        '00000004-0000-4000-8000-000000000004',
        2,
        $h(14, '15:30:00'),
        23.1,
        13.0,
    ],
    [
        '00000004-0000-4000-8000-000000000005',
        1,
        $h(13, '07:30:00'),
        17.5,
        13.8,
    ],
    [
        '00000004-0000-4000-8000-000000000006',
        2,
        $h(13, '07:30:00'),
        21.4,
        13.0,
    ],
    [
        '00000004-0000-4000-8000-000000000007',
        1,
        $h(13, '15:30:00'),
        18.8,
        13.8,
    ],
    [
        '00000004-0000-4000-8000-000000000008',
        2,
        $h(13, '15:30:00'),
        25.6,
        13.0,
    ],
    [
        '00000004-0000-4000-8000-000000000009',
        1,
        $h(12, '07:30:00'),
        17.9,
        13.7,
    ],
    [
        '00000004-0000-4000-8000-000000000010',
        2,
        $h(12, '07:30:00'),
        25.2,
        13.1,
    ],
    [
        '00000004-0000-4000-8000-000000000011',
        2,
        $h(12, '11:30:00'),
        24.0,
        13.1,
    ],
    [
        '00000004-0000-4000-8000-000000000012',
        1,
        $h(12, '15:30:00'),
        19.0,
        13.7,
    ],
    [
        '00000004-0000-4000-8000-000000000013',
        2,
        $h(12, '15:30:00'),
        23.2,
        13.1,
    ],
    [
        '00000004-0000-4000-8000-000000000014',
        1,
        $h(11, '07:30:00'),
        17.9,
        13.6,
    ],
    [
        '00000004-0000-4000-8000-000000000015',
        2,
        $h(11, '07:30:00'),
        21.7,
        13.1,
    ],
    [
        '00000004-0000-4000-8000-000000000016',
        1,
        $h(11, '15:30:00'),
        19.2,
        13.6,
    ],
    [
        '00000004-0000-4000-8000-000000000017',
        2,
        $h(11, '15:30:00'),
        23.4,
        13.1,
    ],
    [
        '00000004-0000-4000-8000-000000000018',
        1,
        $h(10, '07:30:00'),
        17.6,
        13.4,
    ],
    [
        '00000004-0000-4000-8000-000000000019',
        2,
        $h(10, '07:30:00'),
        21.4,
        13.2,
    ],
    [
        '00000004-0000-4000-8000-000000000020',
        1,
        $h(10, '15:30:00'),
        19.0,
        13.4,
    ],
    [
        '00000004-0000-4000-8000-000000000021',
        2,
        $h(10, '15:30:00'),
        23.2,
        13.2,
    ],
    [
        '00000004-0000-4000-8000-000000000022',
        1,
        $h(9, '07:30:00'),
        17.8,
        13.3,
    ],
    [
        '00000004-0000-4000-8000-000000000023',
        2,
        $h(9, '07:30:00'),
        21.6,
        13.2,
    ],
    [
        '00000004-0000-4000-8000-000000000024',
        1,
        $h(9, '15:30:00'),
        19.0,
        13.3,
    ],
    [
        '00000004-0000-4000-8000-000000000025',
        2,
        $h(9, '15:30:00'),
        23.1,
        13.2,
    ],
    [
        '00000004-0000-4000-8000-000000000026',
        1,
        $h(8, '07:30:00'),
        18.1,
        13.2,
    ],
    [
        '00000004-0000-4000-8000-000000000027',
        2,
        $h(8, '07:30:00'),
        21.9,
        13.3,
    ],
    [
        '00000004-0000-4000-8000-000000000028',
        1,
        $h(8, '15:30:00'),
        19.3,
        13.2,
    ],
    [
        '00000004-0000-4000-8000-000000000029',
        2,
        $h(8, '15:30:00'),
        27.1,
        13.3,
    ],
    [
        '00000004-0000-4000-8000-000000000030',
        1,
        $h(7, '07:30:00'),
        18.0,
        13.1,
    ],
    [
        '00000004-0000-4000-8000-000000000031',
        2,
        $h(7, '07:30:00'),
        25.8,
        13.3,
    ],
    [
        '00000004-0000-4000-8000-000000000032',
        2,
        $h(7, '10:30:00'),
        24.4,
        13.3,
    ],
    [
        '00000004-0000-4000-8000-000000000033',
        1,
        $h(7, '15:30:00'),
        19.4,
        13.1,
    ],
    [
        '00000004-0000-4000-8000-000000000034',
        2,
        $h(7, '15:30:00'),
        23.5,
        13.3,
    ],
    [
        '00000004-0000-4000-8000-000000000035',
        1,
        $h(6, '07:30:00'),
        17.8,
        13.0,
    ],
    [
        '00000004-0000-4000-8000-000000000036',
        2,
        $h(6, '07:30:00'),
        21.5,
        13.4,
    ],
    [
        '00000004-0000-4000-8000-000000000037',
        1,
        $h(6, '15:30:00'),
        19.1,
        13.0,
    ],
    [
        '00000004-0000-4000-8000-000000000038',
        2,
        $h(6, '15:30:00'),
        23.2,
        13.4,
    ],
    [
        '00000004-0000-4000-8000-000000000039',
        1,
        $h(5, '07:30:00'),
        18.1,
        12.9,
    ],
    [
        '00000004-0000-4000-8000-000000000040',
        2,
        $h(5, '07:30:00'),
        21.8,
        13.4,
    ],
    [
        '00000004-0000-4000-8000-000000000041',
        1,
        $h(5, '15:30:00'),
        19.2,
        12.9,
    ],
    [
        '00000004-0000-4000-8000-000000000042',
        2,
        $h(5, '15:30:00'),
        23.3,
        13.4,
    ],
    [
        '00000004-0000-4000-8000-000000000043',
        1,
        $h(4, '07:30:00'),
        18.3,
        12.9,
    ],
    [
        '00000004-0000-4000-8000-000000000044',
        2,
        $h(4, '07:30:00'),
        22.0,
        13.5,
    ],
    [
        '00000004-0000-4000-8000-000000000045',
        1,
        $h(4, '15:30:00'),
        19.6,
        12.9,
    ],
    [
        '00000004-0000-4000-8000-000000000046',
        2,
        $h(4, '15:30:00'),
        23.6,
        13.5,
    ],
    [
        '00000004-0000-4000-8000-000000000047',
        1,
        $h(3, '07:30:00'),
        18.1,
        12.8,
    ],
    [
        '00000004-0000-4000-8000-000000000048',
        2,
        $h(3, '07:30:00'),
        21.7,
        13.5,
    ],
    [
        '00000004-0000-4000-8000-000000000049',
        1,
        $h(3, '15:30:00'),
        19.5,
        12.8,
    ],
    [
        '00000004-0000-4000-8000-000000000050',
        2,
        $h(3, '15:30:00'),
        23.5,
        13.5,
    ],
    [
        '00000004-0000-4000-8000-000000000051',
        1,
        $h(2, '07:30:00'),
        18.0,
        12.8,
    ],
    [
        '00000004-0000-4000-8000-000000000052',
        2,
        $h(2, '07:30:00'),
        21.7,
        13.6,
    ],
    [
        '00000004-0000-4000-8000-000000000053',
        1,
        $h(2, '15:30:00'),
        19.3,
        12.8,
    ],
    [
        '00000004-0000-4000-8000-000000000054',
        2,
        $h(2, '15:30:00'),
        23.3,
        13.6,
    ],
    [
        '00000004-0000-4000-8000-000000000055',
        1,
        $h(1, '07:30:00'),
        18.4,
        12.8,
    ],
    [
        '00000004-0000-4000-8000-000000000056',
        2,
        $h(1, '07:30:00'),
        22.0,
        13.6,
    ],
    [
        '00000004-0000-4000-8000-000000000057',
        1,
        $h(1, '15:30:00'),
        19.5,
        12.8,
    ],
    [
        '00000004-0000-4000-8000-000000000058',
        2,
        $h(1, '15:30:00'),
        23.5,
        13.6,
    ],
    [
        '00000004-0000-4000-8000-000000000059',
        1,
        $a(18000),
        19.5,
        12.8,
    ],
    [
        '00000004-0000-4000-8000-000000000060',
        2,
        $a(18000),
        22.8,
        13.6,
    ],
];

        $filas = [];

        $historial = [];

        foreach ($mediciones as [$eventId, $siloId, $medido, $temperatura, $humedad]) {
            $historial[] = [
                'silo_id' => $siloId, 'usuario_id' => 1, 'humedad_grano_pct' => $humedad,
                'temperatura_nucleo_c' => $temperatura, 'medido_en' => $medido,
            ];

            $iso = $medido->utc()->format('Y-m-d\TH:i:s.u\Z');

            $filas[] = [
                'event_id' => $eventId,
                'routing_key' => 'silo.temperatura',
                'payload' => json_encode([
                    'event_id' => $eventId, 'tipo' => 'silo_temperatura', 'version' => 2, 'ocurrido_en' => $iso,
                    'datos' => [
                        'silo_id' => $siloId, 'cuenta_id' => self::CUENTA_ID, 'establecimiento_id' => self::ESTANCIA_ID,
                        'actor_usuario_id' => 1, 'destinatario_usuario_id' => null,
                        'temperatura_nucleo_c' => $temperatura, 'temperatura_limite_c' => 25.0, 'medido_en' => $iso,
                    ],
                ]),
                'estado' => 'enviado', 'intentos' => 1, 'proximo_intento_en' => null, 'ultimo_error' => null,
                'creado_en' => $medido, 'enviado_en' => $medido->addSecond(),
            ];
        }

        foreach (array_chunk($filas, 50) as $grupo) {
            DB::table('eventos_salida')->insert($grupo);
        }

        DB::table('mediciones_silo')->insert($historial);   // historial consultable por GET /silos/{id}/mediciones
    }
}
