import { ESTADOS } from "../config.js";
import { Sparkline } from "../graficos.jsx";
import { brechaTexto, metaCorta, metaTexto, numero, valorKpi } from "../formato.js";
import { PRIORIDADES, peorEstado } from "../kpis.js";
import { COLOR, Esquina, Etiqueta, Panel as Card, Pastilla, Seccion, Tabla, TodoBien, colorCondicion, colorPrioridad } from "../ui.jsx";

/** Cambio entre la 1.ª y la 2.ª mitad del período; verde si mejora respecto de la meta, rojo si empeora. */
export function Tendencia({ k }) {
  const d = k.tendencia?.delta;
  if (k.serieAcumulada || d === null || d === undefined) return null;
  if (Math.abs(d) < 0.05) return <span className="text-canopy-600 dark:text-canopy-300" title="Sin cambio entre la 1.ª y la 2.ª mitad del período">= estable</span>;
  const color = !k.meta ? undefined : (d > 0) === (k.meta.op === ">=") ? COLOR.ok : COLOR.crit;
  return <span className="font-semibold" style={{ color }} title="Cambio entre la 1.ª y la 2.ª mitad del período">{d > 0 ? "▲" : "▼"} {numero(Math.abs(d), 1)}</span>;
}

export function TarjetaKpi({ k, abrir }) {
  const e = ESTADOS[k.estado];
  const sinDato = k.valor === null;
  return (
    <button type="button" onClick={() => abrir({ tipo: "kpi", id: k.id })} title={`${metaTexto(k)}${k.meta ? ` · ${brechaTexto(k)}` : ""}`}
      className="relative flex flex-col gap-1 overflow-hidden rounded-2xl border border-canopy-200/80 bg-white p-4 text-left transition hover:-translate-y-0.5 hover:border-sky-400 hover:shadow-md dark:border-white/10 dark:bg-[#0f1b2c]">
      <Esquina />
      <span aria-hidden="true" className="absolute inset-x-0 top-0 h-1" style={{ background: e.color }} />
      <span className="flex items-start justify-between gap-2">
        <span className="text-xs font-semibold leading-tight text-canopy-700 dark:text-canopy-200">{k.id} · {k.nombre}</span>
        <Pastilla estado={k.estado} />
      </span>
      <span className={sinDato ? "text-xl font-bold text-canopy-600 dark:text-canopy-300" : "text-3xl font-bold tabular-nums"}>{valorKpi(k)}</span>
      <span className="flex flex-wrap items-center gap-x-2 text-xs text-canopy-600 dark:text-canopy-300">
        {metaCorta(k)}<Tendencia k={k} />
      </span>
      <Sparkline k={k} />
      {k.meta && !sinDato && k.estado !== "ok" && <span className="text-xs font-medium">{brechaTexto(k)}</span>}
      {sinDato && k.nota && <span className="line-clamp-2 text-xs">{k.nota}</span>}
    </button>
  );
}

function Tile({ titulo, valor, detalle, estado, onClick, children }) {
  const e = ESTADOS[estado];
  const Raiz = onClick ? "button" : "div";
  return (
    <Card className="overflow-hidden !p-0">
      <Raiz {...(onClick ? { type: "button", onClick } : {})} className="block w-full p-4 text-left">
        <span aria-hidden="true" className="absolute inset-x-0 top-0 h-1" style={{ background: e.color }} />
        <span className="flex items-start justify-between gap-2">
          <span className="text-sm text-canopy-700 dark:text-canopy-200">{titulo}</span>
          <Pastilla estado={estado} />
        </span>
        <span className="mt-1 block text-3xl font-bold tabular-nums">{valor}</span>
        <span className="block text-xs text-canopy-600 dark:text-canopy-300">{detalle}</span>
        {children}
      </Raiz>
    </Card>
  );
}

const unidadLote = { lote: "Lote", silo: "Silo" };

