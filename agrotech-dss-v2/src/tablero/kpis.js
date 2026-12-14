// Motor de KPI: funciones puras sobre un «dataset» normalizado (ver demoData.js y apiData.js).
// Todas las fechas son milisegundos desde época; las jornadas son días calendario locales.
import { ESTADOS, FICHAS, HORIZONTES as H, OBJETIVOS, PARAMETROS } from "./config.js";

export const HORA = 3_600_000;
export const DIA = 24 * HORA;

// ── utilidades ──────────────────────────────────────────────────────────────
export const inicioDia = (ms) => new Date(ms).setHours(0, 0, 0, 0);
export const sumarDias = (ms, n) => {
  const d = new Date(ms);
  d.setDate(d.getDate() + n);
  return d.getTime();
};
export const claveDia = (ms) => {
  const d = new Date(ms);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
};
const sum = (a) => a.reduce((s, x) => s + x, 0);
const media = (a) => (a.length ? sum(a) / a.length : null);
const pct = (num, den) => (den > 0 ? (num / den) * 100 : null);
export const percentil = (valores, p) => {
  if (!valores.length) return null;
  const o = [...valores].sort((a, b) => a - b);
  return o[Math.max(0, Math.ceil((p / 100) * o.length) - 1)];
};
const agrupar = (lista, clave) => {
  const m = new Map();
  for (const x of lista) {
    const k = x[clave];
    if (!m.has(k)) m.set(k, []);
    m.get(k).push(x);
  }
  return m;
};
export const peorEstado = (estados) =>
  estados.reduce((p, e) => (ESTADOS[e].peso > ESTADOS[p].peso ? e : p), "ok");

/** Distancia a la meta; 0 si se cumple. */
export function brecha(valor, meta) {
  const d = meta.op === ">=" ? meta.valor - valor : valor - meta.valor;
  return d > 1e-9 ? d : 0;
}

/** Cumple la meta o no y, si no cumple, con qué severidad. */
export function evaluar(valor, meta, [leve, medio] = [5, 15]) {
  if (valor === null || valor === undefined || Number.isNaN(valor)) return "insuficiente";
  if (!meta) return "info";
  const d = brecha(valor, meta);
  if (d === 0) return "ok";
  return d <= leve + 1e-9 ? "leve" : d <= medio + 1e-9 ? "medio" : "critico";
}

export function jornadas(ahora, dias) {
  const primero = sumarDias(inicioDia(ahora), -(dias - 1));
  return Array.from({ length: dias }, (_, i) => {
    const inicio = sumarDias(primero, i);
    const fin = Math.min(sumarDias(primero, i + 1), ahora);
    return { clave: claveDia(inicio), inicio, fin, parcial: sumarDias(primero, i + 1) > ahora };
  });
}

/** Ventana móvil de `n` jornadas que termina en la jornada `i` de un historial diario: [desde, hasta) como índices (se corta al inicio del historial). */
const rango = (i, n) => [Math.max(0, i - n + 1), i + 1];
/** Últimos `n` elementos (los puntos diarios que se grafican de cada KPI). */
const ultimos = (a, n) => (n > 0 ? a.slice(-n) : []);

function tendencia(serie) {
  const mitad = Math.floor(serie.length / 2);
  const prom = (a) => media(a.map((p) => p.valor).filter((v) => v !== null));
  const primera = prom(serie.slice(0, mitad));
  const segunda = prom(serie.slice(mitad));
  const conDato = serie.filter((p) => p.valor !== null);
  const [previo, ultimo] = conDato.slice(-2);
  return {
    primera,
    segunda,
    delta: primera === null || segunda === null ? null : segunda - primera,
    vsAyer: ultimo === undefined ? null : ultimo.valor - previo.valor,
  };
}

function kpi(id, valor, serie = [], extra = {}) {
  const ficha = FICHAS[id];
  return {
    id,
    ...ficha,
    valor,
    serie,
    tendencia: tendencia(serie),
    estado: evaluar(valor, ficha.meta, ficha.brechas),
    serieAcumulada: ["2.1", "3.1", "3.2", "4.4"].includes(id),
    ...extra,
  };
}

// ── Perspectiva 1: calidad del dato ─────────────────────────────────────────
const tieneRecepcion = (l) => Number.isFinite(l.recibidoEn) && Number.isFinite(l.medidoEn);
const latMin = (l) => Math.max(0, (l.recibidoEn - l.medidoEn) / 60_000);
const lecturaValida = (l) => Number.isFinite(l.humedad) && l.humedad >= 0 && l.humedad <= 100;

