"use client";

import { useState, type FormEvent } from "react";
import { useQuery } from "@tanstack/react-query";
import { ChevronLeft, ChevronRight, Download, FileSignature, Loader2, ShieldAlert, ShieldCheck, UserRound } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Skeleton } from "@/components/ui/skeleton";
import {
  consentAdminApi,
  type ConsentChainResult,
  type ConsentFilters,
  type ConsentRecordItem,
} from "@/lib/api-consents";
import { useAuth } from "@/hooks/use-auth";

type ApiError = { response?: { data?: { message?: string } } };

const PROBLEM_LABELS: Record<string, string> = {
  record_altered: "un registro fue modificado después de guardarse",
  chain_broken: "falta un registro o cambió el orden",
  evidence_altered: "la evidencia técnica de un registro fue modificada",
  evidence_missing: "falta la evidencia técnica de un registro que todavía debía conservarse",
  records_missing_at_end: "faltan registros al final del historial",
};

const EMPTY_FILTERS: ConsentFilters = { user: "", from: "", to: "", kind: "", action: "", version: "" };

export default function ConsentimientosPage() {
  const { isSuperAdmin, isLoading } = useAuth();
  const [draft, setDraft] = useState<ConsentFilters>(EMPTY_FILTERS);
  const [filters, setFilters] = useState<ConsentFilters>(EMPTY_FILTERS);
  const [page, setPage] = useState(1);
  const [recordId, setRecordId] = useState<number | null>(null);
  const [historyUserId, setHistoryUserId] = useState<number | null>(null);
  const [chain, setChain] = useState<ConsentChainResult | null>(null);
  const [verifying, setVerifying] = useState(false);
  const [verifyError, setVerifyError] = useState<string | null>(null);

  const list = useQuery({
    queryKey: ["admin-consents", filters, page],
    queryFn: () => consentAdminApi.list({ ...filters, page }),
    enabled: isSuperAdmin,
    staleTime: 0,
    gcTime: 0,
    placeholderData: (previous) => previous,
  });

  if (isLoading) {
    return (
      <div className="space-y-3 p-6 md:p-8">
        <Skeleton className="h-10 w-72" />
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }

  if (!isSuperAdmin) {
    return (
      <div className="p-6 md:p-8">
        <Card className="border-destructive/30 bg-destructive/5 p-8 text-center">
          <ShieldAlert className="mx-auto mb-3 h-10 w-10 text-destructive/60" aria-hidden />
          <h1 className="font-serif text-xl font-bold">Solo Super Admin</h1>
          <p className="mt-2 text-sm text-muted-foreground">El historial de consentimientos está restringido al super administrador.</p>
        </Card>
      </div>
    );
  }

  const apply = (event: FormEvent) => {
    event.preventDefault();
    setPage(1);
    setFilters({ ...draft });
  };

  const verify = async () => {
    setVerifying(true);
    setVerifyError(null);
    try {
      setChain(await consentAdminApi.verify());
    } catch (e: unknown) {
      setVerifyError((e as ApiError).response?.data?.message ?? "No se pudo verificar. Espera un minuto e inténtalo de nuevo.");
    } finally {
      setVerifying(false);
    }
  };

  const versions = (list.data?.filters.versions ?? []).filter((item) => !draft.kind || item.type === draft.kind);

  return (
    <div className="space-y-6 p-6 md:p-8">
      <header className="flex flex-col gap-3 md:flex-row md:items-end md:justify-between">
        <div>
          <h1 className="flex items-center gap-2 font-serif text-2xl font-bold">
            <FileSignature className="h-6 w-6 text-primary" aria-hidden /> Historial de consentimientos y aceptaciones
          </h1>
          <p className="mt-1 max-w-3xl text-sm text-muted-foreground">
            Cada aceptación se guarda sola, en el momento en que la persona marca la casilla, con la versión exacta del
            documento. Nadie puede crear, editar ni borrar registros desde aquí. Cada consulta queda en Auditoría.
          </p>
        </div>
        <Button variant="outline" onClick={verify} disabled={verifying}>
          {verifying ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <ShieldCheck className="mr-2 h-4 w-4" />}
          Verificar integridad
        </Button>
      </header>

      {chain && (
        <p
          role="status"
          className={`rounded-lg border px-4 py-3 text-sm ${chain.valid ? "border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" : "border-destructive/40 bg-destructive/10 text-destructive"}`}
        >
          {chain.valid
            ? `Historial íntegro: se revisaron ${chain.checked} registros y ninguno fue alterado.`
            : `Se encontró un problema: ${PROBLEM_LABELS[chain.first_problem?.reason ?? ""] ?? "no se pudo validar la cadena"}${chain.first_problem?.record_id ? ` (registro #${chain.first_problem.record_id})` : ""}.`}
          {chain.evidence_pruned > 0 && ` ${chain.evidence_pruned} registros ya no guardan IP ni navegador porque venció su plazo de conservación.`}
          {!chain.dedicated_key && " Falta configurar CONSENT_LEDGER_KEY en el servidor; mientras tanto se usa una llave derivada de APP_KEY."}
        </p>
      )}
      {verifyError && <p role="alert" className="text-sm text-destructive">{verifyError}</p>}

      <form onSubmit={apply} className="grid gap-3 rounded-xl border border-border/60 bg-card p-4 sm:grid-cols-2 lg:grid-cols-6">
        <label className="space-y-1 text-xs font-medium lg:col-span-2">
          Persona (correo, nombre, usuario o ID)
          <input
            value={draft.user ?? ""}
            onChange={(e) => setDraft({ ...draft, user: e.target.value })}
            className="h-9 w-full rounded-md border border-border/60 bg-background px-3 text-sm font-normal"
            placeholder="ana@ejemplo.com"
          />
        </label>
        <label className="space-y-1 text-xs font-medium">
          Desde
          <input type="date" value={draft.from ?? ""} onChange={(e) => setDraft({ ...draft, from: e.target.value })} className="h-9 w-full rounded-md border border-border/60 bg-background px-2 text-sm font-normal" />
        </label>
        <label className="space-y-1 text-xs font-medium">
          Hasta
          <input type="date" value={draft.to ?? ""} onChange={(e) => setDraft({ ...draft, to: e.target.value })} className="h-9 w-full rounded-md border border-border/60 bg-background px-2 text-sm font-normal" />
        </label>
        <label className="space-y-1 text-xs font-medium">
          Tipo
          <select value={draft.kind ?? ""} onChange={(e) => setDraft({ ...draft, kind: e.target.value, version: "" })} className="h-9 w-full rounded-md border border-border/60 bg-background px-2 text-sm font-normal">
            <option value="">Todos</option>
            {(list.data?.filters.kinds ?? []).map((kind) => <option key={kind.value} value={kind.value}>{kind.label}</option>)}
          </select>
        </label>
        <label className="space-y-1 text-xs font-medium">
          Estado
          <select value={draft.action ?? ""} onChange={(e) => setDraft({ ...draft, action: e.target.value })} className="h-9 w-full rounded-md border border-border/60 bg-background px-2 text-sm font-normal">
            <option value="">Todos</option>
            {(list.data?.filters.actions ?? []).map((action) => <option key={action.value} value={action.value}>{action.label}</option>)}
          </select>
        </label>
        <label className="space-y-1 text-xs font-medium">
          Versión
          <select value={draft.version ?? ""} onChange={(e) => setDraft({ ...draft, version: e.target.value })} className="h-9 w-full rounded-md border border-border/60 bg-background px-2 text-sm font-normal">
            <option value="">Todas</option>
            {versions.map((item) => (
              <option key={`${item.type}-${item.version}`} value={item.version}>{item.version}</option>
            ))}
          </select>
        </label>
        <div className="flex items-end gap-2 lg:col-span-5 lg:justify-end">
          <Button type="button" variant="ghost" onClick={() => { setDraft(EMPTY_FILTERS); setFilters(EMPTY_FILTERS); setPage(1); }}>
            Limpiar
          </Button>
          <Button type="submit">Buscar</Button>
        </div>
      </form>

      <section aria-live="polite">
        {list.isLoading ? (
          <Skeleton className="h-64 w-full" />
        ) : list.isError ? (
          <p role="alert" className="rounded-lg border border-destructive/40 px-4 py-3 text-sm text-destructive">
            No se pudo cargar el historial. <Button size="sm" variant="outline" className="ml-2" onClick={() => void list.refetch()}>Reintentar</Button>
          </p>
        ) : (list.data?.data.length ?? 0) === 0 ? (
          <p className="rounded-lg border border-dashed border-border/60 px-4 py-8 text-center text-sm text-muted-foreground">No hay registros con estos filtros.</p>
        ) : (
          <div className="overflow-x-auto rounded-xl border border-border/60 bg-card">
            <table className="w-full min-w-[920px] text-left text-sm">
              <caption className="sr-only">Registros de consentimiento ({list.data?.meta.total})</caption>
              <thead className="border-b border-border/60 bg-muted/40 text-xs uppercase tracking-wide text-muted-foreground">
                <tr>
                  <th scope="col" className="px-3 py-3">Fecha (hora de México)</th>
                  <th scope="col" className="px-3 py-3">Persona</th>
                  <th scope="col" className="px-3 py-3">Qué</th>
                  <th scope="col" className="px-3 py-3">Versión</th>
                  <th scope="col" className="px-3 py-3">Cómo y dónde</th>
                  <th scope="col" className="px-3 py-3"><span className="sr-only">Acciones</span></th>
                </tr>
              </thead>
              <tbody>
                {list.data?.data.map((record) => (
                  <tr key={record.id} className="border-b border-border/40 last:border-0 align-top">
                    <td className="px-3 py-3">
                      <span title={`UTC: ${record.occurred_at_utc}`}>{record.occurred_at_local}</span>
                    </td>
                    <td className="px-3 py-3"><PersonCell record={record} onOpenHistory={setHistoryUserId} /></td>
                    <td className="px-3 py-3">
                      <p className="font-medium">{record.kind_label}</p>
                      <Badge variant="outline" className="mt-1">{record.action_label}</Badge>
                      {record.choices_label && <p className="mt-1 text-xs text-muted-foreground">{record.choices_label}</p>}
                    </td>
                    <td className="px-3 py-3 text-xs">{record.document?.version ?? "—"}</td>
                    <td className="px-3 py-3 text-xs text-muted-foreground">
                      <p>{record.method_label}</p>
                      <p>{record.source_label}</p>
                    </td>
                    <td className="px-3 py-3 text-right">
                      <Button size="sm" variant="outline" onClick={() => setRecordId(record.id)}>Evidencia</Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {list.data && list.data.meta.last_page > 1 && (
          <div className="mt-4 flex items-center justify-center gap-2">
            <Button size="sm" variant="outline" disabled={page <= 1 || list.isFetching} onClick={() => setPage((p) => Math.max(1, p - 1))}>
              <ChevronLeft className="mr-1 h-4 w-4" /> Anteriores
            </Button>
            <span className="px-2 text-xs text-muted-foreground">{list.data.meta.current_page} / {list.data.meta.last_page} · {list.data.meta.total} registros</span>
            <Button size="sm" variant="outline" disabled={page >= list.data.meta.last_page || list.isFetching} onClick={() => setPage((p) => p + 1)}>
              Siguientes <ChevronRight className="ml-1 h-4 w-4" />
            </Button>
          </div>
        )}
      </section>

      <p className="text-xs leading-relaxed text-muted-foreground">
        Conservación: la IP y el navegador de visitantes sin cuenta se borran a los 2 años, y los de cuentas eliminadas a los 5 años.
        El registro con su huella digital se conserva para que la cadena siga verificable.
      </p>

      {recordId !== null && <RecordDialog key={recordId} recordId={recordId} onClose={() => setRecordId(null)} />}
      {historyUserId !== null && <HistoryDialog key={historyUserId} userId={historyUserId} onClose={() => setHistoryUserId(null)} />}
    </div>
  );
}

function PersonCell({ record, onOpenHistory }: { record: ConsentRecordItem; onOpenHistory: (id: number) => void }) {
  if (!record.user) return <span className="text-muted-foreground">Visitante sin cuenta</span>;

  return (
    <div>
      <button type="button" onClick={() => onOpenHistory(record.user!.id)} className="inline-flex items-center gap-1.5 text-left font-medium text-primary hover:underline">
        <UserRound className="h-3.5 w-3.5" aria-hidden />
        {record.user.exists ? record.user.name : `Cuenta #${record.user.id} (eliminada)`}
      </button>
      {record.user.exists && <p className="text-xs text-muted-foreground">{record.user.email} · ID {record.user.id}</p>}
    </div>
  );
}

function RecordDialog({ recordId, onClose }: { recordId: number; onClose: () => void }) {
  const detail = useQuery({
    queryKey: ["admin-consent", recordId],
    queryFn: () => consentAdminApi.show(recordId),
    staleTime: 0,
    gcTime: 0,
  });
  const record = detail.data;

  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>Evidencia del registro #{recordId}</DialogTitle>
          <DialogDescription>Esta consulta queda registrada en Auditoría.</DialogDescription>
        </DialogHeader>
        {detail.isLoading && <Skeleton className="h-48 w-full" />}
        {detail.isError && <p role="alert" className="text-sm text-destructive">No se pudo cargar la evidencia.</p>}
        {record && (
          <div className="space-y-4 text-sm">
            {record.verification && (
              <p className={`rounded-lg border px-3 py-2 ${record.verification.valid ? "border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" : "border-destructive/40 bg-destructive/10 text-destructive"}`}>
                {record.verification.valid
                  ? "Huella verificada: el registro no se modificó desde que se guardó."
                  : "La huella no coincide: este registro o su posición en la cadena fueron alterados."}
                {record.verification.evidence === "pruned" && " La IP y el navegador ya se borraron por plazo de conservación."}
              </p>
            )}
            <dl className="grid gap-x-4 gap-y-2 sm:grid-cols-[180px_1fr]">
              <Row label="Referencia" value={record.reference} mono />
              <Row label="Fecha y hora (México)" value={record.occurred_at_local} />
              <Row label="Fecha y hora (UTC)" value={record.occurred_at_utc} mono />
              <Row label="Persona" value={record.user ? `${record.user.name ?? "Cuenta eliminada"} · ID ${record.user.id}${record.user.email ? ` · ${record.user.email}` : ""}` : "Visitante sin cuenta"} />
              <Row label="Tipo" value={record.kind_label} />
              <Row label="Estado" value={record.action_label} />
              {record.choices_label && <Row label="Detalle" value={record.choices_label} />}
              <Row label="Documento" value={record.document ? `${record.document.title ?? ""} · versión ${record.document.version}` : "—"} />
              {record.document?.published_at && <Row label="Publicado el" value={new Date(record.document.published_at).toLocaleString("es-MX", { timeZone: "America/Mexico_City" })} />}
              {record.document?.sha256 && <Row label="Huella del documento" value={record.document.sha256} mono />}
              <Row label="Método" value={record.method_label} />
              <Row label="Formulario o pantalla" value={record.source_label} />
              <Row label="IP" value={record.evidence?.ip_address ?? (record.evidence_pruned ? "Borrada por plazo" : "No se guarda para visitantes")} mono />
              <Row label="Navegador o app" value={record.evidence?.user_agent ?? "—"} />
              {record.evidence?.email_matches_current !== null && record.evidence?.email_matches_current !== undefined && (
                <Row label="Correo al aceptar" value={record.evidence.email_matches_current ? "Es el mismo correo que tiene hoy la cuenta" : "La cuenta cambió de correo después"} />
              )}
              <Row label="Huella del registro" value={record.record_hash} mono />
              <Row label="Huella anterior" value={record.prev_hash} mono />
            </dl>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}

function HistoryDialog({ userId, onClose }: { userId: number; onClose: () => void }) {
  const history = useQuery({
    queryKey: ["admin-consent-user", userId],
    queryFn: () => consentAdminApi.user(userId),
    staleTime: 0,
    gcTime: 0,
  });
  const data = history.data;

  const download = () => {
    if (!data) return;
    const blob = new Blob([JSON.stringify({ generated_at: new Date().toISOString(), ...data }, null, 2)], { type: "application/json" });
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = `consentimientos-usuario-${userId}.json`;
    link.click();
    URL.revokeObjectURL(url);
  };

  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>Historial de la cuenta #{userId}</DialogTitle>
          <DialogDescription>
            {data?.user.exists ? `${data.user.name} · ${data.user.email}` : "Cuenta eliminada: se conservan sus registros."} Esta consulta queda registrada en Auditoría.
          </DialogDescription>
        </DialogHeader>
        {history.isLoading && <Skeleton className="h-48 w-full" />}
        {history.isError && <p role="alert" className="text-sm text-destructive">No se pudo cargar el historial.</p>}
        {data && (
          <div className="space-y-4 text-sm">
            {data.status && (
              <div className="grid gap-3 sm:grid-cols-2">
                {Object.entries(data.status.documents).map(([type, doc]) => (
                  <div key={type} className="rounded-lg border border-border/60 p-3">
                    <p className="font-medium">{type === "terms" ? "Términos y Condiciones" : "Aviso de Privacidad"}</p>
                    <p className="mt-1 text-xs text-muted-foreground">
                      Vigente: {doc.current_version ?? "—"} · Aceptada: {doc.accepted_version ?? "ninguna"}
                    </p>
                    <p className={`mt-1 text-xs font-medium ${data.status!.pending.includes(type) ? "text-amber-600 dark:text-amber-400" : "text-emerald-600 dark:text-emerald-400"}`}>
                      {data.status!.pending.includes(type) ? "Pendiente de aceptar la versión vigente" : "Al día"}
                    </p>
                  </div>
                ))}
              </div>
            )}
            <ol className="space-y-2">
              {data.records.map((record) => (
                <li key={record.id} className="rounded-lg border border-border/50 p-3">
                  <p className="font-medium">{record.kind_label} · {record.action_label}{record.document ? ` · versión ${record.document.version}` : ""}</p>
                  <p className="text-xs text-muted-foreground">{record.occurred_at_local} (México) · {record.source_label} · {record.method_label}</p>
                  {record.choices_label && <p className="text-xs text-muted-foreground">{record.choices_label}</p>}
                </li>
              ))}
            </ol>
            <Button variant="outline" onClick={download}>
              <Download className="mr-2 h-4 w-4" /> Descargar evidencia (JSON)
            </Button>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}

function Row({ label, value, mono }: { label: string; value: string; mono?: boolean }) {
  return (
    <>
      <dt className="text-xs font-medium text-muted-foreground">{label}</dt>
      <dd className={mono ? "break-all font-mono text-xs" : "text-sm"}>{value}</dd>
    </>
  );
}
