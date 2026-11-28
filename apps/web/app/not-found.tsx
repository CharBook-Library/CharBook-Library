import type { Metadata } from "next";
import Link from "next/link";
import { BookX, Library, Search } from "lucide-react";
import { Button } from "@/components/ui/button";

export const metadata: Metadata = {
  title: "Página no encontrada",
  robots: { index: false, follow: true },
};

export default function NotFound() {
  return (
    <div className="mx-auto flex max-w-lg flex-col items-center justify-center px-4 py-20 text-center md:py-28">
      <BookX className="mb-6 h-14 w-14 text-primary" aria-hidden />
      <p className="text-xs font-semibold uppercase tracking-[0.2em] text-muted-foreground">Error 404</p>
      <h1 className="mt-2 font-serif text-3xl font-bold md:text-4xl">No encontramos esta página</h1>
      <p className="mt-3 text-muted-foreground">
        Puede que el enlace esté mal escrito o que la página ya no exista. Te ayudamos a volver a tus lecturas.
      </p>
      <form action="/catalogo" method="get" role="search" className="mt-8 flex w-full max-w-sm gap-2">
        <label htmlFor="not-found-search" className="sr-only">Buscar en el catálogo</label>
        <input
          id="not-found-search"
          name="search"
          placeholder="Busca un título o autor"
          className="h-10 flex-1 rounded-md border border-border/60 bg-background px-3 text-sm outline-none focus-visible:border-primary/60 focus-visible:ring-2 focus-visible:ring-primary/30"
        />
        <Button type="submit" size="sm" className="h-10">
          <Search className="mr-1.5 h-4 w-4" aria-hidden /> Buscar
        </Button>
      </form>
      <div className="mt-6 flex flex-wrap justify-center gap-3">
        <Button asChild>
          <Link href="/catalogo"><Library className="mr-2 h-4 w-4" aria-hidden /> Explorar el catálogo</Link>
        </Button>
        <Button asChild variant="outline">
          <Link href="/">Ir al inicio</Link>
        </Button>
      </div>
    </div>
  );
}
