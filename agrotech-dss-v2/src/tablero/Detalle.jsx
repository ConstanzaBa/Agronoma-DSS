// Drill-down: KPI → establecimiento / cultivo → lote o silo → lecturas, alertas y movimientos.
import { useEffect } from "react";
import { X } from "lucide-react";
import { Panel as Card } from "./ui.jsx";
import { Grafico } from "./graficos.jsx";
import { Estado, Insignia, Tabla, Titulo } from "./ui.jsx";
import { brechaTexto, diaCorto, fechaHora, metaTexto, numero, valorKpi } from "./formato.js";
import { claveCultivo, claveDia, stockEn } from "./kpis.js";

const SEV = { critical: "Crítica", warning: "Advertencia", info: "Informativa" };
const EST = { active: "Abierta", attended: "Atendida", resolved: "Resuelta" };
const COND = { critica: "Crítica", vigilancia: "Vigilancia", normal: "Normal", sin_datos: "Sin medición", desactualizada: "Medición vencida" };

const Alertas = ({ lista }) => (
  <Card className="p-4">
    <Titulo>Alertas relacionadas</Titulo>
    <Tabla filas={[...lista].sort((a, b) => b.activadaEn - a.activadaEn)} vacio="Sin alertas." columnas={[
      { titulo: "Alerta", ver: (a) => a.titulo },
      { titulo: "Severidad", ver: (a) => SEV[a.severidad] },
      { titulo: "Estado", ver: (a) => EST[a.estado] },
      { titulo: "Activada", ver: (a) => fechaHora(a.activadaEn) },
      { titulo: "Atendida", ver: (a) => fechaHora(a.atendidaEn ?? a.resueltaEn) },
    ]} />
  </Card>
);

