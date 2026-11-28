"use client";

import { useState } from "react";
import type { ComponentType } from "react";
import Link from "next/link";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { BookText, Clock, Coins, Gem, Gift, Info, Loader2, Save } from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ChapterMonetizationEditor } from "@/components/studio/chapter-monetization-editor";
import { chaptersApi } from "@/lib/api-creator";
import { monetizationApi, type CreatorWalletInfo } from "@/lib/api-monetization";
import { cn } from "@/lib/utils";
import type { WorkMonetization } from "@/lib/types";

type WorkFormat = "serie" | "libro_completo" | "comic";
type ApiError = { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };

interface WorkMonetizationEditorProps {
  workId: number;
  workFormat: WorkFormat;
  workCoinPrice: number;
  monetization: WorkMonetization | null;
  inUnlimitedCatalog: boolean;
  onSaved: () => void;
}

export function WorkMonetizationEditor({
  workId,
  workFormat,
  workCoinPrice,
  monetization,
  inUnlimitedCatalog,
  onSaved,
}: WorkMonetizationEditorProps) {
  const { data: wallet } = useQuery({
    queryKey: ["creator-wallet"],
    queryFn: () => monetizationApi.creator.wallet(),
    staleTime: 60_000,
  });

  return (
    <div className="space-y-5">
      <CommissionSummary wallet={wallet} />

      {workFormat === "libro_completo" ? (
        <CompleteBookPricing
          key={`${workCoinPrice}:${monetization?.free_chapters ?? 0}`}
          workId={workId}
          initialPrice={workCoinPrice}
          initialFreeChapters={Number(monetization?.free_chapters ?? 0)}
          wallet={wallet}
          onSaved={onSaved}
        />
      ) : (
        <>
          <WaitForFreeCard
            key={`${monetization?.wait_unlock_enabled}:${monetization?.wait_unlock_hours}`}
            workId={workId}
            monetization={monetization}
            wallet={wallet}
            onSaved={onSaved}
          />
          <ChapterMonetizationEditor
            workId={workId}
            initialMonetization={monetization}
            initialInUnlimitedCatalog={inUnlimitedCatalog}
            pricingRules={wallet?.pricing_rules}
            onSaved={onSaved}
          />
        </>
      )}
    </div>
  );
}

function CommissionSummary({ wallet }: { wallet?: CreatorWalletInfo }) {
  const share = wallet?.revenue_share_pct ?? 70;
  const fee = wallet?.platform_fee_pct ?? 100 - share;
  const holdDays = wallet?.payout_rules.hold_days ?? 7;

  return (
    <section className="rounded-lg border border-border/60 bg-card p-5">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
          <h2 className="flex items-center gap-2 font-serif text-xl font-bold leading-tight">
            <Coins className="h-5 w-5 text-primary" /> ¿Gratis o de pago?
          </h2>
          <p className="mt-1 max-w-2xl text-sm leading-relaxed text-muted-foreground">
            Tú decides. Si tu obra es de pago, tú pones el precio. De lo que de verdad entra por cada venta
            (después de la comisión del pago con tarjeta y del IVA) recibes el {share}% y CharBook se queda
            con el {fee}% para los servidores y la protección contra fraudes. Lo que ganas se guarda como
            CharGemas.
          </p>
        </div>
        <div className="flex shrink-0 gap-2">
          <ShareStat label="Para ti" value={`${share}%`} highlight />
          <ShareStat label="Comisión CharBook" value={`${fee}%`} />
        </div>
      </div>
      <p className="mt-3 text-xs leading-relaxed text-muted-foreground">
        Si un suscriptor Premium o Plus lee tu obra de pago, también ganas: se paga con su suscripción.
        Cada ganancia queda disponible {holdDays} días después (protección contra reembolsos) y la cobras
        en tu cuenta bancaria desde{" "}
        <Link href="/studio/monetizacion" className="font-medium text-primary hover:underline">
          Monetización
        </Link>
        .
      </p>
    </section>
  );
}

function ShareStat({ label, value, highlight }: { label: string; value: string; highlight?: boolean }) {
  return (
    <div
      className={cn(
        "min-w-28 rounded-lg border px-4 py-2 text-center",
        highlight ? "border-primary/40 bg-primary/10" : "border-border/60 bg-background",
      )}
    >
      <p className="text-[11px] text-muted-foreground">{label}</p>
      <p className={cn("font-serif text-2xl font-bold tabular-nums", highlight && "text-primary")}>{value}</p>
    </div>
  );
}

