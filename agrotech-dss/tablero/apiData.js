// Arma el dataset del tablero con datos REALES de la cuenta, a través del API Gateway.
// Cada fuente falla por separado: lo que no se pudo leer se informa y su KPI queda «No disponible».
// Nada se inventa: un campo que el servidor no envía queda en null (nunca 0).
import { request } from "../api/http.js";
import { claveDia, inicioDia, sumarDias } from "./kpis.js";

const filas = (r) =>
  Array.isArray(r) ? r : Array.isArray(r?.data) ? r.data : [];
const ms = (v) => (v ? Date.parse(v) : null);
const fecha = (v) => String(v).slice(0, 10);
const num = (v) =>
  v === null || v === undefined || v === ""
    ? null
    : Number.isFinite(Number(v))
      ? Number(v)
      : null;
// `datos` de la alerta es un arreglo según el contrato; se acepta también un objeto por si el servidor lo informa así.
const alertaSimulada = (d) =>
  Array.isArray(d) ? d.some((x) => x?.simulada === true) : d?.simulada === true;

/** Cola con concurrencia máxima: evita ráfagas que disparen el rate limit (429) o el circuit breaker del Gateway. */
function limitador(max) {
  let activos = 0;
  const cola = [];
  const siguiente = () => {
    if (activos >= max || !cola.length) return;
    activos++;
    const { fn, res, rej } = cola.shift();
    fn()
      .then(res, rej)
      .finally(() => {
        activos--;
        siguiente();
      });
  };
  return (fn) =>
    new Promise((res, rej) => {
      cola.push({ fn, res, rej });
      siguiente();
    });
}

