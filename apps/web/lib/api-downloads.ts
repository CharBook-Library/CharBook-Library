"use client";

import { apiClient } from "./api-client";

export type DownloadFormat = "pdf" | "epub";

export interface WorkDownloadStatus {
  code: string;
  format: DownloadFormat;
  status: "pending" | "ready" | "failed" | "expired";
  message: string | null;
  download_url: string | null;
  filename: string | null;
  size: number | null;
}

export const downloadsApi = {
  request: (slug: string, format: DownloadFormat) =>
    apiClient
      .post<{ data: WorkDownloadStatus }>(`/books/${encodeURIComponent(slug)}/downloads`, { format })
      .then((r) => r.data.data),

  status: (code: string) =>
    apiClient
      .get<{ data: WorkDownloadStatus }>(`/downloads/${encodeURIComponent(code)}`)
      .then((r) => r.data.data),
};