function CompleteBookPricing({
  workId,
  initialPrice,
  initialFreeChapters,
  wallet,
  onSaved,
}: {
  workId: number;
  initialPrice: number;
  initialFreeChapters: number;
  wallet?: CreatorWalletInfo;
  onSaved: () => void;
}) {
  const queryClient = useQueryClient();
  const rules = wallet?.pricing_rules;
  const min = rules?.work_min_price ?? 50;
  const max = rules?.work_max_price ?? 1500;
  const recMin = rules?.work_recommended_min ?? 200;
  const recMax = rules?.work_recommended_max ?? 500;
  const picks = Array.from(new Set([recMin, Math.round((recMin + recMax) / 2 / 10) * 10, recMax]));

  const [paid, setPaid] = useState(initialPrice > 0);
  const [price, setPrice] = useState(initialPrice > 0 ? initialPrice : recMin);
  const [freeChapters, setFreeChapters] = useState(initialFreeChapters);
  const { data: chapters = [] } = useQuery({
    queryKey: ["chapters", workId],
    queryFn: () => chaptersApi.list(workId),
  });

  const valid = !paid || (Number.isInteger(price) && price >= min && price <= max);

  const save = useMutation({
    mutationFn: () =>
      monetizationApi.creator.updateWorkMonetization(workId, {
        work_coin_price: paid ? price : 0,
        ...(chapters.length > 0 ? { free_chapters: freeChapters } : {}),
      }),
    onSuccess: () => {
      toast.success(paid ? "Listo: tu obra ya es de pago" : "Listo: tu obra es gratuita");
      queryClient.invalidateQueries({ queryKey: ["work", workId] });
      onSaved();
    },
    onError: (error: ApiError) => {
      toast.error(firstError(error) ?? "No se pudo guardar el precio");
    },
  });

  return (
    <section className="rounded-lg border border-border/60 bg-card p-5">
      <h3 className="flex items-center gap-2 text-sm font-medium">
        <BookText className="h-4 w-4 text-primary" /> Precio de la obra completa
      </h3>
      <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
        Los libros completos se venden con un solo precio: el lector paga una vez y la obra queda en su
        biblioteca para siempre.
      </p>

      <div className="mt-4 grid gap-3 sm:grid-cols-2">
        <ModeCard
          active={!paid}
          icon={Gift}
          title="Gratis"
          text="Cualquier lector puede leerla completa sin pagar."
          onClick={() => setPaid(false)}
        />
        <ModeCard
          active={paid}
          icon={Coins}
          title="De pago"
          text="Tú pones el precio y recibes tu parte de cada venta."
          onClick={() => setPaid(true)}
        />
      </div>

      {paid && (
        <div className="mt-5 grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(260px,320px)]">
          <div>
            <label className="block">
              <span className="text-xs font-medium">Precio en CharCoins</span>
              <Input
                type="number"
                inputMode="numeric"
                min={min}
                max={max}
                value={Number.isFinite(price) ? price : ""}
                onChange={(event) => setPrice(Number.parseInt(event.target.value, 10))}
                className="mt-1 max-w-48"
              />
            </label>
            <div className="mt-3 flex flex-wrap gap-2">
              {picks.map((pick) => (
                <Button
                  key={pick}
                  type="button"
                  size="sm"
                  variant={price === pick ? "default" : "outline"}
                  onClick={() => setPrice(pick)}
                >
                  {pick} CharCoins
                </Button>
              ))}
            </div>
            <p className="mt-3 text-xs leading-relaxed text-muted-foreground">
              Recomendado: {recMin}–{recMax} CharCoins (≈ {formatMoney(readerUsd(recMin, wallet), "usd")} –{" "}
              {formatMoney(readerUsd(recMax, wallet), "usd")}), un rango cómodo para lectores de Latinoamérica.
              Puedes elegir entre {min} y {max}.
            </p>
            {!valid && (
              <p className="mt-2 text-xs font-medium text-destructive">
                El precio debe ser un número entre {min} y {max} CharCoins.
              </p>
            )}

            {chapters.length > 0 && (
              <label className="mt-5 block">
                <span className="text-xs font-medium">Capítulos de muestra gratis</span>
                <Input
                  type="number"
                  min={0}
                  max={chapters.length}
                  value={freeChapters}
                  onChange={(event) =>
                    setFreeChapters(Math.min(chapters.length, Math.max(0, Number.parseInt(event.target.value, 10) || 0)))
                  }
                  className="mt-1 max-w-32"
                />
                <span className="mt-1 block text-xs text-muted-foreground">
                  Los primeros capítulos que cualquiera puede leer antes de comprar.
                </span>
              </label>
            )}
          </div>

          <EarningsBox coins={valid ? price : 0} wallet={wallet} label="Por cada venta" />
        </div>
      )}

      {paid && (
        <ul className="mt-5 space-y-1.5 rounded-lg border border-border/60 bg-background p-3 text-xs leading-relaxed text-muted-foreground">
          <Note>El lector puede pagar hasta la mitad con monedas gratis (de anuncios y recompensas); esa parte no genera ganancias.</Note>
          <Note>Por ahora, los lectores con Premium o Premium Plus también pueden leerla como parte de su suscripción.</Note>
          <Note>Solo quien la compra puede descargarla, y solo si tienes las descargas activadas.</Note>
        </ul>
      )}

      <div className="mt-5 flex justify-end">
        <Button onClick={() => save.mutate()} disabled={!valid || save.isPending}>
          {save.isPending ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Save className="h-3.5 w-3.5" />}
          Guardar precio
        </Button>
      </div>
    </section>
  );
}

