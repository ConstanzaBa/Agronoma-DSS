import { useCallback, useEffect, useMemo, useState } from "react";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import { ArrowLeft, Moon, RefreshCw, Sun } from "lucide-react";
import { getMe } from "../api/auth.js";
import { getUser, isAdmin, isFirstLoginPending, ROLE_LABELS, syncFromMe } from "../auth.js";
import { cargarDatosReales } from "../tablero/apiData.js";
import { PARAMETROS } from "../tablero/config.js";
import { generarDemo } from "../tablero/demoData.js";
import { calcularTablero } from "../tablero/kpis.js";
import { diaCorto, fechaHora } from "../tablero/formato.js";
import { Insignia, ModoSimulado } from "../tablero/ui.jsx";
import Detalle from "../tablero/Detalle.jsx";
import Simulador from "../tablero/Simulador.jsx";
import { SIM_BASE, aplicarEscenario } from "../tablero/escenarios.js";
import Ejecutiva from "../tablero/vistas/Ejecutiva.jsx";
import Operativa from "../tablero/vistas/Operativa.jsx";
import Analitica from "../tablero/vistas/Analitica.jsx";
import Calidad from "../tablero/vistas/Calidad.jsx";
import Fichas from "../tablero/vistas/Fichas.jsx";

const VISTAS = [
  ["ejecutiva", "Resumen ejecutivo", Ejecutiva],
  ["operativa", "Operativa", Operativa],
  ["analitica", "Analítica", Analitica],
  ["calidad", "Calidad del dato", Calidad],
  ["fichas", "Objetivos y KPI", Fichas],
];

