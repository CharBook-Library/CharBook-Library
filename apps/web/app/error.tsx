"use client";

import Link from "next/link";
import { RefreshCw, TriangleAlert } from "lucide-react";
import { Button } from "@/components/ui/button";

export default function ErrorPage({
  error,
  unstable_retry,
}: {
  error: Error & { digest?: string };
  unstable_retry: () => void;
}) {
  return (
    <div className="mx-auto flex max-w-lg flex-col items-center justify-center px-4 py-20 text-center md:py-28">
      <TriangleAlert className="mb-6 h-14 w-14 text-primary" aria-hidden />
      <h1 className="font-serif text-3xl font-bold md:text-4xl">No pudimos cargar esta página</h1>
      <p className="mt-3 text-muted-foreground">
        Hubo un problema temporal de nuestro lado. Espera unos segundos y vuelve a intentarlo.
      </p>
      {error.digest && (
        <p className="mt-2 text-xs text-muted-foreground/70">
          Referencia: <span className="font-mono">{error.digest}</span>
        </p>
      )}
      <div className="mt-8 flex flex-wrap justify-center gap-3">
        <Button type="button" onClick={() => unstable_retry()}>
          <RefreshCw className="mr-2 h-4 w-4" aria-hidden /> Reintentar
        </Button>
        <Button asChild variant="outline">
          <Link href="/">Ir al inicio</Link>
        </Button>
      </div>
    </div>
  );
}
