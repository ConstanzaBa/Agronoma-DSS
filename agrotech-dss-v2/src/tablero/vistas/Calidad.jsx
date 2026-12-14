import { Panel as Card, COLOR, Etiqueta, Pastilla, Plegable, Seccion, Tabla, Titulo } from "../ui.jsx";
import { Grafico } from "../graficos.jsx";
import { diaCorto, fechaHora, numero } from "../formato.js";
import { claveDia, sumarDias } from "../kpis.js";
import { TarjetaKpi } from "./Ejecutiva.jsx";

function Control({ nombre, estado, detalle }) {
  const bien = estado === "ok";
  return (
    <div className={`rounded-xl border bg-white px-3 py-2 dark:bg-[#0f1b2c] ${bien ? "border-canopy-200/80 dark:border-white/10" : ""}`} style={bien ? undefined : { borderColor: { critico: COLOR.crit, medio: COLOR.med, leve: COLOR.vig, insuficiente: COLOR.gris, desactualizado: COLOR.azul }[estado] }}>
      <div className="flex items-center justify-between gap-2"><span className="text-sm font-semibold">{nombre}</span><Pastilla estado={estado} texto={bien ? "OK" : undefined} /></div>
      <p className="mt-0.5 text-xs text-canopy-600 dark:text-canopy-300">{detalle}</p>
    </div>
  );
}

