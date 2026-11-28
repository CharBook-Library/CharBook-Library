import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { ArrowLeft } from "lucide-react";
import { LegalPage, LegalUnavailable } from "@/components/legal/legal-page";
import {
  fetchLegalDocument,
  fetchLegalVersion,
  fetchLegalVersions,
  formatLegalDate,
  LEGAL_ROUTES,
  type LegalType,
} from "@/lib/legal-documents";

const NAMES: Record<LegalType, { title: string; description: string }> = {
  terms: {
    title: "Términos y Condiciones",
    description: "Condiciones de uso de CharBook Library: cuentas, CharCoins, planes con cobro automático, reembolsos, publicación y pago a creadores.",
  },
  privacy: {
    title: "Aviso de Privacidad",
    description: "Qué datos personales trata CharBook Library, para qué, con qué proveedores, cuánto tiempo y cómo ejercer tus derechos ARCO.",
  },
  cookies: {
    title: "Política de Cookies",
    description: "Las cookies y datos que guarda CharBook Library en tu navegador, para qué sirven y cómo cambiar tus preferencias.",
  },
};

export function legalMetadata(type: LegalType): Metadata {
  return {
    title: NAMES[type].title,
    description: NAMES[type].description,
    alternates: { canonical: LEGAL_ROUTES[type] },
  };
}

export function legalVersionsMetadata(type: LegalType): Metadata {
  return {
    title: `${NAMES[type].title}: versiones`,
    description: `Historial de versiones publicadas de ${NAMES[type].title}.`,
    robots: { index: false, follow: true },
  };
}

export async function CurrentLegalDocument({ type }: { type: LegalType }) {
  const document = await fetchLegalDocument(type);
  if (!document) return <LegalUnavailable title={NAMES[type].title} />;

  return <LegalPage document={document} />;
}

export async function LegalVersionDocument({ type, version }: { type: LegalType; version: string }) {
  const document = await fetchLegalVersion(type, version);
  if (!document) notFound();

  return <LegalPage document={document} />;
}

export async function LegalVersionsList({ type }: { type: LegalType }) {
  const versions = await fetchLegalVersions(type);
  const route = LEGAL_ROUTES[type];

  return (
    <div className="mx-auto max-w-3xl px-4 py-10 md:py-14">
      <Link href={route} className="mb-8 inline-flex items-center gap-1.5 text-xs text-muted-foreground hover:text-foreground">
        <ArrowLeft className="h-3 w-3" /> Volver a la versión vigente
      </Link>
      <h1 className="font-serif text-3xl font-bold tracking-tight">{NAMES[type].title}: versiones</h1>
      <p className="mt-3 text-sm text-muted-foreground">
        Conservamos cada versión publicada tal como se aceptó, con su fecha y su huella digital.
      </p>

      {!versions ? (
        <p role="alert" className="mt-8 text-sm text-muted-foreground">No pudimos cargar el historial. Inténtalo de nuevo en unos minutos.</p>
      ) : (
        <ol className="mt-8 space-y-3">
          {versions.map((item, index) => (
            <li key={item.version} className="rounded-xl border border-border/60 bg-card p-4">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <Link href={index === 0 ? route : `${route}/versiones/${encodeURIComponent(item.version)}`} className="font-medium text-primary hover:underline">
                  Versión {item.version}
                </Link>
                <span className="text-xs text-muted-foreground">
                  {index === 0 ? "Vigente desde " : "Publicada el "}
                  {formatLegalDate(item.published_at)}
                </span>
              </div>
              {item.summary && <p className="mt-2 text-sm leading-relaxed text-muted-foreground">{item.summary}</p>}
              <p className="mt-2 break-all font-mono text-[11px] text-muted-foreground">SHA-256: {item.sha256}</p>
            </li>
          ))}
        </ol>
      )}
    </div>
  );
}
