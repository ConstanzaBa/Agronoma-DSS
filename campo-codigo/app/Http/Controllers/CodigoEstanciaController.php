<?php

namespace App\Http\Controllers;

use App\Models\CodigoEstancia;
use App\Models\Establecimiento;
use App\Support\Respuesta;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Códigos de registro de empleados. Solo el administrador de la cuenta (ver rutas). */
class CodigoEstanciaController extends Controller
{
    /**
     * POST /establecimientos/{id}/codigos: estancia propia y vigente; ajena o dada de baja → 404.
     * Es la única respuesta que trae el código en claro: en la base solo queda su huella.
     */
    public function store(Request $request, int $id): JsonResponse
    {
        $contexto = $this->contexto($request);
        $est = Establecimiento::delContexto($contexto)->findOrFail($id);

        for ($intento = 0; ; $intento++) {
            try {
                $plano = CodigoEstancia::generar();
                $codigo = CodigoEstancia::create([
                    'cuenta_id' => $contexto->cuentaId,
                    'establecimiento_id' => $est->id,
                    'codigo_hash' => CodigoEstancia::huella($plano),
                    'estado' => 'activo',
                    'expira_en' => CodigoEstancia::nuevaExpiracion(),
                ]);
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($intento >= 3) {
                    throw $e;
                }
            }
        }

        Log::info('Código de estancia generado', ['id' => $codigo->id, 'establecimiento_id' => $est->id]);

        return response()->json($this->armar($codigo) + [
            'codigo' => $plano,
            'aviso' => 'Guardalo ahora: no se vuelve a mostrar',
        ], 201);
    }

    /** GET /codigos?estado=activo|usado|revocado|vencido. `activo` solo incluye los que todavía se pueden usar. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['estado' => 'nullable|in:activo,usado,revocado,vencido']);
        $consulta = CodigoEstancia::where('cuenta_id', $this->contexto($request)->cuentaId);

        match ($request->query('estado')) {
            'activo' => $consulta->utilizables(),
            'vencido' => $consulta->vencidos(),
            'usado', 'revocado' => $consulta->where('estado', $request->query('estado')),
            default => null,
        };

        $pagina = $consulta->orderByDesc('id')->paginate(Respuesta::porPagina($request));
        $pagina->setCollection($pagina->getCollection()->map(fn($c) => $this->armar($c)));

        return Respuesta::paginado($pagina);
    }

    /**
     * DELETE /codigos/{id}: revoca un código activo. Idempotente: uno ya revocado o vencido se devuelve tal cual
     * (un vencido no pasa a revocado); uno usado no se revoca.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $codigo = CodigoEstancia::where('cuenta_id', $this->contexto($request)->cuentaId)->findOrFail($id);

        if ($codigo->estado === 'usado') {
            return Respuesta::error('conflicto', 'El código ya fue usado', 409);
        }

        if ($codigo->estado === 'activo') {
            if ($codigo->vencido()) {
                $codigo->update(['estado' => 'vencido']);
            } else {
                $codigo->update(['estado' => 'revocado']);
                Log::info('Código de estancia revocado', ['id' => $codigo->id]);
            }
        }

        return response()->json($this->armar($codigo));
    }

    /** Nunca incluye el código: solo `store` lo devuelve, una vez, junto a esta estructura. */
    private function armar(CodigoEstancia $c): array
    {
        $estado = $c->estadoEfectivo();

        return [
            'id' => $c->id,
            'establecimiento_id' => $c->establecimiento_id,
            'estado' => $estado,
            'empleado_id' => $c->empleado_id,
            'usado_en' => $c->usado_en?->toIso8601String(),
            'expira_en' => $c->expira_en?->toIso8601String(),
            'vencido' => $estado === 'vencido',
            'creado_en' => $c->creado_en?->toIso8601String(),
        ];
    }
}
