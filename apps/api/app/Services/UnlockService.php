<?php

namespace App\Services;

use App\Models\Book;
use App\Models\BookPurchase;
use App\Models\Chapter;
use App\Models\ChapterWaitUnlock;
use App\Models\ManualEntitlement;
use App\Models\RevenueEvent;
use App\Models\Subscription;
use App\Models\SubscriptionRead;
use App\Models\Unlock;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Paywall + desbloqueos.
 *
 * - El acceso se decide SIEMPRE server-side (free / suscripción / unlock previo).
 * - Un capítulo desbloqueado lo es para siempre (unique user+chapter).
 * - Packs ("próximos N") con descuento configurable por creador.
 * - Cada gasto de monedas Premium genera reparto al creador (Creator Coins
 *   pendientes con retención) + revenue_event de comisión para plataforma.
 * - Las monedas Reward NUNCA pagan acceso anticipado ni generan Creator Coins.
 */
class UnlockService
{
    /** Cachés por-request: evitan repetir queries al mapear todo un libro. */
    private array $gateCache = [];
    private array $unlockedCache = [];
    private array $waitCache = [];
    private array $purchaseCache = [];

    public function __construct(
        private readonly WalletService $wallets,
        private readonly CreatorLedgerService $creatorLedger,
    ) {}

    /**
     * Plan activo del usuario: premium_plus | premium | null.
     *
     * Fuentes de verdad: las filas `subscriptions` (plan pagado, paidPlan) y los
     * regalos vigentes de `manual_entitlements` (giftedPlan). Un regalo concede
     * acceso solo con plan reconocido, sin revocar y con starts_at <= ahora < ends_at.
     * Una suscripción concede acceso ÚNICAMENTE cuando se cumplen TODAS estas
     * condiciones (fail-closed):
     *   1. `plan` es exactamente `premium` o `premium_plus`;
     *   2. `status` canónico es `active` (Stripe normaliza active/trialing →
     *      'active'; past_due, canceled y cualquier otro NO conceden);
     *   3. `current_period_end` NO es NULL; y
     *   4. `current_period_end` > ahora (UTC), comparación estricta.
     * Cualquier otra combinación → free/null: fecha NULL, fecha == ahora, fecha
     * pasada, plan desconocido, status desconocido, canceled, past_due o datos
     * incompletos. `current_period_end` NULL NO se interpreta como "sin
     * vencimiento": no existe hoy una señal explícita, auditable y verificable
     * (origen/otorgante/inicio/expiración o lifetime/revocación) que respalde un
     * acceso indefinido, así que se rechaza.
     *
     * Determinismo con múltiples filas: gana el plan de MAYOR rango presente
     * (premium_plus > premium), independiente del orden/latest().
     *
     * `users.subscription_tier` es un caché DERIVADO/presentacional que mantiene
     * StripeService::syncUserTier. NO es autoritativo y NUNCA concede acceso por sí solo:
     * una suscripción vencida, cancelada, con fecha NULL o inexistente no puede
     * "revivir" por un valor stale del campo.
     */
    public function activePlan(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        if (! $user->relationLoaded('activeSubscriptions') && ! $user->relationLoaded('activeManualEntitlements')) {
            return self::highestPlan(
                Subscription::query()
                    ->where('user_id', $user->id)
                    ->canonicalActive()
                    ->select('plan')
                    ->unionAll(
                        ManualEntitlement::query()
                            ->where('user_id', $user->id)
                            ->currentlyActive()
                            ->select('plan')
                    )
                    ->pluck('plan')
            );
        }

        return self::highestPlan(collect([$this->paidPlan($user), $this->giftedPlan($user)]));
    }

    public function paidPlan(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        // Si un listado ya precargó la relación (scopeWithCreatorLevelData), se usa
        // sin volver a consultar: es lo que evita el N+1 de un plan por fila. La
        // relación `activeSubscriptions` lleva el filtro canónico DENTRO, así que
        // reutilizarla no puede relajar la autorización.
        if ($user->relationLoaded('activeSubscriptions')) {
            $plans = $user->activeSubscriptions->pluck('plan');
        } else {
            // WHERE canónico compartido (Subscription::scopeCanonicalActive): la misma
            // definición que usa el upgrade de billing, para que autorización y acción
            // nunca diverjan. Aquí gana el plan de MAYOR rango entre las filas válidas.
            $plans = Subscription::where('user_id', $user->id)
                ->canonicalActive()
                ->pluck('plan');
        }

        return self::highestPlan($plans);
    }

