<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdatePlatformSettingsRequest;
use App\Models\CoinPackage;
use App\Models\CreatorFundDistribution;
use App\Models\CreatorWallet;
use App\Models\Payout;
use App\Models\RevenueEvent;
use App\Services\AuditLogger;
use App\Services\CreatorLedgerService;
use App\Services\PayoutService;
use App\Services\PlatformSettings;
use App\Services\RevenueMath;
use App\Services\StripeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Panel admin de monetización: settings sin deploy, paquetes,
 * métricas financieras, retiros y Creator Fund.
 */
class MonetizationAdminController extends Controller
{
    public function __construct(
        private readonly StripeService $stripe,
        private readonly CreatorLedgerService $ledger,
        private readonly PayoutService $payouts,
    ) {}

    /** GET /admin/monetization/settings — defaults + overrides. */
    public function settings(): JsonResponse
    {
        return response()->json([
            'data' => PlatformSettings::all(),
            'defaults' => PlatformSettings::DEFAULTS,
        ]);
    }

    /** PUT /admin/monetization/settings { settings: {key: value, ...} } */
    public function updateSettings(UpdatePlatformSettingsRequest $request): JsonResponse
    {
        [$before, $after] = DB::transaction(function () use ($request): array {
            $settings = $request->settings();
            $stored = DB::table('platform_settings')
                ->whereIn('key', array_keys($settings))
                ->lockForUpdate()
                ->pluck('value', 'key')
                ->map(fn ($value) => json_decode($value, true))
                ->all();
            $before = [];
            $after = [];
            foreach ($settings as $key => $value) {
                $previous = array_key_exists($key, $stored) ? $stored[$key] : (PlatformSettings::DEFAULTS[$key] ?? null);
                PlatformSettings::set($key, $value, $request->user()->id);
                if (json_encode($previous) !== json_encode($value)) {
                    $before[$key] = $previous;
                    $after[$key] = $value;
                }
            }

            return [$before, $after];
        });

        Cache::forget('platform_settings');
        if ($after !== []) {
            AuditLogger::log($request, 'monetization.settings_update', 'platform_settings', null, 'Parámetros de monetización', null, $before, $after);
        }

        return response()->json(['data' => PlatformSettings::all(), 'message' => 'Parámetros actualizados.']);
    }

    /** CRUD de paquetes de monedas */
    public function packages(): JsonResponse
    {
        return response()->json([
            'data' => CoinPackage::orderBy('sort')->get(),
            'recommended' => CoinPackage::RECOMMENDED,
        ]);
    }

    public function storeRecommendedPackages(Request $request): JsonResponse
    {
        $created = Cache::lock('coin-packages:recommended', 10)->get(fn () => DB::transaction(function (): ?array {
            if (CoinPackage::query()->exists()) {
                return null;
            }

            return array_map(
                fn (array $package) => CoinPackage::create($package + ['is_active' => true]),
                CoinPackage::RECOMMENDED,
            );
        }));

        if (! $created) {
            return response()->json([
                'message' => 'Ya hay paquetes configurados. Actívalos o desactívalos desde la lista.',
            ], 422);
        }

        AuditLogger::log(
            $request,
            'monetization.packages_recommended',
            'coin_packages',
            null,
            'Paquetes de CharCoins recomendados',
            null,
            null,
            ['packages' => array_map(fn (CoinPackage $package) => [
                'id' => $package->id,
                'name' => $package->name,
                'coins' => (int) $package->coins,
                'bonus_coins' => (int) $package->bonus_coins,
                'price_usd' => (string) $package->price_usd,
            ], $created)],
        );

        return response()->json([
            'data' => CoinPackage::orderBy('sort')->get(),
            'message' => 'Paquetes recomendados creados.',
        ], 201);
    }