function calidad(ds, p, dias, diasH, ahora, lecturasPorSensor) {
  const I = p.intervaloEsperadoH * HORA;
  const ventana = I + p.toleranciaMin * 60_000;
  const origen = diasH[0].inicio;
  const origenPeriodo = dias[0].inicio;
  const sensores = ds.sensores.filter((s) => s.activo);

  // Franjas del tamaño del intervalo: así un sensor que transmite de más no tapa a otro que no transmite.
  const porSensor = sensores.map((s) => {
    const lect = lecturasPorSensor.get(s.id) ?? [];
    const cubiertas = new Set(lect.filter(lecturaValida).map((l) => Math.floor((l.medidoEn - origen) / I)));
    const porDia = diasH.map((d) => {
      let esperadas = 0;
      let recibidas = 0;
      for (let k = Math.ceil((d.inicio - origen) / I); origen + k * I < d.fin; k++) {
        const ini = origen + k * I;
        if (ini + I > ahora) break; // franja en curso: todavía no se exige
        if (s.altaEn && ini < s.altaEn) continue;
        esperadas++;
        if (cubiertas.has(k)) recibidas++;
      }
      return { esperadas, recibidas };
    });
    const ultima = lect.length ? lect[lect.length - 1] : null;
    const [a7, b7] = rango(diasH.length - 1, H["1.1"].ventana);
    return {
      sensor: s,
      porDia,
      esperadas: sum(porDia.slice(a7, b7).map((x) => x.esperadas)),
      recibidas: sum(porDia.slice(a7, b7).map((x) => x.recibidas)),
      ultimaLectura: ultima?.medidoEn ?? null,
      sinActividad: !ultima || ahora - ultima.medidoEn > ventana,
      latenciaP95: percentil(lect.filter(tieneRecepcion).map(latMin), 95),
    };
  });

  // 1.1: ventana móvil de 7 días que termina en cada jornada; un día sin franjas esperadas no suma nada (nunca cuenta como favorable).
  const cobertura = (i) => {
    const [a, b] = rango(i, H["1.1"].ventana);
    const en = (campo) => sum(porSensor.map((x) => sum(x.porDia.slice(a, b).map((c) => c[campo]))));
    return pct(en("recibidas"), en("esperadas"));
  };
  const i0 = diasH.length - Math.min(H["1.1"].serie, diasH.length);
  const s11 = ultimos(diasH, H["1.1"].serie).map((d, j) => ({ dia: d.clave, valor: cobertura(i0 + j) }));
  const v11 = cobertura(diasH.length - 1);

  const s12 = ultimos(diasH, H["1.2"].serie).map((d) => {
    const t = d.fin;
    const vigentes = sensores.filter((s) => !s.altaEn || s.altaEn <= t - I);
    const mudos = vigentes.filter(
      (s) => !(lecturasPorSensor.get(s.id) ?? []).some((l) => l.medidoEn <= t && t - l.medidoEn <= ventana),
    );
    return { dia: d.clave, valor: pct(mudos.length, vigentes.length), afectados: mudos.length };
  });
  const v12 = pct(porSensor.filter((x) => x.sinActividad).length, porSensor.length);

  const enHistorial = [...lecturasPorSensor.values()].flat().filter((l) => l.medidoEn >= origen);
  // 1.3: valor diario (jornada actual) + tendencia de los últimos 7 días.
  const s13 = ultimos(diasH, H["1.3"].serie).map((d) => {
    const v = enHistorial
      .filter((l) => tieneRecepcion(l) && l.medidoEn >= d.inicio && l.medidoEn < d.fin)
      .map(latMin);
    return { dia: d.clave, valor: percentil(v, 95), mediana: percentil(v, 50), maximo: v.length ? Math.max(...v) : null };
  });

  // Fuera de secuencia: llegó después de otra con número de secuencia mayor.
  const fueraDeSecuencia = [];
  for (const lista of lecturasPorSensor.values()) {
    let max = -Infinity;
    for (const l of [...lista].filter((x) => tieneRecepcion(x) && Number.isFinite(x.secuencia)).sort((a, b) => a.recibidoEn - b.recibidoEn)) {
      if (l.secuencia < max && l.medidoEn >= origenPeriodo) fueraDeSecuencia.push(l);
      else max = Math.max(max, l.secuencia);
    }
  }

  const hoyLat = s13.at(-1);
  const k13 = kpi("1.3", hoyLat?.valor ?? null, s13, { mediana: hoyLat?.mediana ?? null, maximo: hoyLat?.maximo ?? null });
  if (k13.valor === null) {
    k13.nota = enHistorial.some(tieneRecepcion)
      ? "Sin lecturas con hora de recepción en la jornada actual: no se completa con el día anterior."
      : "No disponible: las lecturas recibidas no informan la hora de recepción (recibido_en).";
  }
  const secuenciaDisponible = enHistorial.filter((l) => l.medidoEn >= origenPeriodo).some((l) => tieneRecepcion(l) && Number.isFinite(l.secuencia));

  return {
    secuenciaDisponible,
    kpis: [
      kpi("1.1", v11, s11),
      kpi("1.2", v12, s12),
      k13,
    ],
    sensores: porSensor.map((x) => ({
      ...x.sensor,
      cobertura: pct(x.recibidas, x.esperadas),
      ultimaLectura: x.ultimaLectura,
      sinActividad: x.sinActividad,
      latenciaP95: x.latenciaP95,
    })),
    fueraDeSecuencia,
  };
}

