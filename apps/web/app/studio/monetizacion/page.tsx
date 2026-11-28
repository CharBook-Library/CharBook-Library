"use client";

import { useCallback, useEffect, useState } from "react";
import type { ReactNode } from "react";
import Link from "next/link";
import {
  Banknote,
  CalendarCheck,
  CircleDollarSign,
  Clock,
  Coins,
  ExternalLink,
  Gem,
  IdCard,
  Landmark,
  ShieldCheck,
} from "lucide-react";
import { Button } from "@/components/ui/button";
import { GemsHistory } from "@/components/studio/gems-history";
import { IdentityVerificationForm } from "@/components/studio/identity-verification-form";
import {
  monetizationApi,
  type ConnectStatus,
  type CreatorIdentityStatus,
  type CreatorPayoutRow,
  type CreatorWalletInfo,
  type WalletInfo,
} from "@/lib/api-monetization";
import { cn } from "@/lib/utils";

type ApiError = { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };

const STATUS_LABEL: Record<CreatorPayoutRow["status"], string> = {
  requested: "Solicitado",
  processing: "En proceso",
  paid: "Enviado a tu cuenta",
  failed: "No se pudo enviar",
  rejected: "Rechazado",
};

export default function CreatorMonetizationPage() {
  const [wallet, setWallet] = useState<CreatorWalletInfo | null>(null);
  const [coins, setCoins] = useState<WalletInfo | null>(null);
  const [connect, setConnect] = useState<ConnectStatus | null>(null);
  const [payouts, setPayouts] = useState<CreatorPayoutRow[]>([]);
  const [busy, setBusy] = useState<string | null>(null);
  const [msg, setMsg] = useState<{ tone: "ok" | "warn"; text: string } | null>(null);
  const [loaded, setLoaded] = useState(false);
  const [verifying, setVerifying] = useState(false);
  const [awaitingResult, setAwaitingResult] = useState(false);
  const [refreshKey, setRefreshKey] = useState(0);

  const load = useCallback(() => {
    setLoaded(false);
    Promise.allSettled([
      monetizationApi.creator.wallet().then(setWallet),
      monetizationApi.wallet().then(setCoins),
      monetizationApi.creator.connectStatus().then(setConnect),
      monetizationApi.creator.payouts().then((response) => setPayouts(response.data ?? [])),
    ]).finally(() => setLoaded(true));
    setRefreshKey((key) => key + 1);
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      const params = new URLSearchParams(window.location.search);
      const returned = params.get("connect");
      if (returned === "done") {
        setMsg({ tone: "ok", text: "Volviste de Stripe. Si completaste tus datos, tu cuenta bancaria queda lista en unos minutos." });
      } else if (returned === "retry") {
        setMsg({ tone: "warn", text: "El enlace de Stripe expiró. Pulsa «Continuar en Stripe» para seguir donde te quedaste." });
      }
      const verification = params.get("verificacion");
      if (verification) {
        setAwaitingResult(true);
        setMsg({ tone: "ok", text: "Volviste de la verificación. Estamos esperando el resultado; tarda unos minutos." });
      }
      if (returned || verification) {
        window.history.replaceState(null, "", window.location.pathname);
      }
      void load();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [load]);

  useEffect(() => {
    if (!awaitingResult) return;
    let attempts = 0;
    const timer = window.setInterval(async () => {
      attempts += 1;
      try {
        const status = await monetizationApi.creator.identity();
        setWallet((current) => (current ? { ...current, identity: status } : current));
        if (status.status === "pending" && attempts < 30) return;
        window.clearInterval(timer);
        setAwaitingResult(false);
        if (status.status === "approved") {
          setMsg({ tone: "ok", text: "¡Listo! Tu identidad quedó verificada. Ya puedes retirar tus CharGemas." });
        } else if (status.status === "rejected") {
          setMsg({ tone: "warn", text: status.rejection_reason ?? "No pudimos verificar tu identidad. Inténtalo de nuevo." });
        } else if (status.status === "pending") {
          setMsg({ tone: "ok", text: "Tu verificación sigue en proceso. Te avisaremos con una notificación cuando termine." });
        } else {
          setMsg(null);
        }
      } catch {
        if (attempts >= 30) {
          window.clearInterval(timer);
          setAwaitingResult(false);
        }
      }
    }, 5000);
    return () => window.clearInterval(timer);
  }, [awaitingResult]);

  const startConnect = async () => {
    setBusy("connect");
    setMsg(null);
    try {
      const { url } = await monetizationApi.creator.connect();
      window.location.href = url;
    } catch (error: unknown) {
      setMsg({ tone: "warn", text: firstError(error as ApiError) ?? "No se pudo abrir Stripe. Inténtalo de nuevo." });
      setBusy(null);
    }
  };

  const requestPayout = async () => {
    setBusy("payout");
    setMsg(null);
    try {
      const { data } = await monetizationApi.creator.requestPayout();
      setMsg(
        data.status === "paid"
          ? { tone: "ok", text: "Retiro enviado. Llegará a tu cuenta bancaria en unos días hábiles." }
          : data.status === "failed"
            ? { tone: "warn", text: "Stripe no pudo enviar el retiro. Tus CharGemas siguen disponibles; inténtalo más tarde." }
            : { tone: "ok", text: "Retiro en proceso. Te avisaremos cuando llegue a tu banco." },
      );
      load();
    } catch (error: unknown) {
      setMsg({ tone: "warn", text: firstError(error as ApiError) ?? "No se pudo solicitar el retiro." });
    } finally {
      setBusy(null);
    }
  };

  const toggleAutoPayouts = async (value: boolean) => {
    setBusy("auto");
    try {
      const res = await monetizationApi.creator.updatePayoutSettings(value);
      setWallet((current) => (current ? { ...current, auto_payouts: res.auto_payouts } : current));
    } catch (error: unknown) {
      setMsg({ tone: "warn", text: firstError(error as ApiError) ?? "No se pudo guardar tu preferencia." });
    } finally {
      setBusy(null);
    }
  };

  const share = wallet?.revenue_share_pct ?? 70;
  const currency = wallet?.settlement.currency ?? "mxn";
  const holdDays = wallet?.payout_rules.hold_days ?? 7;
  const minUsd = wallet?.payout_rules.min_usd ?? 25;
  const minGems = wallet?.gems.min_payout_gems ?? 2500;
  const autoDay = wallet?.payout_rules.auto_day ?? 1;
  const fundPct = wallet?.gems.subscription_fund_pct ?? 50;
  const fundHoldDays = wallet?.gems.fund_hold_days ?? 35;
  const identity = wallet?.identity;
  const identityOk = identity?.status === "approved";
  const bankOk = Boolean(connect?.payouts_enabled);
  const configured = wallet?.settlement.configured ?? false;
  const canWithdraw = identityOk && bankOk && configured && Boolean(wallet && wallet.available_usd >= minUsd);
  const stripeReviewing = Boolean(connect?.connected && !bankOk && (connect?.requirements_pending?.length ?? 0) > 0);
  const reconnectRequired = Boolean(connect?.reconnect_required);

  return (
    <div className="space-y-8">
      <header>
        <h1 className="flex items-center gap-2 font-serif text-3xl font-bold tracking-tight">
          <CircleDollarSign className="h-7 w-7 text-primary" /> Monetización
        </h1>
        <p className="mt-2 max-w-3xl text-sm text-muted-foreground">
          Cuando un lector gasta CharCoins en tus capítulos o libros, se convierten en CharGemas para ti. Las
          CharGemas son tu dinero ganado: solo tú las ves y se retiran a tu cuenta de banco.
        </p>
        {wallet?.creator_level_label && (
          <span className="mt-3 inline-flex items-center gap-1.5 rounded-full border border-primary/40 bg-primary/10 px-3 py-1 text-xs font-semibold text-primary">
            <ShieldCheck className="h-3.5 w-3.5" /> {wallet.creator_level_label}
          </span>
        )}
      </header>

      {msg && (
        <p
          className={cn(
            "rounded-lg border px-4 py-3 text-sm",
            msg.tone === "ok"
              ? "border-emerald-500/40 bg-emerald-500/10 text-emerald-600 dark:text-emerald-400"
              : "border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-400",
          )}
        >
          {msg.text}
        </p>
      )}

      <div className="grid gap-4 lg:grid-cols-5">
        <section className="rounded-lg border border-violet-500/30 bg-violet-500/5 p-5 lg:col-span-3">
          <p className="flex items-center gap-2 text-sm font-semibold text-violet-700 dark:text-violet-300">
            <Gem className="h-4 w-4" /> CharGemas · tus ganancias
          </p>
          <p className="mt-3 flex items-baseline gap-2">
            <span className="font-serif text-4xl font-bold tabular-nums">
              {wallet ? wallet.available_coins.toLocaleString("es-MX") : "…"}
            </span>
            <span className="text-sm text-muted-foreground">disponibles para retirar</span>
          </p>
          {wallet && (
            <p className="mt-1 text-sm text-muted-foreground">
              ≈ {formatMoney(wallet.available_usd, "usd")}
              {wallet.settlement.available_local !== null && currency !== "usd"
                ? ` · ≈ ${formatMoney(wallet.settlement.available_local, currency)}`
                : ""}
            </p>
          )}
          <div className="mt-4 grid gap-3 sm:grid-cols-2">
            <MiniStat
              icon={<Clock className="h-3.5 w-3.5 text-amber-500" />}
              label={`En espera (${holdDays} días)`}
              value={wallet ? `${wallet.pending_coins.toLocaleString("es-MX")} CharGemas` : "…"}
              sub={wallet ? `≈ ${formatMoney(wallet.pending_usd, "usd")} · protección contra reembolsos` : ""}
            />
            <MiniStat
              icon={<Gem className="h-3.5 w-3.5 text-violet-500" />}
              label="Ganadas en total"
              value={wallet ? `${wallet.lifetime_coins.toLocaleString("es-MX")} CharGemas` : "…"}
              sub={`${Math.round(1 / (wallet?.gems.usd_per_gem || 0.01)).toLocaleString("es-MX")} CharGemas = 1 dólar`}
            />
          </div>
        </section>

        <section className="flex flex-col rounded-lg border border-amber-500/30 bg-amber-500/5 p-5 lg:col-span-2">
          <p className="flex items-center gap-2 text-sm font-semibold text-amber-700 dark:text-amber-300">
            <Coins className="h-4 w-4" /> CharCoins · para leer
          </p>
          <p className="mt-3 font-serif text-3xl font-bold tabular-nums">
            {coins ? (coins.premium_balance + coins.reward_balance).toLocaleString("es-MX") : "…"}
          </p>
          <p className="mt-2 flex-1 text-xs leading-relaxed text-muted-foreground">
            Son tus monedas normales: sirven para leer y apoyar a otros creadores. No se retiran al banco y no se
            mezclan con tus CharGemas.
          </p>
          <Button asChild size="sm" variant="outline" className="mt-3 self-start">
            <Link href="/monedas">Ver mis CharCoins</Link>
          </Button>
        </section>
      </div>

      <section className="rounded-lg border border-border/60 bg-card p-6">
        <h2 className="font-semibold">Cómo cobrar tus CharGemas</h2>
        <ol className="mt-4 grid gap-4 lg:grid-cols-3">
          <Step
            n={1}
            icon={<Landmark className="h-4 w-4" />}
            title="Conecta tu cuenta bancaria"
            done={bankOk}
            text={
              bankOk
                ? "Cuenta bancaria lista para recibir dinero."
                : connect?.reconnect_required
                  ? connect.message ?? "No pudimos acceder a tu cuenta de Stripe. Conéctala de nuevo para recibir tus retiros."
                  : stripeReviewing
                  ? "Stripe está revisando tus datos. Suele tardar unos minutos."
                  : connect?.connected
                    ? "Te faltan algunos datos en Stripe. Toma unos minutos."
                    : "Stripe guarda tu cuenta (CLABE) y tus datos fiscales. CharBook nunca ve tus datos bancarios."
            }
          >
            <Button size="sm" onClick={startConnect} disabled={busy !== null} variant={bankOk ? "outline" : "default"}>
              <ExternalLink className="mr-1.5 h-3.5 w-3.5" />
              {bankOk
                ? "Ver mi cuenta en Stripe"
                : connect?.reconnect_required
                  ? "Conectar de nuevo"
                  : connect?.connected
                    ? "Continuar en Stripe"
                    : "Conectar con Stripe"}
            </Button>
          </Step>
          <Step
            n={2}
            icon={<IdCard className="h-4 w-4" />}
            title="Verifica tu identidad"
            done={identityOk}
            text={
              reconnectRequired && !identityOk
                ? "Primero vuelve a conectar tu cuenta de Stripe; después verifica tu identidad con tu identificación oficial o pasaporte."
                : identityText(identity)
            }
          >
            {!identityOk && !verifying && !reconnectRequired && (identity?.status !== "pending" || identity?.can_submit) && (
              <Button size="sm" onClick={() => setVerifying(true)} disabled={busy !== null || !identity?.can_submit}>
                <IdCard className="mr-1.5 h-3.5 w-3.5" />
                {identity?.can_resume
                  ? "Continuar verificación"
                  : identity?.status === "pending" ||
                      identity?.status === "rejected" ||
                      identity?.status === "expired" ||
                      identity?.account_changed
                    ? "Verificar de nuevo"
                    : "Verificar identidad"}
              </Button>
            )}
          </Step>
          <Step
            n={3}
            icon={<Banknote className="h-4 w-4" />}
            title="Retira a tu banco"
            done={payouts.some((payout) => payout.status === "paid")}
            text={`Desde ${minGems.toLocaleString("es-MX")} CharGemas (${formatMoney(minUsd, "usd")}). El dinero llega en pesos en unos días hábiles.`}
          >
            <Button size="sm" onClick={requestPayout} disabled={busy !== null || !canWithdraw}>
              <Banknote className="mr-1.5 h-3.5 w-3.5" /> Retirar ahora
            </Button>
          </Step>
        </ol>

        {verifying && !reconnectRequired && (
          <div className="mt-5">
            <IdentityVerificationForm
              resume={Boolean(identity?.can_resume)}
              currentType={identity?.document_type ?? null}
              onCancel={() => setVerifying(false)}
            />
          </div>
        )}

        {wallet?.payout_rules.auto_enabled && (
          <label className="mt-5 flex cursor-pointer items-start gap-3 rounded-lg border border-border/60 bg-background p-4">
            <input
              type="checkbox"
              checked={wallet.auto_payouts}
              disabled={busy !== null}
              onChange={(event) => void toggleAutoPayouts(event.target.checked)}
              className="mt-0.5 h-4 w-4"
            />
            <span>
              <span className="flex items-center gap-1.5 text-sm font-medium">
                <CalendarCheck className="h-4 w-4 text-primary" /> Retiro automático cada mes
              </span>
              <span className="mt-0.5 block text-xs leading-relaxed text-muted-foreground">
                El día {autoDay} de cada mes te enviamos tus CharGemas disponibles, si llegan al mínimo. No tienes que hacer nada.
              </span>
            </span>
          </label>
        )}

        <ul className="mt-4 space-y-1 text-xs leading-relaxed text-muted-foreground">
          <li>Por ahora los retiros funcionan con cuentas bancarias de México. Si vives en otro país, tus CharGemas se guardan y podrás retirarlas cuando habilitemos tu país.</li>
          <li>Máximo {wallet?.payout_rules.max_per_week ?? 1} retiro manual por semana{Number(wallet?.payout_rules.fee_pct ?? 0) > 0 ? ` · comisión de retiro ${wallet?.payout_rules.fee_pct}%` : " · sin comisión de retiro"}.</li>
          {wallet?.settlement.exchange_rate && currency !== "usd" && (
            <li>Tipo de cambio de referencia: 1 USD = {Number(wallet.settlement.exchange_rate).toFixed(2)} {currency.toUpperCase()}.</li>
          )}
          {!configured && <li className="font-medium text-amber-600 dark:text-amber-400">Los retiros se están configurando; tus CharGemas siguen guardadas.</li>}
        </ul>
      </section>

      <section className="rounded-lg border border-border/60 bg-card p-5">
        <h2 className="font-semibold">De dónde salen tus CharGemas</h2>
        <ul className="mt-3 space-y-2 text-sm leading-relaxed text-muted-foreground">
          <li>
            <strong className="text-foreground">Ventas de capítulos y libros:</strong> recibes el {share}% de lo que de
            verdad paga el lector, después de la comisión del pago con tarjeta y del IVA.
          </li>
          <li>
            <strong className="text-foreground">Lecturas de suscriptores:</strong> si alguien con Premium o Plus lee tu
            contenido de pago, cada mes recibes lo mismo que si lo hubiera comprado con su descuento, pagado con su
            suscripción (CharBook reparte hasta el {fundPct}% de lo que pagó cada suscriptor entre lo que leyó). Esas
            CharGemas quedan en espera {fundHoldDays} días por si hay un reembolso.
          </li>
          <li>
            <strong className="text-foreground">Monedas de recompensa:</strong> las CharCoins gratis (anuncios, rachas) no
            generan CharGemas, porque detrás no hay dinero real.
          </li>
        </ul>
        {wallet?.earnings_examples && wallet.earnings_examples.length > 0 && (
          <div className="mt-4 grid gap-3 sm:grid-cols-3">
            {wallet.earnings_examples.map((example) => (
              <div key={example.reader_spends} className="rounded-lg border border-border/50 bg-background px-4 py-3 text-center">
                <p className="text-xs text-muted-foreground">Capítulo de {example.reader_spends} CharCoins</p>
                <p className="mt-1 flex items-center justify-center gap-1.5 font-serif text-2xl font-bold text-violet-600 dark:text-violet-400">
                  <Gem className="h-4 w-4" aria-hidden /> {example.you_earn.toLocaleString("es-MX")}
                </p>
                <p className="text-xs text-muted-foreground">
                  CharGemas ≈ {formatMoney(example.you_earn_usd, "usd")}
                  {example.you_earn_local !== null && currency !== "usd" ? ` · ${formatMoney(example.you_earn_local, currency)}` : ""}
                </p>
              </div>
            ))}
          </div>
        )}
        <p className="mt-3 text-xs text-muted-foreground">
          Los precios se configuran en cada obra, en la pestaña «Monetización».
        </p>
      </section>

      <section>
        <h2 className="font-serif text-xl font-bold">Movimientos de CharGemas</h2>
        <GemsHistory refreshKey={refreshKey} />
      </section>

      <section>
        <h2 className="font-serif text-xl font-bold">Historial de retiros</h2>
        {payouts.length === 0 ? (
          <div className="mt-3 rounded-lg border border-dashed border-border/70 bg-card/60 p-6 text-sm text-muted-foreground">
            {loaded ? "Aún no has retirado. Cuando lo hagas, verás aquí cada envío." : "Cargando retiros…"}
          </div>
        ) : (
          <div className="mt-4 overflow-hidden rounded-lg border border-border/60">
            {payouts.map((payout) => (
              <div key={payout.id} className="flex items-center justify-between gap-3 border-b border-border/40 bg-card px-5 py-3 last:border-0">
                <div>
                  <p className="font-mono text-sm font-semibold">
                    {payout.amount_local !== null && payout.currency !== "usd"
                      ? formatMoney(Number(payout.amount_local), payout.currency)
                      : formatMoney(Number(payout.amount_usd) - Number(payout.fee_usd ?? 0), "usd")}
                  </p>
                  <p className="text-xs text-muted-foreground">
                    {new Date(payout.created_at).toLocaleString("es")} · {payout.trigger === "auto" ? "Automático" : "Manual"}
                  </p>
                </div>
                <span
                  className={cn(
                    "rounded-full px-3 py-1 text-xs font-medium",
                    payout.status === "paid"
                      ? "bg-emerald-500/10 text-emerald-500"
                      : payout.status === "failed" || payout.status === "rejected"
                        ? "bg-destructive/10 text-destructive"
                        : "bg-amber-500/10 text-amber-500",
                  )}
                >
                  {STATUS_LABEL[payout.status] ?? payout.status}
                </span>
              </div>
            ))}
          </div>
        )}
      </section>
    </div>
  );
}

function identityText(identity?: CreatorIdentityStatus) {
  if (identity && identity.status !== "approved" && identity.status !== "pending") {
    if (identity.needs_bank) {
      return "Primero conecta tu cuenta bancaria; después verifica tu identidad con tu identificación oficial o pasaporte.";
    }
    if (identity.needs_earnings) {
      return `Podrás verificarte cuando juntes ${identity.min_gems.toLocaleString("es-MX")} CharGemas, lo mínimo para retirar.`;
    }
    if (!identity.available) {
      return "Por ahora no hay verificaciones disponibles. Inténtalo más tarde.";
    }
    if (identity.limit_message && !identity.can_resume) {
      return identity.status === "rejected" && identity.rejection_reason
        ? `No pudimos verificarte: ${identity.rejection_reason} ${identity.limit_message}`
        : identity.limit_message;
    }
    if (identity.account_changed && identity.status === "none") {
      return "Tu cuenta de cobro en Stripe cambió. Verifica tu identidad de nuevo para proteger tu dinero.";
    }
  }
  switch (identity?.status) {
    case "approved":
      return "Identidad verificada. Solo se pide una vez.";
    case "pending":
      return identity.can_resume
        ? "Tienes una verificación en curso. Termínala o espera el resultado; tarda unos minutos."
        : identity.can_submit
          ? "Tu enlace de verificación venció. Puedes empezar de nuevo cuando quieras."
          : "Estamos esperando el resultado de tu verificación. Te avisaremos con una notificación.";
    case "rejected":
      return `No pudimos verificarte: ${identity.rejection_reason ?? "inténtalo de nuevo con buena luz."}`;
    case "expired":
      return "Tu verificación no se terminó. Vuelve a intentarlo cuando quieras.";
    default:
      return "Con tu identificación oficial o pasaporte vigente y una selfie en vivo. Un servicio externo lo revisa en minutos y protege tu dinero.";
  }
}

function Step({
  n,
  icon,
  title,
  text,
  done,
  children,
}: {
  n: number;
  icon: ReactNode;
  title: string;
  text: string;
  done: boolean;
  children?: ReactNode;
}) {
  return (
    <li className={cn("flex flex-col rounded-lg border p-4", done ? "border-emerald-500/40 bg-emerald-500/5" : "border-border/60 bg-background")}>
      <span className="flex items-center gap-2 text-sm font-semibold">
        <span
          className={cn(
            "flex h-6 w-6 items-center justify-center rounded-full text-xs",
            done ? "bg-emerald-500 text-white" : "bg-primary/15 text-primary",
          )}
        >
          {done ? "✓" : n}
        </span>
        <span className="text-muted-foreground">{icon}</span>
        {title}
      </span>
      <p className="mt-2 flex-1 text-xs leading-relaxed text-muted-foreground">{text}</p>
      {children && <div className="mt-3">{children}</div>}
    </li>
  );
}

function MiniStat({ icon, label, value, sub }: { icon: ReactNode; label: string; value: string; sub: string }) {
  return (
    <div className="rounded-lg border border-border/50 bg-background/70 px-4 py-3">
      <p className="flex items-center gap-1.5 text-xs text-muted-foreground">{icon} {label}</p>
      <p className="mt-1 text-sm font-semibold tabular-nums">{value}</p>
      {sub && <p className="text-[11px] text-muted-foreground">{sub}</p>}
    </div>
  );
}

function formatMoney(amount: number, currency: string) {
  return `$${(Number.isFinite(amount) ? amount : 0).toFixed(2)} ${currency.toUpperCase()}`;
}

function firstError(error: ApiError): string | undefined {
  const errors = error?.response?.data?.errors;
  if (errors) {
    const first = Object.values(errors).flat()[0];
    if (first) return String(first);
  }
  return error?.response?.data?.message;
}