function WaitForFreeCard({
  workId,
  monetization,
  wallet,
  onSaved,
}: {
  workId: number;
  monetization: WorkMonetization | null;
  wallet?: CreatorWalletInfo;
  onSaved: () => void;
}) {
  const options = wallet?.pricing_rules.wait_hours_options ?? [24, 48, 72];
  const [enabled, setEnabled] = useState<boolean>(
    monetization?.wait_unlock_enabled ?? wallet?.pricing_rules.wait_default_enabled ?? true,
  );
  const [hours, setHours] = useState<number>(
    monetization?.wait_unlock_hours ?? wallet?.pricing_rules.wait_default_hours ?? 48,
  );
  const safeHours = options.includes(hours) ? hours : 48;

  const save = useMutation({
    mutationFn: () =>
      monetizationApi.creator.updateWorkMonetization(workId, {
        wait_unlock_enabled: enabled,
        wait_unlock_hours: safeHours,
      }),
    onSuccess: () => {
      toast.success(enabled ? `Lectura gratis tras ${safeHours} h activada` : "Lectura gratis por espera desactivada");
      onSaved();
    },
    onError: (error: ApiError) => {
      toast.error(firstError(error) ?? "No se pudo guardar la espera");
    },
  });

  return (
    <section className="rounded-lg border border-border/60 bg-card p-5">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
          <h3 className="flex items-center gap-2 text-sm font-medium">
            <Clock className="h-4 w-4 text-primary" /> Leer gratis esperando
          </h3>
          <p className="mt-1 max-w-2xl text-xs leading-relaxed text-muted-foreground">
            Si está activado, el lector puede esperar unas horas por cada capítulo de pago y leerlo gratis.
            Atrae a más lectores; quien no quiere esperar paga. Si lo desactivas, solo podrán leerlos pagando
            o con Premium.
          </p>
        </div>
        <label className="flex shrink-0 cursor-pointer items-center gap-2 text-sm font-medium">
          <input
            type="checkbox"
            checked={enabled}
            onChange={(event) => setEnabled(event.target.checked)}
            className="h-4 w-4"
          />
          {enabled ? "Activado" : "Desactivado"}
        </label>
      </div>

      <div className="mt-4 flex flex-wrap items-center gap-2">
        {options.map((option) => (
          <Button
            key={option}
            type="button"
            size="sm"
            variant={safeHours === option ? "default" : "outline"}
            disabled={!enabled}
            onClick={() => setHours(option)}
          >
            {option} horas
          </Button>
        ))}
        <Button className="ml-auto" size="sm" onClick={() => save.mutate()} disabled={save.isPending}>
          {save.isPending ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Save className="h-3.5 w-3.5" />}
          Guardar espera
        </Button>
      </div>
    </section>
  );
}

