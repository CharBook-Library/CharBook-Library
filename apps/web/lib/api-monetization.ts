"use client";

import { apiClient } from "./api-client";
import type { WorkMonetization } from "./types";

/** Cliente de la capa de monetización (espejo de routes/api.php). */

export interface WalletInfo {
  premium_balance: number;
  reward_balance: number;
  plan: "premium" | "premium_plus" | null;
  unlock_discount_pct?: number;
  reward_limits: {
    daily_cap: number;
    earned_today: number;
    ad_daily_cap: number;
    ads_today: number;
    max_pct_per_unlock: number;
    weekly_cap?: number;
    earned_this_week?: number;
  };
  rewards?: {
    daily_login: number;
    daily_claimed: boolean;
    per_ad: number;
    book_complete: number;
    streak_bonus: number;
    streak_length: number;
    streak_days: number;
    plus_monthly?: number;
  };
  ads?: {
    available: boolean;
    test_mode: boolean;
  };
}

export interface PlansInfo {
  currency: string;
  interval: "month";
  auto_renews: boolean;
  premium: { price_usd: number };
  premium_plus: { price_usd: number; monthly_reward_coins: number };
  premium_unlock_discount_pct: number;
  ai_summaries_available?: boolean;
}

export interface DailyRewardResult {
  granted: number;
  streak_bonus?: number;
  already_claimed?: boolean;
  streak_days?: number;
}

export interface AdSessionResult {
  nonce: string;
  coins?: number;
  granted?: number;
  capped?: boolean;
  dev_confirmed?: boolean;
}

export interface CoinPackage {
  id: number;
  name: string;
  coins: number;
  bonus_coins: number;
  price_usd: string;
  stripe_price_id?: string | null;
  is_active: boolean;
  sort?: number;
}

export interface RecommendedCoinPackage {
  name: string;
  coins: number;
  bonus_coins: number;
  price_usd: string;
  sort: number;
}

export interface ChapterAccess {
  chapter_id: number;
  number: number;
  coin_price: number;
  access: boolean;
  reason: string;
  early_access: boolean;
  /** "Esperar para desbloquear" gratis: disponible en capítulos de pago normales. */
  wait_available?: boolean;
  /** Horas de espera configuradas para desbloqueo gratis. */
  wait_hours?: number;
  /** ISO8601 — si el lector ya reservó, cuándo queda disponible gratis. */
  wait_until?: string | null;
  /** Lectura secuencial: cuando reason === "locked_sequential", la "puerta" a pagar. */
  gate_number?: number;
  gate_chapter_id?: number;
  gate_price?: number;
}

export interface WorkMonetizationInput extends WorkMonetization {
  in_unlimited_catalog?: boolean;
  work_coin_price?: number;
  chapters?: Array<{
    id: number;
    coin_price: number;
    early_access_until: string | null;
  }>;
}

export interface WorkAccess {
  is_paid: boolean;
  price: number;
  access: boolean;
  reason: "free" | "purchased" | "subscription" | "owner" | "staff" | "work_purchase";
  purchased: boolean;
  pricing: { base: number; discount_pct: number; total: number };
  max_reward_pct: number;
}

export interface CreatorPricingRules {
  chapter_max_price: number;
  recommended_min: number;
  recommended_max: number;
  work_min_price: number;
  work_max_price: number;
  work_recommended_min: number;
  work_recommended_max: number;
  usd_per_coin: number;
  net_usd_per_coin: number;
  usd_per_gem: number;
  wait_hours_options: number[];
  wait_default_enabled: boolean;
  wait_default_hours: number;
}

export type IdentityStatusValue = "none" | "pending" | "approved" | "rejected" | "expired";

export type IdentityDocumentType = "id_card" | "passport";

