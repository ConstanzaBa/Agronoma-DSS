import { createContext, useContext } from "react";
import { Card } from "../components/dashboard/ui.jsx";
import { ESTADOS } from "./config.js";

// Modo demo: todo lo que se dibuja bajo este contexto lleva la insignia SIMULADO.
export const ModoSimulado = createContext(false);
export const useSimulado = () => useContext(ModoSimulado);

const CLASE_INSIGNIA = "rounded border-2 border-dashed border-[#1a1a19] bg-[#fab219] px-1.5 py-px text-[10px] font-extrabold uppercase tracking-wider text-[#1a1a19]";

/** Insignia en línea. Solo se dibuja en modo demo. */
export function Insignia({ className = "" }) {
  return useSimulado() ? <span className={`${CLASE_INSIGNIA} ${className}`}>SIMULADO</span> : null;
}

/** Insignia pegada a la esquina de una tarjeta (el contenedor debe ser `relative`). */
export function Esquina() {
  return null; // el rótulo SIMULADO vive solo en el aviso superior de cada vista
}

/** Tarjeta del tablero: igual a Card, pero rotulada SIMULADO en modo demo. */
export function Panel({ className = "", children, ...props }) {
  return (
    <Card {...props} className={`relative ${className}`}>
      <Esquina />
      {children}
    </Card>
  );
}

// Paleta única de estados (verde cumple · ámbar/naranja vigilancia · rojo crítico · gris sin dato · azul desactualizado).
export const COLOR = { ok: "#0ca30c", vig: "#fab219", med: "#ec835a", crit: "#d03b3b", gris: "#8a8f98", azul: "#0ea5e9" };
export const colorPrioridad = { Alta: COLOR.crit, Media: COLOR.vig, "Revisar datos": COLOR.gris, Normal: COLOR.ok };
export const colorCondicion = { Crítica: COLOR.crit, "En riesgo": COLOR.vig, Normal: COLOR.ok, "No determinable": COLOR.gris };
export const colorSeveridad = { critical: COLOR.crit, warning: COLOR.vig, info: COLOR.azul };
export const textoSeveridad = { critical: "Crítica", warning: "Advertencia", info: "Informativa" };

const CORTO = { ok: "Cumple", leve: "Vigilancia", medio: "Vigilancia", critico: "Crítico", insuficiente: "Sin datos", desactualizado: "Desactualizado", info: "Contexto" };

// El estado se comunica con color + ícono + texto, nunca solo con color.
export function Estado({ estado, corto = false }) {
  const e = ESTADOS[estado];
  return (
    <span className="inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-semibold" title={e.texto}>
      <span aria-hidden="true" className="grid h-5 w-5 place-items-center rounded-full text-[11px] font-bold" style={{ background: e.color, color: estado === "leve" || estado === "medio" ? "#1a1a19" : "#fff" }}>
        {e.icono}
      </span>
      <span className={corto ? "sr-only" : ""}>{e.texto}</span>
    </span>
  );
}

/** Píldora de estado compacta (ícono + texto corto). El texto completo queda en el tooltip. */
export function Pastilla({ estado, texto }) {
  const e = ESTADOS[estado] ?? ESTADOS.info;
  return (
    <span title={e.texto} className="inline-flex items-center gap-1 whitespace-nowrap rounded-full border px-2 py-0.5 text-[11px] font-semibold leading-4" style={{ borderColor: e.color, background: `${e.color}22` }}>
      <span aria-hidden="true" style={{ color: e.color }}>{e.icono}</span>
      {texto ?? CORTO[estado]}
    </span>
  );
}

/** Etiqueta con punto de color para valores que no son un estado de KPI (prioridad, condición, severidad). */
export function Etiqueta({ color, children, className = "" }) {
  return (
    <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border px-2 py-0.5 text-[11px] font-semibold leading-4 ${className}`} style={{ borderColor: color, background: `${color}22` }}>
      <span aria-hidden="true" className="h-2 w-2 rounded-full" style={{ background: color }} />
      {children}
    </span>
  );
}

export const Titulo = ({ children, sub }) => (
  <div className="mb-3">
    <h2 className="text-base font-bold text-canopy-900 dark:text-white">{children}</h2>
    {sub && <p className="text-xs text-canopy-700/80 dark:text-canopy-200/70">{sub}</p>}
  </div>
);

/** Encabezado de sección de página (una por tema), con acción opcional a la derecha. */
export const Seccion = ({ id, titulo, sub, derecha, children }) => (
  <section id={id} className="scroll-mt-32 space-y-3">
    <div className="flex flex-wrap items-end justify-between gap-2">
      <div>
        <h2 className="text-base font-bold text-canopy-900 dark:text-white">{titulo}</h2>
        {sub && <p className="text-xs text-canopy-700/80 dark:text-canopy-200/70">{sub}</p>}
      </div>
      {derecha}
    </div>
    {children}
  </section>
);

/** Bloque plegable: cerrado cuando no hay nada que mirar, abierto cuando hay un problema. */
export function Plegable({ titulo, resumen, estado, abierto = false, children }) {
  return (
    <details open={abierto} className="group relative rounded-2xl border border-canopy-200/80 bg-white dark:border-white/10 dark:bg-[#0f1b2c]">
      <Esquina />
      <summary className="flex cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 [&::-webkit-details-marker]:hidden">
        <span aria-hidden="true" className="text-xs transition group-open:rotate-90">▸</span>
        <span className="text-sm font-semibold">{titulo}</span>
        <span className="ml-auto flex items-center gap-2 text-xs text-canopy-600 dark:text-canopy-300">{resumen}{estado && <Pastilla estado={estado} />}</span>
      </summary>
      <div className="border-t border-canopy-100 px-4 py-3 dark:border-white/5">{children}</div>
    </details>
  );
}

/** Mensaje positivo para «no hay nada que atender». */
export const TodoBien = ({ children }) => (
  <p className="flex items-center gap-2 py-1 text-sm text-canopy-700 dark:text-canopy-200">
    <span aria-hidden="true" className="grid h-5 w-5 place-items-center rounded-full text-[11px] font-bold text-white" style={{ background: COLOR.ok }}>✔</span>
    {children}
  </p>
);

export function Tabla({ columnas, filas, vacio = "Sin elementos.", onFila }) {
  if (!filas.length) return <p className="py-2 text-sm text-canopy-700/70 dark:text-canopy-200/60">{vacio}</p>;
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead>
          <tr className="border-b border-canopy-200 font-mono text-[10px] uppercase tracking-wider text-canopy-600 dark:border-white/10 dark:text-canopy-300">
            {columnas.map((c) => (
              <th key={c.titulo} scope="col" className={`px-2 py-1.5 font-medium ${c.clase ?? ""}`}>{c.titulo}</th>
            ))}
          </tr>
        </thead>
        <tbody>
          {filas.map((f, i) => (
            <tr key={f.clave ?? f.id ?? i} className="border-b border-canopy-100 align-middle last:border-0 hover:bg-canopy-50/70 dark:border-white/5 dark:hover:bg-white/5">
              {columnas.map((c, j) => (
                <td key={c.titulo} className={`px-2 py-1.5 ${c.clase ?? ""}`}>
                  {onFila && j === 0 ? (
                    <button type="button" onClick={() => onFila(f)} className="text-left font-semibold text-sky-700 underline-offset-2 hover:underline dark:text-sky-300">
                      {c.ver(f)}
                    </button>
                  ) : (
                    c.ver(f)
                  )}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