export default function Calidad({ t, ds, abrir }) {
  const lote = (id) => ds.lotes.find((l) => l.id === id)?.nombre ?? `Lote #${id}`;
  const insuficientes = t.matriz.filter((m) => m.calidad !== "Suficiente");
  const comercialOk = ds.fuentes?.comercial !== false;
  const limite = claveDia(sumarDias(t.ahora, -t.parametros.vigenciaCotizacionDias));
  const precios = Object.entries(ds.cotizaciones).map(([id, c]) => {
    const u = c.at(-1);
    return { clave: id, cultivo: ds.silos.find((s) => String(s.cultivoId) === id)?.cultivo ?? id, ...u, vencida: !!u && u.fecha < limite };
  });
  const vencidas = precios.filter((x) => x.vencida);
  const l = t.kpis["1.3"];
  const sinDato = Object.values(t.kpis).filter((k) => k.valor === null);
  const sensores = t.calidad.sensores;
  const mudos = sensores.filter((s) => s.sinActividad);
  const fuera = t.calidad.fueraDeSecuencia;
  const secOk = t.calidad.secuenciaDisponible;

  const controles = [
    { nombre: "Sensores", estado: mudos.length ? "critico" : sensores.length ? "ok" : "insuficiente", detalle: sensores.length ? `${sensores.length - mudos.length} de ${sensores.length} transmiten` : "Sin sensores activos" },
    { nombre: "Orden de lecturas", estado: !secOk ? "insuficiente" : fuera.length ? "medio" : "ok", detalle: !secOk ? "No se puede verificar" : fuera.length ? `${fuera.length} fuera de secuencia` : "Sin lecturas desordenadas" },
    { nombre: "Cotizaciones", estado: !comercialOk ? "insuficiente" : vencidas.length ? "desactualizado" : "ok", detalle: !comercialOk ? "Solo administrador" : vencidas.length ? `${vencidas.length} desactualizada(s)` : "Vigentes" },
    { nombre: "Entidades", estado: insuficientes.length ? "medio" : "ok", detalle: insuficientes.length ? `${insuficientes.length} con datos insuficientes` : "Todas con datos suficientes" },
    { nombre: "Fuentes de datos", estado: ds.avisos.length ? "medio" : "ok", detalle: ds.avisos.length ? `${ds.avisos.length} aviso(s) de carga` : "Sin fallos de carga" },
    { nombre: "KPI con dato", estado: sinDato.length ? "insuficiente" : "ok", detalle: sinDato.length ? `${sinDato.length} sin dato suficiente` : "Todos calculados" },
  ];

  return (
    <div className="space-y-6">
      <Seccion titulo="Controles de calidad" sub="Verde: sin problemas. Los detalles se abren solos solo donde hay algo que revisar.">
        <div className="grid grid-cols-2 gap-2 lg:grid-cols-3 xl:grid-cols-6">
          {controles.map((c) => <Control key={c.nombre} {...c} />)}
        </div>
      </Seccion>

      <div className="grid gap-3 sm:grid-cols-3">
        {["1.1", "1.2", "1.3"].map((id) => <TarjetaKpi key={id} k={t.kpis[id]} abrir={abrir} />)}
      </div>

      {ds.avisos.length > 0 && (
        <Card className="border-l-4 !border-l-[#fab219] p-4">
          <Titulo>Fallos de lectura de fuentes</Titulo>
          <ul className="list-disc space-y-1 pl-5 text-sm">{ds.avisos.map((a) => <li key={a}>{a}</li>)}</ul>
        </Card>
      )}

      {sinDato.length > 0 && (
        <Card className="p-4">
          <Titulo sub="Sin dato suficiente: no se muestran como 0 ni como «cumple».">KPI no disponibles</Titulo>
          <Tabla filas={sinDato.map((k) => ({ ...k, clave: k.id }))} onFila={(k) => abrir({ tipo: "kpi", id: k.id })} columnas={[
            { titulo: "KPI", ver: (k) => `${k.id} · ${k.nombre}` },
            { titulo: "Motivo", ver: (k) => k.nota ?? "Datos insuficientes en el período (o fuente sin respuesta)." },
          ]} />
        </Card>
      )}

      <Card className="p-4">
        <Grafico titulo="Latencia de llegada · percentil 95 diario (últimos 7 días)" unidad="min"
          extra={<span className="text-xs text-canopy-600 dark:text-canopy-300">{l.valor === null ? "Sin hora de recepción" : `Mediana ${numero(l.mediana, 1)} min · máx. ${numero(l.maximo, 1)} min`}</span>}
          puntos={l.serie.map((p) => ({ etiqueta: diaCorto(p.dia), valor: p.valor }))} />
      </Card>

      <div className="space-y-3">
        <Plegable titulo="Estado de cada sensor" resumen={`${sensores.length - mudos.length} de ${sensores.length} transmiten`} estado={mudos.length ? "critico" : "ok"} abierto={mudos.length > 0}>
          <Tabla filas={mudos.length ? [...mudos, ...sensores.filter((s) => !s.sinActividad)] : sensores} onFila={(s) => abrir({ tipo: "lote", id: s.loteId })} columnas={[
            { titulo: "Sensor", ver: (s) => s.nombre },
            { titulo: "Lote", ver: (s) => lote(s.loteId) },
            { titulo: "Cobertura", ver: (s) => (s.cobertura === null ? "—" : `${numero(s.cobertura, 1)} %`), clase: "tabular-nums" },
            { titulo: "Última lectura", ver: (s) => fechaHora(s.ultimaLectura), clase: "whitespace-nowrap" },
            { titulo: "Latencia P95", ver: (s) => (s.latenciaP95 === null ? "No disponible" : `${numero(s.latenciaP95, 1)} min`), clase: "whitespace-nowrap" },
            { titulo: "Estado", ver: (s) => <Etiqueta color={s.sinActividad ? COLOR.crit : COLOR.ok}>{s.sinActividad ? "Sin actividad" : "Transmitiendo"}</Etiqueta> },
          ]} />
        </Plegable>
        <Plegable titulo="Lecturas fuera de secuencia" resumen={!secOk ? "No verificable" : fuera.length ? `${fuera.length} detectada(s)` : "No se detectaron"} estado={!secOk ? "insuficiente" : fuera.length ? "medio" : "ok"} abierto={fuera.length > 0}>
          <Tabla filas={fuera.slice(0, 15).map((x, i) => ({ ...x, clave: i }))} vacio={secOk ? "No se detectaron." : "No disponible: las lecturas no informan secuencia y hora de recepción."} columnas={[
            { titulo: "Lote", ver: (x) => lote(x.loteId) },
            { titulo: "Secuencia", ver: (x) => x.secuencia },
            { titulo: "Medida", ver: (x) => fechaHora(x.medidoEn) },
            { titulo: "Recibida", ver: (x) => fechaHora(x.recibidoEn) },
          ]} />
        </Plegable>
        <Plegable titulo="Última actualización económica" resumen={!comercialOk ? "Solo administrador" : vencidas.length ? `${vencidas.length} desactualizada(s)` : "Vigente"} estado={!comercialOk ? "insuficiente" : vencidas.length ? "desactualizado" : "ok"} abierto={vencidas.length > 0}>
          <Tabla filas={precios} vacio={comercialOk ? "Sin cotizaciones." : "No disponible: los datos comerciales son solo para el administrador."} columnas={[
            { titulo: "Cultivo", ver: (x) => x.cultivo },
            { titulo: "Fecha", ver: (x) => x.fecha ?? "—" },
            { titulo: "Fuente", ver: (x) => x.fuente ?? "—" },
            { titulo: "Vigencia", ver: (x) => <Pastilla estado={x.vencida ? "desactualizado" : "ok"} texto={x.vencida ? "Desactualizada" : "Vigente"} /> },
          ]} />
        </Plegable>
        <Plegable titulo="Entidades con datos insuficientes" resumen={insuficientes.length ? `${insuficientes.length} entidad(es)` : "Todas suficientes"} estado={insuficientes.length ? "medio" : "ok"} abierto={insuficientes.length > 0}>
          <Tabla filas={insuficientes.map((m) => ({ ...m, clave: `${m.tipo}-${m.id}` }))} vacio="Todas las entidades tienen datos suficientes." onFila={(m) => abrir({ tipo: m.tipo, id: m.id })} columnas={[
            { titulo: "Entidad", ver: (m) => m.nombre },
            { titulo: "Calidad", ver: (m) => m.calidad },
          ]} />
        </Plegable>
      </div>
    </div>
  );
}
