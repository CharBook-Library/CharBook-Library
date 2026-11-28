import type { MetadataRoute } from "next";
import { absoluteUrl } from "@/lib/site";

export const revalidate = 3600;

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

type Entries = {
  books: Array<{ slug: string; updated_at: string | null }>;
  anthologies: Array<{ slug: string; updated_at: string | null }>;
  creators: Array<{ username: string; updated_at: string | null }>;
};

const STATIC_ROUTES: Array<{ path: string; priority: number; changeFrequency: MetadataRoute.Sitemap[number]["changeFrequency"] }> = [
  { path: "/", priority: 1, changeFrequency: "daily" },
  { path: "/catalogo", priority: 0.9, changeFrequency: "daily" },
  { path: "/creadores", priority: 0.6, changeFrequency: "weekly" },
  { path: "/antologias", priority: 0.5, changeFrequency: "weekly" },
  { path: "/comunidad", priority: 0.5, changeFrequency: "daily" },
  { path: "/premium", priority: 0.6, changeFrequency: "monthly" },
  { path: "/convertirme-en-creador", priority: 0.5, changeFrequency: "monthly" },
  { path: "/contacto", priority: 0.3, changeFrequency: "yearly" },
  { path: "/eliminar-cuenta", priority: 0.2, changeFrequency: "yearly" },
  { path: "/terminos", priority: 0.2, changeFrequency: "yearly" },
  { path: "/privacidad", priority: 0.2, changeFrequency: "yearly" },
  { path: "/cookies", priority: 0.2, changeFrequency: "yearly" },
  { path: "/derechos-de-autor", priority: 0.2, changeFrequency: "yearly" },
];

async function loadEntries(): Promise<Entries | null> {
  try {
    const response = await fetch(`${API_URL}/api/sitemap-entries`, {
      headers: { Accept: "application/json" },
      next: { revalidate: 3600 },
    });
    if (!response.ok) return null;
    return ((await response.json()) as { data: Entries }).data;
  } catch {
    return null;
  }
}

function date(value: string | null): Date | undefined {
  if (!value) return undefined;
  const parsed = new Date(value);
  return Number.isNaN(parsed.getTime()) ? undefined : parsed;
}

export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  const entries = await loadEntries();

  return [
    ...STATIC_ROUTES.map((route) => ({
      url: absoluteUrl(route.path),
      changeFrequency: route.changeFrequency,
      priority: route.priority,
    })),
    ...(entries?.books ?? []).map((book) => ({
      url: absoluteUrl(`/libro/${encodeURIComponent(book.slug)}`),
      lastModified: date(book.updated_at),
      changeFrequency: "weekly" as const,
      priority: 0.8,
    })),
    ...(entries?.anthologies ?? []).map((anthology) => ({
      url: absoluteUrl(`/antologias/${encodeURIComponent(anthology.slug)}`),
      lastModified: date(anthology.updated_at),
      changeFrequency: "weekly" as const,
      priority: 0.4,
    })),
    ...(entries?.creators ?? []).map((creator) => ({
      url: absoluteUrl(`/u/${encodeURIComponent(creator.username)}`),
      lastModified: date(creator.updated_at),
      changeFrequency: "weekly" as const,
      priority: 0.4,
    })),
  ];
}
