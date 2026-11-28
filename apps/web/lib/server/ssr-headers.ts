const IP_PATTERN = /^[0-9A-Fa-f:.]{2,45}$/;

type HeaderGetter = (name: string) => string | null | undefined;

export function clientIpFromHeaders(get: HeaderGetter, trustedHeader?: string): string | null {
  const configured = trustedHeader?.trim().toLowerCase();
  const forwarded = get("x-forwarded-for")?.split(",");
  const candidates = [configured ? get(configured) : null, forwarded?.[forwarded.length - 1]];
  for (const candidate of candidates) {
    const value = candidate?.trim();
    if (value && IP_PATTERN.test(value)) return value;
  }
  return null;
}

export function ssrApiHeaders(
  key: string | undefined,
  perClient: boolean,
  get: HeaderGetter | null,
  trustedHeader?: string,
): Record<string, string> {
  const secret = key?.trim();
  if (!secret) return {};
  const result: Record<string, string> = { "X-SSR-Key": secret };
  if (perClient && get) {
    const ip = clientIpFromHeaders(get, trustedHeader);
    if (ip) result["X-SSR-Client-IP"] = ip;
  }
  return result;
}
