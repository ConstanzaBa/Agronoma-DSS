import { request } from "./http.js";

// Campo vía Gateway: /v1/campo/<ruta>  (interno: /api/v1/<ruta>).
// Los listados llegan como { data: [...], meta } (o directamente un arreglo).
export const rows = (res) => {
  return Array.isArray(res) ? res : Array.isArray(res?.data) ? res.data : [];
};

const getPaginationMeta = (meta) => {
  if (!meta || typeof meta !== "object") return { current: 1, last: 1 };
  const current =
    Number(meta.pagina ?? meta.pagina_actual ?? meta.current_page ?? 1) || 1;
  const last = Number(meta.ultima_pagina ?? meta.last_page ?? 1) || 1;
  return { current, last };
};

const withPage = (basePath, page, extraParams) => {
  const q = new URLSearchParams(extraParams);
  if (page > 1) q.set("pagina", String(page));
  const qs = q.toString();
  return `${basePath}${qs ? `?\${qs}` : ""}`;
};

async function fetchAllPages(buildUrlForPage, signal) {
  const firstRes = await request(buildUrlForPage(1), { signal });
  const items = [...rows(firstRes)];
  const { current, last } = getPaginationMeta(firstRes?.meta);

  for (let page = current + 1; page <= last; page += 1) {
    if (signal?.aborted) break;
    const pageRes = await request(buildUrlForPage(page), { signal });
    items.push(...rows(pageRes));
  }

  return items;
}

// Los listados se normalizan desde `data` cuando el backend responde `{ data, meta }`.
export const listEstablecimientos = (signal) =>
  fetchAllPages((page) => withPage("/campo/establecimientos", page), signal);
export const createEstablecimiento = (body) =>
  request("/campo/establecimientos", { method: "POST", body });
export const listLotesDe = (establecimientoId, signal) =>
  fetchAllPages(
    (page) =>
      withPage(`/campo/establecimientos/${establecimientoId}/lotes`, page),
    signal,
  );
/** GET /lotes/{id} → lote con `dispositivos: [{ id, nombre, latitud, longitud, activo, ultima_conexion_en, ... }]` (LoteController::show hace load('dispositivos')). */
export const getLote = (id, signal) =>
  request(`/campo/lotes/${id}`, { signal });
export const createLote = (establecimientoId, body) =>
  request(`/campo/establecimientos/${establecimientoId}/lotes`, {
    method: "POST",
    body,
  });
export const updateLote = (id, body) =>
  request(`/campo/lotes/${id}`, { method: "PUT", body });
export const updateEstablecimiento = (id, body) =>
  request(`/campo/establecimientos/${id}`, { method: "PUT", body });
export const deleteEstablecimiento = (id) =>
  request(`/campo/establecimientos/${id}`, { method: "DELETE" });
export const deleteLote = (id) =>
  request(`/campo/lotes/${id}`, { method: "DELETE" });
/** GET /establecimientos/{id}/clima → { actual: { temperatura_c, humedad_pct, precipitacion_mm, viento_kmh }, fuente, desactualizada, consultado_en, ... } (503 clima_no_disponible). */
export const getClima = (establecimientoId, signal) =>
  request(`/campo/establecimientos/${establecimientoId}/clima`, { signal });
/** POST /lotes/{id}/dispositivos → { dispositivo, token, permisos, aviso } (el token se muestra una sola vez). */
export const createDispositivo = (loteId, body) =>
  request(`/campo/lotes/${loteId}/dispositivos`, { method: "POST", body });
/** PATCH /dispositivos/{id} { activo } → dispositivo actualizado. Desactivar no toca el token; reactivar sigue usando el mismo. */
export const setDispositivoActivo = (id, activo) =>
  request(`/campo/dispositivos/${id}`, { method: "PATCH", body: { activo } });
/** POST /dispositivos/{id}/token → { dispositivo, token, permisos, aviso }. El token nuevo se muestra una sola vez y el anterior queda invalidado. */
export const regenerarTokenDispositivo = (id) =>
  request(`/campo/dispositivos/${id}/token`, { method: "POST" });
export const listTiposCultivo = (signal) =>
  fetchAllPages((page) => withPage("/campo/tipos-cultivo", page), signal);
/** Cada lectura trae `simulada` (true = generada por la simulación, no por un sensor físico). */
export const listLecturas = (loteId, { desde, hasta } = {}, signal) => {
  const extra = {};
  if (desde) extra.desde = desde;
  if (hasta) extra.hasta = hasta;
  return fetchAllPages(
    (page) => withPage(`/campo/lotes/${loteId}/lecturas`, page, extra),
    signal,
  );
};
/**
 * POST /lotes/{id}/sincronizar-sensores { escenario: normal | warning | critical } (solo administrador).
 * Simula UNA lectura por sensor activo del lote a través de la recepción real de Campo (`RecepcionLecturas`); las lecturas
 * quedan marcadas `simulada: true`. → { simulada, escenario, lecturas_creadas, resultados: [...], lote: { id, estado, ultima_humedad_suelo_pct } }.
 * 403 `simulacion_deshabilitada` si el entorno no la habilita; 422 `sin_sensores` si el lote no tiene sensores activos.
 */
export const sincronizarSensores = (loteId, escenario = "normal") =>
  request(`/campo/lotes/${loteId}/sincronizar-sensores`, {
    method: "POST",
    body: { escenario },
  });
export const listLluvia = (loteId, { desde, hasta } = {}, signal) => {
  const extra = {};
  if (desde) extra.desde = desde; // formato date (YYYY-MM-DD)
  if (hasta) extra.hasta = hasta;
  return fetchAllPages(
    (page) => withPage(`/campo/lotes/${loteId}/lluvia`, page, extra),
    signal,
  );
};
export const createLluvia = (loteId, body) =>
  request(`/campo/lotes/${loteId}/lluvia`, { method: "POST", body });

// ── Administración de la cuenta (solo rol admin; la seguridad real está en el backend) ──────────────────────
/** POST /establecimientos/{id}/codigos → código de registro para empleados de esa estancia. */
export const createCodigo = (establecimientoId) =>
  request(`/campo/establecimientos/${establecimientoId}/codigos`, {
    method: "POST",
  });
/** GET /codigos → códigos de la cuenta (estados: activo | usado | revocado). */
export const listCodigos = (estado, signal) => {
  const extra = {};
  if (estado) extra.estado = estado;
  return fetchAllPages(
    (page) => withPage("/campo/codigos", page, extra),
    signal,
  );
};
/** DELETE /codigos/{id} → revoca el código. */
export const revokeCodigo = (id) =>
  request(`/campo/codigos/${id}`, { method: "DELETE" });
/** GET /empleados → empleados de la cuenta (no incluye al administrador). */
export const listEmpleados = (signal) =>
  fetchAllPages((page) => withPage("/campo/empleados", page), signal);
/** GET /empleados/{id} → detalle y estancia asignada. */
export const getEmpleado = (id, signal) =>
  request(`/campo/empleados/${id}`, { signal });
/** DELETE /empleados/{id} → baja: sin acceso y libera su cupo. */
export const deleteEmpleado = (id) =>
  request(`/campo/empleados/${id}`, { method: "DELETE" });
