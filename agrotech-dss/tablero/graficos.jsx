// Gráficos SVG de una sola serie (un eje), con referencia punteada, cursor y vista de tabla.
import { useEffect, useRef, useState } from "react";
import { ESTADOS } from "./config.js";
import { diaCorto, fechaHora, numero } from "./formato.js";
import { DIA, claveDia, evaluar } from "./kpis.js";

function useAncho() {
  const ref = useRef(null);
  const [ancho, setAncho] = useState(600);
  useEffect(() => {
    const obs = new ResizeObserver(([e]) => setAncho(Math.max(240, e.contentRect.width)));
    obs.observe(ref.current);
    return () => obs.disconnect();
  }, []);
  return [ref, ancho];
}

/** Una barra por día, coloreada según el cumplimiento de ese día, con la meta punteada. */
export function Evolucion({ k }) {
  const { serie, meta, brechas } = k;
  if (!meta || !serie.length) return null;
  const max = Math.max(meta.valor, ...serie.map((p) => p.valor ?? 0)) || 1;
  const alto = (v) => Math.max(2, (v / max) * 40);
  const paso = 100 / serie.length;
  const conDato = serie.filter((p) => p.valor !== null);
  const enMeta = conDato.filter((p) => evaluar(p.valor, meta, brechas) === "ok").length;
  return (
    <span className="mt-2 block">
      <svg viewBox="0 0 100 44" preserveAspectRatio="none" className="h-12 w-full" role="img" aria-label={`Cumplió la meta ${enMeta} de ${conDato.length} días con dato`}>
        {serie.map((p, i) => {
          const h = p.valor === null ? 2 : alto(p.valor);
          return (
            <rect key={p.dia} x={i * paso + paso * 0.12} width={paso * 0.76} y={44 - h} height={h} fill={ESTADOS[evaluar(p.valor, meta, brechas)].color}>
              <title>{`${diaCorto(p.dia)}: ${numero(p.valor, 1)}`}</title>
            </rect>
          );
        })}
        <line x1="0" x2="100" y1={44 - alto(meta.valor)} y2={44 - alto(meta.valor)} strokeDasharray="4 3" vectorEffect="non-scaling-stroke" className="stroke-canopy-900 dark:stroke-white" />
      </svg>
      <span className="flex justify-between text-[10px] text-canopy-600 dark:text-canopy-300">
        <span>{diaCorto(serie[0].dia)}</span><span>--- meta propuesta</span><span>{diaCorto(serie.at(-1).dia)}</span>
      </span>
      <span className="block text-xs font-medium">Días en meta: {enMeta} de {conDato.length} con dato</span>
    </span>
  );
}

