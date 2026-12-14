import { Droplet, Loader2, CloudOff, ShieldCheck, Thermometer, TrendingUp, Target } from "lucide-react";
import { normParametros } from "../../api/alertas.js";
import { useReglas } from "../../hooks/useAlertConfig.js";
import { SEVERIDADES, TIPOS_REGLA } from "./EntityFormModal.jsx";
import { Card, monoLabel } from "./ui.jsx";

const label = (list, v) => list.find((x) => x.v === v)?.l ?? v;
const SEV_CLS = {
  critical: "border-red-200 bg-red-50 text-red-700 dark:border-red-500/40 dark:bg-red-500/10 dark:text-red-300",
  warning: "border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-300",
  info: "border-sky-200 bg-sky-50 text-sky-700 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-300",
};
const ICONS = { moisture: Droplet, silo_temp: Thermometer, no_rain: CloudOff, market: TrendingUp, price_target: Target };

const paramText = (v) => (Array.isArray(v) ? v.join(", ") : String(v));

/**
 * Reglas de alerta: SOLO LECTURA para admin y empleado.
 * Son reglas globales del sistema (el backend rechaza cualquier alta o cambio con 403 reglas_globales).
 */
export default function RulesView() {
  const { items, loading, error, reload } = useReglas();
  const activas = items.filter((r) => r.activa).length;

  return (
    <div>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="flex max-w-2xl items-start gap-2 text-sm text-canopy-700 dark:text-canopy-200">
          <ShieldCheck size={17} className="mt-0.5 shrink-0 text-green-600 dark:text-green-400" />
          Condiciones que generan alertas. Son reglas globales del sistema y no se modifican desde tu cuenta.
        </p>
        {items.length > 0 && (
          <div className="flex gap-2 font-mono text-[11px] font-semibold uppercase tracking-wider">
            <span className="rounded-full border border-canopy-200 px-3 py-1 text-canopy-700 dark:border-white/15 dark:text-canopy-200">{items.length} reglas</span>
            <span className="rounded-full border border-green-200 bg-green-50 px-3 py-1 text-green-700 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-300">{activas} activas</span>
          </div>
        )}
      </div>

      <div className="mt-5">
        {loading && items.length === 0 && (
          <p className="flex items-center gap-2 font-mono text-sm text-canopy-600 dark:text-canopy-300">
            <Loader2 size={15} className="animate-spin" /> Cargando reglas…
          </p>
        )}
        {error && (
          <Card className="p-6 text-sm text-red-600 dark:text-red-400">
            {error}
            <button onClick={reload} className="ml-3 font-semibold text-canopy-600 hover:underline dark:text-gold-300">
              Reintentar
            </button>
          </Card>
        )}
        {!loading && !error && items.length === 0 && (
          <Card className="p-8 text-center">
            <p className="text-sm text-canopy-700 dark:text-canopy-200">No hay reglas de alerta configuradas.</p>
          </Card>
        )}

        <div className="grid gap-4 md:grid-cols-2">
          {items.map((r) => {
            const Icon = ICONS[r.tipo] ?? ShieldCheck;
            const params = Object.entries(normParametros(r.parametros));
            return (
              <Card key={r.id} className={`flex flex-col p-5 ${r.activa ? "" : "opacity-70"}`}>
                <div className="flex items-start gap-3">
                  <span className="grid h-11 w-11 shrink-0 place-items-center rounded-xl border border-canopy-200 bg-canopy-50 text-canopy-700 dark:border-white/10 dark:bg-white/5 dark:text-canopy-200">
                    <Icon size={19} />
                  </span>
                  <div className="min-w-0 flex-1">
                    <h4 className="font-semibold leading-snug text-canopy-900 dark:text-white">{label(TIPOS_REGLA, r.tipo)}</h4>
                    <div className="mt-1.5 flex flex-wrap items-center gap-2">
                      <span className={`rounded-full border px-2 py-0.5 font-mono text-[10px] font-semibold uppercase tracking-wider ${SEV_CLS[r.severidad] ?? SEV_CLS.info}`}>
                        {label(SEVERIDADES, r.severidad)}
                      </span>
                      <span className={`inline-flex items-center gap-1.5 font-mono text-[10px] font-semibold uppercase tracking-wider ${r.activa ? "text-green-600 dark:text-green-400" : "text-canopy-500 dark:text-canopy-400"}`}>
                        <span className={`h-1.5 w-1.5 rounded-full ${r.activa ? "bg-green-500" : "bg-canopy-400"}`} />
                        {r.activa ? "Activa" : "Inactiva"}
                      </span>
                    </div>
                  </div>
                </div>

                <div className="mt-4 border-t border-canopy-100 pt-3 dark:border-white/5">
                  <p className={monoLabel}>Parámetros</p>
                  {params.length === 0 ? (
                    <p className="mt-2 text-sm text-canopy-500 dark:text-canopy-400">Sin parámetros.</p>
                  ) : (
                    <dl className="mt-2 grid grid-cols-2 gap-x-4 gap-y-2">
                      {params.map(([k, v]) => (
                        <div key={k} className="min-w-0">
                          <dt className="truncate font-mono text-[10px] uppercase tracking-wider text-canopy-500 dark:text-canopy-400">{k.replace(/_/g, " ")}</dt>
                          <dd className="truncate text-sm font-semibold text-canopy-900 dark:text-white">{paramText(v)}</dd>
                        </div>
                      ))}
                    </dl>
                  )}
                </div>
              </Card>
            );
          })}
        </div>
      </div>
    </div>
  );
}
