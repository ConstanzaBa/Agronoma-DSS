import { ArrowDownToLine, ArrowUpFromLine, Loader2, X } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import {
  anularMovimiento,
  getSilo,
  getSiloStock,
  listMovimientos,
  listSilos,
} from "../../api/silos.js";
import { useDialog } from "../dialog/DialogProvider.jsx";

const nf = (n) =>
  Number(n).toLocaleString("es-AR", { maximumFractionDigits: 2 });
const dash = (v, u = "") => (v == null || v === "" ? "—" : `${v}${u}`);

// GET /silos/{id} está documentado sin esquema de objeto (el OpenAPI dice "array"): se acepta el silo directo, { data } o un arreglo.
// Siempre se elige el elemento cuyo id coincide con el pedido; nunca se toma el primero a ciegas.
const unwrap = (r, id) => {
  const inner = r?.id == null && r?.data != null ? r.data : r;
  if (Array.isArray(inner)) {
    const match = inner.find((x) => String(x?.id) === String(id));
    return (
      match ??
      (inner.length === 1 && inner[0]?.id == null ? inner[0] : undefined)
    );
  }
  return inner?.id != null && String(inner.id) !== String(id)
    ? undefined
    : inner;
};

/**
 * Detalle de un silo: GET /silos/{id}, GET /silos/{id}/stock y GET /silos/{id}/movimientos.
 * `refreshKey` recarga tras editar o registrar una medición.
 */
