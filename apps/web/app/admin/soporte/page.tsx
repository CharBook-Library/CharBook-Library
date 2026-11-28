"use client";

import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import axios from "axios";
import { ChevronLeft, ChevronRight, LifeBuoy, MessageSquareText } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { Textarea } from "@/components/ui/textarea";
import { staffApi } from "@/lib/api-creator";
import type { SupportTicket, SupportTicketStatus } from "@/lib/types";
import { toast } from "sonner";

const STATUS_FILTERS: Array<{ key: SupportTicketStatus | "all"; label: string }> = [
  { key: "open", label: "Recibidos" },
  { key: "in_review", label: "En revisión" },
  { key: "resolved", label: "Resueltos" },
  { key: "all", label: "Todos" },
];

const CATEGORY_LABELS: Record<SupportTicket["category"], string> = {
  technical: "Problema técnico",
  account: "Acceso a la cuenta",
  reading: "Lectura o catálogo",
  payments: "Pagos y monedas",
  other: "Otro",
};

type ApiErrorResponse = {
  message?: string;
  errors?: Record<string, string[]>;
};

export default function AdminSupportPage() {
  const queryClient = useQueryClient();
  const [status, setStatus] = useState<SupportTicketStatus | "all">("open");
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<SupportTicket | null>(null);
  const [responseDraft, setResponseDraft] = useState("");

  const ticketsQuery = useQuery({
    queryKey: ["admin-support-tickets", { status, page }],
    queryFn: () => staffApi.supportTickets.list({ status, page }),
    refetchInterval: 30_000,
  });

  const updateTicket = useMutation({
    mutationFn: ({ id, nextStatus }: { id: number; nextStatus: SupportTicketStatus }) =>
      staffApi.supportTickets.update(id, {
        status: nextStatus,
        staff_response: nextStatus === "resolved" ? responseDraft.trim() : null,
      }),
    onSuccess: (ticket) => {
      setSelected(ticket);
      setResponseDraft(ticket.staff_response ?? "");
      queryClient.invalidateQueries({ queryKey: ["admin-support-tickets"] });
      toast.success(
        ticket.status === "resolved"
          ? `El ticket ${ticket.folio} fue resuelto.`
          : `El ticket ${ticket.folio} está en revisión.`,
      );
    },
    onError: (error: unknown) =>
      toast.error(getApiError(error) ?? "No se pudo actualizar el ticket."),
  });

  function chooseStatus(nextStatus: SupportTicketStatus | "all") {
    setStatus(nextStatus);
    setPage(1);
    setSelected(null);
    setResponseDraft("");
  }

  function selectTicket(ticket: SupportTicket) {
    setSelected(ticket);
    setResponseDraft(ticket.staff_response ?? "");
  }

  return (
    <div className="space-y-6 p-6 md:p-8">
      <header>
        <h1 className="font-serif text-3xl font-bold tracking-tight">Tickets de soporte</h1>
        <p className="mt-1 text-sm text-muted-foreground">
          Revisa las incidencias de lectores y registra el seguimiento desde aquí.
        </p>
      </header>

      <div className="flex flex-wrap gap-2" aria-label="Filtrar tickets por estado">
        {STATUS_FILTERS.map((filter) => (
          <Button
            key={filter.key}
            type="button"
            variant={status === filter.key ? "default" : "outline"}
            size="sm"
            onClick={() => chooseStatus(filter.key)}
            aria-pressed={status === filter.key}
          >
            {filter.label}
          </Button>
        ))}
      </div>

      {ticketsQuery.isLoading ? (
        <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_380px]">
          <div className="space-y-2">
            {Array.from({ length: 4 }).map((_, index) => (
              <Skeleton key={index} className="h-20 rounded-xl" />
            ))}
          </div>
          <Skeleton className="h-72 rounded-xl" />
        </div>
      ) : ticketsQuery.isError ? (
        <Card className="items-start border-border/60 p-5">
          <p role="alert" className="text-sm text-destructive">
            No se pudo cargar la bandeja de soporte.
          </p>
          <Button variant="outline" size="sm" onClick={() => ticketsQuery.refetch()}>
            Reintentar
          </Button>
        </Card>
      ) : (
        <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_380px]">
          <section aria-label="Tickets recibidos" className="min-w-0 space-y-2">
            {!ticketsQuery.data?.data.length ? (
              <Card className="items-center border-dashed border-border/60 py-16 text-center">
                <LifeBuoy className="mb-3 h-9 w-9 text-muted-foreground/50" aria-hidden="true" />
                <p className="text-sm text-muted-foreground">
                  No hay tickets en este estado.
                </p>
              </Card>
            ) : (
              ticketsQuery.data.data.map((ticket) => (
                <button
                  key={ticket.id}
                  type="button"
                  aria-pressed={selected?.id === ticket.id}
                  onClick={() => selectTicket(ticket)}
                  className={`w-full rounded-xl text-left outline-none transition-colors focus-visible:ring-2 focus-visible:ring-primary ${
                    selected?.id === ticket.id
                      ? "ring-1 ring-primary/60"
                      : "hover:ring-1 hover:ring-primary/40"
                  }`}
                >
                  <Card className="gap-3 border-border/60 p-4">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                      <div className="min-w-0">
                        <span className="font-mono text-xs font-semibold tracking-wide text-primary">
                          {ticket.folio}
                        </span>
                        <h2 className="mt-1 break-words font-semibold">{ticket.subject}</h2>
                      </div>
                      <StatusBadge status={ticket.status} />
                    </div>
                    <div className="flex flex-wrap justify-between gap-2 text-xs text-muted-foreground">
                      <span>
                        {ticket.user?.name ?? "Lector"}
                        {ticket.user?.username ? ` · @${ticket.user.username}` : ""}
                      </span>
                      <span>{CATEGORY_LABELS[ticket.category]}</span>
                    </div>
                  </Card>
                </button>
              ))
            )}

            {ticketsQuery.data && ticketsQuery.data.meta.last_page > 1 && (
              <div className="flex items-center justify-center gap-3 pt-3">
                <Button
                  variant="outline"
                  size="sm"
                  disabled={page === 1}
                  onClick={() => setPage((current) => current - 1)}
                >
                  <ChevronLeft className="mr-1 h-4 w-4" aria-hidden="true" />
                  Anterior
                </Button>
                <span className="text-sm text-muted-foreground">
                  {ticketsQuery.data.meta.current_page} / {ticketsQuery.data.meta.last_page}
                </span>
                <Button
                  variant="outline"
                  size="sm"
                  disabled={page >= ticketsQuery.data.meta.last_page}
                  onClick={() => setPage((current) => current + 1)}
                >
                  Siguiente
                  <ChevronRight className="ml-1 h-4 w-4" aria-hidden="true" />
                </Button>
              </div>
            )}
          </section>

          <aside className="lg:sticky lg:top-20">
            {!selected ? (
              <Card className="items-center border-dashed border-border/60 py-16 text-center">
                <MessageSquareText className="mb-3 h-8 w-8 text-muted-foreground/50" aria-hidden="true" />
                <p className="text-sm text-muted-foreground">
                  Selecciona un ticket para consultar los detalles.
                </p>
              </Card>
            ) : (
              <Card className="gap-5 border-border/60 p-5">
                <div>
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="font-mono text-xs font-semibold tracking-wide text-primary">
                      {selected.folio}
                    </span>
                    <StatusBadge status={selected.status} />
                  </div>
                  <h2 className="mt-2 text-lg font-semibold">{selected.subject}</h2>
                  <p className="mt-1 text-xs text-muted-foreground">
                    {selected.user?.name ?? "Lector"}
                    {selected.user?.username ? ` · @${selected.user.username}` : ""}
                    {" · "}
                    {CATEGORY_LABELS[selected.category]}
                  </p>
                </div>

                <div>
                  <p className="mb-1 text-xs font-semibold text-muted-foreground">Descripción</p>
                  <p className="whitespace-pre-wrap break-words text-sm leading-6">
                    {selected.description}
                  </p>
                </div>

                {selected.status === "resolved" ? (
                  <div className="rounded-lg border border-emerald-500/25 bg-emerald-500/10 p-3">
                    <p className="text-xs font-semibold">Respuesta enviada al lector</p>
                    <p className="mt-1 whitespace-pre-wrap break-words text-sm text-muted-foreground">
                      {selected.staff_response}
                    </p>
                    {selected.resolver && (
                      <p className="mt-2 text-xs text-muted-foreground">
                        Resuelto por {selected.resolver.name}
                      </p>
                    )}
                  </div>
                ) : (
                  <>
                    <div className="space-y-2">
                      <label htmlFor="support-staff-response" className="text-sm font-medium">
                        Respuesta visible para el lector
                      </label>
                      <Textarea
                        id="support-staff-response"
                        value={responseDraft}
                        onChange={(event) => setResponseDraft(event.target.value)}
                        maxLength={2000}
                        rows={4}
                        placeholder="Describe qué se revisó o cómo se resolvió."
                      />
                      <p className="text-xs text-muted-foreground">
                        {responseDraft.length}/2000 caracteres. Resolver requiere al menos 5.
                      </p>
                    </div>
                    <div className="flex flex-col gap-2 sm:flex-row">
                      <Button
                        type="button"
                        variant="outline"
                        disabled={updateTicket.isPending}
                        onClick={() =>
                          updateTicket.mutate({
                            id: selected.id,
                            nextStatus: "in_review",
                          })
                        }
                      >
                        Marcar en revisión
                      </Button>
                      <Button
                        type="button"
                        disabled={updateTicket.isPending || responseDraft.trim().length < 5}
                        onClick={() =>
                          updateTicket.mutate({
                            id: selected.id,
                            nextStatus: "resolved",
                          })
                        }
                      >
                        {updateTicket.isPending ? "Guardando…" : "Resolver ticket"}
                      </Button>
                    </div>
                  </>
                )}
              </Card>
            )}
          </aside>
        </div>
      )}
    </div>
  );
}

function StatusBadge({ status }: { status: SupportTicketStatus }) {
  const labels: Record<SupportTicketStatus, string> = {
    open: "Recibido",
    in_review: "En revisión",
    resolved: "Resuelto",
  };
  const classes: Record<SupportTicketStatus, string> = {
    open: "border-amber-500/40 bg-amber-500/10 text-amber-500",
    in_review: "border-sky-500/40 bg-sky-500/10 text-sky-500",
    resolved: "border-emerald-500/40 bg-emerald-500/10 text-emerald-500",
  };

  return (
    <Badge variant="outline" className={classes[status]}>
      {labels[status]}
    </Badge>
  );
}

function getApiError(error: unknown): string | null {
  if (!axios.isAxiosError<ApiErrorResponse>(error)) return null;

  return (
    Object.values(error.response?.data?.errors ?? {}).flat()[0] ??
    error.response?.data?.message ??
    null
  );
}
