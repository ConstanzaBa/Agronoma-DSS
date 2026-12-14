import { useState } from "react";
import { Panel as Card, COLOR, Etiqueta, Pastilla, Seccion, Tabla, colorSeveridad, textoSeveridad } from "../ui.jsx";
import { Grafico, GraficoMulti, colorSerie } from "../graficos.jsx";
import { diaCorto, numero, valorKpi } from "../formato.js";
import { claveCultivo } from "../kpis.js";
import { dominioPeriodo, humedadDiaria, humedadFranjas, lluviaDiaria, msDeFecha } from "../derivados.js";
import { Tendencia } from "./Ejecutiva.jsx";

const GRAFICOS = ["1.1", "1.2", "2.1", "2.2", "3.1", "3.2", "4.1", "4.2", "5.1", "5.2"];
const NOMBRE = { moisture: "Humedad de suelo", no_rain: "Sin lluvia", silo_temp: "Temperatura de silo", market: "Mercado", price_target: "Precio objetivo" };
const SECCIONES = [["campo", "Campo"], ["almacenamiento", "Almacenamiento"], ["alertas", "Alertas"], ["comercial", "Comercial"], ["kpi", "Tendencias KPI"]];

/** Barras horizontales apiladas: una fila por tipo de alerta, un tramo por severidad. */
function AlertasApiladas({ filas }) {
  if (!filas.length) return <p className="py-6 text-center text-sm text-canopy-600 dark:text-canopy-300">No hubo alertas en el período.</p>;
  const max = Math.max(...filas.map((f) => f.total));
  return (
    <div>
      <ul className="space-y-2">
        {filas.map((f) => (
          <li key={f.tipo} className="grid grid-cols-[8.5rem_1fr_2rem] items-center gap-2 text-sm">
            <span className="truncate">{NOMBRE[f.tipo] ?? f.tipo}</span>
            <span className="flex h-5 overflow-hidden rounded bg-canopy-100/60 dark:bg-white/5" role="img" aria-label={`${NOMBRE[f.tipo] ?? f.tipo}: ${["critical", "warning", "info"].filter((s) => f[s]).map((s) => `${f[s]} ${textoSeveridad[s].toLowerCase()}`).join(", ")}`}>
              {["critical", "warning", "info"].map((s) => (f[s] ? <span key={s} title={`${textoSeveridad[s]}: ${f[s]}`} className="grid place-items-center text-[11px] font-bold text-[#1a1a19]" style={{ width: `${(f[s] / max) * 100}%`, background: colorSeveridad[s], color: s === "warning" ? "#1a1a19" : "#fff" }}>{f[s]}</span> : null))}
            </span>
            <span className="text-right font-bold tabular-nums">{f.total}</span>
          </li>
        ))}
      </ul>
      <p className="mt-3 flex flex-wrap gap-2">{["critical", "warning", "info"].map((s) => <Etiqueta key={s} color={colorSeveridad[s]}>{textoSeveridad[s]}</Etiqueta>)}</p>
    </div>
  );
}

function HumedadLluvia({ t, ds }) {
  const [id, setId] = useState(null);
  const lote = t.hidrico.lotes.find((l) => l.id === id) ?? t.hidrico.lotes.find((l) => l.sensores > 0) ?? t.hidrico.lotes[0];
  if (!lote) return <p className="py-6 text-center text-sm">No hay lotes.</p>;
  return (
    <GraficoMulti
      titulo={`Humedad y lluvia · ${lote.nombre}`} unidad="%" dominio={dominioPeriodo(t)}
      extra={
        <select aria-label="Lote" value={lote.id} onChange={(e) => setId(Number(e.target.value))} className="rounded border border-canopy-200 bg-white px-1.5 py-0.5 text-xs dark:border-white/10 dark:bg-[#0f1b2c]">
          {t.hidrico.lotes.map((l) => <option key={l.id} value={l.id}>{l.nombre}</option>)}
        </select>
      }
      series={[{ id: "h", nombre: "Humedad mínima diaria", color: "#0ea5e9", puntos: humedadDiaria(ds, t, lote.id) }]}
      referencias={[{ valor: t.parametros.humedadCritica, texto: `Crítico ${t.parametros.humedadCritica} %` }, { valor: t.parametros.humedadAdvertencia, texto: `Advertencia ${t.parametros.humedadAdvertencia} %`, color: COLOR.vig }]}
      barras={{ nombre: "Lluvia", unidad: "mm", puntos: lluviaDiaria(ds, t, lote.id) }}
      nota="Lluvia: carga manual del lote (0 = sin registro). Úsela para confirmar un episodio seco antes de regar."
    />
  );
}

