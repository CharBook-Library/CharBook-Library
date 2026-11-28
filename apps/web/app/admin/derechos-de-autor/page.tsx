"use client";

import { useState } from "react";
import Link from "next/link";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { ChevronLeft, ChevronRight, Copyright } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { apiClient } from "@/lib/api-client";

type Notice = {
  id: number;
  reference: string;
  status: string;
  status_label: string;
  content_url: string;
  book: { id: number; title: string; slug: string } | null;
  content_owner: { id: number; name: string; email: string } | null;
  work_description: string;
  facts: string;
  filer: { name: string; capacity: string; represented_name: string | null; email: string; alt_email: string | null; phone: string | null; address: string };
  counter_notice: (Record<string, string | null> & { basis_label?: string }) | null;
  created_at: string | null;
  content_removed_at: string | null;
  counter_received_at: string | null;
  resolved_at: string | null;
  admin_notes: string | null;
};

type NoticeList = {
  data: Notice[];
  meta: { current_page: number; last_page: number; total: number };
  statuses: Array<{ value: string; label: string }>;
};

type ApiError = { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };

const ACTIONS: Array<{ status: string; label: string }> = [
  { status: "in_review", label: "En revisión" },
  { status: "content_removed", label: "Contenido retirado" },
  { status: "rejected", label: "Rechazar aviso" },
  { status: "restored", label: "Contenido restablecido" },
  { status: "closed", label: "Cerrar" },
];

function formatDate(value: string | null) {
  if (!value) return "—";
  return new Date(value).toLocaleString("es-MX", { dateStyle: "medium", timeStyle: "short", timeZone: "America/Mexico_City" });
}

function addBusinessDays(value: string, days: number) {
  const date = new Date(value);
  let added = 0;
  while (added < days) {
    date.setDate(date.getDate() + 1);
    const day = date.getDay();
    if (day !== 0 && day !== 6) added++;
  }
  return date.toLocaleDateString("es-MX", { dateStyle: "medium" });
}

export default function AdminCopyrightPage() {
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);

  const list = useQuery({
    queryKey: ["admin-copyright", status, page],
    queryFn: () => apiClient.get<NoticeList>("/admin/copyright-notices", { params: { status: status || undefined, page } }).then((r) => r.data),
    staleTime: 0,
    placeholderData: (previous) => previous,
  });

  return (
    <div className="space-y-6 p-6 md:p-8">
      <header>
        <h1 className="flex items-center gap-2 font-serif text-2xl font-bold">
          <Copyright className="h-6 w-6 text-primary" aria-hidden /> Avisos de derechos de autor
        </h1>
        <p className="mt-1 max-w-3xl text-sm text-muted-foreground">
          Avisos enviados desde el formulario público. Atiéndelos con rapidez: si cumplen los requisitos, oculta la obra o el
          capítulo desde Obras subidas y marca «Contenido retirado» para avisar al autor. Cada cambio queda en Auditoría.
        </p>
      </header>

      <label className="block max-w-xs space-y-1 text-xs font-medium">
        Estado
        <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} className="h-9 w-full rounded-md border border-border/60 bg-background px-2 text-sm font-normal">
          <option value="">Todos</option>
          {(list.data?.statuses ?? []).map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
        </select>
      </label>

      {list.isLoading ? (
        <Skeleton className="h-48 w-full" />
      ) : list.isError ? (
        <p role="alert" className="text-sm text-destructive">No se pudieron cargar los avisos.</p>
      ) : (list.data?.data.length ?? 0) === 0 ? (
        <p className="rounded-lg border border-dashed border-border/60 px-4 py-8 text-center text-sm text-muted-foreground">No hay avisos.</p>
      ) : (
        <ul className="space-y-4">
          {list.data?.data.map((notice) => <NoticeCard key={notice.id} notice={notice} />)}
        </ul>
      )}

      {list.data && list.data.meta.last_page > 1 && (
        <div className="flex items-center justify-center gap-2">
          <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}><ChevronLeft className="mr-1 h-4 w-4" /> Anteriores</Button>
          <span className="text-xs text-muted-foreground">{list.data.meta.current_page} / {list.data.meta.last_page}</span>
          <Button size="sm" variant="outline" disabled={page >= list.data.meta.last_page} onClick={() => setPage((p) => p + 1)}>Siguientes <ChevronRight className="ml-1 h-4 w-4" /></Button>
        </div>
      )}
    </div>
  );
}

