// Dataset de DEMOSTRACIÓN. Todo lo que sale de este archivo es SIMULADO y el tablero lo rotula así.
// Es determinístico (misma fecha de referencia → mismos datos) y está armado para mostrar cada estado del tablero.
import { DIA, HORA, claveDia, sumarDias, inicioDia } from "./kpis.js";

function aleatorio(semilla) {
  let s = semilla;
  return () => (s = (s * 16807) % 2147483647) / 2147483647;
}

export function generarDemo(ahora = Date.now()) {
  const rnd = aleatorio(20261215);
  const ruido = (a) => (rnd() - 0.5) * 2 * a;
  const hace = (horas) => ahora - horas * HORA;
  const alta = sumarDias(inicioDia(ahora), -40);

  const establecimientos = [{ id: 1, nombre: "La Esperanza" }, { id: 2, nombre: "Don Julio" }];
  const lotes = [
    { id: 1, nombre: "Lote 1 · Norte", establecimientoId: 1, cultivo: "Soja" },
    { id: 2, nombre: "Lote 2 · Loma", establecimientoId: 1, cultivo: "Maíz" },
    { id: 3, nombre: "Lote 3 · Cañada", establecimientoId: 1, cultivo: "Trigo" },
    { id: 4, nombre: "Lote 4 · Bajo", establecimientoId: 2, cultivo: "Soja" },
    { id: 5, nombre: "Lote 5 · Reserva", establecimientoId: 2, cultivo: "Girasol" },
  ];
  const sensores = [
    [101, "S-101", 1], [102, "S-102", 1], [103, "S-103", 1], [201, "S-201", 2], [202, "S-202", 2],
    [301, "S-301", 3], [302, "S-302", 3], [401, "S-401", 4], [402, "S-402", 4], [403, "S-403", 4],
  ].map(([id, nombre, loteId]) => ({ id, nombre, loteId, activo: true, altaEn: alta }));

  // Humedad base según las horas transcurridas hasta «ahora».
  const perfil = {
    1: () => 31,
    2: (h) => 19 + Math.min(14, h / 24),
    3: (h) => (h > 216 && h <= 260 ? 12 : h > 260 && h <= 330 ? 21 : 29),
    4: (h) => (h <= 62 ? 11.5 : h <= 90 ? 19 : 28),
  };

  const lecturas = [];
  for (const s of sensores) {
    let secuencia = 0;
    // Una lectura cada 3 h, a mitad de franja; 30 días de historial para las ventanas móviles de los KPI.
    for (let t = sumarDias(inicioDia(ahora), -29) + 1.5 * HORA; t <= ahora - 0.1 * HORA; t += 3 * HORA) {
      const h = (ahora - t) / HORA;
      secuencia++;
      if (s.id === 402 && h < 31) continue; // sensor que dejó de transmitir hace 31 h
      if (s.id === 202 && h > 130 && h < 148) continue; // corte de conectividad ya superado
      let demora = 0.5 + rnd() * 2;
      if (s.id === 301 && rnd() < 0.12) demora = 25 + rnd() * 50;
      if (s.id === 103 && h > 100 && h <= 103) demora = 260; // llega fuera de secuencia
      lecturas.push({
        sensorId: s.id,
        loteId: s.loteId,
        secuencia,
        medidoEn: t,
        recibidoEn: t + demora * 60_000,
        humedad: Math.round((perfil[s.loteId](h) + ruido(0.8)) * 10) / 10,
        simulada: true,
      });
    }
  }

  const lluvias = [
    { loteId: 3, h: 214, mm: 28 }, { loteId: 1, h: 190, mm: 12 }, { loteId: 2, h: 170, mm: 22 }, { loteId: 4, h: 320, mm: 18 },
  ].map(({ loteId, h, mm }) => ({ loteId, mm, fecha: claveDia(hace(h)) }));

  let n = 0;
  const alerta = (tipo, severidad, entidad, activada, { atendida, resuelta, titulo }) => ({
    id: ++n,
    tipo,
    severidad,
    estado: resuelta != null ? "resolved" : atendida != null ? "attended" : "active",
    loteId: entidad.loteId ?? null,
    siloId: entidad.siloId ?? null,
    titulo,
    activadaEn: hace(activada),
    escaladaEn: null,
    atendidaEn: atendida != null ? hace(atendida) : null,
    resueltaEn: resuelta != null ? hace(resuelta) : null,
    simulada: true,
  });
  const alertas = [
    alerta("moisture", "critical", { loteId: 3 }, 259, { atendida: 250, resuelta: 205, titulo: "Humedad crítica en Lote 3" }),
    alerta("moisture", "critical", { loteId: 1 }, 300, { atendida: 296, resuelta: 290, titulo: "Humedad crítica en Lote 1" }),
    alerta("moisture", "critical", { loteId: 2 }, 280, { atendida: 270, resuelta: 260, titulo: "Humedad crítica en Lote 2" }),
    alerta("silo_temp", "critical", { siloId: 3 }, 240, { atendida: 234, resuelta: 200, titulo: "Temperatura crítica en Silo Trigo" }),
    alerta("moisture", "critical", { loteId: 2 }, 180, { atendida: 150, resuelta: 140, titulo: "Humedad crítica en Lote 2" }),
    alerta("moisture", "critical", { loteId: 1 }, 120, { atendida: 112, resuelta: 108, titulo: "Humedad crítica en Lote 1" }),
    alerta("moisture", "critical", { loteId: 4 }, 61, { titulo: "Humedad crítica en Lote 4" }),
    alerta("silo_temp", "critical", { siloId: 2 }, 29, { atendida: 20, titulo: "Temperatura crítica en Silo Maíz" }),
    alerta("moisture", "warning", { loteId: 2 }, 90, { titulo: "Humedad baja en Lote 2" }),
    alerta("no_rain", "warning", { loteId: 4 }, 40, { titulo: "15 días sin lluvia en Lote 4" }),
  ];

  const mov = (h, direccion, toneladas) => ({ fecha: claveDia(hace(h)), direccion, toneladas });
  const mediciones = (fn, desdeH = 720, hastaH = 4) => {
    const r = [];
    for (let h = desdeH; h >= hastaH; h -= 24) r.push({ medidoEn: hace(h + 1), ...fn(h) });
    return r;
  };
  const silos = [
    {
      id: 1, nombre: "Silo Soja 1", establecimientoId: 1, cultivoId: 1, cultivo: "Soja", capacidad: 500, limiteTemp: 25,
      movimientos: [mov(600, "in", 260), mov(200, "in", 100), mov(50, "out", 40)],
      mediciones: mediciones(() => ({ temp: 19.5 + ruido(0.7), hum: 12.8 + ruido(0.2) })),
    },
    {
      id: 2, nombre: "Silo Maíz 2", establecimientoId: 1, cultivoId: 2, cultivo: "Maíz", capacidad: 800, limiteTemp: 25,
      movimientos: [mov(500, "in", 380), mov(100, "in", 30)],
      mediciones: mediciones((h) => ({ temp: h > 120 ? 22 + ruido(0.5) : h > 40 ? 26 + (120 - h) / 40 : 31.4 + ruido(0.4), hum: 14 + ruido(0.2) })),
    },
    {
      id: 3, nombre: "Silo Trigo 3", establecimientoId: 2, cultivoId: 3, cultivo: "Trigo", capacidad: 300, limiteTemp: 25,
      movimientos: [mov(550, "in", 220), mov(130, "out", 40)],
      mediciones: mediciones((h) => ({ temp: h <= 252 && h > 205 ? 31.5 : 23 + ruido(0.6), hum: h < 72 ? 14.4 : 13.4 })),
    },
    {
      id: 4, nombre: "Silobolsa Soja 4", establecimientoId: 2, cultivoId: 1, cultivo: "Soja", capacidad: 200, limiteTemp: 25,
      movimientos: [mov(450, "in", 150)],
      mediciones: mediciones(() => ({ temp: 21 + ruido(0.4), hum: 13 }), 720, 124), // sin medir hace 5 días
    },
  ].map((s) => ({
    ...s,
    mediciones: s.mediciones.map((m) => ({ ...m, temp: Math.round(m.temp * 10) / 10, hum: Math.round(m.hum * 10) / 10 })),
  }));

  const precios = (base, pendiente, hastaDias) =>
    Array.from({ length: 31 - hastaDias }, (_, i) => {
      const d = 30 - i;
      return { fecha: claveDia(sumarDias(ahora, -d)), precioUsd: Math.round((base + (30 - d) * pendiente + ruido(2)) * 10) / 10, fuente: "simulada" };
    });
  const cotizaciones = { 1: precios(318, 0.6, 0), 2: precios(192, -0.2, 0), 3: precios(214, 0.1, 6) }; // trigo sin cotizar hace 6 días

  const indice = (veredicto, puntaje, desde = 15) =>
    Array.from({ length: desde + 1 }, (_, i) => ({
      calculadoEn: hace((desde - i) * 24 + 2),
      veredicto,
      puntaje,
      reglas: [
        { label: "Margen neto por ha", weight: 25, pass: true },
        { label: "Tendencia del precio", weight: 25, pass: veredicto === "sell" },
        { label: "Humedad del grano", weight: 20, pass: true },
        { label: "Temperatura del núcleo", weight: 15, pass: veredicto !== "review" || puntaje > 60 },
        { label: "Stock disponible", weight: 15, pass: true },
      ],
    }));
  const indices = { 1: indice("sell", 100), 2: indice("review", 60), 3: indice("review", 75), 4: indice("review", 75) };

  const margenes = {
    1: { cultivo: "Soja", margenUsdHa: 312, precioUsd: cotizaciones[1].at(-1).precioUsd, fecha: cotizaciones[1].at(-1).fecha },
    2: { cultivo: "Maíz", margenUsdHa: 188, precioUsd: cotizaciones[2].at(-1).precioUsd, fecha: cotizaciones[2].at(-1).fecha },
    3: { cultivo: "Trigo", margenUsdHa: 94, precioUsd: cotizaciones[3].at(-1).precioUsd, fecha: cotizaciones[3].at(-1).fecha },
  };

  return {
    origen: "simulado", ahora, establecimientos, lotes, sensores, lecturas, lluvias, alertas, silos,
    cotizaciones, indices, margenes, fuentes: {}, avisos: [],
  };
}
