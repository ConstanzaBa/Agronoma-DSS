import { useEffect, useState } from "react";
import { AlertCircle, BadgeCheck, CalendarClock, CheckCircle2, KeyRound, Loader2, LogOut, Mail, ShieldCheck, UserRound } from "lucide-react";
import { cambiarContrasena, getPerfil, updatePerfil } from "../../api/auth.js";
import { ROLE_LABELS, getSession, getUser, setUser } from "../../auth.js";
import { Field, PasswordField, PasswordStrength } from "../auth/Field.jsx";
import { Card, monoLabel } from "./ui.jsx";

const fmtLong = (v) => {
  const t = Date.parse(v);
  return Number.isFinite(t) ? new Date(t).toLocaleDateString("es-AR", { day: "numeric", month: "long", year: "numeric" }) : "—";
};
const fmtDateTime = (v) => {
  const t = Date.parse(v);
  return Number.isFinite(t) ? new Date(t).toLocaleString("es-AR", { dateStyle: "medium", timeStyle: "short" }) : "—";
};

const primaryBtn =
  "inline-flex items-center justify-center gap-2 rounded-lg bg-orange-500 px-5 py-3 font-mono text-xs font-bold uppercase tracking-widest text-white shadow-md transition hover:bg-orange-600 disabled:opacity-60";

function SectionTitle({ icon: Icon, title, sub }) {
  return (
    <div className="flex items-start gap-3">
      <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl border border-canopy-200 bg-canopy-50 text-canopy-700 dark:border-white/10 dark:bg-white/5 dark:text-gold-300">
        <Icon size={18} />
      </span>
      <div>
        <h3 className="text-base font-bold text-canopy-900 dark:text-white">{title}</h3>
        {sub && <p className="mt-0.5 text-sm text-canopy-600 dark:text-canopy-300">{sub}</p>}
      </div>
    </div>
  );
}

const Banner = ({ tone = "error", children }) => (
  <div
    role={tone === "error" ? "alert" : "status"}
    className={`mt-5 flex items-start gap-2.5 rounded-md border p-3.5 text-sm ${
      tone === "error"
        ? "border-red-500/40 bg-red-500/10 text-red-600 dark:text-red-400"
        : "border-green-500/40 bg-green-500/10 text-green-700 dark:text-green-300"
    }`}
  >
    {tone === "error" ? <AlertCircle size={16} className="mt-0.5 shrink-0" /> : <CheckCircle2 size={16} className="mt-0.5 shrink-0" />}
    <span>{children}</span>
  </div>
);

