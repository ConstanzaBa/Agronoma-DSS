import { getToken, setPendingFirstLogin, signOut } from "../auth.js";

// Única base URL del frontend: el Gateway. Definida en .env (VITE_API_URL).
const BASE = (import.meta.env.VITE_API_URL ?? "").replace(/\/+$/, "");
const PREFIX = "/v1";

/** Base del Gateway con el prefijo de versión (p. ej. para mostrar en la documentación). Vacía si falta VITE_API_URL. */
export const API_V1 = BASE ? `${BASE}${PREFIX}` : "";

export class ApiError extends Error {
  constructor(status, body, message) {
    super(message);
    this.status = status; // 0 = error de red / configuración
    this.code = body?.codigo ?? null;
    // Errores de validación 422 de Laravel: { campo: "mensaje" }
    // Silos/otros servicios responden { codigo: "validacion", detalles: { campo: [msgs] } }; Laravel estándar, { errors }.
    const errs = body?.errors ?? (body?.codigo === "validacion" ? body.detalles : null);
    this.fields =
      errs && typeof errs === "object"
        ? Object.fromEntries(Object.entries(errs).map(([k, v]) => [k, Array.isArray(v) ? v[0] : String(v)]))
        : null;
  }
}

/** URL absoluta de una ruta pública del Gateway (sin el prefijo /v1), p. ej. "/alertas/alertas/feed". */
export function apiUrl(path) {
  if (!BASE) throw new ApiError(0, null, "Falta configurar VITE_API_URL.");
  return `${BASE}${PREFIX}${path}`;
}

// Códigos de error del backend/Gateway con un mensaje claro para la persona (el texto técnico del backend no se muestra).
const MENSAJES_CODIGO = {
  sin_cuenta: "Tu usuario ya no pertenece a ninguna cuenta. Iniciá sesión nuevamente o consultá al administrador.",
  sin_permiso: "No tenés permiso para realizar esta acción.",
  rol_invalido: "Tu rol no está habilitado para usar esta función. Consultá al administrador de tu cuenta.",
  sin_estancia: "Todavía no tenés una estancia asignada. Consultá al administrador de tu cuenta.",
  dato_global: "Los datos de mercado son globales y no se cargan desde una cuenta.",
  reglas_globales: "Las reglas de alerta son globales del sistema y no se pueden modificar desde tu cuenta.",
  establecimiento_invalido: "El establecimiento elegido no pertenece a tu cuenta. Elegí otro e intentá de nuevo.",
  servicio_no_disponible: "El servicio no está disponible en este momento. Intentá de nuevo en unos minutos.",
  demasiadas_solicitudes: "Demasiados intentos. Esperá un momento antes de reintentar.",
  primer_ingreso_pendiente: "Tenés que completar tu primer ingreso antes de continuar.",
  no_encontrado: "No se encontró el recurso solicitado.",
  codigo_invalido: "El código ingresado no es válido o ya no puede utilizarse.",
  conflicto: "La operación entra en conflicto con el estado actual. Actualizá los datos e intentá nuevamente.",
  validacion: "Revisá los datos ingresados.",
  error_interno: "Ocurrió un error interno. Intentá nuevamente más tarde.",
  clima_no_disponible: "No hay datos climáticos disponibles en este momento.",
  simulacion_deshabilitada: "La simulación de sensores no está habilitada en este entorno.",
  sin_sensores: "El lote no tiene sensores activos para simular lecturas.",
  simulacion_fallida: "No se pudo completar la simulación de lecturas.",
  silo_con_stock: "No se puede dar de baja un silo que todavía tiene stock.",
  silo_dado_de_baja: "El silo ya fue dado de baja y no admite operaciones.",
  movimiento_no_anulable: "Este movimiento no se puede anular.",
  stock_insuficiente: "El stock disponible no alcanza para realizar la operación.",
  capacidad_excedida: "La operación supera la capacidad del silo.",
  capacidad_menor_al_stock: "La capacidad indicada no puede ser menor al stock actual.",
  cultivo_invalido: "El cultivo seleccionado no es válido.",
  limite_plan: "La operación supera los límites de tu plan.",
  plan_incompatible: "El plan seleccionado no es compatible con la configuración actual.",
  sin_datos: "Todavía no hay datos disponibles para esta consulta.",
  supuestos_no_cargados: "Todavía no se cargaron los supuestos necesarios para el cálculo.",
};

// Auth responde 503 con un mensaje propio ("No se creó nada; reintentá."): en estas rutas se muestra tal cual.
const MENSAJE_503_PROPIO = /^\/auth\/(registro|contratacion|recuperar-contrasena)$/;

