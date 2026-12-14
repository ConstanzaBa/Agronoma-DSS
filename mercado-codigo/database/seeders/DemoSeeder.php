<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Dataset demo de Agrónoma DSS: parte de MERCADO.
 *
 * Referencias lógicas (sin FK entre servicios):
 *   cuenta_id 1 · usuario_id 1 · silo_id 1 (Silos)
 *   tipo_cultivo_id: soja 1, maíz 2, trigo 3 (catálogo oficial de Campo, TiposCultivoSeeder)
 *
 * Cotizaciones y dólar tienen 31 días de historia, con la fecha de HOY completa (3 cultivos + dólar oficial_bna):
 * así ActualizadorMercado no tiene nada que pedir a los proveedores externos el día del seed. Los valores son
 * de demostración, calculados con fórmulas fijas (sin azar). Se guardan con fuente 'api' (la prioridad
 * manual > webhook > api solo importa dentro de un mismo día).
 *
 * eventos_salida, webhooks_recibidos y registro_actualizaciones quedan vacíos.
 */
class DemoSeeder extends Seeder
{
    private const CUENTA_ID = 1;
    private const USUARIO_ID = 1;

    private const SOJA = 1;
    private const MAIZ = 2;
    private const TRIGO = 3;

    /** Oscilación fija del precio según (días atrás % 7). */
    private const OSCILACION = [0.0, 1.2, -0.8, 1.9, -1.4, 0.6, -0.3];

    /** Días de historia: 0 (hoy) a 30, el mismo rango que usa Cotizaciones::tendencia(). */
    private const DIAS = 30;

    // --- Estado del silo 1 en el momento del seed (ver DemoSeeder de Silos) ---
    private const SILO_ID = 1;
    private const SILO_STOCK_TN = 320.00;
    private const SILO_HUMEDAD_PCT = 12.8;
    private const SILO_TEMPERATURA_C = 19.5;
    private const SILO_LIMITE_C = 25.0;
    /** Límite de humedad de la soja en el catálogo de Campo (tipos_cultivo.limite_humedad_pct). */
    private const SOJA_LIMITE_HUMEDAD = 13.5;

    public function run(): void
    {
        if (DB::table('cotizaciones_granos')->exists()) {
            $this->command?->warn('DemoSeeder (Mercado): ya hay cotizaciones; no se vuelve a sembrar.');

            return;
        }

        $ahora = CarbonImmutable::now()->startOfSecond();
        $hoy = $ahora->startOfDay();

        DB::transaction(function () use ($ahora, $hoy) {
            $granos = $this->granos();

            $this->divisas($ahora, $hoy);
            $this->cotizaciones($ahora, $hoy, $granos);
            $this->insumos($ahora, $hoy);
            $this->supuestos($ahora);
            $this->indiceVenta($ahora, $granos[self::SOJA]);
            $this->historico($ahora, $hoy);
        });
    }

    /** Precio USD/tn de cada cultivo para cada "días atrás" (0..30). */
    private function granos(): array
    {
        // [precio hace 30 días, variación diaria]
        $base = [
            self::SOJA => [318.00, 0.45],     // hoy: 331,50
            self::MAIZ => [170.00, 0.15],     // hoy: 174,50
            self::TRIGO => [214.00, -0.22],   // hoy: 207,40
        ];

        $precios = [];

        foreach ($base as $cultivo => [$inicial, $pendiente]) {
            for ($d = 0; $d <= self::DIAS; $d++) {
                $precios[$cultivo][$d] = round($inicial + $pendiente * (self::DIAS - $d) + self::OSCILACION[$d % 7], 2);
            }
        }

        return $precios;
    }

    private function dolar(int $d): float
    {
        return round(1040 + 1.0 * (self::DIAS - $d) + 0.8 * self::OSCILACION[$d % 7], 4);   // hoy: 1070,0000
    }

    /** Marca de creación: hoy, hace 30 minutos; días anteriores, 15:00 del día. */
    private function creado(CarbonImmutable $ahora, CarbonImmutable $hoy, int $d): CarbonImmutable
    {
        return $d === 0 ? $ahora->subMinutes(30) : $hoy->subDays($d)->setTime(15, 0);
    }