export default function SiloDetailModal({
  siloId,
  zones = [],
  tipos = [],
  refreshKey = 0,
  onClose,
  onEdit,
  onMedicion,
  onMovimiento,
  isAdmin = false,
}) {
  const [st, setSt] = useState({ state: "loading" });
  const dialog = useDialog();
  const [annulling, setAnnulling] = useState(null);
  const annulKeys = useRef(new Map());

  useEffect(() => {
    if (siloId == null) return;
    const ctrl = new AbortController();
    // Al cambiar de silo se descarta lo anterior (si no, se ve el silo previo mientras carga); en refresh del mismo silo se conserva.
    setSt((s) =>
      s.silo && String(s.silo.id) === String(siloId)
        ? { ...s, state: "loading" }
        : { state: "loading" },
    );
    // El silo se resuelve por id: primero GET /silos/{id}; si la respuesta no trae ese silo, se busca en el listado.
    const resolveSilo = async (signal) => {
      const raw = await getSilo(siloId, signal).catch((e) => {
        if (e.name === "AbortError") throw e;
        return null;
      });
      const found = unwrap(raw, siloId);
      if (found) return found;
      console.warn(`GET /silos/${siloId} no devolvió ese silo:`, raw);
      return (await listSilos(signal)).find(
        (x) => String(x.id) === String(siloId),
      );
    };
    Promise.all([
      resolveSilo(ctrl.signal),
      getSiloStock(siloId, ctrl.signal),
      listMovimientos(siloId, ctrl.signal),
    ])
      .then(([silo, stock, movs]) => {
        if (!silo) throw new Error("No se encontró el silo solicitado.");
        setSt({ state: "done", silo, stock, movs });
      })
      .catch(
        (e) =>
          e.name !== "AbortError" && setSt({ state: "error", msg: e.message }),
      );
    return () => ctrl.abort();
  }, [siloId, refreshKey]);

  useEffect(() => {
    if (siloId == null) return;
    const onKey = (e) => e.key === "Escape" && onClose();
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [siloId, onClose]);

  if (siloId == null) return null;
  const { stock, movs = [] } = st;
  const silo =
    st.silo && String(st.silo.id) === String(siloId) ? st.silo : undefined;
  const tipo = tipos.find((t) => t.id === silo?.tipo_cultivo_id)?.nombre;
  const zone = zones.find((z) => z.id === silo?.establecimiento_id)?.name;

  const annulledIds = new Set(
    movs
      .filter((m) => m.anula_movimiento_id != null)
      .map((m) => Number(m.anula_movimiento_id))
      .filter(Number.isFinite),
  );
  const canOperate = !!silo && !silo.dado_de_baja_en;
  const annul = async (movement) => {
    if (
      !isAdmin ||
      !canOperate ||
      movement.anula_movimiento_id ||
      annulledIds.has(Number(movement.id))
    )
      return;
    const ok = await dialog.confirm({
      variant: "warning",
      danger: true,
      title: "¿Anular el movimiento?",
      message:
        "Se registrará un movimiento compensatorio. El movimiento original no se editará ni eliminará.",
      confirmText: "Anular",
    });
    if (!ok) return;
    setAnnulling(movement.id);
    if (!annulKeys.current.has(movement.id))
      annulKeys.current.set(movement.id, crypto.randomUUID());
    try {
      await anularMovimiento(siloId, movement.id, {
        key: annulKeys.current.get(movement.id),
      });
      annulKeys.current.delete(movement.id);
      const ctrl = new AbortController();
      const [siloData, stockData, movementData] = await Promise.all([
        getSilo(siloId, ctrl.signal),
        getSiloStock(siloId, ctrl.signal),
        listMovimientos(siloId, ctrl.signal),
      ]);
      setSt({
        state: "done",
        silo: unwrap(siloData, siloId) ?? silo,
        stock: stockData,
        movs: movementData,
      });
    } catch (err) {
      await dialog.alert({
        variant: "error",
        title: "No se pudo anular el movimiento",
        message: err.message || "Intentá nuevamente.",
      });
    } finally {
      setAnnulling(null);
    }
  };

  const rows = silo
    ? [
        ["Tipo", silo.tipo],
        ["Establecimiento", zone ?? `#${silo.establecimiento_id}`],
        ["Cultivo", tipo ?? "Sin cultivo"],
        ["Capacidad", `${nf(silo.capacidad_tn)} t`],
        [
          "Stock",
          stock
            ? `${nf(stock.stock_tn)} t (${dash(stock.ocupacion_pct, "%")})`
            : "—",
        ],
        [
          "Entradas / salidas",
          stock
            ? `${nf(stock.entradas_tn)} t / ${nf(stock.salidas_tn)} t`
            : "—",
        ],
        ["Humedad del grano", dash(silo.humedad_grano_pct, "%")],
        ["Temp. del núcleo", dash(silo.temperatura_nucleo_c, "°C")],
        ["Temp. límite", dash(silo.temperatura_limite_c, "°C")],
        ["Almacenado desde", dash(silo.almacenado_desde)],
        ["Última medición", dash(silo.medido_en)],
        ["Dado de baja", dash(silo.dado_de_baja_en)],
      ]
    : [];

  return (
    <div
      className="fixed inset-0 z-50 grid place-items-end bg-black/50 p-0 backdrop-blur-sm sm:place-items-center sm:p-4"
      onMouseDown={(e) => e.target === e.currentTarget && onClose()}
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="silo-title"
        className="max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-t-3xl border border-canopy-200 bg-white p-6 shadow-2xl dark:border-white/10 dark:bg-[#0f1b2c] sm:rounded-3xl"
      >
        <div className="flex items-start justify-between gap-4">
          <h2
            id="silo-title"
            className="text-xl font-bold text-canopy-900 dark:text-white"
          >
            {silo?.nombre ?? "Detalle del silo"}
          </h2>
          <button
            onClick={onClose}
            aria-label="Cerrar"
            className="rounded-lg p-1.5 text-canopy-600 hover:bg-canopy-100 dark:text-canopy-300 dark:hover:bg-white/10"
          >
            <X size={20} />
          </button>
        </div>

        {st.state === "loading" && !silo && (
          <p className="mt-6 flex items-center gap-2 text-sm text-canopy-600 dark:text-canopy-300">
            <Loader2 size={15} className="animate-spin" /> Cargando…
          </p>
        )}
        {st.state === "error" && (
          <p
            role="alert"
            className="mt-6 text-sm text-red-600 dark:text-red-400"
          >
            {st.msg || "No se pudo cargar el silo."}
          </p>
        )}

        {silo && (
          <>
            <dl className="mt-5 grid grid-cols-2 gap-x-4 gap-y-3">
              {rows.map(([k, v]) => (
                <div key={k}>
                  <dt className="font-mono text-[10px] uppercase tracking-wider text-canopy-600 dark:text-canopy-300">
                    {k}
                  </dt>
                  <dd className="mt-0.5 text-sm font-semibold text-canopy-900 dark:text-white">
                    {v}
                  </dd>
                </div>
              ))}
            </dl>

            <div className="mt-5 flex flex-wrap gap-2">
              {canOperate && onEdit && (
                <button
                  onClick={() => onEdit(silo)}
                  className="rounded-lg border border-canopy-300 px-3.5 py-2 text-sm font-semibold text-canopy-800 hover:bg-canopy-100 dark:border-white/15 dark:text-canopy-100 dark:hover:bg-white/5"
                >
                  Editar silo
                </button>
              )}
              {canOperate && (
                <button
                  onClick={() => onMedicion(silo)}
                  className="rounded-lg border border-canopy-300 px-3.5 py-2 text-sm font-semibold text-canopy-800 hover:bg-canopy-100 dark:border-white/15 dark:text-canopy-100 dark:hover:bg-white/5"
                >
                  Registrar medición
                </button>
              )}
              {canOperate && (
                <button
                  onClick={() => onMovimiento(silo)}
                  className="rounded-lg bg-orange-500 px-3.5 py-2 text-sm font-bold text-white shadow-md hover:bg-orange-600"
                >
                  Registrar movimiento
                </button>
              )}
            </div>

            <h3 className="mt-6 font-mono text-[11px] uppercase tracking-[0.18em] text-canopy-600/80 dark:text-canopy-300">
              Movimientos recientes
            </h3>
            {movs.length === 0 ? (
              <p className="mt-2 text-sm text-canopy-600 dark:text-canopy-300">
                Sin movimientos.
              </p>
            ) : (
              <ul className="mt-2 divide-y divide-canopy-100 dark:divide-white/10">
                {movs.map((m) => {
                  const Icon =
                    m.direccion === "out" ? ArrowUpFromLine : ArrowDownToLine;
                  return (
                    <li key={m.id} className="flex items-center gap-3 py-2.5">
                      <Icon
                        size={16}
                        className="shrink-0 text-canopy-600 dark:text-gold-300"
                      />
                      <span className="min-w-0 flex-1 truncate text-sm text-canopy-900 dark:text-white">
                        {m.direccion === "out" ? "Despacho" : "Ingreso"}{" "}
                        {nf(m.toneladas)} t
                        <span className="ml-2 font-mono text-xs text-canopy-600 dark:text-canopy-300">
                          {String(m.fecha_movimiento).slice(0, 10)}
                          {m.observacion ? ` · ${m.observacion}` : ""}
                        </span>
                        {m.anula_movimiento_id && (
                          <span className="ml-2 text-xs text-canopy-500">
                            Anula #{m.anula_movimiento_id}
                          </span>
                        )}
                      </span>
                      {isAdmin &&
                        canOperate &&
                        !m.anula_movimiento_id &&
                        !annulledIds.has(Number(m.id)) && (
                          <button
                            disabled={annulling === m.id}
                            onClick={() => annul(m)}
                            className="text-xs font-semibold text-red-600 disabled:opacity-50"
                          >
                            {annulling === m.id ? "Anulando…" : "Anular"}
                          </button>
                        )}
                    </li>
                  );
                })}
              </ul>
            )}
          </>
        )}
      </div>
    </div>
  );
}
