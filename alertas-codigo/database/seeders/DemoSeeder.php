<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Dataset demo de Agrónoma DSS: parte de ALERTAS.
 *
 * Referencias lógicas (sin FK entre servicios):
 *   cuenta_id 1 · establecimiento_id 1 · usuario_id 1 (administrador)
 *   lotes 1..3 (Campo) · silos 1..2 (Silos) · tipo_cultivo_id: soja 1, maíz 2, trigo 3 (catálogo de Campo)
 *
 * Forma de las alertas = la que produce GeneradorAlertas con eventos v2: lote/silo/mercado llevan
 * usuario_id NULL (destinatario = toda la cuenta y la estancia); la alerta de objetivo de precio va al
 * usuario dueño del objetivo, sin estancia. Los números salen de los otros seeders demo:
 *   - Campo: humedad del suelo (lote 2 cruza 25 con 24,8; lote 3 cruza 25 con 23,8 y 15 con 14,9; último 12,6),
 *     última lluvia del lote 3 hace 17 días.
 *   - Mercado: índice de venta del silo 1 = 100/100 (sell); soja hoy = USD 331,50.
 * Los instantes son relativos a now().
 *
 * eventos_procesados y orden_eventos quedan vacíos, para poder probar el procesamiento real.
 */
class DemoSeeder extends Seeder
{
    private const CUENTA_ID = 1;
    private const ESTANCIA_ID = 1;
    private const ADMIN_ID = 1;

    private const SOJA = 1;
    private const MAIZ = 2;
    private const TRIGO = 3;

    /** Precio de la soja que deja sembrado Mercado (hoy). */
    private const SOJA_HOY_USD = 331.50;

    public function run(): void
    {
        if (DB::table('alertas')->exists() || DB::table('objetivos_precio')->exists()) {
            $this->command?->warn('DemoSeeder (Alertas): ya hay alertas u objetivos; no se vuelve a sembrar.');

            return;
        }

        $ahora = CarbonImmutable::now()->startOfSecond();

        DB::transaction(function () use ($ahora) {
            $this->alertas($ahora);
            $this->objetivos($ahora);
        });
    }

    private function regla(string $tipo, string $severidad): int
    {
        $id = DB::table('reglas_alerta')->where('tipo', $tipo)->where('severidad', $severidad)->value('id');

        if ($id === null) {
            throw new RuntimeException("Falta la regla {$tipo}/{$severidad}: ReglasAlertaSeeder debe ejecutarse antes.");
        }

        return (int) $id;
    }

