import type { Metadata } from "next";
import type { ReactNode } from "react";
import Link from "next/link";
import { ArrowLeft, ArrowUpRight, Mail } from "lucide-react";

export const metadata: Metadata = {
  title: "Contacto",
  description: "Escríbele al equipo de CharBook Library o síguenos en redes sociales.",
};

const EMAIL = "charbooklibrary@gmail.com";

interface Channel {
  name: string;
  handle: string;
  href: string | null;
  icon: ReactNode;
}

const CHANNELS: Channel[] = [
  {
    name: "Correo",
    handle: EMAIL,
    href: `mailto:${EMAIL}`,
    icon: <Mail className="h-5 w-5" strokeWidth={1.75} />,
  },
  {
    name: "Instagram",
    handle: "@charbooklibrary",
    href: "https://www.instagram.com/charbooklibrary/",
    icon: (
      <BrandIcon>
        <rect x="4" y="4" width="16" height="16" rx="4" />
        <circle cx="12" cy="12" r="3" />
        <path d="M16.5 7.5v.01" />
      </BrandIcon>
    ),
  },
  {
    name: "Facebook",
    handle: "CharBook Library",
    href: "https://www.facebook.com/profile.php?id=61595386531514",
    icon: (
      <BrandIcon>
        <path d="M7 10v4h3v7h4v-7h3l1-4h-4V8a1 1 0 0 1 1-1h3V3h-3a5 5 0 0 0-5 5v2H7z" />
      </BrandIcon>
    ),
  },
  {
    name: "TikTok",
    handle: "Próximamente",
    href: null,
    icon: (
      <BrandIcon>
        <path d="M21 7.917v4.034a9.948 9.948 0 0 1-5-1.951v4.5a6.5 6.5 0 1 1-8-6.326v4.326a2.5 2.5 0 1 0 4 2V3h4.083A6.005 6.005 0 0 0 21 7.917z" />
      </BrandIcon>
    ),
  },
];

export default function ContactPage() {
  return (
    <div className="mx-auto max-w-2xl px-4 py-10 md:py-14">
      <Link
        href="/"
        className="mb-8 inline-flex items-center gap-1.5 text-xs text-muted-foreground hover:text-foreground"
      >
        <ArrowLeft className="h-3 w-3" /> Volver al inicio
      </Link>

      <h1 className="font-serif text-3xl font-bold tracking-tight md:text-4xl">Contáctanos</h1>
      <p className="mt-3 max-w-xl text-sm leading-relaxed text-muted-foreground">
        ¿Tienes una duda, una sugerencia o encontraste un problema? Escríbenos por correo o búscanos en redes sociales.
      </p>

      <ul className="mt-8 grid gap-3 sm:grid-cols-2">
        {CHANNELS.map((channel) => (
          <li key={channel.name}>
            {channel.href ? (
              <a
                href={channel.href}
                {...(channel.href.startsWith("https://") ? { target: "_blank", rel: "noopener noreferrer" } : {})}
                className="group flex items-center gap-4 rounded-xl border border-border/60 bg-card p-4 transition-colors hover:border-primary/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              >
                <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-primary/25 bg-primary/[0.07] text-primary">
                  {channel.icon}
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block text-sm font-medium">{channel.name}</span>
                  <span className="block truncate text-xs text-muted-foreground">{channel.handle}</span>
                </span>
                <ArrowUpRight className="h-4 w-4 shrink-0 text-muted-foreground transition-colors group-hover:text-primary" />
              </a>
            ) : (
              <div className="flex items-center gap-4 rounded-xl border border-dashed border-border/60 p-4 text-muted-foreground">
                <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-border/60 bg-muted/40">
                  {channel.icon}
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block text-sm font-medium">{channel.name}</span>
                  <span className="block text-xs">{channel.handle}</span>
                </span>
              </div>
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}

function BrandIcon({ children }: { children: ReactNode }) {
  return (
    <svg
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.75}
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden
      className="h-5 w-5"
    >
      {children}
    </svg>
  );
}