export function endSession() {
  signOut();
  if (window.location.pathname !== "/login") window.location.replace("/login");
}

/**
 * Llama al Gateway. `path` es la ruta pública sin el prefijo /v1, p. ej. "/auth/login".
 * `auth: false` omite el token y no dispara el cierre de sesión ante 401 (login/registro).
 */
export async function request(path, { method = "GET", body, auth = true, signal } = {}) {
  if (!BASE) throw new ApiError(0, null, "Falta configurar VITE_API_URL.");

  const headers = { Accept: "application/json" };
  if (body !== undefined) headers["Content-Type"] = "application/json";
  if (auth) {
    const token = getToken();
    if (token) headers.Authorization = `Bearer ${token}`;
  }

  let res;
  try {
    res = await fetch(`${BASE}${PREFIX}${path}`, {
      method,
      headers,
      body: body !== undefined ? JSON.stringify(body) : undefined,
      signal,
    });
  } catch (err) {
    if (err?.name === "AbortError") throw err;
    throw new ApiError(0, null, "No se pudo conectar con el servidor. Revisá tu conexión.");
  }

  let data = null;
  try {
    data = await res.json();
  } catch {
    /* respuesta sin cuerpo JSON */
  }

  if (!res.ok) {
    // 401: token ausente/vencido/inválido → sesión terminada.
    // 403: sin permiso; si la cuenta fue desactivada también se cierra la sesión.
    // 403 sin_cuenta (Gateway): el usuario ya no pertenece a ninguna cuenta (p. ej. empleado dado de baja) → sin acceso.
    if (auth && res.status === 401 && data?.codigo === "no_autenticado") endSession();
    // El Gateway bloquea la navegación autenticada mientras el primer ingreso está pendiente.
    // SUPUESTO: lo informa con 403 y codigo "primer_ingreso_pendiente" (o el indicador homónimo en el cuerpo).
    if (auth && res.status === 403 && (data?.codigo === "primer_ingreso_pendiente" || data?.primer_ingreso_pendiente === true)) {
      setPendingFirstLogin(true);
      if (window.location.pathname !== "/primer-ingreso") window.location.replace("/primer-ingreso");
    }
    // Mensaje entendible común para los códigos de permisos/contexto (los módulos pueden afinarlo después).
    const propio503 = res.status === 503 && MENSAJE_503_PROPIO.test(path) && data?.mensaje;
    // 429 (rate limit del Gateway / límite de intentos de login): `Retry-After` indica los segundos de espera.
    const retryHeader = res.headers.get("Retry-After");
    const retrySeconds = Number(retryHeader);
    const retryAfter = Number.isFinite(retrySeconds) && retrySeconds > 0
      ? retrySeconds
      : retryHeader && Number.isFinite(Date.parse(retryHeader))
        ? Math.max(0, Math.ceil((Date.parse(retryHeader) - Date.now()) / 1000))
        : 0;
    let amigable = !propio503 && [403, 422, 429, 503].includes(res.status) ? MENSAJES_CODIGO[data?.codigo] : null;
    if (res.status === 429 && retryAfter > 0 && amigable) amigable = amigable.replace("un momento", `${retryAfter} s`);
    const detalles = data?.detalles;
    const detalleTexto = typeof detalles === "string"
      ? detalles
      : detalles && typeof detalles === "object"
        ? Object.entries(detalles).map(([k, v]) => `${k}: ${Array.isArray(v) ? v.join(", ") : String(v)}`).join(" · ")
        : "";
    const requestId = res.headers.get("X-Request-Id");
    const motivoConflicto = data?.detalles?.motivo;
    const mensajeConflicto = res.status === 409 && motivoConflicto === "otra_operacion"
      ? "El movimiento ya está asociado a otra operación."
      : res.status === 409 && motivoConflicto === "otro_silo"
        ? "El movimiento pertenece a otro silo."
        : null;
    const baseMessage = mensajeConflicto ?? amigable ?? data?.mensaje ?? data?.message ?? `Error ${res.status}`;
    const error = new ApiError(res.status, data, [baseMessage, data?.codigo ? `Código: ${data.codigo}` : "", detalleTexto].filter(Boolean).join(" · "));
    error.detalles = detalles ?? null;
    error.requestId = requestId;
    error.retryAfter = retryAfter;
    if (requestId) error.message += ` (Solicitud: ${requestId})`;
    throw error;
  }
  return data;
}
