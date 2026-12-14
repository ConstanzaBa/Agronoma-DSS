<?php

namespace Database\Seeders;

use App\Models\CodigoEstancia;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Dataset demo de Agrónoma DSS: parte de CAMPO (autoridad de cuenta, estancia, lotes y catálogo de cultivos).
 *
 * Ids coordinados (referencias lógicas hacia los otros servicios):
 *   cuenta_id 1 · administrador usuario_id 1 · empleado usuario_id 2 (empleados.id 1) · establecimiento_id 1
 *   lotes 1..4 · dispositivos 1..5 · tipos_cultivo: soja 1, maíz 2, trigo 3, girasol 4 (TiposCultivoSeeder)
 *
 * Todos los tiempos son relativos a now(). Sin datos aleatorios. La outbox (eventos_salida) queda vacía.
 * Asume base recién migrada (migrate:fresh --seed).
 */
class DemoSeeder extends Seeder
{
    private const CUENTA_ID = 1;
    private const ADMIN_ID = 1;
    private const EMPLEADO_USUARIO_ID = 2;
    private const ESTANCIA_ID = 1;

    /** Los otros servicios (Silos, Mercado, Alertas) usan estos ids de forma fija. */
    private const CULTIVOS = ['soja' => 1, 'maíz' => 2, 'trigo' => 3, 'girasol' => 4];

    /** 120 lecturas por sensor (15 días), una cada 3 horas; la última, 12 minutos antes de ejecutar el seeder. */
    private const LECTURAS = 120;
    private const SEPARACION_HORAS = 3;

    /** Humedad de suelo (%) por sensor, de la más vieja a la más reciente. Alertas usa los mismos valores. */
    private const HUMEDAD = [
        // Lote 1 · soja · optimal (>= 25)
        1 => [33.4, 33.1, 33.3, 32.9, 33.0, 32.6, 32.8, 32.5, 32.7, 32.3, 32.4, 32.1, 32.2, 31.9, 32.0, 31.7, 31.8, 31.6, 31.7, 31.4, 31.5, 31.3, 31.4, 31.2],
        // Lote 2 · maíz · warning (15 <= x < 25); cruza 25 en la lectura 11 (24,8)
        2 => [27.6, 27.3, 27.1, 26.8, 26.6, 26.2, 26.0, 25.7, 25.4, 25.2, 24.8, 24.5, 24.4, 24.0, 23.7, 23.5, 23.2, 22.9, 22.6, 22.4, 22.1, 21.9, 21.7, 21.4],
        // Lote 3 · trigo · critical (< 15); <25 desde la lectura 1 y cruza 15 en la lectura 20 (14,9)
        3 => [23.8, 23.4, 23.1, 22.7, 22.2, 21.8, 21.5, 21.0, 20.6, 20.1, 19.7, 19.2, 18.8, 18.3, 17.9, 17.3, 16.8, 16.2, 15.6, 14.9, 14.1, 13.6, 13.1, 12.6],
        // Lote 4 · girasol · optimal
        4 => [29.6, 29.5, 29.7, 29.4, 29.3, 29.5, 29.2, 29.0, 29.1, 28.9, 29.0, 28.8, 28.9, 28.7, 28.8, 28.6, 28.7, 28.5, 28.6, 28.4, 28.5, 28.3, 28.4, 28.4],
    ];