    public function giftedPlan(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        if ($user->relationLoaded('activeManualEntitlements')) {
            $now = now();
            $plans = $user->activeManualEntitlements
                ->filter(fn (ManualEntitlement $gift) => in_array($gift->plan, ManualEntitlement::PLANS, true)
                    && $gift->starts_at !== null
                    && $gift->starts_at->lte($now)
                    && $gift->ends_at !== null
                    && $gift->ends_at->gt($now))
                ->pluck('plan');
        } else {
            $plans = ManualEntitlement::where('user_id', $user->id)
                ->currentlyActive()
                ->pluck('plan');
        }

        return self::highestPlan($plans);
    }

    private static function highestPlan(Collection $plans): ?string
    {
        if ($plans->contains('premium_plus')) {
            return 'premium_plus';
        }
        if ($plans->contains('premium')) {
            return 'premium';
        }

        return null;
    }

    // ================= Acceso al ARCHIVO COMPLETO (fuente canónica) =================

    /**
     * Capítulos PUBLICADOS que AHORA requieren autorización, con el MISMO criterio
     * que individualAccess()/isPaidGate(): un capítulo es "libre" solo si
     * (coin_price=0 O dentro de free_chapters) Y sin ventana early vigente; por tanto
     * está protegido si (coin_price>0 y fuera del tramo gratuito) O tiene early access
     * vigente. Chapter usa SoftDeletes → los borrados quedan excluidos.
     */
    public function protectedChapters(Book $book): Collection
    {
        $freeChapters = (int) data_get($book->monetization, 'free_chapters', 0);

        return $book->chapters()
            ->where('is_published', true)
            ->where(function ($q) use ($freeChapters) {
                $q->where(function ($paid) use ($freeChapters) {
                    $paid->where('coin_price', '>', 0);
                    if ($freeChapters > 0) {
                        $paid->where('number', '>', $freeChapters);
                    }
                })->orWhere('early_access_until', '>', now());
            })
            ->get(['id', 'number', 'coin_price', 'early_access_until']);
    }

    /**
     * ¿El libro tiene capítulos NO publicados? El archivo completo (file_path) es el
     * manuscrito SUBIDO (MyWorksController::uploadFile lo guarda tal cual; NO se
     * regenera desde los capítulos publicados) y por tanto PUEDE contener capítulos
     * aún no publicados / contenido futuro. Chapter usa SoftDeletes → los borrados no
     * cuentan como "no publicados".
     */
    public function hasUnpublishedChapters(Book $book): bool
    {
        return $book->chapters()->where('is_published', false)->exists();
    }

    /**
     * ¿El ARCHIVO COMPLETO es realmente público (sin ninguna barrera económica en
     * este momento)? No basta access_type=free. FAIL-CLOSED: además de no tener
     * capítulos de pago/early protegidos, el libro NO debe tener capítulos no
     * publicados (el archivo podría contener contenido futuro).
     */
    public function isBookFileTrulyPublic(Book $book): bool
    {
        return $book->access_type === 'free'
            && ! $book->in_unlimited_catalog
            && ! $book->isPaidWork()
            && ! $this->hasUnpublishedChapters($book)
            && $this->protectedChapters($book)->isEmpty();
    }

