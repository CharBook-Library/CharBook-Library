"use client";

import { useCallback, useEffect, useState } from "react";
import { Gem, Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { monetizationApi, type CreatorGemMovement } from "@/lib/api-monetization";
import { cn } from "@/lib/utils";

const SOURCE_LABEL: Record<string, string> = {
  unlock: "Capítulos desbloqueados",
  work_purchase: "Libro comprado",
  creator_fund: "Lecturas de suscriptores",
  payout: "Retiro a tu banco",
  payout_reversal: "Retiro devuelto a tu saldo",
  clawback: "Reembolso a un lector",
  admin_grant: "Regalo de CharBook",
};

const STATUS_LABEL: Record<CreatorGemMovement["status"], string> = {
  pending: "En espera",
  available: "Disponible",
  reversed: "Revertido",
  paid_out: "Retirado",
};

export function GemsHistory({ refreshKey }: { refreshKey: number }) {
  const [rows, setRows] = useState<CreatorGemMovement[]>([]);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);

  const load = useCallback(async (next: number) => {
    setLoading(true);
    try {
      const response = await monetizationApi.creator.transactions(next);
      setRows((current) => (next === 1 ? response.data : [...current, ...response.data]));
      setPage(response.current_page);
      setLastPage(response.last_page);
      setFailed(false);
    } catch {
      if (next === 1) setRows([]);
      setFailed(true);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    if (refreshKey === 0) return;
    const timer = window.setTimeout(() => void load(1), 0);
    return () => window.clearTimeout(timer);
  }, [load, refreshKey]);

  if (!loading && rows.length === 0) {
    return (
      <div className="mt-3 rounded-lg border border-dashed border-border/70 bg-card/60 p-6 text-sm text-muted-foreground">
        {failed
          ? "No se pudieron cargar tus movimientos."
          : "Aún no tienes CharGemas. Cuando un lector pague por tu obra o un suscriptor la lea, aparecerán aquí."}
      </div>
    );
  }

  return (
    <div className="mt-4">
      <div className="overflow-hidden rounded-lg border border-border/60">
        {rows.map((row) => {
          const positive = row.amount > 0;
          const title = SOURCE_LABEL[row.source] ?? "Movimiento";
          const detail = row.book?.title ?? (row.month ? monthLabel(row.month) : null);
          return (
            <div
              key={row.id}
              className="flex items-center justify-between gap-3 border-b border-border/40 bg-card px-4 py-3 last:border-0"
            >
              <div className="min-w-0">
                <p className="truncate text-sm font-medium">
                  {title}
                  {detail && <span className="font-normal text-muted-foreground"> · {detail}</span>}
                </p>
                <p className="text-xs text-muted-foreground">
                  {formatDate(row.created_at)}
                  {row.status === "pending" && row.available_at ? ` · disponible el ${formatDate(row.available_at)}` : ""}
                </p>
              </div>
              <div className="flex shrink-0 flex-col items-end gap-1">
                <span
                  className={cn(
                    "inline-flex items-center gap-1 font-mono text-sm font-semibold tabular-nums",
                    positive ? "text-violet-600 dark:text-violet-400" : "text-muted-foreground",
                  )}
                >
                  <Gem className="h-3.5 w-3.5" aria-hidden />
                  {positive ? "+" : "−"}
                  {Math.abs(row.amount).toLocaleString("es-MX")}
                </span>
                {positive && (
                  <span
                    className={cn(
                      "rounded-full px-2 py-0.5 text-[10px] font-medium",
                      row.status === "available"
                        ? "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400"
                        : row.status === "pending"
                          ? "bg-amber-500/10 text-amber-600 dark:text-amber-400"
                          : "bg-muted text-muted-foreground",
                    )}
                  >
                    {STATUS_LABEL[row.status] ?? row.status}
                  </span>
                )}
              </div>
            </div>
          );
        })}
      </div>
      {(loading || page < lastPage) && (
        <div className="mt-3 flex justify-center">
          <Button size="sm" variant="outline" onClick={() => void load(page + 1)} disabled={loading}>
            {loading ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : null}
            {loading ? "Cargando…" : "Ver más movimientos"}
          </Button>
        </div>
      )}
    </div>
  );
}

function formatDate(value: string) {
  return new Date(value).toLocaleDateString("es-MX", { day: "numeric", month: "short", year: "numeric" });
}

function monthLabel(month: string) {
  return new Date(`${month}-15T12:00:00`).toLocaleDateString("es-MX", { month: "long", year: "numeric" });
}
