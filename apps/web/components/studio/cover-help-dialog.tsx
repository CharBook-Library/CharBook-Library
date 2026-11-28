"use client";

import { useState } from "react";
import { HelpCircle, Smartphone, BookOpenText } from "lucide-react";
import {
  Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription,
} from "@/components/ui/dialog";

/**
 * Icono discreto de ayuda: al pulsarlo abre un diálogo con las medidas de la
 * portada (vertical 2:3, la misma en la web y en la app) y dónde se muestra.
 */
export function CoverHelpButton() {
  const [open, setOpen] = useState(false);

  return (
    <>
      <button
        type="button"
        onClick={() => setOpen(true)}
        aria-label="¿Qué medidas lleva la portada?"
        title="¿Qué medidas lleva la portada?"
        className="inline-flex h-5 w-5 items-center justify-center rounded-full text-muted-foreground/50 transition-colors hover:bg-accent hover:text-foreground"
      >
        <HelpCircle className="h-3.5 w-3.5" />
      </button>

      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>¿Qué medidas lleva la portada?</DialogTitle>
            <DialogDescription>
              Tu obra usa una sola portada vertical, igual en la web y en la app.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4">
            <div className="flex gap-4 rounded-lg border border-border/60 bg-card/50 p-3">
              <div className="flex w-20 shrink-0 items-center justify-center">
                <div className="flex aspect-[2/3] w-14 items-center justify-center rounded-md border-2 border-primary/50 bg-primary/10">
                  <BookOpenText className="h-5 w-5 text-primary/70" />
                </div>
              </div>
              <div className="min-w-0">
                <p className="text-sm font-semibold">Portada vertical (2:3)</p>
                <p className="mt-0.5 text-[11px] text-muted-foreground">
                  Mínimo 1080 × 1620 px · recomendado 1600 × 2400 px.
                </p>
                <p className="mt-1.5 text-xs leading-relaxed text-muted-foreground">
                  Se muestra en la{" "}
                  <strong className="text-foreground/90">página de tu obra</strong>, el{" "}
                  <strong className="text-foreground/90">catálogo</strong>, los{" "}
                  <strong className="text-foreground/90">carruseles</strong>, la búsqueda,
                  las recomendaciones y tu perfil de creador, en la web y en la app.
                </p>
              </div>
            </div>

            <div className="flex gap-4 rounded-lg border border-border/60 bg-card/50 p-3">
              <div className="flex w-20 shrink-0 items-center justify-center">
                <div className="flex aspect-[2/3] w-11 items-center justify-center rounded-md border-2 border-amber-500/50 bg-amber-500/10">
                  <Smartphone className="h-4 w-4 text-amber-500/70" />
                </div>
              </div>
              <div className="min-w-0">
                <p className="text-sm font-semibold">En el teléfono se ve pequeña</p>
                <p className="mt-1.5 text-xs leading-relaxed text-muted-foreground">
                  Usa un título grande y deja los detalles importantes lejos de
                  los bordes. Si tu imagen no es 2:3, los bordes se recortan.
                </p>
              </div>
            </div>

            <p className="rounded-md bg-muted/40 px-3 py-2 text-[11px] leading-relaxed text-muted-foreground">
              Formatos admitidos: JPG, PNG o WebP, máx. 5 MB.
            </p>
          </div>
        </DialogContent>
      </Dialog>
    </>
  );
}