// ── Perspectiva 2: condición productiva ─────────────────────────────────────
function unir(intervalos) {
  const o = [...intervalos].sort((a, b) => a[0] - b[0]);
  const r = [];
  for (const [a, b] of o) {
    if (r.length && a <= r[r.length - 1][1]) r[r.length - 1][1] = Math.max(r[r.length - 1][1], b);
    else r.push([a, b]);
  }
  return r;
}
const solape = (intervalos, a, b) => sum(intervalos.map(([x, y]) => Math.max(0, Math.min(y, b) - Math.max(x, a))));

function bajoUmbral(sensores, lecturasPorSensor, umbral, p, ahora) {
  const I = p.intervaloEsperadoH * HORA;
  const tramos = [];
  for (const s of sensores) {
    const l = (lecturasPorSensor.get(s.id) ?? []).filter(lecturaValida);
    l.forEach((x, i) => {
      if (x.humedad >= umbral) return;
      // El valor vale hasta la lectura siguiente; ante un hueco no se extrapola más de 1,5 intervalos.
      const fin = Math.min(l[i + 1]?.medidoEn ?? Infinity, x.medidoEn + 1.5 * I, ahora);
      if (fin > x.medidoEn) tramos.push([x.medidoEn, fin]);
    });
  }
  return unir(tramos);
}

const atencionDe = (a) => a.atendidaEn ?? a.resueltaEn ?? null;

function hidrico(ds, p, diasH, ahora, lecturasPorSensor) {
  const I = p.intervaloEsperadoH * HORA;
  const V = H["2.1"].ventana; // 2.1, 2.2 y 2.3: acumulado móvil de 15 días
  const origen = diasH[0].inicio;
  const origenV = diasH[Math.max(0, diasH.length - V)].inicio;
  const alertasHumedad = ds.alertas.filter((a) => a.tipo === "moisture");

  const lotes = ds.lotes.map((lote) => {
    const sensores = ds.sensores.filter((s) => s.activo && s.loteId === lote.id);
    const lect = sensores.flatMap((s) => lecturasPorSensor.get(s.id) ?? []);
    const criticos = bajoUmbral(sensores, lecturasPorSensor, p.humedadCritica, p, ahora);
    const advertencia = bajoUmbral(sensores, lecturasPorSensor, p.humedadAdvertencia, p, ahora);
    const franjas = new Set(lect.map((l) => Math.floor((l.medidoEn - origen) / I)));

    const porDiaH = diasH.map((d) => {
      let esperadas = 0;
      let cubiertas = 0;
      for (let k = Math.ceil((d.inicio - origen) / I); origen + k * I + I <= d.fin; k++) {
        esperadas++;
        if (franjas.has(k)) cubiertas++;
      }
      const sinAtencion = criticos.some(([a, b]) => {
        const sostenido = a + p.horasSostenida * HORA;
        if (!(sostenido <= Math.min(b, d.fin) && b > d.inicio)) return false;
        return !alertasHumedad.some((al) => {
          const at = atencionDe(al);
          return al.loteId === lote.id && at !== null && at >= a && at <= d.fin;
        });
      });
      const evaluable = sensores.length > 0 && (sinAtencion || (esperadas > 0 && cubiertas / esperadas >= p.coberturaMinimaJornada));
      return {
        dia: d.clave,
        monitoreada: sensores.length > 0 && (esperadas > 0 || sinAtencion),
        evaluable,
        cumple: evaluable && !sinAtencion,
        horasCriticas: solape(criticos, d.inicio, d.fin) / HORA,
        horasAdvertencia: solape(advertencia, d.inicio, d.fin) / HORA,
      };
    });

    const porDia = porDiaH.slice(-V);

    // Humedad actual: el sensor vigente más seco del lote.
    const actuales = sensores
      .map((s) => (lecturasPorSensor.get(s.id) ?? []).at(-1))
      .filter((l) => l && lecturaValida(l) && ahora - l.medidoEn <= I + p.toleranciaMin * 60_000);
    return {
      ...lote,
      sensores: sensores.length,
      sensoresVigentes: actuales.length,
      humedadActual: actuales.length ? Math.min(...actuales.map((l) => l.humedad)) : null,
      porDia, // últimos 15 días (ventana de los KPI 2.x)
      porDiaH, // historial completo, para las ventanas móviles
      horasCriticas: sum(porDia.map((x) => x.horasCriticas)),
      horasAdvertencia: sum(porDia.map((x) => x.horasAdvertencia)),
      jornadasIncumplidas: porDia.filter((x) => x.evaluable && !x.cumple).length,
      recurrencia: ds.alertas.filter(
        (a) => (a.tipo === "moisture" || a.tipo === "no_rain") && a.loteId === lote.id && a.activadaEn >= origenV,
      ).length,
    };
  });

  const celdas = (i) => lotes.map((l) => l.porDiaH[i]);
  const iV = diasH.length - Math.min(H["2.1"].serie, diasH.length);
  const diasSerie = ultimos(diasH, H["2.1"].serie);
  // 2.1: cada punto es la ventana móvil de 15 días que termina ese día.
  const s21 = diasSerie.map((d, j) => {
    const [a, b] = rango(iV + j, V);
    const ev = lotes.flatMap((l) => l.porDiaH.slice(a, b)).filter((c) => c.evaluable);
    return { dia: d.clave, valor: pct(ev.filter((c) => c.cumple).length, ev.length) };
  });
  const todas = lotes.flatMap((l) => l.porDia).filter((c) => c.monitoreada);
  const evaluables = todas.filter((c) => c.evaluable);
  const v21 = pct(evaluables.filter((c) => c.cumple).length, evaluables.length);
  const sinEvaluar = todas.length - evaluables.length;
  const k21 = kpi("2.1", v21, s21, { evaluables: evaluables.length, sinEvaluar });
  // Si faltan muchos datos, un valor «bueno» no es concluyente.
  if (k21.estado === "ok" && sinEvaluar > todas.length * 0.1) k21.estado = "insuficiente";

  const hayDatos = evaluables.length > 0;
  return {
    kpis: [
      k21,
      kpi("2.2", hayDatos ? sum(lotes.map((l) => l.horasCriticas)) : null,
        diasSerie.map((d, j) => ({ dia: d.clave, valor: celdas(iV + j).some((c) => c.evaluable) ? sum(celdas(iV + j).map((c) => c.horasCriticas)) : null }))),
      kpi("2.3", ds.fuentes.alertas ? sum(lotes.map((l) => l.recurrencia)) : null),
    ],
    lotes,
  };
}

