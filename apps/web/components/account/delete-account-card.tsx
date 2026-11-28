"use client";

import { useId, useState } from "react";
import type { FormEvent } from "react";
import { Loader2, Trash2 } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { accountApi } from "@/lib/api-auth";
import { useAuth } from "@/hooks/use-auth";

type ApiFailure = {
  response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
};

const CONTACT_EMAIL = "charbooklibrary@gmail.com";
const CONFIRM_WORD = "ELIMINAR";

export function DeleteAccountCard({ hasPassword }: { hasPassword: boolean }) {
  const { logout } = useAuth();
  const passwordId = useId();
  const confirmId = useId();
  const [password, setPassword] = useState("");
  const [confirm, setConfirm] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [assisted, setAssisted] = useState<string | null>(null);

  const ready = confirm.trim() === CONFIRM_WORD && (!hasPassword || password.length > 0);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (!ready || busy) return;
    setBusy(true);
    setError(null);
    setAssisted(null);
    try {
      await accountApi.deleteAccount({ confirm: CONFIRM_WORD, ...(hasPassword ? { password } : {}) });
      await logout();
    } catch (e: unknown) {
      const failure = e as ApiFailure;
      if (failure.response?.status === 409) {
        setAssisted(failure.response.data?.message ?? "Esta cuenta requiere un proceso de cierre asistido.");
      } else {
        const errors = failure.response?.data?.errors;
        const first = errors ? Object.values(errors)[0]?.[0] : null;
        setError(first ?? failure.response?.data?.message ?? "No pudimos eliminar tu cuenta. Inténtalo de nuevo.");
      }
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card id="eliminar-cuenta" className="scroll-mt-24 border-destructive/40 p-5">
      <div className="flex items-start gap-3">
        <Trash2 className="mt-0.5 h-5 w-5 shrink-0 text-destructive" aria-hidden />
        <div className="min-w-0 space-y-1">
          <h2 className="text-sm font-semibold">Eliminar mi cuenta</h2>
          <p className="text-xs leading-relaxed text-muted-foreground">
            Borra tu perfil, tu biblioteca, tus reseñas y tus sesiones. No se puede deshacer. Si tienes compras, CharCoins,
            suscripciones o ganancias, la cerramos contigo para resolver antes saldos, retiros y obligaciones fiscales:
            escríbenos a <span className="select-all font-medium text-foreground">{CONTACT_EMAIL}</span>.
          </p>
        </div>
      </div>

      <form onSubmit={submit} className="mt-4 space-y-3">
        {hasPassword && (
          <div className="space-y-1.5">
            <label htmlFor={passwordId} className="text-xs font-medium">Tu contraseña</label>
            <input
              id={passwordId}
              type="password"
              autoComplete="current-password"
              value={password}
              onChange={(event) => setPassword(event.target.value)}
              className="h-9 w-full rounded-md border border-border/60 bg-background px-3 text-sm outline-none focus-visible:border-destructive/50 focus-visible:ring-2 focus-visible:ring-destructive/30"
            />
          </div>
        )}
        <div className="space-y-1.5">
          <label htmlFor={confirmId} className="text-xs font-medium">
            Escribe <span className="font-mono">{CONFIRM_WORD}</span> para confirmar
          </label>
          <input
            id={confirmId}
            value={confirm}
            onChange={(event) => setConfirm(event.target.value)}
            autoComplete="off"
            className="h-9 w-full rounded-md border border-border/60 bg-background px-3 text-sm outline-none focus-visible:border-destructive/50 focus-visible:ring-2 focus-visible:ring-destructive/30"
          />
        </div>

        {error && <p role="alert" className="text-xs text-destructive">{error}</p>}
        {assisted && (
          <p role="alert" className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-xs leading-relaxed text-amber-700 dark:text-amber-300">
            {assisted} Escríbenos desde el correo de tu cuenta a{" "}
            <span className="select-all font-medium">{CONTACT_EMAIL}</span> y la cerramos contigo.
          </p>
        )}

        <Button type="submit" variant="destructive" size="sm" disabled={!ready || busy}>
          {busy ? <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden /> : <Trash2 className="mr-2 h-4 w-4" aria-hidden />}
          Eliminar mi cuenta definitivamente
        </Button>
      </form>
    </Card>
  );
}