export default function Ejecutiva({ t, abrir }) {
  const conMeta = t.objetivos;
  const enMeta = conMeta.filter((o) => o.estado === "ok").length;
  const conObjetivo = Object.values(t.kpis).filter((k) => k.meta);
  const desvios = conObjetivo.filter((k) => ["leve", "medio", "critico"].includes(k.estado));
  const sinDato = conObjetivo.filter((k) => ["insuficiente", "desactualizado"].includes(k.estado));
  const atencion = t.matriz.filter((m) => PRIORIDADES[m.prioridad] > 0);
  const tranquilos = t.matriz.filter((m) => PRIORIDADES[m.prioridad] === 0);
  const primero = atencion[0];
  const k42 = t.kpis["4.2"];
  const k33 = t.kpis["3.3"];
  const k51 = t.kpis["5.1"];
  const estAlertas = k33.valor === null ? "insuficiente" : k33.valor > 0 ? "critico" : t.alertas.criticasAbiertas > 0 ? "medio" : "ok";
  const estToneladas = k42.valor === null ? "insuficiente" : k42.valor > 0 ? "critico" : "ok";

  return (
    <div className="space-y-6">
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Tile titulo="Objetivos en meta" valor={`${enMeta} de ${conMeta.length}`} estado={peorEstado(conMeta.map((o) => o.estado))}
          detalle={`${desvios.length} KPI con desvío · ${sinDato.length} sin dato suficiente`}>
          <span className="mt-2 flex gap-1.5" aria-hidden="true">
            {conMeta.map((o) => <span key={o.id} title={`${o.nombre}: ${ESTADOS[o.estado].texto}`} className="grid h-5 w-5 place-items-center rounded-full text-[10px] font-bold" style={{ background: ESTADOS[o.estado].color, color: o.estado === "leve" || o.estado === "medio" ? "#1a1a19" : "#fff" }}>{o.id.slice(1)}</span>)}
          </span>
        </Tile>
        <Tile titulo="Toneladas bajo riesgo" valor={valorKpi(k42)} estado={estToneladas} detalle="Silos con condición crítica" onClick={() => abrir({ tipo: "kpi", id: "4.2" })} />
        <Tile titulo="Alertas críticas abiertas" valor={k33.valor === null ? "No disponible" : numero(t.alertas.criticasAbiertas)} estado={estAlertas}
          detalle={k33.valor === null ? "Sin datos de alertas" : `${k33.valor} vencidas (> 48 h)`} onClick={() => abrir({ tipo: "kpi", id: "3.3" })} />
        <Tile titulo="Stock con información comercial" valor={valorKpi(k51)} estado={k51.estado} detalle="Cotización vigente e índice" onClick={() => abrir({ tipo: "kpi", id: "5.1" })}>
          <span className="mt-2 block"><Sparkline k={k51} alto={24} /></span>
        </Tile>
      </div>

      {primero ? (
        <Card className="overflow-hidden !p-0">
          <div className="flex flex-wrap items-center gap-x-6 gap-y-2 border-l-4 p-4" style={{ borderLeftColor: colorPrioridad[primero.prioridad] }}>
            <div className="min-w-0 flex-1">
              <p className="text-[11px] font-bold uppercase tracking-wider text-canopy-600 dark:text-canopy-300">Atender primero · {unidadLote[primero.tipo]}</p>
              <button type="button" onClick={() => abrir({ tipo: primero.tipo, id: primero.id })} className="text-xl font-bold text-sky-700 underline-offset-4 hover:underline dark:text-sky-300">{primero.nombre}</button>
              <p className="mt-1 text-sm font-medium">{primero.accion}</p>
              <div className="mt-2 flex flex-wrap gap-1.5">
                <Etiqueta color={colorPrioridad[primero.prioridad]}>Prioridad {primero.prioridad.toLowerCase()}</Etiqueta>
                <Etiqueta color={colorCondicion[primero.condicion] ?? COLOR.gris}>{primero.condicion}</Etiqueta>
                <Etiqueta color={COLOR.gris}>{primero.exposicion}</Etiqueta>
                {primero.criticas > 0 && <Etiqueta color={COLOR.crit}>{primero.criticas} alerta(s) crítica(s)</Etiqueta>}
              </div>
            </div>
            {atencion.length > 1 && <p className="text-xs text-canopy-600 dark:text-canopy-300">+{atencion.length - 1} más en la matriz de priorización</p>}
          </div>
        </Card>
      ) : (
        <Card className="p-4"><TodoBien>Nada requiere atención inmediata: ningún lote ni silo con prioridad.</TodoBien></Card>
      )}

      <Seccion titulo="Objetivos" sub="Estado de cada objetivo y sus KPI. Tocá un KPI para ver el detalle y qué lo explica.">
        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
          {t.objetivos.map((o) => (
            <Card key={o.id} className="overflow-hidden !p-0">
              <span aria-hidden="true" className="absolute inset-x-0 top-0 h-1" style={{ background: ESTADOS[o.estado].color }} />
              <div className="flex items-start justify-between gap-2 px-4 pb-1 pt-4" title={o.pregunta}>
                <h3 className="text-sm font-bold leading-tight"><span className="mr-1.5 text-canopy-600 dark:text-canopy-300">{o.id}</span>{o.nombre}</h3>
                <Pastilla estado={o.estado} />
              </div>
              <ul className="divide-y divide-canopy-100 px-2 pb-2 dark:divide-white/5">
                {o.kpis.map((id) => {
                  const k = t.kpis[id];
                  return (
                    <li key={id}>
                      <button type="button" onClick={() => abrir({ tipo: "kpi", id })} className="grid w-full grid-cols-[auto_1fr_auto] items-center gap-x-3 rounded-lg px-2 py-2 text-left hover:bg-canopy-50 dark:hover:bg-white/5">
                        <span aria-hidden="true" className="h-2.5 w-2.5 rounded-full" style={{ background: ESTADOS[k.estado].color }} />
                        <span className="min-w-0">
                          <span className="block truncate text-xs font-medium">{k.id} · {k.nombre}</span>
                          <span className="block text-[11px] text-canopy-600 dark:text-canopy-300">{metaCorta(k)} · <Tendencia k={k} /></span>
                        </span>
                        <span className="flex w-28 items-center justify-end gap-2">
                          <span className="w-16"><Sparkline k={k} alto={22} /></span>
                          <span className={`min-w-[3.5rem] text-right text-sm font-bold tabular-nums ${k.valor === null ? "text-canopy-600 dark:text-canopy-300" : ""}`}>{k.valor === null ? "N/D" : valorKpi(k)}</span>
                        </span>
                      </button>
                    </li>
                  );
                })}
              </ul>
            </Card>
          ))}
        </div>
      </Seccion>

      <Seccion titulo="Matriz de priorización" sub="La falta de datos no se considera una condición segura.">
        <Card className="p-3">
          <Tabla
            filas={atencion.map((m) => ({ ...m, clave: `${m.tipo}-${m.id}` }))}
            vacio="Ningún lote ni silo requiere acción."
            onFila={(f) => abrir({ tipo: f.tipo, id: f.id })}
            columnas={[
              { titulo: "Lote / silo", ver: (f) => <span>{f.nombre}{f.calidad !== "Suficiente" && <span className="ml-2 font-normal"><Etiqueta color={COLOR.gris}>Dato {f.calidad.toLowerCase()}</Etiqueta></span>}</span> },
              { titulo: "Prioridad", ver: (f) => <Etiqueta color={colorPrioridad[f.prioridad]}>{f.prioridad}</Etiqueta> },
              { titulo: "Condición", ver: (f) => <Etiqueta color={colorCondicion[f.condicion] ?? COLOR.gris}>{f.condicion}</Etiqueta> },
              { titulo: "Exposición", ver: (f) => f.exposicion, clase: "whitespace-nowrap" },
              { titulo: "Alertas", ver: (f) => (f.alertas ? <span>{f.alertas}{f.criticas > 0 && <strong style={{ color: COLOR.crit }}> ({f.criticas} crít.)</strong>}</span> : "—") },
              { titulo: "Decisión sugerida", ver: (f) => f.accion },
            ]}
          />
          {tranquilos.length > 0 && (
            <p className="mt-2 flex flex-wrap items-center gap-1.5 border-t border-canopy-100 pt-2 text-xs text-canopy-600 dark:border-white/5 dark:text-canopy-300">
              Sin acción:
              {tranquilos.map((m) => <button key={`${m.tipo}-${m.id}`} type="button" onClick={() => abrir({ tipo: m.tipo, id: m.id })} className="rounded-full border border-canopy-200 px-2 py-0.5 hover:border-sky-400 dark:border-white/10">{m.nombre}</button>)}
            </p>
          )}
        </Card>
      </Seccion>
    </div>
  );
}