export function EarningsBox({ coins, wallet, label }: { coins: number; wallet?: CreatorWalletInfo; label: string }) {
  const paidUsd = readerUsd(coins, wallet);
  const netUsd = netCoinsUsd(coins, wallet);
  const earnUsd = creatorUsd(coins, wallet);
  const gems = Math.floor(earnUsd / (wallet?.pricing_rules.usd_per_gem || 0.01) + 1e-9);
  const currency = wallet?.settlement.currency ?? "mxn";
  const rate = wallet?.settlement.exchange_rate ?? null;

  return (
    <div className="rounded-lg border border-primary/30 bg-primary/5 p-4">
      <p className="text-xs font-medium text-muted-foreground">{label}</p>
      <dl className="mt-3 space-y-2 text-sm">
        <div className="flex items-baseline justify-between gap-3">
          <dt className="text-muted-foreground">El lector paga</dt>
          <dd className="font-medium tabular-nums">≈ {formatMoney(paidUsd, "usd")}</dd>
        </div>
        <div className="flex items-baseline justify-between gap-3">
          <dt className="text-muted-foreground">Pago con tarjeta e IVA</dt>
          <dd className="tabular-nums text-muted-foreground">≈ {formatMoney(Math.max(0, paidUsd - netUsd), "usd")}</dd>
        </div>
        <div className="flex items-baseline justify-between gap-3">
          <dt className="text-muted-foreground">Comisión CharBook</dt>
          <dd className="tabular-nums text-muted-foreground">≈ {formatMoney(Math.max(0, netUsd - earnUsd), "usd")}</dd>
        </div>
        <div className="flex items-baseline justify-between gap-3 border-t border-border/60 pt-2">
          <dt className="font-medium">Tú recibes</dt>
          <dd className="flex items-center gap-1.5 font-serif text-xl font-bold tabular-nums text-violet-600 dark:text-violet-400">
            <Gem className="h-4 w-4" aria-hidden /> {wallet ? `≈ ${gems.toLocaleString("es-MX")} CharGemas` : "…"}
          </dd>
        </div>
        {wallet && (
          <p className="text-right text-xs text-muted-foreground">
            ≈ {formatMoney(earnUsd, "usd")}
            {rate && currency !== "usd" ? ` · ≈ ${formatMoney(earnUsd * rate, currency)}` : ""}
          </p>
        )}
      </dl>
    </div>
  );
}

function ModeCard({
  active,
  icon: Icon,
  title,
  text,
  onClick,
}: {
  active: boolean;
  icon: ComponentType<{ className?: string }>;
  title: string;
  text: string;
  onClick: () => void;
}) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-pressed={active}
      className={cn(
        "flex items-start gap-3 rounded-lg border p-4 text-left transition-colors",
        active ? "border-primary/60 bg-primary/10" : "border-border/60 bg-background hover:border-primary/30",
      )}
    >
      <Icon className={cn("mt-0.5 h-5 w-5 shrink-0", active ? "text-primary" : "text-muted-foreground")} />
      <span>
        <span className="block text-sm font-semibold">{title}</span>
        <span className="mt-0.5 block text-xs leading-relaxed text-muted-foreground">{text}</span>
      </span>
    </button>
  );
}

function Note({ children }: { children: React.ReactNode }) {
  return (
    <li className="flex gap-2">
      <Info className="mt-0.5 h-3.5 w-3.5 shrink-0 text-primary" />
      <span>{children}</span>
    </li>
  );
}

function readerUsd(coins: number, wallet?: CreatorWalletInfo) {
  return coins * (wallet?.pricing_rules.usd_per_coin ?? 0.0099);
}

function netCoinsUsd(coins: number, wallet?: CreatorWalletInfo) {
  return coins * (wallet?.pricing_rules.net_usd_per_coin ?? 0);
}

function creatorUsd(coins: number, wallet?: CreatorWalletInfo) {
  return (netCoinsUsd(coins, wallet) * (wallet?.revenue_share_pct ?? 70)) / 100;
}

export function formatMoney(amount: number, currency: string) {
  return `$${(Number.isFinite(amount) ? amount : 0).toFixed(2)} ${currency.toUpperCase()}`;
}

function firstError(error: ApiError): string | undefined {
  const errors = error.response?.data?.errors;
  if (errors) {
    const first = Object.values(errors).flat()[0];
    if (first) return String(first);
  }
  return error.response?.data?.message;
}
