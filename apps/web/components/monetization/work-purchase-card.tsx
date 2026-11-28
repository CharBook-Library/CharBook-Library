"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { BookOpen, Coins, Loader2, LockKeyhole, RotateCw, ShieldCheck, Sparkles } from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { monetizationApi, type WalletInfo, type WorkAccess } from "@/lib/api-monetization";

type ApiError = { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } };

interface WorkPurchaseCardProps {
  slug: string;
  initialWork?: WorkAccess | null;
}

const ACCESS_LABEL: Partial<Record<WorkAccess["reason"], string>> = {
  free: "Esta obra es gratis.",
  purchased: "Esta obra ya es tuya.",
  subscription: "Incluida en tu suscripción.",
  owner: "Es tu obra.",
  staff: "Tienes acceso como staff.",
};

export function WorkPurchaseCard({ slug, initialWork = null }: WorkPurchaseCardProps) {
  const router = useRouter();
  const [work, setWork] = useState<WorkAccess | null>(initialWork);
  const [wallet, setWallet] = useState<WalletInfo | null>(null);
  const [guest, setGuest] = useState(false);
  const [loading, setLoading] = useState(true);
  const [buying, setBuying] = useState(false);
  const [useReward, setUseReward] = useState(false);
  const attemptKey = useRef<string | null>(null);

  const load = useCallback(async (withAccess: boolean) => {
    setLoading(true);
    const [access, balance] = await Promise.allSettled([
      withAccess ? monetizationApi.bookAccess(slug) : Promise.resolve(null),
      monetizationApi.wallet(),
    ]);
    if (withAccess) {
      setWork(access.status === "fulfilled" ? access.value?.work ?? null : null);
    }
    if (balance.status === "fulfilled") {
      setWallet(balance.value);
      setGuest(false);
    } else {
      const status = (balance.reason as ApiError)?.response?.status;
      setGuest(status === 401);
    }
    setLoading(false);
  }, [slug]);

  const hasInitialWork = initialWork !== null;

  useEffect(() => {
    const timer = window.setTimeout(() => void load(!hasInitialWork), 0);
    return () => window.clearTimeout(timer);
  }, [load, hasInitialWork]);

  const total = work?.pricing.total ?? 0;
  const maxReward = work ? Math.floor((total * work.max_reward_pct) / 100) : 0;
  const rewardToUse = useReward ? Math.min(maxReward, wallet?.reward_balance ?? 0) : 0;
  const premiumNeeded = total - rewardToUse;
  const missing = Math.max(0, premiumNeeded - (wallet?.premium_balance ?? 0));

  const buy = async () => {
    if (!work) return;
    if (!attemptKey.current) {
      attemptKey.current = typeof crypto !== "undefined" && "randomUUID" in crypto
        ? `work-${crypto.randomUUID()}`
        : `work-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    }
    setBuying(true);
    try {
      const res = await monetizationApi.purchaseWork(slug, rewardToUse, total, attemptKey.current);
      setWork(res.work);
      attemptKey.current = null;
      toast.success("¡Listo! La obra ya es tuya.");
      router.refresh();
      void load(true);
    } catch (error: unknown) {
      const apiError = error as ApiError;
      const errors = apiError.response?.data?.errors;
      toast.error(errors ? String(Object.values(errors).flat()[0]) : apiError.response?.data?.message ?? "No se pudo completar la compra.");
      attemptKey.current = null;
      if (errors?.expected_total) void load(true);
    } finally {
      setBuying(false);
    }
  };

  if (loading) {
    return <div className="h-28 w-full max-w-md animate-pulse rounded-lg border border-border/60 bg-card" />;
  }

  if (!work) {
    return (
      <div className="flex w-full max-w-md flex-col gap-3 rounded-lg border border-border/60 bg-card p-4">
        <p className="text-sm text-muted-foreground">No se pudo cargar el precio de esta obra.</p>
        <Button size="sm" variant="outline" className="self-start" onClick={() => void load(true)}>
          <RotateCw className="mr-1.5 h-4 w-4" /> Reintentar
        </Button>
      </div>
    );
  }

  if (work.access) {
    return (
      <div className="flex w-full max-w-md flex-col gap-3 rounded-lg border border-emerald-500/40 bg-emerald-500/5 p-4">
        <p className="flex items-center gap-2 text-sm font-medium">
          <ShieldCheck className="h-4 w-4 text-emerald-500" />
          {ACCESS_LABEL[work.reason] ?? "Ya tienes acceso."}
        </p>
        <div className="flex flex-wrap gap-2">
          <Button asChild size="lg" className="bg-primary text-primary-foreground">
            <Link href={`/leer/${slug}`}>
              <BookOpen className="mr-1.5 h-4 w-4" /> Leer ahora
            </Link>
          </Button>
          {work.reason === "subscription" && (
            <Button size="lg" variant="outline" onClick={() => void buy()} disabled={buying || missing > 0}>
              {buying ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <Coins className="mr-1.5 h-4 w-4" />}
              Comprarla para siempre · {total}
            </Button>
          )}
        </div>
      </div>
    );
  }

  return (
    <div className="w-full max-w-md rounded-lg border border-primary/40 bg-primary/5 p-4">
      <p className="flex items-center gap-2 text-sm font-medium">
        <LockKeyhole className="h-4 w-4 text-primary" /> Obra de pago
      </p>
      <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
        Pagas una vez y queda en tu biblioteca para siempre. La mayor parte del pago va directo al creador.
      </p>

      <div className="mt-3 flex items-baseline gap-2">
        <span className="font-serif text-3xl font-bold tabular-nums">{total}</span>
        <span className="text-sm text-muted-foreground">CharCoins</span>
        {work.pricing.discount_pct > 0 && (
          <span className="text-xs text-muted-foreground line-through">{work.pricing.base}</span>
        )}
      </div>

      {guest ? (
        <Button asChild size="lg" className="mt-3 w-full">
          <Link href={`/login?next=${encodeURIComponent(`/libro/${slug}`)}`}>Inicia sesión para comprar</Link>
        </Button>
      ) : (
        <>
          {wallet && wallet.reward_balance > 0 && maxReward > 0 && (
            <label className="mt-3 flex cursor-pointer items-center gap-2 text-xs text-muted-foreground">
              <input
                type="checkbox"
                checked={useReward}
                onChange={(event) => setUseReward(event.target.checked)}
                className="h-4 w-4"
              />
              <Sparkles className="h-3.5 w-3.5 text-primary" />
              Usar {Math.min(maxReward, wallet.reward_balance)} monedas gratis (hasta la mitad del precio)
            </label>
          )}

          <p className="mt-3 text-xs text-muted-foreground">
            Tu saldo: <span className="font-medium text-foreground tabular-nums">{wallet?.premium_balance ?? 0}</span> CharCoins
          </p>

          {missing > 0 ? (
            <Button asChild size="lg" className="mt-3 w-full">
              <Link href="/monedas">
                <Coins className="mr-1.5 h-4 w-4" /> Te faltan {missing} CharCoins
              </Link>
            </Button>
          ) : (
            <Button size="lg" className="mt-3 w-full" onClick={() => void buy()} disabled={buying || !wallet}>
              {buying ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <Coins className="mr-1.5 h-4 w-4" />}
              Comprar por {total} CharCoins
            </Button>
          )}
        </>
      )}
    </div>
  );
}
