import { notFound, redirect } from "next/navigation";
import Link from "next/link";
import { AlertTriangle } from "lucide-react";
import { Button } from "@/components/ui/button";
import { api, fileProxyUrl } from "@/lib/api";
import { BookViewTracker } from "@/components/book/book-view-tracker";
import { DownloadWorkButton } from "@/components/book/download-work-button";
import EpubReader from "@/components/reader/epub-reader";
import { ChapterPdf } from "@/components/reader/chapter-pdf";
import { PremiumReader } from "@/components/reader/premium-reader";
import { SignedUrlGate } from "@/components/reader/signed-url-gate";

interface PageProps {
  params: Promise<{ slug: string }>;
}

export async function generateMetadata({ params }: PageProps) {
  const { slug } = await params;
  try {
    const { data: book } = await api.books.get(slug);
    return { title: `Leyendo: ${book.title}` };
  } catch {
    return { title: "Lector" };
  }
}

export default async function ReaderPage({ params }: PageProps) {
  const { slug } = await params;
  let book;
  let errorMessage: string | null = null;

  try {
    const res = await api.books.get(slug);
    book = res.data;
  } catch (e) {
    const raw = e instanceof Error ? e.message : String(e);
    // 404 real (slug no existe) vs error temporal (API caída, validación, etc.)
    if (raw.includes("404")) {
      notFound();
    }
    errorMessage = raw;
    console.error("[ReaderPage] api.books.get failed:", raw);
  }

  // Si fallo NO-404 → mostramos pantalla con detalles, no notFound genérico
  if (!book) {
    return (
      <div className="mx-auto flex min-h-[60dvh] max-w-md flex-col items-center justify-center px-6 text-center">
        <AlertTriangle className="mb-4 h-12 w-12 text-amber-500" />
        <h1 className="font-serif text-2xl font-bold">No se pudo cargar el libro</h1>
        <p className="mt-3 text-sm text-muted-foreground">
          Verifica que el servidor API esté corriendo en localhost:8000 y que
          Meilisearch esté activo.
        </p>
        {errorMessage && (
          <pre className="mt-4 max-w-full overflow-x-auto rounded-md bg-card p-3 text-left text-[10px] text-muted-foreground">
            {errorMessage}
          </pre>
        )}
        <Button asChild className="mt-6">
          <Link href={`/libro/${slug}`}>Volver al detalle</Link>
        </Button>
      </div>
    );
  }

  const isPdf = book.file_type === "pdf";
  const isEpub = book.file_type === "epub" || book.file_type === "both";
  let proxyUrl = fileProxyUrl(book.slug);
  let gate: { key: string; ttl: number } | null = null;

  if (!book.file_link) {
    let secureUrl: string | null = null;
    let ttl = 0;
    let status = 0;
    try {
      const signed = await api.books.secureFile(book.slug);
      secureUrl = signed.url;
      ttl = signed.expires_in;
    } catch (e) {
      const match = /API (\d{3})/.exec(e instanceof Error ? e.message : String(e));
      status = match ? Number(match[1]) : 0;
    }

    if (!secureUrl) {
      if (status === 401) {
        redirect(`/login?next=${encodeURIComponent(`/leer/${book.slug}`)}`);
      }
      if (status === 404) {
        notFound();
      }
      redirect(`/libro/${book.slug}`);
    }

    proxyUrl = `/api/file-proxy?u=${encodeURIComponent(secureUrl)}`;
    gate = { key: `${book.slug}:${new URL(secureUrl).searchParams.get("expires") ?? "0"}`, ttl };
  }

  const guarded = (reader: React.ReactNode) =>
    gate ? <SignedUrlGate urlKey={gate.key} ttlSeconds={gate.ttl}>{reader}</SignedUrlGate> : reader;

  if (isEpub) {
    return (
      <>
        <BookViewTracker slug={book.slug} />
        {guarded(
          <EpubReader
            fileUrl={proxyUrl}
            slug={book.slug}
            title={book.title}
            author={book.author?.name}
            allowAiSummaries={book.allow_ai_summaries !== false}
          />,
        )}
      </>
    );
  }

  if (isPdf) {
    return (
      <PremiumReader
        bookSlug={book.slug}
        title={book.title}
        subtitle={book.author?.name}
        chapterLabel="Libro completo"
        backHref={`/libro/${book.slug}`}
        mediaMode
      >
        <BookViewTracker slug={book.slug} />
        <header className="mx-auto mb-10 max-w-3xl px-4 text-center">
          <p className="mb-3 text-[11px] uppercase tracking-[0.2em] opacity-60">Libro completo</p>
          <h1 className="font-serif text-[2em] font-bold leading-tight tracking-tight">{book.title}</h1>
          {book.author?.name && <p className="mt-3 text-sm opacity-70">{book.author.name}</p>}
          {book.allow_download && (book.download_formats?.length ?? 0) > 0 && (
            <div className="mt-5 flex justify-center">
              <DownloadWorkButton slug={book.slug} formats={book.download_formats} compact />
            </div>
          )}
        </header>
        {guarded(<ChapterPdf fileUrl={proxyUrl} />)}
      </PremiumReader>
    );
  }

  return (
    <div className="flex h-[100dvh] items-center justify-center">
      <p className="text-muted-foreground">Formato no soportado: {book.file_type}</p>
    </div>
  );
}