    /**
     * Histórico previo (96 lecturas = 12 días, 3 h entre lecturas) que precede a HUMEDAD. Empalma sin saltos con la
     * primera lectura de HUMEDAD y respeta las alertas: lote 1 baja de 25 en la lectura 45 y se recupera con la lluvia
     * del día -9; lote 2 nunca baja de 25 antes de HUMEDAD; lote 3 llega a 25,3 y cruza 25 con la 1.ª lectura de HUMEDAD.
     */
    private const HUMEDAD_PREVIA = [
        1 => [31.8, 31.7, 31.4, 31.2, 31.1, 31.0, 31.0, 30.8, 30.6, 30.3, 30.1, 30.0, 29.9, 29.9, 29.7, 29.5, 29.3, 29.1, 28.9, 28.9, 28.8, 28.6, 28.4, 28.2, 28.0, 27.8, 27.8, 27.7, 27.5, 27.3, 27.1, 26.9, 26.7, 26.7, 26.6, 26.4, 26.2, 26.0, 25.8, 25.7, 25.6, 25.5, 25.3, 25.1, 23.9, 23.6, 23.4, 23.2, 23.0, 29.4, 29.3, 29.1, 29.0, 29.0, 29.0, 29.0, 29.0, 28.8, 28.7, 28.6, 28.6, 28.7, 28.7, 28.6, 28.5, 28.4, 28.3, 28.3, 28.4, 28.4, 28.3, 28.2, 28.1, 28.0, 28.0, 28.0, 28.1, 28.0, 27.9, 27.8, 27.7, 27.7, 27.7, 27.7, 27.7, 27.6, 27.4, 27.4, 27.4, 27.4, 27.4, 27.4, 27.3, 27.2, 30.6, 32.9],
        2 => [30.8, 30.6, 30.5, 30.4, 30.4, 30.4, 30.3, 30.1, 29.9, 29.8, 29.7, 29.7, 29.7, 29.6, 29.4, 29.2, 29.1, 29.0, 29.0, 29.0, 28.9, 28.7, 28.5, 28.4, 28.3, 28.3, 28.3, 28.2, 28.0, 27.8, 27.7, 27.6, 27.6, 27.6, 27.5, 27.3, 27.1, 27.0, 26.9, 26.9, 26.8, 32.2, 32.1, 31.9, 31.7, 31.6, 31.6, 31.5, 31.4, 31.2, 31.0, 30.8, 30.8, 30.7, 30.7, 30.5, 30.3, 30.1, 30.0, 29.9, 29.8, 29.8, 29.6, 29.4, 29.2, 29.1, 29.0, 29.0, 28.9, 28.8, 28.6, 28.4, 28.2, 28.1, 28.1, 28.0, 27.9, 27.7, 27.5, 27.3, 27.3, 27.2, 27.1, 27.0, 26.8, 26.6, 26.5, 26.4, 26.3, 28.6, 28.5, 28.3, 28.1, 28.0, 27.9, 27.8],
        3 => [34.0, 33.8, 33.8, 33.8, 33.7, 33.6, 33.5, 33.3, 33.2, 33.1, 33.1, 33.1, 33.0, 32.8, 32.6, 32.5, 32.5, 32.5, 32.4, 32.3, 32.2, 32.0, 31.9, 31.8, 31.8, 31.8, 31.7, 31.5, 31.4, 31.2, 31.2, 31.2, 31.2, 31.1, 30.9, 30.7, 30.6, 30.6, 30.6, 30.5, 30.4, 30.2, 30.1, 30.0, 29.9, 29.9, 29.9, 29.8, 29.6, 29.4, 29.3, 29.3, 29.3, 29.2, 29.1, 29.0, 28.8, 28.7, 28.6, 28.6, 28.6, 28.5, 28.3, 28.2, 28.0, 28.0, 28.0, 28.0, 27.8, 27.7, 27.5, 27.4, 27.4, 27.4, 27.3, 27.2, 27.0, 26.9, 26.8, 26.7, 26.7, 26.7, 26.6, 26.4, 26.2, 26.1, 26.1, 26.1, 26.0, 25.9, 25.8, 25.6, 25.5, 25.4, 25.4, 25.3],
        4 => [31.4, 31.3, 31.2, 31.2, 31.1, 30.9, 30.7, 30.6, 30.6, 30.6, 30.5, 30.4, 30.3, 30.1, 30.0, 29.9, 29.9, 29.9, 29.8, 29.6, 29.4, 29.3, 29.2, 29.2, 29.1, 34.0, 33.9, 33.7, 33.6, 33.6, 33.6, 33.5, 33.4, 33.3, 33.1, 33.0, 32.9, 32.9, 32.9, 32.8, 32.6, 32.4, 32.3, 32.3, 32.3, 32.2, 32.1, 32.0, 31.8, 31.7, 31.6, 31.6, 31.6, 31.5, 31.3, 31.1, 31.0, 31.0, 31.0, 30.9, 30.8, 30.7, 30.5, 30.4, 30.4, 30.3, 30.3, 30.2, 30.0, 29.8, 29.7, 29.7, 29.7, 29.6, 29.5, 29.3, 29.2, 29.1, 29.1, 29.0, 28.9, 31.2, 31.1, 30.9, 30.8, 30.8, 30.8, 30.7, 30.6, 30.4, 30.2, 30.1, 30.1, 30.1, 30.0, 29.8],
    ];

    /** Lluvia (mm) que registró el sensor en el histórico previo: [sensor => [lectura (1..96) => mm]]. Coincide con registros_lluvia. */
    private const LLUVIA_LECTURA = [1 => [50 => 8.5], 2 => [42 => 14.5, 90 => 6.0], 3 => [], 4 => [26 => 11.5, 82 => 9.0]];

