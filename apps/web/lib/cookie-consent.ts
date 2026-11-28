"use client";

import { apiClient } from "./api-client";

export const CONSENT_COOKIE = "charbook_consent";
export const CONSENT_SCHEMA = 1;
export const CONSENT_CHANGE_EVENT = "charbook:consent-change";
export const OPEN_PREFERENCES_EVENT = "charbook:open-cookie-preferences";

const MAX_AGE_SECONDS = 60 * 60 * 24 * 365;
const VISITOR_KEY = "charbook:visitor-id";
const LEGACY_VISITOR_KEYS = ["cb_visitor_key"];
const VIEWED_PREFIX = "charbook:viewed-book:";
const PENDING_SYNC_KEY = "charbook:consent-sync";

export type ConsentMethod = "accept_all_button" | "reject_optional_button" | "save_preferences_button";
export type ConsentSource = "web.cookie_banner" | "web.cookie_settings";

export interface ConsentState {
  schema: number;
  analytics: boolean;
  savedAt: string;
  id: string;
}

function randomId(): string {
  if (typeof crypto.randomUUID === "function") return crypto.randomUUID();
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export function readConsent(): ConsentState | null {
  if (typeof document === "undefined") return null;
  const match = document.cookie.match(new RegExp(`(?:^|;\\s*)${CONSENT_COOKIE}=([^;]*)`));
  if (!match) return null;
  try {
    const parsed = JSON.parse(decodeURIComponent(match[1])) as Partial<ConsentState>;
    if (parsed.schema !== CONSENT_SCHEMA || typeof parsed.analytics !== "boolean" || typeof parsed.id !== "string") {
      return null;
    }
    return { schema: parsed.schema, analytics: parsed.analytics, savedAt: String(parsed.savedAt ?? ""), id: parsed.id };
  } catch {
    return null;
  }
}

export function hasAnalyticsConsent(): boolean {
  return readConsent()?.analytics === true;
}

export function clearMeasurementStorage(): void {
  document.cookie = "charbook_visitor_id=; path=/; max-age=0; samesite=lax";
  try {
    window.localStorage.removeItem(VISITOR_KEY);
    for (const key of LEGACY_VISITOR_KEYS) window.localStorage.removeItem(key);
    const viewed: string[] = [];
    for (let index = 0; index < window.localStorage.length; index++) {
      const key = window.localStorage.key(index);
      if (key?.startsWith(VIEWED_PREFIX)) viewed.push(key);
    }
    viewed.forEach((key) => window.localStorage.removeItem(key));
  } catch {
    return;
  }
}

export async function saveConsent(analytics: boolean, method: ConsentMethod, source: ConsentSource): Promise<ConsentState> {
  const previous = readConsent();
  const state: ConsentState = {
    schema: CONSENT_SCHEMA,
    analytics,
    savedAt: new Date().toISOString(),
    id: previous?.id ?? randomId(),
  };
  const secure = window.location.protocol === "https:" ? "; secure" : "";
  document.cookie = `${CONSENT_COOKIE}=${encodeURIComponent(JSON.stringify(state))}; path=/; max-age=${MAX_AGE_SECONDS}; samesite=lax${secure}`;

  if (!analytics) clearMeasurementStorage();
  window.dispatchEvent(new CustomEvent(CONSENT_CHANGE_EVENT, { detail: state }));

  const payload = { consent_id: state.id, analytics, method, source };
  try {
    await apiClient.post("/consents/cookies", payload);
    window.localStorage.removeItem(PENDING_SYNC_KEY);
  } catch {
    try {
      window.localStorage.setItem(PENDING_SYNC_KEY, JSON.stringify(payload));
    } catch {
      return state;
    }
  }

  return state;
}

export async function retryPendingConsentSync(): Promise<void> {
  let payload: unknown = null;
  try {
    payload = JSON.parse(window.localStorage.getItem(PENDING_SYNC_KEY) ?? "null");
  } catch {
    return;
  }
  if (!payload || typeof payload !== "object") return;
  try {
    await apiClient.post("/consents/cookies", payload);
    window.localStorage.removeItem(PENDING_SYNC_KEY);
  } catch {
    return;
  }
}

export function getVisitorId(): string | null {
  if (!hasAnalyticsConsent()) return null;
  try {
    const existing = window.localStorage.getItem(VISITOR_KEY);
    if (existing) return existing;
    const created = randomId();
    window.localStorage.setItem(VISITOR_KEY, created);
    return created;
  } catch {
    return null;
  }
}

export function openCookiePreferences(): void {
  window.dispatchEvent(new Event(OPEN_PREFERENCES_EVENT));
}
