"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { Banknote, CircleDollarSign, Coins, IdCard, Landmark, RefreshCw, Save, Settings2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { useAuth } from "@/hooks/use-auth";
import {
  monetizationApi,
  type CoinPackage,
  type RecommendedCoinPackage,
  type TreasuryReport,
} from "@/lib/api-monetization";

type SettingMap = Record<string, unknown>;

type ApiError = { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };

interface FinanceOverview {
  totals?: {
    gross_usd?: number | string;
    platform_usd?: number | string;
    creators_usd?: number | string;
  };
  creators?: {
    payouts_paid_usd?: number | string;
    payouts_pending?: number | string;
  };
  by_category?: Array<{
    category: string;
    gross?: number | string;
    events?: number | string;
  }>;
}

interface PayoutRow {
  id: number;
  creator_id?: number;
  creator?: { name?: string | null } | null;
  amount_usd?: number | string;
  status?: string;
  failure_reason?: string | null;
  created_at?: string;
}

const SETTING_GROUPS: Array<{ title: string; keys: Array<{ key: string; label: string }> }> = [
  {
    title: "Reparto de ingresos",
    keys: [
      { key: "revenue_split", label: "Split (JSON: default + por nivel)" },
      { key: "coins.premium_usd_per_coin", label: "USD por CharCoin Premium (precio de referencia)" },
      { key: "creator.coin_to_usd", label: "USD por CharGema" },
    ],
  },
  {
    title: "Comisiones e impuestos (reparto neto)",
    keys: [
      { key: "fees.sales_vat_pct", label: "IVA de ventas (%)" },
      { key: "fees.card_pct", label: "Comisión de tarjeta + conversión de moneda (%)" },
      { key: "fees.card_fixed_mxn", label: "Cargo fijo por cobro (MXN)" },
      { key: "fees.fee_vat_pct", label: "IVA sobre las comisiones de Stripe (%)" },
      { key: "fees.billing_pct", label: "Stripe Billing en suscripciones (%)" },
    ],
  },
  {
    title: "Suscripciones",
    keys: [
      { key: "subs.premium_price_usd", label: "Precio Premium (USD/mes)" },
      { key: "subs.premium_plus_price_usd", label: "Precio Premium Plus (USD/mes)" },
      { key: "subs.premium_price_id", label: "Stripe Price ID Premium" },
      { key: "subs.premium_plus_price_id", label: "Stripe Price ID Premium Plus" },
      { key: "subs.premium_unlock_discount_pct", label: "Descuento Premium en desbloqueos (%)" },
      { key: "subs.plus_monthly_coins", label: "CharCoins Reward de regalo al mes para Plus (0 a 200)" },
    ],
  },
  {
    title: "Limites de CharCoins Reward",
    keys: [
      { key: "rewards.daily_cap", label: "Maximo diario" },
      { key: "rewards.weekly_cap", label: "Maximo semanal" },
      { key: "rewards.ad_daily_cap", label: "Max. anuncios/dia" },
      { key: "rewards.per_ad", label: "Monedas por anuncio" },
      { key: "rewards.max_pct_per_unlock", label: "% max. por desbloqueo" },
      { key: "rewards.login_daily", label: "Login diario" },
      { key: "rewards.book_complete", label: "Completar libro" },
      { key: "rewards.streak_7", label: "Bono por racha de 7 días" },
    ],
  },
  {
    title: "Lectura valida",
    keys: [
      { key: "reading.min_seconds_per_chapter", label: "Segundos minimos/capitulo" },
      { key: "reading.daily_valid_chapters", label: "Capitulos validos max./dia" },
    ],
  },
  {
    title: "Retiros",
    keys: [
      { key: "payouts.min_usd", label: "Retiro minimo (USD)" },
      { key: "payouts.fee_pct", label: "Comision de retiro (%)" },
      { key: "payouts.max_per_week", label: "Retiros max./semana" },
      { key: "payouts.hold_days", label: "Retencion (dias)" },
      { key: "payouts.currency", label: "Moneda de pago a creadores (mxn/usd)" },
      { key: "payouts.usd_exchange_rate", label: "Tipo de cambio: pesos por 1 USD (usa uno igual o menor al del día)" },
      { key: "payouts.connect_country", label: "País de las cuentas Stripe de creadores" },
      { key: "payouts.auto_enabled", label: "Cobro automático mensual (true/false)" },
      { key: "payouts.auto_day", label: "Día del mes del cobro automático (1-28)" },
    ],
  },
  {
    title: "Precios de obras",
    keys: [
      { key: "pricing.chapter_max_price", label: "Precio máximo por capítulo (CharCoins)" },
      { key: "pricing.chapter_recommended_min", label: "Capítulo: recomendado mínimo" },
      { key: "pricing.chapter_recommended_max", label: "Capítulo: recomendado máximo" },
      { key: "pricing.work_min_price", label: "Libro completo: precio mínimo" },
      { key: "pricing.work_max_price", label: "Libro completo: precio máximo" },
      { key: "pricing.work_recommended_min", label: "Libro completo: recomendado mínimo" },
      { key: "pricing.work_recommended_max", label: "Libro completo: recomendado máximo" },
    ],
  },
  {
    title: "Fondo de suscriptores y anuncios",
    keys: [
      { key: "fund.subscription_pct", label: "% de cada suscripción para pagar lecturas a creadores (máx. 90)" },
      { key: "fund.hold_days", label: "Días de espera de lo que paga el fondo (cubre reembolsos)" },
      { key: "ads.enabled", label: "Anuncios activos (true/false)" },
      { key: "ads.dev_autoconfirm", label: "Autoconfirmar anuncios (SOLO dev)" },
    ],
  },
];