/** Ruta protegida por RequireAuth: siempre hay sesión. Por defecto muestra datos REALES; `?datos=demo` es un modo aparte, 100 % SIMULADO. */
export default function Tablero({ dark, onToggle }) {
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const origen = params.get("datos") === "demo" ? "demo" : "cuenta";
  const demo = origen === "demo";
  const vista = VISTAS.find(([id]) => id === params.get("vista")) ?? VISTAS[0];
  const ir = (cambios) => setParams({ ...Object.fromEntries(params), ...cambios }, { replace: true });

  const [ds, setDs] = useState(null);
  const [error, setError] = useState("");
  const [cargando, setCargando] = useState(false);
  const [version, setVersion] = useState(0);
  const [intervalo, setIntervalo] = useState(PARAMETROS.intervaloEsperadoH);
  const [pila, setPila] = useState([]);
  const [admin, setAdmin] = useState(isAdmin());
  const [sim, setSim] = useState(SIM_BASE);

  useEffect(() => {
    const c = new AbortController();
    setDs(null);
    setError("");
    setPila([]);
    if (demo) {
      setDs(generarDemo());
      return;
    }
    setCargando(true);
    // Se revalida el rol con /auth/me antes de pedir datos (el Dashboard lo hace; esta ruta no pasa por él).
    getMe()
      .then((u) => syncFromMe(u))
      .catch((e) => { if (e?.name === "AbortError") throw e; /* ante un fallo transitorio se usa el rol de la sesión */ })
      .then(() => {
        if (c.signal.aborted) return null;
        if (isFirstLoginPending()) { navigate("/primer-ingreso", { replace: true }); return null; }
        setAdmin(isAdmin());
        return cargarDatosReales({ periodoDias: PARAMETROS.periodoDias, admin: isAdmin(), signal: c.signal });
      })
      .then((d) => d && !c.signal.aborted && setDs(d))
      .catch((e) => e.name !== "AbortError" && setError(e.message))
      .finally(() => !c.signal.aborted && setCargando(false));
    return () => c.abort();
  }, [demo, version, navigate]);

  // Los datos reales excluyen siempre lo marcado como simulado: reales y simulados nunca se mezclan.
  // En modo demo, el simulador transforma el dataset simulado; con datos reales no interviene.
  const base = useMemo(() => (ds && ds.origen === "simulado" ? aplicarEscenario(ds, sim) : ds), [ds, sim]);
  const dsv = useMemo(
    () => (base && base.origen === "real" ? { ...base, lecturas: base.lecturas.filter((l) => !l.simulada), alertas: base.alertas.filter((a) => !a.simulada) } : base),
    [base],
  );
  const simuladasExcluidas = base && dsv ? base.lecturas.length - dsv.lecturas.length : 0;
  const t = useMemo(
    () => dsv && calcularTablero(dsv, { incluirSimulados: false, parametros: { intervaloEsperadoH: intervalo } }),
    [dsv, intervalo],
  );
  const abrir = useCallback((x) => setPila([x]), []);
  const Vista = vista[2];
  const usuario = getUser();

  return (
    <ModoSimulado.Provider value={demo}>
      <div className="min-h-screen bg-[#f2f6ef] text-canopy-900 dark:bg-gradient-to-br dark:from-[#071d0c] dark:via-[#0b2910] dark:to-[#10361a] dark:text-white">
        <header className="sticky top-0 z-30 border-b border-canopy-200 bg-white/95 backdrop-blur dark:border-white/10 dark:bg-[#071d0c]/95">
          <div className="mx-auto flex max-w-7xl flex-wrap items-center gap-3 px-4 py-3">
            <Link to="/dashboard" aria-label="Volver al panel" title="Volver al panel" className="rounded-lg border border-canopy-200 p-2 dark:border-white/10"><ArrowLeft size={18} /></Link>
            <div className="mr-auto min-w-0">
              <h1 className="flex flex-wrap items-center gap-2 text-lg font-bold leading-tight">Tablero estratégico <Insignia /></h1>
              <p className="truncate text-xs text-canopy-600 dark:text-canopy-300">
                Agrónoma DSS{t && ` · ${diaCorto(t.dias[0].clave)} al ${diaCorto(t.dias.at(-1).clave)} · ${demo ? "escenario SIMULADO" : `datos cargados ${fechaHora(t.ahora)}`}`}
                {!demo && usuario && ` · ${ROLE_LABELS[usuario.rol] ?? "Rol sin identificar"}`}
              </p>
            </div>
            <label className="text-sm">
              <span className="sr-only">Origen de los datos</span>
              <select value={origen} onChange={(e) => ir({ datos: e.target.value === "demo" ? "demo" : "" })} className="rounded-lg border border-canopy-200 bg-white px-3 py-1.5 dark:border-white/10 dark:bg-[#0f1b2c]">
                <option value="cuenta">Datos reales de mi cuenta</option>
                <option value="demo">Modo demo (SIMULADO)</option>
              </select>
            </label>
            <button type="button" onClick={() => setVersion((v) => v + 1)} aria-label="Actualizar datos" title="Actualizar datos" className="rounded-lg border border-canopy-200 p-2 dark:border-white/10"><RefreshCw size={18} className={cargando ? "animate-spin" : ""} /></button>
            <button type="button" onClick={onToggle} aria-label={dark ? "Modo claro" : "Modo oscuro"} className="rounded-lg border border-canopy-200 p-2 dark:border-white/10">{dark ? <Sun size={18} /> : <Moon size={18} />}</button>
          </div>
          <nav className="mx-auto flex max-w-7xl gap-1 overflow-x-auto px-4 pb-2" aria-label="Vistas del tablero">
            {VISTAS.map(([id, nombre]) => (
              <button key={id} type="button" onClick={() => ir({ vista: id })} aria-current={vista[0] === id ? "page" : undefined}
                className={`shrink-0 rounded-full px-3.5 py-1.5 text-sm font-medium transition ${vista[0] === id ? "bg-green-700 text-white dark:bg-gold-300 dark:text-[#1a1a19]" : "text-canopy-700 hover:bg-canopy-100 dark:text-canopy-200 dark:hover:bg-white/10"}`}>
                {nombre}
              </button>
            ))}
          </nav>
        </header>

        <main className="mx-auto max-w-7xl space-y-5 px-4 py-5">
          {demo ? (
            <p role="note" className="rounded-lg border-2 border-dashed border-[#fab219] bg-[#fab219]/15 px-4 py-2 text-sm font-semibold">
              ⚠ SIMULADO. Escenario de demostración generado por el sistema: no representa mediciones, alertas ni resultados reales de tu cuenta.{" "}
              <button type="button" className="underline" onClick={() => ir({ datos: "" })}>Volver a los datos reales</button>
            </p>
          ) : (
            t && (
              <div className="flex flex-wrap items-center gap-2 text-xs">
                <span className="rounded border border-green-600 px-2 py-0.5 font-bold uppercase tracking-wider text-green-800 dark:border-gold-300 dark:text-gold-300">Datos reales</span>
                <span className="rounded-full border border-canopy-200 px-2.5 py-1 dark:border-white/10">
                  {simuladasExcluidas ? `${simuladasExcluidas} lecturas marcadas como simuladas fueron excluidas` : "Sin lecturas simuladas en la cuenta"}
                </span>
                <span className="rounded-full border border-canopy-200 px-2.5 py-1 dark:border-white/10">{admin ? "Incluye datos comerciales (administrador)" : "Sin datos comerciales: tu rol no tiene acceso"}</span>
                {ds?.avisos.length > 0 && (
                  <button type="button" role="alert" onClick={() => ir({ vista: "calidad" })} className="rounded-full border border-[#fab219] bg-[#fab219]/15 px-2.5 py-1 font-medium">
                    ⚠ {ds.avisos.length} aviso(s) de carga · ver «Calidad del dato»
                  </button>
                )}
                <label className="ml-auto flex items-center gap-2">
                  Intervalo esperado de cada sensor (supuesto editable)
                  <select value={intervalo} onChange={(e) => setIntervalo(Number(e.target.value))} className="rounded border border-canopy-200 bg-white px-2 py-1 dark:border-white/10 dark:bg-[#0f1b2c]">
                    {[1, 3, 6, 12, 24].map((h) => <option key={h} value={h}>{h} h</option>)}
                  </select>
                </label>
              </div>
            )
          )}
          {demo && <Simulador sim={sim} setSim={setSim} />}
          {error && <p role="alert" className="rounded-lg border border-red-400 px-4 py-3 text-sm">No se pudieron cargar los datos: {error}</p>}
          {!t && !error && <p className="py-10 text-center">Cargando datos…</p>}
          {t && <Vista t={t} ds={dsv} abrir={abrir} />}
        </main>

        {t && pila.length > 0 && <Detalle pila={pila} setPila={setPila} t={t} ds={dsv} />}
      </div>
    </ModoSimulado.Provider>
  );
}
