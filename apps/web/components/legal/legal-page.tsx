import Link from "next/link";
import { ArrowLeft, Cookie, FileText, History, ShieldCheck } from "lucide-react";
import { LegalText } from "@/components/legal/legal-text";
import { formatLegalDate, LEGAL_ROUTES, type LegalDocumentData, type LegalType } from "@/lib/legal-documents";

const ICONS = { terms: FileText, privacy: ShieldCheck, cookies: Cookie } as const;

export function LegalPage({ document }: { document: LegalDocumentData }) {
  const Icon = ICONS[document.type];
  const route = LEGAL_ROUTES[document.type];
  const { content } = document;

  return (
    <div className="mx-auto max-w-3xl px-4 py-10 md:py-14">
      <Link
        href={document.is_current ? "/" : `${route}/versiones`}
        className="mb-8 inline-flex items-center gap-1.5 text-xs text-muted-foreground hover:text-foreground"
      >
        <ArrowLeft className="h-3 w-3" /> {document.is_current ? "Volver al inicio" : "Ver todas las versiones"}
      </Link>

      {!document.is_current && (
        <p role="note" className="mb-6 rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-700 dark:text-amber-300">
          Estás viendo una versión anterior. <Link href={route} className="font-medium underline">Ver la versión vigente</Link>.
        </p>
      )}

      <header className="border-b border-border/60 pb-8">
        <span className="inline-flex h-12 w-12 items-center justify-center rounded-xl border border-primary/25 bg-primary/[0.07]">
          <Icon className="h-6 w-6 text-primary" strokeWidth={1.75} aria-hidden />
        </span>
        <h1 className="mt-5 font-serif text-3xl font-bold tracking-tight md:text-4xl">{content.title}</h1>
        <dl className="mt-3 grid gap-x-6 gap-y-1 text-xs text-muted-foreground sm:grid-cols-2">
          <div>
            <dt className="inline">Versión: </dt>
            <dd className="inline font-medium text-foreground/80">{document.version}</dd>
          </div>
          <div>
            <dt className="inline">Vigente desde: </dt>
            <dd className="inline font-medium text-foreground/80">{formatLegalDate(document.published_at)}</dd>
          </div>
          <div className="sm:col-span-2">
            <dt className="inline">Huella digital (SHA-256): </dt>
            <dd className="inline break-all font-mono text-[11px]">{document.sha256}</dd>
          </div>
        </dl>
        <p className="mt-4 max-w-2xl text-sm leading-relaxed text-muted-foreground">
          <LegalText text={content.intro} />
        </p>
      </header>

      <nav aria-label="Índice" className="mt-8 rounded-xl border border-border/60 bg-card p-5">
        <p className="mb-3 text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">Contenido</p>
        <ol className="grid gap-1.5 sm:grid-cols-2">
          {content.sections.map((section, index) => (
            <li key={section.id}>
              <a href={`#${section.id}`} className="inline-flex items-baseline gap-2 text-sm text-foreground/80 hover:text-primary">
                <span className="text-xs tabular-nums text-muted-foreground/70">{String(index + 1).padStart(2, "0")}</span>
                {section.title}
              </a>
            </li>
          ))}
        </ol>
      </nav>

      <div className="mt-10 space-y-10">
        {content.sections.map((section, index) => (
          <section key={section.id} id={section.id} className="scroll-mt-24">
            <h2 className="flex items-baseline gap-3 font-serif text-xl font-bold tracking-tight">
              <span className="text-sm tabular-nums text-primary/80">{String(index + 1).padStart(2, "0")}</span>
              {section.title}
            </h2>
            <div className="mt-3 space-y-3 text-sm leading-relaxed text-foreground/85">
              {section.blocks.map((block, blockIndex) =>
                block.type === "p" ? (
                  <p key={blockIndex}><LegalText text={block.text} /></p>
                ) : (
                  <ul key={blockIndex} className="list-disc space-y-1.5 pl-5">
                    {block.items.map((item, itemIndex) => (
                      <li key={itemIndex}><LegalText text={item} /></li>
                    ))}
                  </ul>
                ),
              )}
            </div>
          </section>
        ))}
      </div>

      <footer className="mt-14 space-y-2 rounded-xl border border-border/60 bg-card p-5 text-sm text-muted-foreground">
        <p>
          <Link href={`${route}/versiones`} className="inline-flex items-center gap-1.5 font-medium text-primary hover:underline">
            <History className="h-4 w-4" aria-hidden /> Versiones anteriores
          </Link>
        </p>
        <p>
          También puedes leer{" "}
          {(Object.keys(LEGAL_ROUTES) as LegalType[])
            .filter((type) => type !== document.type)
            .map((type, index, list) => (
              <span key={type}>
                <Link href={LEGAL_ROUTES[type]} className="font-medium text-primary hover:underline">
                  {type === "terms" ? "los Términos y Condiciones" : type === "privacy" ? "el Aviso de Privacidad" : "la Política de Cookies"}
                </Link>
                {index < list.length - 1 ? " y " : "."}
              </span>
            ))}
        </p>
      </footer>
    </div>
  );
}

export function LegalUnavailable({ title }: { title: string }) {
  return (
    <div className="mx-auto max-w-3xl px-4 py-16">
      <h1 className="font-serif text-3xl font-bold">{title}</h1>
      <p role="alert" className="mt-4 text-sm text-muted-foreground">
        No pudimos cargar este documento en este momento. Recarga la página en unos minutos o escríbenos a{" "}
        <a href="mailto:charbooklibrary@gmail.com" className="font-medium text-primary hover:underline">charbooklibrary@gmail.com</a>.
      </p>
    </div>
  );
}
