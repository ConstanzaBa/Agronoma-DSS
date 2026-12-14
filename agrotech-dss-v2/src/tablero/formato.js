export const numero = (v, dec = 0) =>
  v === null || v === undefined || Number.isNaN(v) ? "—" : v.toLocaleString("es-AR", { minimumFractionDigits: dec, maximumFractionDigits: dec });

export function valorKpi(k, v = k.valor) {
  if (v === null || v === undefined || Number.isNaN(v)) return "No disponible";
  if (k.unidad === "%") return `${numero(v, v % 1 === 0 ? 0 : 1)} %`;
  if (k.unidad === "USD") return `USD ${numero(v)}`;
  if (k.unidad === "USD/ha") return `USD ${numero(v)}/ha`;
  if (k.unidad === "alertas" && v === 1) return "1 alerta";
  const dec = k.unidad === "h" || k.unidad === "min" ? 1 : 0;
  return `${numero(v, dec)} ${k.unidad}`;
}

export const metaTexto = (k) => (k.meta ? `Meta propuesta ${k.meta.op === ">=" ? "≥" : "≤"} ${numero(k.meta.valor)}${k.unidad === "%" ? " %" : ` ${k.unidad}`}` : "Sin meta: indicador de contexto");

/** Cuánto falta (o sobra) respecto de la meta, en palabras. */
export function brechaTexto(k) {
  if (!k.meta || k.valor === null) return "No se puede comparar con la meta propuesta";
  const d = k.meta.op === ">=" ? k.meta.valor - k.valor : k.valor - k.meta.valor;
  if (d <= 1e-9) return "Cumple la meta propuesta";
  const u = k.unidad === "%" ? "puntos" : d === 1 && k.unidad === "alertas" ? "alerta" : k.unidad;
  const verbo = k.meta.op === ">=" ? (d === 1 ? "Falta" : "Faltan") : d === 1 ? "Sobra" : "Sobran";
  return `${verbo} ${numero(d, d % 1 === 0 ? 0 : 1)} ${u} para la meta propuesta`;
}

export const fechaHora = (ms) =>
  ms ? new Date(ms).toLocaleString("es-AR", { day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit", hour12: false }) : "—";

export const diaCorto = (clave) => `${clave.slice(8, 10)}/${clave.slice(5, 7)}`;

export function antiguedad(horas) {
  if (horas === null || horas === undefined) return "—";
  return horas < 48 ? `${numero(horas)} h` : `${numero(horas / 24, 1)} días`;
}

/** Meta abreviada para tarjetas: «≥ 95 %». */
export const metaCorta = (k) => (k.meta ? `Meta ${k.meta.op === ">=" ? "≥" : "≤"} ${numero(k.meta.valor)}${k.unidad === "%" ? " %" : ` ${k.unidad}`}` : "Sin meta");
