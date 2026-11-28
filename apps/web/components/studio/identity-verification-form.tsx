"use client";

import { useState } from "react";
import { BookUser, Camera, IdCard, Loader2, ScanFace, ShieldCheck } from "lucide-react";
import { Button } from "@/components/ui/button";
import { monetizationApi, type IdentityDocumentType } from "@/lib/api-monetization";
import { cn } from "@/lib/utils";

type ApiError = { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };

const DOCUMENTS: Array<{ value: IdentityDocumentType; title: string; hint: string }> = [
  { value: "id_card", title: "Identificación oficial", hint: "INE, cédula o licencia de conducir. Frente y reverso." },
  { value: "passport", title: "Pasaporte", hint: "La página con tu foto." },
];

export function IdentityVerificationForm({
  resume,
  currentType,
  onCancel,
}: {
  resume: boolean;
  currentType: string | null;
  onCancel: () => void;
}) {
  const [documentType, setDocumentType] = useState<IdentityDocumentType>(
    resume && currentType === "passport" ? "passport" : "id_card",
  );
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const start = async () => {
    if (!consent || busy) return;
    setBusy(true);
    setError(null);
    try {
      const { url } = await monetizationApi.creator.startIdentity(documentType);
      if (!url.startsWith("https://")) {
        throw new Error("invalid verification url");
      }
      window.location.assign(url);
    } catch (err: unknown) {
      setError(firstError(err as ApiError) ?? "No pudimos iniciar la verificación. Inténtalo de nuevo.");
      setBusy(false);
    }
  };

  return (
    <div className="space-y-4 rounded-lg border border-violet-500/30 bg-violet-500/5 p-4">
      <div>
        <p className="flex items-center gap-2 text-sm font-semibold">
          <IdCard className="h-4 w-4 text-violet-600 dark:text-violet-400" /> Verifica tu identidad
        </p>
        <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
          {resume
            ? "Tienes una verificación sin terminar. Continúa donde te quedaste."
            : "Toma unos 2 minutos. Un servicio externo revisa tu identificación vigente y una selfie en vivo; nadie de CharBook ve tus fotos."}
        </p>
      </div>

      {!resume && (
        <>
          <ol className="grid gap-2 text-xs text-muted-foreground sm:grid-cols-3">
            <li className="flex items-start gap-2 rounded-md bg-background/70 p-2">
              <BookUser className="mt-0.5 h-3.5 w-3.5 shrink-0 text-violet-600 dark:text-violet-400" aria-hidden />
              Elige tu identificación.
            </li>
            <li className="flex items-start gap-2 rounded-md bg-background/70 p-2">
              <Camera className="mt-0.5 h-3.5 w-3.5 shrink-0 text-violet-600 dark:text-violet-400" aria-hidden />
              Tómale foto con la cámara.
            </li>
            <li className="flex items-start gap-2 rounded-md bg-background/70 p-2">
              <ScanFace className="mt-0.5 h-3.5 w-3.5 shrink-0 text-violet-600 dark:text-violet-400" aria-hidden />
              Tómate una selfie en vivo.
            </li>
          </ol>

          <div className="grid gap-2 sm:grid-cols-2" role="radiogroup" aria-label="Tipo de identificación">
            {DOCUMENTS.map((document) => (
              <button
                key={document.value}
                type="button"
                role="radio"
                aria-checked={documentType === document.value}
                onClick={() => setDocumentType(document.value)}
                className={cn(
                  "rounded-lg border px-3 py-2 text-left transition-colors",
                  documentType === document.value
                    ? "border-violet-500/60 bg-violet-500/15"
                    : "border-border/60 bg-background hover:border-violet-500/40",
                )}
              >
                <span className="block text-sm font-medium">{document.title}</span>
                <span className="block text-[11px] leading-snug text-muted-foreground">{document.hint}</span>
              </button>
            ))}
          </div>
        </>
      )}

      <label className="flex cursor-pointer items-start gap-2 text-xs leading-relaxed text-muted-foreground">
        <input
          type="checkbox"
          checked={consent}
          onChange={(event) => setConsent(event.target.checked)}
          className="mt-0.5 h-4 w-4"
        />
        <span>
          Acepto que un servicio externo de verificación (Didit o Shufti) revise mi identificación y una selfie en vivo,
          incluidos mis datos biométricos, solo para confirmar mi identidad y mi edad antes de pagarme. Estos servicios
          pueden procesar mis datos fuera de mi país. CharBook no guarda mis fotos, solo el resultado. La verificación
          la hago yo, la persona dueña de esta cuenta y de la cuenta bancaria; no compartiré el enlace con nadie.
        </span>
      </label>

      {error && (
        <p className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-700 dark:text-amber-400">
          {error}
        </p>
      )}

      <div className="flex flex-wrap gap-2">
        <Button size="sm" onClick={start} disabled={!consent || busy}>
          {busy ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <ShieldCheck className="mr-1.5 h-3.5 w-3.5" />}
          {resume ? "Continuar verificación" : "Empezar verificación"}
        </Button>
        <Button size="sm" variant="ghost" onClick={onCancel} disabled={busy}>
          Cancelar
        </Button>
      </div>
    </div>
  );
}

function firstError(error: ApiError): string | undefined {
  const errors = error?.response?.data?.errors;
  if (errors) {
    const first = Object.values(errors).flat()[0];
    if (first) return String(first);
  }
  return error?.response?.data?.message;
}