// ── Perspectiva 3: gestión de alertas ───────────────────────────────────────
export const inicioCritico = (a) => (a.severidad === "critical" ? (a.escaladaEn ?? a.activadaEn) : null);

function alertas(ds, p, diasH, ahora) {
  const plazo = p.plazoAtencionH * HORA;
  const criticas = ds.alertas
    .filter((a) => a.severidad === "critical")
    .map((a) => ({ ...a, inicio: inicioCritico(a), atencion: atencionDe(a) }));
  const abiertaEn = (a, t) => a.inicio <= t && (a.atencion === null || a.atencion > t) && a.estado !== "resolved";

  // Foto del instante t: 3.1 y 3.2 acumulan una ventana móvil de 30 días que termina en t; 3.3 es el estado a ese instante.
  const alCierre = (t, ventana = H["3.1"].ventana) => {
    const desde = sumarDias(inicioDia(t), -(ventana - 1));
    const del = criticas.filter((a) => a.inicio >= desde && a.inicio <= t);
    const atendidas = del.filter((a) => a.atencion !== null && a.atencion <= t);
    const evaluables = del.filter((a) => (a.atencion !== null && a.atencion <= t) || t - a.inicio >= plazo);
    const enPlazo = atendidas.filter((a) => a.atencion - a.inicio <= plazo);
    return {
      generadas: del.length,
      evaluables: evaluables.length,
      enPlazo: enPlazo.length,
      cumplimiento: pct(enPlazo.length, evaluables.length),
      tiempoMedio: media(atendidas.map((a) => Math.max(0, a.atencion - a.inicio) / HORA)),
      vencidas: criticas.filter((a) => a.inicio <= t && t - a.inicio > p.vencidaH * HORA && (a.atencion === null || a.atencion > t) && !(a.estado === "resolved" && a.resueltaEn <= t)).length,
    };
  };

  const fotos = ultimos(diasH, H["3.1"].serie).map((d) => ({ dia: d.clave, ...alCierre(d.fin) }));
  const fotos33 = ultimos(diasH, H["3.3"].serie).map((d) => ({ dia: d.clave, ...alCierre(d.fin) }));
  const hoy = alCierre(ahora);
  const hay = ds.fuentes.alertas;
  const serie = (campo, f = fotos) => f.map((x) => ({ dia: x.dia, valor: hay ? x[campo] : null }));

  const k31 = kpi("3.1", hay ? hoy.cumplimiento : null, serie("cumplimiento"), { detalle: hoy });
  const k32 = kpi("3.2", hay ? hoy.tiempoMedio : null, serie("tiempoMedio"));
  const k33 = kpi("3.3", hay ? hoy.vencidas : null, serie("vencidas", fotos33));
  if (hay && hoy.evaluables === 0) k31.nota = "No hubo alertas críticas evaluables en los últimos 30 días.";

  const abiertas = ds.alertas
    .filter((a) => a.estado === "active")
    .map((a) => {
      const inicio = inicioCritico(a) ?? a.activadaEn;
      return { ...a, antiguedadH: (ahora - inicio) / HORA, vencida: a.severidad === "critical" && ahora - inicio > p.vencidaH * HORA };
    })
    .sort((a, b) => (b.severidad === "critical") - (a.severidad === "critical") || b.antiguedadH - a.antiguedadH);

  return {
    kpis: [k31, k32, k33],
    abiertas,
    criticasAbiertas: criticas.filter((a) => abiertaEn(a, ahora)).length,
  };
}