    public function run(): void
    {
        $this->verificarCatalogo();

        if (DB::table('cuentas')->exists()) {
            $this->command?->warn('DemoSeeder (Campo): ya hay cuentas; no se vuelve a sembrar.');

            return;
        }

        $ahora = CarbonImmutable::now()->startOfSecond();

        DB::transaction(function () use ($ahora) {
            $this->cuentaEmpleadoYCodigos($ahora);
            $this->lotes($ahora);
            $this->dispositivosYLecturas($ahora);
            $this->lluvia($ahora);
            $this->clima($ahora);
        });
    }

    /** Si el catálogo oficial cambió de orden, los ids que usan Silos/Mercado/Alertas dejarían de coincidir. */
    private function verificarCatalogo(): void
    {
        $catalogo = DB::table('tipos_cultivo')->pluck('id', 'nombre')->map(fn($id) => (int) $id)->all();

        foreach (self::CULTIVOS as $nombre => $id) {
            if (($catalogo[$nombre] ?? null) !== $id) {
                throw new RuntimeException("El catálogo de cultivos no coincide: '{$nombre}' debería tener id {$id}. Ejecutá TiposCultivoSeeder sobre una base recién migrada.");
            }
        }
    }

    private function cuentaEmpleadoYCodigos(CarbonImmutable $ahora): void
    {
        $creada = $ahora->subDays(60);

        // Plan 'pro' (config/planes.php): 5 estancias, 50 lotes, 100 sensores, 10 empleados.
        DB::table('cuentas')->insert([
            'id' => self::CUENTA_ID,
            'administrador_usuario_id' => self::ADMIN_ID,
            'plan' => 'pro',
            'estado' => 'activa',
            'creado_en' => $creada,
            'actualizado_en' => $creada,
        ]);

        DB::table('establecimientos_rurales')->insert([
            'id' => self::ESTANCIA_ID,
            'cuenta_id' => self::CUENTA_ID,
            'nombre' => 'Estancia La Esperanza',
            'zona_administrativa' => 'Pergamino, Buenos Aires',
            'latitud_centro' => -33.8950000,
            'longitud_centro' => -60.5730000,
            'zoom' => 14,
            'creado_en' => $creada,
            'actualizado_en' => $creada,
            'eliminado_en' => null,
        ]);

        $ingreso = $ahora->subDays(44);

        DB::table('empleados')->insert([
            'id' => 1,
            'cuenta_id' => self::CUENTA_ID,
            'usuario_id' => self::EMPLEADO_USUARIO_ID,
            'rol' => 'productor',                      // Empleado::ROLES
            'estado' => 'activo',
            'creado_en' => $ingreso,
            'actualizado_en' => $ingreso,
        ]);

        DB::table('asignaciones')->insert([
            'id' => 1,
            'empleado_id' => 1,
            'establecimiento_id' => self::ESTANCIA_ID,
            'estado' => 'activa',
            'creado_en' => $ingreso,
            'actualizado_en' => $ingreso,
        ]);

        DB::table('codigos_estancia')->insert([
            [   // el que usó la empleada para registrarse
                'id' => 1,
                'cuenta_id' => self::CUENTA_ID,
                'establecimiento_id' => self::ESTANCIA_ID,
                'codigo_hash' => CodigoEstancia::huella('AGR-DEM2-USAD-A7K3'), // solo se guarda la huella
                'estado' => 'usado',
                'empleado_id' => 1,
                'usado_en' => $ingreso,
                'expira_en' => $ingreso->addDays(7),
                'creado_en' => $ingreso->subDay(),
                'actualizado_en' => $ingreso,
            ],
            [   // activo y vigente 30 días desde que se ejecuta el seeder. Código para la demo: AGR-DEM2-ESTA-NCA9
                'id' => 2,
                'cuenta_id' => self::CUENTA_ID,
                'establecimiento_id' => self::ESTANCIA_ID,
                'codigo_hash' => CodigoEstancia::huella('AGR-DEM2-ESTA-NCA9'),
                'estado' => 'activo',
                'empleado_id' => null,
                'usado_en' => null,
                'expira_en' => $ahora->addDays(30),
                'creado_en' => $ahora->subHours(2),
                'actualizado_en' => $ahora->subHours(2),
            ],
        ]);
    }

