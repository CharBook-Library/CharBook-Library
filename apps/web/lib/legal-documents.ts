const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

export type LegalType = "terms" | "privacy" | "cookies";

export type LegalBlock = { type: "p"; text: string } | { type: "ul"; items: string[] };

export interface LegalSectionData {
  id: string;
  title: string;
  blocks: LegalBlock[];
}

export interface LegalDocumentData {
  id: number;
  type: LegalType;
  version: string;
  title: string;
  sha256: string;
  requires_acceptance: boolean;
  published_at: string | null;
  summary: string | null;
  is_current: boolean;
  content: { title: string; intro: string; sections: LegalSectionData[] };
}

export interface LegalVersionData {
  version: string;
  title: string;
  summary: string | null;
  sha256: string;
  requires_acceptance: boolean;
  published_at: string | null;
}

export const LEGAL_ROUTES: Record<LegalType, string> = {
  terms: "/terminos",
  privacy: "/privacidad",
  cookies: "/cookies",
};

async function getJson<T>(path: string, revalidate: number): Promise<T | null> {
  try {
    const response = await fetch(`${API_URL}/api${path}`, {
      headers: { Accept: "application/json" },
      next: { revalidate },
    });
    if (!response.ok) return null;
    const body = (await response.json()) as { data?: T };
    return body.data ?? null;
  } catch {
    return null;
  }
}

export function fetchLegalDocument(type: LegalType): Promise<LegalDocumentData | null> {
  return getJson<LegalDocumentData>(`/legal/${type}`, 300);
}

export function fetchLegalVersion(type: LegalType, version: string): Promise<LegalDocumentData | null> {
  if (!/^[0-9A-Za-z._-]{1,32}$/.test(version)) return Promise.resolve(null);
  return getJson<LegalDocumentData>(`/legal/${type}/versions/${encodeURIComponent(version)}`, 3600);
}

export function fetchLegalVersions(type: LegalType): Promise<LegalVersionData[] | null> {
  return getJson<LegalVersionData[]>(`/legal/${type}/versions`, 300);
}

export function formatLegalDate(value: string | null): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";
  return date.toLocaleDateString("es-MX", { day: "numeric", month: "long", year: "numeric", timeZone: "America/Mexico_City" });
}