// ── Perspectiva 4: almacenamiento ───────────────────────────────────────────
export const claveCultivo = (nombre) => {
  const n = String(nombre ?? "").normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase();
  return n.includes("soja") ? "soja" : n.includes("maiz") ? "maiz" : n.includes("trigo") ? "trigo" : n.includes("girasol") ? "girasol" : "otro";
};

export function stockEn(silo, t) {
  if (!silo.movimientos) return silo.stockActual ?? 0;
  const hasta = claveDia(t);
  const s = sum(silo.movimientos.filter((m) => m.fecha <= hasta).map((m) => (m.direccion === "in" ? m.toneladas : -m.toneladas)));
  return Math.round(s * 100) / 100;
}

const medicionEn = (silo, t) => silo.mediciones.filter((m) => m.medidoEn <= t).at(-1) ?? null;

export function condicionSilo(silo, med, t, p = PARAMETROS) {
  if (!med) return "sin_datos";
  const humMax = silo.limiteHumedad ?? p.humedadGranoMax[claveCultivo(silo.cultivo)];
  const critica = med.temp > silo.limiteTemp + p.margenTempCriticaC || med.hum > humMax + p.margenHumCriticaPct;
  // Una condición crítica conocida se mantiene visible aunque la medición haya envejecido.
  if (critica) return "critica";
  if (t - med.medidoEn > p.vigenciaMedicionH * HORA) return "desactualizada";
  return med.temp > silo.limiteTemp || med.hum > humMax ? "vigilancia" : "normal";
}

