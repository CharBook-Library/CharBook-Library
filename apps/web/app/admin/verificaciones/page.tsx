"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { BadgeCheck, CircleSlash, Clock, IdCard, Loader2, RefreshCw, XCircle } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  monetizationApi,
  type AdminIdentityVerification,
  type IdentityProviderUsage,
  type IdentityStatusValue,
} from "@/lib/api-monetization";
import { cn } from "@/lib/utils";

type ApiError = { response?: { status?: number } };
type Tab = IdentityStatusValue | "all";

const TABS: Array<{ value: Tab; label: string }> = [
  { value: "all", label: "Todas" },
  { value: "pending", label: "En curso" },
  { value: "approved", label: "Aprobadas" },
  { value: "rejected", label: "Rechazadas" },
  { value: "expired", label: "Vencidas" },
];

const STATUS_STYLE: Record<IdentityStatusValue, { label: string; className: string }> = {
  none: { label: "Sin enviar", className: "bg-muted text-muted-foreground" },
  pending: { label: "En curso", className: "bg-sky-500/15 text-sky-700 dark:text-sky-300" },
  approved: { label: "Aprobada", className: "bg-emerald-500/15 text-emerald-700 dark:text-emerald-300" },
  rejected: { label: "Rechazada", className: "bg-rose-500/15 text-rose-700 dark:text-rose-300" },
  expired: { label: "Vencida", className: "bg-muted text-muted-foreground" },
};

const DOCUMENT_LABEL: Record<string, string> = {
  id_card: "Identificación oficial",
  driving_license: "Licencia de conducir",
  passport: "Pasaporte",
  ine: "INE",
};

export default function AdminIdentityVerificationsPage() {
  const [tab, setTab] = useState<Tab>("all");
  const [rows, setRows] = useState<AdminIdentityVerification[]>([]);
  const [providers, setProviders] = useState<IdentityProviderUsage[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [forbidden, setForbidden] = useState(false);
  const currentTab = useRef<Tab>("all");

  const load = useCallback(async (status: Tab, nextPage = 1) => {
    currentTab.current = status;
    setLoading(true);
    try {
      const response = await monetizationApi.admin.identityVerifications(status, nextPage);
      if (currentTab.current !== status) return;
      setRows((current) => (nextPage === 1 ? response.data : [...current, ...response.data]));
      setProviders(response.providers ?? []);
      setTotal(response.total);
      setPage(response.current_page);
      setLastPage(response.last_page);
      setForbidden(false);
    } catch (error: unknown) {
      if (currentTab.current !== status) return;
      if (nextPage === 1) setRows([]);
      setForbidden((error as ApiError)?.response?.status === 403);
    } finally {
      if (currentTab.current === status) setLoading(false);
    }
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => void load(tab), 0);
    return () => window.clearTimeout(timer);
  }, [load, tab]);

  const firstAvailable = providers.find((provider) => provider.available)?.name;

  return (
    <div className="space-y-6 px-4 py-8 sm:px-6 lg:px-8">
      <header className="max-w-3xl">
        <h1 className="flex items-center gap-2 font-serif text-3xl font-bold tracking-tight">
          <IdCard className="h-7 w-7 text-primary" /> Verificación de identidad
        </h1>
        <p className="mt-2 text-sm text-muted-foreground">
          Didit y Shufti revisan solos la identificación, la selfie en vivo y la edad de cada creador antes de su primer
          retiro. Nadie de CharBook ve ni guarda las fotos; aquí solo queda el resultado.
        </p>
      </header>

      {forbidden ? (
        <p className="rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-700 dark:text-amber-400">
          Solo un super admin puede ver las verificaciones de identidad.
        </p>
      ) : (
        <>
          <section className="grid gap-3 sm:grid-cols-2" aria-label="Verificaciones gratis de este mes">
            {providers.map((provider) => (
              <ProviderCard key={provider.name} provider={provider} primary={provider.name === firstAvailable} />
            ))}
            {!loading && providers.length > 0 && !firstAvailable && (
              <p className="rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-700 dark:text-amber-400 sm:col-span-2">
                Ahora mismo ningún creador puede verificarse: no hay proveedor con verificaciones disponibles este mes.
              </p>
            )}
          </section>

          <div className="flex flex-wrap items-center gap-2">
            {TABS.map((item) => (
              <Button
                key={item.value}
                size="sm"
                variant={tab === item.value ? "default" : "outline"}
                onClick={() => setTab(item.value)}
              >
                {item.label}
              </Button>
            ))}
            <Button size="sm" variant="ghost" onClick={() => void load(tab)} disabled={loading}>
              <RefreshCw className={cn("mr-1.5 h-3.5 w-3.5", loading && "animate-spin")} /> Actualizar
            </Button>
            <span className="ml-auto text-xs text-muted-foreground">{total} en total</span>
          </div>

          <div className="overflow-hidden rounded-lg border border-border/60 bg-card">
            {loading && rows.length === 0 ? (
              <p className="flex items-center gap-2 px-4 py-6 text-sm text-muted-foreground">
                <Loader2 className="h-4 w-4 animate-spin" /> Cargando…
              </p>
            ) : rows.length === 0 ? (
              <p className="px-4 py-6 text-sm text-muted-foreground">No hay verificaciones en esta lista.</p>
            ) : (
              <>
                <ul>
                  {rows.map((row) => (
                    <VerificationRow key={row.id} row={row} />
                  ))}
                </ul>
                {page < lastPage && (
                  <div className="flex justify-center px-4 py-3">
                    <Button size="sm" variant="outline" onClick={() => void load(tab, page + 1)} disabled={loading}>
                      {loading ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : null}
                      Ver más
                    </Button>
                  </div>
                )}
              </>
            )}
          </div>
        </>
      )}
    </div>
  );
}

