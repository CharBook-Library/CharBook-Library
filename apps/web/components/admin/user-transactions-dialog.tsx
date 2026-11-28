"use client";

import { useState, type ReactNode } from "react";
import { useQuery } from "@tanstack/react-query";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Skeleton } from "@/components/ui/skeleton";
import { staffApi, type AdminReference, type AdminUserListItem } from "@/lib/api-creator";

type DialogUser = Pick<AdminUserListItem, "id" | "name" | "email">;

function formatDate(value: string | null) {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";
  return date.toLocaleString("es-MX", { dateStyle: "medium", timeStyle: "short" });
}

function formatUsd(value: number) {
  return `US$${value.toLocaleString("es-MX", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function UserTransactionsDialog({ user, onClose }: { user: DialogUser; onClose: () => void }) {
  const [page, setPage] = useState(1);
  const query = useQuery({
    queryKey: ["admin-user-transactions", user.id, page],
    queryFn: () => staffApi.users.transactions(user.id, page),
    staleTime: 0,
    gcTime: 0,
    refetchOnWindowFocus: false,
    placeholderData: (previous) => previous,
  });
  const data = query.data;

  return (
    <Dialog
      open
      onOpenChange={(open) => {
        if (!open) onClose();
      }}
    >
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>Pagos y movimientos</DialogTitle>
          <DialogDescription>
            {user.name} ({user.email}). Esta consulta queda registrada en Auditoría.
          </DialogDescription>
        </DialogHeader>

        {query.isLoading && (
          <div className="space-y-3">
            <Skeleton className="h-20 w-full" />
            <Skeleton className="h-32 w-full" />
            <Skeleton className="h-40 w-full" />
          </div>
        )}

        {query.isError && !data && (
          <div className="rounded-lg border border-destructive/40 px-4 py-3 text-sm text-destructive">
            No se pudieron cargar los movimientos.
            <Button size="sm" variant="outline" className="ml-3" onClick={() => void query.refetch()}>
              Reintentar
            </Button>
          </div>
        )}

        {data && (
          <div className="space-y-6 text-sm">
            <section className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <SummaryCard label="CharCoins Premium" value={data.summary.premium_balance.toLocaleString("es-MX")} />
              <SummaryCard label="CharCoins Reward" value={data.summary.reward_balance.toLocaleString("es-MX")} />
              <SummaryCard label="Plan actual" value={data.summary.plan_label} />
              <SummaryCard
                label="Pagado con tarjeta"
                value={formatUsd(data.summary.coin_purchases.usd + data.summary.subscription_payments.usd)}
                hint={`${data.summary.coin_purchases.count} compra(s) de CharCoins · ${data.summary.subscription_payments.count} pago(s) de suscripción`}
              />
            </section>
            {data.summary.reversals > 0 && (
              <p className="rounded-lg border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-amber-700 dark:text-amber-300">
                Este usuario tiene {data.summary.reversals} reembolso(s) o disputa(s). Revísalos abajo antes de compensar algo.
              </p>
            )}

            <Section title="Suscripciones" empty="No tiene suscripciones registradas." count={data.subscriptions.length}>
              {data.subscriptions.map((subscription) => (
                <Row key={subscription.id}>
                  <div>
                    <p className="font-medium">
                      {subscription.plan_label}
                      <Badge variant="outline" className="ml-2">{subscription.status_label}</Badge>
                    </p>
                    <p className="text-xs text-muted-foreground">
                      Desde {formatDate(subscription.created_at)} · vigente hasta {formatDate(subscription.current_period_end)}
                      {subscription.cancel_at_period_end ? " · se cancela al terminar el periodo" : ""}
                    </p>
                  </div>
                  {subscription.reference && <References items={[{ label: "Suscripción", value: subscription.reference }]} />}
                </Row>
              ))}
            </Section>

            <Section title="Pagos con tarjeta" empty="No tiene pagos con tarjeta." count={data.payments.length}>
              {data.payments.map((payment) => (
                <Row key={payment.id}>
                  <div>
                    <p className="font-medium">
                      {payment.description}
                      <Badge
                        variant="outline"
                        className={`ml-2 ${payment.paid
                          ? "border-emerald-500/40 text-emerald-600 dark:text-emerald-400"
                          : "border-amber-500/40 text-amber-700 dark:text-amber-300"}`}
                      >
                        {payment.status_label}
                      </Badge>
                    </p>
                    <p className="text-xs text-muted-foreground">
                      {formatDate(payment.created_at)} · {formatUsd(payment.amount_usd)}
                      {payment.coins !== null ? ` · ${payment.coins.toLocaleString("es-MX")} CharCoins` : ""}
                    </p>
                  </div>
                  <References items={payment.references} />
                </Row>
              ))}
            </Section>

            {data.reversals.length > 0 && (
              <Section title="Reembolsos y disputas" empty="" count={data.reversals.length}>
                {data.reversals.map((reversal) => (
                  <Row key={reversal.id}>
                    <div>
                      <p className="font-medium">
                        {reversal.kind_label}
                        <Badge variant="outline" className="ml-2">{reversal.status}</Badge>
                      </p>
                      <p className="text-xs text-muted-foreground">
                        {formatDate(reversal.created_at)} · {formatUsd(reversal.amount_usd)} · se quitaron{" "}
                        {reversal.coins_removed.toLocaleString("es-MX")} CharCoins
                      </p>
                    </div>
                    <References items={[{ label: "Stripe", value: reversal.reference }]} />
                  </Row>
                ))}
              </Section>
            )}

            <Section
              title={`Movimientos de CharCoins (${data.movements.total})`}
              empty="No tiene movimientos de CharCoins."
              count={data.movements.data.length}
            >
              {data.movements.data.map((movement) => (
                <Row key={movement.id}>
                  <div className="min-w-0">
                    <p className="font-medium">
                      {movement.type_label}
                      <Badge variant="outline" className="ml-2">
                        {movement.currency === "premium" ? "Premium" : "Reward"}
                      </Badge>
                    </p>
                    <p className="text-xs text-muted-foreground">
                      {formatDate(movement.created_at)}
                      {movement.detail ? ` · ${movement.detail}` : ""}
                    </p>
                  </div>
                  <div className="shrink-0 text-right">
                    <p className={`font-mono font-semibold ${movement.amount >= 0 ? "text-emerald-600 dark:text-emerald-400" : "text-destructive"}`}>
                      {movement.amount > 0 ? "+" : ""}
                      {movement.amount.toLocaleString("es-MX")}
                    </p>
                    <p className="text-xs text-muted-foreground">Saldo: {movement.balance_after.toLocaleString("es-MX")}</p>
                  </div>
                </Row>
              ))}
            </Section>

            {data.movements.last_page > 1 && (
              <div className="flex items-center justify-center gap-2">
                <Button
                  size="sm"
                  variant="outline"
                  disabled={page <= 1 || query.isFetching}
                  onClick={() => setPage((current) => Math.max(1, current - 1))}
                >
                  <ChevronLeft className="mr-1 h-4 w-4" /> Anteriores
                </Button>
                <span className="px-2 text-xs text-muted-foreground">
                  {data.movements.current_page} / {data.movements.last_page}
                </span>
                <Button
                  size="sm"
                  variant="outline"
                  disabled={page >= data.movements.last_page || query.isFetching}
                  onClick={() => setPage((current) => current + 1)}
                >
                  Siguientes <ChevronRight className="ml-1 h-4 w-4" />
                </Button>
              </div>
            )}

            <p className="text-xs leading-relaxed text-muted-foreground">
              Para confirmar un cobro, busca su referencia en el panel de Stripe. Una compra «sin completar» significa que
              la persona abrió el pago pero Stripe nunca lo cobró.
            </p>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}

function SummaryCard({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <div className="rounded-lg border border-border/60 bg-card px-3 py-2.5">
      <p className="text-xs text-muted-foreground">{label}</p>
      <p className="mt-0.5 font-semibold">{value}</p>
      {hint && <p className="mt-0.5 text-[11px] leading-snug text-muted-foreground">{hint}</p>}
    </div>
  );
}

function Section({ title, empty, count, children }: { title: string; empty: string; count: number; children: ReactNode }) {
  return (
    <section>
      <h3 className="mb-2 font-semibold">{title}</h3>
      {count === 0 ? (
        <p className="rounded-lg border border-dashed border-border/60 px-3 py-3 text-muted-foreground">{empty}</p>
      ) : (
        <div className="overflow-hidden rounded-lg border border-border/50">{children}</div>
      )}
    </section>
  );
}

function Row({ children }: { children: ReactNode }) {
  return (
    <div className="flex flex-col gap-2 border-b border-border/40 px-3 py-2.5 last:border-0 sm:flex-row sm:items-center sm:justify-between">
      {children}
    </div>
  );
}

function References({ items }: { items: AdminReference[] }) {
  if (items.length === 0) return null;

  return (
    <div className="space-y-0.5 sm:max-w-[45%] sm:text-right">
      {items.map((item) => (
        <p key={`${item.label}-${item.value}`} className="text-[11px] text-muted-foreground">
          {item.label}: <span className="break-all font-mono text-foreground/80">{item.value}</span>
        </p>
      ))}
    </div>
  );
}
