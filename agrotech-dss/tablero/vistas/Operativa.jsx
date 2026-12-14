import { Panel as Card, COLOR, Etiqueta, Plegable, Seccion, Tabla, TodoBien, colorCondicion, colorPrioridad, colorSeveridad, textoSeveridad } from "../ui.jsx";
import { antiguedad, fechaHora, numero } from "../formato.js";
import { PRIORIDADES } from "../kpis.js";

/** Barra con las zonas crítica / advertencia / normal y un marcador en la humedad actual. */
function Medidor({ valor, critica, adv, nombre }) {
  const tope = Math.max(50, Math.ceil((valor ?? 0) + 5));
  const pc = (v) => `${Math.min(100, (v / tope) * 100)}%`;
  return (
    <div className="relative h-3 w-full min-w-[8rem] overflow-hidden rounded-full" role="img" aria-label={`${nombre}: ${valor === null ? "sin dato vigente" : `${numero(valor, 1)} % de humedad (crítico < ${critica} %, advertencia < ${adv} %)`}`}>
      <span className="absolute inset-y-0 left-0" style={{ width: pc(critica), background: `${COLOR.crit}66` }} />
      <span className="absolute inset-y-0" style={{ left: pc(critica), width: `calc(${pc(adv)} - ${pc(critica)})`, background: `${COLOR.vig}66` }} />
      <span className="absolute inset-y-0 right-0" style={{ left: pc(adv), background: `${COLOR.ok}40` }} />
      {valor !== null && <span className="absolute inset-y-0 w-1 -translate-x-1/2 rounded bg-canopy-900 dark:bg-white" style={{ left: pc(valor) }} />}
    </div>
  );
}

function Contador({ etiqueta, n, color, nd }) {
  const c = nd ? COLOR.gris : n === 0 ? COLOR.ok : color;
  return (
    <div className="rounded-xl border border-canopy-200/80 bg-white px-3 py-2 dark:border-white/10 dark:bg-[#0f1b2c]" style={{ borderTop: `3px solid ${c}` }}>
      <p className="text-2xl font-bold tabular-nums">{nd ? "N/D" : n}</p>
      <p className="text-[11px] leading-tight text-canopy-600 dark:text-canopy-300">{etiqueta}</p>
    </div>
  );
}