    private function json(array $datos): string
    {
        return json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function iso(CarbonImmutable $t): string
    {
        return $t->utc()->toIso8601String();
    }

    private function alertas(CarbonImmutable $ahora): void
    {
        $hoy = $ahora->startOfDay();
        $humedad = fn(float $h, float $umbral) => sprintf('La humedad del suelo es %.1f %% (umbral: menos de %.1f %%).', $h, $umbral);

        // Lecturas de Campo: la lectura i (1..24) se midió a las  ahora - 12 min - 3 h * (24 - i); se recibe 4 s después.
        $lectura = fn(int $i) => $ahora->subMinutes(12)->subHours(3 * (24 - $i));

        $alertas = [];

        // 1) Humedad baja en el lote 1 hace 9 días; la lluvia del día la normalizó. RESUELTA.
        $t = $hoy->subDays(9)->setTime(6, 10);
        $alertas[] = [
            'tipo' => 'moisture',
            'severidad' => 'warning',
            'lote_id' => 1,
            'silo_id' => null,
            'titulo' => 'Humedad baja en el lote #1',
            'mensaje' => $humedad(23.9, 25.0),
            'datos' => ['humedad_suelo_pct' => 23.9, 'umbral' => 25.0, 'medido_en' => $this->iso($t->subMinutes(1))],
            'estado' => 'resolved',
            'activada_en' => $t,
            'atendida_en' => $t->addHours(2),
            'resuelta_en' => $t->addHours(26),
        ];

        // 2) Temperatura alta en el silo 2 (silobolsa de maíz) hace 8 días; ventilado y normalizado. RESUELTA.
        $t = $hoy->subDays(8)->setTime(15, 30);
        $alertas[] = [
            'tipo' => 'silo_temp',
            'severidad' => 'warning',
            'lote_id' => null,
            'silo_id' => 2,
            'titulo' => 'Temperatura alta en el silo #2',
            'mensaje' => sprintf('El núcleo del silo está a %.1f °C (límite: %.1f °C).', 27.1, 25.0),
            'datos' => ['temperatura_nucleo_c' => 27.1, 'temperatura_limite_c' => 25.0],
            'estado' => 'resolved',
            'activada_en' => $t,
            'atendida_en' => $t->addHour(),
            'resuelta_en' => $t->addHours(19),
        ];

        // 3) Humedad del lote 3: nació como warning con la lectura 1 (23,8) y escaló a critical con la lectura 20 (14,9). ACTIVA.
        $alertas[] = [
            'tipo' => 'moisture',
            'severidad' => 'critical',
            'lote_id' => 3,
            'silo_id' => null,
            'titulo' => 'Humedad crítica en el lote #3',
            'mensaje' => $humedad(14.9, 15.0),
            'datos' => ['humedad_suelo_pct' => 14.9, 'umbral' => 15.0, 'medido_en' => $this->iso($lectura(20))],
            'estado' => 'active',
            'activada_en' => $lectura(1)->addSeconds(4),
            'atendida_en' => null,
            'resuelta_en' => null,
            'escalada_en' => $lectura(20)->addSeconds(4),   // escaló de warning a critical con la lectura 20
        ];

        // 4) Sin lluvia en el lote 3: el aviso saltó a los 15 días (hoy ya van 17). ACTIVA.
        $alertas[] = [
            'tipo' => 'no_rain',
            'severidad' => 'warning',
            'lote_id' => 3,
            'silo_id' => null,
            'titulo' => 'Sin lluvia hace 15 días en el lote #3',
            'mensaje' => 'El lote #3 lleva 15 días sin lluvia registrada (aviso desde los 15 días).',
            'datos' => ['dias_sin_lluvia' => 15, 'dias_minimos' => 15],
            'estado' => 'active',
            'activada_en' => $ahora->subHours(48),
            'atendida_en' => null,
            'resuelta_en' => null,
        ];

        // 5) Humedad del lote 2: cruzó 25 con la lectura 11 (24,8). ACTIVA.
        $alertas[] = [
            'tipo' => 'moisture',
            'severidad' => 'warning',
            'lote_id' => 2,
            'silo_id' => null,
            'titulo' => 'Humedad baja en el lote #2',
            'mensaje' => $humedad(24.8, 25.0),
            'datos' => ['humedad_suelo_pct' => 24.8, 'umbral' => 25.0, 'medido_en' => $this->iso($lectura(11))],
            'estado' => 'active',
            'activada_en' => $lectura(11)->addSeconds(4),
            'atendida_en' => null,
            'resuelta_en' => null,
        ];

        // 6) Objetivo de precio de la soja alcanzado (USD 331,50 >= 330,00). ATENDIDA. Va al usuario dueño del objetivo.
        $t = $ahora->subHours(6);
        $alertas[] = [
            'tipo' => 'price_target',
            'severidad' => 'info',
            'lote_id' => null,
            'silo_id' => null,
            'usuario_id' => self::ADMIN_ID,
            'establecimiento_id' => null,
            'titulo' => 'La soja superó USD 330,00',
            'mensaje' => sprintf('El precio llegó a USD %s por tonelada (tu objetivo: USD %s).', number_format(self::SOJA_HOY_USD, 2, ',', '.'), number_format(330.00, 2, ',', '.')),
            'datos' => ['tipo_cultivo_id' => self::SOJA, 'objetivo_id' => 1, 'precio' => self::SOJA_HOY_USD, 'moneda' => 'USD'],
            'estado' => 'attended',
            'activada_en' => $t,
            'atendida_en' => $t->addMinutes(40),
            'resuelta_en' => null,
        ];

        // 7) Índice de venta del silo 1: 100/100, vender (mismo resultado que el sembrado en Mercado). ACTIVA.
        $alertas[] = [
            'tipo' => 'market',
            'severidad' => 'info',
            'lote_id' => null,
            'silo_id' => 1,
            'titulo' => 'Buen momento para vender (silo #1)',
            'mensaje' => 'El índice de venta del silo #1 es 100/100 y el veredicto es vender.',
            'datos' => ['puntaje' => 100, 'veredicto' => 'sell'],
            'estado' => 'active',
            'activada_en' => $ahora->subHours(2)->addSeconds(1),
            'atendida_en' => null,
            'resuelta_en' => null,
        ];

        // Histórico de 15 días (silo 2, objetivo de precio, índice de venta de los silos 1 y 2).
        foreach ($this->historico($hoy, $ahora) as $extra) {
            $alertas[] = $extra;
        }

        // Ids en orden cronológico de activación.
        usort($alertas, fn($a, $b) => $a['activada_en'] <=> $b['activada_en']);

        $filas = [];

        foreach ($alertas as $i => $a) {
            $filas[] = [
                'id' => $i + 1,
                'cuenta_id' => self::CUENTA_ID,
                'establecimiento_id' => array_key_exists('establecimiento_id', $a) ? $a['establecimiento_id'] : self::ESTANCIA_ID,
                'usuario_id' => $a['usuario_id'] ?? null,    // contrato v2: null = toda la cuenta o estancia
                'regla_id' => $this->regla($a['tipo'], $a['severidad']),
                'tipo' => $a['tipo'],
                'severidad' => $a['severidad'],
                'lote_id' => $a['lote_id'],
                'silo_id' => $a['silo_id'],
                'titulo' => $a['titulo'],
                'mensaje' => $a['mensaje'],
                'datos' => $this->json($a['datos']),
                'estado' => $a['estado'],
                'activada_en' => $a['activada_en'],
                'atendida_en' => $a['atendida_en'],
                'resuelta_en' => $a['resuelta_en'],
                'escalada_en' => $a['escalada_en'] ?? null,
            ];
        }

        DB::table('alertas')->insert($filas);
    }

    private function objetivos(CarbonImmutable $ahora): void
    {
        // [cultivo, moneda, dirección, umbral, activo, último disparo, creado hace (días)]
        // Con los precios de hoy de Mercado: soja 331,50 USD (cumple), maíz 186.715 ARS (no cumple), trigo 207,40 USD (no cumple).
        $objetivos = [
            [self::SOJA, 'USD', 'sube', 330.00, true, $ahora->subHours(6), 20],   // disparó la alerta de precio (enfriamiento de 24 h)
            [self::MAIZ, 'ARS', 'baja', 170000.00, true, null, 12],
            [self::TRIGO, 'USD', 'sube', 215.00, true, null, 7],
        ];

        $filas = [];

        foreach ($objetivos as $i => [$cultivo, $moneda, $direccion, $umbral, $activo, $disparo, $hace]) {
            $creado = $ahora->subDays($hace);

            $filas[] = [
                'id' => $i + 1,
                'cuenta_id' => self::CUENTA_ID,
                'usuario_id' => self::ADMIN_ID,
                'tipo_cultivo_id' => $cultivo,
                'moneda' => $moneda,
                'direccion' => $direccion,
                'umbral' => $umbral,
                'activo' => $activo,
                'ultimo_disparo_en' => $disparo,
                'creado_en' => $creado,
                'actualizado_en' => $disparo ?? $creado,
            ];
        }

        DB::table('objetivos_precio')->insert($filas);
    }

    /**
     * Alertas históricas coherentes con los otros seeders (mismas reglas que GeneradorAlertas::emitir: una activa por
     * tipo y entidad):
     *  - silo_temp silo 2 (días -13/-12): 25,6 °C y 25,2 °C sobre el límite; resuelta al medir 24,0 °C.
     *  - price_target soja (día -3): USD 332.05 >= 330,00.
     *  - market silos 1 y 2: una alerta por cada veredicto `sell` de Mercado cuando no había otra activa del silo.
     * Los episodios de humedad y de falta de lluvia ya están en el seeder base (lotes 1, 2 y 3).
     */
    private function historico(CarbonImmutable $hoy, CarbonImmutable $ahora): array
    {
        $h = fn(int $d, string $hms) => $hoy->subDays($d)->setTimeFromTimeString($hms);
        $a = fn(int $s) => $ahora->subSeconds($s);

        return [
            ['tipo' => 'silo_temp', 'severidad' => 'warning', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura alta en el silo #2', 'mensaje' => 'El núcleo del silo está a 25.6 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 25.6, 'temperatura_limite_c' => 25.0], 'estado' => 'resolved', 'activada_en' => $h(13, '15:30:00'), 'atendida_en' => $h(13, '18:30:00'), 'resuelta_en' => $h(12, '11:30:00')],
            ['tipo' => 'price_target', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => null, 'usuario_id' => 1, 'establecimiento_id' => null, 'titulo' => 'La soja superó USD 330,00', 'mensaje' => 'El precio llegó a USD 332,05 por tonelada (tu objetivo: USD 330,00).', 'datos' => ['tipo_cultivo_id' => 1, 'objetivo_id' => 1, 'precio' => 332.05, 'moneda' => 'USD'], 'estado' => 'attended', 'activada_en' => $h(3, '15:00:03'), 'atendida_en' => $h(3, '18:00:03'), 'resuelta_en' => null],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #1', 'mensaje' => 'El núcleo del silo está a 31.2 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 31.2, 'temperatura_limite_c' => 25.0], 'estado' => 'resolved', 'activada_en' => $h(14, '10:20:00'), 'atendida_en' => $h(14, '13:20:00'), 'resuelta_en' => $h(13, '06:20:00')],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #1', 'mensaje' => 'El núcleo del silo está a 31.0 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 31.0, 'temperatura_limite_c' => 25.0], 'estado' => 'resolved', 'activada_en' => $h(13, '19:00:00'), 'atendida_en' => $h(13, '23:00:00'), 'resuelta_en' => $h(12, '13:00:00')],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #1', 'mensaje' => 'El núcleo del silo está a 32.4 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 32.4, 'temperatura_limite_c' => 25.0], 'estado' => 'resolved', 'activada_en' => $h(11, '16:45:00'), 'atendida_en' => $h(10, '22:45:00'), 'resuelta_en' => $h(9, '20:45:00')],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #1', 'mensaje' => 'El núcleo del silo está a 30.8 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 30.8, 'temperatura_limite_c' => 25.0], 'estado' => 'resolved', 'activada_en' => $h(8, '08:10:00'), 'atendida_en' => $h(8, '14:10:00'), 'resuelta_en' => $h(7, '14:10:00')],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #1', 'mensaje' => 'El núcleo del silo está a 33.1 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 33.1, 'temperatura_limite_c' => 25.0], 'estado' => 'resolved', 'activada_en' => $h(5, '13:00:00'), 'atendida_en' => $h(4, '03:00:00'), 'resuelta_en' => $h(3, '05:00:00')],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #1', 'mensaje' => 'El núcleo del silo está a 31.7 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 31.7, 'temperatura_limite_c' => 25.0], 'estado' => 'attended', 'activada_en' => $h(2, '09:35:00'), 'atendida_en' => $h(2, '11:35:00'), 'resuelta_en' => null],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #2', 'mensaje' => 'El núcleo del silo está a 30.6 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 30.6, 'temperatura_limite_c' => 25.0], 'estado' => 'resolved', 'activada_en' => $h(10, '07:50:00'), 'atendida_en' => $h(10, '16:50:00'), 'resuelta_en' => $h(9, '09:50:00')],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #2', 'mensaje' => 'El núcleo del silo está a 31.9 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 31.9, 'temperatura_limite_c' => 25.0], 'estado' => 'resolved', 'activada_en' => $h(6, '18:20:00'), 'atendida_en' => $h(5, '22:20:00'), 'resuelta_en' => $h(3, '06:20:00')],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #2', 'mensaje' => 'El núcleo del silo está a 34.0 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 34.0, 'temperatura_limite_c' => 25.0], 'estado' => 'resolved', 'activada_en' => $h(3, '11:15:00'), 'atendida_en' => $h(3, '16:15:00'), 'resuelta_en' => $h(2, '09:15:00')],
            ['tipo' => 'silo_temp', 'severidad' => 'critical', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Temperatura crítica en el silo #2', 'mensaje' => 'El núcleo del silo está a 32.2 °C (límite: 25.0 °C).', 'datos' => ['temperatura_nucleo_c' => 32.2, 'temperatura_limite_c' => 25.0], 'estado' => 'attended', 'activada_en' => $h(1, '08:40:00'), 'atendida_en' => $h(1, '19:40:00'), 'resuelta_en' => null],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #1)', 'mensaje' => 'El índice de venta del silo #1 es 80/100 y el veredicto es vender.', 'datos' => ['puntaje' => 80, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(14, '09:00:01'), 'atendida_en' => $h(14, '12:00:01'), 'resuelta_en' => $h(12, '15:00:01')],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #1)', 'mensaje' => 'El índice de venta del silo #1 es 80/100 y el veredicto es vender.', 'datos' => ['puntaje' => 80, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(11, '09:00:01'), 'atendida_en' => $h(11, '14:00:01'), 'resuelta_en' => $h(10, '15:00:01')],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #1)', 'mensaje' => 'El índice de venta del silo #1 es 100/100 y el veredicto es vender.', 'datos' => ['puntaje' => 100, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(9, '09:00:01'), 'atendida_en' => $h(9, '11:00:01'), 'resuelta_en' => $h(5, '13:00:01')],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #1)', 'mensaje' => 'El índice de venta del silo #1 es 100/100 y el veredicto es vender.', 'datos' => ['puntaje' => 100, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(4, '09:00:01'), 'atendida_en' => $h(4, '13:00:01'), 'resuelta_en' => $h(3, '11:00:01')],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 1, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #1)', 'mensaje' => 'El índice de venta del silo #1 es 100/100 y el veredicto es vender.', 'datos' => ['puntaje' => 100, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(2, '09:00:01'), 'atendida_en' => $h(2, '15:00:01'), 'resuelta_en' => $a(14400)],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #2)', 'mensaje' => 'El índice de venta del silo #2 es 100/100 y el veredicto es vender.', 'datos' => ['puntaje' => 100, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(14, '09:00:01'), 'atendida_en' => $h(14, '12:00:01'), 'resuelta_en' => $h(12, '01:00:01')],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #2)', 'mensaje' => 'El índice de venta del silo #2 es 85/100 y el veredicto es vender.', 'datos' => ['puntaje' => 85, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(12, '09:00:01'), 'atendida_en' => $h(12, '12:00:01'), 'resuelta_en' => $h(10, '15:00:01')],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #2)', 'mensaje' => 'El índice de venta del silo #2 es 100/100 y el veredicto es vender.', 'datos' => ['puntaje' => 100, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(9, '09:00:01'), 'atendida_en' => $h(9, '14:00:01'), 'resuelta_en' => $h(8, '15:00:01')],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #2)', 'mensaje' => 'El índice de venta del silo #2 es 85/100 y el veredicto es vender.', 'datos' => ['puntaje' => 85, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(7, '09:00:01'), 'atendida_en' => $h(7, '11:00:01'), 'resuelta_en' => $h(3, '13:00:01')],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #2)', 'mensaje' => 'El índice de venta del silo #2 es 100/100 y el veredicto es vender.', 'datos' => ['puntaje' => 100, 'veredicto' => 'sell'], 'estado' => 'resolved', 'activada_en' => $h(2, '09:00:01'), 'atendida_en' => $h(2, '13:00:01'), 'resuelta_en' => $h(1, '11:00:01')],
            ['tipo' => 'market', 'severidad' => 'info', 'lote_id' => null, 'silo_id' => 2, 'usuario_id' => null, 'establecimiento_id' => 1, 'titulo' => 'Buen momento para vender (silo #2)', 'mensaje' => 'El índice de venta del silo #2 es 100/100 y el veredicto es vender.', 'datos' => ['puntaje' => 100, 'veredicto' => 'sell'], 'estado' => 'active', 'activada_en' => $a(7199), 'atendida_en' => null, 'resuelta_en' => null],
        ];
    }
}
