import { useState } from "react";
import { Panel as Card, COLOR, Esquina, Etiqueta, Pastilla } from "../ui.jsx";
import { FICHAS, HERRAMIENTA, OBJETIVOS } from "../config.js";
import { metaTexto, valorKpi } from "../formato.js";

const DETALLES = [["descripcion", "Descripción"], ["decision", "Decisión asociada"], ["horizonte", "Horizonte temporal"], ["indicadores", "Indicadores"], ["fuente", "Fuente"], ["frecuencia", "Frecuencia"], ["unidad", "Unidad"]];

function Severidad({ brechas }) {
  if (!brechas) return null;
  return (
    <div className="flex flex-wrap items-center gap-1.5 text-xs">
      <span className="text-canopy-600 dark:text-canopy-300">Si no cumple (distancia a la meta):</span>
      {brechas[0] > 0 && <Etiqueta color={COLOR.vig}>leve hasta {brechas[0]}</Etiqueta>}
      <Etiqueta color={COLOR.med}>medio hasta {brechas[1]}</Etiqueta>
      <Etiqueta color={COLOR.crit}>crítico por encima</Etiqueta>
    </div>
  );
}

function Ficha({ id, f, k, modo }) {
  return (
    <details open={modo.abrir} className="group rounded-xl border border-canopy-200/80 bg-white dark:border-white/10 dark:bg-[#0f1b2c]">
      <summary className="grid cursor-pointer list-none grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-0.5 px-3 py-2.5 [&::-webkit-details-marker]:hidden">
        <span aria-hidden="true" className="text-xs transition group-open:rotate-90">▸</span>
        <span className="min-w-0">
          <span className="block truncate text-sm font-semibold">{id} · {f.nombre}</span>
          <span className="block text-[11px] text-canopy-600 dark:text-canopy-300">{f.meta ? "KPI" : "Indicador de apoyo"} · {f.tipo} · {metaTexto(f)}</span>
        </span>
        <span className="flex items-center gap-2">
          {k && <strong className="text-sm tabular-nums">{valorKpi(k)}</strong>}
          {k && <Pastilla estado={k.estado} />}
        </span>
      </summary>
      <div className="space-y-3 border-t border-canopy-100 px-4 py-3 text-sm dark:border-white/5">
        {f.titulo && <p className="text-xs text-canopy-600 dark:text-canopy-300">{f.titulo}</p>}
        <div>
          <p className="text-[11px] font-bold uppercase tracking-wider text-canopy-600 dark:text-canopy-300">Cálculo</p>
          <p className="mt-1 rounded-lg bg-canopy-50 px-3 py-2 font-mono text-[13px] dark:bg-white/5">{f.formula}</p>
        </div>
        <Severidad brechas={f.brechas} />
        <dl className="grid gap-x-6 gap-y-2 sm:grid-cols-2">
          {DETALLES.map(([c, t]) => (
            <div key={c} className={c === "descripcion" || c === "decision" ? "sm:col-span-2" : ""}>
              <dt className="text-[11px] font-bold uppercase tracking-wider text-canopy-600 dark:text-canopy-300">{t}</dt>
              <dd>{f[c]}</dd>
            </div>
          ))}
        </dl>
      </div>
    </details>
  );
}

export default function Fichas({ t }) {
  const [modo, setModo] = useState({ n: 0, abrir: false });
  return (
    <div className="space-y-5">
      <div className="relative flex flex-wrap items-center justify-between gap-3 rounded-xl border border-canopy-200/80 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-[#0f1b2c]">
        <Esquina />
        <p className="min-w-0 flex-1">{HERRAMIENTA} <strong>Todas las metas y umbrales son metas propuestas</strong>, pendientes de validación por la operación: no son valores históricos ni compromisos aprobados.</p>
        <span className="flex gap-2 text-xs">
          <button type="button" onClick={() => setModo({ n: modo.n + 1, abrir: true })} className="rounded-lg border border-canopy-200 px-3 py-1.5 dark:border-white/10">Expandir fichas</button>
          <button type="button" onClick={() => setModo({ n: modo.n + 1, abrir: false })} className="rounded-lg border border-canopy-200 px-3 py-1.5 dark:border-white/10">Plegar fichas</button>
        </span>
      </div>
      {OBJETIVOS.map((o) => {
        const est = t.objetivos.find((x) => x.id === o.id)?.estado ?? "insuficiente";
        return (
          <section key={o.id} className="space-y-2">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
              <h2 className="text-base font-bold">{o.id.replace("O", "Objetivo ")}. {o.nombre}</h2>
              <Pastilla estado={est} />
            </div>
            <p className="text-xs text-canopy-700/80 dark:text-canopy-200/70">{o.smart}</p>
            <div className="grid gap-2 xl:grid-cols-2">
              {Object.entries(FICHAS)
                .filter(([id]) => id.split(".")[0] === o.id.slice(1))
                .map(([id, f]) => <Ficha key={`${id}-${modo.n}`} id={id} f={f} k={t.kpis[id]} modo={modo} />)}
            </div>
          </section>
        );
      })}
    </div>
  );
}