    /**
     * ¿El usuario tiene DERECHO a DESCARGAR el ARCHIVO COMPLETO? Es una política
     * ESPECÍFICA DE DESCARGA COMPLETA, MÁS ESTRICTA que el acceso por capítulo (el
     * archivo es un monolito que puede contener toda la obra). Reglas:
     *   - archivo realmente público → cualquiera;
     *   - FAIL-CLOSED si hay capítulos no publicados → solo propietario/staff (lo
     *     resuelve BookAccessPolicy con el bypass): el archivo podría incluir
     *     contenido futuro, así que ningún usuario con derecho parcial lo recibe;
     *   - Premium Plus SOLO dentro del catálogo ilimitado (política de descarga; NO
     *     idéntica al acceso por capítulo, donde Premium Plus lee más casos —
     *     discrepancia documentada, pendiente de decisión de producto);
     *   - en otro caso: acceso a CADA capítulo protegido (unlock, espera cumplida o
     *     Premium normal fuera de la ventana early).
     */
    public function canAccessFullBookFile(?User $user, Book $book): bool
    {
        if ($this->isBookFileTrulyPublic($book)) {
            return true;
        }

        if (! $user) {
            return false;
        }

        // FAIL-CLOSED: el archivo completo puede contener capítulos no publicados.
        // Solo propietario/staff (bypass en BookAccessPolicy) llegan más allá.
        if ($this->hasUnpublishedChapters($book)) {
            return false;
        }

        $plan = $this->activePlan($user);

        if ($plan === 'premium_plus' && $book->in_unlimited_catalog) {
            return true;
        }

        if ($book->isPaidWork()) {
            return $this->hasWorkPurchase($user, $book) || $plan !== null;
        }

        $protected = $this->protectedChapters($book);

        if ($protected->isEmpty()) {
            // No es realmente público y no hay capítulos protegibles (p. ej. libro
            // premium sin capítulos de pago): sin vía de compra → denegado.
            return false;
        }

        // Consultas FRESCAS (no las cachés por-request de chapterAccess, que pueden
        // quedar stale si la instancia del servicio se reutiliza en Octane/tests).
        // Integridad estricta: filtra por user_id + book_id + el conjunto de capítulos
        // protegidos; pluck()->flip() cuenta chapter_ids DISTINTOS (unlocks duplicados
        // no inflan). El usuario debe tener acceso a TODOS los capítulos protegidos.
        $protectedIds = $protected->pluck('id')->all();

        $unlocked = Unlock::where('user_id', $user->id)
            ->where('book_id', $book->id)
            ->whereIn('chapter_id', $protectedIds)
            ->pluck('chapter_id')
            ->flip();

        $waitUntil = ChapterWaitUnlock::where('user_id', $user->id)
            ->where('book_id', $book->id)
            ->whereIn('chapter_id', $protectedIds)
            ->pluck('unlocks_at', 'chapter_id');

        foreach ($protected as $chapter) {
            if ($unlocked->has($chapter->id)) {
                continue;
            }

            $wait = $waitUntil->get($chapter->id);
            if ($wait && now()->gte($wait)) {
                continue;
            }

            // Premium normal: acceso a lo de pago salvo durante la ventana early.
            $early = $chapter->early_access_until && now()->lt($chapter->early_access_until);
            if ($plan === 'premium' && ! $early) {
                continue;
            }

            return false; // capítulo protegido sin acceso → sin derecho al archivo
        }

        return true;
    }

    /**
     * Estado de acceso de un capítulo (lectura SECUENCIAL).
     *
     * Reglas:
     * - El acceso explícito (suscripción / desbloqueo pagado / espera cumplida)
     *   siempre se respeta.
     * - Si hay un capítulo de pago ANTERIOR sin desbloquear (la "puerta"), este
     *   capítulo queda bloqueado aunque sea gratis: hay que pagar la puerta primero.
     *   Al pagarla, los gratis siguientes se abren solos hasta la próxima puerta.
     *
     * reason: free | unlocked | subscription | wait | paywall | early_access | locked_sequential
     */
    public function chapterAccess(?User $user, Book $book, Chapter $chapter): array
    {
        $ind = $this->individualAccess($user, $book, $chapter);

        // El acceso explícito (suscripción, pago, espera cumplida) manda siempre.
        if ($ind['access'] && $ind['reason'] !== 'free') {
            return $ind;
        }

        // Puerta de pago anterior sin desbloquear → bloquea todo lo que venga después.
        $gate = $this->firstLockedGate($user, $book);
        if ($gate && $chapter->number > $gate->number) {
            return [
                'access' => false,
                'reason' => 'locked_sequential',
                'price' => (int) $chapter->coin_price,
                'early_access' => $ind['early_access'] ?? false,
                'wait_available' => false,
                'wait_until' => null,
                'gate_number' => $gate->number,
                'gate_chapter_id' => $gate->id,
                'gate_price' => (int) $gate->coin_price,
            ];
        }

        return $ind;
    }