function DetalleKpi({ t, ds, id, abrir }) {
  const k = t.kpis[id];
  const grupo = id[0];
  const est = (eid) => ds.establecimientos.find((e) => e.id === eid)?.nombre ?? "—";
  const lote = (lid) => ds.lotes.find((l) => l.id === lid)?.nombre ?? `Lote #${lid}`;
  const porEst = ds.establecimientos.map((e) => {
    const celdas = t.hidrico.lotes.filter((l) => l.establecimientoId === e.id).flatMap((l) => l.porDia).filter((c) => c.evaluable);
    return { id: e.id, nombre: e.nombre, ok: celdas.filter((c) => c.cumple).length, total: celdas.length };
  });
  const silos = t.almacenamiento.silos;
  const comercial = t.comercial.silos.map((c) => ({ ...c, silo: silos.find((s) => s.id === c.id) }))
    .sort((a, b) => a.silo.cultivo.localeCompare(b.silo.cultivo));

  return (
    <div className="space-y-4">
      <Card className="p-4">
        <div className="flex flex-wrap items-center gap-3"><p className="text-3xl font-bold">{valorKpi(k)}</p><Estado estado={k.estado} /><span className="text-sm">{metaTexto(k)}{k.meta && ` · ${brechaTexto(k)}`}</span></div>
        {k.horizonte && <p className="mt-1 text-xs font-semibold uppercase tracking-wider text-canopy-600 dark:text-canopy-300">Horizonte: {k.horizonte}</p>}
        {k.nota && <p className="mt-1 text-sm font-medium">{k.nota}</p>}
        <p className="mt-2 text-sm">{k.descripcion}</p>
        <p className="text-sm"><strong>Cálculo:</strong> {k.formula}</p>
        <p className="text-sm"><strong>Fuente:</strong> {k.fuente}</p>
        <p className="text-sm"><strong>Decisión:</strong> {k.decision}</p>
      </Card>
      {k.serie.length > 0 && (
        <Card className="p-4">
          <Grafico titulo={k.titulo ?? `Evolución diaria: ${k.nombre}`} unidad={k.unidad} puntos={k.serie.map((p) => ({ etiqueta: diaCorto(p.dia), valor: p.valor }))} referencias={k.meta ? [{ valor: k.meta.valor, texto: "Meta propuesta" }] : []} />
        </Card>
      )}
      <Card className="p-4">
        <Titulo sub="Elegí una fila para seguir hasta el dato que explica el resultado.">Qué explica este resultado</Titulo>
        {grupo === "1" && (
          <Tabla filas={t.calidad.sensores} onFila={(s) => abrir({ tipo: "lote", id: s.loteId })} columnas={[
            { titulo: "Sensor", ver: (s) => s.nombre }, { titulo: "Lote", ver: (s) => lote(s.loteId) },
            { titulo: "Cobertura", ver: (s) => `${numero(s.cobertura, 1)} %` }, { titulo: "Estado", ver: (s) => (s.sinActividad ? "Sin actividad" : "Transmitiendo") },
          ]} />
        )}
        {grupo === "2" && (
          <>
            <Tabla filas={porEst} columnas={[
              { titulo: "Establecimiento", ver: (e) => e.nombre },
              { titulo: "Jornadas-lote cumplidas", ver: (e) => (e.total ? `${e.ok} de ${e.total} (${numero((e.ok / e.total) * 100, 1)} %)` : "Sin datos") },
            ]} />
            <div className="h-4" />
            <Tabla filas={[...t.hidrico.lotes].sort((a, b) => b.jornadasIncumplidas - a.jornadasIncumplidas || b.horasCriticas - a.horasCriticas)} onFila={(l) => abrir({ tipo: "lote", id: l.id })} columnas={[
              { titulo: "Lote", ver: (l) => l.nombre }, { titulo: "Establecimiento", ver: (l) => est(l.establecimientoId) },
              { titulo: "Jornadas incumplidas", ver: (l) => (l.sensores ? l.jornadasIncumplidas : "Sin monitoreo") },
              { titulo: "Horas < 15 %", ver: (l) => numero(l.horasCriticas, 1) }, { titulo: "Horas < 25 %", ver: (l) => numero(l.horasAdvertencia, 1) },
              { titulo: "Recurrencia", ver: (l) => l.recurrencia },
            ]} />
          </>
        )}
        {grupo === "3" && (
          <Tabla filas={ds.alertas.filter((a) => a.severidad === "critical" && a.activadaEn >= t.historial[0].inicio).sort((a, b) => b.activadaEn - a.activadaEn)}
            vacio="Sin alertas críticas en los últimos 30 días."
            onFila={(a) => abrir(a.siloId ? { tipo: "silo", id: a.siloId } : { tipo: "lote", id: a.loteId })}
            columnas={[
              { titulo: "Alerta", ver: (a) => a.titulo }, { titulo: "Estado", ver: (a) => EST[a.estado] },
              { titulo: "Activada", ver: (a) => fechaHora(a.activadaEn) },
              { titulo: "Horas hasta atención", ver: (a) => { const x = a.atendidaEn ?? a.resueltaEn; return x ? numero((x - (a.escaladaEn ?? a.activadaEn)) / 3_600_000, 1) : "Pendiente"; } },
            ]} />
        )}
        {grupo === "4" && (
          <Tabla filas={[...silos].sort((a, b) => (b.condicion === "critica") - (a.condicion === "critica") || b.stock - a.stock)} onFila={(s) => abrir({ tipo: "silo", id: s.id })} columnas={[
            { titulo: "Silo", ver: (s) => s.nombre }, { titulo: "Condición", ver: (s) => COND[s.condicion] },
            { titulo: "Stock", ver: (s) => `${numero(s.stock)} t` }, { titulo: "Ocupación", ver: (s) => `${numero(s.ocupacion, 1)} %` },
          ]} />
        )}
        {grupo === "5" && (
          <>
            <Tabla filas={comercial} onFila={(c) => abrir({ tipo: "silo", id: c.id })} columnas={[
              { titulo: "Silo", ver: (c) => c.silo.nombre }, { titulo: "Cultivo", ver: (c) => c.silo.cultivo },
              { titulo: "Stock", ver: (c) => `${numero(c.stock)} t` },
              { titulo: "Cotización", ver: (c) => (c.precio ? `USD ${numero(c.precio.precioUsd, 1)} (${c.precio.fecha})${c.precioVigente ? "" : " · vencida"}` : ds.fuentes?.comercial === false ? "No disponible" : "Sin dato") },
              { titulo: "Índice", ver: (c) => (c.indice ? `${c.indice.puntaje}/100 · ${c.indice.veredicto}` : ds.fuentes?.comercial === false ? "No disponible" : "Sin calcular") },
            ]} />
            <div className="h-4" />
            <Tabla filas={Object.entries(ds.margenes).map(([cid, m]) => ({ clave: cid, ...m }))} vacio={ds.fuentes?.comercial === false ? "No disponible: los datos comerciales son solo para el administrador." : "Sin margen calculable: faltan supuestos o cotización."} columnas={[
              { titulo: "Cultivo", ver: (m) => m.cultivo }, { titulo: "Margen", ver: (m) => `USD ${numero(m.margenUsdHa)}/ha` },
              { titulo: "Precio usado", ver: (m) => `USD ${numero(m.precioUsd, 1)} (${m.fecha})` },
            ]} />
          </>
        )}
      </Card>
    </div>
  );
}