function toDraftValue(value: unknown): string {
  if (value === null || value === undefined) return "";
  return typeof value === "object" ? JSON.stringify(value) : String(value);
}

function parseValue(raw: string): unknown {
  const trimmed = raw.trim();
  if (trimmed === "") return null;
  if (trimmed === "true") return true;
  if (trimmed === "false") return false;
  if (!Number.isNaN(Number(trimmed))) return Number(trimmed);
  try {
    return JSON.parse(trimmed);
  } catch {
    return trimmed;
  }
}

function formatUsd(value: number | string | undefined): string {
  return `$${Number(value ?? 0).toFixed(2)}`;
}

function validationMessage(error: ApiError, key: string): string | undefined {
  const first = error?.response?.data?.errors?.[key]?.[0];
  return first ? String(first) : undefined;
}

export default function AdminMonetizationPage() {
  const { isSuperAdmin } = useAuth();
  const [settings, setSettings] = useState<SettingMap>({});
  const [drafts, setDrafts] = useState<Record<string, string>>({});
  const [overview, setOverview] = useState<FinanceOverview | null>(null);
  const [payouts, setPayouts] = useState<PayoutRow[]>([]);
  const [packages, setPackages] = useState<CoinPackage[]>([]);
  const [recommended, setRecommended] = useState<RecommendedCoinPackage[]>([]);
  const [packagesStatus, setPackagesStatus] = useState<"loading" | "ready" | "error">("loading");
  const [packageMessage, setPackageMessage] = useState<{ tone: "success" | "error"; text: string } | null>(null);
  const [treasury, setTreasury] = useState<TreasuryReport | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [message, setMessage] = useState<{ tone: "success" | "error" | "neutral"; text: string } | null>(null);
  const [payoutMessage, setPayoutMessage] = useState<string | null>(null);
  const [loaded, setLoaded] = useState(false);

  const load = useCallback(async () => {
    const [settingsResult, overviewResult, payoutsResult, packagesResult, treasuryResult] = await Promise.allSettled([
      monetizationApi.admin.settings(),
      monetizationApi.admin.financeOverview(),
      monetizationApi.admin.payouts(),
      monetizationApi.admin.packages(),
      monetizationApi.admin.treasury(),
    ]);

    setTreasury(treasuryResult.status === "fulfilled" ? treasuryResult.value : null);

    if (settingsResult.status === "fulfilled") {
      const nextSettings = settingsResult.value as SettingMap;
      setSettings(nextSettings);
      setDrafts(
        Object.fromEntries(Object.entries(nextSettings).map(([key, value]) => [key, toDraftValue(value)])),
      );
    }

    if (overviewResult.status === "fulfilled") {
      setOverview(overviewResult.value as FinanceOverview);
    }

    if (payoutsResult.status === "fulfilled") {
      const response = payoutsResult.value as { data?: PayoutRow[] };
      setPayouts(response.data ?? []);
    }

    if (packagesResult.status === "fulfilled") {
      setPackages(packagesResult.value.data);
      setRecommended(packagesResult.value.recommended);
      setPackagesStatus("ready");
    } else {
      setPackagesStatus("error");
    }

    setLoaded(true);
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      void load();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [load]);

  const saveSettings = async () => {
    setBusy("settings");
    setMessage(null);
    try {
      const changed: SettingMap = {};
      for (const [key, raw] of Object.entries(drafts)) {
        const parsed = parseValue(raw);
        if (JSON.stringify(parsed) !== JSON.stringify(settings[key])) changed[key] = parsed;
      }

      if (Object.keys(changed).length === 0) {
        setMessage({ tone: "neutral", text: "No hay cambios por guardar." });
      } else {
        await monetizationApi.admin.updateSettings(changed);
        setMessage({ tone: "success", text: `Guardados ${Object.keys(changed).length} parametro(s). Aplican al instante.` });
        await load();
      }
    } catch (error: unknown) {
      setMessage({
        tone: "error",
        text: validationMessage(error as ApiError, "settings.payouts.usd_exchange_rate")
          ?? validationMessage(error as ApiError, "settings.creator.coin_to_usd")
          ?? "No se pudieron guardar los parametros.",
      });
    } finally {
      setBusy(null);
    }
  };

  const payoutAction = async (id: number, action: "retry" | "reject") => {
    setBusy(`payout-${id}`);
    setPayoutMessage(null);
    try {
      await monetizationApi.admin.payoutAction(id, action);
      await load();
    } catch (error: unknown) {
      setPayoutMessage(validationMessage(error as ApiError, "payout") ?? "No se pudo procesar el retiro.");
    } finally {
      setBusy(null);
    }
  };

  const runFund = async () => {
    setBusy("fund");
    setMessage(null);
    try {
      const response = (await monetizationApi.admin.runCreatorFund()) as { output?: string };
      setMessage({ tone: "success", text: response.output || "Fondo de suscriptores repartido." });
    } catch {
      setMessage({ tone: "error", text: "No se pudo repartir el fondo de suscriptores." });
    } finally {
      setBusy(null);
    }
  };

  const togglePackage = async (pkg: CoinPackage) => {
    setBusy(`package-${pkg.id}`);
    try {
      await monetizationApi.admin.updatePackage(pkg.id, { is_active: !pkg.is_active });
      await load();
    } finally {
      setBusy(null);
    }
  };

  const createRecommendedPackages = async () => {
    setBusy("packages-recommended");
    setPackageMessage(null);
    try {
      const response = await monetizationApi.admin.storeRecommendedPackages();
      setPackageMessage({ tone: "success", text: response.message });
      await load();
    } catch (error: unknown) {
      setPackageMessage({
        tone: "error",
        text: (error as ApiError)?.response?.data?.message ?? "No se pudieron crear los paquetes.",
      });
    } finally {
      setBusy(null);
    }
  };

  return (
    <div className="space-y-8 px-4 py-8 sm:px-6 lg:px-0">
      <header className="max-w-3xl">
        <h1 className="flex items-center gap-2 font-serif text-3xl font-bold tracking-tight">
          <CircleDollarSign className="h-7 w-7 text-primary" /> Monetizacion
        </h1>
        <p className="mt-2 text-sm text-muted-foreground">
          Economia de la plataforma: ingresos, reparto, limites, retiros y fondo de suscriptores.
        </p>
        <Link
          href="/admin/verificaciones"
          className="mt-3 inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"
        >
          <IdCard className="h-4 w-4" /> Revisar identificaciones de creadores
        </Link>
      </header>

      {treasury && <TreasuryCard report={treasury} />}

      {overview ? (
        <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <Metric label="Ingresos brutos (mes)" value={formatUsd(overview.totals?.gross_usd)} />
          <Metric label="Para plataforma" value={formatUsd(overview.totals?.platform_usd)} />
          <Metric label="Para creadores" value={formatUsd(overview.totals?.creators_usd)} />
          <Metric
            label="Retiros pagados"
            value={formatUsd(overview.creators?.payouts_paid_usd)}
            sub={`${overview.creators?.payouts_pending ?? 0} pendientes`}
          />
          {overview.by_category?.map((category) => (
            <Metric
              key={category.category}
              label={category.category}
              value={formatUsd(category.gross)}
              sub={`${category.events ?? 0} eventos`}
            />
          ))}
        </section>
      ) : (
        loaded && (
          <section className="rounded-lg border border-border/60 bg-card p-5 text-sm text-muted-foreground">
            No se pudieron cargar las metricas financieras.
          </section>
        )
      )}

      <section className="rounded-lg border border-border/60 bg-card p-5 sm:p-6">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <h2 className="flex items-center gap-2 font-semibold">
            <Settings2 className="h-5 w-5 text-primary" /> Parametros economicos
          </h2>
          <Button onClick={saveSettings} disabled={busy !== null}>
            <Save className="mr-2 h-4 w-4" /> Guardar cambios
          </Button>
        </div>

        {message && (
          <p
            className={`mt-3 rounded-lg border px-3 py-2 text-sm ${
              message.tone === "error"
                ? "border-destructive/40 text-destructive"
                : message.tone === "success"
                  ? "border-primary/40 text-primary"
                  : "border-border/60 text-muted-foreground"
            }`}
          >
            {message.text}
          </p>
        )}

        <div className="mt-5 grid gap-6 lg:grid-cols-2">
          {SETTING_GROUPS.map((group) => (
            <div key={group.title}>
              <h3 className="text-xs font-semibold uppercase tracking-wider text-muted-foreground">{group.title}</h3>
              <div className="mt-2 space-y-2">
                {group.keys.map(({ key, label }) => (
                  <label key={key} className="block">
                    <span className="text-xs text-muted-foreground">{label}</span>
                    <input
                      className="mt-1 w-full rounded-lg border border-border/60 bg-background px-3 py-2 font-mono text-xs text-foreground"
                      value={drafts[key] ?? ""}
                      onChange={(event) => setDrafts((current) => ({ ...current, [key]: event.target.value }))}
                    />
                  </label>
                ))}
              </div>
            </div>
          ))}
        </div>
      </section>

      <section className="rounded-lg border border-border/60 bg-card p-5 sm:p-6">
        <h2 className="flex items-center gap-2 font-semibold">
          <Coins className="h-5 w-5 text-primary" /> Paquetes de monedas
        </h2>
        {packageMessage && (
          <p
            role={packageMessage.tone === "error" ? "alert" : "status"}
            className={`mt-3 rounded-lg border px-3 py-2 text-sm ${packageMessage.tone === "error"
              ? "border-destructive/40 text-destructive"
              : "border-emerald-500/40 text-emerald-600 dark:text-emerald-400"}`}
          >
            {packageMessage.text}
          </p>
        )}
        <div className="mt-4 overflow-hidden rounded-lg border border-border/40">
          {packagesStatus === "loading" ? (
            <p className="px-4 py-4 text-sm text-muted-foreground">Cargando paquetes...</p>
          ) : packagesStatus === "error" ? (
            <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-4 text-sm">
              <p className="text-destructive">No se pudieron cargar los paquetes.</p>
              <Button size="sm" variant="outline" onClick={() => void load()} disabled={busy !== null}>
                <RefreshCw className="mr-2 h-4 w-4" /> Reintentar
              </Button>
            </div>
          ) : packages.length === 0 ? (
            <div className="px-4 py-4 text-sm">
              <p className="text-muted-foreground">
                No hay paquetes configurados: los lectores no pueden comprar CharCoins. Estos son los recomendados. Cada
                uno cubre el IVA y la comisión de Stripe; lo que cobran los creadores por moneda se calcula con el paquete
                que deja menos.
              </p>
              {recommended.length > 0 && (
                <ul className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                  {recommended.map((pkg) => (
                    <li key={pkg.name} className="rounded-md border border-border/40 px-3 py-2">
                      <p className="font-medium">{pkg.name}</p>
                      <p className="text-xs text-muted-foreground">
                        <span className="font-mono text-foreground">{pkg.coins}+{pkg.bonus_coins}</span> monedas por{" "}
                        <span className="font-mono text-foreground">US${pkg.price_usd}</span>
                      </p>
                    </li>
                  ))}
                </ul>
              )}
              {isSuperAdmin ? (
                <Button className="mt-4" onClick={createRecommendedPackages} disabled={busy !== null || recommended.length === 0}>
                  {busy === "packages-recommended" ? "Creando..." : "Crear paquetes recomendados"}
                </Button>
              ) : (
                <p className="mt-3 text-xs text-muted-foreground">Solo un super admin puede crearlos.</p>
              )}
            </div>
          ) : (
            packages.map((pkg) => (
              <div
                key={pkg.id}
                className="flex flex-col gap-3 border-b border-border/30 px-4 py-3 last:border-0 sm:flex-row sm:items-center sm:justify-between"
              >
                <div>
                  <p className="text-sm font-medium">{pkg.name}</p>
                  <p className="text-xs text-muted-foreground">
                    <span className="font-mono text-foreground">{pkg.coins}+{pkg.bonus_coins}</span> monedas por{" "}
                    <span className="font-mono text-foreground">${pkg.price_usd}</span>
                  </p>
                </div>
                <Button
                  size="sm"
                  variant={pkg.is_active ? "outline" : "secondary"}
                  onClick={() => togglePackage(pkg)}
                  disabled={busy !== null}
                  className="w-full sm:w-auto"
                >
                  {pkg.is_active ? "Desactivar" : "Activar"}
                </Button>
              </div>
            ))
          )}
        </div>
      </section>

      <section className="rounded-lg border border-border/60 bg-card p-5 sm:p-6">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <h2 className="flex items-center gap-2 font-semibold">
            <Banknote className="h-5 w-5 text-primary" /> Retiros de creadores
          </h2>
          <Button variant="outline" onClick={runFund} disabled={busy !== null}>
            <RefreshCw className="mr-2 h-4 w-4" /> Repartir fondo de suscriptores (mes anterior)
          </Button>
        </div>

        {payoutMessage && (
          <p role="alert" className="mt-3 rounded-lg border border-destructive/40 px-3 py-2 text-sm text-destructive">
            {payoutMessage}
          </p>
        )}

        {payouts.length === 0 ? (
          <p className="mt-4 rounded-lg border border-dashed border-border/60 px-4 py-5 text-sm text-muted-foreground">
            Sin retiros registrados.
          </p>
        ) : (
          <div className="mt-4 overflow-hidden rounded-lg border border-border/40">
            {payouts.map((payout) => (
              <div
                key={payout.id}
                className="flex flex-col gap-3 border-b border-border/30 px-4 py-3 last:border-0 sm:flex-row sm:items-center sm:justify-between"
              >
                <div>
                  <p className="text-sm font-medium">
                    {payout.creator?.name ?? `Creador #${payout.creator_id ?? payout.id}`}{" "}
                    <span className="font-mono">{formatUsd(payout.amount_usd)}</span>
                  </p>
                  <p className="text-xs text-muted-foreground">
                    {payout.status ?? "sin estado"} -{" "}
                    {payout.created_at ? new Date(payout.created_at).toLocaleString("es") : "sin fecha"}
                  </p>
                  {payout.failure_reason && payout.status !== "paid" && (
                    <p className="mt-0.5 text-xs text-amber-600 dark:text-amber-400">{payout.failure_reason}</p>
                  )}
                </div>
                {payout.status === "processing" && payout.failure_reason?.includes("Esperando fondos") && (
                  <Button size="sm" onClick={() => payoutAction(payout.id, "retry")} disabled={busy !== null}>
                    Reintentar
                  </Button>
                )}
                {(payout.status === "failed" || payout.status === "requested") && (
                  <div className="flex flex-col gap-2 sm:flex-row">
                    <Button size="sm" onClick={() => payoutAction(payout.id, "retry")} disabled={busy !== null}>
                      Reintentar
                    </Button>
                    <Button
                      size="sm"
                      variant="destructive"
                      onClick={() => payoutAction(payout.id, "reject")}
                      disabled={busy !== null}
                    >
                      Rechazar
                    </Button>
                  </div>
                )}
              </div>
            ))}
          </div>
        )}
      </section>
    </div>
  );
}

function TreasuryCard({ report }: { report: TreasuryReport }) {
  const currency = report.currency.toUpperCase();
  const money = (value: number | null) => (value === null ? "—" : `$${value.toLocaleString("es-MX", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`);
  const floor = report.packages.reduce<TreasuryReport["packages"][number] | null>(
    (lowest, pkg) => (lowest === null || pkg.net_usd_per_coin < lowest.net_usd_per_coin ? pkg : lowest),
    null,
  );

  return (
    <section className="rounded-lg border border-border/60 bg-card p-5 sm:p-6">
      <h2 className="flex items-center gap-2 font-semibold">
        <Landmark className="h-5 w-5 text-primary" /> Dinero de creadores en Stripe
      </h2>
      <p className="mt-1 max-w-3xl text-sm text-muted-foreground">
        Lo que pagan lectores y suscriptores entra a la cuenta de Stripe de CharBook. La parte de los creadores debe
        quedarse ahí para pagarles; solo la parte libre es de CharBook.
      </p>

      {!report.exchange_rate && (
        <p className="mt-3 rounded-lg border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm text-amber-700 dark:text-amber-400">
          Fija el tipo de cambio (pesos por 1 USD) en los parámetros de Retiros para calcular lo que se debe en pesos.
          Mientras tanto los retiros siguen cerrados.
        </p>
      )}
      {!report.stripe.ok && (
        <p className="mt-3 rounded-lg border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm text-amber-700 dark:text-amber-400">
          No se pudo consultar el saldo de Stripe. Revisa la llave de Stripe del servidor.
        </p>
      )}

      <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Metric
          label="Se les debe a creadores"
          value={money(report.creators.owed_local)}
          sub={`${(report.creators.pending_gems + report.creators.available_gems).toLocaleString("es-MX")} CharGemas + retiros en curso${
            report.creators.fund_pending_usd > 0 ? ` + fondo por repartir ≈ $${report.creators.fund_pending_usd.toFixed(2)} USD` : ""
          }`}
        />
        <Metric
          label="Saldo en Stripe"
          value={money(report.stripe.total_local)}
          sub={`Disponible ${money(report.stripe.available_local)} · en camino ${money(report.stripe.pending_local)}`}
        />
        <Metric
          label="Parte libre de CharBook"
          value={report.covered === null ? "—" : money(report.free_local)}
          sub={
            report.covered === null
              ? "Falta información para calcularla"
              : report.covered
                ? "Cubierto: los creadores tienen su dinero"
                : `Faltan ${money(report.shortfall_local)} para cubrir a los creadores`
          }
        />
        <Metric
          label="Retiros esperando fondos"
          value={String(report.creators.waiting_payouts)}
          sub="Se reintentan solos cada día"
        />
      </div>

      {report.creators.debt_gems > 0 && (
        <p className="mt-4 rounded-lg border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm text-amber-700 dark:text-amber-400">
          Hay {report.creators.debt_gems.toLocaleString("es-MX")} CharGemas de deuda de creadores por reembolsos posteriores a
          un retiro. No se restan de lo que se debe a los demás; se cubren con sus ganancias futuras.
        </p>
      )}

      {report.recommended_min_balance_local !== null && report.recommended_min_balance_local > 0 && (
        <p className="mt-4 rounded-lg border border-primary/30 bg-primary/5 px-3 py-2 text-sm">
          En Stripe → Configuración → Transferencias, activa <strong>Saldo mínimo</strong> en al menos{" "}
          <strong>{money(report.recommended_min_balance_local)}</strong>. Así tus transferencias automáticas al banco
          nunca se llevan el dinero de los creadores.
        </p>
      )}

      <div className="mt-5">
        <h3 className="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
          Lo que de verdad entra por CharCoin (después de Stripe e IVA)
        </h3>
        <p className="mt-1 text-xs text-muted-foreground">
          Los creadores reciben su parte sobre el valor más bajo, para que CharBook nunca ponga dinero de su bolsa.
          Hoy: <span className="font-mono text-foreground">${report.net_usd_per_coin.toFixed(5)} USD</span> por CharCoin
          {report.floor_source === "purchase"
            ? " (lo fija una compra anterior hecha a un precio más bajo; sus monedas pueden seguir en circulación)"
            : report.floor_source === "package" && floor
              ? ` (lo fija el paquete «${floor.name}»)`
              : " (no hay paquetes ni compras todavía: se usa el precio de referencia de CharCoin Premium)"}
          .
        </p>
        {report.packages.length > 0 && (
          <div className="mt-3 overflow-hidden rounded-lg border border-border/40">
            {report.packages.map((pkg) => (
              <div
                key={pkg.id}
                className="flex flex-wrap items-center justify-between gap-2 border-b border-border/30 px-4 py-2 text-sm last:border-0"
              >
                <span className="font-medium">
                  {pkg.name}{" "}
                  <span className="font-normal text-muted-foreground">
                    · {pkg.coins.toLocaleString("es-MX")} CharCoins por ${pkg.price_usd.toFixed(2)} USD
                  </span>
                </span>
                <span className="font-mono text-xs">
                  neto ${pkg.net_usd.toFixed(2)} · ${pkg.net_usd_per_coin.toFixed(5)}/moneda
                  {floor?.id === pkg.id && (
                    <span className="ml-2 rounded-full bg-amber-500/15 px-2 py-0.5 font-sans text-[10px] font-semibold text-amber-700 dark:text-amber-400">
                      fija el valor
                    </span>
                  )}
                </span>
              </div>
            ))}
          </div>
        )}
      </div>
    </section>
  );
}

function Metric({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return (
    <div className="rounded-lg border border-border/60 bg-card p-4">
      <p className="text-xs text-muted-foreground">{label}</p>
      <p className="mt-1 font-serif text-2xl font-bold">{value}</p>
      {sub && <p className="text-xs text-muted-foreground">{sub}</p>}
    </div>
  );
}
