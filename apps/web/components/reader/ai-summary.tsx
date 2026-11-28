"use client";

import { useEffect, useRef, useState, type CSSProperties, type ReactNode } from "react";
import { BookOpenText, Clock, Loader2, RotateCcw, Sparkles } from "lucide-react";
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { Skeleton } from "@/components/ui/skeleton";
import { FeatureLock } from "@/components/premium/feature-gate";
import { PlusBadge } from "@/components/premium/plus-badge";
import { useEntitlements } from "@/hooks/use-entitlements";
import { summariesApi, type SummaryResponse, type SummaryScope } from "@/lib/api-summaries";
import { cn } from "@/lib/utils";

export type SummaryTarget =
  | { kind: "chapter"; slug: string; number: number }
  | { kind: "epub"; slug: string; getIndex: () => number | null };

type View =
  | { phase: "idle" }
  | { phase: "loading"; scope: SummaryScope }
  | { phase: "ready"; scope: SummaryScope; text: string }
  | { phase: "error"; scope: SummaryScope; message: string; canRetry: boolean };

const POLL_MS = 1500;
const MAX_WAIT_MS = 180_000;

const SCOPES: { value: SummaryScope; label: string; hint: string }[] = [
  { value: "chapter", label: "Este capítulo", hint: "Lo esencial del capítulo actual" },
  { value: "recap", label: "Lo que llevo leído", hint: "La historia hasta este punto" },
];

export function ReaderSummaryButton({
  target,
  allowed = true,
  className,
  style,
}: {
  target: SummaryTarget;
  allowed?: boolean;
  className?: string;
  style?: CSSProperties;
}) {
  const [open, setOpen] = useState(false);

  return (
    <>
      <button
        type="button"
        onClick={() => setOpen(true)}
        aria-label="Resumen con IA"
        title="Resumen con IA"
        className={cn("inline-flex items-center gap-1.5 font-medium transition-colors", className)}
        style={style}
      >
        <Sparkles className="h-4 w-4" />
        <span className="hidden sm:inline">Resumen</span>
      </button>
      <ReaderSummaryPanel open={open} onOpenChange={setOpen} target={target} allowed={allowed} />
    </>
  );
}

