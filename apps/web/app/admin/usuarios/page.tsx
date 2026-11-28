"use client";

import { useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import {
  Ban,
  Check,
  ChevronLeft,
  ChevronRight,
  Clock3,
  Coins,
  Crown,
  Gem,
  Gift,
  History,
  Receipt,
  Search,
  Shield,
  ShieldCheck,
  Sparkles,
  Trophy,
  X,
} from "lucide-react";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import { Skeleton } from "@/components/ui/skeleton";
import { Textarea } from "@/components/ui/textarea";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import {
  staffApi,
  type AdminAccountStatus,
  type AdminMembershipGift,
  type AdminUserListItem,
  type GiftPlan,
} from "@/lib/api-creator";
import { useAuth } from "@/hooks/use-auth";
import { UserTransactionsDialog } from "@/components/admin/user-transactions-dialog";

const ALL_ROLES =["super_admin", "admin", "moderator", "creator", "reader"] as const;

const ROLE_META: Record<string, { label: string; color: string }> = {
  super_admin: { label: "Super Admin", color: "bg-red-500/20 text-red-400 border-red-500/40" },
  admin: { label: "Admin", color: "bg-orange-500/20 text-orange-400 border-orange-500/40" },
  moderator: { label: "Moderador", color: "bg-amber-500/20 text-amber-400 border-amber-500/40" },
  creator: { label: "Creador Verificado", color: "bg-emerald-500/20 text-emerald-400 border-emerald-500/40" },
  reader: { label: "Lector", color: "bg-muted text-muted-foreground border-border/60" },
};

const MEMBERSHIP_META: Record<string, { label: string; color: string }> = {
  free: { label: "Gratis", color: "bg-muted text-muted-foreground border-border/60" },
  premium: { label: "Premium", color: "bg-primary/15 text-primary border-primary/40" },
  premium_plus: { label: "Premium Plus", color: "bg-amber-500/20 text-amber-300 border-amber-500/40" },
};

const ACCOUNT_STATUS_META: Record<
  AdminAccountStatus,
  { label: string; color: string; description: string }
> = {
  active: {
    label: "Activa",
    color: "border-emerald-500/40 bg-emerald-500/15 text-emerald-300",
    description: "Restablece el acceso a la cuenta.",
  },
  suspended: {
    label: "Suspendida",
    color: "border-amber-500/40 bg-amber-500/15 text-amber-300",
    description: "Bloquea el acceso y revoca las sesiones actuales.",
  },
  banned: {
    label: "Inhabilitada",
    color: "border-red-500/40 bg-red-500/15 text-red-300",
    description: "Bloquea la cuenta sin fecha de expiracion.",
  },
};

function formatAccountDate(value: string | null) {
  if (!value) return null;

  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return null;

  const pad = (part: number) => String(part).padStart(2, "0");
  return `${pad(date.getUTCDate())}/${pad(date.getUTCMonth() + 1)}/${date.getUTCFullYear()} ${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())} UTC`;
}

function formatGiftDate(value: string | null) {
  if (!value) return "—";

  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";

  const pad = (part: number) => String(part).padStart(2, "0");
  return `${pad(date.getUTCDate())}/${pad(date.getUTCMonth() + 1)}/${date.getUTCFullYear()}`;
}

const GIFT_DURATIONS = [7, 30, 90, 180] as const;

const GIFT_PLAN_OPTIONS: { plan: GiftPlan; icon: typeof Crown }[] = [
  { plan: "premium", icon: Crown },
  { plan: "premium_plus", icon: Sparkles },
];

const GIFT_STATUS_META: Record<AdminMembershipGift["status"], { label: string; color: string }> = {
  active: { label: "Vigente", color: "border-emerald-500/40 bg-emerald-500/15 text-emerald-300" },
  scheduled: { label: "Programado", color: "border-sky-500/40 bg-sky-500/15 text-sky-300" },
  expired: { label: "Vencido", color: "border-border/60 bg-muted text-muted-foreground" },
  revoked: { label: "Revocado", color: "border-red-500/40 bg-red-500/15 text-red-300" },
  invalid: { label: "Inválido", color: "border-red-500/40 bg-red-500/15 text-red-300" },
};

const GEM_QUICK_AMOUNTS = [100, 500, 1000, 2500] as const;
const GEM_MAX_PER_SEND = 100000;

function newIdempotencyKey() {
  if (typeof crypto.randomUUID === "function") return crypto.randomUUID();

  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function formatGems(value: number) {
  return value.toLocaleString("es-MX");
}

function formatMoney(value: number, currency: string) {
  return `$${value.toLocaleString("es-MX", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency.toUpperCase()}`;
}

function futureDateInput(hours = 24) {
  const date = new Date(Date.now() + hours * 60 * 60 * 1000);
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60_000);
  return local.toISOString().slice(0, 16);
}

type ApiFailure = {
  response?: {
    data?: {
      message?: string;
      errors?: Record<string, string[]>;
    };
  };
};

function apiFailureMessage(error: ApiFailure, fallback: string) {
  const firstValidation = Object.values(error.response?.data?.errors ?? {})[0]?.[0];
  return firstValidation ?? error.response?.data?.message ?? fallback;
}

type GemsFailure = ApiFailure & { response?: { status?: number } };

type UnconfirmedGemSend = { key: string; amount: string; reason: string };

export default function AdminUsersPage() {
  const queryClient = useQueryClient();
  const { isSuperAdmin, user: authUser } = useAuth();
  const [search, setSearch] = useState("");
  const [role, setRole] = useState("");
  const [accountFilter, setAccountFilter] = useState<AdminAccountStatus | "">("");
  const [page, setPage] = useState(1);
  const [accountDialog, setAccountDialog] = useState<AdminUserListItem | null>(null);
  const [nextAccountStatus, setNextAccountStatus] = useState<AdminAccountStatus>("suspended");
  const [suspensionMode, setSuspensionMode] = useState<"temporary" | "permanent">("temporary");
  const [suspendedUntil, setSuspendedUntil] = useState("");
  const [accountReason, setAccountReason] = useState("");
  const [accountConfirmed, setAccountConfirmed] = useState(false);
  const [gemsDialog, setGemsDialog] = useState<AdminUserListItem | null>(null);
  const [gemAmount, setGemAmount] = useState("");
  const [gemReason, setGemReason] = useState("");
  const [gemConfirmed, setGemConfirmed] = useState(false);
  const [gemKey, setGemKey] = useState("");
  const [unconfirmedGems, setUnconfirmedGems] = useState<Record<number, UnconfirmedGemSend>>({});
  const [transactionsUser, setTransactionsUser] = useState<AdminUserListItem | null>(null);
  const [membershipDialog, setMembershipDialog] = useState<AdminUserListItem | null>(null);
  const [giftPlan, setGiftPlan] = useState<GiftPlan>("premium");
  const [giftDays, setGiftDays] = useState<number>(30);
  const [giftReason, setGiftReason] = useState("");
  const [revokeReason, setRevokeReason] = useState("");
  const [giftOpenedAt, setGiftOpenedAt] = useState(0);

  const { data, isLoading } = useQuery({
    queryKey: ["admin-users", { search, role, accountFilter, page }],
    queryFn: () => staffApi.users.list({ search, role, account_status: accountFilter, page }),
    placeholderData: (previous) => previous,
  });

  const roleMutation = useMutation({
    mutationFn: ({ userId, role, action }: { userId: number; role: string; action: "assign" | "remove" }) =>
      staffApi.users.updateRoles(userId, role, action),
    onSuccess: (res) => {
      toast.success(res.message);
      queryClient.invalidateQueries({ queryKey: ["admin-users"] });
    },
    onError: (e: { response?: { data?: { message?: string } } }) =>
      toast.error(e.response?.data?.message ?? "Error al actualizar rol"),
  });

  // Nivel económico del creador (fuente del reparto de ingresos).
  const levelMutation = useMutation({
    mutationFn: ({ userId, level }: { userId: number; level: "none" | "basic" | "verified" | "featured" }) =>
      staffApi.users.setCreatorLevel(userId, level),
    onSuccess: (res) => {
      toast.success(res.message);
      queryClient.invalidateQueries({ queryKey: ["admin-users"] });
    },
    onError: (e: { response?: { data?: { message?: string } } }) =>
      toast.error(e.response?.data?.message ?? "No se pudo actualizar el nivel"),
  });

  const membershipTarget = membershipDialog
    ? data?.data.find((candidate) => candidate.id === membershipDialog.id) ?? membershipDialog
    : null;

  const { data: giftHistory, isLoading: giftHistoryLoading } = useQuery({
    queryKey: ["admin-membership-gifts", membershipDialog?.id],
    queryFn: () => staffApi.users.membershipGifts(membershipDialog?.id ?? 0),
    enabled: membershipDialog !== null && isSuperAdmin,
  });

  const activeGift =
    giftHistory?.data.find((gift) => gift.status === "active") ?? null;
  const currentGift = activeGift ?? membershipTarget?.membership_gift ?? null;

  const refreshMembership = (userId: number) => {
    queryClient.invalidateQueries({ queryKey: ["admin-users"] });
    queryClient.invalidateQueries({ queryKey: ["admin-membership-gifts", userId] });
  };

  const grantGiftMutation = useMutation({
    mutationFn: ({ userId, plan, days, reason }: { userId: number; plan: GiftPlan; days: number; reason: string }) =>
      staffApi.users.grantMembershipGift(userId, { plan, days, reason }),
    onSuccess: (res, variables) => {
      toast.success(res.message);
      setGiftReason("");
      refreshMembership(variables.userId);
    },
    onError: (error: ApiFailure) =>
      toast.error(apiFailureMessage(error, "No se pudo regalar la membresía")),
  });

  const revokeGiftMutation = useMutation({
    mutationFn: ({ userId, giftId, reason }: { userId: number; giftId: number; reason: string }) =>
      staffApi.users.revokeMembershipGift(userId, giftId, reason),
    onSuccess: (res, variables) => {
      toast.success(res.message);
      setRevokeReason("");
      refreshMembership(variables.userId);
    },
    onError: (error: ApiFailure) =>
      toast.error(apiFailureMessage(error, "No se pudo revocar el regalo")),
  });

  const openMembershipDialog = (target: AdminUserListItem) => {
    setMembershipDialog(target);
    setGiftOpenedAt(Date.now());
    setGiftPlan("premium");
    setGiftDays(30);
    setGiftReason("");
    setRevokeReason("");
  };

  const submitGift = () => {
    if (!membershipDialog || grantGiftMutation.isPending) return;
    const reason = giftReason.trim();
    if (reason.length < 3) {
      toast.error("Escribe un motivo de al menos 3 caracteres.");
      return;
    }
    grantGiftMutation.mutate({ userId: membershipDialog.id, plan: giftPlan, days: giftDays, reason });
  };

  const submitRevoke = () => {
    if (!membershipDialog || !currentGift || revokeGiftMutation.isPending) return;
    const reason = revokeReason.trim();
    if (reason.length < 3) {
      toast.error("Escribe un motivo de al menos 3 caracteres.");
      return;
    }
    revokeGiftMutation.mutate({ userId: membershipDialog.id, giftId: currentGift.id, reason });
  };

  const coinsMutation = useMutation({
    mutationFn: ({
      userId,
      amount,
      currency,
      reason,
    }: {
      userId: number;
      amount: number;
      currency: "reward";
      reason?: string;
    }) => staffApi.users.grantCoins(userId, { amount, currency, reason }),
    onSuccess: (res) => {
      toast.success(res.message);
      queryClient.invalidateQueries({ queryKey: ["admin-users"] });
    },
    onError: (e: { response?: { data?: { message?: string } } }) =>
      toast.error(e.response?.data?.message ?? "No se pudieron enviar los CharCoins"),
  });

  const forgetUnconfirmedGems = (userId: number) => {
    setUnconfirmedGems((current) => {
      if (!(userId in current)) return current;
      const next = { ...current };
      delete next[userId];
      return next;
    });
  };

  const gemsMutation = useMutation({
    mutationFn: ({
      userId,
      amount,
      reason,
      idempotencyKey,
    }: {
      userId: number;
      amount: number;
      reason: string;
      idempotencyKey: string;
    }) => staffApi.users.grantGems(userId, { amount, reason, idempotency_key: idempotencyKey }),
    onSuccess: (res, variables) => {
      if (res.duplicate) {
        toast.info("Ese envío ya estaba hecho; no se mandaron gemas de nuevo.");
      } else {
        toast.success(res.message);
      }
      forgetUnconfirmedGems(variables.userId);
      setGemsDialog(null);
      queryClient.invalidateQueries({ queryKey: ["admin-users"] });
    },
    onError: (error: GemsFailure, variables) => {
      const status = error.response?.status;
      if (status === undefined || status >= 500) {
        setUnconfirmedGems((current) => ({
          ...current,
          [variables.userId]: {
            key: variables.idempotencyKey,
            amount: String(variables.amount),
            reason: variables.reason,
          },
        }));
        setGemConfirmed(false);
        toast.error(
          "No pudimos confirmar si el envío se hizo. Pulsa Enviar otra vez sin cambiar nada: si ya se hizo, no se duplicará."
        );
      } else if (error.response?.data?.errors?.idempotency_key) {
        forgetUnconfirmedGems(variables.userId);
        setGemsDialog(null);
        toast.error("Un intento anterior ya envió CharGemas a este creador. Revisa su saldo antes de volver a enviar.");
      } else {
        toast.error(apiFailureMessage(error, "No se pudieron enviar las CharGemas"));
      }
      queryClient.invalidateQueries({ queryKey: ["admin-users"] });
    },
  });

  const accountMutation = useMutation({
    mutationFn: ({
      userId,
      status,
      reason,
      suspendedUntil,
    }: {
      userId: number;
      status: AdminAccountStatus;
      reason: string;
      suspendedUntil: string | null;
    }) =>
      staffApi.users.setAccountStatus(userId, {
        status,
        reason,
        suspended_until: suspendedUntil,
      }),
    onSuccess: (res) => {
      toast.success(res.message);
      setAccountDialog(null);
      queryClient.invalidateQueries({ queryKey: ["admin-users"] });
    },
    onError: (error: ApiFailure) =>
      toast.error(apiFailureMessage(error, "No se pudo cambiar el estado de la cuenta")),
  });

  const openAccountDialog = (target: AdminUserListItem) => {
    setAccountDialog(target);
    setNextAccountStatus(target.account_status === "active" ? "suspended" : "active");
    setSuspensionMode("temporary");
    setSuspendedUntil(futureDateInput());
    setAccountReason("");
    setAccountConfirmed(false);
  };

  const submitAccountStatus = () => {
    if (!accountDialog) return;
    const reason = accountReason.trim();
    if (reason.length < 3) {
      toast.error("Escribe un motivo de al menos 3 caracteres.");
      return;
    }

    let expiration: string | null = null;
    if (nextAccountStatus === "suspended" && suspensionMode === "temporary") {
      const parsed = new Date(suspendedUntil);
      if (!suspendedUntil || Number.isNaN(parsed.getTime()) || parsed.getTime() <= Date.now()) {
        toast.error("Selecciona una fecha futura para la suspension temporal.");
        return;
      }
      expiration = parsed.toISOString();
    }

    accountMutation.mutate({
      userId: accountDialog.id,
      status: nextAccountStatus,
      reason,
      suspendedUntil: expiration,
    });
  };

  const gemRates = data?.meta.gems ?? null;
  const gemsTarget = gemsDialog
    ? data?.data.find((candidate) => candidate.id === gemsDialog.id) ?? gemsDialog
    : null;
  const parsedGemAmount = /^\d+$/.test(gemAmount.trim()) ? Number(gemAmount.trim()) : Number.NaN;
  const gemAmountValid =
    Number.isInteger(parsedGemAmount) && parsedGemAmount >= 1 && parsedGemAmount <= GEM_MAX_PER_SEND;
  const gemUsd = gemAmountValid && gemRates ? parsedGemAmount * gemRates.usd_per_gem : null;
  const gemLocal =
    gemUsd !== null && gemRates?.exchange_rate && gemRates.currency !== "usd"
      ? Math.floor(gemUsd * gemRates.exchange_rate * 100 + 1e-6) / 100
      : null;
  const gemValueLabel =
    gemUsd === null
      ? null
      : `Equivale a ${formatMoney(gemUsd, "usd")}${
          gemLocal !== null && gemRates ? ` · ${formatMoney(gemLocal, gemRates.currency)}` : ""
        }`;
  const gemCanReceive = gemsTarget?.creator_gems?.can_receive ?? false;
  const gemUnconfirmed = gemsDialog !== null && unconfirmedGems[gemsDialog.id] !== undefined;
  const gemAmountError = gemAmount.trim() !== "" && !gemAmountValid;
  const gemReasonError = gemReason.length > 0 && gemReason.trim().length < 3;

  const openGemsDialog = (target: AdminUserListItem) => {
    const pending = unconfirmedGems[target.id];
    setGemsDialog(target);
    setGemAmount(pending?.amount ?? "");
    setGemReason(pending?.reason ?? "");
    setGemConfirmed(false);
    setGemKey(pending?.key ?? newIdempotencyKey());
  };

  const chooseGemAmount = (value: string) => {
    if (gemUnconfirmed) return;
    setGemAmount(value);
    setGemConfirmed(false);
  };

  const submitGems = () => {
    if (!gemsDialog || !gemConfirmed || !gemCanReceive || gemsMutation.isPending) return;
    if (!gemAmountValid) {
      toast.error("Escribe una cantidad entre 1 y 100,000 CharGemas.");
      return;
    }
    const reason = gemReason.trim();
    if (reason.length < 3) {
      toast.error("Escribe un motivo de al menos 3 caracteres.");
      return;
    }

    gemsMutation.mutate({
      userId: gemsDialog.id,
      amount: parsedGemAmount,
      reason,
      idempotencyKey: gemKey,
    });
  };

  const sendCoins = (
    userId: number,
    amount: number,
    currency: "reward",
    reason = "admin_quick_grant"
  ) => {
    if (!Number.isInteger(amount) || amount < 1 || amount > 100000) {
      toast.error("Ingresa una cantidad valida entre 1 y 100000.");
      return;
    }

    coinsMutation.mutate({ userId, amount, currency, reason });
  };

  const promptCustomCoins = (userId: number) => {
    const raw = window.prompt("Cantidad de CharCoins de regalo a enviar (cubren hasta la mitad de cada compra y no generan pagos a creadores)");
    if (raw === null) return;

    const amount = Number(raw.trim());
    if (!Number.isInteger(amount) || amount < 1 || amount > 100000) {
      toast.error("Ingresa una cantidad valida entre 1 y 100000.");
      return;
    }

    const reason = window.prompt("Motivo interno opcional")?.trim();
    sendCoins(userId, amount, "reward", reason || "admin_custom_grant");
  };

  return (
    <div className="p-6 md:p-8 space-y-6">
      {/* Header */}
      <div>
        <h1 className="font-serif text-3xl font-bold tracking-tight">Usuarios</h1>
        <p className="text-sm text-muted-foreground mt-1">
          Gestiona la comunidad: roles, suspensiones y actividad.
        </p>
      </div>

      {/* Filtros */}
      <div className="flex flex-wrap gap-3">
        <div className="relative flex-1 min-w-[260px] max-w-md">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            placeholder="Buscar por nombre, email, username..."
            value={search}
            onChange={(e) => { setSearch(e.target.value); setPage(1); }}
            className="pl-10"
          />
        </div>
        <select
          value={role}
          onChange={(e) => { setRole(e.target.value); setPage(1); }}
          aria-label="Filtrar por rol"
          className="h-10 rounded-md border border-border/60 bg-card px-3 text-sm"
        >
          <option value="">Todos los roles</option>
          {ALL_ROLES.map((r) => (
            <option key={r} value={r}>{ROLE_META[r].label}</option>
          ))}
        </select>
        <select
          value={accountFilter}
          onChange={(e) => {
            setAccountFilter(e.target.value as AdminAccountStatus | "");
            setPage(1);
          }}
          aria-label="Filtrar por estado de cuenta"
          className="h-10 rounded-md border border-border/60 bg-card px-3 text-sm"
        >
          <option value="">Todos los estados</option>
          <option value="active">Activas</option>
          <option value="suspended">Suspendidas</option>
          <option value="banned">Inhabilitadas</option>
        </select>
      </div>

      {/* Lista */}
      {isLoading ? (
        <div className="space-y-2">
          {Array.from({ length: 5 }).map((_, i) => (
            <Skeleton key={i} className="h-20 w-full rounded-xl" />
          ))}
        </div>
      ) : !data?.data.length ? (
        <Card className="border-dashed border-border/60 py-16 text-center text-sm text-muted-foreground">
          No hay usuarios con esos criterios.
        </Card>
      ) : (
        <div className="space-y-2">
          {data.data.map((u) => (
            <Card key={u.id} className="border-border/60 bg-card p-4">
              <div className="flex flex-wrap items-center gap-4">
                <Avatar className="h-12 w-12 shrink-0 border border-border/60">
                  <AvatarImage src={u.avatar ?? undefined} />
                  <AvatarFallback className="bg-primary/20 text-primary">
                    {u.name?.[0]?.toUpperCase() ?? "?"}
                  </AvatarFallback>
                </Avatar>

                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold">{u.name}</span>
                    {u.username && (
                      <span className="text-xs text-muted-foreground">@{u.username}</span>
                    )}
                    <Badge className={`text-[10px] border ${MEMBERSHIP_META[u.plan ?? "free"]?.color ?? MEMBERSHIP_META.free.color}`}>
                      {MEMBERSHIP_META[u.plan ?? "free"]?.label ?? "Gratis"}
                    </Badge>
                    {u.membership_gift && (
                      <Badge className="text-[10px] border border-emerald-500/40 bg-emerald-500/15 text-emerald-300">
                        <Gift className="mr-1 h-3 w-3" aria-hidden="true" />
                        Regalo hasta {formatGiftDate(u.membership_gift.ends_at)}
                      </Badge>
                    )}
                    <Badge className={`text-[10px] border ${ACCOUNT_STATUS_META[u.account_status].color}`}>
                      {ACCOUNT_STATUS_META[u.account_status].label}
                    </Badge>
                  </div>
                  <div className="text-xs text-muted-foreground truncate">{u.email}</div>
                  {u.account_status !== "active" && (
                    <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
                      {formatAccountDate(u.account_status_changed_at) && (
                        <span className="inline-flex items-center gap-1">
                          <Clock3 className="h-3 w-3" aria-hidden="true" />
                          Desde {formatAccountDate(u.account_status_changed_at)}
                        </span>
                      )}
                      <span>
                        {u.account_status === "suspended" && u.account_status_expires_at
                          ? `Hasta ${formatAccountDate(u.account_status_expires_at)}`
                          : "Sin expiracion automatica"}
                      </span>
                    </div>
                  )}
                  <div className="mt-1.5 flex flex-wrap gap-1">
                    {u.roles.length === 0 && (
                      <Badge className="bg-muted text-muted-foreground text-[10px] border border-border/60">
                        Sin roles
                      </Badge>
                    )}
                    {u.roles.map((r) => (
                      <Badge key={r} className={`text-[10px] border ${ROLE_META[r]?.color ?? ""}`}>
                        {ROLE_META[r]?.label ?? r}
                      </Badge>
                    ))}
                    {u.creator_tier === "featured" && (
                      <Badge className="text-[10px] border bg-amber-500/20 text-amber-500 border-amber-500/40">
                        🏆 Destacado
                      </Badge>
                    )}
                    {isSuperAdmin && u.creator_gems && (
                      <Badge className="text-[10px] border border-violet-500/40 bg-violet-500/15 text-violet-700 dark:text-violet-300">
                        <Gem className="mr-1 h-3 w-3" aria-hidden="true" />
                        {formatGems(u.creator_gems.available)} gemas
                        {u.creator_gems.pending > 0 ? ` · ${formatGems(u.creator_gems.pending)} en espera` : ""}
                      </Badge>
                    )}
                  </div>
                </div>

                <div className="hidden md:flex shrink-0 text-right text-xs text-muted-foreground gap-4">
                  <div>
                    <div className="font-bold text-foreground text-sm">{u.reviews_count}</div>
                    <div>reseñas</div>
                  </div>
                  <div>
                    <div className="font-bold text-foreground text-sm">{u.favorites_count}</div>
                    <div>favoritos</div>
                  </div>
                </div>

                {/* Dropdown asignar rol */}
                <DropdownMenu>
                  <DropdownMenuTrigger asChild>
                    <Button
                      variant="outline"
                      size="sm"
                      className="border-primary/40 text-primary hover:bg-primary/10 hover:text-primary"
                      disabled={roleMutation.isPending}
                    >
                      <Shield className="mr-1.5 h-3.5 w-3.5" />
                      Roles
                    </Button>
                  </DropdownMenuTrigger>
                  <DropdownMenuContent align="end" className="w-56">
                    <DropdownMenuLabel className="text-xs uppercase">
                      Asignar / quitar
                    </DropdownMenuLabel>
                    <DropdownMenuSeparator />
                    {ALL_ROLES.map((r) => {
                      // super_admin solo aparece si tú eres super_admin
                      if (r === "super_admin" && !isSuperAdmin) return null;
                      const has = u.roles.includes(r);
                      return (
                        <DropdownMenuItem
                          key={r}
                          onClick={() =>
                            roleMutation.mutate({
                              userId: u.id,
                              role: r,
                              action: has ? "remove" : "assign",
                            })
                          }
                          className="cursor-pointer"
                        >
                          {has ? (
                            <X className="mr-2 h-3.5 w-3.5 text-destructive" />
                          ) : (
                            <Check className="mr-2 h-3.5 w-3.5 text-emerald-500" />
                          )}
                          {has ? "Quitar " : "Asignar "} {ROLE_META[r].label}
                        </DropdownMenuItem>
                      );
                    })}

                    {/* Nivel económico del creador (fija el % de reparto). */}
                    <DropdownMenuSeparator />
                    <DropdownMenuLabel className="text-xs uppercase">
                      Nivel económico {u.creator_level ? `· actual: ${u.creator_level}` : ""}
                    </DropdownMenuLabel>
                    {([
                      { level: "basic", label: "Básico (60%)" },
                      { level: "verified", label: "Verificado (70%)" },
                      { level: "featured", label: "Destacado (75%)" },
                      { level: "none", label: "Sin nivel (derivar)" },
                    ] as const).map(({ level, label }) => (
                      <DropdownMenuItem
                        key={level}
                        onClick={() => levelMutation.mutate({ userId: u.id, level })}
                        className="cursor-pointer"
                        disabled={levelMutation.isPending || u.creator_level === level}
                      >
                        {level === "featured" ? (
                          <Trophy className="mr-2 h-3.5 w-3.5 text-amber-500" />
                        ) : level === "none" ? (
                          <X className="mr-2 h-3.5 w-3.5 text-muted-foreground" />
                        ) : (
                          <Check className="mr-2 h-3.5 w-3.5 text-emerald-500" />
                        )}
                        {label}
                      </DropdownMenuItem>
                    ))}
                  </DropdownMenuContent>
                </DropdownMenu>

                <Button
                  variant="outline"
                  size="sm"
                  className="border-border/70 text-foreground hover:border-primary/50 hover:bg-primary/10"
                  onClick={() => setTransactionsUser(u)}
                >
                  <Receipt className="mr-1.5 h-3.5 w-3.5" />
                  Movimientos
                </Button>

                {isSuperAdmin && (
                  <>
                    <Button
                      variant="outline"
                      size="sm"
                      className="border-border/70 text-foreground hover:border-primary/50 hover:bg-primary/10"
                      onClick={() => openAccountDialog(u)}
                      disabled={accountMutation.isPending || authUser?.id === u.id}
                      title={authUser?.id === u.id ? "No puedes cambiar el estado de tu propia cuenta" : undefined}
                    >
                      {u.account_status === "active" ? (
                        <ShieldCheck className="mr-1.5 h-3.5 w-3.5" />
                      ) : (
                        <Ban className="mr-1.5 h-3.5 w-3.5" />
                      )}
                      Estado
                    </Button>

                    <Button
                      variant="outline"
                      size="sm"
                      className="border-primary/40 text-primary hover:bg-primary/10 hover:text-primary"
                      onClick={() => openMembershipDialog(u)}
                      disabled={authUser?.id === u.id}
                      title={authUser?.id === u.id ? "No puedes regalarte una membresía" : undefined}
                    >
                      <Crown className="mr-1.5 h-3.5 w-3.5" />
                      Membresía
                    </Button>

                    <DropdownMenu>
                      <DropdownMenuTrigger asChild>
                        <Button
                          variant="outline"
                          size="sm"
                          className="border-amber-500/40 text-amber-300 hover:bg-amber-500/10 hover:text-amber-200"
                          disabled={coinsMutation.isPending}
                        >
                          <Coins className="mr-1.5 h-3.5 w-3.5" />
                          Coins
                        </Button>
                      </DropdownMenuTrigger>
                      <DropdownMenuContent align="end" className="w-56">
                        <DropdownMenuLabel className="text-xs uppercase">
                          Regalar CharCoins
                        </DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        {([50, 100, 250] as const).map((amount) => (
                          <DropdownMenuItem
                            key={amount}
                            onClick={() => sendCoins(u.id, amount, "reward")}
                            className="cursor-pointer"
                            disabled={coinsMutation.isPending}
                          >
                            <Coins className="mr-2 h-3.5 w-3.5 text-amber-400" />
                            +{amount} de regalo
                          </DropdownMenuItem>
                        ))}
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                          onClick={() => promptCustomCoins(u.id)}
                          className="cursor-pointer"
                          disabled={coinsMutation.isPending}
                        >
                          Regalo personalizado...
                        </DropdownMenuItem>
                      </DropdownMenuContent>
                    </DropdownMenu>

                    {u.creator_gems && authUser?.id !== u.id && (
                      <Button
                        variant="outline"
                        size="sm"
                        className="border-violet-500/40 text-violet-700 hover:bg-violet-500/10 hover:text-violet-800 dark:text-violet-300 dark:hover:text-violet-200"
                        onClick={() => openGemsDialog(u)}
                        disabled={gemsMutation.isPending}
                      >
                        <Gem className="mr-1.5 h-3.5 w-3.5" />
                        Gemas
                      </Button>
                    )}
                  </>
                )}
              </div>
            </Card>
          ))}

          {data.meta.last_page > 1 && (
            <div className="mt-6 flex items-center justify-center gap-2">
              <Button
                variant="outline"
                size="sm"
                disabled={page === 1}
                onClick={() => setPage((p) => p - 1)}
              >
                <ChevronLeft className="mr-1 h-4 w-4" /> Anterior
              </Button>
              <span className="text-sm text-muted-foreground px-3">
                {data.meta.current_page} / {data.meta.last_page}
                <span className="ml-2 text-xs">({data.meta.total} total)</span>
              </span>
              <Button
                variant="outline"
                size="sm"
                disabled={page >= data.meta.last_page}
                onClick={() => setPage((p) => p + 1)}
              >
                Siguiente <ChevronRight className="ml-1 h-4 w-4" />
              </Button>
            </div>
          )}
        </div>
      )}
      <Dialog
        open={accountDialog !== null}
        onOpenChange={(open) => {
          if (!open && !accountMutation.isPending) setAccountDialog(null);
        }}
      >
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Estado de la cuenta</DialogTitle>
            <DialogDescription>
              {accountDialog
                ? `Gestiona el acceso de ${accountDialog.name} (${accountDialog.email}).`
                : "Gestiona el acceso de esta cuenta."}
            </DialogDescription>
          </DialogHeader>

          {accountDialog && (
            <form
              className="space-y-5"
              onSubmit={(event) => {
                event.preventDefault();
                submitAccountStatus();
              }}
            >
              <div className="rounded-md border border-border/70 bg-muted/20 p-3 text-sm">
                <span className="text-muted-foreground">Estado actual:</span>{" "}
                <span className="font-medium">
                  {ACCOUNT_STATUS_META[accountDialog.account_status].label}
                </span>
              </div>

              <fieldset className="space-y-2">
                <legend className="text-sm font-medium">Nuevo estado</legend>
                <div className="grid gap-2 sm:grid-cols-3">
                  {([
                    { status: "active", icon: ShieldCheck },
                    { status: "suspended", icon: Clock3 },
                    { status: "banned", icon: Ban },
                  ] as const).map(({ status, icon: Icon }) => {
                    const meta = ACCOUNT_STATUS_META[status];
                    const selected = nextAccountStatus === status;
                    return (
                      <button
                        key={status}
                        type="button"
                        aria-pressed={selected}
                        onClick={() => setNextAccountStatus(status)}
                        className={`min-h-20 rounded-md border p-3 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${
                          selected
                            ? meta.color
                            : "border-border/70 bg-background hover:border-primary/40 hover:bg-muted/30"
                        }`}
                      >
                        <Icon className="mb-2 h-4 w-4" aria-hidden="true" />
                        <span className="block text-sm font-medium">{meta.label}</span>
                      </button>
                    );
                  })}
                </div>
                <p className="text-xs text-muted-foreground">
                  {ACCOUNT_STATUS_META[nextAccountStatus].description}
                </p>
              </fieldset>

              {nextAccountStatus === "suspended" && (
                <fieldset className="space-y-3">
                  <legend className="text-sm font-medium">Duracion de la suspension</legend>
                  <div className="flex flex-wrap gap-4">
                    <label className="inline-flex items-center gap-2 text-sm">
                      <input
                        type="radio"
                        name="suspension-mode"
                        value="temporary"
                        checked={suspensionMode === "temporary"}
                        onChange={() => setSuspensionMode("temporary")}
                        className="h-4 w-4 accent-primary"
                      />
                      Temporal
                    </label>
                    <label className="inline-flex items-center gap-2 text-sm">
                      <input
                        type="radio"
                        name="suspension-mode"
                        value="permanent"
                        checked={suspensionMode === "permanent"}
                        onChange={() => setSuspensionMode("permanent")}
                        className="h-4 w-4 accent-primary"
                      />
                      Permanente
                    </label>
                  </div>
                  {suspensionMode === "temporary" && (
                    <div className="space-y-1.5">
                      <label htmlFor="suspended-until" className="text-sm font-medium">
                        Finaliza el
                      </label>
                      <Input
                        id="suspended-until"
                        type="datetime-local"
                        value={suspendedUntil}
                        onChange={(event) => setSuspendedUntil(event.target.value)}
                        required
                      />
                      <p className="text-xs text-muted-foreground">
                        La fecha se interpreta en la zona horaria de este dispositivo.
                      </p>
                    </div>
                  )}
                </fieldset>
              )}

              <div className="space-y-1.5">
                <label htmlFor="account-status-reason" className="text-sm font-medium">
                  Motivo interno
                </label>
                <Textarea
                  id="account-status-reason"
                  value={accountReason}
                  onChange={(event) => setAccountReason(event.target.value)}
                  maxLength={1000}
                  rows={4}
                  required
                  placeholder="Describe de forma objetiva por que se realiza este cambio."
                />
                <div className="flex justify-between gap-3 text-xs text-muted-foreground">
                  <span>No se muestra en el perfil publico.</span>
                  <span>{accountReason.length}/1000</span>
                </div>
              </div>

              {nextAccountStatus !== "active" && (
                <div className="rounded-md border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-200">
                  Las sesiones y tokens actuales se revocaran inmediatamente.
                </div>
              )}

              <label className="flex items-start gap-2 rounded-md border border-border/70 p-3 text-sm">
                <input
                  type="checkbox"
                  checked={accountConfirmed}
                  onChange={(event) => setAccountConfirmed(event.target.checked)}
                  className="mt-0.5 h-4 w-4 accent-primary"
                />
                <span>Confirmo que revise la cuenta y el efecto de este cambio.</span>
              </label>

              <DialogFooter>
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => setAccountDialog(null)}
                  disabled={accountMutation.isPending}
                >
                  Cancelar
                </Button>
                <Button
                  type="submit"
                  disabled={
                    accountMutation.isPending ||
                    !accountConfirmed ||
                    accountReason.trim().length < 3 ||
                    nextAccountStatus === accountDialog.account_status ||
                    (nextAccountStatus === "suspended" &&
                      suspensionMode === "temporary" &&
                      !suspendedUntil)
                  }
                >
                  {accountMutation.isPending ? "Aplicando..." : "Aplicar cambio"}
                </Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>

      <Dialog
        open={membershipDialog !== null}
        onOpenChange={(open) => {
          if (!open && !grantGiftMutation.isPending && !revokeGiftMutation.isPending) {
            setMembershipDialog(null);
          }
        }}
      >
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <Gift className="h-4 w-4 text-primary" aria-hidden="true" />
              Regalo de membresía
            </DialogTitle>
            <DialogDescription>
              {membershipTarget
                ? `Regala Premium o Premium Plus a ${membershipTarget.name} por tiempo limitado. Queda en la auditoría y se le avisa en la app y por correo.`
                : "Regala Premium o Premium Plus por tiempo limitado."}
            </DialogDescription>
          </DialogHeader>

          {membershipTarget && (
            <div className="space-y-5">
              <div className="grid gap-2 rounded-md border border-border/70 bg-muted/20 p-3 text-sm sm:grid-cols-2">
                <div>
                  <span className="text-muted-foreground">Plan real:</span>{" "}
                  <span className="font-medium">
                    {MEMBERSHIP_META[giftHistory?.meta.plan ?? membershipTarget.plan ?? "free"]?.label ?? "Gratis"}
                  </span>
                </div>
                <div>
                  <span className="text-muted-foreground">Plan pagado:</span>{" "}
                  <span className="font-medium">
                    {giftHistory ? MEMBERSHIP_META[giftHistory.meta.paid_plan]?.label ?? "Gratis" : "…"}
                  </span>
                </div>
              </div>

              {currentGift ? (
                <form
                  className="space-y-4"
                  onSubmit={(event) => {
                    event.preventDefault();
                    submitRevoke();
                  }}
                >
                  <div className="rounded-md border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm">
                    <p className="font-medium text-emerald-300">
                      Regalo vigente: {MEMBERSHIP_META[currentGift.plan]?.label ?? currentGift.plan}
                    </p>
                    <p className="mt-1 text-muted-foreground">
                      Termina el {formatAccountDate(currentGift.ends_at) ?? "—"}
                    </p>
                    {activeGift?.granted_by && (
                      <p className="mt-1 break-words text-xs text-muted-foreground">
                        Otorgado por {activeGift.granted_by.name}: {activeGift.reason}
                      </p>
                    )}
                  </div>

                  <div className="space-y-1.5">
                    <label htmlFor="gift-revoke-reason" className="text-sm font-medium">
                      Motivo de la revocación
                    </label>
                    <Textarea
                      id="gift-revoke-reason"
                      value={revokeReason}
                      onChange={(event) => setRevokeReason(event.target.value)}
                      maxLength={500}
                      rows={3}
                      required
                      placeholder="Explica por qué se retira el regalo."
                    />
                    <div className="flex justify-between gap-3 text-xs text-muted-foreground">
                      <span>Queda en la auditoría; el usuario no lo ve.</span>
                      <span>{revokeReason.length}/500</span>
                    </div>
                  </div>

                  <DialogFooter>
                    <Button
                      type="button"
                      variant="outline"
                      onClick={() => setMembershipDialog(null)}
                      disabled={revokeGiftMutation.isPending}
                    >
                      Cerrar
                    </Button>
                    <Button
                      type="submit"
                      variant="destructive"
                      disabled={revokeGiftMutation.isPending || revokeReason.trim().length < 3}
                    >
                      {revokeGiftMutation.isPending ? "Revocando..." : "Revocar regalo"}
                    </Button>
                  </DialogFooter>
                </form>
              ) : (
                <form
                  className="space-y-5"
                  onSubmit={(event) => {
                    event.preventDefault();
                    submitGift();
                  }}
                >
                  <fieldset className="space-y-2">
                    <legend className="text-sm font-medium">Plan</legend>
                    <div className="grid gap-2 sm:grid-cols-2">
                      {GIFT_PLAN_OPTIONS.map(({ plan, icon: Icon }) => {
                        const selected = giftPlan === plan;
                        return (
                          <button
                            key={plan}
                            type="button"
                            aria-pressed={selected}
                            onClick={() => setGiftPlan(plan)}
                            className={`rounded-md border p-3 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${
                              selected
                                ? MEMBERSHIP_META[plan].color
                                : "border-border/70 bg-background hover:border-primary/40 hover:bg-muted/30"
                            }`}
                          >
                            <Icon className="mb-2 h-4 w-4" aria-hidden="true" />
                            <span className="block text-sm font-medium">{MEMBERSHIP_META[plan].label}</span>
                          </button>
                        );
                      })}
                    </div>
                  </fieldset>

                  <fieldset className="space-y-2">
                    <legend className="text-sm font-medium">Duración</legend>
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                      {GIFT_DURATIONS.map((days) => {
                        const selected = giftDays === days;
                        return (
                          <button
                            key={days}
                            type="button"
                            aria-pressed={selected}
                            onClick={() => setGiftDays(days)}
                            className={`rounded-md border px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${
                              selected
                                ? "border-primary/50 bg-primary/15 text-primary"
                                : "border-border/70 bg-background hover:border-primary/40 hover:bg-muted/30"
                            }`}
                          >
                            {days} días
                          </button>
                        );
                      })}
                    </div>
                    <p className="text-xs text-muted-foreground">
                      Terminará el {formatAccountDate(new Date(giftOpenedAt + giftDays * 86_400_000).toISOString())}. No se
                      renueva ni genera cobros.
                    </p>
                  </fieldset>

                  <div className="space-y-1.5">
                    <label htmlFor="gift-reason" className="text-sm font-medium">
                      Motivo interno
                    </label>
                    <Textarea
                      id="gift-reason"
                      value={giftReason}
                      onChange={(event) => setGiftReason(event.target.value)}
                      maxLength={500}
                      rows={3}
                      required
                      placeholder="Por ejemplo: premio del concurso de noviembre."
                    />
                    <div className="flex justify-between gap-3 text-xs text-muted-foreground">
                      <span>Queda en la auditoría; el usuario no lo ve.</span>
                      <span>{giftReason.length}/500</span>
                    </div>
                  </div>

                  <DialogFooter>
                    <Button
                      type="button"
                      variant="outline"
                      onClick={() => setMembershipDialog(null)}
                      disabled={grantGiftMutation.isPending}
                    >
                      Cancelar
                    </Button>
                    <Button
                      type="submit"
                      disabled={grantGiftMutation.isPending || giftReason.trim().length < 3}
                    >
                      {grantGiftMutation.isPending ? "Regalando..." : "Regalar membresía"}
                    </Button>
                  </DialogFooter>
                </form>
              )}

              <section className="space-y-2">
                <h3 className="flex items-center gap-2 text-sm font-medium">
                  <History className="h-4 w-4 text-muted-foreground" aria-hidden="true" />
                  Historial de regalos
                </h3>
                {giftHistoryLoading ? (
                  <Skeleton className="h-16 w-full rounded-md" />
                ) : !giftHistory?.data.length ? (
                  <p className="text-xs text-muted-foreground">
                    Este usuario no ha recibido regalos de membresía.
                  </p>
                ) : (
                  <ul className="space-y-2">
                    {giftHistory.data.map((gift) => {
                      const status = GIFT_STATUS_META[gift.status] ?? GIFT_STATUS_META.invalid;
                      return (
                        <li key={gift.id} className="rounded-md border border-border/70 p-3 text-xs">
                          <div className="flex flex-wrap items-center justify-between gap-2">
                            <span className="text-sm font-medium">
                              {MEMBERSHIP_META[gift.plan]?.label ?? gift.plan}
                            </span>
                            <Badge className={`text-[10px] border ${status.color}`}>{status.label}</Badge>
                          </div>
                          <p className="mt-1 text-muted-foreground">
                            {formatGiftDate(gift.starts_at)} → {formatGiftDate(gift.ends_at)}
                            {gift.granted_by ? ` · por ${gift.granted_by.name}` : ""}
                          </p>
                          <p className="mt-1 break-words">{gift.reason}</p>
                          {gift.revoked_at && (
                            <p className="mt-1 break-words text-red-300">
                              Revocado el {formatGiftDate(gift.revoked_at)}
                              {gift.revoked_by ? ` por ${gift.revoked_by.name}` : ""}: {gift.revoke_reason}
                            </p>
                          )}
                        </li>
                      );
                    })}
                  </ul>
                )}
              </section>
            </div>
          )}
        </DialogContent>
      </Dialog>

      <Dialog
        open={gemsDialog !== null}
        onOpenChange={(open) => {
          if (!open && !gemsMutation.isPending) setGemsDialog(null);
        }}
      >
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <span className="flex h-8 w-8 items-center justify-center rounded-full bg-violet-500/15 text-violet-700 dark:text-violet-300">
                <Gem className="h-4 w-4" aria-hidden="true" />
              </span>
              Enviar CharGemas
            </DialogTitle>
            <DialogDescription>
              {gemsTarget
                ? `Para ${gemsTarget.name}${gemsTarget.username ? ` (@${gemsTarget.username})` : ""}.`
                : "Para este creador."}
            </DialogDescription>
          </DialogHeader>

          {gemsTarget && !gemCanReceive && (
            <div className="space-y-5">
              <div className="rounded-md border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-900 dark:text-amber-100">
                La cuenta de este creador está suspendida o inhabilitada, así que ahora no puede recibir CharGemas.
                Si la reactivas desde «Estado», podrás enviarle.
              </div>
              <DialogFooter>
                <Button type="button" variant="outline" onClick={() => setGemsDialog(null)}>
                  Cerrar
                </Button>
              </DialogFooter>
            </div>
          )}

          {gemsTarget && gemCanReceive && (
            <form
              className="space-y-5"
              onSubmit={(event) => {
                event.preventDefault();
                submitGems();
              }}
            >
              {gemUnconfirmed && (
                <div
                  role="status"
                  className="rounded-md border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-900 dark:text-amber-100"
                >
                  No pudimos confirmar el último envío. Vuelve a pulsar «Enviar» con la misma cantidad: si ya se había
                  hecho, no se enviará dos veces.
                </div>
              )}

              {gemsTarget.creator_gems && (
                <div className="grid grid-cols-2 gap-2 text-sm">
                  <div className="rounded-md border border-border/70 bg-muted/20 p-3">
                    <div className="text-xs text-muted-foreground">Disponibles</div>
                    <div className="mt-0.5 font-semibold tabular-nums">
                      {formatGems(gemsTarget.creator_gems.available)}
                    </div>
                  </div>
                  <div className="rounded-md border border-border/70 bg-muted/20 p-3">
                    <div className="text-xs text-muted-foreground">En espera</div>
                    <div className="mt-0.5 font-semibold tabular-nums">
                      {formatGems(gemsTarget.creator_gems.pending)}
                    </div>
                  </div>
                </div>
              )}

              <fieldset className="space-y-2">
                <legend className="text-sm font-medium">Cantidad</legend>
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                  {GEM_QUICK_AMOUNTS.map((amount) => {
                    const selected = parsedGemAmount === amount;
                    return (
                      <button
                        key={amount}
                        type="button"
                        aria-pressed={selected}
                        disabled={gemUnconfirmed}
                        onClick={() => chooseGemAmount(String(amount))}
                        className={`rounded-md border px-3 py-2 text-sm font-medium tabular-nums transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60 ${
                          selected
                            ? "border-violet-500/60 bg-violet-500/15 text-violet-800 dark:text-violet-200"
                            : "border-border/70 bg-background hover:border-violet-500/40 hover:bg-violet-500/5"
                        }`}
                      >
                        +{formatGems(amount)}
                      </button>
                    );
                  })}
                </div>
                <div className="space-y-1.5">
                  <label htmlFor="gem-amount" className="text-xs text-muted-foreground">
                    O escribe otra cantidad (1 a 100,000)
                  </label>
                  <Input
                    id="gem-amount"
                    type="number"
                    inputMode="numeric"
                    min={1}
                    max={GEM_MAX_PER_SEND}
                    step={1}
                    value={gemAmount}
                    onChange={(event) => chooseGemAmount(event.target.value)}
                    disabled={gemUnconfirmed}
                    aria-invalid={gemAmountError}
                    required
                  />
                </div>
                <p
                  className={`text-xs ${gemAmountError ? "text-destructive" : "text-muted-foreground"}`}
                  aria-live="polite"
                >
                  {gemAmountError
                    ? "Escribe un número entero entre 1 y 100,000."
                    : gemValueLabel ?? "Elige o escribe cuántas CharGemas quieres enviar."}
                </p>
              </fieldset>

              <div className="space-y-1.5">
                <label htmlFor="gem-reason" className="text-sm font-medium">
                  Motivo interno
                </label>
                <Textarea
                  id="gem-reason"
                  value={gemReason}
                  onChange={(event) => setGemReason(event.target.value)}
                  maxLength={240}
                  rows={3}
                  readOnly={gemUnconfirmed}
                  aria-invalid={gemReasonError}
                  required
                  placeholder="Por ejemplo: premio del concurso de noviembre."
                />
                <div className="flex justify-between gap-3 text-xs text-muted-foreground">
                  <span className={gemReasonError ? "text-destructive" : undefined} aria-live="polite">
                    {gemReasonError ? "Escribe al menos 3 caracteres." : "Queda en Auditoría. El creador no lo ve."}
                  </span>
                  <span>{gemReason.length}/240</span>
                </div>
              </div>

              <div className="rounded-md border border-violet-500/30 bg-violet-500/10 p-3 text-sm text-violet-900 dark:text-violet-100">
                Las CharGemas son dinero real: el creador puede retirarlas a su banco y CharBook las paga de su
                saldo de Stripe. Un envío no se puede deshacer desde el panel.
              </div>

              <label className="flex items-start gap-2 rounded-md border border-border/70 p-3 text-sm">
                <input
                  type="checkbox"
                  checked={gemConfirmed}
                  onChange={(event) => setGemConfirmed(event.target.checked)}
                  className="mt-0.5 h-4 w-4 accent-violet-600"
                />
                <span>
                  {gemAmountValid
                    ? `Confirmo que quiero enviar ${formatGems(parsedGemAmount)} CharGemas a ${gemsTarget.name}.`
                    : `Confirmo que quiero enviar CharGemas a ${gemsTarget.name}.`}
                </span>
              </label>

              <DialogFooter>
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => setGemsDialog(null)}
                  disabled={gemsMutation.isPending}
                >
                  Cancelar
                </Button>
                <Button
                  type="submit"
                  className="bg-violet-600 text-white hover:bg-violet-700"
                  disabled={
                    gemsMutation.isPending ||
                    !gemConfirmed ||
                    !gemAmountValid ||
                    gemReason.trim().length < 3
                  }
                >
                  {gemsMutation.isPending
                    ? "Enviando..."
                    : gemAmountValid
                      ? `Enviar ${formatGems(parsedGemAmount)} CharGemas`
                      : "Enviar CharGemas"}
                </Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>

      {transactionsUser && (
        <UserTransactionsDialog
          key={transactionsUser.id}
          user={transactionsUser}
          onClose={() => setTransactionsUser(null)}
        />
      )}
    </div>
  );
}