export default function Operativa({ t, ds, abrir }) {
  const lote = (id) => ds.lotes.find((l) => l.id === id)?.nombre ?? `Lote #${id}`;
  const silo = (id) => ds.silos.find((s) => s.id === id)?.nombre ?? `Silo #${id}`;
  const p = t.parametros;
  const ok = (f) => ds.fuentes?.[f] !== false; // false = esa fuente no se pudo leer o no corresponde al rol
  const NA = "No disponible: la fuente no respondió o no corresponde a tu rol.";
  const mudos = t.calidad.sensores.filter((s) => s.sinActividad);
  const secos = t.hidrico.lotes.filter((l) => l.humedadActual !== null && l.humedadActual < p.humedadAdvertencia);
  const silos = t.almacenamiento.silos.filter((s) => s.condicion !== "normal");
  const viejas = t.comercial.silos.filter((s) => s.precio && !s.precioVigente);
  const accion = t.matriz.filter((m) => PRIORIDADES[m.prioridad] > 0);
  const abiertas = t.alertas.abiertas;
  const importantes = abiertas.filter((a) => a.severidad !== "info");
  const informativas = abiertas.filter((a) => a.severidad === "info");
  const lotesOrden = [...t.hidrico.lotes].sort((a, b) => (a.humedadActual ?? 999) - (b.humedadActual ?? 999));
  const abrirAlerta = (a) => abrir(a.siloId ? { tipo: "silo", id: a.siloId } : a.loteId ? { tipo: "lote", id: a.loteId } : { tipo: "kpi", id: "3.3" });
  const colAlertas = [
    { titulo: "Sev.", ver: (a) => <Etiqueta color={colorSeveridad[a.severidad]}>{textoSeveridad[a.severidad]}</Etiqueta> },
    { titulo: "Entidad", ver: (a) => (a.siloId ? silo(a.siloId) : a.loteId ? lote(a.loteId) : "Mercado") },
    { titulo: "Alerta", ver: (a) => a.titulo },
    { titulo: "Antigüedad", ver: (a) => <span className="whitespace-nowrap">{antiguedad(a.antiguedadH)}{a.vencida && <strong style={{ color: COLOR.crit }}> · VENCIDA</strong>}</span> },
  ];

  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
        <Contador etiqueta="Alertas críticas abiertas" n={t.alertas.criticasAbiertas} color={COLOR.crit} nd={!ok("alertas")} />
        <Contador etiqueta="Alertas de advertencia" n={abiertas.filter((a) => a.severidad === "warning").length} color={COLOR.vig} nd={!ok("alertas")} />
        <Contador etiqueta="Lotes con humedad en riesgo" n={secos.length} color={COLOR.med} nd={!ok("telemetria")} />
        <Contador etiqueta="Silos fuera de rango" n={silos.length} color={COLOR.med} nd={!ok("silos")} />
        <Contador etiqueta="Sensores sin actividad" n={mudos.length} color={COLOR.med} nd={!ok("telemetria")} />
        <Contador etiqueta="Cotizaciones desactualizadas" n={viejas.length} color={COLOR.azul} nd={!ok("comercial")} />
      </div>

      <Seccion titulo="Requieren acción" sub="Lotes y silos ordenados por prioridad. Lo que está normal no se lista.">
        <Card className="p-3">
          {accion.length ? (
            <Tabla
              filas={accion.map((m) => ({ ...m, clave: `${m.tipo}-${m.id}` }))}
              onFila={(f) => abrir({ tipo: f.tipo, id: f.id })}
              columnas={[
                { titulo: "Lote / silo", ver: (f) => f.nombre },
                { titulo: "Prioridad", ver: (f) => <Etiqueta color={colorPrioridad[f.prioridad]}>{f.prioridad}</Etiqueta> },
                { titulo: "Condición", ver: (f) => <Etiqueta color={colorCondicion[f.condicion] ?? COLOR.gris}>{f.condicion}</Etiqueta> },
                { titulo: "Exposición", ver: (f) => f.exposicion, clase: "whitespace-nowrap" },
                { titulo: "Qué hacer", ver: (f) => f.accion },
              ]}
            />
          ) : (
            <TodoBien>Ningún lote ni silo requiere acción hoy.</TodoBien>
          )}
        </Card>
      </Seccion>

      <Seccion titulo="Alertas abiertas" sub="Críticas y advertencias, de más grave y antigua a menos. Las críticas de más de 48 h están vencidas.">
        <Card className="p-3">
          <Tabla filas={importantes} vacio={ok("alertas") ? "No hay alertas críticas ni de advertencia abiertas." : NA} onFila={abrirAlerta} columnas={colAlertas} />
        </Card>
        {informativas.length > 0 && (
          <Plegable titulo={`${informativas.length} alerta(s) informativa(s)`} resumen="Mercado y precio objetivo">
            <Tabla filas={informativas} onFila={abrirAlerta} columnas={colAlertas} />
          </Plegable>
        )}
      </Seccion>

      <div className="grid gap-6 xl:grid-cols-2">
        <Seccion titulo="Humedad actual por lote" sub={`Crítica < ${p.humedadCritica} % · advertencia < ${p.humedadAdvertencia} %`}>
          <Card className="p-3">
            {!ok("telemetria") ? <p className="py-2 text-sm">{NA}</p> : lotesOrden.length ? (
              <ul className="divide-y divide-canopy-100 dark:divide-white/5">
                {lotesOrden.map((l) => {
                  const h = l.humedadActual;
                  const col = h === null ? COLOR.gris : h < p.humedadCritica ? COLOR.crit : h < p.humedadAdvertencia ? COLOR.vig : COLOR.ok;
                  return (
                    <li key={l.id}>
                      <button type="button" onClick={() => abrir({ tipo: "lote", id: l.id })} className="grid w-full grid-cols-[minmax(6rem,1fr)_2fr_auto] items-center gap-3 rounded-lg px-2 py-2 text-left hover:bg-canopy-50 dark:hover:bg-white/5">
                        <span className="truncate text-sm font-semibold text-sky-700 dark:text-sky-300">{l.nombre}</span>
                        <Medidor valor={h} critica={p.humedadCritica} adv={p.humedadAdvertencia} nombre={l.nombre} />
                        <span className="min-w-[4.5rem] text-right text-sm font-bold tabular-nums" style={{ color: col === COLOR.vig ? undefined : col }}>{h === null ? "Sin dato" : `${numero(h, 1)} %`}</span>
                      </button>
                    </li>
                  );
                })}
              </ul>
            ) : <p className="py-2 text-sm">No hay lotes con sensores para evaluar.</p>}
          </Card>
        </Seccion>

        <Seccion titulo="Silos" sub="Solo los que están fuera de rango o sin medición vigente.">
          <Card className="p-3">
            {!ok("silos") ? <p className="py-2 text-sm">{NA}</p> : silos.length ? (
              <Tabla filas={silos} onFila={(s) => abrir({ tipo: "silo", id: s.id })} columnas={[
                { titulo: "Silo", ver: (s) => s.nombre },
                { titulo: "Condición", ver: (s) => { const c = { critica: ["Crítica", COLOR.crit], vigilancia: ["Vigilancia", COLOR.vig], sin_datos: ["Sin medición", COLOR.gris], desactualizada: ["Medición vencida", COLOR.azul] }[s.condicion]; return <Etiqueta color={c[1]}>{c[0]}</Etiqueta>; } },
                { titulo: "Temp. / límite", ver: (s) => (s.medicion ? `${numero(s.medicion.temp, 1)} / ${numero(s.limiteTemp, 1)} °C` : "—"), clase: "whitespace-nowrap" },
                { titulo: "Hum. / límite", ver: (s) => (s.medicion ? `${numero(s.medicion.hum, 1)} / ${numero(s.humedadMax, 1)} %` : "—"), clase: "whitespace-nowrap" },
                { titulo: "Stock", ver: (s) => `${numero(s.stock)} t` },
              ]} />
            ) : <TodoBien>Todos los silos en rango ({t.almacenamiento.silos.length}).</TodoBien>}
          </Card>
        </Seccion>
      </div>

      <Seccion titulo="Datos que revisar">
        <Card className="space-y-2 p-3">
          {!ok("telemetria") ? <p className="text-sm">Sensores: {NA}</p> : mudos.length ? (
            <div>
              <p className="mb-1 text-sm font-semibold">Sensores sin actividad ({mudos.length})</p>
              <Tabla filas={mudos} onFila={(s) => abrir({ tipo: "lote", id: s.loteId })} columnas={[
                { titulo: "Sensor", ver: (s) => s.nombre }, { titulo: "Lote", ver: (s) => lote(s.loteId) }, { titulo: "Última lectura", ver: (s) => fechaHora(s.ultimaLectura) },
              ]} />
            </div>
          ) : <TodoBien>{t.calidad.sensores.length ? `Todos los sensores transmiten (${t.calidad.sensores.length}).` : "No hay sensores activos para evaluar."}</TodoBien>}
          {!ok("comercial") ? <p className="text-sm">Datos externos: no disponible, los datos comerciales son solo para el administrador.</p> : viejas.length ? (
            <div>
              <p className="mb-1 text-sm font-semibold">Cotización desactualizada ({viejas.length})</p>
              <Tabla filas={viejas} onFila={(s) => abrir({ tipo: "silo", id: s.id })} columnas={[
                { titulo: "Silo afectado", ver: (s) => silo(s.id) }, { titulo: "Última cotización", ver: (s) => s.precio.fecha },
              ]} />
            </div>
          ) : <TodoBien>Cotizaciones vigentes.</TodoBien>}
        </Card>
      </Seccion>
    </div>
  );
}