function almacenamiento(ds, p, diasH, ahora) {
  const hay = ds.fuentes.silos;
  const foto = (t) =>
    ds.silos.map((s) => {
      const med = medicionEn(s, t);
      return { id: s.id, stock: stockEn(s, t), medicion: med, condicion: condicionSilo(s, med, t, p) };
    });
  const resumen = (f) => {
    const total = sum(f.map((x) => x.stock));
    const de = (...c) => sum(f.filter((x) => c.includes(x.condicion)).map((x) => x.stock));
    return {
      total,
      seguras: de("normal", "vigilancia"),
      enRiesgo: de("critica"),
      sinDatos: de("sin_datos"),
      desactualizadas: de("desactualizada"),
      pctSeguras: pct(de("normal", "vigilancia"), total),
    };
  };

  const fotosH = diasH.map((d) => ({ dia: d.clave, ...resumen(foto(d.fin)) }));
  const actual = foto(ahora);
  const hoy = resumen(actual);
  // Sin historial de mediciones solo se conoce el estado de HOY: los días anteriores no se reconstruyen.
  const histOk = ds.fuentes.historialSilos !== false;
  const ver = (i) => hay && (histOk || i === fotosH.length - 1);
  const recorte = (id, campo, f = (x) => x[campo]) => ultimos(fotosH.map((x, i) => ({ dia: x.dia, valor: ver(i) ? f(x) : null })), H[id].serie);
  const NOTA_HIST = "Serie diaria no disponible: el servidor no expone el historial de mediciones de silo. Solo vale el dato de hoy.";
  const capacidad = sum(ds.silos.map((s) => s.capacidad));

  const k41 = kpi("4.1", hay ? hoy.pctSeguras : null, recorte("4.1", "pctSeguras"), { detalle: hoy });
  if (hay && !histOk) k41.nota = NOTA_HIST;
  // Si el incumplimiento se debe solo a falta de datos (no a riesgo comprobado), no se declara «crítico».
  if (hay && k41.estado !== "ok" && hoy.total > 0 && (hoy.enRiesgo / hoy.total) * 100 <= 100 - FICHAS["4.1"].meta.valor) {
    k41.estado = hoy.sinDatos >= hoy.desactualizadas ? "insuficiente" : "desactualizado";
  }

  const k42 = kpi("4.2", hay ? hoy.enRiesgo : null, recorte("4.2", "enRiesgo"));
  if (hay && !histOk) k42.nota = NOTA_HIST;

  // 4.4: cada episodio de temperatura crítica debe tener su alerta crítica en la misma jornada.
  const origen = diasH[Math.max(0, diasH.length - H["4.4"].ventana)].inicio; // 4.4: ventana móvil de 30 días
  const episodios = [];
  for (const s of ds.silos) {
    let enEpisodio = false;
    for (const m of s.mediciones) {
      const critica = m.temp > s.limiteTemp + p.margenTempCriticaC;
      if (critica && !enEpisodio && m.medidoEn >= origen) {
        const dia = claveDia(m.medidoEn);
        const conAlerta = ds.alertas.some(
          (a) => a.tipo === "silo_temp" && a.siloId === s.id && a.severidad === "critical" &&
            claveDia(a.activadaEn) <= dia && (claveDia(inicioCritico(a)) === dia || a.resueltaEn === null || a.resueltaEn >= m.medidoEn),
        );
        episodios.push({ siloId: s.id, medidoEn: m.medidoEn, conAlerta });
      }
      enEpisodio = critica;
    }
  }
  const puede44 = hay && histOk && ds.fuentes.alertas;
  const v44 = puede44 ? pct(episodios.filter((e) => e.conAlerta).length, episodios.length) : null;
  const s44 = ultimos(diasH, H["4.4"].serie).map((d) => {
    const hasta = episodios.filter((e) => e.medidoEn <= d.fin);
    const sinFuentes = !puede44;
    return { dia: d.clave, valor: sinFuentes ? null : hasta.length ? pct(hasta.filter((e) => e.conAlerta).length, hasta.length) : 100 };
  });
  const k44 = kpi("4.4", v44, s44, { episodios });
  if (hay && !histOk) {
    k44.nota = "No disponible: sin historial de mediciones de silo no se pueden identificar los episodios de temperatura crítica.";
  } else if (puede44 && episodios.length === 0) {
    k44.valor = 100;
    k44.estado = "ok";
    k44.nota = "Sin episodios de temperatura crítica en los últimos 30 días.";
  }

  return {
    kpis: [
      k41,
      k42,
      kpi("4.3", hay ? pct(hoy.total, capacidad) : null, ultimos(fotosH, H["4.3"].serie).map((f) => ({ dia: f.dia, valor: hay ? pct(f.total, capacidad) : null }))),
      k44,
    ],
    silos: ds.silos.map((s, i) => ({
      ...s,
      stock: actual[i].stock,
      ocupacion: pct(actual[i].stock, s.capacidad),
      medicion: actual[i].medicion,
      condicion: actual[i].condicion,
      humedadMax: s.limiteHumedad ?? p.humedadGranoMax[claveCultivo(s.cultivo)],
    })),
  };
}

