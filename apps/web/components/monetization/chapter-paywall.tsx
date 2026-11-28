"use client";

import { useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import {
  ArrowLeft, ArrowRight, Check, Clock, Coins, Crown, Lock, PlayCircle, Sparkles, Timer,
} from "lucide-react";
import { Button } from "@/components/ui/button";
import { monetizationApi, type ChapterAccess, type PlansInfo, type WalletInfo, type WorkAccess } from "@/lib/api-monetization";
import { WorkPurchaseCard } from "@/components/monetization/work-purchase-card";
import { SubscribeConfirm } from "@/components/monetization/subscribe-confirm";

type ApiError = { response?: { status?: number; data?: { message?: string } } };

type WalletStatus = "loading" | "ready" | "guest" | "error";

type PaymentQuote = {
  total: number;
  discount: number;
  reward: number;
  premium: number;
  rewardAllowed: number;
  missing: number;
  affordable: boolean;
};

export function ChapterPaywall({ slug, number }: { slug: string; number: number }) {
  const router = useRouter();
  const [wallet, setWallet] = useState<WalletInfo | null>(null);
  const [walletStatus, setWalletStatus] = useState<WalletStatus>("loading");
  const [access, setAccess] = useState<ChapterAccess[] | null>(null);
  const [work, setWork] = useState<WorkAccess | null>(null);
  const [packs, setPacks] = useState<number[]>([3, 5, 10]);
  const [packDiscounts, setPackDiscounts] = useState<Record<string, number>>({});
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [successMsg, setSuccessMsg] = useState<string | null>(null);
  const [waitUntil, setWaitUntil] = useState<string | null>(null);
  const [plans, setPlans] = useState<PlansInfo | null>(null);
  const [confirmPlan, setConfirmPlan] = useState<"premium" | "premium_plus" | null>(null);

  const reload = () =>
    monetizationApi.bookAccess(slug).then((response) => {
      setAccess(response.data);
      setWork(response.work ?? null);
      setPacks(response.monetization?.packs ?? [3, 5, 10]);
      setPackDiscounts(response.monetization?.pack_discount_pct ?? {});
    });

  const refreshWallet = () =>
    monetizationApi
      .wallet()
      .then((info) => {
        setWallet(info);
        setWalletStatus("ready");
      })
      .catch((e: unknown) => {
        setWallet(null);
        setWalletStatus((e as ApiError)?.response?.status === 401 ? "guest" : "error");
      });

  useEffect(() => {
    reload().catch(() => setError("No se pudo cargar el estado del capítulo."));
    void refreshWallet();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [slug]);

  useEffect(() => {
    monetizationApi.plans().then(setPlans).catch(() => setPlans(null));
  }, []);

  const plusGift = plans?.premium_plus.monthly_reward_coins ?? 0;
  const plusGiftFeature = plusGift > 0 ? `${plusGift} CharCoins Reward de regalo al mes` : "Descargas en PDF y EPUB";
  const premiumPriceLabel = plans ? `US$${plans.premium.price_usd.toFixed(2)} al mes` : null;
  const plusPriceLabel = plans ? `US$${plans.premium_plus.price_usd.toFixed(2)} al mes` : null;

  const clicked = useMemo(
    () => access?.find((item) => item.number === number) ?? null,
    [access, number],
  );

  // Lectura secuencial: si este capítulo está bloqueado por uno de pago anterior
  // (la "puerta"), el paywall opera sobre esa puerta — es lo que hay que pagar
  // para avanzar. Al desbloquearla, los capítulos gratis siguientes se abren solos.
  const chapter = useMemo(() => {
    if (clicked?.reason === "locked_sequential" && clicked.gate_chapter_id) {
      return access?.find((c) => c.chapter_id === clicked.gate_chapter_id) ?? clicked;
    }
    return clicked;
  }, [access, clicked]);

  const targetNumber = chapter?.number ?? number;
  const blockedByGate =
    clicked?.reason === "locked_sequential" && chapter?.chapter_id !== clicked?.chapter_id;

  const lockedAhead = useMemo(
    () => (access ?? []).filter((item) => !item.access && item.number >= targetNumber),
    [access, targetNumber],
  );

  // El reloj de la cuenta atrás: del estado local (recién reservado) o del server.
  const deadline = waitUntil ?? chapter?.wait_until ?? null;

  const maxRewardPct = wallet?.reward_limits.max_pct_per_unlock ?? 0;
  const planDiscount = wallet?.unlock_discount_pct ?? 0;
  const adsAvailable = !!wallet?.ads?.available
    && !!wallet?.ads?.test_mode
    && (wallet?.reward_limits.ads_today ?? 0) < (wallet?.reward_limits.ad_daily_cap ?? 0);
  const loginHref = `/login?next=${encodeURIComponent(`/libro/${slug}/capitulo/${number}`)}`;

  const quote = (base: number, earlyAccess: boolean, packDiscount = 0): PaymentQuote => {
    const discount = Math.max(packDiscount, planDiscount);
    const total = Math.max(0, Math.ceil((base * (100 - discount)) / 100));
    const rewardAllowed = earlyAccess ? 0 : Math.floor((total * maxRewardPct) / 100);
    const reward = Math.max(0, Math.min(wallet?.reward_balance ?? 0, rewardAllowed));
    const premium = total - reward;
    const missing = Math.max(0, premium - (wallet?.premium_balance ?? 0));

    return { total, discount, reward, premium, rewardAllowed, missing, affordable: wallet !== null && missing === 0 };
  };

  const basePrice = chapter?.coin_price ?? 0;
  const single = quote(basePrice, !!chapter?.early_access);
  const packQuotes = packs
    .filter((size) => size <= lockedAhead.length)
    .map((size) => {
      const items = lockedAhead.slice(0, size);
      const base = items.reduce((sum, item) => sum + item.coin_price, 0);
      return { size, ...quote(base, items.some((item) => item.early_access), packDiscounts[String(size)] ?? 0) };
    });

  const syncAfterChange = () => Promise.all([reload().catch(() => {}), refreshWallet()]);

  const doUnlockChapter = async () => {
    if (!chapter || !single.affordable) return;
    const unlockedNumber = chapter.number;
    setBusy("chapter");
    setError(null);
    setSuccessMsg(null);
    try {
      await monetizationApi.unlockChapter(chapter.chapter_id, single.reward, crypto.randomUUID(), single.total);
      setSuccessMsg(`Listo: desbloqueaste el capítulo ${unlockedNumber}.`);
      await syncAfterChange();
      router.refresh();
    } catch (e: unknown) {
      setError((e as ApiError)?.response?.data?.message ?? "No se pudo desbloquear. Revisa tu saldo.");
      await syncAfterChange();
    } finally {
      setBusy(null);
    }
  };

  const doStartWait = async () => {
    if (!chapter) return;
    if (walletStatus === "guest") {
      router.push(loginHref);
      return;
    }
    setBusy("wait");
    setError(null);
    try {
      const { unlocks_at } = await monetizationApi.startWaitUnlock(chapter.chapter_id);
      setWaitUntil(unlocks_at);
      reload().catch(() => {});
    } catch (e: unknown) {
      setError((e as ApiError)?.response?.data?.message ?? "No se pudo reservar la espera.");
    } finally {
      setBusy(null);
    }
  };

  const doUnlockPack = async (size: number) => {
    const pack = packQuotes.find((item) => item.size === size);
    if (!pack || !pack.affordable) return;
    setBusy(`pack-${size}`);
    setError(null);
    setSuccessMsg(null);
    try {
      await monetizationApi.unlockPack(slug, size, targetNumber, pack.reward, crypto.randomUUID(), pack.total);
      setSuccessMsg(`Listo: desbloqueaste ${size} capítulos.`);
      await syncAfterChange();
      router.refresh();
    } catch (e: unknown) {
      setError((e as ApiError)?.response?.data?.message ?? "No se pudo desbloquear el pack.");
      await syncAfterChange();
    } finally {
      setBusy(null);
    }
  };

  const goCheckout = (plan: "premium" | "premium_plus") => {
    if (walletStatus === "guest") {
      router.push(loginHref);
      return;
    }
    setError(null);
    setConfirmPlan(plan);
  };

  const watchAd = async () => {
    setBusy("ad");
    setError(null);
    setSuccessMsg(null);
    try {
      const response = await monetizationApi.adSession("between_chapters");
      const granted = response.granted ?? 0;
      const coins = `+${granted} CharCoin${granted === 1 ? "" : "s"} Reward`;
      if (response.dev_confirmed) {
        setSuccessMsg(granted > 0
          ? `Anuncio de prueba: ${coins}. En producción aquí se verá un anuncio real.`
          : "Ya alcanzaste el límite de CharCoins Reward de hoy.");
      } else {
        setSuccessMsg(granted > 0 ? `${coins}.` : "Tu recompensa llegará al terminar el anuncio.");
      }
      await refreshWallet();
    } catch (e: unknown) {
      setError((e as ApiError)?.response?.data?.message ?? "No hay anuncios disponibles ahora.");
    } finally {
      setBusy(null);
    }
  };

  const canWait = !!chapter?.wait_available && !chapter?.early_access;
  const waitHours = chapter?.wait_hours ?? 48;

  if (clicked?.reason === "work_purchase") {
    return (
      <div className="mx-auto flex min-h-[70dvh] max-w-md flex-col justify-center gap-4 px-4 py-12">
        <header className="text-center">
          <span className="inline-flex h-14 w-14 items-center justify-center rounded-2xl border border-primary/25 bg-primary/[0.07]">
            <Lock className="h-6 w-6 text-primary" strokeWidth={1.75} />
          </span>
          <h1 className="mt-4 font-serif text-2xl font-bold">Esta obra se vende completa</h1>
          <p className="mt-2 text-sm text-muted-foreground">
            Cómprala una vez y podrás leer todos sus capítulos cuando quieras.
          </p>
        </header>
        <WorkPurchaseCard slug={slug} initialWork={work} />
        <Link href={`/libro/${slug}`} className="text-center text-xs text-muted-foreground hover:text-foreground">
          Volver a la ficha de la obra
        </Link>
      </div>
    );
  }

  return (
    <div className="relative mx-auto max-w-2xl px-4 pb-12 pt-5 sm:px-6">
      {/* Glow superior muy sutil — nada de degradados recargados */}
      <div
        aria-hidden
        className="pointer-events-none absolute inset-x-0 top-0 h-56 bg-[radial-gradient(60%_100%_at_50%_0%,oklch(0.78_0.13_80_/_0.10),transparent_70%)]"
      />

      <Link
        href={`/libro/${slug}`}
        className="relative inline-flex items-center gap-1.5 rounded-full border border-border/60 bg-card/70 px-3 py-1.5 text-sm text-muted-foreground transition-colors hover:border-primary/40 hover:text-foreground"
      >
        <ArrowLeft className="h-4 w-4" /> Volver a la obra
      </Link>

      <div className="flex min-h-[76dvh] flex-col justify-center pt-6">
        {/* ───── Encabezado ───── */}
        <header className="relative text-center">
          <span className="inline-flex h-14 w-14 items-center justify-center rounded-2xl border border-primary/25 bg-primary/[0.07] shadow-sm">
            <Lock className="h-6 w-6 text-primary" strokeWidth={1.75} />
          </span>
          <p className="mt-5 text-[11px] font-semibold uppercase tracking-[0.22em] text-primary/80">
            Capítulo {targetNumber}
          </p>
          <h1 className="mx-auto mt-2 max-w-md text-balance font-serif text-[1.9rem] font-bold leading-[1.1] tracking-tight sm:text-4xl">
            {chapter?.early_access ? "Acceso anticipado" : "Continúa la historia"}
          </h1>
          <p className="mx-auto mt-3 max-w-sm text-pretty text-sm leading-relaxed text-muted-foreground">
            {chapter?.early_access
              ? "Este capítulo se publica antes para la comunidad Premium Plus. También puedes abrirlo con CharCoins."
              : "Elige cómo seguir leyendo. Lo que desbloquees queda guardado en tu cuenta para siempre."}
          </p>
          {blockedByGate && (
            <p className="mx-auto mt-4 max-w-sm rounded-xl border border-primary/25 bg-primary/[0.06] px-4 py-2.5 text-sm text-foreground/90">
              El capítulo {number} llega más adelante en la historia. Para continuar, desbloquea
              primero el capítulo {targetNumber}.
            </p>
          )}
        </header>

        {/* ───── Opciones ───── */}
        <div className="relative mt-9 space-y-3">
          {/* 1 · Esperar gratis (solo capítulos de pago normales) */}
          {canWait && (
            <WaitOption
              deadline={deadline}
              waitHours={waitHours}
              busy={busy === "wait"}
              disabled={busy !== null}
              onStart={doStartWait}
              onElapsed={() => router.refresh()}
            />
          )}

          {/* 2 · Desbloquear ya con monedas */}
          {!chapter?.early_access ? (
            <CoinOption
              payment={single}
              basePrice={basePrice}
              wallet={wallet}
              walletStatus={walletStatus}
              maxRewardPct={maxRewardPct}
              adsAvailable={adsAvailable}
              loginHref={loginHref}
              busy={busy === "chapter"}
              disabled={!chapter || busy !== null}
              onUnlock={doUnlockChapter}
              onWatchAd={watchAd}
              watchingAd={busy === "ad"}
            />
          ) : (
            <PlanBand
              plus
              title="Desbloquea el acceso anticipado"
              price={plusPriceLabel}
              features={["Lee este capítulo hoy, antes que nadie", "Todo lo de pago, sin bloqueos", plusGiftFeature]}
              cta="Activar Premium Plus"
              busy={busy === "premium_plus"}
              disabled={busy !== null}
              onClick={() => goCheckout("premium_plus")}
            />
          )}

          {/* 3 · Planes — lectura sin límites (upsell sobrio) */}
          <div className="grid gap-3 sm:grid-cols-2">
            <PlanBand
              title="Premium"
              price={premiumPriceLabel}
              features={["Todos los capítulos de pago", "Excepto el acceso anticipado", "Temas y tipografías de lectura"]}
              cta="Ver Premium"
              variant="outline"
              busy={busy === "premium"}
              disabled={busy !== null}
              onClick={() => goCheckout("premium")}
            />
            {!chapter?.early_access && (
              <PlanBand
                plus
                title="Premium Plus"
                price={plusPriceLabel}
                features={["Todo Premium y el acceso anticipado", "Descargas en PDF y EPUB", plusGiftFeature]}
                cta="Ver Plus"
                busy={busy === "premium_plus"}
                disabled={busy !== null}
                onClick={() => goCheckout("premium_plus")}
              />
            )}
          </div>

          {/* 4 · Pack de capítulos (si hay varios bloqueados por delante) */}
          {packQuotes.length > 0 && (
            <div className="rounded-2xl border border-border/60 bg-card/60 p-4">
              <p className="text-sm font-semibold">Avanza varios capítulos</p>
              <p className="mt-0.5 text-xs text-muted-foreground">Desbloquea un tramo completo con descuento.</p>
              <div className="mt-3 grid gap-2 sm:grid-cols-3">
                {packQuotes.map((pack) => (
                  <button
                    key={pack.size}
                    disabled={busy !== null || !pack.affordable}
                    onClick={() => doUnlockPack(pack.size)}
                    className="flex flex-col items-center gap-0.5 rounded-xl border border-border/60 bg-background px-3 py-2.5 transition-colors hover:border-primary/50 hover:bg-primary/[0.04] disabled:opacity-50"
                  >
                    <span className="text-sm font-semibold tabular-nums">+{pack.size} caps.</span>
                    <span className="text-[11px] text-muted-foreground tabular-nums">
                      {pack.total} <Coins className="inline h-3 w-3" />
                      {pack.discount > 0 ? ` · −${pack.discount}%` : ""}
                    </span>
                    {wallet && pack.missing > 0 && (
                      <span className="text-[10px] font-medium text-primary tabular-nums">
                        Faltan {pack.missing} Premium
                      </span>
                    )}
                  </button>
                ))}
              </div>
            </div>
          )}

          {/* 5 · Acciones secundarias */}
          <div className="flex flex-wrap items-center justify-center gap-x-5 gap-y-2 pt-1 text-sm">
            <Link href="/charcoins" className="inline-flex items-center gap-1.5 text-muted-foreground transition-colors hover:text-foreground">
              <Coins className="h-4 w-4" /> Comprar CharCoins
            </Link>
            {!chapter?.early_access && adsAvailable && (
              <>
                <span aria-hidden className="hidden h-3.5 w-px bg-border sm:block" />
                <button
                  onClick={watchAd}
                  disabled={busy !== null}
                  className="inline-flex items-center gap-1.5 text-muted-foreground transition-colors hover:text-foreground disabled:opacity-50"
                >
                  <PlayCircle className="h-4 w-4" /> Ganar monedas con un anuncio
                </button>
              </>
            )}
          </div>
        </div>

        {(successMsg || error) && (
          <div className="relative mt-5">
            {successMsg && <p role="status" className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-2.5 text-center text-sm text-emerald-600 dark:text-emerald-400">{successMsg}</p>}
            {error && <p className="mt-2 rounded-xl border border-destructive/30 bg-destructive/10 px-4 py-2.5 text-center text-sm text-destructive">{error}</p>}
          </div>
        )}
      </div>
      <SubscribeConfirm key={confirmPlan ?? "none"} plan={confirmPlan} onClose={() => setConfirmPlan(null)} loginHref={loginHref} />
    </div>
  );
}

/* ──────────────────────────────────────────────────────────────
 * Esperar para desbloquear (gratis) — oferta o cuenta atrás en vivo
 * ────────────────────────────────────────────────────────────── */
function WaitOption({
  deadline, waitHours, busy, disabled, onStart, onElapsed,
}: {
  deadline: string | null;
  waitHours: number;
  busy: boolean;
  disabled: boolean;
  onStart: () => void;
  onElapsed: () => void;
}) {
  const target = deadline ? new Date(deadline).getTime() : null;
  const [now, setNow] = useState(() => Date.now());

  useEffect(() => {
    if (!target) return;
    const id = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(id);
  }, [target]);

  const remaining = target ? target - now : null;

  // Cuando la cuenta atrás llega a 0, recargamos para entrar al capítulo.
  useEffect(() => {
    if (remaining !== null && remaining <= 0) onElapsed();
  }, [remaining, onElapsed]);

  const active = remaining !== null && remaining > 0;
  const totalMs = waitHours * 3_600_000;
  const progress = active ? Math.min(100, Math.max(0, ((totalMs - remaining!) / totalMs) * 100)) : 0;

  return (
    <article className="overflow-hidden rounded-2xl border border-primary/30 bg-gradient-to-b from-primary/[0.08] to-transparent">
      <div className="p-5">
        <div className="flex items-start gap-3.5">
          <span className="mt-0.5 inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-primary/30 bg-primary/10">
            {active ? <Timer className="h-5 w-5 text-primary" /> : <Clock className="h-5 w-5 text-primary" />}
          </span>
          <div className="min-w-0 flex-1">
            <div className="flex items-center gap-2">
              <h2 className="font-semibold">{active ? "Reservado para ti" : "Espéralo y léelo gratis"}</h2>
              <span className="rounded-full bg-primary/15 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-primary">
                Gratis
              </span>
            </div>
            <p className="mt-1 text-sm leading-relaxed text-muted-foreground">
              {active
                ? "Se desbloquea solo cuando termine la cuenta atrás — aunque cierres la página."
                : `Resérvalo ahora y podrás leerlo gratis en ${humanDuration(waitHours)}. Sin gastar monedas.`}
            </p>

            {active ? (
              <div className="mt-4">
                <Countdown ms={remaining!} />
                <div className="mt-3 h-1.5 w-full overflow-hidden rounded-full bg-primary/15">
                  <div
                    className="h-full rounded-full bg-gradient-to-r from-primary to-amber-400 transition-[width] duration-1000 ease-linear"
                    style={{ width: `${progress}%` }}
                  />
                </div>
              </div>
            ) : (
              <Button className="mt-4" disabled={disabled} onClick={onStart}>
                {busy ? "Reservando…" : "Reservar y esperar"}
                <ArrowRight className="ml-1.5 h-4 w-4" />
              </Button>
            )}
          </div>
        </div>
      </div>
    </article>
  );
}

function Countdown({ ms }: { ms: number }) {
  const total = Math.max(0, Math.floor(ms / 1000));
  const d = Math.floor(total / 86400);
  const h = Math.floor((total % 86400) / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = total % 60;
  const parts = [
    ...(d > 0 ? [{ v: d, label: "días" }] : []),
    { v: h, label: "horas" },
    { v: m, label: "min" },
    { v: s, label: "seg" },
  ];
  return (
    <div className="flex items-center gap-1.5">
      {parts.map((p, i) => (
        <div key={p.label} className="flex items-center gap-1.5">
          <div className="flex min-w-[3.25rem] flex-col items-center rounded-lg border border-border/60 bg-background/80 px-2 py-1.5">
            <span className="font-serif text-2xl font-bold leading-none tabular-nums">
              {String(p.v).padStart(2, "0")}
            </span>
            <span className="mt-1 text-[9px] uppercase tracking-wider text-muted-foreground">{p.label}</span>
          </div>
          {i < parts.length - 1 && <span className="text-lg font-bold text-muted-foreground/40">:</span>}
        </div>
      ))}
    </div>
  );
}

/* ──────────────────────────────────────────────────────────────
 * Desbloquear con monedas
 * ────────────────────────────────────────────────────────────── */
function CoinOption({
  payment, basePrice, wallet, walletStatus, maxRewardPct, adsAvailable, loginHref, busy, disabled, onUnlock, onWatchAd, watchingAd,
}: {
  payment: PaymentQuote;
  basePrice: number;
  wallet: WalletInfo | null;
  walletStatus: WalletStatus;
  maxRewardPct: number;
  adsAvailable: boolean;
  loginHref: string;
  busy: boolean;
  disabled: boolean;
  onUnlock: () => void;
  onWatchAd: () => void;
  watchingAd: boolean;
}) {
  const canEarnMoreReward = adsAvailable && payment.reward < payment.rewardAllowed;
  const buttonLabel = busy
    ? "Desbloqueando…"
    : walletStatus === "loading"
      ? "Cargando saldo…"
      : walletStatus === "error"
        ? "Saldo no disponible"
        : payment.affordable
          ? "Desbloquear"
          : "Saldo insuficiente";

  return (
    <article className="rounded-2xl border border-border/60 bg-card p-5">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div className="flex items-start gap-3.5">
          <span className="mt-0.5 inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-border/70 bg-background">
            <Coins className="h-5 w-5 text-primary" />
          </span>
          <div>
            <h2 className="font-semibold">Desbloquéalo ahora</h2>
            <p className="mt-1 text-sm text-muted-foreground">
              Ábrelo al instante por <span className="font-semibold text-foreground tabular-nums">{payment.total}</span> CharCoins.
              {payment.discount > 0 && payment.total < basePrice && (
                <span className="ml-1 text-xs text-primary tabular-nums">
                  (antes {basePrice}, −{payment.discount}% por tu plan)
                </span>
              )}
            </p>
            {wallet && (
              <p className="mt-0.5 text-xs text-muted-foreground/80">
                Tu saldo: <span className="tabular-nums">{wallet.premium_balance.toLocaleString("es")}</span> Premium
                {" · "}
                <span className="tabular-nums">{wallet.reward_balance.toLocaleString("es")}</span> Reward
              </p>
            )}
            {wallet && payment.affordable && payment.reward > 0 && (
              <p className="mt-0.5 text-xs text-muted-foreground/80 tabular-nums">
                Se usarán {payment.premium} Premium y {payment.reward} Reward.
              </p>
            )}
          </div>
        </div>
        {walletStatus === "guest" ? (
          <Button asChild className="shrink-0">
            <Link href={loginHref}>Inicia sesión para desbloquear</Link>
          </Button>
        ) : (
          <Button className="shrink-0" disabled={disabled || !payment.affordable} onClick={onUnlock}>
            {buttonLabel}
            {payment.affordable && !busy && <ArrowRight className="ml-1.5 h-4 w-4" />}
          </Button>
        )}
      </div>

      {wallet && payment.missing > 0 && (
        <div className="mt-4 rounded-xl border border-primary/30 bg-primary/[0.06] px-4 py-3">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <p className="text-sm font-medium text-primary">
              Te faltan {payment.missing} CharCoin{payment.missing === 1 ? "" : "s"} Premium para este capítulo.
            </p>
            <div className="flex flex-wrap gap-2">
              <Button asChild size="sm" className="h-8">
                <Link href="/charcoins">Comprar</Link>
              </Button>
              {canEarnMoreReward && (
                <Button size="sm" variant="outline" className="h-8" disabled={disabled} onClick={onWatchAd}>
                  {watchingAd ? "…" : "Ver anuncio"}
                </Button>
              )}
            </div>
          </div>
          {payment.rewardAllowed < payment.total && (
            <p className="mt-2 text-xs leading-relaxed text-muted-foreground">
              {payment.rewardAllowed === 0
                ? "Este capítulo solo se puede pagar con CharCoins Premium."
                : `Las CharCoins Reward pagan como máximo el ${maxRewardPct}% de cada capítulo (${payment.rewardAllowed} de ${payment.total}). El resto se paga con CharCoins Premium.`}
            </p>
          )}
        </div>
      )}
    </article>
  );
}

/* ──────────────────────────────────────────────────────────────
 * Banda de plan (Premium / Plus) — upsell con lista de beneficios
 * ────────────────────────────────────────────────────────────── */
function PlanBand({
  title, price, features, cta, plus, variant, busy, disabled, onClick,
}: {
  title: string;
  price?: string | null;
  features: string[];
  cta: string;
  plus?: boolean;
  variant?: "outline";
  busy: boolean;
  disabled: boolean;
  onClick: () => void;
}) {
  return (
    <article className={`relative flex h-full flex-col rounded-2xl border p-5 ${plus ? "border-primary/40 bg-primary/[0.05]" : "border-border/60 bg-card"}`}>
      {plus && (
        <span className="absolute -top-2.5 left-5 rounded-full border border-primary/40 bg-background px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-primary">
          Recomendado
        </span>
      )}
      <div className="flex items-center gap-2">
        {plus ? <Sparkles className="h-4 w-4 text-primary" /> : <Crown className="h-4 w-4 text-primary" />}
        <h2 className="font-semibold">{title}</h2>
      </div>
      {price && (
        <p className="mt-1 text-xs text-muted-foreground">
          {price} · se renueva solo, cancela cuando quieras
        </p>
      )}
      <ul className="mt-3 flex-1 space-y-1.5">
        {features.map((f) => (
          <li key={f} className="flex items-center gap-2 text-sm text-muted-foreground">
            <Check className="h-3.5 w-3.5 shrink-0 text-primary" /> {f}
          </li>
        ))}
      </ul>
      <Button
        variant={variant}
        className={`mt-4 w-full ${plus ? "plus-cta font-semibold" : ""}`}
        disabled={disabled}
        onClick={onClick}
      >
        {busy ? "Redirigiendo…" : cta}
      </Button>
    </article>
  );
}

/** "48 h" → "2 días"; "1" → "1 hora"; "5" → "5 horas". */
function humanDuration(hours: number): string {
  if (hours % 24 === 0) {
    const d = hours / 24;
    return `${d} día${d === 1 ? "" : "s"}`;
  }
  return `${hours} hora${hours === 1 ? "" : "s"}`;
}
