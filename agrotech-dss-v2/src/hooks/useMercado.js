import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { calcularIndiceVenta, getIndiceVenta, getQuotes, mapIndice, registrarCotizacion } from "../api/mercado.js";

// Resultado incierto: error de red (status 0) o 5xx. No se sabe si el POST llegó a guardarse → se conserva la clave
// para poder reintentar la MISMA acción con "Reintentar".
const esIncierto = (err) => err?.status === 0 || err?.status >= 500;
// Reintento automático solo si el fallo no es un error controlado: red caída o 5xx SIN `codigo`.
// Un 503 con `codigo` (p. ej. servicio_no_disponible) se muestra al usuario sin insistir.
const esAutoReintentable = (err) => err?.status === 0 || (err?.status >= 500 && !err?.code);
const espera = (ms) => new Promise((r) => setTimeout(r, ms));
const REINTENTOS_AUTOMATICOS = 1; // como máximo un reintento automático, con la misma clave

/** Cotizaciones e índice de venta reales (Gateway /v1/mercado/...). `silos` viene de useSilos. */
export function useMercado(silos, { conIndice = true } = {}) {
  const [quotes, setQuotes] = useState([]);
  const [quotesLoading, setQuotesLoading] = useState(true);
  const [quotesError, setQuotesError] = useState("");
  const [siloId, setSiloId] = useState(null);
  const [indice, setIndice] = useState(null);
  const [sinIndice, setSinIndice] = useState(false); // GET → 404 sin_datos: el silo todavía no tiene índice calculado
  const [oppLoading, setOppLoading] = useState(false);
  const [oppError, setOppError] = useState("");
  const [calculando, setCalculando] = useState(false);
  const [calcError, setCalcError] = useState("");
  const [calcPendiente, setCalcPendiente] = useState(false); // hay un cálculo de resultado incierto que se puede reintentar con la misma clave
  const claveRef = useRef(null); // { siloId, clave }: UUID de la acción de cálculo en curso o incierta
  const calculandoRef = useRef(false);
  const [version, setVersion] = useState(0); // se incrementa al cambiar datos que afectan margen/índice (supuestos, divisas, insumos…)
  const refresh = useCallback(() => setVersion((n) => n + 1), []);

  const reloadQuotes = useCallback(async () => {
    if (!conIndice) {
      setQuotes([]);
      setQuotesError("");
      setQuotesLoading(false);
      return;
    }
    setQuotesLoading(true);
    try {
      setQuotes(await getQuotes());
      setQuotesError("");
    } catch (err) {
      setQuotesError(err.message || "No se pudieron cargar las cotizaciones.");
    } finally {
      setQuotesLoading(false);
    }
  }, [conIndice]);

  useEffect(() => {
    reloadQuotes();
  }, [reloadQuotes]);

  const oppSiloId = silos.some((s) => s.id === siloId) ? siloId : silos[0]?.id ?? null;
  const oppSiloIdRef = useRef(oppSiloId);
  oppSiloIdRef.current = oppSiloId;

  // Al cambiar de silo se descarta cualquier error o reintento pendiente del cálculo anterior.
  useEffect(() => {
    setCalcError("");
    setCalcPendiente(false);
    if (claveRef.current && claveRef.current.siloId !== oppSiloId) claveRef.current = null;
  }, [oppSiloId]);

  // GET /v1/mercado/silos/{id}/indice-venta: solo consulta el último índice ya calculado (no calcula, no guarda, no publica).
  useEffect(() => {
    setSinIndice(false);
    if (!conIndice || !oppSiloId) {
      setIndice(null); // el índice de venta es solo del admin: el empleado no lo pide
      return;
    }
    const ctrl = new AbortController();
    setOppLoading(true);
    getIndiceVenta(oppSiloId, ctrl.signal)
      .then((r) => {
        setIndice(mapIndice(r));
        setOppError("");
      })
      .catch((err) => {
        if (err?.name === "AbortError") return;
        setIndice(null);
        if (err?.status === 404 && err?.code === "sin_datos") {
          setOppError("");
          setSinIndice(true); // todavía no existe un índice: se ofrece calcularlo
          return;
        }
        setOppError(err.message || "No se pudo consultar el índice de venta.");
      })
      .finally(() => !ctrl.signal.aborted && setOppLoading(false));
    return () => ctrl.abort();
  }, [conIndice, oppSiloId, silos, quotes, version]);

  /**
   * POST /v1/mercado/silos/{id}/indice-venta { clave_idempotencia }: acción explícita del usuario.
   * - Cada acción nueva genera un UUID v4 nuevo.
   * - Ante error de red o 5xx sin `codigo` se reintenta una sola vez, automáticamente, con ese mismo UUID.
   * - Si el resultado sigue siendo incierto (o fue un 5xx controlado), la clave se conserva en claveRef y el botón pasa
   *   a "Reintentar", que la reutiliza.
   * - Un 200 (clave ya procesada) se trata igual que un 201: devuelve el resultado anterior.
   * Devuelve true si se obtuvo un índice.
   */
  const calcularIndice = useCallback(async () => {
    const id = oppSiloId;
    if (!conIndice || !id || calculandoRef.current) return false;
    calculandoRef.current = true;
    setCalculando(true);
    setCalcError("");
    setCalcPendiente(false);

    const previa = claveRef.current;
    const clave = previa && previa.siloId === id ? previa.clave : crypto.randomUUID();
    claveRef.current = { siloId: id, clave };

    try {
      for (let intento = 0; ; intento++) {
        try {
          const r = await calcularIndiceVenta(id, clave);
          claveRef.current = null; // acción terminada: el próximo clic usa un UUID nuevo
          if (oppSiloIdRef.current === id) {
            setIndice(mapIndice(r));
            setSinIndice(false);
            setOppError("");
          }
          refresh(); // recarga el historial del índice
          return true;
        } catch (err) {
          if (esAutoReintentable(err) && intento < REINTENTOS_AUTOMATICOS) {
            await espera(1000);
            continue; // misma clave
          }
          throw err;
        }
      }
    } catch (err) {
      if (esIncierto(err)) setCalcPendiente(true); // la clave se conserva para "Reintentar"
      else claveRef.current = null; // error definitivo (4xx): no hay nada que reintentar con esa clave
      setCalcError(err.message || "No se pudo calcular el índice de venta.");
      return false;
    } finally {
      calculandoRef.current = false;
      setCalculando(false);
    }
  }, [conIndice, oppSiloId, refresh]);

  /** POST /mercado/cotizaciones y recarga la tabla. */
  const setPrice = useCallback(
    async (tipoCultivoId, price) => {
      await registrarCotizacion(tipoCultivoId, price);
      await reloadQuotes();
      refresh();
    },
    [reloadQuotes, refresh]
  );

  const opportunity = useMemo(() => {
    const silo = silos.find((s) => s.id === oppSiloId);
    if (!silo || !indice) return null;
    const quote = quotes.find((q) => q.crop === silo.crop) ?? { crop: silo.crop, price: null };
    return { ...indice, silo, quote };
  }, [silos, oppSiloId, indice, quotes]);

  return {
    quotes,
    quotesLoading,
    quotesError,
    opportunity,
    oppLoading,
    oppError,
    sinIndice,
    calculando,
    calcError,
    calcPendiente,
    calcularIndice,
    oppSiloId,
    setOppSilo: setSiloId,
    setPrice,
    reload: reloadQuotes,
    version,
    refresh,
  };
}