// ── Perspectiva 5: resultado económico y comercial ──────────────────────────
function comercial(ds, p, diasH, ahora) {
  const hay = ds.fuentes.silos && ds.fuentes.comercial;
  const precioEn = (cultivoId, t) =>
    (ds.cotizaciones[cultivoId] ?? []).filter((c) => c.fecha <= claveDia(t)).at(-1) ?? null;
  const indiceEn = (siloId, t) => (ds.indices[siloId] ?? []).filter((i) => i.calculadoEn <= t).at(-1) ?? null;

  const foto = (t) =>
    ds.silos.map((s) => {
      const precio = precioEn(s.cultivoId, t);
      const indice = indiceEn(s.id, t);
      const precioVigente = !!precio && precio.fecha >= claveDia(sumarDias(t, -p.vigenciaCotizacionDias));
      const indiceVigente = !!indice && t - indice.calculadoEn <= p.vigenciaIndiceDias * DIA;
      return { id: s.id, stock: stockEn(s, t), precio, indice, precioVigente, indiceVigente };
    });
  const resumen = (f) => {
    const total = sum(f.map((x) => x.stock));
    const cubierto = sum(f.filter((x) => x.precioVigente && x.indiceVigente).map((x) => x.stock));
    const conPrecio = f.filter((x) => x.precio);
    return {
      total,
      cobertura: pct(cubierto, total),
      venta: sum(f.filter((x) => x.indice?.veredicto === "sell").map((x) => x.stock)),
      valor: conPrecio.length ? sum(conPrecio.map((x) => x.stock * x.precio.precioUsd)) : null,
      vencido: f.some((x) => x.stock > 0 && x.precio && !x.precioVigente),
    };
  };

  // 5.1 y 5.2: estado actual + evolución de 7 días (cada día con su cotización e índice vigentes a ese cierre).
  const fotos = ultimos(diasH, H["5.1"].serie).map((d) => ({ dia: d.clave, ...resumen(foto(d.fin)) }));
  const actual = foto(ahora);
  const hoy = resumen(actual);
  const serie = (campo) => fotos.map((f) => ({ dia: f.dia, valor: hay ? f[campo] : null }));

  const k51 = kpi("5.1", hay ? hoy.cobertura : null, serie("cobertura"));
  if (hay && k51.estado !== "ok" && hoy.vencido) k51.estado = "desactualizado";
  const margenes = Object.values(ds.margenes ?? {});
  const mv = margenes.map((m) => m.margenUsdHa).filter(Number.isFinite);
  // 5.4: último margen disponible; vigente solo si el precio con el que se calculó respeta la vigencia de la cotización.
  const fechaMargen = margenes.map((m) => m.fecha).filter(Boolean).map((f) => String(f).slice(0, 10)).sort().at(-1) ?? null;
  const margenVigente = !!fechaMargen && fechaMargen >= claveDia(sumarDias(ahora, -p.vigenciaCotizacionDias));
  const k54 = kpi("5.4", ds.fuentes.comercial && mv.length ? media(mv) : null, [], { fechaPrecio: fechaMargen, vigente: margenVigente });
  if (k54.valor !== null && fechaMargen) {
    k54.nota = margenVigente
      ? `Último margen disponible, con precio del ${fechaMargen} (vigente).`
      : `Último margen disponible, con precio del ${fechaMargen}: desactualizado (supera ${p.vigenciaCotizacionDias} días).`;
    if (!margenVigente) k54.estado = "desactualizado";
  }

  return {
    kpis: [k51, kpi("5.2", hay ? hoy.venta : null, serie("venta")), kpi("5.3", hay ? hoy.valor : null, []), k54],
    silos: actual,
  };
}

// ── Matriz de priorización ──────────────────────────────────────────────────
export const PRIORIDADES = { Alta: 3, "Revisar datos": 2, Media: 1, Normal: 0 };

function matriz(ds, p, hid, alm, ale) {
  const alertasDe = (campo, id) => ale.abiertas.filter((a) => a[campo] === id);

  const lotes = hid.lotes.map((l) => {
    const al = alertasDe("loteId", l.id);
    const calidad = l.sensores === 0 ? "Sin monitoreo" : l.sensoresVigentes === 0 ? "Insuficiente" : l.sensoresVigentes < l.sensores ? "Parcial" : "Suficiente";
    const h = l.humedadActual;
    const condicion = h === null ? "No determinable" : h < p.humedadCritica ? "Crítica" : h < p.humedadAdvertencia ? "En riesgo" : "Normal";
    const criticas = al.filter((a) => a.severidad === "critical");
    const prioridad = condicion === "Crítica" || criticas.length ? "Alta"
      : calidad !== "Suficiente" ? "Revisar datos"
      : condicion === "En riesgo" || al.length ? "Media" : "Normal";
    const accion = criticas.some((a) => a.vencida) ? "Atender hoy la alerta vencida y verificar riego en el lote."
      : condicion === "Crítica" ? "Evaluar riego; confirmar con la lluvia registrada."
      : prioridad === "Revisar datos" ? (l.sensores === 0 ? "Instalar o activar un sensor: hoy no se puede evaluar." : "Revisar el sensor sin transmisión antes de decidir.")
      : prioridad === "Media" ? "Vigilar la tendencia de humedad." : "Sin acción.";
    return {
      tipo: "lote", id: l.id, nombre: l.nombre, calidad, condicion,
      exposicion: `${l.horasCriticas.toFixed(0)} h críticas (15 d)`, magnitud: l.horasCriticas,
      alertas: al.length, criticas: criticas.length, vencidas: criticas.filter((a) => a.vencida).length, prioridad, accion,
    };
  });

  const silos = alm.silos.map((s) => {
    const al = alertasDe("siloId", s.id).filter((a) => a.tipo === "silo_temp");
    const calidad = s.condicion === "sin_datos" ? "Insuficiente" : s.medicion && ds.ahora - s.medicion.medidoEn > p.vigenciaMedicionH * HORA ? "Desactualizada" : "Suficiente";
    const condicion = { critica: "Crítica", vigilancia: "En riesgo", normal: "Normal", sin_datos: "No determinable", desactualizada: "No determinable" }[s.condicion];
    const criticas = al.filter((a) => a.severidad === "critical");
    const prioridad = s.condicion === "critica" || criticas.length ? "Alta"
      : calidad !== "Suficiente" ? "Revisar datos"
      : s.condicion === "vigilancia" || al.length ? "Media" : "Normal";
    const accion = prioridad === "Alta" ? "Ventilar o secar; evaluar traslado o venta del grano."
      : prioridad === "Revisar datos" ? "Medir temperatura y humedad hoy."
      : prioridad === "Media" ? "Repetir la medición en 24 h." : "Sin acción.";
    return {
      tipo: "silo", id: s.id, nombre: s.nombre, calidad, condicion,
      exposicion: `${s.stock.toFixed(0)} t`, magnitud: s.stock,
      alertas: al.length, criticas: criticas.length, vencidas: criticas.filter((a) => a.vencida).length, prioridad, accion,
    };
  });

  return [...lotes, ...silos].sort(
    (a, b) => PRIORIDADES[b.prioridad] - PRIORIDADES[a.prioridad] || b.vencidas - a.vencidas || b.criticas - a.criticas || b.magnitud - a.magnitud,
  );
}

