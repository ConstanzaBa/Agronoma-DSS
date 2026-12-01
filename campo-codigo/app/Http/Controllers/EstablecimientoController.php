<?php

namespace App\Http\Controllers;

use App\Models\Asignacion;
use App\Models\CodigoEstancia;
use App\Models\Dispositivo;
use App\Models\Empleado;
use App\Models\Establecimiento;
use App\Models\Lote;
use App\Models\RegistroClima;
use App\Support\RequestId;
use App\Support\Respuesta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class EstablecimientoController extends Controller
{
    private function reglas(): array
    {
        return [
            'nombre' => 'required|string|max:120',
            'zona_administrativa' => 'nullable|string|max:150',
            'latitud_centro' => 'required|numeric|between:-90,90',
            'longitud_centro' => 'required|numeric|between:-180,180',
            'zoom' => 'nullable|integer|between:1,22',
        ];
    }

    private function buscar(Request $request, int $id): Establecimiento
    {
        return Establecimiento::delContexto($this->contexto($request))->findOrFail($id);
    }

    public function index(Request $request): JsonResponse
    {
        $pagina = Establecimiento::delContexto($this->contexto($request))
            ->orderBy('nombre')
            ->paginate(Respuesta::porPagina($request));

        return Respuesta::paginado($pagina);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglas());
        $datos['zoom'] = $datos['zoom'] ?? 13;
        $contexto = $this->contexto($request);

        // Cupo y alta en una transacción corta, serializada por cuenta (B-10).
        $est = $this->conCupo($request, 'estancias', fn() => Establecimiento::create($datos + ['cuenta_id' => $contexto->cuentaId]));

        if ($est instanceof JsonResponse) {
            return $est;
        }

        Log::info('Establecimiento creado', ['id' => $est->id, 'cuenta_id' => $contexto->cuentaId]);

        return response()->json($est, 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->buscar($request, $id));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $est = $this->buscar($request, $id);
        $datos = $request->validate($this->reglas());
        $datos['zoom'] = $datos['zoom'] ?? $est->zoom;
        $est->fill($datos);
        $cambioUbicacion = $est->isDirty(['latitud_centro', 'longitud_centro']);
        $est->save();

        if ($cambioUbicacion) {
            // El historial de clima es de la ubicación anterior: se descarta para que el respaldo «último dato guardado»
            // (cuando Open-Meteo falla) no sirva clima de otro lugar. Ningún endpoint expone ese historial.
            $descartados = RegistroClima::where('establecimiento_id', $est->id)->delete();
            Log::info('Establecimiento con nuevas coordenadas: clima anterior descartado', ['id' => $est->id, 'registros_clima' => $descartados]);
        }

        Log::info('Establecimiento editado', ['id' => $est->id]);

        return response()->json($est);
    }

    /**
     * Baja de la estancia (borrado lógico, sin borrar datos de negocio). Primero se coordina con Auth, con los mismos
     * endpoints internos que ya usan la baja de empleado y el borrado de lote: se desactiva a los empleados activos de la
     * estancia y se revocan los tokens de los sensores de sus lotes. Si Auth no confirma alguna llamada, no se cambia
     * nada en Campo (503 servicio_no_disponible); ambas operaciones son idempotentes, así que reintentar es seguro.
     * Con Auth confirmado, en una sola transacción: baja lógica de la estancia, códigos `activo` → `revocado`,
     * empleados → `baja`, asignaciones activas → `inactiva` y sensores → inactivos. Lotes, lecturas y demás datos
     * históricos se conservan.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $est = $this->buscar($request, $id);

        $empleados = Empleado::where('cuenta_id', $est->cuenta_id)
            ->where('estado', 'activo')
            ->whereHas('asignaciones', fn($q) => $q->where('estado', 'activa')->where('establecimiento_id', $est->id))
            ->pluck('usuario_id', 'id')
            ->all();
        $dispositivoIds = Dispositivo::whereIn('lote_id', Lote::where('establecimiento_id', $est->id)->select('id'))->pluck('id')->all();

        try {
            foreach ($empleados as $usuarioId) {
                $this->desactivarUsuario((int) $usuarioId);
            }
            $this->revocarTokens($dispositivoIds);
        } catch (Throwable $e) {
            Log::error('No se dio de baja la estancia: Auth no confirmó la desactivación de empleados o la revocación de tokens', [
                'id' => $id,
                'error' => $e->getMessage(),
            ]);

            return Respuesta::error('servicio_no_disponible', 'No se pudo dar de baja la estancia; reintentá', 503);
        }

        $revocados = DB::transaction(function () use ($est, $empleados, $dispositivoIds) {
            $n = CodigoEstancia::where('establecimiento_id', $est->id)->where('estado', 'activo')->update(['estado' => 'revocado']);
            Empleado::whereIn('id', array_keys($empleados))->update(['estado' => 'baja']);
            Asignacion::where('establecimiento_id', $est->id)->where('estado', 'activa')->update(['estado' => 'inactiva']);
            foreach (array_chunk($dispositivoIds, 500) as $grupo) {
                Dispositivo::whereIn('id', $grupo)->update(['activo' => false]);
            }
            $est->delete();

            return $n;
        });

        Log::info('Establecimiento dado de baja (borrado lógico)', [
            'id' => $id,
            'codigos_revocados' => $revocados,
            'empleados_dados_de_baja' => count($empleados),
            'sensores_desactivados' => count($dispositivoIds),
        ]);

        return response()->json(['mensaje' => 'Establecimiento eliminado']);
    }

    /** Lanza si Auth no confirma (mismo endpoint y criterio que EmpleadoController::baja). */
    private function desactivarUsuario(int $usuarioId): void
    {
        $r = Http::withHeaders(['X-Gateway-Secret' => config('agrotech.gateway_secret'), 'Accept' => 'application/json'] + RequestId::cabeceras())
            ->timeout(3)
            ->post(rtrim((string) config('agrotech.auth_url'), '/') . "/api/v1/interno/usuarios/{$usuarioId}/desactivar");

        if (! $r->successful()) {
            throw new \RuntimeException('auth respondió ' . $r->status());
        }
    }

    /** @param int[] $dispositivoIds  Lanza si Auth no confirma (mismo endpoint y criterio que LoteController). Sin ids no llama. */
    private function revocarTokens(array $dispositivoIds): void
    {
        foreach (array_chunk($dispositivoIds, 500) as $grupo) {
            $r = Http::withHeaders(['X-Gateway-Secret' => config('agrotech.gateway_secret'), 'Accept' => 'application/json'] + RequestId::cabeceras())
                ->timeout(3)
                ->post(rtrim((string) config('agrotech.auth_url'), '/') . '/api/v1/interno/tokens/dispositivo/revocar', ['dispositivo_ids' => $grupo]);

            if (! $r->successful()) {
                throw new \RuntimeException('auth respondió ' . $r->status());
            }
        }
    }
}
