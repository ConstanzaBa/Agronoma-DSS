import { useMemo, useState } from "react";
import { Calculator, Loader2, Plus, RefreshCw } from "lucide-react";
import { Card, monoLabel } from "./ui.jsx";
import SeriesChart from "./SeriesChart.jsx";
import { INSUMOS } from "./EntityFormModal.jsx";
import { useListado, useRecurso } from "../../hooks/useMercadoDatos.js";
import { getIndiceHistorial, getMargen, getSupuestos, listCotizaciones, listDivisas, listInsumos, getCotizacionUltima, getDivisaUltima } from "../../api/mercado.js";

const nf = (n, d = 2) => Number(n).toLocaleString("es-AR", { maximumFractionDigits: d });
const day = (v) => String(v ?? "").slice(0, 10);
const inputCls =
  "rounded-lg border border-canopy-300 bg-white px-3 py-2 text-sm text-canopy-900 outline-none focus:border-orange-400 dark:border-white/15 dark:bg-[#0b1522] dark:text-white";
const btnPrimary =
  "inline-flex items-center gap-2 rounded-lg bg-orange-500 px-4 py-2.5 text-sm font-bold text-white shadow-md transition hover:bg-orange-600 disabled:opacity-60";
const btnGhost =
  "inline-flex items-center gap-2 rounded-lg border border-canopy-300 px-3 py-2 text-sm font-semibold text-canopy-800 hover:bg-canopy-100 dark:border-white/15 dark:text-canopy-100 dark:hover:bg-white/5";

function Field({ label, children }) {
  return (
    <label className="flex flex-col gap-1 font-mono text-[11px] uppercase tracking-widest text-canopy-700 dark:text-canopy-200">
      {label}
      {children}
    </label>
  );
}

export function EmptyAction({ text, action, onAction, icon: Icon = Plus }) {
  return (
    <div className="mt-4 rounded-xl border border-dashed border-canopy-300 p-5 text-center dark:border-white/15">
      <p className="text-sm text-canopy-700 dark:text-canopy-200">{text}</p>
      {onAction && (
        <button onClick={onAction} className={`${btnPrimary} mt-3`}>
          <Icon size={16} /> {action}
        </button>
      )}
    </div>
  );
}

const Status = ({ loading, error, onRetry }) =>
  loading ? (
    <p className="mt-4 flex items-center gap-2 font-mono text-sm text-canopy-600 dark:text-canopy-300">
      <Loader2 size={15} className="animate-spin" /> Cargando…
    </p>
  ) : error ? (
    <p role="alert" className="mt-4 text-sm text-red-600 dark:text-red-400">
      {error}{" "}
      <button onClick={onRetry} className="font-semibold underline">Reintentar</button>
    </p>
  ) : null;

/** Última cotización/divisa vigente (endpoint /ultima). 404 sin_datos → null. */
function Ultima({ fetcher, id, tick, children, empty }) {
  const { data, loading, error, notFound } = useRecurso(fetcher, id ?? "all", tick);
  if (loading) return <p className="mt-3 font-mono text-xs text-canopy-600 dark:text-canopy-300">Consultando vigente…</p>;
  if (error) return <p className="mt-3 text-xs text-red-600 dark:text-red-400">{error}</p>;
  if (notFound || !data) return <p className="mt-3 font-mono text-xs text-canopy-600 dark:text-canopy-300">{empty}</p>;
  return children(Array.isArray(data) ? data : [data]);
}

function Chip({ label, value, sub }) {
  return (
    <div className="rounded-xl border border-canopy-200 bg-canopy-50/80 px-4 py-3 dark:border-white/10 dark:bg-white/[0.03]">
      <p className="font-mono text-[10px] uppercase tracking-wider text-canopy-600 dark:text-canopy-300">{label}</p>
      <p className="mt-1 text-lg font-bold text-canopy-900 dark:text-white">{value}</p>
      {sub && <p className="font-mono text-[10px] text-canopy-500 dark:text-canopy-400">{sub}</p>}
    </div>
  );
}