function DetalleLote({ t, ds, id }) {
  const lote = t.hidrico.lotes.find((l) => l.id === id);
  if (!lote) return <p>Lote no encontrado.</p>;
  const origen = t.dias[0].inicio;
  // Una muestra por franja: el sensor más seco del lote.
  const paso = t.parametros.intervaloEsperadoH * 3_600_000;
  const franjas = [];
  const lect = ds.lecturas.filter((l) => l.loteId === id && l.medidoEn >= origen && l.medidoEn <= t.ahora);
  for (let ini = origen; ini < t.ahora; ini += paso) {
    const v = lect.filter((l) => l.medidoEn >= ini && l.medidoEn < ini + paso).map((l) => l.humedad);
    franjas.push({ etiqueta: `${diaCorto(claveDia(ini))} ${String(new Date(ini).getHours()).padStart(2, "0")} h`, valor: v.length ? Math.min(...v) : null });
  }
  const lluvia = t.dias.map((d) => ({ etiqueta: diaCorto(d.clave), valor: ds.lluvias.filter((x) => x.loteId === id && x.fecha === d.clave).reduce((s, x) => s + x.mm, 0) }));

  return (
    <div className="space-y-4">
      <Card className="p-4 text-sm">
        <p>{lote.cultivo} · {lote.sensores} sensor(es), {lote.sensoresVigentes} con dato vigente · humedad actual <strong>{lote.humedadActual === null ? "no determinable" : `${numero(lote.humedadActual, 1)} %`}</strong></p>
        <p>{numero(lote.horasCriticas, 1)} h bajo 15 % · {numero(lote.horasAdvertencia, 1)} h bajo 25 % · {lote.jornadasIncumplidas} jornada(s) incumplida(s)</p>
      </Card>
      <Card className="p-4">
        <Grafico titulo="Humedad de suelo (últimos 15 días)" unidad="%" puntos={franjas} referencias={[{ valor: t.parametros.humedadCritica, texto: "Crítico 15 %" }, { valor: t.parametros.humedadAdvertencia, texto: "Advertencia 25 %" }]} />
        <div className="h-4" />
        <Grafico titulo="Lluvia registrada, últimos 15 días (carga manual: 0 = sin registro)" unidad="mm" barras puntos={lluvia} dec={0} />
      </Card>
      <Card className="p-4">
        <Titulo>Sensores</Titulo>
        <Tabla filas={t.calidad.sensores.filter((s) => s.loteId === id)} vacio="El lote no tiene sensores activos." columnas={[
          { titulo: "Sensor", ver: (s) => s.nombre }, { titulo: "Cobertura", ver: (s) => (s.cobertura === null ? "No disponible" : `${numero(s.cobertura, 1)} %`) },
          { titulo: "Última lectura", ver: (s) => fechaHora(s.ultimaLectura) }, { titulo: "Latencia P95", ver: (s) => (s.latenciaP95 === null ? "No disponible" : `${numero(s.latenciaP95, 1)} min`) },
        ]} />
      </Card>
      <Alertas lista={ds.alertas.filter((a) => a.loteId === id)} />
    </div>
  );
}

