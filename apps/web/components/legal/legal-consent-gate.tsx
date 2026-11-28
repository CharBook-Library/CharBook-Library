"use client";

import { useEffect, useState, useSyncExternalStore } from "react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Loader2, ShieldCheck } from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { apiClient } from "@/lib/api-client";
import { useAuth } from "@/hooks/use-auth";
import {
  LEGAL_REQUIRED_EVENT,
  OPEN_LEGAL_DIALOG_EVENT,
  clearLegalPrefs,
  deferSignup,
  hasDeferredSignup,
  isLegalPath,
  legalStatusQuery,
  setLegalDialogOpen,
  subscribeLegalPrefs,
} from "@/lib/legal-prompt";

type ApiError = { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };
type Reason = "required" | "manual";

export function LegalConsentGate() {
  const { user } = useAuth();
  const pathname = usePathname();
  const queryClient = useQueryClient();
  const userId = user?.id;
  const pending = user?.legal_pending ?? [];
  const hasPending = pending.length > 0;

  const deferred = useSyncExternalStore(
    subscribeLegalPrefs,
    () => (userId ? hasDeferredSignup(userId) : false),
    () => false,
  );
  const [reason, setReason] = useState<Reason | null>(null);
  const [terms, setTerms] = useState(false);
  const [privacy, setPrivacy] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const status = useQuery({ ...legalStatusQuery(userId), enabled: hasPending && userId !== undefined, staleTime: 0 });

  useEffect(() => {
    const required = () => {
      setReason("required");
      void queryClient.invalidateQueries({ queryKey: ["auth", "user"] });
    };
    const manual = () => setReason("manual");
    window.addEventListener(LEGAL_REQUIRED_EVENT, required);
    window.addEventListener(OPEN_LEGAL_DIALOG_EVENT, manual);
    return () => {
      window.removeEventListener(LEGAL_REQUIRED_EVENT, required);
      window.removeEventListener(OPEN_LEGAL_DIALOG_EVENT, manual);
    };
  }, [queryClient]);

  const signup = user?.legal_first_time === true && !deferred && !isLegalPath(pathname);
  const open = hasPending && status.data !== undefined && (reason !== null || signup);

  useEffect(() => {
    setLegalDialogOpen(open);
    return () => setLegalDialogOpen(false);
  }, [open]);

  if (!open) return null;

  const firstTime = status.data?.first_time ?? user?.legal_first_time ?? true;
  const needs = (item: "terms" | "privacy") => pending.includes(item);
  const ready = (!needs("terms") || terms) && (!needs("privacy") || privacy);
  const summaries = status.data?.summaries ?? {};

  const description =
    reason === "required"
      ? firstTime
        ? "Para continuar necesitamos que los aceptes. Solo te lo pedimos esta vez."
        : "Para continuar necesitamos que aceptes los cambios."
      : firstTime
        ? "Solo te lo pedimos esta vez. Puedes leer cada documento antes de aceptar."
        : "Revisa los cambios. Los documentos se abren en una pestaña nueva.";

  const dismiss = () => {
    if (busy) return;
    if (signup && userId) deferSignup(userId);
    setReason(null);
    setError(null);
  };

  const submit = async () => {
    if (!ready || busy) return;
    setBusy(true);
    setError(null);
    try {
      await apiClient.post("/me/legal/accept", {
        documents: pending,
        accept_terms: terms,
        acknowledge_privacy: privacy,
        source: "web.legal_dialog",
      });
      await queryClient.invalidateQueries({ queryKey: ["auth", "user"] });
      if (userId) clearLegalPrefs(userId);
      setReason(null);
      toast.success("Listo. Guardamos tu aceptación.");
    } catch (e: unknown) {
      const apiError = e as ApiError;
      const first = apiError.response?.data?.errors ? Object.values(apiError.response.data.errors)[0]?.[0] : null;
      setError(first ?? apiError.response?.data?.message ?? "No pudimos guardar tu respuesta. Inténtalo de nuevo.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(next) => { if (!next) dismiss(); }}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <ShieldCheck className="h-5 w-5 text-primary" aria-hidden />
            {firstTime ? "Antes de usar tu cuenta" : "Actualizamos nuestros documentos"}
          </DialogTitle>
          <DialogDescription>{description}</DialogDescription>
        </DialogHeader>

        {!firstTime && Object.keys(summaries).length > 0 && (
          <ul className="space-y-1.5 rounded-lg border border-border/60 bg-muted/30 p-3 text-xs leading-relaxed text-muted-foreground">
            {Object.entries(summaries).map(([key, summary]) => (
              <li key={key}>
                <span className="font-medium text-foreground">{key === "terms" ? "Términos" : "Aviso de Privacidad"}:</span> {summary}
              </li>
            ))}
          </ul>
        )}

        <div className="space-y-2.5">
          {needs("terms") && (
            <label className="flex cursor-pointer items-start gap-2.5 text-sm">
              <input type="checkbox" className="mt-0.5 h-4 w-4 shrink-0 accent-primary" checked={terms} onChange={(e) => setTerms(e.target.checked)} />
              <span>
                Acepto los{" "}
                <Link href="/terminos" target="_blank" className="font-medium text-primary underline">
                  Términos y Condiciones
                </Link>
                .
              </span>
            </label>
          )}
          {needs("privacy") && (
            <label className="flex cursor-pointer items-start gap-2.5 text-sm">
              <input type="checkbox" className="mt-0.5 h-4 w-4 shrink-0 accent-primary" checked={privacy} onChange={(e) => setPrivacy(e.target.checked)} />
              <span>
                Leí el{" "}
                <Link href="/privacidad" target="_blank" className="font-medium text-primary underline">
                  Aviso de Privacidad
                </Link>{" "}
                y sé cómo se usan mis datos.
              </span>
            </label>
          )}
        </div>

        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}

        {!firstTime && (
          <p className="text-xs leading-relaxed text-muted-foreground">
            ¿No estás de acuerdo? Puedes{" "}
            <Link href="/ajustes/suscripciones" className="font-medium text-primary underline">cancelar tu plan</Link>{" "}
            o{" "}
            <Link href="/ajustes/seguridad#eliminar-cuenta" className="font-medium text-primary underline">eliminar tu cuenta</Link>{" "}
            sin aceptar los cambios.
          </p>
        )}

        <DialogFooter className="gap-2 sm:gap-0">
          <Button variant="ghost" onClick={dismiss} disabled={busy}>Ahora no</Button>
          <Button onClick={submit} disabled={!ready || busy}>
            {busy && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden />}
            Aceptar y continuar
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
