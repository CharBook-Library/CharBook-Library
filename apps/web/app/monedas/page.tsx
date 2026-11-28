"use client";

import Link from "next/link";
import { Suspense, useCallback, useEffect, useState, type ReactNode } from "react";
import { useSearchParams } from "next/navigation";
import { BookOpen, CalendarCheck, Check, Coins, Flame, Gem, Gift, PlayCircle, Sparkles, Wallet } from "lucide-react";
import { Button } from "@/components/ui/button";
import { RouteLoading } from "@/components/route-loading";
import {
  monetizationApi,
  type CoinPackage,
  type WalletInfo,
} from "@/lib/api-monetization";
import { useAuth } from "@/hooks/use-auth";

type ApiError = {
  response?: {
    status?: number;
    data?: { message?: string };
  };
};

type WalletTransaction = {
  id: number;
  type: string;
  currency: "premium" | "reward";
  amount: number;
  created_at: string;
};

type Notice = { text: string; tone: "info" | "error" };

const typeLabel: Record<string, string> = {
  purchase: "Compra",
  unlock: "Desbloqueo",
  ad_reward: "Anuncio",
  daily_login: "Recompensa diaria",
  streak: "Racha de 7 días",
  book_complete: "Libro completado",
  admin_adjust: "Ajuste",
  refund: "Reembolso",
  reward_rollup: "Recompensas anteriores",
  work_purchase: "Compra de obra",
  plan_bonus: "Regalo de Premium Plus",
};

const RECENT_MOVEMENTS_DAYS = 7;
const RECENT_MOVEMENTS_WINDOW_MS = RECENT_MOVEMENTS_DAYS * 24 * 60 * 60 * 1000;

function isRecentMovement(tx: WalletTransaction): boolean {
  const timestamp = new Date(tx.created_at).getTime();
  if (!Number.isFinite(timestamp)) return false;

  return timestamp >= Date.now() - RECENT_MOVEMENTS_WINDOW_MS;
}

function coinsLabel(amount: number) {
  return `${amount} CharCoin${amount === 1 ? "" : "s"} Reward`;
}

function capReachedText(wallet: WalletInfo | null) {
  const limits = wallet?.reward_limits;
  if (limits?.weekly_cap !== undefined && limits.earned_this_week !== undefined && limits.earned_this_week >= limits.weekly_cap) {
    return "Ya ganaste el máximo de CharCoins Reward de esta semana. Vuelve la próxima semana.";
  }

  return "Hoy ya ganaste el máximo de CharCoins Reward. Vuelve mañana.";
}

export default function CoinsPage() {
  // useSearchParams() forces a CSR bailout during prerender, so it must live
  // under a Suspense boundary or `next build` aborts the static export.
  return (
    <Suspense fallback={<RouteLoading rows={8} />}>
      <CoinsPageContent />
    </Suspense>
  );
}