    private function divisas(CarbonImmutable $ahora, CarbonImmutable $hoy): void
    {
        $filas = [];

        for ($d = 0; $d <= self::DIAS; $d++) {
            $filas[] = [
                'fecha' => $hoy->subDays($d)->toDateString(),
                'tipo' => 'oficial_bna',
                'valor_ars_usd' => $this->dolar($d),
                'fuente' => 'api',
                'creado_en' => $this->creado($ahora, $hoy, $d),
            ];
        }

        // Dólar exportador de la última semana, cargado a mano.
        for ($d = 0; $d <= 7; $d++) {
            $filas[] = [
                'fecha' => $hoy->subDays($d)->toDateString(),
                'tipo' => 'exportador',
                'valor_ars_usd' => round($this->dolar($d) * 1.015, 4),
                'fuente' => 'manual',
                'creado_en' => $this->creado($ahora, $hoy, $d),
            ];
        }

        DB::table('cotizaciones_divisas')->insert($filas);
    }

    private function cotizaciones(CarbonImmutable $ahora, CarbonImmutable $hoy, array $granos): void
    {
        $filas = [];

        foreach ($granos as $cultivo => $serie) {
            foreach ($serie as $d => $usd) {
                $filas[] = [
                    'tipo_cultivo_id' => $cultivo,
                    'fecha_cotizacion' => $hoy->subDays($d)->toDateString(),
                    'precio_usd_tn' => $usd,
                    // Pesificada con el dólar oficial_bna del mismo día, como Cotizaciones::guardar().
                    'precio_ars_tn' => round($usd * $this->dolar($d), 2),
                    'mercado_referencia' => 'ROSARIO',
                    'fuente' => 'api',
                    'creado_por' => null,
                    'creado_en' => $this->creado($ahora, $hoy, $d),
                ];
            }
        }

        foreach (array_chunk($filas, 100) as $grupo) {
            DB::table('cotizaciones_granos')->insert($grupo);
        }
    }

    private function insumos(CarbonImmutable $ahora, CarbonImmutable $hoy): void
    {
        // insumo => [unidad, [días atrás => USD]]
        $insumos = [
            'urea' => ['tn', [0 => 560.00, 7 => 565.00, 14 => 571.50, 21 => 574.00, 28 => 580.00]],
            'pda' => ['tn', [0 => 785.00, 7 => 790.00, 14 => 792.50, 21 => 798.00, 28 => 801.00]],
            'gasoil' => ['litro', [0 => 0.98, 7 => 0.97, 14 => 0.96, 21 => 0.96, 28 => 0.95]],
        ];

        $filas = [];

        foreach ($insumos as $insumo => [$unidad, $serie]) {
            foreach ($serie as $d => $precio) {
                $filas[] = [
                    'insumo' => $insumo,
                    'fecha' => $hoy->subDays($d)->toDateString(),
                    'precio_usd' => $precio,
                    'unidad' => $unidad,
                    'fuente' => 'manual',
                    'creado_por' => self::USUARIO_ID,
                    'creado_en' => $d === 0 ? $ahora->subHours(1) : $hoy->subDays($d)->setTime(16, 0),
                ];
            }
        }

        DB::table('precios_insumos')->insert($filas);
    }

    private function supuestos(CarbonImmutable $ahora): void
    {
        // [cultivo, rinde tn/ha, costo directo USD/ha, fertilizante USD/ha, costo comercial %, retención %]
        $supuestos = [
            [self::SOJA, 3.40, 380.00, 40.00, 8.00, 24.00],
            [self::MAIZ, 9.50, 620.00, 180.00, 8.00, 9.50],
            [self::TRIGO, 3.60, 330.00, 150.00, 8.00, 9.50],
        ];

        $filas = [];

        foreach ($supuestos as [$cultivo, $rinde, $directo, $fertilizante, $comercial, $retencion]) {
            $filas[] = [
                'cuenta_id' => self::CUENTA_ID,
                'usuario_id' => self::USUARIO_ID,
                'tipo_cultivo_id' => $cultivo,
                'rinde_tn_ha' => $rinde,
                'costo_directo_usd_ha' => $directo,
                'costo_fertilizante_usd_ha' => $fertilizante,
                'costo_comercial_pct' => $comercial,
                'retencion_pct' => $retencion,
                'actualizado_en' => $ahora->subDays(5),
            ];
        }

        DB::table('supuestos_margen')->insert($filas);
    }