export default function Analitica({ t, ds }) {
  const origen = t.dias[0].inicio;
  const dominio = dominioPeriodo(t);
  const comercialOk = ds.fuentes?.comercial !== false;
  const tipos = {};
  for (const a of ds.alertas) {
    if (a.activadaEn < origen) continue;
    tipos[a.tipo] = tipos[a.tipo] ?? { tipo: a.tipo, total: 0, critical: 0, warning: 0, info: 0 };
    tipos[a.tipo][a.severidad] += 1;
    tipos[a.tipo].total += 1;
  }
  const filasAlertas = Object.values(tipos).sort((a, b) => b.critical - a.critical || b.total - a.total);

  const silos = t.almacenamiento.silos;
  const enPeriodo = (s) => (s.mediciones ?? []).filter((m) => m.medidoEn >= origen);
  const serieSilo = (campo) => silos.map((s, i) => ({
    id: String(s.id), nombre: s.nombre, color: colorSerie(i),
    puntos: enPeriodo(s).map((m) => ({ x: m.medidoEn, valor: m[campo] ?? null })),
  }));
  const sinHistorial = ds.fuentes?.historialSilos === false;
  const notaSilos = sinHistorial ? "Historial de mediciones no disponible: solo se muestra la última medición de cada silo." : "Punteada: límite del silo · roja: crítico.";

  const indices = silos.map((s, i) => ({
    id: String(s.id), nombre: s.nombre, color: colorSerie(i),
    puntos: (ds.indices?.[s.id] ?? []).filter((x) => x.calculadoEn >= origen).map((x) => ({ x: x.calculadoEn, valor: x.puntaje, etiqueta: `${x.veredicto}` })),
  }));
  const cultivos = [...new Map(silos.map((s) => [s.cultivoId, s.cultivo])).entries()];
  const cotiz = cultivos.map(([cid, nombre], i) => ({
    id: String(cid), nombre, color: colorSerie(i),
    puntos: (ds.cotizaciones?.[cid] ?? []).filter((c) => c.fecha >= t.dias[0].clave).map((c) => ({ x: msDeFecha(c.fecha), valor: c.precioUsd, etiqueta: diaCorto(c.fecha) })),
  }));
  const irA = (id) => document.getElementById(id)?.scrollIntoView({ behavior: "smooth", block: "start" });

  return (
    <div className="space-y-8">
      <nav aria-label="Secciones de analítica" className="flex flex-wrap gap-1.5">
        {SECCIONES.map(([id, n]) => <button key={id} type="button" onClick={() => irA(id)} className="rounded-full border border-canopy-200 px-3 py-1 text-xs font-medium hover:border-sky-400 dark:border-white/10">{n}</button>)}
      </nav>

      <Seccion id="campo" titulo="Campo · humedad del suelo" sub="Humedad mínima de cada lote por franja del intervalo esperado, con los umbrales crítico y de advertencia. Vista analítica de los últimos 15 días, independiente del horizonte de cada KPI.">
        <div className="grid gap-4 xl:grid-cols-2">
          <Card className="p-4">
            <GraficoMulti titulo="Humedad de suelo por lote" unidad="%" dominio={dominio}
              series={t.hidrico.lotes.map((l, i) => ({ id: String(l.id), nombre: l.nombre, color: colorSerie(i), puntos: humedadFranjas(ds, t, l.id) }))}
              referencias={[{ valor: t.parametros.humedadCritica, texto: `Crítico ${t.parametros.humedadCritica} %` }, { valor: t.parametros.humedadAdvertencia, texto: `Advertencia ${t.parametros.humedadAdvertencia} %`, color: COLOR.vig }]} />
          </Card>
          <Card className="p-4"><HumedadLluvia t={t} ds={ds} /></Card>
        </div>
      </Seccion>

      <Seccion id="almacenamiento" titulo="Almacenamiento · silos" sub="Mediciones de los últimos 15 días frente al límite de cada silo (vista analítica, independiente del horizonte de cada KPI).">
        <div className="grid gap-4 xl:grid-cols-2">
          <Card className="p-4">
            <GraficoMulti titulo="Temperatura de silos" unidad="°C" dominio={dominio} nota={notaSilos}
              series={serieSilo("temp").map((s, i) => ({ ...s, limites: [{ valor: silos[i].limiteTemp, texto: "Límite" }, { valor: silos[i].limiteTemp + t.parametros.margenTempCriticaC, texto: "Crítico", critico: true }] }))} />
          </Card>
          <Card className="p-4">
            <GraficoMulti titulo="Humedad del grano" unidad="%" dominio={dominio} nota={notaSilos}
              series={serieSilo("hum").map((s, i) => ({ ...s, limites: [{ valor: silos[i].humedadMax, texto: `Límite ${claveCultivo(silos[i].cultivo)}` }] }))} />
          </Card>
        </div>
      </Seccion>

      <Seccion id="alertas" titulo="Alertas de los últimos 15 días" sub="Vista analítica, independiente del horizonte de cada KPI.">
        <div className="grid gap-4 xl:grid-cols-2">
          <Card className="p-4">
            <p className="mb-3 text-sm font-semibold">Por tipo y severidad</p>
            <AlertasApiladas filas={filasAlertas} />
          </Card>
          <Card className="p-4">
            <p className="mb-1 text-sm font-semibold">Primera frente a segunda mitad</p>
            <p className="mb-2 text-xs text-canopy-600 dark:text-canopy-300">Promedio de la primera mitad de la serie de cada KPI contra el de la segunda. No aplica a series acumuladas.</p>
            <Tabla
              filas={GRAFICOS.map((id) => ({ ...t.kpis[id], clave: id }))}
              columnas={[
                { titulo: "KPI", ver: (k) => `${k.id} · ${k.nombre}` },
                { titulo: "1.ª", ver: (k) => (k.serieAcumulada ? "—" : numero(k.tendencia.primera, 1)), clase: "text-right tabular-nums" },
                { titulo: "2.ª", ver: (k) => (k.serieAcumulada ? "—" : numero(k.tendencia.segunda, 1)), clase: "text-right tabular-nums" },
                { titulo: "Cambio", ver: (k) => (k.serieAcumulada ? <span className="text-xs text-canopy-600 dark:text-canopy-300">acumulada</span> : k.tendencia.delta === null ? "—" : <Tendencia k={k} />) },
              ]}
            />
          </Card>
        </div>
      </Seccion>

      <Seccion id="comercial" titulo="Comercial · índice de venta y cotización">
        {comercialOk ? (
          <div className="grid gap-4 xl:grid-cols-2">
            <Card className="p-4">
              <GraficoMulti titulo="Índice de venta por silo" unidad="puntos" dominio={dominio} dec={0} nota="Cada punto es un cálculo del índice; el veredicto figura en la ficha del punto." series={indices} />
            </Card>
            <Card className="p-4">
              <GraficoMulti titulo="Cotización por cultivo" unidad="USD/t" dominio={dominio} series={cotiz} />
            </Card>
          </div>
        ) : (
          <Card className="p-4 text-sm">No disponible: los datos comerciales son solo para el administrador.</Card>
        )}
      </Seccion>

      <Seccion id="kpi" titulo="Tendencias de KPI" sub="Evolución diaria con el horizonte propio de cada KPI (7, 15 o 30 días) y la meta propuesta punteada.">
        <div className="grid gap-4 xl:grid-cols-2">
          {GRAFICOS.map((id) => {
            const k = t.kpis[id];
            return (
              <Card key={id} className="p-4">
                <Grafico
                  titulo={`${id} · ${k.nombre}`}
                  unidad={k.unidad}
                  extra={<span className="flex items-center gap-2"><strong className="text-sm tabular-nums">{valorKpi(k)}</strong><Pastilla estado={k.estado} /></span>}
                  puntos={k.serie.map((p) => ({ etiqueta: diaCorto(p.dia), valor: p.valor }))}
                  referencias={k.meta ? [{ valor: k.meta.valor, texto: "Meta propuesta" }] : []}
                />
              </Card>
            );
          })}
        </div>
      </Seccion>
    </div>
  );
}
