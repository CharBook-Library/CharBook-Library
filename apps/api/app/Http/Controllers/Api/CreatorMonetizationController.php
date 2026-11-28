<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\CreatorCoinTransaction;
use App\Models\CreatorEarning;
use App\Models\CreatorWallet;
use App\Models\Payout;
use App\Services\CreatorLedgerService;
use App\Services\IdentityVerificationService;
use App\Services\PayoutService;
use App\Services\PlatformSettings;
use App\Services\RevenueMath;
use App\Services\StripeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Panel financiero del creador: saldos, ganancias, Stripe Connect, retiros
 * y configuración del paywall de sus obras.
 */
class CreatorMonetizationController extends Controller
{
    public function __construct(
        private readonly StripeService $stripe,
        private readonly CreatorLedgerService $ledger,
        private readonly PayoutService $payouts,
        private readonly IdentityVerificationService $identity,
    ) {}

    /** GET /me/creator/wallet */
    public function wallet(Request $request): JsonResponse
    {
        $user = $request->user();
        $wallet = CreatorWallet::firstOrCreate(['user_id' => $user->id]);
        $coinToUsd = (float) PlatformSettings::get('creator.coin_to_usd');
        $usdPerCoin = (float) PlatformSettings::get('coins.premium_usd_per_coin');
        $netPerCoin = RevenueMath::netUsdPerCoin();
        $sharePct = PlatformSettings::creatorSharePct($user->creator_level);
        $minUsd = (float) PlatformSettings::get('payouts.min_usd');
        $settlement = $this->payouts->settlement();
        $pendingUsd = round($wallet->pending_coins * $coinToUsd, 2);
        $availableUsd = round($wallet->available_coins * $coinToUsd, 2);

        return response()->json([
            'pending_coins' => (int) $wallet->pending_coins,
            'available_coins' => (int) $wallet->available_coins,
            'lifetime_coins' => (int) $wallet->lifetime_coins,
            'pending_usd' => $pendingUsd,
            'available_usd' => $availableUsd,
            'payouts_enabled' => (bool) $wallet->payouts_enabled,
            'auto_payouts' => (bool) $wallet->auto_payouts,
            'coin_to_usd' => $coinToUsd,
            'identity' => $this->identity->status($user),
            'gems' => [
                'usd_per_gem' => $coinToUsd,
                'min_payout_gems' => (int) ceil(round($minUsd / max($coinToUsd, 0.000001), 6)),
                'subscription_fund_pct' => (float) PlatformSettings::get('fund.subscription_pct'),
                'fund_hold_days' => max(7, (int) PlatformSettings::get('fund.hold_days')),
            ],
            'payout_rules' => [
                'min_usd' => $minUsd,
                'fee_pct' => (float) PlatformSettings::get('payouts.fee_pct'),
                'max_per_week' => (int) PlatformSettings::get('payouts.max_per_week'),
                'hold_days' => (int) PlatformSettings::get('payouts.hold_days'),
                'auto_enabled' => (bool) config('services.stripe.live_transactions_enabled', false)
                    && (bool) PlatformSettings::get('payouts.auto_enabled'),
                'auto_day' => (int) PlatformSettings::get('payouts.auto_day'),
                'country' => (string) PlatformSettings::get('payouts.connect_country'),
            ],
            'settlement' => [
                'currency' => $settlement['currency'],
                'exchange_rate' => $settlement['rate'],
                'configured' => $settlement['configured'],
                'pending_local' => $this->payouts->toLocal($pendingUsd, $settlement),
                'available_local' => $this->payouts->toLocal($availableUsd, $settlement),
            ],
            'revenue_share_pct' => $sharePct,
            'platform_fee_pct' => 100 - $sharePct,

            // ===== Lenguaje humano para el panel (sin porcentajes) =====
            'creator_level' => $user->creator_level, // none|basic|verified|featured
            'creator_level_label' => match ($user->creator_level) {
                'featured' => 'Creador Destacado',
                'verified' => 'Creador Verificado',
                'basic' => 'Creador Básico',
                default => 'Creador',
            },
            'earnings_examples' => collect([10, 20, 30])->map(function ($coins) use ($netPerCoin, $sharePct, $coinToUsd, $settlement) {
                $usd = round($coins * $netPerCoin * $sharePct / 100, 4);

                return [
                    'reader_spends' => $coins,
                    'you_earn' => (int) floor(round($usd / $coinToUsd, 6)),
                    'you_earn_usd' => $usd,
                    'you_earn_local' => $settlement['rate'] ? round($usd * $settlement['rate'], 2) : null,
                ];
            })->values(),
            'pricing_rules' => [
                'chapter_max_price' => (int) PlatformSettings::get('pricing.chapter_max_price', 50),
                'recommended_min' => (int) PlatformSettings::get('pricing.chapter_recommended_min', 10),
                'recommended_max' => (int) PlatformSettings::get('pricing.chapter_recommended_max', 30),
                'work_min_price' => (int) PlatformSettings::get('pricing.work_min_price'),
                'work_max_price' => (int) PlatformSettings::get('pricing.work_max_price'),
                'work_recommended_min' => (int) PlatformSettings::get('pricing.work_recommended_min'),
                'work_recommended_max' => (int) PlatformSettings::get('pricing.work_recommended_max'),
                'usd_per_coin' => $usdPerCoin,
                'net_usd_per_coin' => round($netPerCoin, 8),
                'usd_per_gem' => $coinToUsd,
                'wait_hours_options' => [24, 48, 72],
                'wait_default_enabled' => (bool) PlatformSettings::get('unlocks.wait_enabled'),
                'wait_default_hours' => (int) PlatformSettings::get('unlocks.wait_hours'),
            ],
        ]);
    }

