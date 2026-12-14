import { Check, Zap } from "lucide-react";
import { Link } from "react-router-dom";

/**
 * Todos los planes incluyen todas las funciones: lo único que los distingue es la capacidad.
 * Los límites salen de Campo (config/planes.php): estancias, lotes, sensores y empleados.
 * `null` = sin límite. Si cambia el backend, actualizar acá.
 */
const LIMITS = [
  { key: "estancias", label: "Estancias" },
  { key: "lotes", label: "Lotes" },
  { key: "sensores", label: "Sensores" },
  { key: "empleados", label: "Empleados" },
];

const plans = [
  {
    id: "core",
    name: "Core Data",
    tier: "Tier 01",
    price: "240",
    cta: "Init(Core)",
    limits: { estancias: 1, lotes: 5, sensores: 10, empleados: 2 },
  },
  {
    id: "pro",
    name: "IoT & Analytics",
    tier: "Tier 02 Pro",
    price: "580",
    cta: "Init(Pro)",
    featured: true,
    limits: { estancias: 5, lotes: 50, sensores: 100, empleados: 10 },
  },
  {
    id: "enterprise",
    name: "Enterprise Cluster",
    tier: "Tier 03",
    price: "1,250",
    cta: "Contact(Sales)",
    limits: { estancias: null, lotes: null, sensores: null, empleados: null },
  },
];

// Incluido en todos los planes (sin diferencias entre ellos).
const included = [
  "Telemetría de sensores por API",
  "Alertas en tiempo real con reglas explicables",
  "Gestión de estancias, lotes y cultivos",
  "Silos: temperatura, humedad y stock",
  "Mercado: cotizaciones e índice de venta",
  "Clima por estancia",
  "Roles de administrador y empleado",
];

function Plan({ p }) {
  return (
    <div
      className={[
        "relative flex flex-col rounded-2xl p-8 transition",
        p.featured
          ? "bg-canopy-800 text-white shadow-soft ring-1 ring-gold-400/60 lg:-my-3 dark:bg-canopy-900 dark:shadow-glow"
          : "bg-canopy-700/95 text-white dark:border dark:border-gold-400/10 dark:bg-canopy-900/60",
      ].join(" ")}
    >
      {p.featured && (
        <span className="absolute -top-3 right-8 rounded bg-gold-400 px-3 py-1 font-mono text-[10px] font-bold uppercase tracking-widest text-canopy-900">
          Recomendado
        </span>
      )}

      <div className="flex items-center justify-between font-mono text-xs uppercase tracking-widest">
        <span
          className={`flex items-center gap-1.5 ${p.featured ? "text-gold-400" : "text-canopy-100"}`}
        >
          {p.featured && <Zap size={13} />}
          {p.name}
        </span>
        <span
          className={`rounded px-2 py-0.5 text-[10px] ${
            p.featured
              ? "bg-gold-400 font-bold text-canopy-900"
              : "bg-canopy-950/70 text-lime-400"
          }`}
        >
          {p.tier}
        </span>
      </div>

      <p className="mt-6 flex items-baseline gap-1">
        <span
          className={`font-display text-5xl font-bold ${p.featured ? "text-gold-400" : "text-white"}`}
        >
          ${p.price}
        </span>
        <span className="font-mono text-sm text-canopy-300">/mes</span>
      </p>
      <p className="mt-1 font-mono text-xs text-canopy-300">
        Facturación anual
      </p>

      <hr className="my-6 border-white/10" />

      <p className="font-mono text-[10px] uppercase tracking-widest text-canopy-300">
        Capacidad incluida
      </p>
      <dl className="mt-3 grid flex-1 grid-cols-2 gap-3">
        {LIMITS.map(({ key, label }) => {
          const value = p.limits[key];
          return (
            <div
              key={key}
              className="rounded-lg bg-canopy-950/40 px-3 py-3.5 text-center"
            >
              <dt className="sr-only">{label}</dt>
              <dd
                className={`font-display text-3xl font-bold leading-none ${
                  p.featured ? "text-gold-400" : "text-white"
                }`}
                aria-label={value === null ? "Sin límite" : undefined}
              >
                {value === null ? "∞" : value}
              </dd>
              <p
                aria-hidden="true"
                className="mt-1.5 font-mono text-[11px] uppercase tracking-wider text-canopy-300"
              >
                {label}
              </p>
            </div>
          );
        })}
      </dl>

      <Link
        to={`/contratacion?plan=${p.id}`}
        className={[
          "mt-8 block w-full rounded-md border py-3 text-center font-mono text-sm font-medium transition",
          p.featured
            ? "border-gold-400/70 bg-canopy-950 text-gold-400 hover:bg-canopy-950/70"
            : "border-white/25 text-white hover:bg-white/10",
        ].join(" ")}
      >
        {p.cta}
      </Link>
    </div>
  );
}

export default function Pricing() {
  return (
    <section
      id="precios"
      className="relative overflow-hidden bg-canopy-50 dark:bg-canopy-950"
    >
      <div className="mx-auto max-w-7xl px-5 py-20 lg:px-8 lg:py-28">
        <div className="text-center">
          <p className="section-label">// Planes y capacidad</p>
          <h2 className="display-title mt-3 text-4xl text-canopy-800 sm:text-5xl dark:text-white">
            Planes de despliegue
          </h2>
          <p className="mt-3 font-mono text-sm text-canopy-600/70 dark:text-canopy-300">
            Todos los planes incluyen todas las funciones. Lo único que cambia
            es la capacidad.
          </p>
        </div>

        <div className="mx-auto mt-16 grid max-w-6xl items-start gap-6 lg:grid-cols-3">
          {plans.map((p) => (
            <Plan key={p.id} p={p} />
          ))}
        </div>

        <div className="mx-auto mt-14 max-w-6xl rounded-2xl border border-canopy-700/15 bg-white/60 p-8 dark:border-gold-400/10 dark:bg-canopy-900/40">
          <p className="font-mono text-xs font-bold uppercase tracking-widest text-canopy-800 dark:text-gold-400">
            Incluido en todos los planes
          </p>
          <ul className="mt-5 grid gap-x-8 gap-y-3.5 sm:grid-cols-2 lg:grid-cols-3">
            {included.map((f) => (
              <li
                key={f}
                className="flex items-center gap-3 font-mono text-sm text-canopy-800 dark:text-canopy-100"
              >
                <Check
                  size={15}
                  className="shrink-0 text-lime-600 dark:text-lime-400"
                />
                {f}
              </li>
            ))}
          </ul>
        </div>
      </div>
    </section>
  );
}
