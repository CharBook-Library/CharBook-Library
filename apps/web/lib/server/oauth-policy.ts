const RETURN_ORIGIN = "https://charbook.invalid";

export function safeLocalReturnPath(raw: string | null | undefined): string {
  if (!raw?.startsWith("/") || raw.startsWith("//")) return "/";

  try {
    const url = new URL(raw, RETURN_ORIGIN);
    if (url.origin !== RETURN_ORIGIN || url.pathname.startsWith("//")) return "/";
    return url.pathname + url.search + url.hash;
  } catch {
    return "/";
  }
}