    /** GET /me/creator/earnings?days=30 — agregado diario para gráficas. */
    public function earnings(Request $request): JsonResponse
    {
        $days = min(365, (int) $request->query('days', 30));

        $rows = CreatorEarning::where('creator_id', $request->user()->id)
            ->where('day', '>=', today()->subDays($days))
            ->orderBy('day')
            ->get(['day', 'source', 'coins', 'usd_value']);

        return response()->json([
            'data' => $rows,
            'totals' => [
                'coins' => (int) $rows->sum('coins'),
                'usd' => round((float) $rows->sum('usd_value'), 2),
            ],
        ]);
    }

    /** GET /me/creator/transactions — ledger completo. */
    public function transactions(Request $request): JsonResponse
    {
        $page = CreatorCoinTransaction::where('creator_id', $request->user()->id)
            ->latest('id')
            ->paginate(30, ['id', 'amount', 'status', 'source', 'available_at', 'created_at', 'meta']);

        $books = Book::whereIn('id', collect($page->items())->map(fn ($tx) => (int) data_get($tx->meta, 'book_id'))->filter()->unique()->values())
            ->get(['id', 'title', 'slug'])
            ->keyBy('id');

        return response()->json($page->through(function (CreatorCoinTransaction $tx) use ($books) {
            $book = $books->get((int) data_get($tx->meta, 'book_id'));

            return [
                'id' => $tx->id,
                'amount' => (int) $tx->amount,
                'status' => $tx->status,
                'source' => $tx->source,
                'available_at' => $tx->available_at?->toIso8601String(),
                'created_at' => $tx->created_at?->toIso8601String(),
                'book' => $book ? ['title' => $book->title, 'slug' => $book->slug] : null,
                'month' => data_get($tx->meta, 'month'),
            ];
        }));
    }

    /** POST /me/creator/connect — link de onboarding KYC de Stripe Connect Express. */
    public function connect(Request $request): JsonResponse
    {
        if (! config('services.stripe.live_transactions_enabled', false)) {
            return response()->json([
                'code' => 'financial_operations_disabled',
                'message' => 'La configuración de pagos para creadores aún no está disponible.',
            ], 503);
        }

        $front = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');
        $url = $this->stripe->connectOnboardingLink(
            $request->user(),
            $front . '/studio/monetizacion?connect=done',
            $front . '/studio/monetizacion?connect=retry',
        );

        return response()->json(['url' => $url]);
    }

    /** GET /me/creator/connect/status */
    public function connectStatus(Request $request): JsonResponse
    {
        return response()->json($this->stripe->connectStatus($request->user()));
    }

    /** POST /me/creator/payouts — solicitar retiro (reglas configurables). */
    public function requestPayout(Request $request): JsonResponse
    {
        if (! config('services.stripe.live_transactions_enabled', false)) {
            return response()->json([
                'code' => 'financial_operations_disabled',
                'message' => 'Los retiros están temporalmente desactivados.',
            ], 503);
        }

        $payout = $this->payouts->request($request->user(), 'manual');
        $claimed = $this->payouts->claimForProcessing($payout);

        if ($claimed) {
            $payout = $this->stripe->processPayout($claimed);
        }

        $payout = $payout->fresh() ?? $payout;

        return response()->json(['data' => $payout->only([
            'id', 'amount_usd', 'fee_usd', 'currency', 'exchange_rate', 'amount_local', 'status', 'trigger', 'processed_at', 'created_at',
        ])], 201);
    }

