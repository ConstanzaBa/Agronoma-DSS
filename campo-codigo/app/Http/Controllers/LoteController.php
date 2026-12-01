<?php

namespace App\Http\Controllers;

use App\Models\Establecimiento;
use App\Models\Lote;
use App\Support\Respuesta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\RequestId;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class LoteController extends Controller
{
    private function reglas(): array
    {
        return [
            'nombre' => 'required|string|max:120',
            'coordenadas' => 'required|array|min:3',
            'coordenadas.*' => 'array|size:2',
            'coordenadas.*.*' => 'numeric',
            'superficie_ha' => 'required|numeric|gt:0',
            'tipo_cultivo_id' => 'nullable|integer|exists:tipos_cultivo,id',
            'variedad' => 'nullable|string|max:80',
        ];
    }

    private function buscar(Request $request, int $id): Lote
    {
        return Lote::delContexto($this->contexto($request))->findOrFail($id);
    }

    public function index(Request $request, int $id): JsonResponse
    {
        $est = Establecimiento::delContexto($this->contexto($request))->findOrFail($id);

        return Respuesta::paginado($est->lotes()->orderBy('nombre')->paginate(Respuesta::porPagina($request)));
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $est = Establecimiento::delContexto($this->contexto($request))->findOrFail($id);

        $datos = $request->validate($this->reglas());

        // Cupo y alta en una transacción corta, serializada por cuenta (B-10).
        $lote = $this->conCupo($request, 'lotes', fn() => $est->lotes()->create($datos));

        if ($lote instanceof JsonResponse) {
            return $lote;
        }

        Log::info('Lote creado', ['id' => $lote->id, 'establecimiento_id' => $est->id]);

        return response()->json($lote, 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->buscar($request, $id)->load('dispositivos'));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $lote = $this->buscar($request, $id);
        $lote->update($request->validate($this->reglas()));
        Log::info('Lote editado', ['id' => $lote->id]);

        return response()->json($lote);
    }

    /**
     * El borrado del lote elimina en cascada sus sensores. Primero se revocan en Auth los tokens de esos sensores
     * y solo si Auth confirma se borra (un único DELETE, sin transacción abierta durante la llamada HTTP).
     * Así nunca queda un token válido apuntando a un sensor inexistente. Si Auth no confirma (error o timeout
     * incierto) no se borra nada: la revocación es idempotente, y reintentar es seguro.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $lote = $this->buscar($request, $id);
        $dispositivoIds = $lote->dispositivos()->pluck('id')->all();

        try {
            $this->revocarTokens($dispositivoIds);
        } catch (Throwable $e) {
            Log::error('No se eliminó el lote: Auth no confirmó la revocación de los tokens de sus sensores', [
                'id' => $id,
                'error' => $e->getMessage(),
            ]);

            return Respuesta::error(
                'servicio_no_disponible',
                'No se pudo eliminar el lote; reintentá. Si no vas a eliminarlo, regenerá los tokens de sus sensores: pudieron quedar revocados.',
                503
            );
        }

        try {
            $lote->delete();
        } catch (Throwable $e) {
            Log::error('Falló el borrado del lote después de revocar los tokens de sus sensores', [
                'id' => $id,
                'error' => $e->getMessage(),
            ]);

            return Respuesta::error(
                'error_interno',
                'No se pudo eliminar el lote; reintentá. Si no vas a eliminarlo, regenerá los tokens de sus sensores: ya fueron revocados.',
                500
            );
        }

        Log::info('Lote dado de baja (con sus sensores y lecturas)', ['id' => $id, 'tokens_revocados_de' => count($dispositivoIds)]);

        return response()->json(['mensaje' => 'Lote eliminado']);
    }

    /** @param int[] $dispositivoIds  Lanza si Auth no confirma la revocación. */
    private function revocarTokens(array $dispositivoIds): void
    {
        foreach (array_chunk($dispositivoIds, 500) as $grupo) {
            $r = Http::withHeaders([
                'X-Gateway-Secret' => config('agrotech.gateway_secret'),
                'Accept' => 'application/json',
            ] + RequestId::cabeceras())->timeout(3)->post(
                rtrim((string) config('agrotech.auth_url'), '/') . '/api/v1/interno/tokens/dispositivo/revocar',
                ['dispositivo_ids' => $grupo]
            );

            if (! $r->successful()) {
                throw new \RuntimeException('auth respondió ' . $r->status());
            }
        }
    }

    public function todos(Request $request): JsonResponse
    {
        $request->validate(['establecimiento_id' => 'nullable|integer|min:1']);
        $consulta = Lote::delContexto($this->contexto($request));

        if ($request->filled('establecimiento_id')) {
            $consulta->where('establecimiento_id', (int) $request->query('establecimiento_id'));
        }

        return Respuesta::paginado($consulta->orderBy('nombre')->paginate(Respuesta::porPagina($request)));
    }
}