export interface CreatorIdentityStatus {
  status: IdentityStatusValue;
  verified_at: string | null;
  document_type: string | null;
  submitted_at: string | null;
  rejection_reason: string | null;
  can_submit: boolean;
  can_resume: boolean;
  needs_bank: boolean;
  needs_earnings: boolean;
  account_changed: boolean;
  available: boolean;
  min_gems: number;
  limit_message: string | null;
}

export interface CreatorGemMovement {
  id: number;
  amount: number;
  status: "pending" | "available" | "reversed" | "paid_out";
  source: string;
  available_at: string | null;
  created_at: string;
  book: { title: string; slug: string } | null;
  month: string | null;
}

export interface AdminIdentityVerification {
  id: number;
  status: IdentityStatusValue;
  provider: string | null;
  provider_status: string | null;
  document_type: string | null;
  document_country: string | null;
  over_18: boolean | null;
  legal_name: string | null;
  document_last4: string | null;
  document_expires_on: string | null;
  rejection_reason: string | null;
  submitted_at: string | null;
  decided_at: string | null;
  user: { id: number; name: string; username: string | null; email: string } | null;
}

export interface IdentityProviderUsage {
  name: string;
  label: string;
  configured: boolean;
  used: number;
  cap: number;
  available: boolean;
}

export interface TreasuryPackageRow {
  id: number;
  name: string;
  coins: number;
  price_usd: number;
  net_usd: number;
  net_usd_per_coin: number;
}

export interface TreasuryReport {
  currency: string;
  exchange_rate: number | null;
  creators: {
    pending_gems: number;
    available_gems: number;
    debt_gems: number;
    fund_pending_usd: number;
    wallet_usd: number;
    in_flight_usd: number;
    in_flight_local: number;
    owed_local: number | null;
    waiting_payouts: number;
  };
  stripe: {
    ok: boolean;
    available_local: number | null;
    pending_local: number | null;
    total_local: number | null;
  };
  covered: boolean | null;
  shortfall_local: number;
  free_local: number;
  recommended_min_balance_local: number | null;
  net_usd_per_coin: number;
  floor_source: "package" | "purchase" | "reference";
  packages: TreasuryPackageRow[];
}

export interface CreatorWalletInfo {
  pending_coins: number;
  available_coins: number;
  lifetime_coins: number;
  pending_usd: number;
  available_usd: number;
  payouts_enabled: boolean;
  auto_payouts: boolean;
  coin_to_usd: number;
  identity: CreatorIdentityStatus;
  gems: {
    usd_per_gem: number;
    min_payout_gems: number;
    subscription_fund_pct: number;
    fund_hold_days: number;
  };
  payout_rules: {
    min_usd: number;
    fee_pct: number;
    max_per_week: number;
    hold_days: number;
    auto_enabled: boolean;
    auto_day: number;
    country: string;
  };
  settlement: {
    currency: string;
    exchange_rate: number | null;
    configured: boolean;
    pending_local: number | null;
    available_local: number | null;
  };
  revenue_share_pct: number;
  platform_fee_pct: number;
  creator_level?: "none" | "basic" | "verified" | "featured";
  creator_level_label?: string;
  earnings_examples: Array<{
    reader_spends: number;
    you_earn: number;
    you_earn_usd: number;
    you_earn_local: number | null;
  }>;
  pricing_rules: CreatorPricingRules;
}

export interface CreatorPayoutRow {
  id: number;
  amount_usd: string | number;
  fee_usd: string | number;
  currency: string;
  exchange_rate: string | number | null;
  amount_local: string | number | null;
  status: "requested" | "processing" | "paid" | "failed" | "rejected";
  trigger: "manual" | "auto";
  processed_at: string | null;
  created_at: string;
}

export interface ConnectStatus {
  connected: boolean;
  payouts_enabled: boolean;
  details_submitted?: boolean;
  requirements_due?: string[];
  requirements_eventually_due?: string[];
  requirements_pending?: string[];
  disabled_reason?: string | null;
  reconnect_required?: boolean;
  message?: string;
}

export type MonetizationSettings = Record<string, unknown>;

