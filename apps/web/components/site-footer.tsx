"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { openCookiePreferences } from "@/lib/cookie-consent";

const HIDDEN_PREFIXES = ["/leer/", "/admin", "/studio"];

function isReaderPath(pathname: string): boolean {
  return /^\/libro\/[^/]+\/(capitulo\/[^/]+|leer)\/?$/.test(pathname);
}

export function SiteFooter() {
  const pathname = usePathname() ?? "/";
  if (HIDDEN_PREFIXES.some((prefix) => pathname.startsWith(prefix)) || isReaderPath(pathname)) {
    return null;
  }

  return (
    <footer className="-mt-20 border-t border-border/40 pb-24 pt-8 md:mt-0 md:pb-8">
      <div className="mx-auto flex max-w-7xl flex-col gap-4 px-4 text-sm text-muted-foreground md:flex-row md:items-center md:justify-between md:px-6">
        <p>© {new Date().getFullYear()} CharBook Library</p>
        <nav aria-label="Enlaces legales y de ayuda" className="flex flex-wrap gap-x-4 gap-y-2">
          <Link href="/catalogo" className="hover:text-foreground">Catálogo</Link>
          <Link href="/contacto" className="hover:text-foreground">Contacto</Link>
          <Link href="/eliminar-cuenta" className="hover:text-foreground">Eliminar cuenta</Link>
          <Link href="/terminos" className="hover:text-foreground">Términos</Link>
          <Link href="/privacidad" className="hover:text-foreground">Aviso de Privacidad</Link>
          <Link href="/cookies" className="hover:text-foreground">Cookies</Link>
          <Link href="/derechos-de-autor" className="hover:text-foreground">Derechos de autor</Link>
          <button type="button" onClick={openCookiePreferences} className="text-left hover:text-foreground">
            Preferencias de cookies
          </button>
        </nav>
      </div>
    </footer>
  );
}