/** puntos: [{ etiqueta, valor|null }] · referencias: [{ valor, texto }] */
export function Grafico({ titulo, puntos, unidad = "", referencias = [], barras = false, dec = 1, extra = null }) {
  const [ref, ancho] = useAncho();
  const [i, setI] = useState(null);
  const [tabla, setTabla] = useState(false);
  const alto = 200;
  const m = { i: 44, d: 12, a: 12, b: 24 };
  const datos = puntos.map((p) => p.valor).filter((v) => v !== null);
  const todos = [...datos, ...referencias.map((r) => r.valor)];
  let min = barras ? 0 : Math.min(...todos);
  let max = Math.max(...todos, barras ? 1 : -Infinity);
  const holgura = (max - min) * 0.1 || 1;
  if (!barras) min -= holgura;
  max += holgura;
  if (datos.every((v) => v >= 0)) min = Math.max(0, min);
  const w = ancho - m.i - m.d;
  const h = alto - m.a - m.b;
  const paso = barras ? w / puntos.length : w / Math.max(1, puntos.length - 1);
  const x = (k) => m.i + (barras ? k * paso + paso / 2 : k * paso);
  const y = (v) => m.a + h - ((v - min) / (max - min)) * h;
  let d = "";
  puntos.forEach((p, k) => {
    if (p.valor === null) return;
    d += `${k === 0 || puntos[k - 1].valor === null ? "M" : "L"}${x(k)},${y(p.valor)}`;
  });
  const ticks = [0, 0.5, 1].map((t) => min + (max - min) * t);
  const cada = Math.max(1, Math.ceil(puntos.length / Math.max(2, Math.floor(w / 56))));
  const mover = (e) => {
    const px = e.clientX - e.currentTarget.getBoundingClientRect().left - m.i;
    setI(Math.max(0, Math.min(puntos.length - 1, barras ? Math.floor(px / paso) : Math.round(px / paso))));
  };

  return (
    <figure ref={ref} className="min-w-0">
      <figcaption className="mb-1 flex items-start justify-between gap-2">
        <span className="text-sm font-semibold">{titulo}{unidad && <span className="font-normal text-canopy-600 dark:text-canopy-300"> ({unidad})</span>}</span>
        <span className="flex shrink-0 items-center gap-2">
          {extra}
          <button type="button" onClick={() => setTabla(!tabla)} className="text-xs underline underline-offset-2 text-canopy-600 dark:text-canopy-300">
            {tabla ? "Ver gráfico" : "Ver tabla"}
          </button>
        </span>
      </figcaption>
      {!datos.length ? (
        <p className="grid h-[200px] place-items-center rounded-lg border border-dashed border-canopy-200 text-sm text-canopy-600 dark:border-white/10 dark:text-canopy-300">No disponible / Datos insuficientes</p>
      ) : tabla ? (
        <div className="h-[200px] overflow-auto text-sm">
          <table className="w-full">
            <tbody>
              {puntos.map((p, k) => (
                <tr key={k} className="border-b border-canopy-100 dark:border-white/5"><td className="py-1">{p.etiqueta}</td><td className="py-1 text-right tabular-nums">{numero(p.valor, dec)}</td></tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : (
        <div className="relative">
          <svg width={ancho} height={alto} onPointerMove={mover} onPointerLeave={() => setI(null)} role="img" aria-label={titulo} className="block touch-pan-y">
            {ticks.map((t) => (
              <g key={t}>
                <line x1={m.i} x2={ancho - m.d} y1={y(t)} y2={y(t)} className="stroke-canopy-200/70 dark:stroke-white/10" />
                <text x={m.i - 6} y={y(t) + 4} textAnchor="end" className="fill-canopy-600 text-[11px] dark:fill-canopy-300">{numero(t, max - min < 5 ? 1 : 0)}</text>
              </g>
            ))}
            {puntos.map((p, k) =>
              k % cada === 0 ? (
                <text key={k} x={x(k)} y={alto - 6} textAnchor="middle" className="fill-canopy-600 text-[11px] dark:fill-canopy-300">{p.etiqueta.slice(0, 5)}</text>
              ) : null,
            )}
            {barras
              ? puntos.map((p, k) =>
                  p.valor > 0 ? (
                    <path key={k} d={`M${x(k) - paso * 0.35},${y(0)} V${y(p.valor) + 3} q0,-3 3,-3 h${paso * 0.7 - 6} q3,0 3,3 V${y(0)} Z`} className="fill-sky-500 dark:fill-gold-300" />
                  ) : null,
                )
              : <path d={d} fill="none" strokeWidth="2" strokeLinejoin="round" className="stroke-sky-500 dark:stroke-gold-300" />}
            {!barras && puntos.map((p, k) =>
              p.valor !== null && (puntos.length <= 20 || k === i) ? (
                <circle key={k} cx={x(k)} cy={y(p.valor)} r={k === i ? 5 : 3} className="fill-sky-500 stroke-white dark:fill-gold-300 dark:stroke-[#0f1b2c]" strokeWidth="2" />
              ) : null,
            )}
            {referencias.map((r) => (
              <g key={r.texto}>
                <line x1={m.i} x2={ancho - m.d} y1={y(r.valor)} y2={y(r.valor)} strokeDasharray="5 4" strokeWidth="1.5" stroke="#d03b3b" />
                <text x={ancho - m.d} y={y(r.valor) - 4} textAnchor="end" className="fill-canopy-800 text-[11px] dark:fill-canopy-100">{r.texto}</text>
              </g>
            ))}
            {i !== null && <line x1={x(i)} x2={x(i)} y1={m.a} y2={m.a + h} className="stroke-canopy-400/60" />}
          </svg>
          {i !== null && (
            <div className="pointer-events-none absolute top-0 z-10 -translate-x-1/2 whitespace-nowrap rounded-md border border-canopy-200 bg-white px-2 py-1 text-xs shadow dark:border-white/10 dark:bg-[#0f1b2c]" style={{ left: Math.min(ancho - 60, Math.max(60, x(i))) }}>
              <span className="text-canopy-600 dark:text-canopy-300">{puntos[i].etiqueta}</span>{" "}
              <strong>{numero(puntos[i].valor, dec)} {unidad}</strong>
            </div>
          )}
        </div>
      )}
    </figure>
  );
}

/** Mini-tendencia de un KPI: línea de la serie, meta punteada y último valor resaltado. Sin ejes (el detalle está en Analítica). */
export function Sparkline({ k, alto = 32 }) {
  const serie = k.serie ?? [];
  const pts = serie.map((p, i) => ({ i, v: p.valor })).filter((p) => p.v !== null);
  if (!pts.length) return <span className="block text-[11px] text-canopy-600 dark:text-canopy-300" style={{ height: alto }}>Sin serie</span>;
  const vals = [...pts.map((p) => p.v), ...(k.meta ? [k.meta.valor] : [])];
  let min = Math.min(...vals);
  let max = Math.max(...vals);
  if (max === min) { min -= 1; max += 1; }
  const n = Math.max(1, serie.length - 1);
  const X = (i) => 3 + (i / n) * 94;
  const Y = (v) => 4 + (1 - (v - min) / (max - min)) * 24;
  let d = "";
  serie.forEach((p, i) => {
    if (p.valor === null) return;
    d += `${i === 0 || serie[i - 1].valor === null ? "M" : "L"}${X(i)},${Y(p.valor)}`;
  });
  const ult = pts.at(-1);
  const color = ESTADOS[k.estado]?.color ?? "#8a8f98";
  return (
    <svg viewBox="0 0 100 32" preserveAspectRatio="none" className="block w-full" style={{ height: alto }} role="img" aria-label={`Tendencia de ${k.nombre}`}>
      {k.meta && <line x1="0" x2="100" y1={Y(k.meta.valor)} y2={Y(k.meta.valor)} strokeDasharray="3 3" strokeWidth="1" vectorEffect="non-scaling-stroke" stroke="#d03b3b" opacity="0.7" />}
      <path d={d} fill="none" strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" vectorEffect="non-scaling-stroke" className="stroke-sky-500 dark:stroke-gold-300" />
      <line x1={X(ult.i)} x2={X(ult.i)} y1={Y(ult.v)} y2={Y(ult.v)} strokeWidth="8" strokeLinecap="round" vectorEffect="non-scaling-stroke" stroke={color} />
    </svg>
  );
}

const PALETA = ["#0ea5e9", "#0ca30c", "#ec835a", "#a78bfa", "#e0a800", "#14b8a6"];
export const colorSerie = (i) => PALETA[i % PALETA.length];

/**
 * Gráfico temporal de varias series (eje X en milisegundos).
 * series: [{ id, nombre, color, puntos: [{ x, valor|null, etiqueta? }], limites?: [{ valor, texto?, critico? }] }]
 * referencias: líneas rojas punteadas globales · barras: { nombre, unidad, puntos } dibujadas en una banda inferior con su propia escala.
 */
export function GraficoMulti({ titulo, unidad = "", series, referencias = [], dominio, dec = 1, barras = null, alto = 240, nota, extra = null, vacio = "No disponible / Datos insuficientes" }) {
  const [ref, ancho] = useAncho();
  const [ocultas, setOcultas] = useState([]);
  const [hov, setHov] = useState(null);
  const [tabla, setTabla] = useState(false);
  const [x0, x1] = dominio;
  const visibles = series.filter((s) => !ocultas.includes(s.id));
  const pts = visibles.flatMap((s) => s.puntos.filter((p) => p.valor !== null));
  const hayDatos = series.some((s) => s.puntos.some((p) => p.valor !== null)) || !!barras?.puntos.some((p) => p.valor > 0);

  const lims = visibles.flatMap((s) => s.limites ?? []);
  const todos = [...pts.map((p) => p.valor), ...referencias.map((r) => r.valor), ...lims.map((l) => l.valor)];
  let min = todos.length ? Math.min(...todos) : 0;
  let max = todos.length ? Math.max(...todos) : 1;
  const holgura = (max - min) * 0.1 || 1;
  min -= holgura;
  max += holgura;
  if (pts.every((p) => p.valor >= 0)) min = Math.max(0, min);

  const m = { i: 44, d: 12, a: 10, b: 24 };
  const bh = barras ? 44 : 0;
  const gap = barras ? 12 : 0;
  const w = ancho - m.i - m.d;
  const h = alto - m.a - m.b - bh - gap;
  const x = (v) => m.i + ((v - x0) / (x1 - x0)) * w;
  const y = (v) => m.a + h - ((v - min) / (max - min)) * h;
  const maxB = barras ? Math.max(1, ...barras.puntos.map((p) => p.valor ?? 0)) : 1;
  const baseB = alto - m.b;
  const nDias = Math.max(1, Math.round((x1 - x0) / DIA));
  const cada = Math.max(1, Math.ceil(nDias / Math.max(2, Math.floor(w / 56))));
  const ticks = [0, 0.5, 1].map((t) => min + (max - min) * t);
  const unaSerie = visibles.length <= 1;

  const candidatos = [
    ...visibles.flatMap((s, si) => s.puntos.filter((p) => p.valor !== null).map((p) => ({ ...p, nombre: s.nombre, color: s.color ?? colorSerie(series.indexOf(s)), unidad, dec, si }))),
    ...(barras ? barras.puntos.filter((p) => p.valor !== null).map((p) => ({ ...p, nombre: barras.nombre, color: "#38bdf8", unidad: barras.unidad, dec: 0 })) : []),
  ];
  const mover = (e) => {
    if (!candidatos.length) return;
    const v = x0 + ((e.clientX - e.currentTarget.getBoundingClientRect().left - m.i) / w) * (x1 - x0);
    setHov(candidatos.reduce((b, c) => (Math.abs(c.x - v) < Math.abs(b.x - v) ? c : b)));
  };
  const etiqueta = (p) => p.etiqueta ?? fechaHora(p.x);

  return (
    <figure ref={ref} className="min-w-0">
      <figcaption className="mb-1 flex items-start justify-between gap-2">
        <span className="text-sm font-semibold">{titulo}{unidad && <span className="font-normal text-canopy-600 dark:text-canopy-300"> ({unidad})</span>}</span>
        <span className="flex shrink-0 items-center gap-2">
          {extra}
          {hayDatos && <button type="button" onClick={() => setTabla(!tabla)} className="text-xs underline underline-offset-2 text-canopy-600 dark:text-canopy-300">{tabla ? "Ver gráfico" : "Ver tabla"}</button>}
        </span>
      </figcaption>
      {hayDatos && series.length > 1 && (
        <div className="mb-1 flex flex-wrap gap-1.5">
          {series.map((s, i) => {
            const off = ocultas.includes(s.id);
            return (
              <button key={s.id} type="button" aria-pressed={!off} onClick={() => setOcultas(off ? ocultas.filter((o) => o !== s.id) : [...ocultas, s.id])} className={`inline-flex items-center gap-1.5 rounded-full border border-canopy-200 px-2 py-0.5 text-[11px] dark:border-white/10 ${off ? "opacity-40 line-through" : ""}`}>
                <span aria-hidden="true" className="h-2 w-2 rounded-full" style={{ background: s.color ?? colorSerie(i) }} />{s.nombre}
              </button>
            );
          })}
        </div>
      )}
      {!hayDatos ? (
        <p className="grid place-items-center rounded-lg border border-dashed border-canopy-200 text-sm text-canopy-600 dark:border-white/10 dark:text-canopy-300" style={{ height: alto }}>{vacio}</p>
      ) : tabla ? (
        <div className="overflow-auto text-sm" style={{ height: alto }}>
          <table className="w-full">
            <tbody>
              {[...candidatos].sort((a, b) => a.x - b.x).slice(-300).map((c, k) => (
                <tr key={k} className="border-b border-canopy-100 dark:border-white/5"><td className="py-1">{c.nombre}</td><td className="py-1">{etiqueta(c)}</td><td className="py-1 text-right tabular-nums">{numero(c.valor, c.dec)} {c.unidad}</td></tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : (
        <div className="relative">
          <svg width={ancho} height={alto} onPointerMove={mover} onPointerLeave={() => setHov(null)} role="img" aria-label={titulo} className="block touch-pan-y">
            {ticks.map((t) => (
              <g key={t}>
                <line x1={m.i} x2={ancho - m.d} y1={y(t)} y2={y(t)} className="stroke-canopy-200/70 dark:stroke-white/10" />
                <text x={m.i - 6} y={y(t) + 4} textAnchor="end" className="fill-canopy-600 text-[11px] dark:fill-canopy-300">{numero(t, max - min < 5 ? 1 : 0)}</text>
              </g>
            ))}
            {Array.from({ length: Math.ceil(nDias / cada) }, (_, q) => q * cada).map((k) => (
              <text key={k} x={x(x0 + k * DIA + DIA / 2)} y={alto - 6} textAnchor="middle" className="fill-canopy-600 text-[11px] dark:fill-canopy-300">{diaCorto(claveDia(x0 + k * DIA + DIA / 2))}</text>
            ))}
            {barras && (
              <g>
                <line x1={m.i} x2={ancho - m.d} y1={baseB} y2={baseB} className="stroke-canopy-200 dark:stroke-white/10" />
                <text x={m.i - 6} y={baseB - bh + 8} textAnchor="end" className="fill-canopy-600 text-[10px] dark:fill-canopy-300">{numero(maxB, 0)} {barras.unidad}</text>
                {barras.puntos.map((p, k) => (p.valor > 0 ? <rect key={k} x={x(p.x) - Math.max(2, (w / nDias) * 0.6) / 2} width={Math.max(2, (w / nDias) * 0.6)} y={baseB - (p.valor / maxB) * bh} height={(p.valor / maxB) * bh} rx="2" fill="#38bdf8" opacity="0.85" /> : null))}
              </g>
            )}
            {visibles.map((s) => {
              const c = s.color ?? colorSerie(series.indexOf(s));
              let d = "";
              s.puntos.forEach((p, k) => {
                if (p.valor === null) return;
                d += `${k === 0 || s.puntos[k - 1].valor === null ? "M" : "L"}${x(p.x)},${y(p.valor)}`;
              });
              const pocos = s.puntos.filter((p) => p.valor !== null).length <= 40;
              return (
                <g key={s.id}>
                  {(s.limites ?? []).map((l, q) => (
                    <g key={q}>
                      <line x1={m.i} x2={ancho - m.d} y1={y(l.valor)} y2={y(l.valor)} strokeDasharray="5 4" strokeWidth="1.5" stroke={l.critico ? "#d03b3b" : c} opacity="0.85" />
                      {unaSerie && l.texto && <text x={ancho - m.d} y={y(l.valor) - 4} textAnchor="end" className="fill-canopy-800 text-[11px] dark:fill-canopy-100">{l.texto}</text>}
                    </g>
                  ))}
                  <path d={d} fill="none" stroke={c} strokeWidth="2" strokeLinejoin="round" />
                  {pocos && s.puntos.map((p, k) => (p.valor !== null ? <circle key={k} cx={x(p.x)} cy={y(p.valor)} r="3" fill={c} className="stroke-white dark:stroke-[#0f1b2c]" strokeWidth="2" /> : null))}
                </g>
              );
            })}
            {referencias.map((r) => (
              <g key={r.texto}>
                <line x1={m.i} x2={ancho - m.d} y1={y(r.valor)} y2={y(r.valor)} strokeDasharray="5 4" strokeWidth="1.5" stroke={r.color ?? "#d03b3b"} />
                <text x={ancho - m.d} y={y(r.valor) - 4} textAnchor="end" className="fill-canopy-800 text-[11px] dark:fill-canopy-100">{r.texto}</text>
              </g>
            ))}
            {hov && (
              <g>
                <line x1={x(hov.x)} x2={x(hov.x)} y1={m.a} y2={baseB} className="stroke-canopy-400/60" />
                {hov.si !== undefined && <circle cx={x(hov.x)} cy={y(hov.valor)} r="5" fill={hov.color} className="stroke-white dark:stroke-[#0f1b2c]" strokeWidth="2" />}
              </g>
            )}
          </svg>
          {hov && (
            <div className="pointer-events-none absolute top-0 z-10 -translate-x-1/2 whitespace-nowrap rounded-md border border-canopy-200 bg-white px-2 py-1 text-xs shadow dark:border-white/10 dark:bg-[#0f1b2c]" style={{ left: Math.min(ancho - 80, Math.max(80, x(hov.x))) }}>
              <span aria-hidden="true" className="mr-1 inline-block h-2 w-2 rounded-full" style={{ background: hov.color }} />
              <span className="text-canopy-600 dark:text-canopy-300">{hov.nombre} · {etiqueta(hov)}</span>{" "}
              <strong>{numero(hov.valor, hov.dec)} {hov.unidad}</strong>
            </div>
          )}
        </div>
      )}
      {nota && hayDatos && <p className="mt-1 text-[11px] text-canopy-600 dark:text-canopy-300">{nota}</p>}
    </figure>
  );
}
