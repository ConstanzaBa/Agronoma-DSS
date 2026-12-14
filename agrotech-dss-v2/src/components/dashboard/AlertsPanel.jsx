import {
  ArrowRight,
  BellRing,
  CheckCircle2,
  CloudRain,
  Droplet,
  Loader2,
  RotateCcw,
  TrendingUp,
  Warehouse,
} from "lucide-react";
import { useEffect, useState } from "react";
import { formatLoteMentions, resolveLoteNombre } from "../../api/alertas.js";
import { listEstablecimientos, listLotesDe } from "../../api/campo.js";
import { Card, monoLabel } from "./ui.jsx";

const tones = {
  critical: {
    bar: "bg-red-500",
    box: "border-red-200 bg-red-50 text-red-600 dark:border-red-500/40 dark:bg-red-500/10 dark:text-red-400",
    pill: "border-red-200 bg-red-50 text-red-700 dark:border-red-500/40 dark:bg-red-500/10 dark:text-red-300",
    cta: "bg-red-500 text-white hover:bg-red-600",
    hl: "text-red-500",
    dot: "bg-red-500",
    label: "Crítica",
    plural: "Críticas",
  },
  warning: {
    bar: "bg-amber-500",
    box: "border-amber-200 bg-amber-50 text-amber-600 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-400",
    pill: "border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-300",
    cta: "bg-amber-500 text-white hover:bg-amber-600",
    hl: "text-amber-500",
    dot: "bg-amber-500",
    label: "Advertencia",
    plural: "Advertencias",
  },
  info: {
    bar: "bg-sky-500",
    box: "border-sky-200 bg-sky-50 text-sky-600 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-400",
    pill: "border-sky-200 bg-sky-50 text-sky-700 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-300",
    cta: "bg-sky-500 text-white hover:bg-sky-600",
    hl: "text-sky-500",
    dot: "bg-sky-500",
    label: "Info",
    plural: "Info",
  },
};

export const SEVERITY_TONES = tones;

const icons = {
  moisture: Droplet,
  silo: Warehouse,
  market: TrendingUp,
  weather: CloudRain,
};

const agoText = (v) => (v === "NOW" ? "ahora" : `hace ${String(v).replace(/^-/, "")}`);

function Body({ text, hl, cls }) {
  if (!hl || !text.includes(hl)) return text;
  const [a, ...rest] = text.split(hl);
  return (
    <>
      {a}
      <b className={`font-semibold ${cls}`}>{hl}</b>
      {rest.join(hl)}
    </>
  );
}

const linkBtn =
  "text-xs font-semibold text-canopy-600 transition hover:text-canopy-900 hover:underline disabled:cursor-not-allowed disabled:opacity-50 disabled:no-underline dark:text-canopy-300 dark:hover:text-white";

