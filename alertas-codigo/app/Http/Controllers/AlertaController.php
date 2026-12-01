<?php

namespace App\Http\Controllers;

use App\Models\Alerta;
use App\Support\Respuesta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AlertaController extends Controller
{
    /** Alertas por consulta del feed. */
    private const LOTE_FEED = 50;

    /** Escalados que se reenvían al abrir una conexión (cubre el intervalo entre una conexión y la siguiente). */
    private const VENTANA_ESCALADOS_SEGUNDOS = 30;

    /** Margen de solape entre consultas de escalados (desfase entre confirmación y lectura); los repetidos se descartan. */
    private const MARGEN_ESCALADOS_SEGUNDOS = 5;

    private function buscar(Request $request, int $id): Alerta
    {
        return Alerta::visiblesPara($request)->findOrFail($id); // ajena → 404
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'estado' => 'nullable|in:active,attended,resolved',
            'tipo' => 'nullable|in:moisture,silo_temp,no_rain,market,price_target',
            'desde_id' => 'nullable|integer|min:0',
        ]);

        $consulta = Alerta::visiblesPara($request);

        if ($estado = $request->query('estado')) {
            $consulta->where('estado', $estado);
        }

        if ($tipo = $request->query('tipo')) {
            $consulta->where('tipo', $tipo);
        }

        if ($request->filled('desde_id')) {
            $consulta->where('id', '>', (int) $request->query('desde_id'));
        }

        return Respuesta::paginado($consulta->orderByDesc('id')->paginate(Respuesta::porPagina($request)));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->buscar($request, $id));
    }

    public function atender(Request $request, int $id): JsonResponse
    {
        $alerta = $this->buscar($request, $id);

        if ($alerta->estado === 'resolved') {
            return Respuesta::error('transicion_invalida', 'La alerta ya está resuelta', 409);
        }

        if ($alerta->estado === 'active') {
            $alerta->update(['estado' => 'attended', 'atendida_en' => now()]);
            Log::info('Alerta atendida', ['alerta_id' => $alerta->id]);
        }

        return response()->json($alerta);
    }

    public function resolver(Request $request, int $id): JsonResponse
    {
        $alerta = $this->buscar($request, $id);

        if ($alerta->estado !== 'resolved') {
            $alerta->update(['estado' => 'resolved', 'resuelta_en' => now()]);
            Log::info('Alerta resuelta', ['alerta_id' => $alerta->id]);
        }

        return response()->json($alerta);
    }

    /**
     * Feed SSE: NOTIFICACIÓN, no registro histórico. La fuente de verdad es el estado persistido (GET /alertas).
     *
     * Mensajes:
     *  - `event: sync`             al abrir. Lleva `id: {cursor}` (fija el Last-Event-ID del cliente aunque no haya llegado
     *                              ninguna alerta, así una reconexión no salta a max(id) y no deja hueco) y
     *                              `{desde_id, ventana_escalados_s, servidor_en}`.
     *  - `event: alerta`           alerta NUEVA, con `id: {alerta.id}` (único que mueve el cursor Last-Event-ID).
     *  - `event: alerta_escalada`  alerta activa que subió de severidad; alerta completa y SIN `id:`: no toca el cursor.
     *                              Se reenvían los escalados de los últimos 30 s al abrir; sin duplicados en la conexión.
     *
     * Cursor de alertas nuevas: `Last-Event-ID` (cualquier valor numérico, incluido 0), o `desde_id` (> 0); sin ninguno,
     * solo las nuevas desde ahora (max(id) visible).
     */
    public function feed(Request $request): StreamedResponse
    {
        $uid = $request->attributes->get('usuario_id');
        $ultimo = $this->cursor($request);

        Log::info('Feed SSE abierto', ['usuario_id' => $uid, 'desde_id' => $ultimo]);

        return response()->stream(function () use ($request, $ultimo) {
            @set_time_limit(40);
            @ini_set('zlib.output_compression', '0');
            $inicio = time();

            echo "retry: 3000\n\n";
            echo "id: {$ultimo}\nevent: sync\ndata: " . json_encode([
                'desde_id' => $ultimo,
                'ventana_escalados_s' => self::VENTANA_ESCALADOS_SEGUNDOS,
                'servidor_en' => now()->toIso8601ZuluString(),
            ]) . "\n\n";
            $this->vaciar();

            $vistas = [];   // id → marca de escalado ya enviada en esta conexión
            $desde = now()->subSeconds(self::VENTANA_ESCALADOS_SEGUNDOS);

            while (time() - $inicio < 25 && ! connection_aborted()) {
                $ciclo = now();

                // Una sola consulta: alertas nuevas (id > cursor) o escaladas dentro de la ventana, por id ascendente.
                $cambios = Alerta::visiblesPara($request)
                    ->where(fn($w) => $w->where('id', '>', $ultimo)->orWhere('escalada_en', '>=', $desde))
                    ->orderBy('id')
                    ->limit(self::LOTE_FEED)
                    ->get();

                $enviado = false;

                foreach ($cambios as $alerta) {
                    $marca = $alerta->escalada_en?->format('Y-m-d H:i:s') ?? '';

                    if ($alerta->id > $ultimo) {
                        echo "id: {$alerta->id}\nevent: alerta\ndata: " . $alerta->toJson() . "\n\n";
                        $ultimo = $alerta->id;
                        $vistas[$alerta->id] = $marca;   // ya lleva su estado actual: no se repite como escalada
                        $enviado = true;

                        continue;
                    }

                    if (($vistas[$alerta->id] ?? null) === $marca) {
                        continue;   // este escalado ya se envió en esta conexión
                    }

                    $vistas[$alerta->id] = $marca;
                    echo "event: alerta_escalada\ndata: " . $alerta->toJson() . "\n\n";   // sin `id:`: no mueve Last-Event-ID
                    $enviado = true;
                }

                // Con el lote lleno puede quedar trabajo: no se adelanta la ventana para no perder escalados.
                if ($cambios->count() < self::LOTE_FEED) {
                    $desde = $ciclo->copy()->subSeconds(self::MARGEN_ESCALADOS_SEGUNDOS);
                }

                if (! $enviado) {
                    echo ": keep-alive\n\n";
                }

                $this->vaciar();
                sleep(2);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Punto de partida del feed. `Last-Event-ID` numérico manda (también "0", que envía el cliente tras un `sync` sin
     * alertas); después `desde_id` > 0; sin ninguno, max(id) de las alertas visibles (solo las nuevas desde ahora).
     */
    private function cursor(Request $request): int
    {
        $cabecera = trim((string) $request->header('Last-Event-ID', ''));

        if ($cabecera !== '' && ctype_digit($cabecera)) {
            return (int) $cabecera;
        }

        $desdeId = (int) $request->query('desde_id', 0);

        if ($desdeId > 0) {
            return $desdeId;
        }

        return (int) Alerta::visiblesPara($request)->max('id');
    }

    private function vaciar(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }

        flush();
    }
}