export type CoinPackageInput = Partial<
  Pick<
    CoinPackage,
    "name" | "coins" | "bonus_coins" | "price_usd" | "stripe_price_id" | "is_active" | "sort"
  >
>;

export const monetizationApi = {
  // ===== Lector =====
  wallet: () => apiClient.get<WalletInfo>("/wallet").then((r) => r.data),
  walletTransactions: (page = 1) =>
    apiClient.get("/wallet/transactions", { params: { page } }).then((r) => r.data),
  packages: () =>
    apiClient.get<{ data: CoinPackage[] }>("/coin-packages").then((r) => r.data.data),
  plans: () => apiClient.get<{ data: PlansInfo }>("/plans").then((r) => r.data.data),

  bookAccess: (slug: string) =>
    apiClient
      .get<{
        data: ChapterAccess[];
        monetization: WorkMonetization & { in_unlimited_catalog?: boolean };
        work?: WorkAccess;
        plan: string | null;
      }>(`/books/${slug}/access`)
      .then((r) => r.data),

  purchaseWork: (slug: string, useReward: number, expectedTotal: number, idempotencyKey: string) =>
    apiClient
      .post<{ work: WorkAccess; message?: string }>(`/books/${slug}/purchase`, {
        use_reward: useReward,
        expected_total: expectedTotal,
        idempotency_key: idempotencyKey,
      })
      .then((r) => r.data),

  unlockChapter: (chapterId: number, useReward: number, idempotencyKey: string, expectedTotal?: number) =>
    apiClient
      .post(`/chapters/${chapterId}/unlock`, {
        use_reward: useReward,
        idempotency_key: idempotencyKey,
        ...(expectedTotal === undefined ? {} : { expected_total: expectedTotal }),
      })
      .then((r) => r.data),

  /** Reserva el capítulo para que se desbloquee gratis tras la espera. */
  startWaitUnlock: (chapterId: number) =>
    apiClient
      .post<{ unlocks_at: string; wait_hours: number }>(`/chapters/${chapterId}/wait-unlock`, {})
      .then((r) => r.data),

  unlockPack: (
    slug: string,
    size: number,
    fromChapter: number,
    useReward: number,
    idempotencyKey: string,
    expectedTotal?: number,
  ) =>
    apiClient
      .post(`/books/${slug}/unlock-pack`, {
        size,
        from_chapter: fromChapter,
        use_reward: useReward,
        idempotency_key: idempotencyKey,
        ...(expectedTotal === undefined ? {} : { expected_total: expectedTotal }),
      })
      .then((r) => r.data),

  myUnlocks: (page = 1) => apiClient.get("/me/unlocks", { params: { page } }).then((r) => r.data),

  checkout: (input: {
    package_id?: number;
    plan?: "premium" | "premium_plus";
    accept_recurring?: boolean;
    consent_source?: "web.subscribe_confirm";
  }) =>
    apiClient.post<{ url: string }>("/billing/checkout", input).then((r) => r.data),

  /** Stripe Customer Portal: gestionar suscripción, métodos de pago y facturas. */
  billingPortal: () =>
    apiClient.post<{ url: string }>("/billing/portal").then((r) => r.data),

  subscription: () => apiClient.get("/me/billing/subscription").then((r) => r.data.data),

  dailyLogin: () => apiClient.post<DailyRewardResult>("/rewards/daily-login").then((r) => r.data),

  adSession: (placement: "catalog" | "profile" | "reward_screen" | "between_chapters") =>
    apiClient.post<AdSessionResult>("/ads/session", { placement }).then((r) => r.data),

  readingEvent: (input: { book_id: number; chapter_id?: number; milestone: string; seconds: number; scroll_pct: number }) =>
    apiClient.post("/reading-events", input).then((r) => r.data),

  secureFile: (slug: string) =>
    apiClient.get<{ url: string; expires_in: number }>(`/books/${slug}/secure-file`).then((r) => r.data),

  // ===== Creador =====
  creator: {
    wallet: () => apiClient.get<CreatorWalletInfo>("/me/creator/wallet").then((r) => r.data),
    earnings: (days = 30) => apiClient.get("/me/creator/earnings", { params: { days } }).then((r) => r.data),
    transactions: (page = 1) =>
      apiClient
        .get<{ data: CreatorGemMovement[]; current_page: number; last_page: number }>("/me/creator/transactions", {
          params: { page },
        })
        .then((r) => r.data),
    identity: () => apiClient.get<CreatorIdentityStatus>("/me/creator/identity").then((r) => r.data),
    startIdentity: (documentType: IdentityDocumentType) =>
      apiClient
        .post<{ url: string; identity: CreatorIdentityStatus }>("/me/creator/identity/session", {
          document_type: documentType,
          consent: true,
        })
        .then((r) => r.data),
    connect: () => apiClient.post<{ url: string }>("/me/creator/connect").then((r) => r.data),
    connectStatus: () => apiClient.get<ConnectStatus>("/me/creator/connect/status").then((r) => r.data),
    requestPayout: () => apiClient.post<{ data: CreatorPayoutRow }>("/me/creator/payouts").then((r) => r.data),
    payouts: (page = 1) =>
      apiClient.get<{ data: CreatorPayoutRow[] }>("/me/creator/payouts", { params: { page } }).then((r) => r.data),
    updatePayoutSettings: (autoPayouts: boolean) =>
      apiClient
        .patch<{ auto_payouts: boolean }>("/me/creator/payout-settings", { auto_payouts: autoPayouts })
        .then((r) => r.data),
    updateWorkMonetization: (workId: number, input: WorkMonetizationInput) =>
      apiClient.patch(`/me/works/${workId}/monetization`, input).then((r) => r.data),
  },

  // ===== Admin =====
  admin: {
    settings: () =>
      apiClient
        .get<{ data: MonetizationSettings; defaults: MonetizationSettings }>("/admin/monetization/settings")
        .then((r) => r.data.data),
    treasury: () => apiClient.get<TreasuryReport>("/admin/finance/treasury").then((r) => r.data),
    identityVerifications: (status: IdentityStatusValue | "all" = "all", page = 1) =>
      apiClient
        .get<{
          data: AdminIdentityVerification[];
          current_page: number;
          last_page: number;
          total: number;
          providers: IdentityProviderUsage[];
        }>("/admin/identity-verifications", { params: status === "all" ? { page } : { status, page } })
        .then((r) => r.data),
    updateSettings: (settings: MonetizationSettings) =>
      apiClient.put("/admin/monetization/settings", { settings }).then((r) => r.data),
    packages: () =>
      apiClient
        .get<{ data: CoinPackage[]; recommended?: RecommendedCoinPackage[] }>("/admin/coin-packages")
        .then((r) => ({ data: r.data.data ?? [], recommended: r.data.recommended ?? [] })),
    storeRecommendedPackages: () =>
      apiClient
        .post<{ data: CoinPackage[]; message: string }>("/admin/coin-packages/recommended")
        .then((r) => r.data),
    storePackage: (input: CoinPackageInput) => apiClient.post("/admin/coin-packages", input).then((r) => r.data.data),
    updatePackage: (id: number, input: CoinPackageInput) =>
      apiClient.patch(`/admin/coin-packages/${id}`, input).then((r) => r.data.data),
    financeOverview: () => apiClient.get("/admin/finance/overview").then((r) => r.data),
    payouts: (status?: string) =>
      apiClient.get("/admin/payouts", { params: { status } }).then((r) => r.data),
    payoutAction: (id: number, action: "retry" | "reject") =>
      apiClient.patch(`/admin/payouts/${id}`, { action }).then((r) => r.data),
    runCreatorFund: (month?: string) =>
      apiClient.post("/admin/creator-fund/run", { month }).then((r) => r.data),
  },
};
