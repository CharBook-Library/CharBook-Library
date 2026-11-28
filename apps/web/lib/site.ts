function resolveSiteUrl(): string {
  for (const candidate of [process.env.NEXT_PUBLIC_SITE_URL, process.env.NEXT_PUBLIC_APP_URL]) {
    const value = candidate?.trim();
    if (!value) continue;
    try {
      const url = new URL(value);
      if (url.protocol === "https:" || url.protocol === "http:") return url.origin;
    } catch {
      continue;
    }
  }
  return "http://localhost:3000";
}

export const SITE_URL = resolveSiteUrl();

export const SITE_NAME = "CharBook Library";

export const INDEXING_ENABLED =
  process.env.NODE_ENV === "production" &&
  SITE_URL.startsWith("https://") &&
  process.env.NEXT_PUBLIC_ALLOW_INDEXING === "true";

export function absoluteUrl(path: string): string {
  return `${SITE_URL}${path.startsWith("/") ? path : `/${path}`}`;
}
