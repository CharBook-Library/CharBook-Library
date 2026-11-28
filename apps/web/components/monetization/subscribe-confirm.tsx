"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { Loader2, ShieldCheck } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { monetizationApi, type PlansInfo } from "@/lib/api-monetization";

type Plan = "premium" | "premium_plus";
type ApiError = { response?: { status?: number; data?: { message?: string } } };

const PLAN_NAMES: Record<Plan, string> = { premium: "Premium", premium_plus: "Premium Plus" };

export function SubscribeConfirm({
  plan,
  onClose,
  loginHref = "/login?next=/premium",
}: {
  plan: Plan | null;
  onClose: () => void;
  loginHref?: string;
}) {
  const [plans, setPlans] = useState<PlansInfo | null>(null);
  const [accepted, setAccepted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [needsLogin, setNeedsLogin] = useState(false);

  useEffect(() => {
    if (!plan) return;
    monetizationApi.plans().then(setPlans).catch(() => setPlans(null));
  }, [plan]);

  const price = plan && plans ? (plan === "premium" ? plans.premium.price_usd : plans.premium_plus.price_usd) : null;
  const priceText = price !== null ? `US$${price.toFixed(2)}` : null;

  const confirm = async () => {
    if (!plan || !accepted || busy || priceText === null) return;
    setBusy(true);
    setError(null);
    try {
      const { url } = await monetizationApi.checkout({ plan, accept_recurring: true, consent_source: "web.subscribe_confirm" });
      window.location.assign(url);
    } catch (e: unknown) {
      const apiError = e as ApiError;
      if (apiError?.response?.status === 401) {
        setNeedsLogin(true);
      } else {
        setError(apiError?.response?.data?.message ?? "No se pudo abrir el pago. Inténtalo de nuevo.");
      }
      setBusy(false);
    }
  };

  return (
    <Dialog open={plan !== null} onOpenChange={(open) => { if (!open && !busy) onClose(); }}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Confirma tu suscripción a {plan ? PLAN_NAMES[plan] : ""}</DialogTitle>
          <DialogDescription>Revisa el cobro antes de ir al pago seguro de Stripe.</DialogDescription>
        </DialogHeader>

        {priceText === null ? (
          <p className="text-sm text-muted-foreground">Cargando el precio…</p>
        ) : (
          <ul className="space-y-2 text-sm leading-relaxed text-foreground/90">
            <li><strong>{priceText} al mes</strong>, en dólares. Tu banco puede convertirlo a tu moneda.</li>
            <li>Se cobra hoy y después cada mes en la misma fecha, hasta que canceles.</li>
            <li>Te avisamos por correo al menos 5 días antes de cada renovación.</li>
            <li>
              Cancela cuando quieras en <strong>Ajustes → Suscripciones</strong>. Conservas los beneficios hasta el final
              del mes ya pagado.
            </li>
            <li>
              Los meses ya iniciados no se reembolsan, salvo lo que diga la ley. Detalles en los{" "}
              <Link href="/terminos#reembolsos" className="text-primary underline" target="_blank">
                Términos
              </Link>
              .
            </li>
          </ul>
        )}

        <label className="mt-1 flex cursor-pointer items-start gap-2.5 rounded-lg border border-border/60 bg-muted/30 p-3 text-sm">
          <input
            type="checkbox"
            className="mt-0.5 h-4 w-4 shrink-0 accent-primary"
            checked={accepted}
            onChange={(event) => setAccepted(event.target.checked)}
            disabled={priceText === null}
          />
          <span>
            Acepto el cobro automático de {priceText ?? "el precio indicado"} cada mes hasta que cancele.
          </span>
        </label>

        {needsLogin && (
          <p role="alert" className="text-sm text-destructive">
            Inicia sesión para suscribirte.{" "}
            <Link href={loginHref} className="font-medium underline">Iniciar sesión</Link>
          </p>
        )}
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}

        <DialogFooter className="gap-2 sm:gap-0">
          <Button variant="outline" onClick={onClose} disabled={busy}>Cancelar</Button>
          <Button onClick={confirm} disabled={!accepted || busy || priceText === null}>
            {busy ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <ShieldCheck className="mr-2 h-4 w-4" />}
            Continuar al pago
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
