<?php

namespace App\Models;

use App\Models\Concerns\FechasEs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Código de registro de un empleado en una estancia.
 *
 * DT-07: el código en claro NO se guarda. Solo se guarda `codigo_hash` (HMAC-SHA256 con la clave de la aplicación)
 * y el código se muestra una única vez, al generarlo. Si se pierde, se revoca y se genera otro.
 *
 * Estados guardados: activo | usado | revocado | vencido. Un código `activo` cuya fecha pasó ya no es utilizable:
 * `estadoEfectivo()` y los scopes lo tratan como `vencido` aunque la fila todavía diga `activo` (se materializa al
 * intentar usarlo, al revocarlo y con el comando `codigos:marcar-vencidos`).
 */
class CodigoEstancia extends Model
{
    use FechasEs;

    // Sin caracteres ambiguos (0/O, 1/I). 12 símbolos de 32 ≈ 60 bits de entropía.
    private const ALFABETO = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    protected $table = 'codigos_estancia';
    protected $fillable = ['cuenta_id', 'establecimiento_id', 'codigo_hash', 'estado', 'empleado_id', 'usado_en', 'expira_en'];
    protected $hidden = ['codigo_hash'];
    protected $casts = ['usado_en' => 'datetime', 'expira_en' => 'datetime'];

    public static function generar(): string
    {
        $texto = '';

        for ($i = 0; $i < 12; $i++) {
            $texto .= self::ALFABETO[random_int(0, strlen(self::ALFABETO) - 1)];
        }

        return 'AGR-' . substr($texto, 0, 4) . '-' . substr($texto, 4, 4) . '-' . substr($texto, 8, 4);
    }

    /**
     * Huella con la que se guarda y se busca un código (HMAC-SHA256 con APP_KEY). Recibe el código tal como lo
     * tipeó la persona y lo normaliza. Cambiar APP_KEY invalida los códigos activos (duran pocos días): se regeneran.
     */
    public static function huella(string $codigo): string
    {
        return hash_hmac('sha256', self::normalizar($codigo), (string) config('app.key'));
    }

    /** Fecha de vencimiento de un código que se genera ahora. */
    public static function nuevaExpiracion()
    {
        return now()->addDays(max(1, (int) config('agrotech.codigo_estancia_dias')));
    }

    /** Vencido o sin fecha de vencimiento (fail-closed). */
    public function vencido(): bool
    {
        return $this->expira_en === null || $this->expira_en->isPast();
    }

    /** Estado real: un `activo` que ya venció se informa como `vencido`. */
    public function estadoEfectivo(): string
    {
        return $this->estado === 'activo' && $this->vencido() ? 'vencido' : $this->estado;
    }

    /** Códigos realmente utilizables: activos y no vencidos. */
    public function scopeUtilizables(Builder $q): Builder
    {
        return $q->where('estado', 'activo')->where('expira_en', '>', now());
    }

    /** Códigos vencidos, estén ya marcados o solo vencidos por fecha. */
    public function scopeVencidos(Builder $q): Builder
    {
        return $q->where(function (Builder $w) {
            $w->where('estado', 'vencido')->orWhere(fn(Builder $x) => $x->where('estado', 'activo')->where(
                fn(Builder $y) => $y->whereNull('expira_en')->orWhere('expira_en', '<=', now())
            ));
        });
    }

    /** Materializa el estado `vencido` en los activos cuya fecha pasó. Idempotente; devuelve cuántos cambió. */
    public static function marcarVencidos(): int
    {
        return static::where('estado', 'activo')
            ->where(fn(Builder $q) => $q->whereNull('expira_en')->orWhere('expira_en', '<=', now()))
            ->update(['estado' => 'vencido']);
    }

    /** Admite minúsculas y espacios al tipear. */
    public static function normalizar(string $codigo): string
    {
        return strtoupper(trim($codigo));
    }
}