    /** PATCH /me/creator/payout-settings { auto_payouts } */
    public function updatePayoutSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'auto_payouts' => 'required|boolean',
        ]);

        $wallet = CreatorWallet::firstOrCreate(['user_id' => $request->user()->id]);
        $wallet->forceFill(['auto_payouts' => (bool) $data['auto_payouts']])->save();

        return response()->json(['auto_payouts' => (bool) $wallet->auto_payouts]);
    }

    /** GET /me/creator/payouts */
    public function payouts(Request $request): JsonResponse
    {
        return response()->json(
            Payout::where('creator_id', $request->user()->id)
                ->latest()
                ->paginate(20, ['id', 'amount_usd', 'fee_usd', 'currency', 'exchange_rate', 'amount_local', 'status', 'trigger', 'processed_at', 'created_at'])
        );
    }

    /**
     * PATCH /me/works/{work}/monetization
     * { free_chapters, packs[], pack_discount_pct{}, chapters: [{id, coin_price, early_access_until}] }
     *
     * Reglas de economía sostenible (UX 2026-06-12):
     *  - Packs FIJOS: solo 3 (pequeño), 5 (mediano), 10 (grande). El creador
     *    los activa/desactiva y fija el descuento; nada de tamaños arbitrarios.
     *  - Precio por capítulo acotado por settings (`pricing.chapter_max_price`,
     *    default 50) para evitar capítulos de 100/500 coins que rompen la economía.
     *  - `in_unlimited_catalog` NO lo decide el creador: lo cura la plataforma
     *    (admin). Si llega en el payload, se ignora (compat sin romper clientes).
     */
    public function updateWorkMonetization(Request $request, Book $work): JsonResponse
    {
        abort_unless($work->creator_id === $request->user()->id, 403, 'No es tu obra.');

        $maxPrice = (int) PlatformSettings::get('pricing.chapter_max_price', 50);
        $workMin = (int) PlatformSettings::get('pricing.work_min_price');
        $workMax = (int) PlatformSettings::get('pricing.work_max_price');

        $data = $request->validate([
            'free_chapters' => 'sometimes|integer|min:0|max:1000',
            'packs' => 'sometimes|array|max:3',
            'packs.*' => 'integer|in:3,5,10',
            'pack_discount_pct' => 'sometimes|array',
            'pack_discount_pct.*' => 'integer|min:0|max:90',
            'chapters' => 'sometimes|array',
            'chapters.*.id' => 'required|integer',
            'chapters.*.coin_price' => "required|integer|min:0|max:{$maxPrice}",
            'chapters.*.early_access_until' => 'nullable|date',
            'work_coin_price' => 'sometimes|integer|min:0|max:'.$workMax,
            'wait_unlock_enabled' => 'sometimes|boolean',
            'wait_unlock_hours' => 'sometimes|integer|in:24,48,72',
        ], [
            'packs.*.in' => 'Los packs disponibles son fijos: 3, 5 o 10 capítulos.',
            'chapters.*.coin_price.max' => "El precio máximo por capítulo es {$maxPrice} CharCoins.",
            'work_coin_price.max' => "El precio máximo de una obra completa es {$workMax} CharCoins.",
        ]);

        if (array_key_exists('work_coin_price', $data)) {
            if ($work->work_format !== 'libro_completo') {
                throw ValidationException::withMessages([
                    'work_coin_price' => ['El precio de obra completa solo aplica a libros completos; las series y los cómics se cobran por capítulo.'],
                ]);
            }
            if ($data['work_coin_price'] > 0 && $data['work_coin_price'] < $workMin) {
                throw ValidationException::withMessages([
                    'work_coin_price' => ["El precio mínimo de una obra completa es {$workMin} CharCoins."],
                ]);
            }
        }

        if ($work->work_format === 'libro_completo' && ! empty($data['chapters'])) {
            foreach ($data['chapters'] as $chapter) {
                if ((int) $chapter['coin_price'] > 0) {
                    throw ValidationException::withMessages([
                        'chapters' => ['Los libros completos se venden con un solo precio; los capítulos no llevan precio propio.'],
                    ]);
                }
            }
        }

        $monetization = (array) ($work->monetization ?? []);
        foreach (['free_chapters', 'packs', 'pack_discount_pct', 'wait_unlock_enabled', 'wait_unlock_hours'] as $key) {
            if (array_key_exists($key, $data)) {
                $monetization[$key] = $data[$key];
            }
        }

        // in_unlimited_catalog se conserva tal cual: solo admin/curaduría lo cambia.
        $work->forceFill(array_filter([
            'monetization' => $monetization,
            'work_coin_price' => array_key_exists('work_coin_price', $data) ? (int) $data['work_coin_price'] : null,
        ], fn ($value) => $value !== null))->save();

        if (! empty($data['chapters'])) {
            foreach ($data['chapters'] as $ch) {
                $work->chapters()->where('id', $ch['id'])->update([
                    'coin_price' => $ch['coin_price'],
                    'early_access_until' => $ch['early_access_until'] ?? null,
                ]);
            }
        }

        return response()->json([
            'message' => 'Monetización actualizada.',
            'monetization' => $monetization,
            'work_coin_price' => (int) $work->work_coin_price,
        ]);
    }
}
