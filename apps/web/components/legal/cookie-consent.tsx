"use client";

import { useEffect, useId, useState, useSyncExternalStore } from "react";
import Link from "next/link";
import { Cookie } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import {
  OPEN_PREFERENCES_EVENT,
  readConsent,
  saveConsent,
  type ConsentMethod,
  type ConsentSource,
  retryPendingConsentSync,
} from "@/lib/cookie-consent";
import { isLegalDialogOpen, subscribeLegalDialog } from "@/lib/legal-prompt";

export function CookieConsent() {
  const [mounted, setMounted] = useState(false);
  const [showBanner, setShowBanner] = useState(false);
  const [preferencesOpen, setPreferencesOpen] = useState(false);
  const [analytics, setAnalytics] = useState(false);
  const [saving, setSaving] = useState(false);
  const measurementId = useId();
  const legalDialogOpen = useSyncExternalStore(subscribeLegalDialog, isLegalDialogOpen, () => false);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      const current = readConsent();
      setMounted(true);
      setShowBanner(current === null);
      setAnalytics(current?.analytics ?? false);
      if (current) void retryPendingConsentSync();
    }, 0);

    const open = () => {
      setAnalytics(readConsent()?.analytics ?? false);
      setPreferencesOpen(true);
    };
    window.addEventListener(OPEN_PREFERENCES_EVENT, open);
    return () => {
      window.clearTimeout(timer);
      window.removeEventListener(OPEN_PREFERENCES_EVENT, open);
    };
  }, []);

  const choose = async (value: boolean, method: ConsentMethod, source: ConsentSource) => {
    setSaving(true);
    await saveConsent(value, method, source);
    setAnalytics(value);
    setShowBanner(false);
    setPreferencesOpen(false);
    setSaving(false);
  };

  const openPreferences = () => {
    setAnalytics(false);
    setPreferencesOpen(true);
  };

  if (!mounted) return null;

  return (
    <>
      {showBanner && !preferencesOpen && !legalDialogOpen && (
        <section
          role="region"
          aria-label="Aviso de cookies"
          className="fixed inset-x-0 bottom-[calc(3.75rem+env(safe-area-inset-bottom))] z-40 border-t border-border/60 bg-card/95 shadow-[0_-8px_24px_-12px_rgba(0,0,0,0.45)] backdrop-blur md:bottom-0 md:z-50"
        >
          <div className="mx-auto flex max-w-7xl items-center gap-2 px-3 py-2 md:gap-3 md:px-6">
            <Cookie className="h-4 w-4 shrink-0 text-primary" aria-hidden />
            <div className="flex min-w-0 flex-1 items-center gap-1.5 text-xs text-muted-foreground md:text-sm">
              <span className="truncate sm:hidden">Usamos cookies.</span>
              <span className="hidden truncate sm:block">
                Usamos cookies necesarias y, si lo permites, una de medición anónima. Sin publicidad.
              </span>
              <button
                type="button"
                onClick={openPreferences}
                disabled={saving}
                className="shrink-0 font-medium text-primary underline-offset-2 hover:underline sm:hidden"
              >
                Detalles
              </button>
              <Link href="/cookies" className="hidden shrink-0 font-medium text-primary underline-offset-2 hover:underline sm:block">
                Política de Cookies
              </Link>
            </div>
            <Button variant="ghost" size="sm" className="hidden h-8 px-2.5 sm:inline-flex" disabled={saving} onClick={openPreferences}>
              Configurar
            </Button>
            <Button variant="outline" size="sm" className="h-8 px-2.5" disabled={saving} onClick={() => choose(false, "reject_optional_button", "web.cookie_banner")}>
              Rechazar
            </Button>
            <Button size="sm" className="h-8 px-2.5" disabled={saving} onClick={() => choose(true, "accept_all_button", "web.cookie_banner")}>
              Aceptar
            </Button>
          </div>
        </section>
      )}

      <Dialog open={preferencesOpen} onOpenChange={(open) => { if (!saving) setPreferencesOpen(open); }}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Preferencias de cookies</DialogTitle>
            <DialogDescription>
              Elige qué permites. Puedes cambiarlo cuando quieras desde «Preferencias de cookies» al final de la página.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-3">
            <div className="flex items-start justify-between gap-4 rounded-lg border border-border/60 p-3">
              <div>
                <p className="text-sm font-medium">Necesarias</p>
                <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                  Mantienen tu sesión, tu idioma, tu progreso de lectura y esta preferencia. Siempre activas.
                </p>
              </div>
              <span className="shrink-0 rounded-full bg-muted px-2.5 py-1 text-xs font-medium text-muted-foreground">
                Siempre activas
              </span>
            </div>

            <label htmlFor={measurementId} className="flex cursor-pointer items-start justify-between gap-4 rounded-lg border border-border/60 p-3">
              <span>
                <span className="block text-sm font-medium">Medición</span>
                <span className="mt-0.5 block text-xs leading-relaxed text-muted-foreground">
                  Un identificador anónimo en tu navegador para contar lectores únicos por obra y visitantes en línea. No
                  se comparte con nadie.
                </span>
              </span>
              <input
                id={measurementId}
                type="checkbox"
                role="switch"
                aria-checked={analytics}
                className="mt-1 h-5 w-5 shrink-0 accent-primary"
                checked={analytics}
                onChange={(event) => setAnalytics(event.target.checked)}
              />
            </label>

            <p className="text-xs text-muted-foreground">
              Publicidad: no usamos cookies de publicidad.{" "}
              <Link href="/cookies" className="text-primary underline-offset-2 hover:underline">Ver la lista completa</Link>
            </p>
          </div>

          <DialogFooter className="gap-2 sm:gap-0">
            <Button variant="outline" disabled={saving} onClick={() => choose(false, "reject_optional_button", "web.cookie_settings")}>
              Rechazar opcionales
            </Button>
            <Button disabled={saving} onClick={() => choose(analytics, "save_preferences_button", "web.cookie_settings")}>
              Guardar preferencias
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