/** Pestaña "Mi perfil" (todos los roles): GET/PUT /v1/auth/perfil y POST /v1/auth/cambiar-contrasena. */
export default function ProfileView({ onLogout }) {
  const user = getUser();
  const [form, setForm] = useState({ nombre: "", apellido: "", telefono: "", profesion: "" });
  const [meta, setMeta] = useState({
    correo: user?.correo ?? "",
    rol: user?.rol ?? "",
    activo: user?.activo ?? true,
    creado_en: user?.creado_en ?? null,
    actualizado_en: user?.actualizado_en ?? null,
  });
  const [state, setState] = useState("loading"); // loading | ready | error
  const [errors, setErrors] = useState({});
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);

  const [pw, setPw] = useState({ actual: "", nueva: "", confirmar: "" });
  const [pwErrors, setPwErrors] = useState({});
  const [pwSaving, setPwSaving] = useState(false);
  const [pwDone, setPwDone] = useState(false);

  // El plan pertenece a la cuenta: solo se muestra si el backend lo informa en el usuario (sin inventar límites).
  const rawPlan = user?.cuenta?.plan ?? user?.plan;
  const planName = typeof rawPlan === "string" ? rawPlan : (rawPlan?.nombre ?? rawPlan?.codigo ?? null);
  const session = getSession();

  useEffect(() => {
    const ctrl = new AbortController();
    getPerfil(ctrl.signal)
      .then((p) => {
        const d = p?.data ?? p ?? {};
        setForm({ nombre: d.nombre ?? "", apellido: d.apellido ?? "", telefono: d.telefono ?? "", profesion: d.profesion ?? "" });
        setMeta((m) => ({
          correo: d.correo ?? m.correo,
          rol: d.rol ?? m.rol,
          activo: d.activo ?? m.activo,
          creado_en: d.creado_en ?? m.creado_en,
          actualizado_en: d.actualizado_en ?? m.actualizado_en,
        }));
        setState("ready");
      })
      .catch((err) => {
        if (err.name === "AbortError") return;
        setErrors({ form: err.message || "No se pudo cargar el perfil." });
        setState("error");
      });
    return () => ctrl.abort();
  }, []);

  const set = (k) => (e) => {
    setSaved(false);
    setForm((f) => ({ ...f, [k]: e.target.value }));
  };

  const onSubmit = async (ev) => {
    ev.preventDefault();
    const e = {};
    if (!form.nombre.trim()) e.nombre = "Requerido.";
    if (!form.apellido.trim()) e.apellido = "Requerido.";
    setErrors(e);
    if (Object.keys(e).length) return;
    setSaving(true);
    setSaved(false);
    try {
      const r = await updatePerfil({ nombre: form.nombre.trim(), apellido: form.apellido.trim(), telefono: form.telefono.trim(), profesion: form.profesion.trim() });
      const d = r?.data ?? r;
      setUser({ ...(getUser() ?? {}), ...(d && typeof d === "object" && d.id != null ? d : form) });
      if (d?.actualizado_en) setMeta((m) => ({ ...m, actualizado_en: d.actualizado_en }));
      setSaved(true);
    } catch (err) {
      const next = { ...(err.fields ?? {}) };
      if (!Object.keys(next).length) next.form = err.message || "No se pudo guardar el perfil.";
      setErrors(next);
    } finally {
      setSaving(false);
    }
  };

  const setPwField = (k) => (e) => {
    setPwDone(false);
    setPw((p) => ({ ...p, [k]: e.target.value }));
  };

  const onChangePassword = async (ev) => {
    ev.preventDefault();
    const e = {};
    if (!pw.actual) e.actual = "Ingresá tu contraseña actual.";
    if (pw.nueva.length < 8) e.nueva = "Mínimo 8 caracteres.";
    else if (pw.nueva.length > 100) e.nueva = "Máximo 100 caracteres.";
    else if (pw.nueva === pw.actual) e.nueva = "La nueva contraseña debe ser distinta de la actual.";
    if (pw.confirmar !== pw.nueva) e.confirmar = "Las contraseñas no coinciden.";
    setPwErrors(e);
    if (Object.keys(e).length) return;
    setPwSaving(true);
    setPwDone(false);
    try {
      await cambiarContrasena({ contrasena_actual: pw.actual, contrasena: pw.nueva });
      setPw({ actual: "", nueva: "", confirmar: "" });
      setPwDone(true);
    } catch (err) {
      const f = err.fields ?? {};
      const next = {};
      if (f.contrasena_actual) next.actual = f.contrasena_actual;
      if (f.contrasena) next.nueva = f.contrasena;
      if (!Object.keys(next).length) next.form = err.message || "No se pudo cambiar la contraseña.";
      setPwErrors(next);
    } finally {
      setPwSaving(false);
    }
  };

  const fullName = [form.nombre, form.apellido].filter(Boolean).join(" ") || [user?.nombre, user?.apellido].filter(Boolean).join(" ") || meta.correo;
  const initials = (fullName.match(/\p{L}/gu) ?? []).slice(0, 1).join("") + ((form.apellido || user?.apellido || "").match(/\p{L}/u)?.[0] ?? "");

  return (
    <div className="mx-auto max-w-5xl space-y-5">
      <div>
        <h2 className="text-2xl font-bold text-canopy-900 dark:text-white">Mi perfil</h2>
        <p className="mt-1 font-mono text-sm text-canopy-600 dark:text-canopy-300">Tus datos personales, seguridad y sesión.</p>
      </div>

      {/* Identidad y datos de la cuenta */}
      <Card gradient className="p-5 sm:p-6">
        <div className="flex flex-wrap items-center gap-5">
          <span className="grid h-16 w-16 shrink-0 place-items-center rounded-2xl bg-gradient-to-br from-green-600 to-emerald-500 text-2xl font-bold uppercase text-white shadow-md dark:from-canopy-600 dark:to-canopy-400">
            {initials || <UserRound size={28} />}
          </span>
          <div className="min-w-0 flex-1">
            <h3 className="truncate text-xl font-bold text-canopy-900 dark:text-white">{fullName}</h3>
            <p className="mt-0.5 flex items-center gap-1.5 truncate text-sm text-canopy-600 dark:text-canopy-300">
              <Mail size={14} className="shrink-0" /> {meta.correo || "—"}
            </p>
            <div className="mt-2.5 flex flex-wrap gap-2">
              <span className="inline-flex items-center gap-1.5 rounded-full border border-canopy-300 bg-white/70 px-2.5 py-1 font-mono text-[11px] font-semibold uppercase tracking-wider text-canopy-800 dark:border-gold-400/30 dark:bg-white/5 dark:text-gold-300">
                <ShieldCheck size={12} /> {ROLE_LABELS[meta.rol] ?? meta.rol ?? "—"}
              </span>
              {planName && (
                <span className="rounded-full border border-canopy-300 bg-white/70 px-2.5 py-1 font-mono text-[11px] font-semibold uppercase tracking-wider text-canopy-800 dark:border-white/15 dark:bg-white/5 dark:text-canopy-100">
                  Plan {planName}
                </span>
              )}
              <span
                className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 font-mono text-[11px] font-semibold uppercase tracking-wider ${
                  meta.activo === false
                    ? "border-red-300 bg-red-50 text-red-700 dark:border-red-500/40 dark:bg-red-500/10 dark:text-red-300"
                    : "border-green-300 bg-green-50 text-green-700 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-300"
                }`}
              >
                <BadgeCheck size={12} /> {meta.activo === false ? "Inactivo" : "Activo"}
              </span>
            </div>
          </div>
          <dl className="grid w-full grid-cols-2 gap-x-6 gap-y-3 border-t border-canopy-200 pt-4 text-sm dark:border-white/10 sm:w-auto sm:border-l sm:border-t-0 sm:pl-6 sm:pt-0">
            <div>
              <dt className={monoLabel}>Miembro desde</dt>
              <dd className="mt-0.5 font-semibold text-canopy-900 dark:text-white">{fmtLong(meta.creado_en)}</dd>
            </div>
            <div>
              <dt className={monoLabel}>Perfil actualizado</dt>
              <dd className="mt-0.5 font-semibold text-canopy-900 dark:text-white">{fmtLong(meta.actualizado_en)}</dd>
            </div>
          </dl>
        </div>
      </Card>

      <div className="grid items-start gap-5 lg:grid-cols-2">
        {/* Datos personales */}
        <Card className="p-5 sm:p-6">
          <SectionTitle icon={UserRound} title="Datos personales" sub="El correo y el rol no se modifican desde acá." />

          {state === "loading" && (
            <p className="mt-5 flex items-center gap-2 text-sm text-canopy-600 dark:text-canopy-300">
              <Loader2 size={15} className="animate-spin" /> Cargando perfil...
            </p>
          )}
          {errors.form && <Banner>{errors.form}</Banner>}

          {state === "ready" && (
            <form onSubmit={onSubmit} noValidate className="mt-5 space-y-5">
              <Field id="p-correo" label="Correo electrónico" value={meta.correo} readOnly disabled className="opacity-70" autoComplete="email" />
              <div className="grid gap-5 sm:grid-cols-2">
                <Field id="p-nombre" label="Nombre" value={form.nombre} onChange={set("nombre")} error={errors.nombre} autoComplete="given-name" maxLength={80} />
                <Field id="p-apellido" label="Apellido" value={form.apellido} onChange={set("apellido")} error={errors.apellido} autoComplete="family-name" maxLength={80} />
              </div>
              <div className="grid gap-5 sm:grid-cols-2">
                <Field id="p-telefono" label="Teléfono" type="tel" value={form.telefono} onChange={set("telefono")} error={errors.telefono} autoComplete="tel" maxLength={30} placeholder="+54 9 351 000 0000" />
                <Field id="p-profesion" label="Profesión" value={form.profesion} onChange={set("profesion")} error={errors.profesion} maxLength={40} />
              </div>
              <div className="flex flex-wrap items-center gap-4">
                <button type="submit" disabled={saving} className={primaryBtn}>
                  {saving ? <><Loader2 size={15} className="animate-spin" /> Guardando...</> : "Guardar cambios"}
                </button>
                {saved && (
                  <span className="inline-flex items-center gap-1.5 font-mono text-xs text-emerald-600 dark:text-emerald-400">
                    <CheckCircle2 size={15} /> Perfil actualizado
                  </span>
                )}
              </div>
            </form>
          )}
        </Card>

        <div className="space-y-5">
          {/* Cambio de contraseña */}
          <Card className="p-5 sm:p-6">
            <SectionTitle icon={KeyRound} title="Cambiar contraseña" sub="Al cambiarla se cierran tus otras sesiones; esta se mantiene abierta." />
            {pwErrors.form && <Banner>{pwErrors.form}</Banner>}
            {pwDone && <Banner tone="ok">Contraseña actualizada. Tus otras sesiones se cerraron.</Banner>}
            <form onSubmit={onChangePassword} noValidate className="mt-5 space-y-5">
              <PasswordField id="pw-actual" label="Contraseña actual" autoComplete="current-password" value={pw.actual} onChange={setPwField("actual")} error={pwErrors.actual} maxLength={100} />
              <div>
                <PasswordField id="pw-nueva" label="Nueva contraseña" autoComplete="new-password" placeholder="Mínimo 8 caracteres" value={pw.nueva} onChange={setPwField("nueva")} error={pwErrors.nueva} maxLength={100} />
                <PasswordStrength value={pw.nueva} />
              </div>
              <PasswordField id="pw-confirmar" label="Repetir nueva contraseña" autoComplete="new-password" value={pw.confirmar} onChange={setPwField("confirmar")} error={pwErrors.confirmar} maxLength={100} />
              <button type="submit" disabled={pwSaving} className={primaryBtn}>
                {pwSaving ? <><Loader2 size={15} className="animate-spin" /> Actualizando...</> : "Actualizar contraseña"}
              </button>
            </form>
          </Card>

          {/* Sesión */}
          <Card className="p-5 sm:p-6">
            <SectionTitle icon={CalendarClock} title="Sesión" sub="Tu acceso actual a Agronoma." />
            <dl className="mt-4 space-y-2 text-sm">
              <div className="flex items-baseline justify-between gap-3">
                <dt className="text-canopy-600 dark:text-canopy-300">Vence</dt>
                <dd className="text-right font-semibold text-canopy-900 dark:text-white">{session?.expiraEn ? fmtDateTime(session.expiraEn) : "—"}</dd>
              </div>
            </dl>
            {onLogout && (
              <button
                onClick={onLogout}
                className="mt-4 inline-flex items-center gap-2 rounded-lg border border-canopy-300 px-4 py-2.5 text-sm font-semibold text-canopy-800 transition hover:bg-canopy-100 dark:border-white/15 dark:text-canopy-100 dark:hover:bg-white/5"
              >
                <LogOut size={15} /> Cerrar sesión
              </button>
            )}
          </Card>
        </div>
      </div>
    </div>
  );
}
