import { request } from "./http.js";

// Rutas del Gateway: /v1/auth/* → servicio Auth. El navegador nunca llama a Auth directamente.

export const login = (correo, contrasena) =>
  request("/auth/login", { method: "POST", auth: false, body: { correo, contrasena } });

/** Contratación: crea cuenta + plan + administrador único. plan ∈ core | pro | enterprise. */
export const contratar = ({ nombre, apellido, correo, plan }) =>
  request("/auth/contratacion", { method: "POST", auth: false, body: { nombre, apellido, correo, plan } });

/**
 * Registro EXCLUSIVO de empleados. Nunca se envía rol=admin ni IDs de cuenta/usuario/empleado/estancia:
 * la pertenencia la resuelve el backend a partir de codigo_estancia.
 */
export const register = ({ codigo_estancia, rol, nombre, apellido, correo, contrasena, profesion }) => {
  const body = { codigo_estancia, rol, nombre, apellido, correo, contrasena };
  if (profesion) body.profesion = profesion; // dato personal opcional, no equivale al rol
  return request("/auth/registro", { method: "POST", auth: false, body });
};

/**
 * Recuperación de contraseña (rutas públicas, sin Bearer).
 * POST /auth/recuperar-contrasena { correo } → 202 con el mismo mensaje exista o no el correo (no revela cuentas).
 * El correo trae un código de recuperación y, si Auth tiene RECUPERACION_URL, un enlace con ?token=...
 */
export const recuperarContrasena = (correo) =>
  request("/auth/recuperar-contrasena", { method: "POST", auth: false, body: { correo } });

/**
 * POST /auth/restablecer-contrasena { token, contrasena }: el token es de un solo uso y vence.
 * Al restablecer, Auth cierra todas las sesiones de la persona. 422 con detalles.token = token inválido o vencido.
 */
export const restablecerContrasena = (token, contrasena) =>
  request("/auth/restablecer-contrasena", { method: "POST", auth: false, body: { token, contrasena } });

export const getMe = () => request("/auth/me");

export const logout = () => request("/auth/logout", { method: "POST" });

/**
 * Primer ingreso (POST /auth/primer-ingreso): datos personales + contraseña propia (8 a 100 caracteres).
 * Contrato: nombre, apellido y contrasena requeridos; telefono y profesion opcionales. Solo una vez, y solo si está pendiente.
 */
export const primerIngreso = ({ nombre, apellido, telefono, profesion, contrasena }) =>
  request("/auth/primer-ingreso", {
    method: "POST",
    body: { nombre, apellido, telefono: telefono || null, profesion: profesion || null, contrasena },
  });

export const getPerfil = (signal) => request("/auth/perfil", { signal });

/** Datos personales previstos: nombre, apellido, teléfono, profesión (el correo no se cambia). */
export const updatePerfil = ({ nombre, apellido, telefono, profesion }) =>
  request("/auth/perfil", {
    method: "PUT",
    body: { nombre, apellido, telefono: telefono || null, profesion: profesion || null },
  });

/**
 * POST /auth/cambiar-contrasena (Bearer de persona): contrasena_actual + contrasena (nueva, 8 a 100 caracteres).
 * Las demás sesiones del usuario se cierran; la actual se conserva. Los fallos de la contraseña actual se limitan como el login (429).
 */
export const cambiarContrasena = ({ contrasena_actual, contrasena }) =>
  request("/auth/cambiar-contrasena", { method: "POST", body: { contrasena_actual, contrasena } });