    /**
     * Acceso "individual" de un capítulo, SIN la regla secuencial (sin puerta).
     * Es la base sobre la que chapterAccess aplica el bloqueo en cadena.
     */
    private function individualAccess(?User $user, Book $book, Chapter $chapter): array
    {
        if ($book->isPaidWork()) {
            return $this->paidWorkChapterAccess($user, $book, $chapter);
        }

        $price = (int) $chapter->coin_price;
        $early = $chapter->early_access_until && now()->lt($chapter->early_access_until);
        $plan = $this->activePlan($user);

        // Capítulos gratuitos por configuración del libro (los N primeros)
        $freeChapters = (int) data_get($book->monetization, 'free_chapters', 0);
        $isFreeByPosition = $freeChapters > 0 && $chapter->number <= $freeChapters;

        if (($price === 0 || $isFreeByPosition) && ! $early) {
            return ['access' => true, 'reason' => 'free', 'price' => 0, 'early_access' => false];
        }

        if ($user && $this->unlockedIds($user, $book)->has($chapter->id)) {
            return ['access' => true, 'reason' => 'unlocked', 'price' => $price, 'early_access' => $early];
        }

        // "Esperar para desbloquear": si reservó y ya pasó el tiempo, queda accesible.
        $wait = $user ? $this->waitRows($user, $book)->get($chapter->id) : null;
        if ($wait && now()->gte($wait->unlocks_at)) {
            return ['access' => true, 'reason' => 'wait', 'price' => $price, 'early_access' => $early];
        }

        // Premium Plus: acceso TOTAL, incluido el acceso anticipado.
        if ($plan === 'premium_plus') {
            return ['access' => true, 'reason' => 'subscription', 'price' => $price, 'early_access' => $early];
        }

        // Premium (normal): acceso a TODO lo de pago salvo el acceso anticipado
        // (ese beneficio es exclusivo de Premium Plus). Durante la ventana early,
        // un Premium cae al paywall con reason 'early_access' (igual que un free,
        // pero sin necesidad de monedas: solo esperar a que termine la ventana).
        if ($plan === 'premium' && ! $early) {
            return ['access' => true, 'reason' => 'subscription', 'price' => $price, 'early_access' => false];
        }

        $waitCfg = $this->waitConfig($book);
        $waitAvailable = $waitCfg['enabled'] && ! $early && $price > 0;

        return [
            'access' => false,
            'reason' => $early ? 'early_access' : 'paywall',
            'price' => $price,
            'early_access' => $early,
            'wait_available' => $waitAvailable,
            'wait_hours' => $waitCfg['hours'],
            'wait_until' => $wait?->unlocks_at?->toIso8601String(),
        ];
    }

    /**
     * Primer capítulo "de pago" SIN desbloquear (la puerta). Todo lo posterior
     * queda bloqueado hasta pagarlo. Null si el usuario tiene plan o no hay puertas.
     * Memoizado por request (chapterAccess se llama en bucle al mapear el libro).
     */
    public function firstLockedGate(?User $user, Book $book): ?Chapter
    {
        $key = $this->accessCacheKey($user, $book);
        if (array_key_exists($key, $this->gateCache)) {
            return $this->gateCache[$key];
        }

        // Los suscriptores no tienen puerta (acceso total).
        if ($book->isPaidWork() || $this->activePlan($user) !== null) {
            return $this->gateCache[$key] = null;
        }

        $gate = $book->chapters()
            ->where('is_published', true)
            ->orderBy('number')
            ->get()
            ->first(fn ($c) => $this->isPaidGate($book, $c) && ! $this->hasIndividualUnlock($user, $book, $c));

        return $this->gateCache[$key] = $gate;
    }

    /** ¿Es un capítulo de pago para un lector sin plan? (precio o acceso anticipado). */
    private function isPaidGate(Book $book, Chapter $chapter): bool
    {
        $early = $chapter->early_access_until && now()->lt($chapter->early_access_until);
        $freeChapters = (int) data_get($book->monetization, 'free_chapters', 0);
        $isFreeByPosition = $freeChapters > 0 && $chapter->number <= $freeChapters;

        return $early || ((int) $chapter->coin_price > 0 && ! $isFreeByPosition);
    }

