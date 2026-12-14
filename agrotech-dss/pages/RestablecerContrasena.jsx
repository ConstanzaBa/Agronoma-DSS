import { useEffect, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { AlertCircle, CheckCircle2, KeyRound, Loader2, Lock } from "lucide-react";
import AuthLayout, { primaryBtn } from "../components/auth/AuthLayout.jsx";
import { Field, PasswordField, PasswordStrength } from "../components/auth/Field.jsx";
import { restablecerContrasena } from "../api/auth.js";
import { signOut } from "../auth.js";

const linkCls = "font-bold text-canopy-600 underline-offset-4 hover:underline dark:text-gold-400";

/**
 * Paso 2 de la recuperación: código (o enlace ?token=...) + contraseña nueva.
 * - El token del enlace se pasa a memoria y se borra de la URL para que no quede en el historial.
 * - Auth cierra todas las sesiones de la persona al restablecer: también se limpia la sesión local.
 * - Un token inválido o vencido responde 422 con detalles.token.
 */
export default function RestablecerContrasena({ dark, onToggle }) {
  const [params, setParams] = useSearchParams();
  const [form, setForm] = useState({ token: "", password: "", confirm: "" });
  const [fromLink, setFromLink] = useState(false);
  const [errors, setErrors] = useState({});
  const [loading, setLoading] = useState(false);
  const [done, setDone] = useState(false);

  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }));

  useEffect(() => {
    const t = params.get("token");
    if (!t) return;
    setForm((f) => ({ ...f, token: t }));
    setFromLink(true);
    setParams({}, { replace: true });
  }, [params, setParams]);

  const validate = () => {
    const e = {};
    if (form.token.trim().length < 20) e.token = "Ingresá el código completo que recibiste por correo.";
    if (form.password.length < 8) e.password = "Mínimo 8 caracteres.";
    else if (!/\d/.test(form.password) || !/[A-Za-z]/.test(form.password)) e.password = "Combiná letras y números.";
    if (form.confirm !== form.password) e.confirm = "Las contraseñas no coinciden.";
    return e;
  };

  const onSubmit = async (ev) => {
    ev.preventDefault();
    const e = validate();
    setErrors(e);
    if (Object.keys(e).length) return;

    setLoading(true);
    try {
      await restablecerContrasena(form.token.trim(), form.password);
      signOut(); // el servidor ya cerró todas las sesiones: se descarta la local
      setDone(true);
    } catch (err) {
      const f = err.fields ?? {};
      const next = {};
      if (f.token) {
        next.token = "El código es inválido o ya venció. Pedí uno nuevo.";
        next.tokenExpired = true;
      }
      if (f.contrasena) next.password = f.contrasena;
      if (!Object.keys(next).length) next.form = err.message || "No se pudo restablecer la contraseña.";
      setErrors(next);
      setLoading(false);
    }
  };

  if (done) {
    return (
      <AuthLayout
        dark={dark}
        onToggle={onToggle}
        title="Contraseña actualizada"
        subtitle="Ya podés iniciar sesión con tu contraseña nueva."
        footer={null}
      >
        <div
          role="status"
          className="mb-6 flex items-start gap-2.5 rounded-md border border-lime-500/40 bg-lime-500/10 p-3.5 font-mono text-xs text-canopy-800 dark:text-canopy-100"
        >
          <CheckCircle2 size={16} className="mt-0.5 shrink-0 text-lime-600 dark:text-lime-400" />
          <p>Por seguridad, cerramos las sesiones que tenías abiertas en otros dispositivos.</p>
        </div>
        <Link to="/login" replace className={primaryBtn}>
          Ir a iniciar sesión
        </Link>
      </AuthLayout>
    );
  }

  return (
    <AuthLayout
      dark={dark}
      onToggle={onToggle}
      title="Nueva contraseña"
      subtitle={
        fromLink
          ? "Elegí una contraseña nueva para tu cuenta."
          : "Pegá el código que recibiste por correo y elegí una contraseña nueva."
      }
      footer={
        <>
          ¿Sin código o vencido?{" "}
          <Link to="/recuperar-contrasena" className={linkCls}>
            Pedir uno nuevo
          </Link>
        </>
      }
    >
      <form onSubmit={onSubmit} noValidate className="space-y-5">
        {errors.form && (
          <div
            role="alert"
            className="flex items-center gap-2.5 rounded-md border border-red-500/40 bg-red-500/10 p-3.5 font-mono text-xs text-red-600 dark:text-red-400"
          >
            <AlertCircle size={16} className="shrink-0" /> {errors.form}
          </div>
        )}
        {fromLink && errors.token && (
          <div
            role="alert"
            className="flex items-center gap-2.5 rounded-md border border-red-500/40 bg-red-500/10 p-3.5 font-mono text-xs text-red-600 dark:text-red-400"
          >
            <AlertCircle size={16} className="shrink-0" /> {errors.token}{" "}
            <Link to="/recuperar-contrasena" className="underline">
              Pedir uno nuevo
            </Link>
          </div>
        )}

        {!fromLink && (
          <Field
            id="token"
            label="Código de recuperación"
            autoComplete="one-time-code"
            spellCheck={false}
            icon={KeyRound}
            placeholder="Pegá el código del correo"
            value={form.token}
            onChange={set("token")}
            error={errors.token}
          />
        )}

        <div>
          <PasswordField
            id="password"
            label="Contraseña nueva"
            autoComplete="new-password"
            icon={Lock}
            placeholder="Mínimo 8 caracteres"
            value={form.password}
            onChange={set("password")}
            error={errors.password}
          />
          <PasswordStrength value={form.password} />
        </div>
        <PasswordField
          id="confirm"
          label="Confirmar contraseña nueva"
          autoComplete="new-password"
          icon={Lock}
          value={form.confirm}
          onChange={set("confirm")}
          error={errors.confirm}
        />

        <button type="submit" disabled={loading} className={primaryBtn}>
          {loading ? (
            <>
              <Loader2 size={16} className="animate-spin" /> Guardando...
            </>
          ) : (
            "Restablecer contraseña"
          )}
        </button>
      </form>
    </AuthLayout>
  );
}