function NoticeCard({ notice }: { notice: Notice }) {
  const queryClient = useQueryClient();
  const [notes, setNotes] = useState("");
  const update = useMutation({
    mutationFn: (nextStatus: string) => apiClient.patch(`/admin/copyright-notices/${notice.id}`, { status: nextStatus, notes }),
    onSuccess: () => {
      setNotes("");
      toast.success("Aviso actualizado.");
      void queryClient.invalidateQueries({ queryKey: ["admin-copyright"] });
    },
    onError: (e: unknown) => {
      const apiError = e as ApiError;
      const first = apiError.response?.data?.errors ? Object.values(apiError.response.data.errors)[0]?.[0] : null;
      toast.error(first ?? apiError.response?.data?.message ?? "No se pudo actualizar.");
    },
  });

  return (
    <li className="rounded-xl border border-border/60 bg-card p-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="font-mono font-semibold">{notice.reference}</p>
        <Badge variant="outline">{notice.status_label}</Badge>
      </div>
      <p className="mt-1 text-xs text-muted-foreground">Recibido: {formatDate(notice.created_at)}</p>
      <p className="mt-2 break-all"><a href={notice.content_url} target="_blank" rel="noopener noreferrer" className="text-primary underline">{notice.content_url}</a></p>
      {notice.book && <p className="text-xs text-muted-foreground">Obra: <Link href={`/libro/${notice.book.slug}`} className="underline">{notice.book.title}</Link>{notice.content_owner ? ` · Autor: ${notice.content_owner.name} (${notice.content_owner.email})` : ""}</p>}
      <dl className="mt-3 grid gap-x-4 gap-y-1 sm:grid-cols-[160px_1fr]">
        <dt className="text-xs text-muted-foreground">Obra protegida</dt><dd>{notice.work_description}</dd>
        <dt className="text-xs text-muted-foreground">Hechos</dt><dd>{notice.facts}</dd>
        <dt className="text-xs text-muted-foreground">Quién avisa</dt>
        <dd>{notice.filer.name} · {notice.filer.capacity}{notice.filer.represented_name ? ` de ${notice.filer.represented_name}` : ""} · {notice.filer.email}{notice.filer.phone ? ` · ${notice.filer.phone}` : ""}</dd>
        <dt className="text-xs text-muted-foreground">Domicilio</dt><dd>{notice.filer.address}</dd>
      </dl>
      {notice.counter_notice && (
        <div className="mt-3 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3">
          <p className="font-medium">Contra-aviso · {formatDate(notice.counter_received_at)}</p>
          <p className="text-xs">{notice.counter_notice.filer_name} · {notice.counter_notice.email} · {notice.counter_notice.basis_label}</p>
          <p className="mt-1">{notice.counter_notice.justification}</p>
          {notice.counter_received_at && (
            <p className="mt-1 text-xs text-muted-foreground">
              Si quien avisó no prueba un procedimiento legal, restablece entre el {addBusinessDays(notice.counter_received_at, 10)} y el {addBusinessDays(notice.counter_received_at, 15)}.
            </p>
          )}
        </div>
      )}
      {notice.admin_notes && <pre className="mt-3 whitespace-pre-wrap rounded-md bg-muted/40 p-2 text-xs">{notice.admin_notes}</pre>}
      <div className="mt-3 space-y-2">
        <label htmlFor={`notes-${notice.id}`} className="text-xs font-medium">Nota interna (obligatoria para cambiar el estado)</label>
        <textarea id={`notes-${notice.id}`} value={notes} onChange={(e) => setNotes(e.target.value)} className="min-h-16 w-full rounded-md border border-border/60 bg-background px-3 py-2 text-sm" />
        <div className="flex flex-wrap gap-2">
          {ACTIONS.filter((action) => action.status !== notice.status).map((action) => (
            <Button key={action.status} size="sm" variant="outline" disabled={update.isPending || notes.trim().length < 5} onClick={() => update.mutate(action.status)}>
              {action.label}
            </Button>
          ))}
        </div>
      </div>
    </li>
  );
}