    /** ¿El lector tiene este capítulo desbloqueado (pago previo o espera cumplida)? */
    private function hasIndividualUnlock(?User $user, Book $book, Chapter $chapter): bool
    {
        if (! $user) {
            return false;
        }
        if ($this->unlockedIds($user, $book)->has($chapter->id)) {
            return true;
        }
        $wait = $this->waitRows($user, $book)->get($chapter->id);

        return $wait && now()->gte($wait->unlocks_at);
    }

    private function accessCacheKey(?User $user, Book $book): string
    {
        return ($user?->id ?? 0).':'.$book->id;
    }

    /** chapter_id => true de los capítulos desbloqueados (pagados) del usuario. */
    private function unlockedIds(?User $user, Book $book): Collection
    {
        $key = $this->accessCacheKey($user, $book);

        return $this->unlockedCache[$key] ??= $user
            ? Unlock::where('user_id', $user->id)->where('book_id', $book->id)->pluck('chapter_id')->flip()
            : collect();
    }

    /** chapter_id => ChapterWaitUnlock de las esperas del usuario en el libro. */
    private function waitRows(?User $user, Book $book): Collection
    {
        $key = $this->accessCacheKey($user, $book);

        return $this->waitCache[$key] ??= $user
            ? ChapterWaitUnlock::where('user_id', $user->id)->where('book_id', $book->id)->get()->keyBy('chapter_id')
            : collect();
    }

    /** Invalida las cachés de acceso (tras un desbloqueo dentro del mismo request). */
    public function resetAccessCache(): void
    {
        $this->gateCache = [];
        $this->unlockedCache = [];
        $this->waitCache = [];
        $this->purchaseCache = [];
    }

    public function workAccess(?User $user, Book $book): array
    {
        $price = $book->isPaidWork() ? (int) $book->work_coin_price : 0;

        if ($price === 0) {
            return ['access' => true, 'reason' => 'free', 'price' => 0, 'purchased' => false];
        }

        if ($user && app(BookAccessPolicy::class)->canBypassVisibility($user, $book)) {
            $reason = (int) $book->creator_id === (int) $user->id ? 'owner' : 'staff';

            return ['access' => true, 'reason' => $reason, 'price' => $price, 'purchased' => false];
        }

        $key = $this->accessCacheKey($user, $book);
        $purchased = $this->purchaseCache[$key] ??= $this->hasWorkPurchase($user, $book);

        if ($purchased) {
            return ['access' => true, 'reason' => 'purchased', 'price' => $price, 'purchased' => true];
        }

        if ($this->activePlan($user) !== null) {
            return ['access' => true, 'reason' => 'subscription', 'price' => $price, 'purchased' => false];
        }

        return ['access' => false, 'reason' => 'work_purchase', 'price' => $price, 'purchased' => false];
    }

    public function hasWorkPurchase(?User $user, Book $book): bool
    {
        return $user !== null
            && BookPurchase::where('user_id', $user->id)->where('book_id', $book->id)->exists();
    }

    public function workPurchasePrice(?User $user, Book $book): array
    {
        $price = $book->isPaidWork() ? (int) $book->work_coin_price : 0;
        $discountPct = $price > 0 && $this->activePlan($user)
            ? (int) PlatformSettings::get('subs.premium_unlock_discount_pct')
            : 0;

        return [
            'base' => $price,
            'discount_pct' => $discountPct,
            'total' => max(0, (int) ceil($price * (100 - $discountPct) / 100)),
        ];
    }