    /**
     * Resultado del índice de venta del silo 1 (soja), calculado hace 2 horas con los mismos datos que quedan
     * sembrados. Replica CalculadorIndiceVenta / CalculadoraMargen para que reglas_aplicadas tenga la misma forma
     * y los mismos textos que el cálculo real: si el usuario lo recalcula, obtiene el mismo resultado.
     */
    private function indiceVenta(CarbonImmutable $ahora, array $soja): void
    {
        // Margen (CalculadoraMargen) con los supuestos de soja y la cotización de hoy.
        $precio = $soja[0];
        $rinde = 3.40;
        $bruto = $precio * $rinde;
        $ingreso = $bruto * (1 - 24.00 / 100);
        $costos = 380.00 + 40.00 + $bruto * 8.00 / 100;
        $margen = round($ingreso - $costos, 2);

        // Tendencia (Cotizaciones::tendencia): hoy contra el promedio de los últimos 30 días.
        $puntos = count($soja);
        $promedio = round(array_sum($soja) / $puntos, 2);

        $regla = fn(string $id, string $label, int $peso, string $sub, bool $pasa, string $detalle, string $pista) => [
            'id' => $id,
            'label' => $label,
            'weight' => $peso,
            'sub' => $sub,
            'pass' => $pasa,
            'detail' => $detalle,
            'hint' => $pista,
        ];

        $margenOk = $margen > 0;
        $tendenciaOk = $precio > $promedio;
        $humedadOk = self::SILO_HUMEDAD_PCT <= self::SOJA_LIMITE_HUMEDAD;
        $temperaturaOk = self::SILO_TEMPERATURA_C <= self::SILO_LIMITE_C;
        $stockOk = self::SILO_STOCK_TN > 0;

        $reglas = [
            $regla(
                'margen',
                'Margen neto por ha',
                25,
                'mercado',
                $margenOk,
                sprintf('USD %d/ha a USD %d/tn', (int) round($margen), (int) round($precio)),
                $margenOk ? 'El margen cubre los costos.' : 'Con este precio el margen es negativo.'
            ),
            $regla(
                'tendencia_precio',
                'Tendencia del precio',
                25,
                'mercado',
                $tendenciaOk,
                sprintf('USD %.2f hoy vs USD %.2f de promedio en 30 días', $precio, $promedio),
                $tendenciaOk ? 'El precio está por encima de su promedio.' : 'El precio está por debajo de su promedio: conviene esperar.'
            ),
            $regla(
                'humedad_grano',
                'Humedad del grano',
                20,
                'calidad',
                $humedadOk,
                sprintf('%.1f %% (máximo %.1f %%)', self::SILO_HUMEDAD_PCT, self::SOJA_LIMITE_HUMEDAD),
                $humedadOk ? 'La humedad es apta para la entrega.' : 'Grano húmedo: puede tener descuentos o no ser recibido.'
            ),
            $regla(
                'temperatura_nucleo',
                'Temperatura del núcleo',
                15,
                'almacenamiento',
                $temperaturaOk,
                sprintf('%.1f °C (límite %.1f °C)', self::SILO_TEMPERATURA_C, self::SILO_LIMITE_C),
                $temperaturaOk ? 'Temperatura dentro del límite.' : 'El grano se está calentando: conviene vender o ventilar.'
            ),
            $regla(
                'stock_disponible',
                'Stock disponible',
                15,
                'almacenamiento',
                $stockOk,
                sprintf('%.2f tn en el silo', self::SILO_STOCK_TN),
                $stockOk ? 'Hay grano para vender.' : 'El silo está vacío.'
            ),
        ];

        $puntaje = (int) array_sum(array_map(fn($r) => $r['pass'] ? $r['weight'] : 0, $reglas));
        $veredicto = $puntaje >= 80 ? 'sell' : ($puntaje >= 50 ? 'review' : 'wait');

        DB::table('resultados_indice_venta')->insert([
            'cuenta_id' => self::CUENTA_ID,
            'usuario_id' => self::USUARIO_ID,
            'silo_id' => self::SILO_ID,
            'puntaje' => $puntaje,
            'veredicto' => $veredicto,
            'reglas_aplicadas' => json_encode($reglas, JSON_UNESCAPED_UNICODE),
            'calculado_en' => $ahora->subHours(2),
            'clave_idempotencia' => '00000003-0000-4000-8000-000000000001',
        ]);
    }