function ReaderSummaryPanel({
  open,
  onOpenChange,
  target,
  allowed,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  target: SummaryTarget;
  allowed: boolean;
}) {
  const { state } = useEntitlements();
  const featureState = state(target.kind === "chapter" ? "chapter_summaries" : "book_summaries");
  const [view, setView] = useState<View>({ phase: "idle" });
  const run = useRef(0);

  const handleOpenChange = (next: boolean) => {
    if (!next) {
      run.current++;
      setView((current) => (current.phase === "loading" ? { phase: "idle" } : current));
    }
    onOpenChange(next);
  };

  useEffect(() => () => {
    run.current++;
  }, []);

  async function request(scope: SummaryScope) {
    const id = ++run.current;
    const index = target.kind === "epub" ? target.getIndex() : null;
    if (target.kind === "epub" && index === null) {
      setView({ phase: "error", scope, message: "Espera a que termine de cargar el libro.", canRetry: true });
      return;
    }

    const call = (): Promise<SummaryResponse> =>
      target.kind === "chapter"
        ? summariesApi.chapter(target.slug, target.number, scope)
        : summariesApi.epub(target.slug, index as number, scope);

    setView({ phase: "loading", scope });
    const startedAt = Date.now();

    try {
      for (;;) {
        const res = await call();
        if (id !== run.current) return;

        if (res.status === "ready" && res.summary) {
          setView({ phase: "ready", scope, text: res.summary });
          return;
        }
        if (res.status === "failed") {
          setView({ phase: "error", scope, message: res.message ?? "No se pudo generar el resumen.", canRetry: true });
          return;
        }
        if (Date.now() - startedAt > MAX_WAIT_MS) {
          setView({ phase: "error", scope, message: "Está tardando más de lo normal. Inténtalo de nuevo en un momento.", canRetry: true });
          return;
        }

        await new Promise((resolve) => setTimeout(resolve, POLL_MS));
        if (id !== run.current) return;
      }
    } catch (error) {
      if (id !== run.current) return;
      const response = (error as { response?: { status?: number; data?: { message?: string } } }).response;
      const status = response?.status;
      setView({
        phase: "error",
        scope,
        message: response?.data?.message ?? "No se pudo obtener el resumen. Revisa tu conexión.",
        canRetry: status !== 403 && status !== 422,
      });
    }
  }

  const activeScope = view.phase === "idle" ? null : view.scope;
  const busy = view.phase === "loading";

  return (
    <Sheet open={open} onOpenChange={handleOpenChange}>
      <SheetContent side="left" className="w-full gap-0 sm:max-w-md">
        <SheetHeader className="border-b border-border/60 pb-4">
          <SheetTitle className="flex items-center gap-2 font-serif text-lg">
            <Sparkles className="h-4 w-4 text-primary" />
            Resumen con IA
            <PlusBadge />
          </SheetTitle>
          <SheetDescription>Repasa lo esencial sin perder tu lugar en la lectura.</SheetDescription>
        </SheetHeader>

        <div className="flex-1 space-y-5 overflow-y-auto p-4">
          {featureState === "requires_premium_plus" || featureState === "requires_premium" ? (
            <FeatureLock
              requires="premium_plus"
              title="Exclusivo de Premium Plus"
              description="Obtén un resumen claro del capítulo o de todo lo que llevas leído, en segundos."
            />
          ) : featureState === "coming_soon" ? (
            <Notice icon={Clock} title="Muy pronto">
              Los resúmenes con IA estarán disponibles en breve para miembros Premium Plus.
            </Notice>
          ) : !allowed ? (
            <Notice icon={BookOpenText} title="No disponible en esta obra">
              El autor desactivó los resúmenes con IA para esta obra.
            </Notice>
          ) : (
            <>
              <div className="grid grid-cols-2 gap-2">
                {SCOPES.map((scope) => (
                  <button
                    key={scope.value}
                    type="button"
                    disabled={busy}
                    onClick={() => request(scope.value)}
                    className={cn(
                      "rounded-xl border px-3 py-2.5 text-left transition-colors disabled:cursor-wait disabled:opacity-60",
                      activeScope === scope.value
                        ? "border-primary/60 bg-primary/10"
                        : "border-border/60 hover:border-primary/40 hover:bg-accent/30",
                    )}
                  >
                    <span className="block text-sm font-semibold">{scope.label}</span>
                    <span className="mt-0.5 block text-[11px] leading-snug text-muted-foreground">{scope.hint}</span>
                  </button>
                ))}
              </div>

              <div aria-live="polite" className="min-h-[9rem] rounded-xl border border-border/60 bg-background/60 p-4">
                {view.phase === "idle" && (
                  <p className="text-sm text-muted-foreground">Elige qué quieres resumir.</p>
                )}

                {view.phase === "loading" && (
                  <div className="space-y-3">
                    <p className="flex items-center gap-2 text-xs text-muted-foreground">
                      <Loader2 className="h-3.5 w-3.5 animate-spin" />
                      Generando resumen… la primera vez puede tardar unos segundos.
                    </p>
                    <Skeleton className="h-3.5 w-full" />
                    <Skeleton className="h-3.5 w-11/12" />
                    <Skeleton className="h-3.5 w-4/5" />
                    <Skeleton className="h-3.5 w-2/3" />
                  </div>
                )}

                {view.phase === "ready" && (
                  <p className="whitespace-pre-line font-serif text-[15px] leading-relaxed">{view.text}</p>
                )}

                {view.phase === "error" && (
                  <div className="space-y-3">
                    <p className="text-sm text-muted-foreground">{view.message}</p>
                    {view.canRetry && (
                      <button
                        type="button"
                        onClick={() => request(view.scope)}
                        className="inline-flex items-center gap-1.5 rounded-full border border-border/60 px-3 py-1.5 text-xs font-medium hover:border-primary/40"
                      >
                        <RotateCcw className="h-3.5 w-3.5" />
                        Reintentar
                      </button>
                    )}
                  </div>
                )}
              </div>

              <p className="text-[11px] leading-relaxed text-muted-foreground">
                Generado con IA a partir del texto de la obra. Puede contener imprecisiones; la obra original manda.
              </p>
            </>
          )}
        </div>
      </SheetContent>
    </Sheet>
  );
}

function Notice({ icon: Icon, title, children }: { icon: typeof Clock; title: string; children: ReactNode }) {
  return (
    <div className="flex flex-col items-center rounded-2xl border border-border/60 bg-muted/20 p-6 text-center">
      <span className="inline-flex h-11 w-11 items-center justify-center rounded-2xl border border-border/60 bg-background">
        <Icon className="h-5 w-5 text-muted-foreground" />
      </span>
      <h3 className="mt-3 font-serif text-base font-bold">{title}</h3>
      <p className="mt-1 max-w-sm text-sm text-muted-foreground">{children}</p>
    </div>
  );
}
