"use client";

import { apiClient } from "./api-client";

export type SummaryScope = "chapter" | "recap";

export interface SummaryResponse {
  status: "pending" | "ready" | "failed";
  kind: string;
  summary: string | null;
  message: string | null;
  generated_at: string | null;
}

export const summariesApi = {
  chapter: (slug: string, number: number, scope: SummaryScope) =>
    apiClient
      .post<SummaryResponse>(`/books/${encodeURIComponent(slug)}/chapters/${number}/summary`, { scope })
      .then((r) => r.data),

  epub: (slug: string, index: number, scope: SummaryScope) =>
    apiClient
      .post<SummaryResponse>(`/books/${encodeURIComponent(slug)}/epub-summary`, { scope, index })
      .then((r) => r.data),
};
