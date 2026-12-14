import { useState } from "react";
import { Link } from "react-router-dom";
import { AlertCircle, CheckCircle2, Loader2, Mail } from "lucide-react";
import AuthLayout, { primaryBtn } from "../components/auth/AuthLayout.jsx";
import { Field } from "../components/auth/Field.jsx";
import { recuperarContrasena } from "../api/auth.js";

const emailRe = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
// Debe coincidir con RECUPERACION_VIGENCIA_MINUTOS de Auth (por defecto 60).
const VIGENCIA_MIN = 60;

const linkCls = "font-bold text-canopy-600 underline-offset-4 hover:underline dark:text-gold-400";

/**
 * Paso 1 de la recuperación: se pide el correo. Auth responde siempre 202 con el mismo mensaje exista o no la
 * cuenta, así que la pantalla nunca confirma si el correo está registrado. Límite: 3 pedidos por correo cada 15 min.
 */
export default function RecuperarContrasena({ dark, onToggle }) {
  const [email, setEmail] = useState("");
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);
  const [sentTo, setSentTo] = useState("");

  const onSubmit = async (ev) => {
    ev.preventDefault();
    const correo = email.trim();
    if (!emailRe.test(correo)) {
      setError("Ingresá un correo válido.");
      return;
    }
    setError("");
    setLoading(true);
    try {
      await recuperarContrasena(correo);
      setSentTo(correo);
    } catch (err) {
      setError(err.fields?.correo || err.message || "No se pudo procesar la solicitud.");
    } finally {
      setLoading(false);
    }
  };

  if (sentTo) {
    return (
      <AuthLayout
        dark={dark}
        onToggle={onToggle}
        title="Revisá tu correo"
        subtitle="Te enviamos las instrucciones para restablecer tu contraseña."
        footer={
          <Link to="/login" className={linkCls}>
            Volver a iniciar sesión
          </Link>
        }
      >
        <div
          role="status"
          className="flex items-start gap-2.5 rounded-md border border-lime-500/40 bg-lime-500/10 p-3.5 font-mono text-xs text-canopy-800 dark:text-canopy-100"
        >
          <CheckCircle2 size={16} className="mt-0.5 shrink-0 text-lime-600 dark:text-lime-400" />
          <p>
            Si <strong>{sentTo}</strong> está registrado, vas a recibir un correo con un código y un enlace para elegir una
            contraseña nueva. Vence en {VIGENCIA_MIN} minutos y se usa una sola vez. Revisá también la carpeta de spam.
          </p>
        </div>

        <div className="mt-6 space-y-3">
          <Link to="/restablecer-contrasena" className={primaryBtn}>
            Ya tengo el código
          </Link>
          <button
            type="button"
            onClick={() => setSentTo("")}
            className="w-full py-2 text-center font-mono text-xs text-canopy-700 underline-offset-4 hover:underline dark:text-canopy-200"
          >
            Usar otro correo o reenviar
          </button>
        </div>
      </AuthLayout>
    );
  }

  return (
    <AuthLayout
      dark={dark}
      onToggle={onToggle}
      title="Recuperar contraseña"
      subtitle="Ingresá el correo de tu cuenta y te enviamos las instrucciones para elegir una contraseña nueva."
      footer={
        <>
          ¿Te acordaste?{" "}
          <Link to="/login" className={linkCls}>
            Iniciar sesión
          </Link>
        </>
      }
    >
      <form onSubmit={onSubmit} noValidate className="space-y-5">
        {error && (
          <div
            role="alert"
            className="flex items-center gap-2.5 rounded-md border border-red-500/40 bg-red-500/10 p-3.5 font-mono text-xs text-red-600 dark:text-red-400"
          >
            <AlertCircle size={16} className="shrink-0" /> {error}
          </div>
        )}

        <Field
          id="email"
          label="Correo electrónico"
          type="email"
          autoComplete="email"
          placeholder="agronomo@campo.com"
          icon={Mail}
          value={email}
          onChange={(e) => setEmail(e.target.value)}
        />

        <button type="submit" disabled={loading} className={primaryBtn}>
          {loading ? (
            <>
              <Loader2 size={16} className="animate-spin" /> Enviando...
            </>
          ) : (
            "Enviar instrucciones"
          )}
        </button>
      </form>
    </AuthLayout>
  );
}
