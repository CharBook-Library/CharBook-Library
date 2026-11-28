import type { Metadata } from "next";
import "@fontsource-variable/inter";
import "@fontsource-variable/playfair-display";
import { NextIntlClientProvider } from "next-intl";
import { getLocale, getMessages } from "next-intl/server";
import "./globals.css";
import { INDEXING_ENABLED, SITE_NAME, SITE_URL } from "@/lib/site";
import { Providers } from "./providers";
import { SiteHeader } from "@/components/site-header";
import { LegalReminder } from "@/components/legal/legal-reminder";
import { BottomNav } from "@/components/bottom-nav";
import { SiteFooter } from "@/components/site-footer";
import { Toaster } from "@/components/ui/sonner";
import { SearchProvider } from "@/components/search/search-context";
import { CommandPaletteLoader } from "@/components/search/command-palette-loader";
import { GlobalTextLocalizer } from "@/components/i18n/global-text-localizer";

export const metadata: Metadata = {
  metadataBase: new URL(SITE_URL),
  applicationName: SITE_NAME,
  title: {
    default: "CharBook Library — Tu biblioteca digital moderna",
    template: "%s | CharBook Library",
  },
  description:
    "Lee gratis clásicos de dominio público y descubre obras de nuevos autores. Una biblioteca digital para leer en el móvil y en la computadora.",
  keywords: [
    "biblioteca digital",
    "libros gratis",
    "leer online",
    "clásicos",
    "EPUB",
    "PDF",
  ],
  openGraph: {
    title: "CharBook Library",
    description: "Lee gratis clásicos de dominio público y descubre obras de nuevos autores.",
    type: "website",
    siteName: SITE_NAME,
    locale: "es_MX",
  },
  twitter: {
    card: "summary_large_image",
    title: "CharBook Library",
    description: "Lee gratis clásicos de dominio público y descubre obras de nuevos autores.",
  },
  ...(process.env.GOOGLE_SITE_VERIFICATION
    ? { verification: { google: process.env.GOOGLE_SITE_VERIFICATION } }
    : {}),
  ...(INDEXING_ENABLED ? {} : { robots: { index: false, follow: false } }),
};

export default async function RootLayout({
  children,
}: Readonly<{ children: React.ReactNode }>) {
  const locale = await getLocale();
  const messages = await getMessages();

  return (
    <html
      lang={locale}
      suppressHydrationWarning
      className="dark"
    >
      <body className="min-h-dvh bg-background text-foreground antialiased">
        <NextIntlClientProvider locale={locale} messages={messages}>
          <Providers>
            <SearchProvider>
              <a
                href="#contenido"
                className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[100] focus:rounded-md focus:bg-primary focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-primary-foreground"
              >
                Saltar al contenido
              </a>
              <div className="flex min-h-dvh flex-col">
                <SiteHeader />
                <LegalReminder />
                <main id="contenido" tabIndex={-1} className="flex-1 pb-20 outline-none md:pb-0">{children}</main>
                <SiteFooter />
                <BottomNav />
              </div>
              <CommandPaletteLoader />
              <Toaster richColors />
            </SearchProvider>
            <GlobalTextLocalizer />
          </Providers>
        </NextIntlClientProvider>
      </body>
    </html>
  );
}