function CoinsPageContent() {
  const searchParams = useSearchParams();
  const { refetch, isCreator } = useAuth();
  const [wallet, setWallet] = useState<WalletInfo | null>(null);
  const [packages, setPackages] = useState<CoinPackage[]>([]);
  const [txs, setTxs] = useState<WalletTransaction[]>([]);
  const [busy, setBusy] = useState<string | null>(null);
  const [notice, setNotice] = useState<Notice | null>(null);
  const [needsAuth, setNeedsAuth] = useState(false);
  const [loaded, setLoaded] = useState(false);

  const load = useCallback(async () => {
    setLoaded(false);
    const [walletResult, packagesResult, txResult] = await Promise.allSettled([
      monetizationApi.wallet(),
      monetizationApi.packages(),
      monetizationApi.walletTransactions(),
    ]);

    if (walletResult.status === "fulfilled") {
      setWallet(walletResult.value);
      setNeedsAuth(false);
    } else {
      const error = walletResult.reason as ApiError;
      setNeedsAuth(error?.response?.status === 401);
      setWallet(null);
    }

    if (packagesResult.status === "fulfilled") {
      setPackages(packagesResult.value);
    }

    if (txResult.status === "fulfilled") {
      setTxs(txResult.value.data ?? []);
    }

    setLoaded(true);
  }, []);

  const refreshWalletOnly = useCallback(async (): Promise<WalletInfo | null> => {
    monetizationApi.walletTransactions()
      .then((result) => setTxs(result.data ?? []))
      .catch(() => {});
    try {
      const next = await monetizationApi.wallet();
      setWallet(next);
      setNeedsAuth(false);
      return next;
    } catch (error: unknown) {
      setNeedsAuth((error as ApiError)?.response?.status === 401);
      setWallet(null);
      return null;
    }
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      void load();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [load]);

  useEffect(() => {
    if (searchParams.get("status") !== "success") return;
    const message = window.setTimeout(() => {
      setNotice({ text: "Pago recibido. Estamos actualizando tus saldos y membresia.", tone: "info" });
    }, 0);
    const first = window.setTimeout(() => {
      void load();
      void refetch();
    }, 1500);
    const second = window.setTimeout(() => {
      void load();
      void refetch();
    }, 4500);
    return () => {
      window.clearTimeout(message);
      window.clearTimeout(first);
      window.clearTimeout(second);
    };
  }, [load, refetch, searchParams]);

  const buy = async (pkg: CoinPackage) => {
    setBusy(`pkg-${pkg.id}`);
    setNotice(null);
    try {
      const { url } = await monetizationApi.checkout({ package_id: pkg.id });
      window.location.assign(url);
    } catch (error: unknown) {
      const apiError = error as ApiError;
      setNotice({
        text: apiError?.response?.status === 401 ? "Inicia sesion para comprar monedas." : "No se pudo iniciar el pago.",
        tone: "error",
      });
      setBusy(null);
    }
  };

  const claimDaily = async () => {
    setBusy("daily");
    setNotice(null);
    try {
      const result = await monetizationApi.dailyLogin();
      const next = await refreshWalletOnly();
      const bonus = result.streak_bonus ?? 0;
      if (result.already_claimed) {
        setNotice({ text: "Ya reclamaste la recompensa de hoy. Vuelve mañana para seguir tu racha.", tone: "info" });
      } else if (result.granted > 0) {
        setNotice({
          text: bonus > 0
            ? `+${coinsLabel(result.granted)} por entrar hoy y +${bonus} extra por tu racha de 7 días.`
            : `+${coinsLabel(result.granted)} por entrar hoy.`,
          tone: "info",
        });
      } else {
        setNotice({ text: capReachedText(next), tone: "info" });
      }
    } catch {
      setNotice({ text: "Inicia sesion para reclamar recompensas.", tone: "error" });
    } finally {
      setBusy(null);
    }
  };

  const watchAd = async () => {
    setBusy("ad");
    setNotice(null);
    try {
      const result = await monetizationApi.adSession("reward_screen");
      const next = await refreshWalletOnly();
      const granted = result.granted ?? 0;
      if (result.dev_confirmed) {
        setNotice({
          text: granted > 0
            ? `Anuncio de prueba: +${coinsLabel(granted)}. En producción aquí se verá un anuncio real.`
            : capReachedText(next),
          tone: "info",
        });
      } else {
        setNotice({
          text: granted > 0 ? `+${coinsLabel(granted)} por ver el anuncio.` : "Tu recompensa llegará al terminar el anuncio.",
          tone: "info",
        });
      }
    } catch (error: unknown) {
      const apiError = error as ApiError;
      setNotice({ text: apiError?.response?.data?.message ?? "No hay anuncios disponibles.", tone: "error" });
    } finally {
      setBusy(null);
    }
  };

  const recentTxs = txs.filter((tx) => tx.amount !== 0 && isRecentMovement(tx));
  const limits = wallet?.reward_limits;
  const rewards = wallet?.rewards;
  const adsAvailable = !!wallet?.ads?.available && !!wallet?.ads?.test_mode;
  const adsDone = limits ? limits.ads_today >= limits.ad_daily_cap : false;
  const todayPct = limits && limits.daily_cap > 0 ? Math.min(100, Math.round((limits.earned_today / limits.daily_cap) * 100)) : 0;
  const dailyMax = rewards && limits
    ? Math.min(limits.daily_cap, rewards.daily_login + (adsAvailable ? rewards.per_ad * limits.ad_daily_cap : 0))
    : 0;

  return (
    <div className="mx-auto max-w-6xl px-4 py-8 sm:px-6 lg:py-12">
      <section>
        <div>
          <p className="text-[11px] uppercase tracking-[0.2em] text-muted-foreground">CharCoins</p>
          <h1 className="mt-2 font-serif text-4xl font-bold tracking-tight sm:text-5xl">Billetera y monedas</h1>
          <p className="mt-3 max-w-2xl text-sm leading-6 text-muted-foreground">
            Las monedas se compran aparte de Premium. Usa CharCoins Premium para desbloqueos y Reward para cubrir parte de lecturas normales.
          </p>
        </div>
      </section>

      {needsAuth && (
        <div className="mt-6 rounded-lg border border-primary/30 bg-primary/5 p-4 text-sm">
          <p className="font-medium">Inicia sesion para ver tus saldos y comprar monedas.</p>
          <Button asChild className="mt-3" size="sm">
            <Link href="/login">Iniciar sesion</Link>
          </Button>
        </div>
      )}

      <section className="mt-8 grid gap-4 md:grid-cols-3">
        <BalanceCard icon={Coins} label="CharCoins Premium" value={needsAuth ? "-" : wallet?.premium_balance ?? "..."} tone="primary" />
        <BalanceCard icon={Gift} label="CharCoins Reward" value={needsAuth ? "-" : wallet?.reward_balance ?? "..."} tone="emerald" />
        <div className="rounded-lg border border-border/60 bg-card p-6">
          <p className="flex items-center gap-2 text-sm text-muted-foreground">
            <Wallet className="h-4 w-4 text-primary" /> Reward ganadas hoy
          </p>
          {limits ? (
            <>
              <p className="mt-2 font-serif text-3xl font-bold tabular-nums">
                {limits.earned_today}<span className="text-lg text-muted-foreground"> de {limits.daily_cap}</span>
              </p>
              <div className="mt-3 h-1.5 w-full overflow-hidden rounded-full bg-emerald-500/15">
                <div className="h-full rounded-full bg-emerald-500" style={{ width: `${todayPct}%` }} />
              </div>
              {limits.weekly_cap !== undefined && limits.earned_this_week !== undefined && (
                <p className="mt-2 text-xs text-muted-foreground tabular-nums">
                  {`Esta semana: ${limits.earned_this_week} de ${limits.weekly_cap}.`}
                </p>
              )}
            </>
          ) : (
            <p className="mt-2 text-sm text-muted-foreground">{needsAuth ? "Inicia sesion." : "Cargando..."}</p>
          )}
        </div>
      </section>

      {wallet && limits && rewards && (
        <section className="mt-6 rounded-lg border border-border/60 bg-card p-5 sm:p-6">
          <h2 className="font-serif text-2xl font-bold">Gana CharCoins Reward gratis</h2>
          <p className="mt-1 text-sm text-muted-foreground">
            {`Puedes ganar hasta ${limits.daily_cap} al día y ${limits.weekly_cap ?? 0} por semana.`}
            {dailyMax < limits.daily_cap && (
              <>
                {" "}
                {adsAvailable
                  ? `La recompensa diaria y los anuncios dan hasta ${dailyMax}; la racha y los libros terminados completan el resto.`
                  : `La recompensa diaria da ${dailyMax}; la racha y los libros terminados completan el resto.`}
              </>
            )}
          </p>

          <div className="mt-5 grid gap-3 sm:grid-cols-2">
            <RewardRow
              icon={CalendarCheck}
              title="Recompensa diaria"
              detail={`+${rewards.daily_login} cada día que la reclames.`}
              action={
                <Button
                  size="sm"
                  variant={rewards.daily_claimed ? "outline" : "default"}
                  disabled={busy !== null || rewards.daily_claimed}
                  onClick={claimDaily}
                >
                  {rewards.daily_claimed ? (
                    <>
                      <Check className="mr-1.5 h-4 w-4" /> Reclamada
                    </>
                  ) : busy === "daily" ? "Reclamando..." : "Reclamar"}
                </Button>
              }
            />

            <RewardRow
              icon={PlayCircle}
              title="Anuncios"
              detail={adsAvailable
                ? `+${rewards.per_ad} por anuncio. Hoy: ${limits.ads_today} de ${limits.ad_daily_cap}.`
                : "Los anuncios con recompensa todavía no están disponibles en la web."}
              action={adsAvailable ? (
                <Button size="sm" variant="outline" disabled={busy !== null || adsDone} onClick={watchAd}>
                  {adsDone ? "Listo por hoy" : busy === "ad" ? "Cargando..." : "Ver anuncio"}
                </Button>
              ) : null}
            />

            <RewardRow
              icon={Flame}
              title={`Racha de ${rewards.streak_length} días`}
              detail={`+${rewards.streak_bonus} extra al reclamar la recompensa diaria ${rewards.streak_length} días seguidos. Llevas ${rewards.streak_days} de ${rewards.streak_length}.`}
              action={
                <div className="flex gap-1" aria-hidden>
                  {Array.from({ length: rewards.streak_length }, (_, index) => (
                    <span
                      key={index}
                      className={`h-2.5 w-2.5 rounded-full ${index < rewards.streak_days ? "bg-amber-500" : "bg-muted"}`}
                    />
                  ))}
                </div>
              }
            />

            <RewardRow
              icon={BookOpen}
              title="Terminar un libro"
              detail={`+${rewards.book_complete} por cada libro que leas completo.`}
              action={
                <Button asChild size="sm" variant="outline">
                  <Link href="/biblioteca">Mi biblioteca</Link>
                </Button>
              }
            />

            {(rewards.plus_monthly ?? 0) > 0 && (
              <RewardRow
                icon={Sparkles}
                title="Premium Plus"
                detail={`+${rewards.plus_monthly} de regalo con cada mes pagado. No cuentan para los límites diarios ni semanales.`}
                action={wallet?.plan === "premium_plus" ? (
                  <span className="text-xs font-medium text-primary">Tu plan</span>
                ) : (
                  <Button asChild size="sm" variant="outline">
                    <Link href="/premium">Ver Plus</Link>
                  </Button>
                )}
              />
            )}
          </div>

          <p className="mt-4 text-xs leading-relaxed text-muted-foreground">
            {`Las CharCoins Reward pagan hasta el ${limits.max_pct_per_unlock}% de cada desbloqueo; el resto se paga con CharCoins Premium.`}
          </p>
        </section>
      )}

      {notice && (
        <p
          role={notice.tone === "error" ? "alert" : "status"}
          className={`mt-3 rounded-lg border px-4 py-3 text-sm ${notice.tone === "error"
            ? "border-destructive/40 bg-destructive/10 text-destructive"
            : "border-primary/30 bg-primary/10 text-primary"}`}
        >
          {notice.text}
        </p>
      )}

      {isCreator && (
        <section className="mt-6 flex flex-col gap-3 rounded-lg border border-violet-500/30 bg-violet-500/5 p-4 sm:flex-row sm:items-center sm:justify-between">
          <p className="flex items-start gap-2 text-sm leading-relaxed text-muted-foreground">
            <Gem className="mt-0.5 h-4 w-4 shrink-0 text-violet-600 dark:text-violet-400" />
            <span>
              <strong className="text-foreground">¿Eres creador?</strong> Lo que ganas con tus obras no se mezcla con
              estas CharCoins: se guarda aparte como CharGemas y se retira a tu banco.
            </span>
          </p>
          <Button asChild size="sm" variant="outline" className="shrink-0">
            <Link href="/studio/monetizacion">Ver mis CharGemas</Link>
          </Button>
        </section>
      )}

      <section className="mt-12">
        <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
          <div>
            <h2 className="font-serif text-2xl font-bold">Paquetes de CharCoins Premium</h2>
            <p className="mt-2 text-sm text-muted-foreground">Compra monedas para desbloquear capitulos, packs y acceso anticipado cuando aplique.</p>
          </div>
          <Link href="/premium" className="text-sm text-primary underline-offset-2 hover:underline">
            Ver beneficios Premium
          </Link>
        </div>

        {packages.length === 0 && loaded ? (
          <div className="mt-5 rounded-lg border border-dashed border-border/70 bg-card/60 p-6 text-sm text-muted-foreground">
            No hay paquetes activos en este momento.
          </div>
        ) : (
          <>
            <div className="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
              {packages.map((pkg) => {
                const bonusPct = pkg.coins > 0 ? Math.round((pkg.bonus_coins / pkg.coins) * 100) : 0;
                return (
                  <article key={pkg.id} className="flex min-h-[210px] flex-col rounded-lg border border-border/60 bg-card p-5">
                    <p className="text-sm font-semibold">{pkg.name}</p>
                    <p className="mt-3 font-serif text-4xl font-bold tabular-nums">{(pkg.coins + pkg.bonus_coins).toLocaleString("es")}</p>
                    <p className="mt-1 text-xs text-muted-foreground">CharCoins Premium</p>
                    {pkg.bonus_coins > 0 && (
                      <p className="mt-3 flex w-fit items-center gap-1 rounded-full bg-emerald-500/10 px-2.5 py-1 text-xs text-emerald-600 dark:text-emerald-400">
                        <Sparkles className="h-3 w-3" /> {`Incluye ${pkg.bonus_coins.toLocaleString("es")} de regalo (+${bonusPct}%)`}
                      </p>
                    )}
                    <Button className="mt-auto" disabled={busy !== null || needsAuth} onClick={() => buy(pkg)}>
                      {busy === `pkg-${pkg.id}` ? "Abriendo pago..." : `Comprar por US$${pkg.price_usd}`}
                    </Button>
                  </article>
                );
              })}
            </div>
            {packages.length > 0 && (
              <p className="mt-3 text-xs text-muted-foreground">
                Precios finales en dólares estadounidenses (USD). Tu banco hace la conversión a tu moneda. El pago se procesa con Stripe.
              </p>
            )}
          </>
        )}
      </section>

      <section className="mt-12">
        <h2 id="movimientos-recientes" className="font-serif text-2xl font-bold">Movimientos recientes</h2>
        {recentTxs.length > 0 ? (
          <div
            role="region"
            aria-labelledby="movimientos-recientes"
            tabIndex={0}
            className="mt-4 max-h-[23rem] overflow-y-auto overscroll-contain rounded-lg border border-border/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          >
            {recentTxs.map((tx) => (
              <div key={tx.id} className="flex items-center justify-between gap-3 border-b border-border/40 bg-card px-5 py-3 last:border-0">
                <div>
                  <p className="text-sm">{typeLabel[tx.type] ?? tx.type}</p>
                  <p className="text-xs text-muted-foreground">
                    {new Date(tx.created_at).toLocaleString("es")} - {tx.currency === "premium" ? "Premium" : "Reward"}
                  </p>
                </div>
                <p className={`font-mono text-sm font-semibold ${tx.amount > 0 ? "text-emerald-500" : "text-destructive"}`}>
                  {tx.amount > 0 ? "+" : ""}{tx.amount}
                </p>
              </div>
            ))}
          </div>
        ) : (
          <div className="mt-4 rounded-lg border border-dashed border-border/70 bg-card/60 p-6 text-sm text-muted-foreground">
            {needsAuth ? "Inicia sesion para ver tus movimientos." : loaded ? "No hay movimientos de los ultimos 7 dias." : "Cargando movimientos..."}
          </div>
        )}
      </section>

      {/* ===== ¿Qué son las CharCoins? (explicación para nuevos) ===== */}
      <section className="mt-12">
        <h2 className="font-serif text-2xl font-bold">¿Qué son las CharCoins?</h2>
        <div className="mt-4 grid gap-4 sm:grid-cols-3">
          <article className="rounded-lg border border-border/60 bg-card p-5">
            <Coins className="h-5 w-5 text-primary" />
            <h3 className="mt-3 font-semibold">Qué son</h3>
            <p className="mt-2 text-sm leading-6 text-muted-foreground">
              La moneda de CharBook. Las <strong>Premium</strong> se compran; las{" "}
              <strong>Reward</strong> se ganan gratis leyendo y participando.
            </p>
          </article>
          <article className="rounded-lg border border-border/60 bg-card p-5">
            <Gift className="h-5 w-5 text-emerald-500" />
            <h3 className="mt-3 font-semibold">Para qué sirven</h3>
            <p className="mt-2 text-sm leading-6 text-muted-foreground">
              Desbloquean capítulos y packs de tus series favoritas, para siempre.
              Cada desbloqueo apoya directamente al creador de la obra.
            </p>
          </article>
          <article className="rounded-lg border border-border/60 bg-card p-5">
            <PlayCircle className="h-5 w-5 text-primary" />
            <h3 className="mt-3 font-semibold">Cómo se consiguen</h3>
            <p className="mt-2 text-sm leading-6 text-muted-foreground">
              Comprando paquetes, con la recompensa diaria, viendo anuncios
              opcionales, completando libros y en eventos especiales.
            </p>
          </article>
        </div>
        <p className="mt-4 text-xs text-muted-foreground">
          Las CharCoins son independientes de la membresía Premium: una mejora tu
          experiencia de lectura, las otras desbloquean contenido puntual.
        </p>
      </section>
    </div>
  );
}

function BalanceCard({ icon: Icon, label, value, tone }: { icon: typeof Coins; label: string; value: number | string; tone: "primary" | "emerald" }) {
  return (
    <div className="rounded-lg border border-border/60 bg-card p-6">
      <p className="flex items-center gap-2 text-sm text-muted-foreground">
        <Icon className={`h-4 w-4 ${tone === "primary" ? "text-primary" : "text-emerald-500"}`} /> {label}
      </p>
      <p className="mt-2 font-serif text-4xl font-bold">{value}</p>
    </div>
  );
}

function RewardRow({
  icon: Icon,
  title,
  detail,
  action,
}: {
  icon: typeof Coins;
  title: string;
  detail: string;
  action: ReactNode;
}) {
  return (
    <div className="flex items-center justify-between gap-3 rounded-lg border border-border/50 bg-background/60 px-4 py-3">
      <div className="flex min-w-0 items-start gap-3">
        <span className="mt-0.5 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md border border-border/60 bg-card">
          <Icon className="h-4 w-4 text-primary" />
        </span>
        <div className="min-w-0">
          <p className="text-sm font-semibold">{title}</p>
          <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">{detail}</p>
        </div>
      </div>
      {action && <div className="shrink-0">{action}</div>}
    </div>
  );
}
