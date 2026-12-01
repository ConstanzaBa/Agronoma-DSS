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
            'id' => $id, 'label' => $label, 'weight' => $peso, 'sub' => $sub, 'pass' => $pasa, 'detail' => $detalle, 'hint' => $pista,
        ];

        $margenOk = $margen > 0;
        $tendenciaOk = $precio > $promedio;
        $humedadOk = self::SILO_HUMEDAD_PCT <= self::SOJA_LIMITE_HUMEDAD;
        $temperaturaOk = self::SILO_TEMPERATURA_C <= self::SILO_LIMITE_C;
        $stockOk = self::SILO_STOCK_TN > 0;

        $reglas = [
            $regla('margen', 'Margen neto por ha', 25, 'mercado', $margenOk,
                sprintf('USD %d/ha a USD %d/tn', (int) round($margen), (int) round($precio)),
                $margenOk ? 'El margen cubre los costos.' : 'Con este precio el margen es negativo.'),
            $regla('tendencia_precio', 'Tendencia del precio', 25, 'mercado', $tendenciaOk,
                sprintf('USD %.2f hoy vs USD %.2f de promedio en 30 días', $precio, $promedio),
                $tendenciaOk ? 'El precio está por encima de su promedio.' : 'El precio está por debajo de su promedio: conviene esperar.'),
            $regla('humedad_grano', 'Humedad del grano', 20, 'calidad', $humedadOk,
                sprintf('%.1f %% (máximo %.1f %%)', self::SILO_HUMEDAD_PCT, self::SOJA_LIMITE_HUMEDAD),
                $humedadOk ? 'La humedad es apta para la entrega.' : 'Grano húmedo: puede tener descuentos o no ser recibido.'),
            $regla('temperatura_nucleo', 'Temperatura del núcleo', 15, 'almacenamiento', $temperaturaOk,
                sprintf('%.1f °C (límite %.1f °C)', self::SILO_TEMPERATURA_C, self::SILO_LIMITE_C),
                $temperaturaOk ? 'Temperatura dentro del límite.' : 'El grano se está calentando: conviene vender o ventilar.'),
            $regla('stock_disponible', 'Stock disponible', 15, 'almacenamiento', $stockOk,
                sprintf('%.2f tn en el silo', self::SILO_STOCK_TN),
                $stockOk ? 'Hay grano para vender.' : 'El silo está vacío.'),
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
}