    /**
     * Histórico de 15 días para el índice de venta (KPI 5.x):
     *  - resultados_indice_venta: un cálculo diario (09:00) por silo 1 (soja) y silo 2 (maíz), más el de hoy del silo 2.
     *    Mismas reglas y textos que CalculadorIndiceVenta; humedad/temperatura/stock del día según Silos
     *    (humedad del silo 1 > 13,5 % los días -14 a -11; temperatura del silo 2 > 25 °C los días -12 y -7).
     *  - precios_insumos: valores diarios interpolados entre los semanales (cotizaciones y dólar ya tienen 31 días).
     *  - registro_actualizaciones: corridas diarias de los proveedores, con dos fallas reintentadas (días -10 y -4).
     */
    private function historico(CarbonImmutable $ahora, CarbonImmutable $hoy): void
    {
        $h = fn(int $d, string $hms) => $hoy->subDays($d)->setTimeFromTimeString($hms);
        $a = fn(int $s) => $ahora->subSeconds($s);

        // [silo_id, calculado_en, puntaje, veredicto, reglas_aplicadas, clave_idempotencia]
        $resultados = [
            [
                1,
                $h(14, '09:00:00'),
                80,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 332/ha a USD 325/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 325.20 hoy vs USD 321.76 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => false, 'detail' => '13.9 % (máximo 13.5 %)', 'hint' => 'Grano húmedo: puede tener descuentos o no ser recibido.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '17.5 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000001',
            ],
            [
                1,
                $h(13, '09:00:00'),
                80,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 332/ha a USD 325/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 325.35 hoy vs USD 321.96 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => false, 'detail' => '13.8 % (máximo 13.5 %)', 'hint' => 'Grano húmedo: puede tener descuentos o no ser recibido.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '17.5 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000002',
            ],
            [
                1,
                $h(12, '09:00:00'),
                80,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 335/ha a USD 327/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 326.70 hoy vs USD 322.21 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => false, 'detail' => '13.7 % (máximo 13.5 %)', 'hint' => 'Grano húmedo: puede tener descuentos o no ser recibido.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '17.9 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000003',
            ],
            [
                1,
                $h(11, '09:00:00'),
                80,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 332/ha a USD 325/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 325.15 hoy vs USD 322.36 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => false, 'detail' => '13.6 % (máximo 13.5 %)', 'hint' => 'Grano húmedo: puede tener descuentos o no ser recibido.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '17.9 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000004',
            ],
            [
                1,
                $h(10, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 340/ha a USD 329/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 328.90 hoy vs USD 322.67 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.4 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '17.6 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000005',
            ],
            [
                1,
                $h(9, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 335/ha a USD 327/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 326.65 hoy vs USD 322.85 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.3 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '17.8 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000006',
            ],
            [
                1,
                $h(8, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 341/ha a USD 329/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 329.10 hoy vs USD 323.12 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.2 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '18.1 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '300.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000007',
            ],
            [
                1,
                $h(7, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 339/ha a USD 328/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 328.35 hoy vs USD 323.34 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.1 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '18.0 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000008',
            ],
            [
                1,
                $h(6, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 339/ha a USD 329/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 328.50 hoy vs USD 323.55 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.0 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '17.8 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000009',
            ],
            [
                1,
                $h(5, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 343/ha a USD 330/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 329.85 hoy vs USD 323.79 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '12.9 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '18.1 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000010',
            ],
            [
                1,
                $h(4, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 339/ha a USD 328/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 328.30 hoy vs USD 323.96 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '12.9 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '18.3 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000011',
            ],
            [
                1,
                $h(3, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 348/ha a USD 332/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 332.05 hoy vs USD 324.25 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '12.8 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '18.1 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000012',
            ],
            [
                1,
                $h(2, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 343/ha a USD 330/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 329.80 hoy vs USD 324.44 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '12.8 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '18.0 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000013',
            ],
            [
                1,
                $h(1, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 348/ha a USD 332/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 332.25 hoy vs USD 324.70 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '12.8 % (máximo 13.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '18.4 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '320.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8001-000000000014',
            ],
            [
                2,
                $h(14, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 551/ha a USD 172/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 172.40 hoy vs USD 171.36 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.0 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.4 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '155.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000001',
            ],
            [
                2,
                $h(13, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 550/ha a USD 172/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 172.25 hoy vs USD 171.41 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.0 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.4 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '155.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000002',
            ],
            [
                2,
                $h(12, '09:00:00'),
                85,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 558/ha a USD 173/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 173.30 hoy vs USD 171.51 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.1 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => false, 'detail' => '25.2 °C (límite 25.0 °C)', 'hint' => 'El grano se está calentando: conviene vender o ventilar.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '155.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000003',
            ],
            [
                2,
                $h(11, '09:00:00'),
                75,
                'review',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 544/ha a USD 171/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => false, 'detail' => 'USD 171.45 hoy vs USD 171.51 de promedio en 30 días', 'hint' => 'El precio está por debajo de su promedio: conviene esperar.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.1 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.7 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000004',
            ],
            [
                2,
                $h(10, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 571/ha a USD 175/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 174.90 hoy vs USD 171.67 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.2 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.4 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000005',
            ],
            [
                2,
                $h(9, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 551/ha a USD 172/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 172.35 hoy vs USD 171.70 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.2 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.6 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000006',
            ],
            [
                2,
                $h(8, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 568/ha a USD 175/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 174.50 hoy vs USD 171.82 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.3 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.9 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000007',
            ],
            [
                2,
                $h(7, '09:00:00'),
                85,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 559/ha a USD 173/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 173.45 hoy vs USD 171.89 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.3 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => false, 'detail' => '25.8 °C (límite 25.0 °C)', 'hint' => 'El grano se está calentando: conviene vender o ventilar.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000008',
            ],
            [
                2,
                $h(6, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 558/ha a USD 173/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 173.30 hoy vs USD 171.95 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.4 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.5 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000009',
            ],
            [
                2,
                $h(5, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 566/ha a USD 174/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 174.35 hoy vs USD 172.04 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.4 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.8 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000010',
            ],
            [
                2,
                $h(4, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 552/ha a USD 173/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 172.50 hoy vs USD 172.06 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.5 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '22.0 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000011',
            ],
            [
                2,
                $h(3, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 579/ha a USD 176/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 175.95 hoy vs USD 172.20 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.5 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.7 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000012',
            ],
            [
                2,
                $h(2, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 559/ha a USD 173/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 173.40 hoy vs USD 172.24 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.6 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '21.7 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000013',
            ],
            [
                2,
                $h(1, '09:00:00'),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 576/ha a USD 176/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 175.55 hoy vs USD 172.35 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.6 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '22.0 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000014',
            ],
            [
                2,
                $a(7200),
                100,
                'sell',
                [
                    ['id' => 'margen', 'label' => 'Margen neto por ha', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 568/ha a USD 175/tn', 'hint' => 'El margen cubre los costos.'],
                    ['id' => 'tendencia_precio', 'label' => 'Tendencia del precio', 'weight' => 25, 'sub' => 'mercado', 'pass' => true, 'detail' => 'USD 174.50 hoy vs USD 172.42 de promedio en 30 días', 'hint' => 'El precio está por encima de su promedio.'],
                    ['id' => 'humedad_grano', 'label' => 'Humedad del grano', 'weight' => 20, 'sub' => 'calidad', 'pass' => true, 'detail' => '13.6 % (máximo 14.5 %)', 'hint' => 'La humedad es apta para la entrega.'],
                    ['id' => 'temperatura_nucleo', 'label' => 'Temperatura del núcleo', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '22.8 °C (límite 25.0 °C)', 'hint' => 'Temperatura dentro del límite.'],
                    ['id' => 'stock_disponible', 'label' => 'Stock disponible', 'weight' => 15, 'sub' => 'almacenamiento', 'pass' => true, 'detail' => '140.00 tn en el silo', 'hint' => 'Hay grano para vender.'],
                ],
                '00000003-0000-4000-8002-000000000099',
            ],
        ];

        foreach ($resultados as [$siloId, $calculadoEn, $puntaje, $veredicto, $reglas, $clave]) {
            DB::table('resultados_indice_venta')->insert([
                'cuenta_id' => self::CUENTA_ID,
                'usuario_id' => self::USUARIO_ID,
                'silo_id' => $siloId,
                'puntaje' => $puntaje,
                'veredicto' => $veredicto,
                'reglas_aplicadas' => json_encode($reglas, JSON_UNESCAPED_UNICODE),
                'calculado_en' => $calculadoEn,
                'clave_idempotencia' => $clave,
            ]);
        }

        // [insumo, fecha, precio_usd, unidad, creado_en]
        $insumos = [
            [
                'urea',
                $hoy->subDays(1)->toDateString(),
                560.71,
                'tn',
                $h(1, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(2)->toDateString(),
                561.43,
                'tn',
                $h(2, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(3)->toDateString(),
                562.14,
                'tn',
                $h(3, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(4)->toDateString(),
                562.86,
                'tn',
                $h(4, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(5)->toDateString(),
                563.57,
                'tn',
                $h(5, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(6)->toDateString(),
                564.29,
                'tn',
                $h(6, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(8)->toDateString(),
                565.93,
                'tn',
                $h(8, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(9)->toDateString(),
                566.86,
                'tn',
                $h(9, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(10)->toDateString(),
                567.79,
                'tn',
                $h(10, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(11)->toDateString(),
                568.71,
                'tn',
                $h(11, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(12)->toDateString(),
                569.64,
                'tn',
                $h(12, '16:00:00'),
            ],
            [
                'urea',
                $hoy->subDays(13)->toDateString(),
                570.57,
                'tn',
                $h(13, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(1)->toDateString(),
                785.71,
                'tn',
                $h(1, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(2)->toDateString(),
                786.43,
                'tn',
                $h(2, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(3)->toDateString(),
                787.14,
                'tn',
                $h(3, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(4)->toDateString(),
                787.86,
                'tn',
                $h(4, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(5)->toDateString(),
                788.57,
                'tn',
                $h(5, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(6)->toDateString(),
                789.29,
                'tn',
                $h(6, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(8)->toDateString(),
                790.36,
                'tn',
                $h(8, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(9)->toDateString(),
                790.71,
                'tn',
                $h(9, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(10)->toDateString(),
                791.07,
                'tn',
                $h(10, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(11)->toDateString(),
                791.43,
                'tn',
                $h(11, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(12)->toDateString(),
                791.79,
                'tn',
                $h(12, '16:00:00'),
            ],
            [
                'pda',
                $hoy->subDays(13)->toDateString(),
                792.14,
                'tn',
                $h(13, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(1)->toDateString(),
                0.98,
                'litro',
                $h(1, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(2)->toDateString(),
                0.98,
                'litro',
                $h(2, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(3)->toDateString(),
                0.98,
                'litro',
                $h(3, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(4)->toDateString(),
                0.97,
                'litro',
                $h(4, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(5)->toDateString(),
                0.97,
                'litro',
                $h(5, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(6)->toDateString(),
                0.97,
                'litro',
                $h(6, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(8)->toDateString(),
                0.97,
                'litro',
                $h(8, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(9)->toDateString(),
                0.97,
                'litro',
                $h(9, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(10)->toDateString(),
                0.97,
                'litro',
                $h(10, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(11)->toDateString(),
                0.96,
                'litro',
                $h(11, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(12)->toDateString(),
                0.96,
                'litro',
                $h(12, '16:00:00'),
            ],
            [
                'gasoil',
                $hoy->subDays(13)->toDateString(),
                0.96,
                'litro',
                $h(13, '16:00:00'),
            ],
        ];

        DB::table('precios_insumos')->insert(array_map(fn($i) => [
            'insumo' => $i[0],
            'fecha' => $i[1],
            'precio_usd' => $i[2],
            'unidad' => $i[3],
            'fuente' => 'manual',
            'creado_por' => self::USUARIO_ID,
            'creado_en' => $i[4],
        ], $insumos));

        // [recurso, intentado_en, ok, detalle]
        $registros = [
            [
                'granos',
                $h(14, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(14, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(13, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(13, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(12, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(12, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(11, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(11, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(10, '06:00:05'),
                false,
                'Tiempo de espera agotado',
            ],
            [
                'granos',
                $h(10, '06:30:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(10, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(9, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(9, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(8, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(8, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(7, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(7, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(6, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(6, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(5, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(5, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(4, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(4, '06:00:07'),
                false,
                'Proveedor no disponible (HTTP 503)',
            ],
            [
                'divisas',
                $h(4, '06:30:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(3, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(3, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(2, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(2, '06:00:07'),
                true,
                '1 valores',
            ],
            [
                'granos',
                $h(1, '06:00:05'),
                true,
                '3 cotizaciones',
            ],
            [
                'divisas',
                $h(1, '06:00:07'),
                true,
                '1 valores',
            ],
        ];

        DB::table('registro_actualizaciones')->insert(array_map(fn($r) => [
            'recurso' => $r[0],
            'proveedor' => 'api',
            'intentado_en' => $r[1],
            'ok' => $r[2],
            'detalle' => $r[3],
        ], $registros));
    }
}