// ── Punto de entrada ────────────────────────────────────────────────────────
export function calcularTablero(dataset, { ahora = dataset.ahora, parametros = {}, incluirSimulados = false } = {}) {
  const p = { ...PARAMETROS, ...parametros };
  const esDemo = dataset.origen === "simulado";
  // Las alertas simuladas se siguen excluyendo. Las lecturas de sensores de Campo NO se filtran por `simulada`:
  // sin sensores físicos, sus lecturas son la telemetría operativa válida de la cuenta.
  const visible = (x) => esDemo || incluirSimulados || !x.simulada;
  const ds = {
    ...dataset,
    ahora,
    fuentes: { telemetria: true, alertas: true, silos: true, comercial: true, ...dataset.fuentes },
    lecturas: dataset.lecturas, // excepción: lecturas de sensores de Campo, siempre válidas aunque simulada=true
    alertas: dataset.alertas.filter(visible),
  };
  const dias = jornadas(ahora, p.periodoDias); // período de los gráficos de análisis (no define ningún KPI)
  const diasH = jornadas(ahora, p.historialDias); // historial diario sobre el que cada KPI calcula su propio horizonte
  const lecturasPorSensor = agrupar(ds.lecturas.filter((l) => l.medidoEn <= ahora), "sensorId");
  for (const l of lecturasPorSensor.values()) l.sort((a, b) => a.medidoEn - b.medidoEn);

  const cal = calidad(ds, p, dias, diasH, ahora, lecturasPorSensor);
  const hid = hidrico(ds, p, diasH, ahora, lecturasPorSensor);
  const ale = alertas(ds, p, diasH, ahora);
  const alm = almacenamiento(ds, p, diasH, ahora);
  const com = comercial(ds, p, diasH, ahora);

  // Si no se pudo leer la telemetría, sus KPI no se calculan con datos parciales.
  if (!ds.fuentes.telemetria) {
    for (const k of [...cal.kpis, ...hid.kpis.filter((x) => x.id !== "2.3")]) {
      k.valor = null;
      k.estado = "insuficiente";
      k.serie = k.serie.map((x) => ({ ...x, valor: null }));
    }
  }

  const kpis = Object.fromEntries([cal, hid, ale, alm, com].flatMap((x) => x.kpis).map((k) => [k.id, k]));
  const agregarNota = (id, texto) => { kpis[id].nota = [kpis[id].nota, texto].filter(Boolean).join(" "); };
  if (!esDemo) {
    // El backend no informa cuándo una alerta pasó a crítica: el reloj arranca en activada_en.
    for (const id of ["3.1", "3.2", "3.3"]) if (kpis[id].valor !== null) agregarNota(id, "Aproximado: la antigüedad se mide desde la activación de la alerta (el servidor no informa cuándo escaló a crítica).");
  }
  if (!ds.fuentes.comercial) {
    for (const id of ["5.1", "5.2", "5.3", "5.4"]) agregarNota(id, "No disponible: datos comerciales solo para el administrador o la fuente no respondió (ver Calidad del dato).");
  }
  const objetivos = OBJETIVOS.map((o) => ({ ...o, estado: peorEstado(o.kpis.map((id) => kpis[id].estado)) }));

  return {
    esDemo,
    ahora,
    parametros: p,
    dias, // SOLO período de las vistas analíticas (gráficos de humedad, lluvia, silos, cotización); ningún KPI lo usa
    historial: diasH,
    kpis,
    objetivos,
    calidad: cal,
    hidrico: hid,
    alertas: ale,
    almacenamiento: alm,
    comercial: com,
    matriz: matriz(ds, p, hid, alm, ale),
    simuladasExcluidas: dataset.lecturas.length - ds.lecturas.length, // siempre 0: las lecturas de sensores de Campo no se excluyen
    lecturasSimuladas: ds.lecturas.filter((l) => l.simulada).length, // informativo: lecturas de los sensores operativos de Campo
    totalLecturas: ds.lecturas.length,
  };
}
