import { PRESETS, SIM_BASE } from "./escenarios.js";

const igual = (a, b) => Object.keys(SIM_BASE).every((k) => a[k] === b[k]);
const signo = (n) => (n > 0 ? `+${n}` : `${n}`);

function Control({ etiqueta, valor, texto, min, max, onChange }) {
  return (
    <label className="block text-xs">
      <span className="flex justify-between gap-2"><span>{etiqueta}</span><strong className="tabular-nums">{texto}</strong></span>
      <input type="range" min={min} max={max} step="1" value={valor} onChange={(e) => onChange(Number(e.target.value))} className="mt-1 w-full accent-green-600 dark:accent-[#f2c84b]" />
    </label>
  );
}

/** Panel del modo demo: elegir una situación o ajustar las perillas y ver el tablero reaccionar en vivo. */
export default function Simulador({ sim, setSim }) {
  const set = (c) => setSim({ ...sim, ...c });
  return (
    <details open className="group rounded-2xl border border-canopy-200/80 bg-white dark:border-white/10 dark:bg-[#0f1b2c]">
      <summary className="flex cursor-pointer list-none items-center gap-2 px-4 py-3 [&::-webkit-details-marker]:hidden">
        <span aria-hidden="true" className="text-xs transition group-open:rotate-90">▸</span>
        <span className="text-sm font-semibold">Simulador de escenarios</span>
        <span className="ml-auto text-xs text-canopy-600 dark:text-canopy-300">Elegí una situación o movelo a mano</span>
      </summary>
      <div className="space-y-4 border-t border-canopy-100 px-4 py-3 dark:border-white/5">
        <div className="flex flex-wrap gap-2" role="group" aria-label="Situaciones">
          {PRESETS.map((p) => {
            const activo = igual(sim, p.sim);
            return (
              <button key={p.id} type="button" title={p.desc} aria-pressed={activo} onClick={() => setSim(p.sim)}
                className={`rounded-full border px-3 py-1 text-xs font-medium transition ${activo ? "border-green-700 bg-green-700 text-white dark:border-[#f2c84b] dark:bg-[#f2c84b] dark:text-[#1a1a19]" : "border-canopy-200 hover:border-sky-400 dark:border-white/10"}`}>
                {p.nombre}
              </button>
            );
          })}
        </div>
        <div className="grid gap-x-8 gap-y-3 sm:grid-cols-2 xl:grid-cols-3">
          <Control etiqueta="Humedad del suelo (últimos 5 días)" valor={sim.humedad} texto={`${signo(sim.humedad)} pts`} min={-15} max={10} onChange={(v) => set({ humedad: v })} />
          <Control etiqueta="Temperatura de silos (últimos 5 días)" valor={sim.tempSilo} texto={`${signo(sim.tempSilo)} °C`} min={-10} max={12} onChange={(v) => set({ tempSilo: v })} />
          <Control etiqueta="Sensores sin transmitir hace 30 h" valor={sim.sensoresCaidos} texto={`${sim.sensoresCaidos}`} min={0} max={10} onChange={(v) => set({ sensoresCaidos: v })} />
          <label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={sim.sinAtencion} onChange={(e) => set({ sinAtencion: e.target.checked })} className="accent-green-600" />Alertas críticas sin atender</label>
          <label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={sim.cotizVieja} onChange={(e) => set({ cotizVieja: e.target.checked })} className="accent-green-600" />Cotizaciones desactualizadas (6 días)</label>
          <button type="button" onClick={() => setSim(SIM_BASE)} className="justify-self-start rounded-lg border border-canopy-200 px-3 py-1 text-xs dark:border-white/10">Restablecer</button>
        </div>
      </div>
    </details>
  );
}