    /** Rectángulo [lat, lng] (orden Leaflet) con esquina noroeste y tamaño en grados. */
    private function rectangulo(float $latNorte, float $lngOeste, float $dLat, float $dLng): array
    {
        return [
            [round($latNorte, 6), round($lngOeste, 6)],
            [round($latNorte, 6), round($lngOeste + $dLng, 6)],
            [round($latNorte - $dLat, 6), round($lngOeste + $dLng, 6)],
            [round($latNorte - $dLat, 6), round($lngOeste, 6)],
        ];
    }

    private function estado(float $humedad): string
    {
        // Misma regla que RecepcionLecturas::estado().
        if ($humedad < config('agrotech.humedad_critica')) {
            return 'critical';
        }

        return $humedad < config('agrotech.humedad_advertencia') ? 'warning' : 'optimal';
    }

    private function lotes(CarbonImmutable $ahora): void
    {
        $creado = $ahora->subDays(58);

        // [id, nombre, cultivo, variedad, ha, polígono, sensor]
        $lotes = [
            [1, 'Lote Norte', 'soja', 'DM 46i20', 48.50, $this->rectangulo(-33.8900, -60.5810, 0.0063, 0.0076), 1],
            [2, 'Lote Loma', 'maíz', 'DK 7210 VT3P', 62.00, $this->rectangulo(-33.8900, -60.5730, 0.0070, 0.0087), 2],
            [3, 'Lote Bajo', 'trigo', 'Baguette 680', 35.75, $this->rectangulo(-33.8975, -60.5810, 0.0055, 0.0064), 3],
            [4, 'Lote Este', 'girasol', 'ACA 884', 28.00, $this->rectangulo(-33.8975, -60.5730, 0.0050, 0.0055), 4],
        ];

        foreach ($lotes as [$id, $nombre, $cultivo, $variedad, $ha, $poligono, $sensor]) {
            $ultima = self::HUMEDAD[$sensor][array_key_last(self::HUMEDAD[$sensor])];

            DB::table('lotes')->insert([
                'id' => $id,
                'establecimiento_id' => self::ESTANCIA_ID,
                'nombre' => $nombre,
                'coordenadas' => json_encode($poligono),
                'superficie_ha' => $ha,
                'tipo_cultivo_id' => self::CULTIVOS[$cultivo],
                'variedad' => $variedad,
                'estado' => $this->estado($ultima),          // caché coherente con la última lectura
                'ultima_humedad_suelo_pct' => $ultima,
                'creado_en' => $creado,
                'actualizado_en' => $ahora->subMinutes(12)->addSeconds(4),
            ]);
        }
    }

    private function dispositivosYLecturas(CarbonImmutable $ahora): void
    {
        $creado = $ahora->subDays(55);
        $ultimaMedicion = $ahora->subMinutes(12);

        // [id, lote, nombre, lat, lng, activo]
        $dispositivos = [
            [1, 1, 'Sensor Lote Norte', -33.893150, -60.577200, true],
            [2, 2, 'Sensor Lote Loma', -33.893500, -60.569350, true],
            [3, 3, 'Sensor Lote Bajo', -33.900250, -60.577800, true],
            [4, 4, 'Sensor Lote Este', -33.900000, -60.570250, true],
            [5, 2, 'Sensor de reserva Loma', -33.894200, -60.571000, false],   // inactivo, sin lecturas
        ];

        foreach ($dispositivos as [$id, $lote, $nombre, $lat, $lng, $activo]) {
            $conLecturas = isset(self::HUMEDAD[$id]);

            DB::table('dispositivos')->insert([
                'id' => $id,
                'lote_id' => $lote,
                'nombre' => $nombre,
                'identificador_unico' => sprintf('a0000000-0000-4000-8000-%012d', $id),
                'latitud' => $lat,
                'longitud' => $lng,
                'activo' => $activo,
                'ultima_conexion_en' => $conLecturas ? $ultimaMedicion->addSeconds(4) : null,
                'ultima_secuencia' => $conLecturas ? self::LECTURAS : 0,
                'creado_en' => $creado,
                'actualizado_en' => $conLecturas ? $ultimaMedicion->addSeconds(4) : $creado,
            ]);
        }

        $filas = [];

        foreach (self::HUMEDAD as $dispositivoId => $recientes) {
            $serie = array_merge(self::HUMEDAD_PREVIA[$dispositivoId], $recientes);   // 96 previas + 24 recientes

            $loteId = $dispositivoId;   // sensores 1..4 pertenecen a los lotes 1..4

            foreach ($serie as $i => $humedad) {
                $secuencia = $i + 1;
                $medido = $ultimaMedicion->subHours(self::SEPARACION_HORAS * (self::LECTURAS - $secuencia));

                // Ciclo diario simple (hora local UTC-3): más calor y menos humedad de aire a media tarde.
                $horaLocal = ((int) $medido->format('G') + 21) % 24;
                $ciclo = sin(M_PI * ($horaLocal - 9) / 12);

                $filas[] = [
                    'dispositivo_id' => $dispositivoId,
                    'lote_id' => $loteId,
                    'secuencia' => $secuencia,
                    'humedad_suelo_pct' => $humedad,
                    'humedad_aire_pct' => round(60 - 18 * $ciclo + $dispositivoId, 2),
                    'temperatura_c' => round(19 + 7 * $ciclo + 0.3 * $dispositivoId, 2),
                    'precipitacion_mm' => self::LLUVIA_LECTURA[$dispositivoId][$secuencia] ?? 0,
                    'medido_en' => $medido,
                    'recibido_en' => $medido->addSeconds(4),
                ];
            }
        }

        foreach (array_chunk($filas, 100) as $grupo) {
            DB::table('lecturas_sensores')->insert($grupo);
        }
    }

