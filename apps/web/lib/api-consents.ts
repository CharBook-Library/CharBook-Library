"use client";

import { apiClient } from "./api-client";

export interface ConsentRecordItem {
  id: number;
  reference: string;
  user: { id: number; name: string | null; email: string | null; username: string | null; exists: boolean } | null;
  kind: string;
  kind_label: string;
  action: string;
  action_label: string;
  document: { version: string; sha256: string | null; title: string | null; published_at: string | null } | null;
  choices: Record<string, unknown> | null;
  choices_label: string | null;
  method: string;
  method_label: string;
  source: string;
  source_label: string;
  occurred_at_utc: string;
  occurred_at_local: string;
  evidence: { ip_address: string | null; user_agent: string | null; email_matches_current: boolean | null } | null;
  evidence_pruned: boolean;
  record_hash: string;
  prev_hash: string;
  evidence_sha256: string;
  verification?: { hash_ok: boolean; link_ok: boolean; evidence: "ok" | "pruned" | "altered"; valid: boolean };
}

export interface ConsentFilters {
  user?: string;
  from?: string;
  to?: string;
  kind?: string;
  action?: string;
  version?: string;
  page?: number;
}

export interface ConsentListResponse {
  data: ConsentRecordItem[];
  meta: { current_page: number; last_page: number; total: number };
  filters: {
    kinds: Array<{ value: string; label: string }>;
    actions: Array<{ value: string; label: string }>;
    versions: Array<{ type: string; version: string; published_at: string | null }>;
  };
  timezone: string;
}

export interface ConsentUserHistory {
  user: { id: number; exists: boolean; name?: string; email?: string; username?: string; created_at?: string | null };
  status: {
    pending: string[];
    first_time: boolean;
    documents: Record<string, { current_version: string | null; accepted_version: string | null; accepted_at: string | null }>;
  } | null;
  records: ConsentRecordItem[];
  timezone: string;
}

export interface ConsentChainResult {
  valid: boolean;
  checked: number;
  evidence_pruned: number;
  head_records: number;
  first_problem: { record_id: number | null; uuid: string | null; reason: string } | null;
  dedicated_key: boolean;
  verified_at: string;
}

function clean(filters: ConsentFilters): Record<string, string | number> {
  const params: Record<string, string | number> = {};
  for (const [key, value] of Object.entries(filters)) {
    if (value !== undefined && value !== null && value !== "") params[key] = value;
  }
  return params;
}

export const consentAdminApi = {
  list: (filters: ConsentFilters) =>
    apiClient.get<ConsentListResponse>("/admin/consents", { params: clean(filters) }).then((r) => r.data),
  show: (id: number) =>
    apiClient.get<{ data: ConsentRecordItem }>(`/admin/consents/${id}`).then((r) => r.data.data),
  user: (userId: number) =>
    apiClient.get<ConsentUserHistory>(`/admin/users/${userId}/consents`).then((r) => r.data),
  verify: () => apiClient.get<{ data: ConsentChainResult }>("/admin/consents/verify").then((r) => r.data.data),
};
