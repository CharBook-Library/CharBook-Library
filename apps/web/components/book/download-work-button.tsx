"use client";

import { useEffect, useRef, useState } from "react";
import { ChevronDown, Download, Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { FeatureLock } from "@/components/premium/feature-gate";
import { PlusBadge } from "@/components/premium/plus-badge";
import { useEntitlements } from "@/hooks/use-entitlements";
import { downloadsApi, type DownloadFormat, type WorkDownloadStatus } from "@/lib/api-downloads";
import { cn } from "@/lib/utils";

const POLL_MS = 2000;
const MAX_POLLS = 90;

const FORMAT_LABEL: Record<DownloadFormat, string> = { pdf: "PDF", epub: "EPUB" };
const BUBBLE = "absolute right-0 top-full z-20 mt-1 w-56 rounded-md border border-border/60 bg-background p-2 shadow-lg";

class FileError extends Error {}

async function fetchFile(url: string): Promise<Blob> {
  const response = await fetch(url, { credentials: "omit", cache: "no-store" });
  if (response.ok) return response.blob();

  let message: string | undefined;
  if (response.status === 403 || response.status === 410) {
    try {
      message = ((await response.json()) as { message?: string }).message;
    } catch {
      message = undefined;
    }
  }
  throw new FileError(
    message ??
      (response.status === 429
        ? "Demasiados intentos seguidos. Espera un momento y vuelve a intentarlo."
        : "Esta copia ya no está disponible. Vuelve a intentarlo."),
  );
}

function saveBlob(blob: Blob, filename: string) {
  const href = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = href;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(href), 60_000);
}

export function DownloadWorkButton({
  slug,
  formats = ["pdf", "epub"],
  compact = false,
}: {
  slug: string;
  title?: string;
  formats?: DownloadFormat[];
  compact?: boolean;
}) {
  const { can } = useEntitlements();
  const allowed = can("downloads");
  const [busy, setBusy] = useState<DownloadFormat | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [lockOpen, setLockOpen] = useState(false);
  const run = useRef(0);

  useEffect(() => () => {
    run.current++;
  }, []);

  const available = formats.filter((f): f is DownloadFormat => f === "pdf" || f === "epub");
  async function start(format: DownloadFormat) {
    const id = ++run.current;
    setBusy(format);
    setError(null);
    setNotice(null);
    let polls = 0;

    try {
      let current: WorkDownloadStatus = await downloadsApi.request(slug, format);
      while (current.status === "pending") {
        if (++polls > MAX_POLLS) {
          throw new Error("timeout");
        }
        await new Promise((resolve) => setTimeout(resolve, POLL_MS));
        if (id !== run.current) return;
        current = await downloadsApi.status(current.code);
      }
      if (id !== run.current) return;

      if (current.status === "ready" && current.download_url) {
        const blob = await fetchFile(current.download_url);
        if (id !== run.current) return;
        saveBlob(blob, current.filename ?? `${slug}.${format}`);
        setNotice("Tu copia personal se descargó.");
      } else if (current.status === "expired") {
        setError("La descarga caducó. Vuelve a intentarlo.");
      } else {
        setError(current.message ?? "No se pudo preparar la descarga.");
      }
    } catch (e: unknown) {
      if (id !== run.current) return;
      const response = (e as { response?: { status?: number; data?: { message?: string } } }).response;
      if (response?.status === 401) {
        setLockOpen(true);
      } else if (e instanceof FileError) {
        setError(e.message);
      } else if (e instanceof Error && e.message === "timeout") {
        setError("Está tardando más de lo normal. Inténtalo de nuevo en un momento.");
      } else {
        setError(response?.data?.message ?? "No se pudo descargar. Inténtalo de nuevo.");
      }
    } finally {
      if (id === run.current) setBusy(null);
    }
  }

  const icon = busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Download className="h-4 w-4" />;
  const label = busy ? `Preparando ${FORMAT_LABEL[busy]}…` : "Descargar";

  const buttonProps = {
    variant: compact ? ("ghost" as const) : ("outline" as const),
    size: compact ? ("icon" as const) : ("lg" as const),
    disabled: busy !== null,
    title: "Descargar (Premium Plus)",
    "aria-label": "Descargar",
    className: compact ? "text-primary" : "border-border/60",
  };
  const buttonContent = (
    <>
      {icon}
      {!compact && <span className="ml-1.5">{label}</span>}
      {!compact && !allowed && <PlusBadge size="xs" className="ml-1.5" />}
      {!compact && allowed && available.length > 1 && !busy && <ChevronDown className="ml-1 h-3.5 w-3.5 opacity-60" />}
    </>
  );
  const single = available[0];

  if (available.length === 0) return null;

  return (
    <div className="relative inline-flex flex-col">
      {!allowed ? (
        <Button {...buttonProps} onClick={() => setLockOpen(true)}>
          {buttonContent}
        </Button>
      ) : available.length === 1 ? (
        <Button {...buttonProps} onClick={() => start(single)}>
          {buttonContent}
        </Button>
      ) : (
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <Button {...buttonProps}>{buttonContent}</Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="start">
            {available.map((format) => (
              <DropdownMenuItem key={format} onSelect={() => start(format)}>
                Descargar en {FORMAT_LABEL[format]}
              </DropdownMenuItem>
            ))}
          </DropdownMenuContent>
        </DropdownMenu>
      )}
      {error && <span className={cn(compact ? BUBBLE : "mt-1 max-w-[14rem]", "text-[11px] text-destructive")}>{error}</span>}
      {notice && <span className={cn(compact ? BUBBLE : "mt-1 max-w-[14rem]", "text-[11px] text-muted-foreground")}>{notice}</span>}

      <Dialog open={lockOpen} onOpenChange={setLockOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader className="sr-only">
            <DialogTitle>Descargas de Premium Plus</DialogTitle>
            <DialogDescription>Las descargas son exclusivas de Premium Plus.</DialogDescription>
          </DialogHeader>
          <FeatureLock
            requires="premium_plus"
            title="Descarga exclusiva de Premium Plus"
            description="Guarda tus lecturas en PDF o EPUB para leerlas sin conexión. Cada copia es personal y lleva tu marca."
            className="border-0 bg-transparent"
          />
        </DialogContent>
      </Dialog>
    </div>
  );
}