function DetalleSilo({ t, ds, id }) {
  const s = t.almacenamiento.silos.find((x) => x.id === id);
  if (!s) return <p>Silo no encontrado.</p>;
  const c = t.comercial.silos.find((x) => x.id === id);
  const med = s.mediciones.filter((m) => m.medidoEn >= t.dias[0].inicio);
  const puntos = (campo) => med.map((m) => ({ etiqueta: fechaHora(m.medidoEn), valor: m[campo] }));
  const precios = (ds.cotizaciones[s.cultivoId] ?? []).filter((p) => p.fecha >= t.dias[0].clave).map((p) => ({ etiqueta: diaCorto(p.fecha), valor: p.precioUsd }));
  const margen = ds.margenes[s.cultivoId];

  return (
    <div className="space-y-4">
      <Card className="p-4 text-sm">
        <p>{s.cultivo} · condición <strong>{COND[s.condicion]}</strong> · stock <strong>{numero(s.stock)} t</strong> de {numero(s.capacidad)} t ({numero(s.ocupacion, 1)} %)</p>
        {ds.fuentes?.historialSilos === false && <p className="font-medium">Historial de mediciones no disponible: los gráficos muestran solo la última medición.</p>}
        <p>Última medición: {s.medicion ? `${fechaHora(s.medicion.medidoEn)} · ${numero(s.medicion.temp, 1)} °C · ${numero(s.medicion.hum, 1)} % de humedad` : "nunca medido"}</p>
      </Card>
      <Card className="grid gap-4 p-4 lg:grid-cols-2">
        <Grafico titulo="Temperatura del núcleo (últimos 15 días)" unidad="°C" puntos={puntos("temp")} referencias={[{ valor: s.limiteTemp, texto: "Límite" }, { valor: s.limiteTemp + t.parametros.margenTempCriticaC, texto: "Crítico" }]} />
        <Grafico titulo="Humedad del grano (últimos 15 días)" unidad="%" puntos={puntos("hum")} referencias={[{ valor: s.humedadMax, texto: `Límite ${claveCultivo(s.cultivo)}` }]} />
        <Grafico titulo="Stock (últimos 15 días)" unidad="t" dec={0} puntos={t.dias.map((d) => ({ etiqueta: diaCorto(d.clave), valor: stockEn(s, d.fin) }))} />
        <Grafico titulo="Cotización (últimos 15 días)" unidad="USD/t" puntos={precios} />
      </Card>
      <div className="grid gap-4 lg:grid-cols-2">
        <Card className="p-4">
          <Titulo>Movimientos</Titulo>
          <Tabla filas={[...(s.movimientos ?? [])].reverse().map((m, i) => ({ ...m, clave: i }))} vacio="Sin movimientos." columnas={[
            { titulo: "Fecha", ver: (m) => m.fecha }, { titulo: "Tipo", ver: (m) => (m.direccion === "in" ? "Ingreso" : "Egreso") }, { titulo: "Toneladas", ver: (m) => numero(m.toneladas) },
          ]} />
        </Card>
        <Card className="p-4">
          <Titulo sub={c?.indice ? `Calculado el ${fechaHora(c.indice.calculadoEn)} · ${c.indice.puntaje}/100 · ${c.indice.veredicto}` : undefined}>Índice de venta y reglas</Titulo>
          <Tabla filas={(c?.indice?.reglas ?? []).map((r, i) => ({ ...r, clave: i }))} vacio={ds.fuentes?.comercial === false ? "No disponible: solo para el administrador." : "Sin índice calculado."} columnas={[
            { titulo: "Regla", ver: (r) => r.label }, { titulo: "Peso", ver: (r) => r.weight }, { titulo: "Resultado", ver: (r) => (r.pass ? "✔ Cumple" : "✖ No cumple") },
          ]} />
          {margen && <p className="mt-2 text-sm">Margen esperado: <strong>USD {numero(margen.margenUsdHa)}/ha</strong> (precio del {margen.fecha}).</p>}
        </Card>
      </div>
      <Alertas lista={ds.alertas.filter((a) => a.siloId === id)} />
    </div>
  );
}

export default function Detalle({ pila, setPila, t, ds }) {
  const actual = pila.at(-1);
  const abrir = (x) => setPila([...pila, x]);
  const nombre = (p) =>
    p.tipo === "kpi" ? `KPI ${p.id}` : p.tipo === "lote" ? (ds.lotes.find((l) => l.id === p.id)?.nombre ?? "Lote") : (ds.silos.find((s) => s.id === p.id)?.nombre ?? "Silo");

  useEffect(() => {
    const esc = (e) => e.key === "Escape" && setPila([]);
    window.addEventListener("keydown", esc);
    return () => window.removeEventListener("keydown", esc);
  }, [setPila]);

  return (
    <div className="fixed inset-0 z-[1000] flex justify-end bg-black/40" onClick={() => setPila([])}>
      <div role="dialog" aria-modal="true" aria-label={nombre(actual)} onClick={(e) => e.stopPropagation()} className="h-full w-full max-w-4xl overflow-y-auto bg-[#f2f6ef] p-4 dark:bg-gradient-to-br dark:from-[#071d0c] dark:via-[#0b2910] dark:to-[#10361a] sm:p-6">
        <div className="mb-4 flex items-start justify-between gap-3">
          <div>
            <nav className="flex flex-wrap items-center gap-1 text-sm" aria-label="Recorrido">
              <button type="button" className="underline" onClick={() => setPila([])}>Tablero</button>
              {pila.map((p, i) => (
                <span key={i}>
                  {" › "}
                  {i === pila.length - 1 ? <span>{nombre(p)}</span> : <button type="button" className="underline" onClick={() => setPila(pila.slice(0, i + 1))}>{nombre(p)}</button>}
                </span>
              ))}
            </nav>
            <h2 className="mt-1 text-2xl font-bold"><Insignia className="mr-2 align-middle" />{actual.tipo === "kpi" ? `${actual.id} · ${t.kpis[actual.id].titulo ?? t.kpis[actual.id].nombre}` : nombre(actual)}</h2>
          </div>
          <button type="button" aria-label="Cerrar" onClick={() => setPila([])} className="rounded-lg border border-canopy-200 p-2 dark:border-white/10"><X size={18} /></button>
        </div>
        {actual.tipo === "kpi" && <DetalleKpi key={actual.id} t={t} ds={ds} id={actual.id} abrir={abrir} />}
        {actual.tipo === "lote" && <DetalleLote key={actual.id} t={t} ds={ds} id={actual.id} />}
        {actual.tipo === "silo" && <DetalleSilo key={actual.id} t={t} ds={ds} id={actual.id} />}
      </div>
    </div>
  );
}