    private function lluvia(CarbonImmutable $ahora): void
    {
        $hoy = $ahora->startOfDay();

        // [lote, días atrás, mm, usuario, observación]
        // Lote 3: última lluvia hace 17 días => "sin lluvia" >= 15 días (coherente con la alerta no_rain de Alertas).
        // Lote 1: lluvia hace 9 días (coherente con su alerta de humedad ya resuelta).
        $registros = [
            [1, 16, 22.00, 1, 'Tormenta de la noche'],
            [1, 9, 8.50, 2, 'Lluvia fina por la mañana'],
            [1, 3, 12.00, 1, 'Chaparrón de la tarde'],
            [2, 18, 20.00, 2, 'Lluvia pareja'],
            [2, 10, 14.50, 1, 'Lluvia por la noche'],
            [2, 4, 6.00, 2, 'Llovizna'],
            [3, 24, 10.00, 1, 'Lluvia por la tarde'],
            [3, 17, 4.50, 2, 'Llovizna corta'],
            [4, 12, 11.50, 1, 'Lluvia por la mañana'],
            [4, 5, 9.00, 2, 'Chaparrón'],
        ];

        $filas = [];

        foreach ($registros as $n => [$lote, $dias, $mm, $usuario, $observacion]) {
            $fecha = $hoy->subDays($dias);

            $filas[] = [
                'lote_id' => $lote,
                'usuario_id' => $usuario,
                'milimetros' => $mm,
                'fecha_registro' => $fecha->toDateString(),
                'observacion' => $observacion,
                'clave_idempotencia' => sprintf('00000001-0000-4000-8000-%012d', $n + 1),
                'creado_en' => $fecha->setTime(19, 0),
            ];
        }

        DB::table('registros_lluvia')->insert($filas);
    }

    private function clima(CarbonImmutable $ahora): void
    {
        // Últimas consultas guardadas de la estancia (el endpoint sirve la más reciente si el proveedor falla).
        $filas = [];

        foreach ([0 => [24.5, 58.0, 0.0, 14.2], 1 => [27.8, 46.0, 0.0, 17.5], 2 => [21.3, 71.0, 0.0, 9.8], 3 => [18.9, 80.0, 0.0, 7.4]] as $k => [$temp, $hum, $mm, $viento]) {
            $consulta = $ahora->subMinutes(20)->subHours(6 * $k);
            $dia = $consulta->startOfDay();

            $pronostico = [];

            foreach ([[27, 14, 0.0], [29, 15, 0.0], [31, 17, 2.4], [26, 16, 8.1], [24, 13, 0.0]] as $d => [$tmax, $tmin, $lluvia]) {
                $pronostico[] = [
                    'fecha' => $dia->addDays($d)->toDateString(),
                    'tmax' => $tmax,
                    'tmin' => $tmin,
                    'lluvia_mm' => $lluvia,
                ];
            }

            $filas[] = [
                'establecimiento_id' => self::ESTANCIA_ID,
                'consultado_en' => $consulta,
                'temperatura_c' => $temp,
                'humedad_pct' => $hum,
                'precipitacion_mm' => $mm,
                'viento_kmh' => $viento,
                'pronostico' => json_encode($pronostico),
                'fuente' => 'open-meteo',
            ];
        }

        DB::table('registros_clima')->insert($filas);
    }
}