function ProviderCard({ provider, primary }: { provider: IdentityProviderUsage; primary: boolean }) {
  const percent = provider.cap > 0 ? Math.min(100, Math.round((provider.used / provider.cap) * 100)) : 100;
  const state = !provider.configured
    ? { label: "Sin configurar", icon: CircleSlash, tone: "text-muted-foreground" }
    : provider.available
      ? { label: primary ? "Activo · se usa primero" : "Activo · de respaldo", icon: BadgeCheck, tone: "text-emerald-600 dark:text-emerald-400" }
      : { label: "Sin verificaciones este mes", icon: XCircle, tone: "text-amber-600 dark:text-amber-400" };
  const Icon = state.icon;

  return (
    <div className="rounded-lg border border-border/60 bg-card p-4">
      <div className="flex items-center justify-between gap-3">
        <p className="text-sm font-semibold">{provider.label}</p>
        <span className={cn("flex items-center gap-1 text-xs font-medium", state.tone)}>
          <Icon className="h-3.5 w-3.5" aria-hidden /> {state.label}
        </span>
      </div>
      {provider.configured ? (
        <>
          <p className="mt-3 text-2xl font-bold tabular-nums">
            {provider.used.toLocaleString("es-MX")}
            <span className="text-sm font-normal text-muted-foreground"> / {provider.cap.toLocaleString("es-MX")} este mes</span>
          </p>
          <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-muted" aria-hidden>
            <div
              className={cn("h-full rounded-full", percent >= 100 ? "bg-amber-500" : "bg-emerald-500")}
              style={{ width: `${percent}%` }}
            />
          </div>
          <p className="mt-2 text-xs text-muted-foreground">Se reinicia el día 1 de cada mes.</p>
        </>
      ) : (
        <p className="mt-3 text-xs leading-relaxed text-muted-foreground">
          Agrega sus claves en el servidor para activarlo. Mientras tanto se usa el otro proveedor.
        </p>
      )}
    </div>
  );
}

function VerificationRow({ row }: { row: AdminIdentityVerification }) {
  const status = STATUS_STYLE[row.status] ?? STATUS_STYLE.none;
  const document = row.document_type ? DOCUMENT_LABEL[row.document_type] ?? row.document_type : null;
  const details = [
    row.provider ? (row.provider === "didit" ? "Didit" : row.provider === "shufti" ? "Shufti" : row.provider) : null,
    document,
    row.document_country,
    row.document_last4 ? `termina en ${row.document_last4}` : null,
    row.over_18 === true ? "mayor de edad" : row.over_18 === false ? "menor de edad" : null,
  ].filter(Boolean);
  const when = row.decided_at ?? row.submitted_at;

  return (
    <li className="flex flex-col gap-2 border-b border-border/40 px-4 py-3 last:border-0 sm:flex-row sm:items-start sm:justify-between">
      <div className="min-w-0">
        <p className="truncate text-sm font-medium">
          {row.user?.name ?? `Usuario #${row.id}`}
          {row.legal_name && row.legal_name !== row.user?.name && (
            <span className="font-normal text-muted-foreground"> · {row.legal_name}</span>
          )}
        </p>
        <p className="truncate text-xs text-muted-foreground">{row.user?.email}</p>
        {details.length > 0 && <p className="mt-1 text-xs text-muted-foreground">{details.join(" · ")}</p>}
        {row.status === "rejected" && row.rejection_reason && (
          <p className="mt-1 text-xs text-rose-700 dark:text-rose-300">{row.rejection_reason}</p>
        )}
      </div>
      <div className="flex shrink-0 items-center gap-3 sm:flex-col sm:items-end sm:gap-1">
        <span className={cn("rounded-full px-2 py-0.5 text-xs font-medium", status.className)}>{status.label}</span>
        {when && (
          <span className="flex items-center gap-1 text-xs text-muted-foreground">
            <Clock className="h-3 w-3" aria-hidden /> {new Date(when).toLocaleString("es-MX", { dateStyle: "medium", timeStyle: "short" })}
          </span>
        )}
      </div>
    </li>
  );
}
