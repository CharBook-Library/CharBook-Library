"use client";

import { queryOptions } from "@tanstack/react-query";
import { apiClient } from "./api-client";

export type LegalItem = "terms" | "privacy";

export type LegalStatus = {
  pending: LegalItem[];
  first_time: boolean;
  summaries: Partial<Record<LegalItem, string>>;
};

export const LEGAL_REQUIRED_EVENT = "charbook:legal-required";
export const OPEN_LEGAL_DIALOG_EVENT = "charbook:open-legal-dialog";

const PREFS_EVENT = "charbook:legal-prefs";
const DIALOG_EVENT = "charbook:legal-dialog";
const LATER_PREFIX = "charbook:legal-later:";
const SNOOZE_PREFIX = "charbook:legal-reminder:";
const SNOOZE_MS = 3 * 24 * 60 * 60 * 1000;
const LEGAL_PATHS = ["/terminos", "/privacidad", "/cookies", "/ajustes", "/contacto", "/derechos-de-autor"];

const memory = new Map<string, string>();
let dialogOpen = false;

export function legalStatusQuery(userId: number | undefined) {
  return queryOptions({
    queryKey: ["legal", "status", userId] as const,
    queryFn: () => apiClient.get<{ data: LegalStatus }>("/me/legal").then((response) => response.data.data),
  });
}

export function isLegalPath(pathname: string | null): boolean {
  return LEGAL_PATHS.some((path) => pathname?.startsWith(path));
}

export function pendingDocumentsLabel(pending: LegalItem[]): string {
  const parts: string[] = [];
  if (pending.includes("terms")) parts.push("los Términos y Condiciones");
  if (pending.includes("privacy")) parts.push("el Aviso de Privacidad");
  return parts.join(" y ");
}

function read(key: string): string | null {
  try {
    return window.localStorage.getItem(key) ?? memory.get(key) ?? null;
  } catch {
    return memory.get(key) ?? null;
  }
}

function persist(key: string, value: string | null): void {
  try {
    if (value === null) window.localStorage.removeItem(key);
    else window.localStorage.setItem(key, value);
  } catch {
    return;
  }
}

function write(key: string, value: string | null): void {
  if (value === null) memory.delete(key);
  else memory.set(key, value);
  persist(key, value);
  window.dispatchEvent(new Event(PREFS_EVENT));
}

export function subscribeLegalPrefs(callback: () => void): () => void {
  window.addEventListener(PREFS_EVENT, callback);
  window.addEventListener("storage", callback);
  return () => {
    window.removeEventListener(PREFS_EVENT, callback);
    window.removeEventListener("storage", callback);
  };
}

export function hasDeferredSignup(userId: number): boolean {
  return read(LATER_PREFIX + userId) === "1";
}

export function deferSignup(userId: number): void {
  write(LATER_PREFIX + userId, "1");
}

export function isReminderSnoozed(userId: number): boolean {
  const until = Number(read(SNOOZE_PREFIX + userId) ?? 0);
  return Number.isFinite(until) && until > Date.now();
}

export function snoozeReminder(userId: number): void {
  write(SNOOZE_PREFIX + userId, String(Date.now() + SNOOZE_MS));
}

export function clearLegalPrefs(userId: number): void {
  write(LATER_PREFIX + userId, null);
  write(SNOOZE_PREFIX + userId, null);
}

export function openLegalDialog(): void {
  window.dispatchEvent(new Event(OPEN_LEGAL_DIALOG_EVENT));
}

export function setLegalDialogOpen(open: boolean): void {
  if (dialogOpen === open) return;
  dialogOpen = open;
  window.dispatchEvent(new Event(DIALOG_EVENT));
}

export function isLegalDialogOpen(): boolean {
  return dialogOpen;
}

export function subscribeLegalDialog(callback: () => void): () => void {
  window.addEventListener(DIALOG_EVENT, callback);
  return () => window.removeEventListener(DIALOG_EVENT, callback);
}