export async function cargarDatosReales({
  periodoDias,
  admin,
  signal,
  ahora = Date.now(),
}) {
  const avisos = [];
  // historialSilos: GET /silos/{id}/mediciones (historial de humedad y temperatura); pasa a false si falla.
  const fuentes = {
    telemetria: true,
    alertas: true,
    silos: true,
    comercial: admin,
    historialSilos: true,
  };
  const desde = claveDia(sumarDias(inicioDia(ahora), -(periodoDias + 2)));

  const pedir = limitador(4);
  const get = (ruta) => pedir(() => request(ruta, { signal }));

  async function todas(ruta, filtros = {}) {
    const items = [];
    let porPagina = 100;
    for (let page = 1, ultima = 1; page <= ultima && page <= 60; page++) {
      const q = (pp) =>
        new URLSearchParams({
          ...filtros,
          ...(pp ? { por_pagina: String(pp) } : {}),
          page: String(page),
        });
      let r;
      try {
        r = await get(`${ruta}?${q(porPagina)}`);
      } catch (err) {
        // Si el servidor rechaza el tamaño de página (422), se reintenta con el tamaño por defecto.
        if (page === 1 && porPagina && err?.status === 422) {
          porPagina = null;
          r = await get(`${ruta}?${q(null)}`);
        } else throw err;
      }
      items.push(...filas(r));
      ultima = Number(r?.meta?.ultima_pagina ?? 1) || 1;
    }
    return items;
  }

  const intentar = async (nombre, fuente, fn, porDefecto) => {
    try {
      return await fn();
    } catch (err) {
      if (err?.name === "AbortError") throw err;
      if (fuente) fuentes[fuente] = false;
      avisos.push(`${nombre}: ${err.message}`);
      return porDefecto;
    }
  };

  const [establecimientos, tipos] = await Promise.all([
    intentar(
      "Establecimientos",
      "telemetria",
      () => todas("/campo/establecimientos"),
      [],
    ),
    intentar(
      "Cultivos",
      null,
      async () => filas(await get("/campo/tipos-cultivo")),
      [],
    ),
  ]);
  const cultivo = (id) =>
    tipos.find((t) => t.id === id)?.nombre ?? "Sin cultivo";

  const lotesApi = (
    await Promise.all(
      establecimientos.map((e) =>
        intentar(
          `Lotes de ${e.nombre}`,
          "telemetria",
          () => todas(`/campo/establecimientos/${e.id}/lotes`),
          [],
        ),
      ),
    )
  ).flat();

  const lotes = [];
  const sensores = [];
  const lecturas = [];
  const lluvias = [];
  await Promise.all(
    lotesApi.map(async (l) => {
      lotes.push({
        id: l.id,
        nombre: l.nombre,
        establecimientoId: l.establecimiento_id,
        cultivo: cultivo(l.tipo_cultivo_id),
      });
      const [detalle, lect, lluv] = await Promise.all([
        intentar(
          `Sensores de ${l.nombre}`,
          "telemetria",
          () => get(`/campo/lotes/${l.id}`),
          null,
        ),
        intentar(
          `Lecturas de ${l.nombre}`,
          "telemetria",
          () => todas(`/campo/lotes/${l.id}/lecturas`, { desde }),
          [],
        ),
        intentar(
          `Lluvia de ${l.nombre}`,
          null,
          () => todas(`/campo/lotes/${l.id}/lluvia`, { desde }),
          [],
        ),
      ]);
      for (const d of detalle?.dispositivos ?? []) {
        sensores.push({
          id: d.id,
          nombre: d.nombre,
          loteId: l.id,
          activo: !!d.activo,
          altaEn: ms(d.creado_en),
        });
      }
      for (const x of lect) {
        lecturas.push({
          sensorId: x.dispositivo_id,
          loteId: x.lote_id ?? l.id,
          secuencia: num(x.secuencia),
          medidoEn: ms(x.medido_en),
          recibidoEn: ms(x.recibido_en),
          humedad: num(x.humedad_suelo_pct),
          simulada: !!x.simulada,
        });
      }
      for (const x of lluv)
        lluvias.push({
          loteId: l.id,
          fecha: fecha(x.fecha_registro),
          mm: Number(x.milimetros),
        });
    }),
  );
  lotes.sort((a, b) => a.nombre.localeCompare(b.nombre));
  if (lecturas.some((x) => x.simulada)) {
    avisos.push(
      "Hay lecturas marcadas como simuladas: se excluyen del tablero. El servidor no indica qué alertas nacieron de ellas, por lo que no se pueden separar.",
    );
  }

  const alertas = (
    await intentar("Alertas", "alertas", () => todas("/alertas/alertas"), [])
  ).map((a) => ({
    id: a.id,
    tipo: a.tipo,
    severidad: a.severidad,
    estado: a.estado,
    titulo: a.titulo,
    loteId: num(a.lote_id),
    siloId: num(a.silo_id),
    activadaEn: ms(a.activada_en),
    escaladaEn: ms(a.escalada_en),
    atendidaEn: ms(a.atendida_en),
    resueltaEn: ms(a.resuelta_en),
    simulada: alertaSimulada(a.datos),
  }));

  const silosApi = (
    await intentar("Silos", "silos", () => todas("/silos/silos"), [])
  ).filter((s) => !s.dado_de_baja_en);
  const silos = await Promise.all(
    silosApi.map(async (s) => {
      const movimientos = await intentar(
        `Movimientos de ${s.nombre}`,
        "silos",
        () => todas(`/silos/silos/${s.id}/movimientos`),
        [],
      );
      const tipo = tipos.find((t) => t.id === s.tipo_cultivo_id);
      const hist = await intentar(
        `Historial de mediciones de ${s.nombre}`,
        "historialSilos",
        async () =>
          filas(
            (await get(`/silos/silos/${s.id}/mediciones?desde=${desde}`))
              ?.mediciones,
          ),
        [],
      );
      let mediciones = hist
        .map((m) => ({
          medidoEn: ms(m.medido_en),
          temp: num(m.temperatura_nucleo_c),
          hum: num(m.humedad_grano_pct),
        }))
        .filter((m) => m.medidoEn !== null)
        .sort((a, b) => a.medidoEn - b.medidoEn);
      // Respaldo: sin historial se usa la última medición que trae el propio silo.
      const hayMedicion = s.medido_en && num(s.temperatura_nucleo_c) !== null;
      if (!mediciones.length && hayMedicion)
        mediciones = [
          {
            medidoEn: ms(s.medido_en),
            temp: num(s.temperatura_nucleo_c),
            hum: num(s.humedad_grano_pct),
          },
        ];
      return {
        id: s.id,
        nombre: s.nombre,
        establecimientoId: s.establecimiento_id,
        cultivoId: s.tipo_cultivo_id,
        cultivo: cultivo(s.tipo_cultivo_id),
        capacidad: Number(s.capacidad_tn),
        limiteTemp: Number(s.temperatura_limite_c),
        limiteHumedad: num(tipo?.limite_humedad_pct), // umbral real del cultivo (si el servidor lo informa)
        movimientos: movimientos.map((m) => ({
          fecha: fecha(m.fecha_movimiento),
          direccion: m.direccion,
          toneladas: Number(m.toneladas),
        })),
        mediciones,
      };
    }),
  );

  const cotizaciones = {};
  const indices = {};
  const margenes = {};
  if (admin) {
    const cultivosEnSilos = [
      ...new Set(silos.map((s) => s.cultivoId).filter(Boolean)),
    ];
    const desdePrecios = claveDia(sumarDias(inicioDia(ahora), -45));
    await Promise.all(
      cultivosEnSilos.map(async (id) => {
        const c = await intentar(
          `Cotizaciones de ${cultivo(id)}`,
          "comercial",
          () =>
            todas("/mercado/cotizaciones", {
              tipo_cultivo_id: String(id),
              desde: desdePrecios,
            }),
          [],
        );
        // El backend ordena por fecha descendente y prioridad de fuente: se conserva la primera de cada día.
        const porDia = new Map();
        for (const x of c)
          if (!porDia.has(fecha(x.fecha_cotizacion)))
            porDia.set(fecha(x.fecha_cotizacion), x);
        cotizaciones[id] = [...porDia]
          .map(([f, x]) => ({
            fecha: f,
            precioUsd: num(x.precio_usd_tn),
            fuente: x.fuente,
          }))
          .filter((x) => x.precioUsd !== null)
          .sort((a, b) => a.fecha.localeCompare(b.fecha));
        try {
          const m = await get(`/mercado/margen/${id}`);
          const margenUsdHa = num(m.margen_usd_ha);
          if (margenUsdHa !== null)
            margenes[id] = {
              cultivo: cultivo(id),
              margenUsdHa,
              precioUsd: num(m.precio?.precio_usd_tn),
              fecha: m.precio?.fecha,
            };
        } catch (err) {
          if (err?.name === "AbortError") throw err;
          avisos.push(`Margen de ${cultivo(id)}: ${err.message}`);
        }
      }),
    );
    await Promise.all(
      silos.map(async (s) => {
        const h = await intentar(
          `Índice de venta de ${s.nombre}`,
          "comercial",
          () => todas(`/mercado/silos/${s.id}/indice-venta/historial`),
          [],
        );
        indices[s.id] = h
          .map((i) => ({
            calculadoEn: ms(i.calculado_en),
            puntaje: i.puntaje,
            veredicto: i.veredicto,
            reglas: i.reglas_aplicadas ?? [],
          }))
          .sort((a, b) => a.calculadoEn - b.calculadoEn);
      }),
    );
  } else {
    avisos.push(
      "Datos comerciales (cotizaciones, índice de venta, margen): solo disponibles para el administrador. Los KPI 5.x figuran como «No disponible» para este rol.",
    );
  }

  return {
    origen: "real",
    ahora,
    establecimientos,
    lotes,
    sensores,
    lecturas,
    lluvias,
    alertas,
    silos,
    cotizaciones,
    indices,
    margenes,
    fuentes,
    avisos,
  };
}