function ListTable({ cols, rows, items }) {
  return (
    <div className="mt-4 overflow-x-auto">
      <table className="w-full min-w-[480px] text-left text-sm">
        <thead>
          <tr className="font-mono text-[11px] uppercase tracking-wider text-canopy-600 dark:text-canopy-300">
            {cols.map((c, i) => (
              <th key={c} className={`py-2 pr-3 font-medium ${i >= cols.length - 1 && cols.length > 2 ? "text-right" : ""}`}>{c}</th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-canopy-100 dark:divide-white/10">
          {items.map((it, i) => (
            <tr key={it.id ?? i} className="text-canopy-900 dark:text-white">
              {rows(it).map((c, j) => (
                <td key={j} className={`py-2.5 pr-3 ${j >= cols.length - 1 && cols.length > 2 ? "text-right font-mono" : j === 0 ? "font-mono text-xs" : ""}`}>{c}</td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

const rangeKey = (f) => ({ desde: f.desde || undefined, hasta: f.hasta || undefined });

/** Filtros desde/hasta + extras */
function Filters({ f, setF, children, onApply }) {
  return (
    <div className="mt-4 flex flex-wrap items-end gap-3">
      {children}
      <Field label="Desde">
        <input type="date" value={f.desde} max={f.hasta || undefined} onChange={(e) => setF({ ...f, desde: e.target.value })} className={inputCls} />
      </Field>
      <Field label="Hasta">
        <input type="date" value={f.hasta} min={f.desde || undefined} onChange={(e) => setF({ ...f, hasta: e.target.value })} className={inputCls} />
      </Field>
      {(f.desde || f.hasta) && (
        <button onClick={() => setF({ ...f, desde: "", hasta: "" })} className={btnGhost}>Limpiar fechas</button>
      )}
      {onApply}
    </div>
  );
}

const Header = ({ title, sub, onNew, newLabel, onReload }) => (
  <div className="flex flex-wrap items-start justify-between gap-3">
    <div>
      <h3 className={monoLabel}>{title}</h3>
      {sub && <p className="mt-1 text-sm text-canopy-700 dark:text-canopy-200">{sub}</p>}
    </div>
    <div className="flex gap-2">
      <button onClick={onReload} aria-label="Actualizar" className={btnGhost}><RefreshCw size={15} /></button>
      {onNew && <button onClick={onNew} className={btnPrimary}><Plus size={16} /> {newLabel}</button>}
    </div>
  </div>
);

/* ---------- Selector "otro cultivo" (cotizaciones y margen) ---------- */
function OtroCultivo({ tipos, enUso, titulo, ayuda, children }) {
  const [sel, setSel] = useState("");
  const usados = new Set(enUso.map((t) => String(t.id)));
  const otros = tipos.filter((t) => !usados.has(String(t.id)));
  const tipo = otros.find((t) => String(t.id) === sel) ?? null;
  if (otros.length === 0) return null;
  return (
    <div className="space-y-5">
      <Card className="min-w-0 p-5">
        <div className="flex flex-wrap items-end justify-between gap-4">
          <div>
            <h3 className={monoLabel}>{titulo}</h3>
            <p className="mt-1 text-sm text-canopy-700 dark:text-canopy-200">{ayuda}</p>
          </div>
          <Field label="Cultivo">
            <select value={sel} onChange={(e) => setSel(e.target.value)} className={`${inputCls} min-w-[220px] capitalize`}>
              <option value="">Elegí un cultivo…</option>
              {otros.map((t) => <option key={t.id} value={t.id}>{t.nombre}</option>)}
            </select>
          </Field>
        </div>
      </Card>
      {tipo && children(tipo)}
    </div>
  );
}

const CultivoTitle = ({ tipo, enUso = true, sub }) => (
  <div className="min-w-0">
    <h3 className="flex items-center gap-2 text-lg font-bold capitalize text-canopy-900 dark:text-white">
      {tipo.nombre}
      {enUso && <span className="rounded-full border border-green-200 bg-green-50 px-2 py-0.5 font-mono text-[10px] font-semibold uppercase tracking-wider text-green-700 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-300">En tu campo</span>}
    </h3>
    {sub && <p className="mt-0.5 font-mono text-[11px] uppercase tracking-wider text-canopy-600 dark:text-canopy-300">{sub}</p>}
  </div>
);

/* ---------- Cotizaciones ---------- */
function CotizacionCard({ tipo, enUso = true, version, onNew }) {
  const [f, setF] = useState({ desde: "", hasta: "" });
  const cultivo = String(tipo.id);
  const { items, loading, error, reload } = useListado((p, s) => listCotizaciones(p.cultivo, rangeKey(p), s), { cultivo, ...rangeKey(f), version }, true);
  const sorted = useMemo(() => [...items].sort((a, b) => (day(a.fecha_cotizacion) < day(b.fecha_cotizacion) ? 1 : -1)), [items]);
  const pts = useMemo(() => [...sorted].reverse().map((c) => ({ label: day(c.fecha_cotizacion), value: Number(c.precio_usd_tn) })).filter((p) => Number.isFinite(p.value)), [sorted]);

  return (
    <Card className="flex min-w-0 flex-col p-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <CultivoTitle tipo={tipo} enUso={enUso} sub="Cotización · US$/t" />
        <div className="flex gap-2">
          <button onClick={reload} aria-label={`Actualizar cotizaciones de ${tipo.nombre}`} className={btnGhost}><RefreshCw size={15} /></button>
          {onNew && <button onClick={onNew} className={btnPrimary}><Plus size={16} /> Cargar cotización</button>}
        </div>
      </div>

      <Ultima fetcher={getCotizacionUltima} id={cultivo} tick={`${version}-${items.length}`} empty="Todavía no hay cotización vigente para este cultivo.">
        {([u]) => (
          <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <Chip label="Última · US$/t" value={u.precio_usd_tn != null ? `US$ ${nf(u.precio_usd_tn)}` : "—"} sub={`${day(u.fecha_cotizacion)}${u.desactualizada ? " · desactualizada" : ""}`} />
            <Chip label="ARS/t" value={u.precio_ars_tn != null ? `$ ${nf(u.precio_ars_tn, 0)}` : "—"} />
            <Chip label="Fuente" value={u.fuente ?? "—"} />
            <Chip label="Mercado" value={u.mercado_referencia ?? "—"} />
          </div>
        )}
      </Ultima>

      <div className="mt-4 flex flex-wrap items-end gap-3">
        <Field label="Desde">
          <input type="date" value={f.desde} max={f.hasta || undefined} onChange={(e) => setF({ ...f, desde: e.target.value })} className={inputCls} />
        </Field>
        <Field label="Hasta">
          <input type="date" value={f.hasta} min={f.desde || undefined} onChange={(e) => setF({ ...f, hasta: e.target.value })} className={inputCls} />
        </Field>
        {(f.desde || f.hasta) && <button onClick={() => setF({ desde: "", hasta: "" })} className={btnGhost}>Limpiar fechas</button>}
      </div>

      <Status loading={loading} error={error} onRetry={reload} />
      {!loading && !error && pts.length > 1 && <div className="mt-4"><SeriesChart points={pts} format={(v) => `US$ ${nf(v)}/t`} ariaLabel={`Evolución de cotizaciones de ${tipo.nombre}`} /></div>}
      {!loading && !error && sorted.length === 0 && (
        <EmptyAction text="No hay cotizaciones en el período para este cultivo." action="Cargar cotización" onAction={onNew} />
      )}
      {sorted.length > 0 && (
        <div className="max-h-72 overflow-y-auto">
          <ListTable
            cols={["Fecha", "Fuente", "Mercado", "US$/t"]}
            items={sorted}
            rows={(c) => [day(c.fecha_cotizacion), c.fuente ?? "—", c.mercado_referencia ?? "—", `US$ ${nf(c.precio_usd_tn)}`]}
          />
        </div>
      )}
    </Card>
  );
}

/** Una tarjeta de cotizaciones por cada cultivo que el usuario tiene (lotes + silos); al final, consulta de otros cultivos. */
export function CotizacionesPanel({ tipos, cultivosEnUso = [], version, onNew }) {
  return (
    <div className="space-y-5">
      <div>
        <h3 className={monoLabel}>Cotizaciones · historial</h3>
        <p className="mt-1 text-sm text-canopy-700 dark:text-canopy-200">
          {cultivosEnUso.length > 0
            ? `Precio de referencia (US$/t) de los ${cultivosEnUso.length === 1 ? "cultivo" : cultivosEnUso.length + " cultivos"} que tenés en tus lotes y silos.`
            : "Precio de referencia por cultivo (US$/t)."}
        </p>
      </div>

      {tipos.length === 0 && <Card className="p-5"><EmptyAction text="No hay cultivos disponibles para cotizar." /></Card>}

      {tipos.length > 0 && cultivosEnUso.length === 0 && (
        <Card className="p-5">
          <p className="text-sm text-canopy-700 dark:text-canopy-200">Todavía no tenés cultivos cargados en lotes ni silos. Elegí uno para consultar su cotización.</p>
        </Card>
      )}

      {cultivosEnUso.length > 0 && (
        <div className={`grid gap-5 ${cultivosEnUso.length > 1 ? "xl:grid-cols-2" : ""}`}>
          {cultivosEnUso.map((t) => <CotizacionCard key={t.id} tipo={t} version={version} onNew={onNew} />)}
        </div>
      )}

      {cultivosEnUso.length > 0 ? (
        <OtroCultivo tipos={tipos} enUso={cultivosEnUso} titulo="Consultar otro cultivo" ayuda="Mirá la cotización de un cultivo que no tenés cargado en tus lotes ni silos.">
          {(t) => <CotizacionCard tipo={t} enUso={false} version={version} onNew={onNew} />}
        </OtroCultivo>
      ) : (
        <OtroCultivo tipos={tipos} enUso={[]} titulo="Consultar cultivo" ayuda="Elegí el cultivo del que querés ver la cotización.">
          {(t) => <CotizacionCard tipo={t} enUso={false} version={version} onNew={onNew} />}
        </OtroCultivo>
      )}
    </div>
  );
}

/* ---------- Divisas ---------- */
const TIPOS_DIVISA = [{ v: "", l: "Todas" }, { v: "oficial_bna", l: "Oficial BNA" }, { v: "exportador", l: "Exportador" }];
const tipoLabel = (v) => TIPOS_DIVISA.find((t) => t.v === v)?.l ?? v ?? "—";

export function DivisasPanel({ version, onNew }) {
  const [f, setF] = useState({ tipo: "", desde: "", hasta: "" });
  const { items, loading, error, reload } = useListado((p, s) => listDivisas(p, s), { tipo: f.tipo || undefined, ...rangeKey(f), version });
  const sorted = useMemo(() => [...items].sort((a, b) => (day(a.fecha) < day(b.fecha) ? 1 : -1)), [items]);
  const pts = useMemo(() => [...sorted].filter((d) => !f.tipo || d.tipo === f.tipo).reverse().filter((d) => (f.tipo ? true : d.tipo === (sorted[0]?.tipo))).map((d) => ({ label: day(d.fecha), value: Number(d.valor_ars_usd) })).filter((p) => Number.isFinite(p.value)), [sorted, f.tipo]);

  return (
    <Card className="min-w-0 p-5">
      <Header title="Divisas · tipo de cambio" sub="ARS por US$ según tipo." onNew={onNew} newLabel="Cargar tipo de cambio" onReload={reload} />
      <Filters f={f} setF={setF}>
        <Field label="Tipo">
          <select value={f.tipo} onChange={(e) => setF({ ...f, tipo: e.target.value })} className={inputCls}>
            {TIPOS_DIVISA.map((t) => <option key={t.v} value={t.v}>{t.l}</option>)}
          </select>
        </Field>
      </Filters>
      <Ultima fetcher={(t, s) => getDivisaUltima(f.tipo || undefined, s)} id={f.tipo || "all"} tick={`${version}-${items.length}`} empty="Todavía no hay tipo de cambio cargado.">
        {(list) => (
          <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            {list.slice(0, 4).map((u, i) => (
              <Chip key={u.id ?? i} label={`Última · ${tipoLabel(u.tipo)}`} value={u.valor_ars_usd != null ? `$ ${nf(u.valor_ars_usd)}` : "—"} sub={`${day(u.fecha)}${u.fuente ? ` · ${u.fuente}` : ""}`} />
            ))}
          </div>
        )}
      </Ultima>
      <Status loading={loading} error={error} onRetry={reload} />
      {!loading && !error && pts.length > 1 && <div className="mt-4"><SeriesChart points={pts} format={(v) => `$ ${nf(v)}`} ariaLabel="Evolución del tipo de cambio" /></div>}
      {!loading && !error && sorted.length === 0 && <EmptyAction text="No hay tipos de cambio en el período." action="Cargar tipo de cambio" onAction={onNew} />}
      {sorted.length > 0 && (
        <ListTable cols={["Fecha", "Tipo", "Fuente", "ARS/US$"]} items={sorted} rows={(d) => [day(d.fecha), tipoLabel(d.tipo), d.fuente ?? "—", `$ ${nf(d.valor_ars_usd)}`]} />
      )}
    </Card>
  );
}

/* ---------- Insumos ---------- */
export function InsumosPanel({ version, onNew }) {
  const [f, setF] = useState({ insumo: "", desde: "", hasta: "" });
  const { items, loading, error, reload } = useListado((p, s) => listInsumos(p, s), { insumo: f.insumo || undefined, ...rangeKey(f), version });
  const sorted = useMemo(() => [...items].sort((a, b) => (day(a.fecha) < day(b.fecha) ? 1 : -1)), [items]);
  const pts = useMemo(() => {
    const k = f.insumo || sorted[0]?.insumo;
    return sorted.filter((i) => i.insumo === k).reverse().map((i) => ({ label: day(i.fecha), value: Number(i.precio_usd) })).filter((p) => Number.isFinite(p.value));
  }, [sorted, f.insumo]);
  const name = (v) => INSUMOS.find((i) => i.v === v)?.l ?? v ?? "—";

  return (
    <Card className="min-w-0 p-5">
      <Header title="Insumos · precios" sub="Urea, PDA y gasoil (US$)." onNew={onNew} newLabel="Cargar precio" onReload={reload} />
      <Filters f={f} setF={setF}>
        <Field label="Insumo">
          <select value={f.insumo} onChange={(e) => setF({ ...f, insumo: e.target.value })} className={inputCls}>
            <option value="">Todos</option>
            {INSUMOS.map((i) => <option key={i.v} value={i.v}>{i.l}</option>)}
          </select>
        </Field>
      </Filters>
      <Status loading={loading} error={error} onRetry={reload} />
      {!loading && !error && pts.length > 1 && <div className="mt-4"><SeriesChart points={pts} format={(v) => `US$ ${nf(v)}`} ariaLabel="Evolución del precio del insumo" /></div>}
      {!loading && !error && sorted.length === 0 && <EmptyAction text="No hay precios de insumos en el período." action="Cargar precio" onAction={onNew} />}
      {sorted.length > 0 && <ListTable cols={["Fecha", "Insumo", "Fuente", "US$"]} items={sorted} rows={(i) => [day(i.fecha), name(i.insumo), i.fuente ?? "—", `US$ ${nf(i.precio_usd)}`]} />}
    </Card>
  );
}

/* ---------- Margen ---------- */
const LABELS = {
  ingreso_bruto_usd_ha: "Ingreso bruto (US$/ha)",
  ingreso_neto_usd_ha: "Ingreso neto (US$/ha)",
  costo_total_usd_ha: "Costo total (US$/ha)",
  margen_neto_usd_ha: "Margen neto (US$/ha)",
  margen_usd_ha: "Margen (US$/ha)",
  margen_neto_pct: "Margen neto (%)",
  precio_usd_tn: "Precio (US$/t)",
  rinde_tn_ha: "Rinde (t/ha)",
  retencion_usd_ha: "Retenciones (US$/ha)",
  costo_comercial_usd_ha: "Costo comercial (US$/ha)",
  punto_equilibrio_tn_ha: "Rinde de equilibrio (t/ha)",
  punto_equilibrio_usd_tn: "Precio de equilibrio (US$/t)",
};
const humanize = (k) => LABELS[k] ?? k.replace(/_/g, " ").replace(/^\w/, (c) => c.toUpperCase());
const isMargin = (k) => /margen/.test(k);

function flatten(obj, prefix = "") {
  const out = [];
  for (const [k, v] of Object.entries(obj ?? {})) {
    if (v == null || k === "id" || k.endsWith("_id")) continue;
    if (Array.isArray(v)) continue;
    if (typeof v === "object") out.push(...flatten(v, `${prefix}${k}_`));
    else out.push([`${prefix}${k}`, v]);
  }
  return out;
}

const num = (v) => (v != null && v !== "" && Number.isFinite(Number(v)) ? Number(v) : null);
const first = (...vals) => vals.map(num).find((v) => v != null) ?? null;
const usd = (v, d = 2) => (v == null ? "—" : `US$ ${nf(v, d)}`);
const ars = (v) => (v == null ? "—" : `$ ${nf(v, 0)}`);

function Kpi({ label, value, sub, tone }) {
  const color = tone === "pos" ? "text-green-600 dark:text-green-400" : tone === "neg" ? "text-red-500" : "text-canopy-900 dark:text-white";
  return (
    <div className="rounded-xl border border-canopy-200 bg-canopy-50/80 px-4 py-3 dark:border-white/10 dark:bg-white/[0.03]">
      <p className="font-mono text-[10px] uppercase tracking-wider text-canopy-600 dark:text-canopy-300">{label}</p>
      <p className={`mt-1 text-xl font-bold ${color}`}>{value}</p>
      {sub && <p className="font-mono text-[10px] text-canopy-500 dark:text-canopy-400">{sub}</p>}
    </div>
  );
}

function DataGroup({ title, rows }) {
  return (
    <div className="rounded-xl border border-canopy-200 p-4 dark:border-white/10">
      <p className={monoLabel}>{title}</p>
      <dl className="mt-3 space-y-2 text-sm">
        {rows.map(([k, v]) => (
          <div key={k} className="flex items-baseline justify-between gap-3">
            <dt className="text-canopy-600 dark:text-canopy-300">{k}</dt>
            <dd className="text-right font-semibold text-canopy-900 dark:text-white">{v ?? "—"}</dd>
          </div>
        ))}
      </dl>
    </div>
  );
}

const TIPO_DOLAR = { oficial_bna: "Oficial BNA", exportador: "Exportador" };

/** Margen de UN cultivo: una sola acción de supuestos (editar si ya hay, cargar si faltan). */
function MargenCard({ tipo, enUso = true, version, onSupuestos }) {
  const [n, setN] = useState(0);
  const key = `${version}-${n}`;
  const cultivo = String(tipo.id);
  const margen = useRecurso(getMargen, cultivo, key);
  const sup = useRecurso(getSupuestos, cultivo, key);
  const supData = sup.data?.id != null ? sup.data : null;
  const loading = margen.loading || sup.loading;
  const noSupuestos = margen.notFound === "supuestos_no_cargados" || (!sup.loading && !sup.error && !supData);
  const raw = margen.data && typeof margen.data === "object" ? (margen.data.data ?? margen.data) : null;
  const entries = raw ? flatten(raw) : [];

  const margenUsd = raw ? first(raw.margen_usd_ha, raw.margen_neto_usd_ha) : null;
  const margenArs = raw ? first(raw.margen_ars_ha) : null;
  const ingreso = raw ? first(raw.ingreso_usd_ha, raw.ingreso_bruto_usd_ha) : null;
  const costos = raw ? first(raw.costos_usd_ha, raw.costo_total_usd_ha) : null;
  const known = margenUsd != null || margenArs != null || ingreso != null || costos != null;
  const pct = margenUsd != null && ingreso ? (margenUsd / ingreso) * 100 : null;
  const precio = raw?.precio && typeof raw.precio === "object" ? raw.precio : null;
  const dolar = raw?.dolar && typeof raw.dolar === "object" ? raw.dolar : null;

  const edit = () => onSupuestos({ tipo_cultivo_id: Number(cultivo), ...(supData ?? {}) });

  return (
    <Card className="flex min-w-0 flex-col p-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <CultivoTitle tipo={tipo} enUso={enUso} sub="Margen por hectárea" />
        <div className="flex gap-2">
          <button onClick={() => setN((x) => x + 1)} aria-label={`Actualizar margen de ${tipo.nombre}`} className={btnGhost}><RefreshCw size={15} /></button>
          {supData && (
            <button onClick={edit} className={btnPrimary}><Calculator size={16} /> Editar supuestos</button>
          )}
        </div>
      </div>

      <Status loading={loading} error={margen.error || sup.error} onRetry={() => setN((x) => x + 1)} />

      {noSupuestos && !loading && (
        <EmptyAction text={`Todavía no cargaste los supuestos de margen para ${tipo.nombre}.`} action="Cargar supuestos" icon={Calculator} onAction={edit} />
      )}
      {margen.notFound === "sin_datos" && !loading && (
        <EmptyAction text="No hay cotización de este cultivo: cargá una para calcular el margen." />
      )}

      {known && (
        <div className="mt-5 grid grid-cols-2 gap-3 xl:grid-cols-4">
          <Kpi label="Margen (US$/ha)" value={usd(margenUsd)} tone={margenUsd == null ? undefined : margenUsd < 0 ? "neg" : "pos"} sub={pct == null ? undefined : `${pct >= 0 ? "+" : ""}${nf(pct, 1)}% sobre ingreso`} />
          <Kpi label="Margen (ARS/ha)" value={ars(margenArs)} tone={margenArs == null ? undefined : margenArs < 0 ? "neg" : "pos"} />
          <Kpi label="Ingreso (US$/ha)" value={usd(ingreso)} />
          <Kpi label="Costos (US$/ha)" value={usd(costos)} />
        </div>
      )}

      {known && (precio || dolar) && (
        <div className="mt-4 grid gap-3 md:grid-cols-2">
          {precio && (
            <DataGroup
              title="Precio usado"
              rows={[
                ["Precio (US$/t)", usd(num(precio.precio_usd_tn))],
                ["Fecha", day(precio.fecha) || "—"],
                ["Fuente", precio.fuente],
                ["Mercado de referencia", precio.mercado_referencia],
                ["Estado", precio.desactualizada ? "Desactualizada" : "Vigente"],
              ]}
            />
          )}
          {dolar && (
            <DataGroup
              title="Dólar usado"
              rows={[
                ["Tipo", TIPO_DOLAR[dolar.tipo] ?? dolar.tipo],
                ["Valor (ARS/US$)", num(dolar.valor_ars_usd) == null ? "—" : `$ ${nf(dolar.valor_ars_usd)}`],
                ["Fecha", day(dolar.fecha) || "—"],
                ["Fuente", dolar.fuente],
              ]}
            />
          )}
        </div>
      )}

      {/* Respuesta con otra forma: se muestra completa en vez de ocultar datos */}
      {entries.length > 0 && !known && (
        <div className="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-3">
          {entries.map(([k, v]) => {
            const isNum = num(v) != null && typeof v !== "boolean";
            const neg = isNum && isMargin(k) && Number(v) < 0;
            return <Kpi key={k} label={humanize(k)} value={isNum ? nf(v) : String(v)} tone={neg ? "neg" : isNum && isMargin(k) ? "pos" : undefined} />;
          })}
        </div>
      )}

      {supData && (
        <div className="mt-5 rounded-xl border border-canopy-200 p-4 dark:border-white/10">
          <p className={monoLabel}>Supuestos vigentes</p>
          <dl className="mt-3 grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-3 xl:grid-cols-5">
            {[
              ["Rinde (t/ha)", supData.rinde_tn_ha],
              ["Costo directo (US$/ha)", supData.costo_directo_usd_ha],
              ["Fertilizante (US$/ha)", supData.costo_fertilizante_usd_ha],
              ["Costo comercial (%)", supData.costo_comercial_pct],
              ["Retención (%)", supData.retencion_pct],
            ].map(([l, v]) => (
              <div key={l}>
                <dt className="font-mono text-[10px] uppercase tracking-wider text-canopy-600 dark:text-canopy-300">{l}</dt>
                <dd className="font-semibold text-canopy-900 dark:text-white">{v == null ? "—" : nf(v)}</dd>
              </div>
            ))}
          </dl>
          {supData.actualizado_en && <p className="mt-3 font-mono text-[10px] text-canopy-500 dark:text-canopy-400">Actualizado {day(supData.actualizado_en)}</p>}
        </div>
      )}
    </Card>
  );
}

/** Un margen por cada cultivo del usuario; al final se puede consultar (y cargar supuestos de) cualquier otro cultivo. */
export function MargenPanel({ tipos, cultivosEnUso = [], version, onSupuestos }) {
  return (
    <div className="space-y-5">
      <div>
        <h3 className={monoLabel}>Margen por hectárea</h3>
        <p className="mt-1 text-sm text-canopy-700 dark:text-canopy-200">Resultado calculado con tus supuestos y la cotización vigente de cada cultivo.</p>
      </div>

      {tipos.length === 0 && <Card className="p-5"><EmptyAction text="No hay cultivos disponibles." /></Card>}

      {tipos.length > 0 && cultivosEnUso.length === 0 && (
        <Card className="p-5">
          <p className="text-sm text-canopy-700 dark:text-canopy-200">Todavía no tenés cultivos cargados en lotes ni silos. Elegí uno para calcular su margen.</p>
        </Card>
      )}

      {cultivosEnUso.length > 0 && (
        <div className={`grid items-start gap-5 ${cultivosEnUso.length > 1 ? "2xl:grid-cols-2" : ""}`}>
          {cultivosEnUso.map((t) => <MargenCard key={t.id} tipo={t} version={version} onSupuestos={onSupuestos} />)}
        </div>
      )}

      <OtroCultivo
        tipos={tipos}
        enUso={cultivosEnUso}
        titulo={cultivosEnUso.length > 0 ? "Consultar otro cultivo" : "Consultar cultivo"}
        ayuda="Calculá el margen y cargá supuestos para un cultivo que todavía no tenés en tus lotes ni silos."
      >
        {(t) => <MargenCard tipo={t} enUso={false} version={version} onSupuestos={onSupuestos} />}
      </OtroCultivo>
    </div>
  );
}

/* ---------- Historial del índice ---------- */
const VERD = { sell: "Vender", review: "Evaluar", wait: "Esperar" };
export function IndiceHistorial({ siloId, version }) {
  const { items, loading, error, reload } = useListado((p, s) => getIndiceHistorial(p.siloId, s), { siloId, version }, !!siloId);
  const sorted = useMemo(() => [...items].sort((a, b) => ((a.calculado_en ?? a.creado_en ?? "") < (b.calculado_en ?? b.creado_en ?? "") ? 1 : -1)), [items]);
  const pts = useMemo(() => [...sorted].reverse().map((h) => ({ label: String(h.calculado_en ?? h.creado_en ?? "").replace("T", " ").slice(0, 16), value: Number(h.puntaje) })).filter((p) => Number.isFinite(p.value)), [sorted]);
  if (!siloId) return null;

  return (
    <Card className="min-w-0 p-5">
      <div className="flex items-center justify-between gap-3">
        <h3 className={monoLabel}>Historial del índice</h3>
        <button onClick={reload} aria-label="Actualizar historial" className={btnGhost}><RefreshCw size={15} /></button>
      </div>
      <Status loading={loading} error={error} onRetry={reload} />
      {!loading && !error && sorted.length === 0 && <p className="mt-4 text-sm text-canopy-700 dark:text-canopy-200">Todavía no hay cálculos previos de este silo.</p>}
      {pts.length > 1 && <div className="mt-3"><SeriesChart points={pts} min={0} max={100} format={(v) => `${v} pts`} ariaLabel="Evolución del puntaje del índice" /></div>}
      {sorted.length > 0 && (
        <ListTable
          cols={["Calculado", "Veredicto", "Puntaje"]}
          items={sorted.slice(0, 15)}
          rows={(h) => [String(h.calculado_en ?? h.creado_en ?? "—").replace("T", " ").slice(0, 16), VERD[h.veredicto] ?? h.veredicto ?? "—", `${h.puntaje ?? "—"}`]}
        />
      )}
    </Card>
  );
}
