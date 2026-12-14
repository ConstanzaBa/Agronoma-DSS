// Series DERIVADAS de los datos ya cargados, solo para dibujar. No tocan los KPI ni piden nada al servidor.
import { DIA, claveDia } from "./kpis.js";

const lecturaOk = (ds, t) => (l) =>
  (ds.origen === "simulado" || t.incluirSimulados || !l.simulada) && Number.isFinite(l.humedad) && l.humedad >= 0 && l.humedad <= 100;

/** Humedad mínima del lote por franja del intervalo esperado (misma regla que el detalle del lote). */
export function humedadFranjas(ds, t, loteId) {
  const origen = t.dias[0].inicio;
  const paso = t.parametros.intervaloEsperadoH * 3_600_000;
  const n = Math.max(1, Math.ceil((t.ahora - origen) / paso));
  const min = Array(n).fill(null);
  const ok = lecturaOk(ds, t);
  for (const l of ds.lecturas) {
    if (l.loteId !== loteId || l.medidoEn < origen || l.medidoEn > t.ahora || !ok(l)) continue;
    const i = Math.floor((l.medidoEn - origen) / paso);
    if (i >= 0 && i < n) min[i] = min[i] === null ? l.humedad : Math.min(min[i], l.humedad);
  }
  return min.map((valor, i) => ({ x: origen + i * paso + paso / 2, valor }));
}

/** Humedad mínima del lote por día calendario. */
export function humedadDiaria(ds, t, loteId) {
  const ok = lecturaOk(ds, t);
  return t.dias.map((d) => {
    const v = ds.lecturas.filter((l) => l.loteId === loteId && l.medidoEn >= d.inicio && l.medidoEn < d.fin && ok(l)).map((l) => l.humedad);
    return { x: d.inicio + DIA / 2, valor: v.length ? Math.min(...v) : null, etiqueta: claveDia(d.inicio).slice(8, 10) + "/" + claveDia(d.inicio).slice(5, 7) };
  });
}

/** Lluvia registrada (carga manual) del lote, en mm por día. 0 = sin registro. */
export function lluviaDiaria(ds, t, loteId) {
  return t.dias.map((d) => ({
    x: d.inicio + DIA / 2,
    valor: ds.lluvias.filter((r) => r.loteId === loteId && r.fecha === d.clave).reduce((s, r) => s + r.mm, 0),
    etiqueta: d.clave.slice(8, 10) + "/" + d.clave.slice(5, 7),
  }));
}

export const dominioPeriodo = (t) => [t.dias[0].inicio, t.dias.at(-1).fin];
export const msDeFecha = (f) => new Date(`${f}T12:00:00`).getTime();
