// Escenarios del MODO DEMO (todo SIMULADO). Transforman el dataset simulado base para mostrar situaciones distintas.
// No tocan datos reales: solo se aplican cuando el origen es «simulado».
import { HORA, claveDia, sumarDias } from "./kpis.js";

export const SIM_BASE = { humedad: 0, tempSilo: 0, sensoresCaidos: 0, sinAtencion: false, cotizVieja: false };

export const PRESETS = [
  { id: "base", nombre: "Escenario mixto", desc: "Punto de partida con un poco de todo", sim: SIM_BASE },
  { id: "sano", nombre: "Campo sano", desc: "Humedad alta y silos frescos", sim: { ...SIM_BASE, humedad: 8, tempSilo: -8 } },
  { id: "sequia", nombre: "Sequía", desc: "Lotes secos: alertas hídricas críticas", sim: { ...SIM_BASE, humedad: -12 } },
  { id: "silo", nombre: "Silo recalentado", desc: "Temperatura de núcleo sobre el límite", sim: { ...SIM_BASE, tempSilo: 8 } },
  { id: "sensores", nombre: "Sensores caídos", desc: "Pérdida de telemetría en varios lotes", sim: { ...SIM_BASE, sensoresCaidos: 7 } },
  { id: "lenta", nombre: "Respuesta lenta", desc: "Alertas críticas sin atender y vencidas", sim: { ...SIM_BASE, sinAtencion: true } },
  { id: "mercado", nombre: "Cotización vencida", desc: "Sin precios vigentes para decidir", sim: { ...SIM_BASE, cotizVieja: true } },
  { id: "crisis", nombre: "Crisis combinada", desc: "Sequía + silo caliente + sin respuesta", sim: { humedad: -12, tempSilo: 8, sensoresCaidos: 3, sinAtencion: true, cotizVieja: true } },
];

const VENTANA = 5 * 24 * HORA; // el cambio de humedad / temperatura afecta a los últimos 5 días

export function aplicarEscenario(ds, sim) {
  if (!sim || Object.keys(SIM_BASE).every((k) => sim[k] === SIM_BASE[k])) return ds;
  const ahora = ds.ahora;
  const desde = ahora - VENTANA;
  const caidos = new Set([...ds.sensores].sort((a, b) => a.id - b.id).slice(0, sim.sensoresCaidos).map((s) => s.id));
  const hace = (h) => ahora - h * HORA;

  const lecturas = ds.lecturas
    .filter((l) => !(caidos.has(l.sensorId) && l.medidoEn > hace(30)))
    .map((l) => (sim.humedad && l.medidoEn >= desde ? { ...l, humedad: Math.min(100, Math.max(0, Math.round((l.humedad + sim.humedad) * 10) / 10)) } : l));

  const silos = ds.silos.map((s) => ({
    ...s,
    mediciones: sim.tempSilo ? s.mediciones.map((m) => (m.medidoEn >= desde ? { ...m, temp: Math.round((m.temp + sim.tempSilo) * 10) / 10 } : m)) : s.mediciones,
  }));

  let alertas = ds.alertas.map((a) => (sim.sinAtencion && a.severidad === "critical" ? { ...a, estado: "active", atendidaEn: null, resueltaEn: null } : a));
  // Las condiciones extremas generan sus alertas, como lo haría el sistema real.
  let id = 1000;
  const nueva = (tipo, entidad, titulo, h) => ({ id: ++id, tipo, severidad: "critical", estado: "active", loteId: entidad.loteId ?? null, siloId: entidad.siloId ?? null, titulo, activadaEn: hace(h), escaladaEn: null, atendidaEn: null, resueltaEn: null, simulada: true });
  if (sim.humedad <= -8) for (const l of ds.lotes.slice(0, 3)) alertas = [...alertas, nueva("moisture", { loteId: l.id }, `Humedad crítica en ${l.nombre}`, 14)];
  if (sim.tempSilo >= 6) alertas = [...alertas, nueva("silo_temp", { siloId: ds.silos[0].id }, `Temperatura crítica en ${ds.silos[0].nombre}`, 6)];

  const corte = claveDia(sumarDias(ahora, -6));
  const cotizaciones = sim.cotizVieja
    ? Object.fromEntries(Object.entries(ds.cotizaciones).map(([k, v]) => [k, v.filter((c) => c.fecha < corte)]))
    : ds.cotizaciones;

  return { ...ds, lecturas, silos, alertas, cotizaciones };
}