    public function purchaseWork(User $user, Book $book, int $useReward, string $idempotencyKey, ?int $expectedTotal = null): array
    {
        if (! $book->isPaidWork()) {
            throw ValidationException::withMessages(['book' => ['Esta obra no está a la venta.']]);
        }
        if ((int) $book->creator_id === (int) $user->id) {
            throw ValidationException::withMessages(['book' => ['No puedes comprar tu propia obra.']]);
        }

        $pricing = $this->workPurchasePrice($user, $book);
        $total = $pricing['total'];
        $maxRewardPct = (int) PlatformSettings::get('rewards.max_pct_per_unlock');
        $rewardToUse = max(0, min($useReward, intdiv($total * $maxRewardPct, 100)));
        $premiumToUse = $total - $rewardToUse;
        $key = $this->operationKey('work', $user, 'book:'.$book->id, $idempotencyKey);

        try {
            $result = DB::transaction(function () use ($user, $book, $pricing, $total, $premiumToUse, $rewardToUse, $key, $expectedTotal) {
                $currentPrice = (int) Book::whereKey($book->id)->sharedLock()->value('work_coin_price');
                if ($currentPrice !== (int) $book->work_coin_price || ($expectedTotal !== null && $expectedTotal !== $total)) {
                    throw ValidationException::withMessages([
                        'expected_total' => ['El precio de esta obra cambió. Revisa el precio nuevo antes de comprar.'],
                    ]);
                }

                if (BookPurchase::where('user_id', $user->id)->where('book_id', $book->id)->exists()) {
                    throw ValidationException::withMessages(['book' => ['Ya compraste esta obra.']]);
                }

                if ($premiumToUse > 0) {
                    $this->wallets->move($user->id, 'premium', -$premiumToUse, 'work_purchase', $key.':p', [
                        'book_id' => $book->id,
                    ]);
                }
                if ($rewardToUse > 0) {
                    $this->wallets->move($user->id, 'reward', -$rewardToUse, 'work_purchase', $key.':r', [
                        'book_id' => $book->id,
                    ]);
                }

                $purchase = BookPurchase::create([
                    'user_id' => $user->id,
                    'book_id' => $book->id,
                    'price_coins' => $total,
                    'coins_premium_spent' => $premiumToUse,
                    'coins_reward_spent' => $rewardToUse,
                ]);

                $split = null;
                if ($premiumToUse > 0 && $book->creator_id) {
                    $split = $this->settleCreatorShare($user, $book, $premiumToUse, $key, 'work_purchase');
                }

                return [
                    'purchase_id' => $purchase->id,
                    'pricing' => $pricing,
                    'paid' => ['premium' => $premiumToUse, 'reward' => $rewardToUse, 'total' => $total],
                    'creator_share' => $split,
                ];
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['book' => ['Ya compraste esta obra.']]);
        }

        $this->resetAccessCache();

        return $result;
    }

    private function paidWorkChapterAccess(?User $user, Book $book, Chapter $chapter): array
    {
        $price = (int) $book->work_coin_price;
        $preview = (int) data_get($book->monetization, 'free_chapters', 0);

        if ($preview > 0 && $chapter->number <= $preview) {
            return ['access' => true, 'reason' => 'free', 'price' => 0, 'early_access' => false];
        }

        $work = $this->workAccess($user, $book);
        if ($work['access']) {
            return ['access' => true, 'reason' => $work['reason'], 'price' => $price, 'early_access' => false];
        }

        return [
            'access' => false,
            'reason' => 'work_purchase',
            'price' => $price,
            'early_access' => false,
            'wait_available' => false,
            'wait_hours' => 0,
            'wait_until' => null,
        ];
    }

    /** Config de "esperar para desbloquear": override por obra → global. */
    public function waitConfig(Book $book): array
    {
        $enabled = data_get($book->monetization, 'wait_unlock_enabled');
        $hours = data_get($book->monetization, 'wait_unlock_hours');

        return [
            'enabled' => $enabled !== null ? (bool) $enabled : (bool) PlatformSettings::get('unlocks.wait_enabled'),
            'hours' => $hours !== null ? max(1, (int) $hours) : (int) PlatformSettings::get('unlocks.wait_hours'),
        ];
    }

    /**
     * Inicia (o devuelve) la espera de un capítulo para el lector. Idempotente:
     * si ya estaba esperando NO reinicia el contador.
     */
    public function startWait(User $user, Book $book, Chapter $chapter): ChapterWaitUnlock
    {
        $cfg = $this->waitConfig($book);

        $wait = ChapterWaitUnlock::firstOrCreate(
            ['user_id' => $user->id, 'chapter_id' => $chapter->id],
            ['book_id' => $book->id, 'unlocks_at' => now()->addHours($cfg['hours'])],
        );

        // La reserva cambió el estado de acceso → invalida cachés por-request.
        $this->resetAccessCache();

        return $wait;
    }

    /** Precio efectivo con descuentos (suscripción premium + pack). */
    public function effectivePrice(User $user, Collection $chapters, ?int $packSize = null, ?Book $book = null): array
    {
        $base = $chapters->sum(fn ($c) => (int) $c->coin_price);

        $packDiscountPct = 0;
        if ($packSize && $book) {
            $packDiscountPct = (int) data_get($book->monetization, "pack_discount_pct.{$packSize}", 0);
        }

        $subDiscountPct = 0;
        if ($this->activePlan($user)) {
            $subDiscountPct = (int) PlatformSettings::get('subs.premium_unlock_discount_pct');
        }

        // Los descuentos no se acumulan multiplicativamente: se aplica el mayor.
        $discountPct = max($packDiscountPct, $subDiscountPct);
        $total = (int) ceil($base * (100 - $discountPct) / 100);

        return ['base' => $base, 'discount_pct' => $discountPct, 'total' => max(0, $total)];
    }

    /**
     * Desbloquea un conjunto de capítulos pagando con monedas.
     * $useReward: cuántas reward intenta usar el cliente (se recorta por
     * el % máximo configurable y nunca en acceso anticipado).
     */
    public function unlock(User $user, Book $book, Collection $chapters, string $source, ?int $packSize, int $useReward, string $idempotencyKey, ?int $expectedTotal = null): array
    {
        if ($chapters->isEmpty()) {
            throw ValidationException::withMessages(['chapters' => ['No hay capítulos para desbloquear.']]);
        }
        if ($book->isPaidWork()) {
            throw ValidationException::withMessages(['chapters' => ['Esta obra se compra completa.']]);
        }

        $hasEarly = $chapters->contains(fn ($c) => $c->early_access_until && now()->lt($c->early_access_until));
        $pricing = $this->effectivePrice($user, $chapters, $packSize, $book);
        $total = $pricing['total'];

        if ($expectedTotal !== null && $expectedTotal !== $total) {
            throw ValidationException::withMessages([
                'expected_total' => ['El precio cambió. Revisa el precio nuevo antes de desbloquear.'],
            ]);
        }

        // Límite de reward por desbloqueo (% configurable) y prohibición en early access
        $maxRewardPct = (int) PlatformSettings::get('rewards.max_pct_per_unlock');
        $maxReward = $hasEarly ? 0 : intdiv($total * $maxRewardPct, 100);
        $rewardToUse = max(0, min($useReward, $maxReward));
        $premiumToUse = $total - $rewardToUse;
        $key = $this->operationKey('unlock', $user, 'chapters:'.$chapters->pluck('id')->sort()->values()->implode(','), $idempotencyKey);

        $result = DB::transaction(function () use ($user, $book, $chapters, $source, $packSize, $total, $premiumToUse, $rewardToUse, $pricing, $key) {
            // Idempotencia a nivel de operación completa
            if (Unlock::where('user_id', $user->id)->whereIn('chapter_id', $chapters->pluck('id'))->exists()) {
                throw ValidationException::withMessages(['chapters' => ['Alguno de estos capítulos ya está desbloqueado.']]);
            }

            // Débitos (cada uno con su clave derivada — reintento seguro)
            if ($premiumToUse > 0) {
                $this->wallets->move($user->id, 'premium', -$premiumToUse, 'unlock', $key.':p', [
                    'book_id' => $book->id, 'chapters' => $chapters->pluck('id')->all(),
                ]);
            }
            if ($rewardToUse > 0) {
                $this->wallets->move($user->id, 'reward', -$rewardToUse, 'unlock', $key.':r', [
                    'book_id' => $book->id, 'chapters' => $chapters->pluck('id')->all(),
                ]);
            }

            // Unlocks permanentes (prorrateo del gasto entre capítulos)
            $n = $chapters->count();
            $premiumEach = intdiv($premiumToUse, $n);
            $rewardEach = intdiv($rewardToUse, $n);
            foreach ($chapters as $i => $chapter) {
                Unlock::create([
                    'user_id' => $user->id,
                    'book_id' => $book->id,
                    'chapter_id' => $chapter->id,
                    // el residuo del prorrateo va al primer capítulo
                    'coins_premium_spent' => $premiumEach + ($i === 0 ? $premiumToUse % $n : 0),
                    'coins_reward_spent' => $rewardEach + ($i === 0 ? $rewardToUse % $n : 0),
                    'source' => $source,
                    'pack_size' => $packSize,
                ]);
            }

            // Reparto al creador: SOLO la porción pagada con monedas Premium
            $split = null;
            if ($premiumToUse > 0 && $book->creator_id) {
                $split = $this->settleCreatorShare($user, $book, $premiumToUse, $key);
            }

            return [
                'unlocked' => $chapters->pluck('id')->all(),
                'pricing' => $pricing,
                'paid' => ['premium' => $premiumToUse, 'reward' => $rewardToUse, 'total' => $total],
                'creator_share' => $split,
            ];
        });

        // El desbloqueo cambió el acceso → invalida cachés por si se recalcula.
        $this->resetAccessCache();

        return $result;
    }

    public function recordSubscriptionRead(User $user, Book $book, ?Chapter $chapter, int $weightCoins): void
    {
        if ($weightCoins <= 0 || ! $book->creator_id || (int) $book->creator_id === (int) $user->id) {
            return;
        }

        $plan = $this->paidPlan($user);
        if ($plan === null) {
            return;
        }

        $wholeWork = $book->isPaidWork() || ! $chapter;

        if (! $wholeWork
            && $plan !== 'premium_plus'
            && $chapter->early_access_until
            && now()->lt($chapter->early_access_until)) {
            return;
        }

        try {
            SubscriptionRead::insertOrIgnore([[
                'user_id' => $user->id,
                'book_id' => $book->id,
                'chapter_id' => $wholeWork ? null : $chapter->id,
                'creator_id' => $book->creator_id,
                'period' => now()->format('Y-m'),
                'content_key' => $wholeWork ? 'w:'.$book->id : 'c:'.$chapter->id,
                'weight_coins' => $weightCoins,
                'plan' => $plan,
                'created_at' => now(),
                'updated_at' => now(),
            ]]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function operationKey(string $kind, User $user, string $target, string $clientKey): string
    {
        return $kind.':'.hash('sha256', $user->id.'|'.$target.'|'.$clientKey);
    }

    /** Reparte el gasto premium entre creador y plataforma según nivel del creador. */
    private function settleCreatorShare(User $reader, Book $book, int $premiumCoins, string $idempotencyKey, string $source = 'unlock'): array
    {
        $creator = User::find($book->creator_id);
        $sharePct = PlatformSettings::creatorSharePct($creator?->creator_level);

        $usdPerCoin = (float) PlatformSettings::get('coins.premium_usd_per_coin');
        $netPerCoin = RevenueMath::netUsdPerCoin();

        $grossUsd = round($premiumCoins * $usdPerCoin, 4);
        $netUsd = $premiumCoins * $netPerCoin;
        $creatorMicro = (int) floor(round($netUsd * $sharePct / 100 * 1_000_000, 4));
        $creatorUsd = $creatorMicro / 1_000_000;

        $event = RevenueEvent::create([
            'category' => 'unlock_commission',
            'gross_usd' => round($grossUsd, 2),
            'platform_usd' => round($grossUsd - $creatorUsd, 2),
            'creator_usd' => round($creatorUsd, 2),
            'user_id' => $reader->id,
            'creator_id' => $creator?->id,
            'meta' => [
                'book_id' => $book->id,
                'premium_coins' => $premiumCoins,
                'share_pct' => $sharePct,
                'kind' => $source,
                'net_usd' => round($netUsd, 6),
                'net_usd_per_coin' => round($netPerCoin, 8),
            ],
        ]);

        $creatorCoins = 0;
        if ($creator) {
            $tx = $this->creatorLedger->creditPendingMicroUsd(
                $creator->id,
                $creatorMicro,
                $source,
                $event->id,
                $idempotencyKey.':creator',
                ['book_id' => $book->id, 'reader_id' => $reader->id],
            );
            $creatorCoins = (int) ($tx?->amount ?? 0);
        }

        return ['creator_coins' => $creatorCoins, 'share_pct' => $sharePct];
    }
}