/** Tarjeta de alerta (se usa en la franja del mapa y en Alert Feed). `compact` reduce el espacio para la franja superior. */
export function AlertCard({
  alert,
  attended = false,
  onAction,
  onReopen,
  onResolve,
  onDetail,
  showLabel = false,
  compact = false,
  busy = null,
  lotesById = {},
}) {
  const anyBusy = !!busy;
  const op = busy && busy.id === alert.id ? busy.op : null;
  const t = tones[alert.severity] ?? tones.info;
  const Icon = icons[alert.kind] ?? Droplet;
  const title = formatLoteMentions(alert.title ?? alert.titulo ?? "", lotesById);
  const text = formatLoteMentions(alert.text ?? alert.mensaje ?? "", lotesById);
  const done = attended || alert.resolved;

  return (
    <Card className={`relative flex min-w-0 flex-col overflow-hidden ${done ? "opacity-75" : ""}`}>
      <span className={`absolute inset-y-0 left-0 w-1 ${done ? "bg-green-500" : t.bar}`} aria-hidden />
      <div className={`flex min-w-0 flex-1 gap-3.5 ${compact ? "p-4 pl-5" : "p-5 pl-6"}`}>
        <span className={`grid shrink-0 place-items-center rounded-xl border ${compact ? "h-10 w-10" : "h-12 w-12"} ${t.box}`}>
          <Icon size={compact ? 18 : 20} />
        </span>
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
            {(showLabel || compact) && (
              <span className={`rounded-full border px-2 py-0.5 font-mono text-[10px] font-semibold uppercase tracking-wider ${t.pill}`}>
                {t.label}
              </span>
            )}
            {alert.ago && <span className="font-mono text-[11px] text-canopy-500 dark:text-canopy-400">{agoText(alert.ago)}</span>}
          </div>
          <h4 className={`mt-1.5 font-semibold leading-snug text-canopy-900 dark:text-white ${compact ? "text-[15px]" : "text-base"}`}>{title}</h4>
          <p className={`mt-1 leading-relaxed text-canopy-700 dark:text-canopy-200 ${compact ? "line-clamp-2 text-[13px]" : "text-sm"}`}>
            <Body text={text} hl={alert.hl} cls={t.hl} />
          </p>
        </div>
      </div>

      <div className={`flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-canopy-100 bg-canopy-50/60 dark:border-white/5 dark:bg-white/[0.02] ${compact ? "px-4 py-2.5 pl-5" : "px-5 py-3 pl-6"}`}>
        {alert.resolved ? (
          <span className="inline-flex items-center gap-1.5 text-sm font-semibold text-green-600 dark:text-green-400">
            <CheckCircle2 size={16} /> Resuelta
          </span>
        ) : attended ? (
          <>
            <span className="inline-flex items-center gap-1.5 text-sm font-semibold text-green-600 dark:text-green-400">
              <CheckCircle2 size={16} /> {alert.done ?? "Atendida"}
            </span>
            {onResolve && (
              <button onClick={onResolve} disabled={anyBusy} className={linkBtn}>
                {op === "resolve" ? "Resolviendo…" : "Resolver"}
              </button>
            )}
            {onReopen && (
              <button onClick={onReopen} className={`${linkBtn} inline-flex items-center gap-1`}>
                <RotateCcw size={12} /> Reabrir
              </button>
            )}
          </>
        ) : (
          <>
            <button
              onClick={onAction}
              disabled={anyBusy}
              aria-busy={op === "attend"}
              className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold shadow-sm transition disabled:cursor-not-allowed disabled:opacity-60 ${t.cta}`}
            >
              {op === "attend" ? (
                <>
                  <Loader2 size={13} className="animate-spin" /> Atendiendo…
                </>
              ) : (
                <>
                  {alert.action} <ArrowRight size={13} />
                </>
              )}
            </button>
            {onResolve && (
              <button onClick={onResolve} disabled={anyBusy} className={linkBtn}>
                {op === "resolve" ? "Resolviendo…" : "Resolver"}
              </button>
            )}
          </>
        )}
        {onDetail && (
          <button onClick={onDetail} className={`${linkBtn} ml-auto`}>
            Ver detalle
          </button>
        )}
      </div>
    </Card>
  );
}

/** Franja "Alertas activas": resumen por severidad + las pendientes más importantes. Va primero en el mapa. */
export default function AlertsPanel({
  alerts,
  attended,
  onAction,
  onSeeAll,
  busy = null,
  limit = 3,
}) {
  const [lotesById, setLotesById] = useState({});

  useEffect(() => {
    const ctrl = new AbortController();
    (async () => {
      try {
        const ests = await listEstablecimientos(ctrl.signal);
        const lotArrays = await Promise.all(
          ests.map((e) => listLotesDe(e.id, ctrl.signal).catch(() => [])),
        );
        if (ctrl.signal.aborted) return;
        const map = {};
        for (const lots of lotArrays) {
          for (const l of lots) {
            if (l?.id != null) map[l.id] = l.nombre;
          }
        }
        setLotesById(map);
      } catch {
        // Si falla la carga de lotes, se usa el fallback Lote #ID
      }
    })();
    return () => ctrl.abort();
  }, []);

  const pending = alerts.filter((a) => !attended[a.id]);
  const order = { critical: 0, warning: 1, info: 2 };
  const sorted = [...pending].sort((a, b) => (order[a.severity] ?? 3) - (order[b.severity] ?? 3));
  const shown = sorted.slice(0, limit);
  const count = (sev) => pending.filter((a) => a.severity === sev).length;

  return (
    <section aria-label="Alertas activas">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-3 px-1">
        <div className="flex flex-wrap items-center gap-3">
          <h3 className={`${monoLabel} !text-xs !tracking-[0.25em] flex items-center gap-2`}>
            <BellRing size={14} /> Alertas activas
          </h3>
          <div className="flex flex-wrap items-center gap-2">
            {["critical", "warning", "info"].map((sev) => {
              const n = count(sev);
              if (!n) return null;
              return (
                <span key={sev} className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 font-mono text-[11px] font-semibold ${tones[sev].pill}`}>
                  <span className={`h-1.5 w-1.5 rounded-full ${tones[sev].dot}`} /> {n} {tones[sev].plural.toLowerCase()}
                </span>
              );
            })}
          </div>
        </div>
        {pending.length > 0 && (
          <button
            onClick={onSeeAll}
            className="inline-flex items-center gap-1.5 font-mono text-xs font-semibold uppercase tracking-wider text-canopy-600 hover:underline dark:text-gold-300"
          >
            Ver todas ({pending.length}) <ArrowRight size={13} />
          </button>
        )}
      </div>

      {shown.length === 0 ? (
        <Card className="flex items-center gap-3 px-5 py-4 text-sm text-canopy-700 dark:text-canopy-200">
          <CheckCircle2 size={20} className="text-green-600 dark:text-green-400" />
          Todo en orden: no hay alertas pendientes.
        </Card>
      ) : (
        <div className="grid gap-4 md:grid-cols-2 2xl:grid-cols-3">
          {shown.map((a) => {
            const resolvedAlert = {
              ...a,
              loteNombre: resolveLoteNombre(a.lote_id, lotesById) ?? a.loteNombre ?? null,
              title: formatLoteMentions(a.title ?? a.titulo ?? "", lotesById),
              text: formatLoteMentions(a.text ?? a.mensaje ?? "", lotesById),
            };
            return (
              <AlertCard
                key={a.id}
                compact
                alert={resolvedAlert}
                busy={busy}
                lotesById={lotesById}
                onAction={() => onAction(a)}
              />
            );
          })}
        </div>
      )}
    </section>
  );
}
