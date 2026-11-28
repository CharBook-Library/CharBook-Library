<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdReward;
use App\Models\Book;
use App\Models\CoinPackage;
use App\Models\CoinTransaction;
use App\Models\Unlock;
use App\Models\Wallet;
use App\Services\AdRewardService;
use App\Services\BookAccessPolicy;
use App\Services\PlatformSettings;
use App\Services\ReadingEventService;
use App\Services\Summaries\AiSummaries;
use App\Services\UnlockService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Endpoints del lector: billetera, paywall, desbloqueos, recompensas, lectura.
 * Todo se valida server-side; el cliente solo expresa intenciones.
 */
class MonetizationController extends Controller
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly UnlockService $unlocks,
        private readonly ReadingEventService $readingEvents,
        private readonly AdRewardService $adRewards,
        private readonly BookAccessPolicy $access,
    ) {}

    /** GET /wallet — saldos + plan + límites del día. */
    public function wallet(Request $request): JsonResponse
    {
        $user = $request->user();
        $wallet = Wallet::firstOrCreate(['user_id' => $user->id]);
        $plan = $this->unlocks->activePlan($user);
        $streak = $this->wallets->loginStreak($user->id);

        return response()->json([
            'premium_balance' => (int) $wallet->premium_balance,
            'reward_balance' => (int) $wallet->reward_balance,
            'plan' => $plan,
            'unlock_discount_pct' => $plan ? (int) PlatformSettings::get('subs.premium_unlock_discount_pct') : 0,
            'reward_limits' => [
                'daily_cap' => (int) PlatformSettings::get('rewards.daily_cap'),
                'earned_today' => $this->wallets->rewardEarnedToday($user->id),
                'ad_daily_cap' => (int) PlatformSettings::get('rewards.ad_daily_cap'),
                'ads_today' => AdReward::where('user_id', $user->id)->where('status', 'confirmed')->whereDate('confirmed_at', today())->count(),
                'max_pct_per_unlock' => (int) PlatformSettings::get('rewards.max_pct_per_unlock'),
                'weekly_cap' => (int) PlatformSettings::get('rewards.weekly_cap'),
                'earned_this_week' => $this->wallets->rewardEarnedThisWeek($user->id),
            ],
            'rewards' => [
                'daily_login' => (int) PlatformSettings::get('rewards.login_daily'),
                'daily_claimed' => $streak['claimed_today'],
                'per_ad' => (int) PlatformSettings::get('rewards.per_ad'),
                'book_complete' => (int) PlatformSettings::get('rewards.book_complete'),
                'streak_bonus' => (int) PlatformSettings::get('rewards.streak_7'),
                'streak_length' => WalletService::STREAK_DAYS,
                'streak_days' => $streak['days'],
                'plus_monthly' => (int) PlatformSettings::get('subs.plus_monthly_coins'),
            ],
            'ads' => [
                'available' => $this->adsAvailable(),
                'test_mode' => $this->devAutoconfirmAllowed(),
            ],
        ]);
    }

    /** GET /wallet/transactions */
    public function transactions(Request $request): JsonResponse
    {
        $txs = CoinTransaction::where('user_id', $request->user()->id)
            ->latest()
            ->paginate(30);

        return response()->json($txs);
    }

    /** GET /coin-packages (público) */
    public function packages(): JsonResponse
    {
        return response()->json([
            'data' => CoinPackage::where('is_active', true)->orderBy('sort')->get(),
        ]);
    }

    public function plans(): JsonResponse
    {
        return response()->json([
            'data' => [
                'currency' => 'USD',
                'interval' => 'month',
                'auto_renews' => true,
                'premium' => [
                    'price_usd' => (float) PlatformSettings::get('subs.premium_price_usd'),
                ],
                'premium_plus' => [
                    'price_usd' => (float) PlatformSettings::get('subs.premium_plus_price_usd'),
                    'monthly_reward_coins' => (int) PlatformSettings::get('subs.plus_monthly_coins'),
                ],
                'premium_unlock_discount_pct' => (int) PlatformSettings::get('subs.premium_unlock_discount_pct'),
                'ai_summaries_available' => AiSummaries::operational(),
            ],
        ]);
    }

    /** GET /books/{slug}/access — mapa de paywall por capítulo para el lector web. */
    public function bookAccess(Request $request, Book $book): JsonResponse
    {
        $user = $request->user('sanctum');

        // Puerta de visibilidad: no exponer capítulos, precios ni paywall de una obra
        // oculta/borrador/soft-deleted a un visor general (solo propietario/staff).
        // 404 para no divulgar su existencia.
        $this->access->assertViewable($user, $book);

        $chapters = $book->chapters()->where('is_published', true)->orderBy('number')->get();

        $map = $chapters->map(function ($c) use ($user, $book) {
            $access = $this->unlocks->chapterAccess($user, $book, $c);
            return [
                'chapter_id' => $c->id,
                'number' => $c->number,
                'coin_price' => (int) $c->coin_price,
                'early_access_until' => $c->early_access_until?->toIso8601String(),
            ] + $access;
        });

        return response()->json([
            'data' => $map,
            'monetization' => [
                'free_chapters' => (int) data_get($book->monetization, 'free_chapters', 0),
                'packs' => data_get($book->monetization, 'packs', [3, 5, 10]),
                'pack_discount_pct' => data_get($book->monetization, 'pack_discount_pct', new \stdClass),
                'in_unlimited_catalog' => (bool) $book->in_unlimited_catalog,
            ],
            'work' => $this->workBlock($user, $book),
            'plan' => $this->unlocks->activePlan($user),
        ]);
    }

    /** POST /books/{slug}/purchase { use_reward?, expected_total, idempotency_key } */
    public function purchaseWork(Request $request, Book $book): JsonResponse
    {
        $data = $request->validate([
            'use_reward' => 'sometimes|integer|min:0',
            'expected_total' => 'required|integer|min:0',
            'idempotency_key' => 'required|string|max:80',
        ]);

        abort_unless($book->isPubliclyVisible(), 404);

        $user = $request->user();
        if ($this->unlocks->hasWorkPurchase($user, $book)) {
            return response()->json(['message' => 'Ya compraste esta obra.', 'work' => $this->workBlock($user, $book)]);
        }

        $result = $this->unlocks->purchaseWork(
            $user,
            $book,
            (int) ($data['use_reward'] ?? 0),
            $data['idempotency_key'],
            (int) $data['expected_total'],
        );

        return response()->json($result + ['work' => $this->workBlock($user, $book)], 201);
    }

    private function workBlock($user, Book $book): array
    {
        $access = $this->unlocks->workAccess($user, $book);

        return [
            'is_paid' => $book->isPaidWork(),
            'price' => $access['price'],
            'access' => $access['access'],
            'reason' => $access['reason'],
            'purchased' => $access['purchased'],
            'pricing' => $this->unlocks->workPurchasePrice($user, $book),
            'max_reward_pct' => (int) PlatformSettings::get('rewards.max_pct_per_unlock'),
        ];
    }

    /** POST /chapters/{chapter}/unlock { use_reward?, idempotency_key } */
    public function unlockChapter(Request $request, \App\Models\Chapter $chapter): JsonResponse
    {
        $data = $request->validate([
            'use_reward' => 'sometimes|integer|min:0',
            'expected_total' => 'sometimes|integer|min:0',
            'idempotency_key' => 'required|string|max:80',
        ]);

        $book = $chapter->book;
        $access = $this->unlocks->chapterAccess($request->user(), $book, $chapter);
        if ($access['access']) {
            return response()->json(['message' => 'Ya tienes acceso a este capítulo.', 'access' => $access]);
        }

        $result = $this->unlocks->unlock(
            $request->user(),
            $book,
            collect([$chapter]),
            'single',
            null,
            (int) ($data['use_reward'] ?? 0),
            $data['idempotency_key'],
            isset($data['expected_total']) ? (int) $data['expected_total'] : null,
        );

        return response()->json($result, 201);
    }

    /**
     * POST /chapters/{chapter}/wait-unlock — reserva el capítulo para que se
     * desbloquee gratis tras el tiempo de espera. Solo capítulos de pago
     * normales (no acceso anticipado) y solo lectores sin plan.
     */
    public function startWaitUnlock(Request $request, \App\Models\Chapter $chapter): JsonResponse
    {
        $user = $request->user();
        $book = $chapter->book;

        $access = $this->unlocks->chapterAccess($user, $book, $chapter);
        if ($access['access']) {
            return response()->json(['message' => 'Ya tienes acceso a este capítulo.', 'access' => $access]);
        }
        if (! ($access['wait_available'] ?? false)) {
            throw ValidationException::withMessages([
                'wait' => ['La espera gratuita no está disponible para este capítulo.'],
            ]);
        }

        $wait = $this->unlocks->startWait($user, $book, $chapter);

        return response()->json([
            'unlocks_at' => $wait->unlocks_at->toIso8601String(),
            'wait_hours' => $this->unlocks->waitConfig($book)['hours'],
        ], 201);
    }

    /** POST /books/{slug}/unlock-pack { size, from_chapter?, use_reward?, idempotency_key } */
    public function unlockPack(Request $request, Book $book): JsonResponse
    {
        $data = $request->validate([
            'size' => 'required|integer|min:2|max:50',
            'from_chapter' => 'sometimes|integer|min:1',
            'use_reward' => 'sometimes|integer|min:0',
            'expected_total' => 'sometimes|integer|min:0',
            'idempotency_key' => 'required|string|max:80',
        ]);

        $allowedPacks = data_get($book->monetization, 'packs', [3, 5, 10]);
        if (! in_array($data['size'], $allowedPacks)) {
            throw ValidationException::withMessages(['size' => ['Ese pack no está disponible para esta obra.']]);
        }

        $user = $request->user();

        // Próximos N capítulos BLOQUEADOS desde from_chapter (o desde el principio)
        $chapters = $book->chapters()
            ->where('is_published', true)
            ->when(isset($data['from_chapter']), fn ($q) => $q->where('number', '>=', $data['from_chapter']))
            ->orderBy('number')
            ->get()
            ->filter(fn ($c) => ! $this->unlocks->chapterAccess($user, $book, $c)['access'])
            ->take($data['size'])
            ->values();

        if ($chapters->isEmpty()) {
            throw ValidationException::withMessages(['size' => ['No hay capítulos bloqueados por delante.']]);
        }

        $result = $this->unlocks->unlock(
            $user,
            $book,
            $chapters,
            'pack',
            $data['size'],
            (int) ($data['use_reward'] ?? 0),
            $data['idempotency_key'],
            isset($data['expected_total']) ? (int) $data['expected_total'] : null,
        );

        return response()->json($result, 201);
    }

    /** GET /me/unlocks — historial permanente. */
    public function myUnlocks(Request $request): JsonResponse
    {
        $unlocks = Unlock::where('user_id', $request->user()->id)
            ->with(['book:id,title,slug', 'chapter:id,number,title'])
            ->latest()
            ->paginate(30);

        return response()->json($unlocks);
    }

    /** POST /rewards/daily-login — 1 vez al día, bajo caps. */
    public function dailyLogin(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($this->wallets->dailyLoginClaimedToday($user->id)) {
            return response()->json([
                'granted' => 0,
                'streak_bonus' => 0,
                'already_claimed' => true,
                'streak_days' => $this->wallets->loginStreak($user->id)['days'],
            ]);
        }

        $granted = $this->wallets->creditRewardCapped(
            $user->id,
            (int) PlatformSettings::get('rewards.login_daily'),
            'daily_login',
            $this->wallets->dailyLoginKey($user->id),
        );
        if ($granted === 0) {
            $this->wallets->move($user->id, 'reward', 0, 'daily_login', $this->wallets->dailyLoginKey($user->id));
        }

        $streak = $this->wallets->loginStreak($user->id);
        $bonusAmount = (int) PlatformSettings::get('rewards.streak_7');
        $streakBonus = 0;
        if ($granted > 0 && $bonusAmount > 0 && $streak['days'] >= WalletService::STREAK_DAYS && ! $streak['completed_today']) {
            $streakBonus = $this->wallets->creditRewardCapped(
                $user->id,
                $bonusAmount,
                'streak',
                'streak_7:'.$user->id.':'.today()->toDateString(),
            );
        }

        return response()->json([
            'granted' => $granted,
            'streak_bonus' => $streakBonus,
            'already_claimed' => false,
            'streak_days' => $streak['days'],
        ]);
    }

    /** POST /reading-events { book_id, chapter_id?, milestone, seconds, scroll_pct } */
    public function readingEvent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'book_id' => 'required|integer|exists:books,id',
            'chapter_id' => 'nullable|integer|exists:chapters,id',
            'milestone' => 'required|string|in:' . implode(',', ReadingEventService::MILESTONES),
            'seconds' => 'required|integer|min:0|max:36000',
            'scroll_pct' => 'required|integer|min:0|max:100',
        ]);

        $event = $this->readingEvents->record(
            $request->user(),
            $data['book_id'],
            $data['chapter_id'] ?? null,
            $data['milestone'],
            $data['seconds'],
            $data['scroll_pct'],
        );

        return response()->json(['data' => ['milestone' => $event->milestone, 'is_valid' => $event->is_valid]]);
    }

    /** POST /ads/session { placement } — crea sesión de anuncio recompensado. */
    public function adSession(Request $request): JsonResponse
    {
        $data = $request->validate([
            'placement' => 'required|string|in:' . implode(',', AdRewardService::PLACEMENTS),
        ]);

        if (! $this->adsAvailable()) {
            throw ValidationException::withMessages([
                'ads' => ['Los anuncios con recompensa todavía no están disponibles.'],
            ]);
        }

        $session = $this->adRewards->createSession($request->user(), $data['placement']);

        // Modo dev: confirmar sin SSV real del proveedor. SOLO en local/testing:
        // el gate de entorno va en CÓDIGO, no solo en el setting, para que un
        // `ads.dev_autoconfirm=true` dejado por error en producción NUNCA acredite
        // monedas sin anuncio (mismo criterio fail-closed que el webhook de Stripe).
        if ($this->devAutoconfirmAllowed()) {
            $result = $this->adRewards->confirm($session->nonce, ['dev' => true], trusted: true);
            return response()->json(['nonce' => $session->nonce, 'dev_confirmed' => true] + $result, 201);
        }

        return response()->json(['nonce' => $session->nonce, 'coins' => $session->coins], 201);
    }

    /**
     * GET /ads/ssv-callback — callback servidor-a-servidor del proveedor (AdMob SSV).
     *
     * Este endpoint es PÚBLICO y el `nonce` se le entregó antes al cliente, así que
     * NO se puede confiar en él por sí solo: se acredita SOLO si el AdSsvVerifier
     * valida la firma criptográfica del proveedor. Mientras no haya un verificador
     * real enlazado (hoy: NullAdSsvVerifier), producción rechaza el callback
     * (fail-closed) y solo local/testing permite el bypass de desarrollo. Sin
     * esto, cualquiera cobraría recompensas sin ver el anuncio.
     */
    public function adSsvCallback(Request $request, \App\Contracts\AdSsvVerifier $ssv): JsonResponse
    {
        $nonce = (string) $request->query('custom_data', $request->query('nonce', ''));
        if (! $nonce) {
            return response()->json(['ok' => false], 400);
        }

        $verified = $ssv->verify($request->query());

        // Bypass de desarrollo: solo cuando NO hay verificador real, en local/testing
        // y con el setting activo. En producción esto es siempre false.
        $devBypass = ! $verified && $this->devAutoconfirmAllowed();

        if (! $verified && ! $devBypass) {
            \Illuminate\Support\Facades\Log::channel('security')->warning(
                '[ads] Callback SSV sin firma verificada — rechazado (fail-closed).',
                ['provider' => $ssv->provider(), 'ip' => $request->ip()],
            );
            return response()->json(['ok' => false], 403);
        }

        try {
            $result = $this->adRewards->confirm($nonce, $request->query(), trusted: true);
            return response()->json(['ok' => true] + $result);
        } catch (ValidationException) {
            return response()->json(['ok' => false], 422);
        }
    }

    /**
     * ¿Se permite el autoconfirm de anuncios sin SSV real? SOLO en local/testing
     * y con el setting `ads.dev_autoconfirm` activo. En producción SIEMPRE false,
     * pase lo que pase con el setting (fail-closed por entorno).
     */
    private function devAutoconfirmAllowed(): bool
    {
        return app()->environment(['local', 'testing'])
            && (bool) PlatformSettings::get('ads.dev_autoconfirm');
    }

    private function adsAvailable(): bool
    {
        return (bool) PlatformSettings::get('ads.enabled')
            && ($this->devAutoconfirmAllowed() || app(\App\Contracts\AdSsvVerifier::class)->operational());
    }
}
