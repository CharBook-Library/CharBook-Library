"use client";

import { useState } from "react";
import Link from "next/link";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useTranslations } from "next-intl";
import axios from "axios";
import { CheckCircle2, CircleHelp, LifeBuoy, Send } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { Textarea } from "@/components/ui/textarea";
import { useAuth } from "@/hooks/use-auth";
import { supportTicketsApi } from "@/lib/api-creator";
import type {
  SupportTicket,
  SupportTicketCategory,
  SupportTicketInput,
} from "@/lib/types";

const CATEGORIES: SupportTicketCategory[] = [
  "technical",
  "account",
  "reading",
  "payments",
  "other",
];

type ApiErrorResponse = {
  message?: string;
  errors?: Record<string, string[]>;
};

export default function SupportPage() {
  const t = useTranslations("support");
  const { isAuthenticated, isLoading: isAuthLoading } = useAuth();
  const queryClient = useQueryClient();
  const [confirmation, setConfirmation] = useState<SupportTicket | null>(null);
  const [form, setForm] = useState<SupportTicketInput>({
    subject: "",
    category: "technical",
    description: "",
  });

  const ticketsQuery = useQuery({
    queryKey: ["support-tickets"],
    queryFn: supportTicketsApi.mine,
    enabled: isAuthenticated,
    refetchInterval: 30_000,
  });

  const createTicket = useMutation({
    mutationFn: supportTicketsApi.create,
    onSuccess: async (ticket) => {
      setConfirmation(ticket);
      setForm({ subject: "", category: "technical", description: "" });
      await queryClient.invalidateQueries({ queryKey: ["support-tickets"] });
    },
  });

  if (isAuthLoading) {
    return (
      <main className="mx-auto max-w-6xl px-4 py-10 md:px-6">
        <Skeleton className="mb-6 h-10 w-64" />
        <Skeleton className="h-96 w-full rounded-xl" />
      </main>
    );
  }

  if (!isAuthenticated) {
    return (
      <main className="mx-auto max-w-3xl px-4 py-12 md:px-6">
        <Card className="items-center border-border/60 p-8 text-center">
          <CircleHelp className="h-10 w-10 text-primary" aria-hidden="true" />
          <h1 className="font-serif text-2xl font-bold">{t("title")}</h1>
          <p className="max-w-md text-sm text-muted-foreground">{t("login_required")}</p>
          <Button asChild>
            <Link href="/login">{t("login_action")}</Link>
          </Button>
        </Card>
      </main>
    );
  }

  return (
    <main className="mx-auto max-w-6xl space-y-7 px-4 py-8 md:px-6 md:py-10">
      <header className="max-w-2xl">
        <div className="mb-3 inline-flex h-10 w-10 items-center justify-center rounded-lg border border-primary/25 bg-primary/10 text-primary">
          <LifeBuoy className="h-5 w-5" aria-hidden="true" />
        </div>
        <h1 className="font-serif text-3xl font-bold tracking-tight text-balance">{t("title")}</h1>
        <p className="mt-2 text-sm leading-6 text-muted-foreground">{t("intro")}</p>
      </header>

      {confirmation && (
        <section
          aria-live="polite"
          className="flex flex-col gap-3 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 sm:flex-row sm:items-center sm:justify-between"
        >
          <div className="flex items-start gap-3">
            <CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0 text-emerald-500" aria-hidden="true" />
            <div>
              <h2 className="font-semibold">{t("success_title")}</h2>
              <p className="mt-1 text-sm text-muted-foreground">{t("success_body")}</p>
            </div>
          </div>
          <div className="shrink-0 rounded-lg border border-emerald-500/25 bg-background/70 px-4 py-2">
            <span className="block text-xs text-muted-foreground">{t("folio_label")}</span>
            <strong className="font-mono text-sm tracking-wide">{confirmation.folio}</strong>
          </div>
        </section>
      )}

      <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,0.9fr)_minmax(20rem,1.1fr)]">
        <Card className="border-border/60 p-5 sm:p-6">
          <div>
            <h2 className="text-lg font-semibold">{t("form_title")}</h2>
            <p className="mt-1 text-sm text-muted-foreground">{t("privacy_note")}</p>
          </div>

          <form
            className="space-y-4"
            onSubmit={(event) => {
              event.preventDefault();
              if (createTicket.isPending) return;
              createTicket.mutate(form);
            }}
          >
            <div className="space-y-2">
              <label htmlFor="support-subject" className="text-sm font-medium">
                {t("subject")}
              </label>
              <Input
                id="support-subject"
                required
                minLength={5}
                maxLength={120}
                value={form.subject}
                placeholder={t("subject_placeholder")}
                onChange={(event) =>
                  setForm((current) => ({ ...current, subject: event.target.value }))
                }
                className="h-10"
              />
            </div>

            <div className="space-y-2">
              <label htmlFor="support-category" className="text-sm font-medium">
                {t("category")}
              </label>
              <select
                id="support-category"
                required
                value={form.category}
                onChange={(event) =>
                  setForm((current) => ({
                    ...current,
                    category: event.target.value as SupportTicketCategory,
                  }))
                }
                className="h-10 w-full rounded-lg border border-input bg-background px-3 text-sm outline-none transition-colors focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
              >
                {CATEGORIES.map((category) => (
                  <option key={category} value={category}>
                    {t(`category_${category}`)}
                  </option>
                ))}
              </select>
            </div>

            <div className="space-y-2">
              <label htmlFor="support-description" className="text-sm font-medium">
                {t("description")}
              </label>
              <Textarea
                id="support-description"
                required
                minLength={20}
                maxLength={5000}
                rows={6}
                value={form.description}
                placeholder={t("description_placeholder")}
                onChange={(event) =>
                  setForm((current) => ({ ...current, description: event.target.value }))
                }
              />
              <p className="text-xs text-muted-foreground">
                {form.description.length}/5000
              </p>
            </div>

            {createTicket.isError && (
              <p role="alert" className="text-sm text-destructive">
                {getSubmitError(createTicket.error) ?? t("submit_error")}
              </p>
            )}

            <Button type="submit" disabled={createTicket.isPending} className="w-full sm:w-auto">
              <Send className="mr-2 h-4 w-4" aria-hidden="true" />
              {createTicket.isPending ? t("sending") : t("send")}
            </Button>
          </form>
        </Card>

        <section aria-labelledby="support-history-title" className="space-y-3">
          <div>
            <h2 id="support-history-title" className="text-lg font-semibold">
              {t("history_title")}
            </h2>
          </div>

          {ticketsQuery.isLoading ? (
            <div className="space-y-3">
              <Skeleton className="h-24 rounded-xl" />
              <Skeleton className="h-24 rounded-xl" />
            </div>
          ) : ticketsQuery.isError ? (
            <Card className="items-start border-border/60 p-5">
              <p role="alert" className="text-sm text-destructive">{t("load_error")}</p>
              <Button variant="outline" size="sm" onClick={() => ticketsQuery.refetch()}>
                {t("retry")}
              </Button>
            </Card>
          ) : !ticketsQuery.data?.data.length ? (
            <Card className="items-center border-dashed border-border/60 py-12 text-center">
              <LifeBuoy className="mb-2 h-8 w-8 text-muted-foreground/50" aria-hidden="true" />
              <p className="max-w-xs text-sm text-muted-foreground">{t("empty")}</p>
            </Card>
          ) : (
            <ul className="space-y-3">
              {ticketsQuery.data.data.map((ticket) => (
                <li key={ticket.id}>
                  <Card className="gap-3 border-border/60 p-4">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="font-mono text-xs font-semibold tracking-wide text-primary">
                          {ticket.folio}
                        </p>
                        <h3 className="mt-1 break-words font-medium">{ticket.subject}</h3>
                      </div>
                      <Badge variant="outline" className={statusClass(ticket.status)}>
                        {t(`status_${ticket.status}`)}
                      </Badge>
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                      <span>{t(`category_${ticket.category}`)}</span>
                      <time dateTime={ticket.created_at}>
                        {t("created_at", { date: formatDate(ticket.created_at) })}
                      </time>
                    </div>
                    {ticket.staff_response && (
                      <div className="rounded-lg border border-border/60 bg-muted/40 p-3">
                        <p className="text-xs font-semibold">{t("staff_response")}</p>
                        <p className="mt-1 whitespace-pre-wrap break-words text-sm text-muted-foreground">
                          {ticket.staff_response}
                        </p>
                      </div>
                    )}
                  </Card>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
    </main>
  );
}

function getSubmitError(error: unknown): string | null {
  if (!axios.isAxiosError<ApiErrorResponse>(error)) return null;

  const validationMessage = Object.values(error.response?.data?.errors ?? {})
    .flat()
    .find((message) => typeof message === "string");

  return validationMessage ?? error.response?.data?.message ?? null;
}

function statusClass(status: SupportTicket["status"]): string {
  switch (status) {
    case "open":
      return "border-amber-500/40 bg-amber-500/10 text-amber-500";
    case "in_review":
      return "border-sky-500/40 bg-sky-500/10 text-sky-500";
    case "resolved":
      return "border-emerald-500/40 bg-emerald-500/10 text-emerald-500";
  }
}

function formatDate(value: string): string {
  return new Intl.DateTimeFormat(undefined, {
    dateStyle: "medium",
    timeStyle: "short",
  }).format(new Date(value));
}