    public function storePackage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'coins' => 'required|integer|between:1,100000000',
            'bonus_coins' => 'sometimes|integer|between:0,100000000',
            'price_usd' => 'required|numeric|between:0.5,1000000',
            'stripe_price_id' => 'nullable|string|max:120',
            'is_active' => 'sometimes|boolean',
            'sort' => 'sometimes|integer|between:0,1000000',
        ]);

        return response()->json(['data' => CoinPackage::create($data)], 201);
    }

    public function updatePackage(Request $request, CoinPackage $package): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:100',
            'coins' => 'sometimes|integer|between:1,100000000',
            'bonus_coins' => 'sometimes|integer|between:0,100000000',
            'price_usd' => 'sometimes|numeric|between:0.5,1000000',
            'stripe_price_id' => 'nullable|string|max:120',
            'is_active' => 'sometimes|boolean',
            'sort' => 'sometimes|integer|between:0,1000000',
        ]);
        $package->update($data);

        return response()->json(['data' => $package]);
    }

    public function destroyPackage(CoinPackage $package): JsonResponse
    {
        $package->update(['is_active' => false]); // soft: histórico de compras intacto

        return response()->json(['message' => 'Paquete desactivado.']);
    }

    /** GET /admin/finance/overview — métricas financieras globales. */
    public function financeOverview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $from = isset($data['from']) ? \Illuminate\Support\Carbon::parse($data['from']) : now()->startOfMonth();
        $to = isset($data['to']) ? \Illuminate\Support\Carbon::parse($data['to']) : now();

        $byCategory = RevenueEvent::whereBetween('created_at', [$from, $to])
            ->selectRaw("category, sum(gross_usd) as gross, sum(platform_usd) as platform, sum(creator_usd) as creators, count(*) as events")
            ->groupBy('category')
            ->get();

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'by_category' => $byCategory,
            'totals' => [
                'gross_usd' => round((float) $byCategory->sum('gross'), 2),
                'platform_usd' => round((float) $byCategory->sum('platform'), 2),
                'creators_usd' => round((float) $byCategory->sum('creators'), 2),
            ],
            'creators' => [
                'pending_coins' => (int) CreatorWallet::sum('pending_coins'),
                'available_coins' => (int) CreatorWallet::sum('available_coins'),
                'payouts_paid_usd' => round((float) Payout::where('status', 'paid')->sum('amount_usd'), 2),
                'payouts_pending' => Payout::whereIn('status', ['requested', 'processing'])->count(),
            ],
        ]);
    }

    public function treasury(): JsonResponse
    {
        $settlement = $this->payouts->settlement();
        $currency = $settlement['currency'];
        $coinToUsd = (float) PlatformSettings::get('creator.coin_to_usd');

        $pendingGems = (int) CreatorWallet::where('pending_coins', '>', 0)->sum('pending_coins');
        $availableGems = (int) CreatorWallet::where('available_coins', '>', 0)->sum('available_coins');
        $debtGems = (int) abs((int) CreatorWallet::where('available_coins', '<', 0)->sum('available_coins'));
        $carryMicro = (int) CreatorWallet::where('earnings_carry_micro', '>', 0)->sum('earnings_carry_micro');
        $fundPendingUsd = $this->undistributedFundUsd();
        $walletUsd = round(($pendingGems + $availableGems) * $coinToUsd + $carryMicro / 1_000_000, 2);
        $inFlight = Payout::whereIn('status', ['requested', 'processing']);
        $inFlightLocal = round((float) (clone $inFlight)->sum('amount_local'), 2);
        $inFlightUsd = round((float) (clone $inFlight)->sum('amount_usd') - (float) (clone $inFlight)->sum('fee_usd'), 2);

        $owedLocal = $settlement['rate']
            ? round(($walletUsd + $fundPendingUsd) * $settlement['rate'] + $inFlightLocal, 2)
            : null;
        $packages = RevenueMath::packageRows();
        $floor = RevenueMath::netUsdPerCoinWithSource();

        $balance = Cache::remember('admin:treasury:stripe-balance', 60, fn () => $this->stripe->platformBalance() ?? ['error' => true]);
        $stripeOk = ! isset($balance['error']);
        $availableLocal = $stripeOk ? round(((int) ($balance['available'][$currency] ?? 0)) / 100, 2) : null;
        $pendingLocal = $stripeOk ? round(((int) ($balance['pending'][$currency] ?? 0)) / 100, 2) : null;
        $inStripe = $stripeOk ? round($availableLocal + $pendingLocal, 2) : null;

        $covered = $inStripe !== null && $owedLocal !== null ? $inStripe >= $owedLocal : null;

        return response()->json([
            'currency' => $currency,
            'exchange_rate' => $settlement['rate'],
            'creators' => [
                'pending_gems' => $pendingGems,
                'available_gems' => $availableGems,
                'debt_gems' => $debtGems,
                'fund_pending_usd' => round($fundPendingUsd, 2),
                'wallet_usd' => $walletUsd,
                'in_flight_usd' => $inFlightUsd,
                'in_flight_local' => $inFlightLocal,
                'owed_local' => $owedLocal,
                'waiting_payouts' => Payout::where('status', 'processing')
                    ->where('failure_reason', 'like', '%'.PayoutService::WAITING_FUNDS_PREFIX.'%')
                    ->count(),
            ],
            'stripe' => [
                'ok' => $stripeOk,
                'available_local' => $availableLocal,
                'pending_local' => $pendingLocal,
                'total_local' => $inStripe,
            ],
            'covered' => $covered,
            'shortfall_local' => $covered === false ? round($owedLocal - $inStripe, 2) : 0.0,
            'free_local' => $covered === true ? round($inStripe - $owedLocal, 2) : 0.0,
            'recommended_min_balance_local' => $owedLocal !== null ? (float) (ceil($owedLocal * 1.1 / 100) * 100) : null,
            'net_usd_per_coin' => round($floor['value'], 8),
            'floor_source' => $floor['source'],
            'packages' => $packages,
        ]);
    }

    private function undistributedFundUsd(): float
    {
        $fundPct = min(90.0, max(0.0, (float) PlatformSettings::get('fund.subscription_pct')));
        $months = [now()->format('Y-m'), now()->subMonthNoOverflow()->format('Y-m')];
        $credited = CreatorFundDistribution::whereIn('month', $months)
            ->where('status', 'credited')
            ->pluck('month')
            ->all();

        $total = 0.0;
        foreach (array_diff($months, $credited) as $month) {
            $from = "{$month}-01 00:00:00";
            $to = date('Y-m-t 23:59:59', strtotime($from));
            RevenueEvent::whereIn('category', ['subscription_premium', 'subscription_plus'])
                ->whereBetween('created_at', [$from, $to])
                ->where('gross_usd', '>', 0)
                ->pluck('gross_usd')
                ->each(function ($gross) use (&$total, $fundPct) {
                    $total += RevenueMath::netUsd((float) $gross, true) * $fundPct / 100;
                });
        }

        return $total;
    }

    /** GET /admin/payouts?status= */
    public function payoutsIndex(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:requested,processing,paid,failed,rejected'],
        ]);
        $q = Payout::with('creator:id,name,username,email')
            ->when($data['status'] ?? null, fn ($qq, $s) => $qq->where('status', $s))
            ->latest();

        return response()->json($q->paginate(30));
    }

    /** PATCH /admin/payouts/{payout} { action: retry|reject } */
    public function payoutAction(Request $request, Payout $payout): JsonResponse
    {
        $data = $request->validate(['action' => 'required|in:retry,reject']);

        if ($data['action'] === 'retry') {
            if (! config('services.stripe.live_transactions_enabled', false)) {
                return response()->json([
                    'code' => 'financial_operations_disabled',
                    'message' => 'Los retiros están temporalmente desactivados.',
                ], 503);
            }

            $claimed = $this->payouts->claimForProcessing($payout);

            $payout = $claimed
                ? $this->stripe->processPayout($claimed)
                : $payout->fresh();
        }

        if ($data['action'] === 'reject') {
            $payout = $this->payouts->reject($payout);
        }

        return response()->json(['data' => $payout->fresh()]);
    }

    /** POST /admin/creator-fund/run { month?: YYYY-MM } */
    public function runCreatorFund(Request $request): JsonResponse
    {
        if (! config('services.stripe.live_transactions_enabled', false)) {
            return response()->json([
                'code' => 'financial_operations_disabled',
                'message' => 'La liquidación a creadores está temporalmente desactivada.',
            ], 503);
        }

        $data = $request->validate([
            'month' => ['sometimes', 'date_format:Y-m'],
        ]);
        $month = $data['month'] ?? now()->subMonthNoOverflow()->format('Y-m');

        \Illuminate\Support\Facades\Artisan::call('charbook:creator-fund', ['month' => $month]);

        return response()->json([
            'output' => trim(\Illuminate\Support\Facades\Artisan::output()),
        ]);
    }
}
