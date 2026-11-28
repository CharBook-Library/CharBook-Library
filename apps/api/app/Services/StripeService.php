<?php

namespace App\Services;

use App\Models\CoinPackage;
use App\Models\CoinTransaction;
use App\Models\CreatorCoinTransaction;
use App\Models\Payout;
use App\Models\RevenueEvent;
use App\Models\StripeChargeReversalState;
use App\Models\StripeCoinPurchase;
use App\Models\StripePaymentReversal;
use App\Models\StripeSubscriptionEventMarker;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Stripe\Event;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

/**
 * El plan de una suscripción no se pudo resolver desde el price de Stripe (price
 * desconocido, vacío o varios items ambiguos). Señala un evento NO APLICADO y
 * reintentable: el webhook debe devolver un status que haga que Stripe lo reenvíe
 * una vez corregida la configuración de precios. Se declara aquí para no ampliar el
 * alcance de archivos de este follow-up.
 */
class UnresolvedStripeSubscriptionPlan extends \RuntimeException {}

/**
 * La fila bloqueada contradice la asociación resuelta con la lectura previa (por
 * ejemplo, la suscripción pasó a pertenecer a otro usuario). Aborta la transacción
 * completa: sin mutación, sin revenue y sin avance del marcador.
 */
class StripeAssociationMismatch extends \RuntimeException {}

/**
 * No se pudo resolver de forma segura la compra original de una reversión (el
 * charge no existe, no se referencia o no hay correlación local durable). Señala un
 * evento NO APLICADO que requiere reintento/reconciliación: cero efectos
 * financieros y status reintentable en el webhook.
 */
class UnresolvedStripePurchase extends \RuntimeException {}

/**
 * El plan pedido no tiene un Price de Stripe configurado (subs.*_price_id). Sin él
 * no se crea el checkout: el webhook no podría reconocer el plan y el usuario
 * pagaría una suscripción que nunca se activa.
 */
class StripeSubscriptionPriceNotConfigured extends \RuntimeException {}

/**
 * Integración Stripe (procesador principal) + Stripe Connect Express (creadores).
 *
 * - Todos los pagos de lectores entran a la cuenta plataforma vía Checkout.
 * - Los creadores cobran SOLO por Transfers automáticos de Connect (sin pagos manuales).
 * - CharBook nunca almacena datos bancarios: KYC y banca viven en Stripe.
 */
class StripeService
{
    private function assertLiveTransactionsEnabled(): void
    {
        if (! config('services.stripe.live_transactions_enabled', false)) {
            throw new \RuntimeException('Las operaciones financieras de Stripe están desactivadas por configuración.');
        }
    }

    /**
     * Tipos de compra que CharBook escribe en `metadata.kind` al crear la sesión de
     * Checkout. Es una ALLOWLIST: una reversión con un kind fuera de esta lista no se
     * interpreta, se manda a reconciliación.
     */
    private const REVERSAL_KINDS = ['coin_package', 'subscription'];

    /**
     * Nombre EXACTO del unique que define la identidad financiera de una reversión,
     * por driver. Es el único constraint que puede traducirse a `duplicate_object`.
     */
    private const REVERSAL_IDENTITY_CONSTRAINTS = [
        'pgsql' => 'stripe_payment_reversals_kind_stripe_object_id_unique',
        'sqlite' => 'stripe_payment_reversals:kind,stripe_object_id',
    ];

    private ?StripeClient $client = null;

    public function __construct(
        private readonly WalletService $wallets,
        private readonly CreatorLedgerService $creatorLedger,
    ) {}

    /**
     * Cliente lazy: los webhooks que no llaman a la API de Stripe
     * (p. ej. acreditar monedas) funcionan aunque no haya clave en dev.
     */
    private function stripe(): StripeClient
    {
        if (! $this->client) {
            $secret = config('services.stripe.secret');
            if (! $secret) {
                throw new \RuntimeException('STRIPE_SECRET no configurado: esta operación requiere la clave de Stripe.');
            }
            $this->client = new StripeClient($secret);
        }

        return $this->client;
    }

    // =====================================================
    // Clientes y Checkout
    // =====================================================

    public function ensureCustomer(User $user): string
    {
        if ($user->stripe_customer_id) {
            return $user->stripe_customer_id;
        }

        $customer = $this->stripe()->customers->create([
            'email' => $user->email,
            'name' => $user->name,
            'metadata' => ['charbook_user_id' => $user->id],
        ]);
        $user->update(['stripe_customer_id' => $customer->id]);

        return $customer->id;
    }

    /**
     * Checkout para un paquete de monedas (mode=payment).
     *
     * El SNAPSHOT (monedas, bonus e importe) se congela AQUÍ, cuando se cotiza el
     * precio, no durante el webhook: entre la creación de la sesión y la llegada del
     * evento un administrador puede editar el paquete, y el comprador pagó por lo que
     * se le enseñó. El snapshot viaja por dos caminos independientes escritos por
     * nosotros — la fila local y la metadata de la sesión — y el webhook NUNCA vuelve
     * a leer `coin_packages`.
     */
    public function checkoutCoinPackage(User $user, CoinPackage $package, string $successUrl, string $cancelUrl): string
    {
        $this->assertLiveTransactionsEnabled();

        $baseCoins = (int) $package->coins;
        $bonusCoins = (int) $package->bonus_coins;
        $totalCoins = $baseCoins + $bonusCoins;
        $amountCents = (int) round($package->price_usd * 100);

        if ($totalCoins <= 0 || $amountCents <= 0) {
            throw ValidationException::withMessages([
                'package' => ['El paquete de monedas no es vendible: importe o monedas inválidos.'],
            ]);
        }

        $lineItem = $package->stripe_price_id
            ? ['price' => $package->stripe_price_id, 'quantity' => 1]
            : [
                'price_data' => [
                    'currency' => StripeCoinPurchase::CURRENCY,
                    'unit_amount' => $amountCents,
                    'product_data' => ['name' => "CharCoins · {$package->name}"],
                ],
                'quantity' => 1,
            ];

        // Correlación (para refunds/disputas) + SNAPSHOT congelado en el momento de
        // cotizar. Todo lo escribe CharBook, nunca el comprador.
        $meta = [
            'kind' => 'coin_package',
            'charbook_user_id' => $user->id,
            'package_id' => $package->id,
            'base_coins' => $baseCoins,
            'bonus_coins' => $bonusCoins,
            'total_coins' => $totalCoins,
            'amount_cents' => $amountCents,
            'currency' => StripeCoinPurchase::CURRENCY,
        ];

        $session = $this->stripe()->checkout->sessions->create([
            'mode' => 'payment',
            'customer' => $this->ensureCustomer($user),
            'line_items' => [$lineItem],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => $meta,
            // Propaga la metadata al PaymentIntent → Charge, para que un refund/dispute
            // pueda resolver comprador y paquete sin llamadas extra a la API.
            'payment_intent_data' => ['metadata' => $meta],
        ]);

        $sessionId = $this->stripeReferenceId($session) ?? (string) $session->id;

        // FAIL-CLOSED: ninguna compra puede pagarse sin identidad local durable. Si el
        // snapshot no se persiste, la sesión de Stripe queda huérfana: se EXPIRA y se
        // aborta, en lugar de devolver una URL de pago que el cliente podría usar para
        // pagar algo que después nadie sabría acreditar.
        try {
            $this->recordCoinPurchase([
                'stripe_charge_id' => null,
                'stripe_payment_intent_id' => $this->stripeReferenceId($session->payment_intent ?? null),
                'stripe_checkout_session_id' => $sessionId,
                'user_id' => $user->id,
                'coin_package_id' => $package->id,
                'original_coin_package_id' => $package->id,
                'original_amount_cents' => $amountCents,
                'currency' => StripeCoinPurchase::CURRENCY,
                'base_coins' => $baseCoins,
                'bonus_coins' => $bonusCoins,
                'total_coins' => $totalCoins,
                'status' => StripeCoinPurchase::STATUS_PENDING_PAYMENT,
                'safe_meta' => ['package_name' => (string) $package->name],
            ]);
        } catch (\Throwable $e) {
            // La expiración es best-effort y ocurre FUERA de cualquier transacción.
            $this->expireOrphanSession($sessionId);

            Log::channel('payments')->error('[stripe] snapshot local no persistido: checkout abortado.', [
                'stripe_checkout_session_id' => $sessionId,
                'exception' => $e::class,
                'code' => 'checkout_aborted_without_snapshot',
            ]);

            throw new \RuntimeException('No se pudo preparar la compra de monedas; inténtalo de nuevo.', 0, $e);
        }

        return $session->url;
    }

    /**
     * Expira una Checkout Session que quedó sin snapshot local. Best-effort: si Stripe
     * no responde, la sesión caduca sola y la auditoría la delataría igualmente,
     * porque no existe ninguna compra local que la respalde.
     */
    private function expireOrphanSession(string $sessionId): void
    {
        try {
            $this->stripe()->checkout->sessions->expire($sessionId);
        } catch (\Throwable $e) {
            Log::channel('payments')->warning('[stripe] no se pudo expirar la sesión huérfana.', [
                'stripe_checkout_session_id' => $sessionId,
                'exception' => $e::class,
                'code' => 'orphan_session_not_expired',
            ]);
        }
    }

    /**
     * Checkout de suscripción (premium | premium_plus).
     *
     * Exige el Price real configurado en Stripe: el webhook solo reconoce el plan por
     * ese price (planFromStripePrice). Un precio inline improvisado cobraba una
     * suscripción que el webhook nunca podía activar, así que sin Price configurado se
     * rechaza ANTES de crear la sesión (fail-closed, sin cobro).
     *
     * @throws StripeSubscriptionPriceNotConfigured
     */
    public function checkoutSubscription(User $user, string $plan, string $successUrl, string $cancelUrl): string
    {
        $this->assertLiveTransactionsEnabled();

        $priceId = $plan === 'premium_plus'
            ? PlatformSettings::get('subs.premium_plus_price_id')
            : PlatformSettings::get('subs.premium_price_id');

        if (! is_string($priceId) || trim($priceId) === '') {
            throw new StripeSubscriptionPriceNotConfigured("Falta el price de Stripe del plan {$plan}.");
        }

        $session = $this->stripe()->checkout->sessions->create([
            'mode' => 'subscription',
            'customer' => $this->ensureCustomer($user),
            'line_items' => [['price' => trim($priceId), 'quantity' => 1]],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => ['kind' => 'subscription', 'charbook_user_id' => $user->id, 'plan' => $plan],
            'subscription_data' => [
                'metadata' => ['charbook_user_id' => $user->id, 'plan' => $plan],
            ],
        ]);

        return $session->url;
    }

    /**
     * Cambia el plan de la suscripción Premium recibida al plan destino en el MISMO
     * objeto de Stripe (upgrade in-place) en vez de crear una segunda suscripción.
     *
     * VINCULACIÓN ESTRUCTURAL: recibe la Subscription EXACTA que BillingController ya
     * resolvió (Subscription::scopeUpgradablePremium) y opera sobre ESA fila —
     * NUNCA vuelve a seleccionar "la última activa". Antes re-consultaba, así que la
     * acción podía actuar sobre una fila distinta de la que justificó la decisión.
     *
     * Validación DEFENSIVA (cubre una carrera entre la resolución y la ejecución): la
     * fila debe seguir siendo del usuario, plan EXACTAMENTE premium, status active,
     * periodo no nulo y futuro, con stripe_subscription_id; y el destino debe ser
     * premium_plus. Si algo dejó de cumplirse → devuelve false SIN tocar Stripe.
     *
     * Devuelve false ante cualquier fallo (validación, sin Price, error de Stripe);
     * el llamador traduce ese false a un error explícito y NUNCA a un checkout nuevo.
     * Stripe prorratea con su comportamiento estándar (`create_prorations`).
     */
    public function upgradeSubscriptionPlan(User $user, Subscription $subscription, string $targetPlan): bool
    {
        if ($targetPlan !== 'premium_plus') {
            return false;
        }

        // Re-carga por PRIMARY KEY la MISMA fila (no busca ninguna sustituta): la
        // instancia recibida pudo quedar stale (la fila se canceló, venció, cambió o
        // se eliminó entre la resolución y esta llamada). Si desapareció o dejó de ser
        // canónicamente upgradable AHORA → false, sin tocar Stripe.
        $fresh = $subscription->fresh();
        if ($fresh === null
            || $fresh->user_id !== $user->id
            || $fresh->plan !== 'premium'
            || $fresh->status !== 'active'
            || $fresh->current_period_end === null
            || ! $fresh->current_period_end->isFuture()) {
            return false;
        }

        $stripeSubId = $fresh->stripe_subscription_id;
        if (! is_string($stripeSubId) || trim($stripeSubId) === '') {
            return false;
        }

        // Sin un Price real en Stripe no hay item que intercambiar (dev usa
        // price_data inline en el checkout): el upgrade in-place no es posible.
        $priceId = PlatformSettings::get('subs.premium_plus_price_id');
        if (! $priceId) {
            return false;
        }

        $this->assertLiveTransactionsEnabled();

        try {
            $stripeSub = $this->stripe()->subscriptions->retrieve($stripeSubId);
            $itemId = $stripeSub->items->data[0]->id ?? null;
            if (! $itemId) {
                return false;
            }

            $this->stripe()->subscriptions->update($stripeSubId, [
                'items' => [['id' => $itemId, 'price' => $priceId]],
                'proration_behavior' => 'create_prorations',
                'metadata' => ['charbook_user_id' => $user->id, 'plan' => $targetPlan],
            ]);
        } catch (\Throwable $e) {
            Log::channel('payments')->error('[stripe] no se pudo cambiar el plan in-place.', [
                'user_id' => $user->id,
                'subscription_id' => $fresh->id,
                'exception' => $e::class,
            ]);

            return false;
        }

        // El webhook customer.subscription.updated confirmará el estado; esto
        // deja el plan efectivo correcto de inmediato para el usuario.
        $fresh->update(['plan' => $targetPlan]);
        $this->syncUserTier($user->fresh());

        return true;
    }

    /**
     * Stripe Customer Portal: gestionar suscripción, método de pago,
     * facturas y cancelaciones. Redirección segura; nada hardcodeado.
     */
    public function billingPortalUrl(User $user, string $returnUrl): string
    {
        $session = $this->stripe()->billingPortal->sessions->create([
            'customer' => $this->ensureCustomer($user),
            'return_url' => $returnUrl,
        ]);

        return $session->url;
    }

    // =====================================================
    // Webhooks (única fuente de verdad de pagos)
    // =====================================================

    public function handleWebhook(\Stripe\Event $event): void
    {
        // IDENTIDAD PRIMERO: ningún campo del evento (ni siquiera para el guard
        // global o un log) se usa antes de validarlo. Así un id array/objeto/bool/
        // numérico o un created coercitivo nunca llega a una consulta SQL.
        $identity = $this->validatedEventIdentity($event);
        if ($identity === null) {
            return;
        }

        // Idempotencia global del webhook, ya con el ID NORMALIZADO.
        if (RevenueEvent::where('stripe_event_id', $identity['event_id'])->exists()) {
            return;
        }

        match ($event->type) {
            'checkout.session.completed' => $this->onCheckoutCompleted($event, $identity),
            'invoice.paid' => $this->onInvoicePaid($event, $identity),
            'customer.subscription.created',
            'customer.subscription.updated',
            'customer.subscription.deleted' => $this->onSubscriptionChanged($event, $identity),
            // El pago diferido se liquidó: MISMA rutina de cumplimiento.
            'checkout.session.async_payment_succeeded' => $this->onAsyncPaymentSucceeded($event, $identity),
            // Enlaces autoritativos del charge de una compra ya cumplida.
            'payment_intent.succeeded',
            'charge.succeeded' => $this->onAuthoritativeChargeSignal($event, $identity),
            // Fallos de pago asíncrono: estado terminal seguro, jamás monedas.
            'checkout.session.async_payment_failed',
            'payment_intent.payment_failed',
            'charge.failed' => $this->onPaymentFailureSignal($event, $identity),
            'refund.created' => $this->onRefundCreated($event, $identity),
            'charge.refunded' => $this->onRefund($event, $identity),
            'charge.dispute.created' => $this->onDispute($event, $identity),
            'account.updated' => $this->onConnectAccountUpdated($event),
            default => Log::channel('payments')->info("[stripe] evento ignorado: {$event->type}"),
        };
    }

    private function onCheckoutCompleted(\Stripe\Event $event, array $identity): void
    {
        $session = $event->data->object;
        $meta = $session->metadata?->toArray() ?? [];
        $sessionId = $this->stripeReferenceId($session) ?? (string) ($session->id ?? '');

        // La FILA LOCAL manda sobre la metadata: si existe una compra de monedas para
        // esta sesión, el evento es una compra de monedas aunque la metadata llegue
        // vacía. Antes, una sesión sin `charbook_user_id` producía un 200 silencioso
        // que abandonaba una compra ya pagada.
        $hasLocalPurchase = $sessionId !== ''
            && StripeCoinPurchase::where('stripe_checkout_session_id', $sessionId)->exists();

        if ($hasLocalPurchase || ($meta['kind'] ?? null) === 'coin_package') {
            $this->fulfilCoinPurchase($session, $identity, 'checkout.session.completed');

            return;
        }

        $userId = (int) ($meta['charbook_user_id'] ?? 0);
        if (($meta['kind'] ?? null) === 'subscription' && $userId) {
            $this->onSubscriptionCheckoutCompleted($event, $identity, $session, $userId);
        }
    }

    /**
     * checkout.session.async_payment_succeeded — el pago diferido se liquidó.
     *
     * Es la MISMA rutina de cumplimiento: el objeto del evento vuelve a ser una
     * Checkout Session, ahora con `payment_status = paid`.
     */
    private function onAsyncPaymentSucceeded(Event $event, array $identity): void
    {
        $session = $event->data->object;
        $meta = $session->metadata?->toArray() ?? [];
        $sessionId = $this->stripeReferenceId($session) ?? (string) ($session->id ?? '');

        // MISMA fuente autoritativa que `checkout.session.completed`: la fila local. Un
        // pago diferido ya cobrado no puede abandonarse con un 200 silencioso solo
        // porque la metadata venga incompleta; la metadata solo CONTRASTA, no enruta.
        $hasLocalPurchase = $sessionId !== ''
            && StripeCoinPurchase::where('stripe_checkout_session_id', $sessionId)->exists();

        if (! $hasLocalPurchase && ($meta['kind'] ?? null) !== 'coin_package') {
            return;
        }

        $this->fulfilCoinPurchase($session, $identity, 'checkout.session.async_payment_succeeded');
    }

    /**
     * CUMPLIMIENTO ÚNICO de una compra de monedas.
     *
     * Antes se acreditaba en `checkout.session.completed` sin mirar nada más. Con
     * métodos de notificación diferida (SEPA, boleto, OXXO, ACH…) esa sesión llega con
     * `payment_status = unpaid`: se entregaban monedas ANTES de cobrar. Ahora solo se
     * acredita con el pago confirmado, y el propio evento diferido reutiliza esta ruta.
     *
     * El snapshot NO se recalcula desde el catálogo ni desde la metadata: sale
     * EXCLUSIVAMENTE de la fila local congelada al crear la sesión.
     */
    private function fulfilCoinPurchase(object $session, array $identity, string $source): void
    {
        $sessionId = $this->stripeReferenceId($session) ?? (string) ($session->id ?? '');
        if ($sessionId === '') {
            return;
        }

        // (1) PAGO CONFIRMADO. Solo `paid`: toda compra de monedas tiene importe
        // positivo (el checkout lo valida y el snapshot lo fija), así que
        // `no_payment_required` —que Stripe usa cuando el total es 0— no puede
        // corresponder a una compra legítima aquí y NO cumple.
        $paymentStatus = is_string($session->payment_status ?? null) ? $session->payment_status : null;
        if ($paymentStatus !== 'paid') {
            Log::channel('payments')->info('[stripe] checkout sin pago confirmado: no se acredita.', [
                'stripe_event_id' => $identity['event_id'],
                'stripe_checkout_session_id' => $sessionId,
                'payment_status' => $paymentStatus,
                'code' => 'awaiting_payment',
            ]);

            return; // 2xx estable, cero efectos financieros
        }

        // (2) SNAPSHOT congelado al crear la sesión.
        $snapshot = $this->frozenPurchaseSnapshot($session, $sessionId, $identity['event_id']);

        // (2b) La metadata NO identifica al propietario —eso lo hace la fila local—,
        // pero si viene y contradice al snapshot, se aborta sin efectos.
        $this->assertMetadataAgreesWithSnapshot($session, $snapshot, $identity['event_id']);

        // (3) MONEDA: política oficial USD. Sesión y snapshot deben coincidir.
        $sessionCurrency = $this->authoritativeCurrency($session->currency ?? null);
        $this->assertSupportedCurrency($sessionCurrency, $snapshot['currency'], $identity['event_id']);

        // (4) IMPORTE: estricto y fail-closed. Debe existir, ser un entero real y
        // coincidir EXACTAMENTE con lo cotizado. Antes solo se comparaba `if (> 0)`,
        // así que un `amount_total` ausente, cero o no entero se colaba sin comparar.
        $this->assertQuotedAmount($session->amount_total ?? null, $snapshot['original_amount_cents'], $identity['event_id']);

        // (5) Charge autoritativo: Session → payment_intent → PaymentIntent.latest_charge.
        // SIEMPRE fuera de la transacción local (ninguna llamada externa dentro).
        $paymentIntentId = $this->stripeReferenceId($session->payment_intent ?? null)
            ?? $snapshot['stripe_payment_intent_id'];
        [$chargeId, $intentCurrency] = $this->authoritativeChargeOfIntent($paymentIntentId, $identity['event_id']);
        $this->assertSupportedCurrency($intentCurrency, $snapshot['currency'], $identity['event_id'], allowNull: true);

        DB::transaction(function () use ($snapshot, $identity, $sessionId, $paymentIntentId, $chargeId, $source) {
            // (6) RECLAMO DURABLE del cumplimiento. Un UPDATE condicional sobre
            // `fulfilled_at` garantiza que la contabilidad ocurra EXACTAMENTE una vez,
            // aunque el mismo checkout llegue con dos event IDs distintos. La
            // idempotencia del monedero no bastaba para el RevenueEvent.
            $purchase = $this->claimPurchaseFulfilment($snapshot, $sessionId, $paymentIntentId, $chargeId);

            if ($purchase === null) {
                Log::channel('payments')->info('[stripe] checkout ya cumplido: entrega duplicada sin efectos.', [
                    'stripe_event_id' => $identity['event_id'],
                    'stripe_checkout_session_id' => $sessionId,
                    'code' => 'duplicate_fulfilment',
                ]);

                return;
            }

            $revenue = RevenueEvent::create([
                'category' => 'coin_purchase',
                'gross_usd' => $snapshot['original_amount_cents'] / 100,
                'platform_usd' => $snapshot['original_amount_cents'] / 100,
                'user_id' => $snapshot['user_id'],
                'stripe_event_id' => $identity['event_id'],
                'stripe_object_id' => $sessionId,
                'meta' => [
                    'package_id' => $snapshot['original_coin_package_id'],
                    'coin_purchase_id' => $purchase->id,
                    'source' => $source,
                ],
            ]);

            $this->wallets->move(
                $snapshot['user_id'],
                'premium',
                $snapshot['total_coins'],
                'purchase',
                "stripe:{$sessionId}",
                ['package_id' => $snapshot['original_coin_package_id']],
                $revenue,
            );
        });
    }

    /**
     * Reclama el cumplimiento de forma atómica y devuelve la compra, o null si otra
     * entrega ya lo hizo. Corre DENTRO de la transacción del cumplimiento: si algo
     * falla después, este UPDATE se revierte con todo lo demás.
     *
     * @param  array<string,mixed>  $snapshot
     */
    private function claimPurchaseFulfilment(
        array $snapshot, string $sessionId, ?string $paymentIntentId, ?string $chargeId
    ): ?StripeCoinPurchase {
        // (a) LOCK antes de decidir. Ninguna decisión financiera se toma sobre una
        // lectura anterior al lock: la fila se relee bloqueada y se revalida.
        $purchase = StripeCoinPurchase::where('stripe_checkout_session_id', $sessionId)
            ->lockForUpdate()
            ->first();

        if (! $purchase) {
            throw new UnresolvedStripePurchase('No existe snapshot local para esta sesión de checkout.');
        }

        // (b) Filas históricas cuya acreditación no pudo demostrarse en el backfill:
        // jamás se cumplen automáticamente.
        if ($purchase->fulfilment_backfill === StripeCoinPurchase::BACKFILL_CONFLICT) {
            throw new UnresolvedStripePurchase('La compra histórica requiere reconciliación manual.');
        }

        // (c) REENTREGA de un checkout ya cumplido: no es un error, es un duplicado.
        if ($purchase->isFulfilled()) {
            return null;
        }

        // (d) REVALIDACIÓN COMPLETA bajo lock: TODO campo autoritativo usado para
        // decidir se compara con el snapshot leído antes del lock. Ninguna decisión
        // financiera se apoya en valores capturados antes de bloquear.
        $divergences = [];
        $expected = [
            'user_id' => (int) $snapshot['user_id'],
            'stripe_checkout_session_id' => $sessionId,
            'original_coin_package_id' => $snapshot['original_coin_package_id'],
            'original_amount_cents' => (int) $snapshot['original_amount_cents'],
            'currency' => strtolower((string) $snapshot['currency']),
            'base_coins' => (int) $snapshot['base_coins'],
            'bonus_coins' => (int) $snapshot['bonus_coins'],
            'total_coins' => (int) $snapshot['total_coins'],
        ];

        foreach ($expected as $field => $value) {
            $current = $field === 'currency'
                ? strtolower((string) $purchase->currency)
                : ($field === 'original_coin_package_id' ? $purchase->historicalPackageId() : $purchase->{$field});

            if (is_int($value) ? (int) $current !== $value : $current !== $value) {
                $divergences[] = $field;
            }
        }

        // Una referencia YA fijada tampoco puede haber cambiado bajo el lock.
        if ($paymentIntentId !== null && $purchase->stripe_payment_intent_id !== null
            && $purchase->stripe_payment_intent_id !== $paymentIntentId) {
            $divergences[] = 'stripe_payment_intent_id';
        }
        if ($chargeId !== null && $purchase->stripe_charge_id !== null
            && $purchase->stripe_charge_id !== $chargeId) {
            $divergences[] = 'stripe_charge_id';
        }

        if ($divergences) {
            Log::channel('payments')->warning('[stripe] la compra cambió entre la lectura y el lock.', [
                'coin_purchase_id' => $purchase->id,
                'fields' => $divergences,
                'code' => 'unresolved_purchase_retryable',
            ]);

            throw new UnresolvedStripePurchase('La compra cambió entre la lectura y el lock.');
        }

        // (e) El charge puede haberlo fijado ya una señal autoritativa temprana.
        $effectiveCharge = $chargeId ?? $purchase->stripe_charge_id;
        $status = $effectiveCharge !== null
            ? StripeCoinPurchase::STATUS_CONFIRMED
            : StripeCoinPurchase::STATUS_PENDING_CHARGE;

        // (f) TRANSICIÓN permitida: `failed` es terminal (la sesión murió) y no se
        // convierte en cumplida. `payment_failed` SÍ es reintentable.
        if (! in_array($status, StripeCoinPurchase::STATUS_TRANSITIONS[$purchase->status] ?? [], true)) {
            throw new UnresolvedStripePurchase(
                "Transición no permitida {$purchase->status} → {$status}: requiere reconciliación."
            );
        }

        // (g) Write-once: una referencia ya fijada no se reasigna en silencio.
        foreach (['stripe_payment_intent_id' => $paymentIntentId, 'stripe_charge_id' => $chargeId] as $field => $incoming) {
            if ($incoming !== null && $purchase->{$field} !== null && $purchase->{$field} !== $incoming) {
                throw new UnresolvedStripePurchase("La compra ya tiene {$field} fijado con otro valor.");
            }
        }

        // (h) COMPARE-AND-SET: id + fulfilled_at NULL + conjunto exacto de estados de
        // partida. Un estado terminal `failed` no puede ser sobrescrito por un éxito.
        $claimed = StripeCoinPurchase::whereKey($purchase->id)
            ->whereNull('fulfilled_at')
            ->whereIn('status', [
                StripeCoinPurchase::STATUS_PENDING_PAYMENT,
                StripeCoinPurchase::STATUS_PAYMENT_FAILED,
            ])
            ->update(array_filter([
                'fulfilled_at' => now(),
                'status' => $status,
                'stripe_charge_id' => $effectiveCharge,
                'stripe_payment_intent_id' => $paymentIntentId,
                'updated_at' => now(),
            ], fn ($v) => $v !== null));

        return $claimed === 1 ? $purchase->refresh() : null;
    }

    /**
     * Snapshot congelado de la compra: EXCLUSIVAMENTE la fila local creada al abrir la
     * sesión. Ni el catálogo `coin_packages` ni la metadata del proveedor pueden
     * sustituirla; sin fila local no se acredita nada.
     *
     * @return array<string,mixed>
     */
    private function frozenPurchaseSnapshot(object $session, string $sessionId, string $eventId): array
    {
        $existing = StripeCoinPurchase::where('stripe_checkout_session_id', $sessionId)->first();

        if ($existing) {
            return [
                'user_id' => (int) $existing->user_id,
                'coin_package_id' => $existing->coin_package_id,
                'original_coin_package_id' => $existing->historicalPackageId(),
                'original_amount_cents' => (int) $existing->original_amount_cents,
                'currency' => strtolower((string) $existing->currency),
                'base_coins' => (int) $existing->base_coins,
                'bonus_coins' => (int) $existing->bonus_coins,
                'total_coins' => (int) $existing->total_coins,
                'stripe_payment_intent_id' => $existing->stripe_payment_intent_id,
                'safe_meta' => $existing->safe_meta,
            ];
        }

        // SIN fila local NO se acredita. Reconstruirla desde la metadata permitiría que
        // una reentrega fabricase una compra que nunca se autorizó localmente: el
        // checkout es fail-closed precisamente para que esa fila exista siempre.
        Log::channel('payments')->warning('[stripe] checkout sin snapshot local: no se acredita.', [
            'stripe_event_id' => $eventId,
            'stripe_checkout_session_id' => $sessionId,
            'code' => 'unresolved_purchase_retryable',
        ]);

        throw new UnresolvedStripePurchase('La compra no tiene snapshot local congelado.');
    }

    /**
     * IMPORTE COBRADO — validación estricta y fail-closed.
     *
     * `amount_total` debe EXISTIR, ser un entero real (no string numérico, ni float,
     * ni booleano, ni array, ni objeto), ser mayor que cero y coincidir EXACTAMENTE
     * con el importe congelado al cotizar. Cualquier desviación aborta sin tocar
     * estado, `fulfilled_at`, ledger, monedero ni referencias.
     */
    private function assertQuotedAmount(mixed $amountTotal, int $expected, string $eventId): void
    {
        // `is_int` rechaza de una vez null, '199', 199.0, true, [] y objetos: los
        // enteros de la API de Stripe llegan como int, cualquier otra cosa es anómala.
        $valid = is_int($amountTotal) && $amountTotal > 0 && $amountTotal === $expected;

        if (! $valid) {
            Log::channel('payments')->warning('[stripe] importe cobrado inválido o distinto del cotizado.', [
                'stripe_event_id' => $eventId,
                'type' => get_debug_type($amountTotal),
                'expected_cents' => $expected,
                'code' => 'unresolved_purchase_retryable',
            ]);

            throw new UnresolvedStripePurchase('El importe cobrado no coincide con el snapshot de la compra.');
        }
    }

    /**
     * La metadata del proveedor no identifica al propietario —para eso está la fila
     * local—, pero si viene y CONTRADICE al snapshot, se aborta sin efectos. Su
     * ausencia, en cambio, es inocua: el snapshot local basta.
     *
     * @param  array<string,mixed>  $snapshot
     */
    private function assertMetadataAgreesWithSnapshot(object $session, array $snapshot, string $eventId): void
    {
        $meta = $session->metadata?->toArray() ?? [];

        $contradictions = [];
        $kind = is_string($meta['kind'] ?? null) ? trim($meta['kind']) : '';
        if ($kind !== '' && $kind !== 'coin_package') {
            $contradictions[] = 'kind';
        }

        $checks = [
            'charbook_user_id' => (int) $snapshot['user_id'],
            'package_id' => $snapshot['original_coin_package_id'],
        ];
        foreach ($checks as $field => $expected) {
            $raw = $meta[$field] ?? null;
            if (! is_scalar($raw) || trim((string) $raw) === '') {
                continue; // ausente: el snapshot local decide
            }
            if (! ctype_digit(trim((string) $raw)) || (int) trim((string) $raw) !== (int) $expected) {
                $contradictions[] = $field;
            }
        }

        if ($contradictions) {
            Log::channel('payments')->warning('[stripe] la metadata contradice la compra local: no se acredita.', [
                'stripe_event_id' => $eventId,
                'fields' => $contradictions,
                'code' => 'unresolved_purchase_retryable',
            ]);

            throw new UnresolvedStripePurchase('La metadata de la sesión contradice la compra local.');
        }
    }

    /**
     * Política oficial: el checkout se crea en USD y la contabilidad vive en
     * `gross_usd`/`platform_usd`. Cualquier otra moneda falla de forma CERRADA; no se
     * implementa conversión FX ni se escriben importes de otra divisa en esas columnas.
     */
    private function assertSupportedCurrency(
        ?string $currency, string $expected, string $eventId, bool $allowNull = false
    ): void {
        if ($currency === null && $allowNull) {
            return;
        }

        if ($currency === null || $currency !== StripeCoinPurchase::CURRENCY || $currency !== $expected) {
            Log::channel('payments')->warning('[stripe] moneda no admitida en una compra de monedas.', [
                'stripe_event_id' => $eventId,
                'currency' => $currency,
                'expected' => $expected,
                'code' => 'unsupported_currency',
            ]);

            throw new UnresolvedStripePurchase('Moneda no admitida: la política vigente es solo USD.');
        }
    }

    /**
     * Fallos de pago asíncrono: `checkout.session.async_payment_failed`,
     * `payment_intent.payment_failed` y `charge.failed`.
     *
     * Las monedas no se acreditan hasta confirmar el pago, así que aquí solo se marca
     * la compra como FALLIDA (estado terminal seguro): sin RevenueEvent positivo, sin
     * CoinTransaction, sin monedero, sin Creator Ledger. Una compra YA cumplida no se
     * degrada — eso sería un refund, y tiene su propia ruta.
     */
    private function onPaymentFailureSignal(Event $event, array $identity): void
    {
        $object = $event->data->object;

        $located = $this->purchaseForPaymentObject($event->type, $object);
        if (! $located) {
            return; // no es una compra nuestra
        }

        // Solo `checkout.session.async_payment_failed` mata la SESIÓN: ahí la operación
        // termina. `payment_intent.payment_failed` y `charge.failed` son fallos de UN
        // intento — Stripe admite reintentar sobre el mismo PaymentIntent —, así que
        // dejan la compra en `payment_failed`, que sigue pudiendo llegar a `paid`.
        $terminal = $event->type === 'checkout.session.async_payment_failed';
        $target = $terminal
            ? StripeCoinPurchase::STATUS_FAILED
            : StripeCoinPurchase::STATUS_PAYMENT_FAILED;

        $failureCode = is_string($object->failure_code ?? null)
            ? substr($object->failure_code, 0, 60)
            : substr($event->type, 0, 60);

        DB::transaction(function () use ($located, $target, $terminal, $failureCode, $identity) {
            // LOCK antes de decidir: el estado se relee bloqueado, nunca se decide
            // sobre la lectura previa.
            $purchase = StripeCoinPurchase::whereKey($located->id)->lockForUpdate()->first();
            if (! $purchase) {
                return;
            }

            // Una señal de fallo NO degrada una compra ya cumplida: revertir es
            // competencia de refund/dispute.
            if ($purchase->isFulfilled()) {
                Log::channel('payments')->warning('[stripe] señal de fallo sobre una compra ya cumplida: requiere revisión.', [
                    'stripe_event_id' => $identity['event_id'],
                    'coin_purchase_id' => $purchase->id,
                    'code' => 'failure_after_fulfilment',
                ]);

                return;
            }

            if (! in_array($target, StripeCoinPurchase::STATUS_TRANSITIONS[$purchase->status] ?? [], true)) {
                Log::channel('payments')->info('[stripe] señal de fallo sin transición aplicable: se ignora.', [
                    'stripe_event_id' => $identity['event_id'],
                    'coin_purchase_id' => $purchase->id,
                    'from' => $purchase->status,
                    'code' => 'failure_not_applicable',
                ]);

                return;
            }

            // COMPARE-AND-SET: id + fulfilled_at NULL + estados de partida exactos.
            StripeCoinPurchase::whereKey($purchase->id)
                ->whereNull('fulfilled_at')
                ->whereIn('status', [
                    StripeCoinPurchase::STATUS_PENDING_PAYMENT,
                    StripeCoinPurchase::STATUS_PAYMENT_FAILED,
                ])
                ->update([
                    'status' => $target,
                    'failed_at' => now(),
                    'failure_code' => $failureCode,
                    'updated_at' => now(),
                ]);

            Log::channel('payments')->info('[stripe] pago fallido: sin monedas acreditadas.', [
                'stripe_event_id' => $identity['event_id'],
                'coin_purchase_id' => $purchase->id,
                'terminal' => $terminal,
                'code' => $terminal ? 'session_payment_failed' : 'payment_attempt_failed',
            ]);
        });
    }

    /** Localiza la compra local a partir del objeto de un evento de pago. */
    private function purchaseForPaymentObject(string $eventType, object $object): ?StripeCoinPurchase
    {
        if ($eventType === 'checkout.session.async_payment_failed') {
            $sessionId = $this->stripeReferenceId($object);

            return $sessionId
                ? StripeCoinPurchase::where('stripe_checkout_session_id', $sessionId)->first()
                : null;
        }

        $intentId = $eventType === 'payment_intent.payment_failed'
            ? $this->stripeReferenceId($object)
            : $this->stripeReferenceId($object->payment_intent ?? null);

        return $intentId
            ? StripeCoinPurchase::where('stripe_payment_intent_id', $intentId)->first()
            : null;
    }

    /**
     * checkout.session.completed (suscripción) = SEÑAL para sincronizar, no fuente
     * de verdad del plan.
     *
     * La metadata de la sesión se usa SOLO para correlación (localizar al usuario) y
     * diagnóstico: una sesión antigua puede llegar tarde con un plan ya obsoleto y
     * degradaría el plan correcto. El plan se deriva SIEMPRE del objeto Subscription
     * actual recuperado de Stripe, así que un evento tardío es inocuo e idempotente.
     *
     * Antes de mutar se comprueba la asociación: la sesión debe traer subscription y
     * customer, la Subscription recuperada debe pertenecer a ese mismo customer, y el
     * usuario correlacionado debe ser el de ese customer. Ante cualquier
     * contradicción no se muta y se registra un warning sin datos sensibles.
     */
    private function onSubscriptionCheckoutCompleted(\Stripe\Event $event, array $identity, object $session, int $userId): void
    {
        // El ID de suscripción se valida ANTES de cualquier retrieve, marcador o
        // transacción; un valor no string/vacío/excesivo se rechaza aquí.
        $subId = $this->validatedStripeSubscriptionId($this->stripeReferenceId($session->subscription ?? null) ?? $session->subscription ?? null);
        $sessionCustomer = $this->stripeReferenceId($session->customer ?? null);

        if (! $subId) {
            Log::channel('payments')->warning('[stripe] checkout de suscripción sin subscription: no se sincroniza.', [
                'stripe_event_id' => $identity['event_id'],
                'code' => 'not_applicable',
            ]);

            return;
        }

        $user = User::find($userId);
        if (! $user || ! $sessionCustomer || ! $this->customerMatchesUser($user, $sessionCustomer)) {
            Log::channel('payments')->warning('[stripe] checkout con asociación usuario/customer inconsistente: no se muta.', [
                'stripe_event_id' => $identity['event_id'],
                'user_id' => $userId,
                'code' => 'association_mismatch',
            ]);

            return;
        }

        // El objeto vivo manda: si el retrieve falla, la excepción sube y el webhook
        // devuelve un status que permite el reintento; nada se ha mutado todavía.
        $stripeSub = $this->stripe()->subscriptions->retrieve($subId);
        $subCustomer = $this->stripeReferenceId($stripeSub->customer ?? null);

        if (! $subCustomer || ! hash_equals($sessionCustomer, $subCustomer)) {
            Log::channel('payments')->warning('[stripe] la suscripción no pertenece al customer de la sesión: no se muta.', [
                'stripe_event_id' => $identity['event_id'],
                'user_id' => $userId,
            ]);

            return;
        }

        // Plan y estado vienen del objeto VIVO. La categoría se resuelve ANTES de
        // mutar: un plan no reconocido aborta de forma reintentable sin escribir nada.
        $derivedPlan = $this->resolvePlanOrFail($stripeSub, $subId, $userId, $identity['event_id']);
        $category = $this->subscriptionRevenueCategory($derivedPlan);

        $status = $this->normalizeSubscriptionStatus((string) $stripeSub->status);
        $cancelAtPeriodEnd = (bool) $stripeSub->cancel_at_period_end;
        $periodEnd = $this->subscriptionPeriodEnd($stripeSub);
        // checkout entra en la MISMA escala canónica que subscription.*/invoice.paid.
        $priority = $this->subscriptionEventPriority($event->type, $status, $cancelAtPeriodEnd);
        $eventCreated = $identity['event_created'];

        // Estado, marcador y ledger se confirman o revierten JUNTOS: si el ledger
        // falla, la Subscription y el tier vuelven atrás (no queda estado sin traza).
        $this->runOrderedSubscriptionEvent(
            $event,
            $identity,
            $subId,
            $priority,
            $periodEnd,
            function (?Subscription $sub) use ($subId, $userId, $derivedPlan, $status, $periodEnd, $cancelAtPeriodEnd, $eventCreated, $event, $identity): void {
                $state = [
                    'user_id' => $userId,
                    'plan' => $derivedPlan,
                    'status' => $status,
                    'current_period_end' => $periodEnd ? now()->createFromTimestamp($periodEnd) : null,
                    'cancel_at_period_end' => $cancelAtPeriodEnd,
                    // Columnas de compatibilidad/diagnóstico, sincronizadas con el
                    // marcador canónico.
                    'stripe_last_event_created' => $eventCreated,
                    'stripe_last_event_priority' => $this->subscriptionEventPriority($event->type, $status, $cancelAtPeriodEnd),
                    'stripe_last_event_id' => $identity['event_id'],
                ];

                // El lock del marcador serializa a los workers de esta suscripción,
                // así que la creación no puede colisionar con otro proceso.
                $sub
                    ? $sub->update($state)
                    : Subscription::create($state + ['stripe_subscription_id' => $subId]);

                $this->syncUserTier(User::find($userId));
            },
            function (string $result) use ($event, $identity, $session, $userId, $category): void {
                // Ledger SOLO tras la decisión final y en la MISMA transacción. Un
                // 'stale' se marca procesado deliberadamente (no debe reintentarse)
                // pero no mutó nada.
                RevenueEvent::create([
                    'category' => $category,
                    'gross_usd' => 0,
                    'user_id' => $userId,
                    'stripe_event_id' => $identity['event_id'],
                    'stripe_object_id' => $session->id,
                    'meta' => ['note' => 'checkout completado; importe en invoice.paid', 'sync' => $result],
                ]);
            },
            createsRow: true,
        );
    }

    /** ¿El customer de Stripe corresponde a este usuario? (sin exponer el id). */
    private function customerMatchesUser(User $user, string $customerId): bool
    {
        $stored = $user->stripe_customer_id;

        // Sin customer persistido aún (primer checkout) aceptamos la correlación de
        // la sesión; si ya hay uno, debe coincidir exactamente.
        return ! is_string($stored) || $stored === '' || hash_equals($stored, $customerId);
    }

    /**
     * ¿La factura, la suscripción viva y el usuario apuntan al MISMO customer?
     *
     * Fail-closed (resultado association_mismatch → sin mutación ni revenue):
     *   - falta el customer de la factura o el de la suscripción, o no coinciden;
     *   - el usuario dueño de la fila local tiene otro stripe_customer_id;
     *   - la metadata nombra a un usuario distinto del dueño de la fila local
     *     (la metadata nunca puede reatribuir el ingreso);
     *   - no hay fila local y el usuario que dice la metadata no tiene ese customer
     *     persistido: no existe asociación fiable que respalde la atribución.
     * Nunca se registran customer IDs, emails ni secretos.
     */
    private function invoiceAssociationIsConsistent(
        object $invoice,
        object $stripeSub,
        ?Subscription $sub,
        array $meta,
        string $eventId,
    ): bool {
        $deny = function (string $reason) use ($eventId): bool {
            Log::channel('payments')->warning('[stripe] invoice.paid con asociación inconsistente: no se muta ni se contabiliza.', [
                'stripe_event_id' => $eventId,
                'reason' => $reason,
                'code' => 'association_mismatch',
            ]);

            return false;
        };

        $invoiceCustomer = $this->stripeReferenceId($invoice->customer ?? null);
        $subCustomer = $this->stripeReferenceId($stripeSub->customer ?? null);

        if (! $invoiceCustomer || ! $subCustomer || ! hash_equals($invoiceCustomer, $subCustomer)) {
            return $deny('invoice_customer_mismatch');
        }

        $metaUserId = (int) ($meta['charbook_user_id'] ?? 0);

        if ($sub) {
            if ($metaUserId > 0 && $metaUserId !== $sub->user_id) {
                return $deny('metadata_user_contradicts_local_row');
            }

            $owner = $sub->user;
            if ($owner && ! $this->customerMatchesUser($owner, $invoiceCustomer)) {
                return $deny('local_user_customer_mismatch');
            }

            return true;
        }

        // Sin fila local: solo se acepta si el usuario de la metadata ya tiene ESE
        // customer persistido (asociación previa verificable).
        if ($metaUserId <= 0) {
            return $deny('missing_user_correlation');
        }

        $metaUser = User::find($metaUserId);
        if (! $metaUser || ! is_string($metaUser->stripe_customer_id) || $metaUser->stripe_customer_id === ''
            || ! hash_equals($metaUser->stripe_customer_id, $invoiceCustomer)) {
            return $deny('metadata_user_without_persisted_customer');
        }

        return true;
    }

    private function onInvoicePaid(\Stripe\Event $event, array $identity): void
    {
        $invoice = $event->data->object;
        $invoiceId = $this->stripeReferenceId($invoice);
        // Validado ANTES del retrieve de Stripe: un subscription ID no string, vacío
        // o excesivo se rechaza sin ninguna llamada externa.
        $rawSubscription = $this->invoiceSubscriptionReference($invoice);
        $subId = $this->validatedStripeSubscriptionId(
            $this->stripeReferenceId($rawSubscription) ?? $rawSubscription
        );
        if (! $invoiceId || ! $subId || ($invoice->object ?? null) !== 'invoice') {
            Log::channel('payments')->info('[stripe] invoice.paid invalido; no se contabiliza.');

            return;
        }

        // El orden se basa en el sobre del evento. invoice.created y
        // subscription.created indican cuando nacieron esos recursos, no cuando
        // Stripe genero esta notificacion.
        $eventCreated = $identity['event_created'];
        $amountPaid = (int) ($invoice->amount_paid ?? 0);
        $revenueEligible = $amountPaid > 0
            && ((bool) ($invoice->paid ?? false) || ($invoice->status ?? null) === 'paid');
        $sub = Subscription::where('stripe_subscription_id', $subId)->first();
        $stripeSub = $this->stripe()->subscriptions->retrieve($subId);
        $meta = $stripeSub->metadata?->toArray() ?? [];
        // FUENTE AUTORITATIVA ÚNICA del plan facturado: el price del objeto VIVO. Ni
        // la metadata ni el plan de la fila local se usan como fuente ni como
        // fallback: si el local contradice a Stripe (o es legacy/desconocido), manda
        // Stripe y la fila se corrige. Si el price no se resuelve, el evento NO se
        // aplica —sin mutación ni ledger— y queda reintentable.
        $derivedPlan = $this->resolvePlanOrFail($stripeSub, $subId, $sub?->user_id ?? 0, $identity['event_id']);

        // ASOCIACIÓN: la factura, la suscripción viva y el usuario deben pertenecer al
        // MISMO customer. Ante cualquier contradicción no se muta ni se contabiliza
        // nada (la metadata por sí sola nunca puede atribuir ingreso a otro usuario).
        if (! $this->invoiceAssociationIsConsistent($invoice, $stripeSub, $sub, $meta, $identity['event_id'])) {
            return;
        }

        $userId = $sub?->user_id ?? (int) ($meta['charbook_user_id'] ?? 0);
        $plan = $derivedPlan;

        $periodEnd = $this->subscriptionPeriodEnd($stripeSub);

        // STATUS VIVO: pagar una factura no implica que la suscripción esté activa.
        // Un invoice tardío de una suscripción canceled/paused/unpaid/incomplete no
        // puede reactivar el acceso, y la prioridad se calcula con ese status real.
        $status = $this->normalizeSubscriptionStatus((string) $stripeSub->status);
        $cancelAtPeriodEnd = (bool) $stripeSub->cancel_at_period_end;
        $priority = $this->subscriptionEventPriority($event->type, $status, $cancelAtPeriodEnd);
        $existingRevenue = $this->findInvoiceRevenue($invoiceId);

        // Factura YA contabilizada: es una reentrega. No puede volver a mutar el
        // estado (un invoice repetido no reactiva una suscripción past_due/canceled)
        // ni duplicar el ingreso.
        if ($existingRevenue) {
            Log::channel('payments')->info('[stripe] invoice.paid ya contabilizado; no se muta.', [
                'stripe_event_id' => $identity['event_id'],
                'stripe_invoice_id' => $invoiceId,
                'code' => 'duplicate',
            ]);

            return;
        }

        // UNA SOLA transacción (con o sin fila local): lock marcador → lock
        // Subscription → guards → estado + tier + marcador + revenue. Si el ledger
        // falla, todo se revierte junto.
        $result = $this->runOrderedSubscriptionEvent(
            $event,
            $identity,
            $subId,
            $priority,
            $periodEnd,
            function (?Subscription $existing) use ($subId, $userId, $derivedPlan, $status, $periodEnd, $cancelAtPeriodEnd, $event, $identity, $priority): void {
                if ($userId <= 0) {
                    return; // sin usuario resoluble no se crea ni se toca la fila
                }

                // REVALIDACIÓN bajo lock: la lectura previa (sin lock) no es la
                // autoridad. Si la fila bloqueada pertenece ahora a otro usuario, no
                // se muta ni se contabiliza (la asociación cambió durante la espera).
                if ($existing && $existing->user_id !== $userId) {
                    Log::channel('payments')->warning('[stripe] la fila bloqueada pertenece a otro usuario: no se muta.', [
                        'stripe_event_id' => $identity['event_id'],
                        'code' => 'association_mismatch',
                    ]);

                    throw new StripeAssociationMismatch('La suscripción bloqueada pertenece a otro usuario.');
                }

                $state = [
                    'user_id' => $userId,
                    'plan' => $derivedPlan,
                    'status' => $status,
                    'current_period_end' => $periodEnd ? now()->createFromTimestamp($periodEnd) : null,
                    'cancel_at_period_end' => $cancelAtPeriodEnd,
                    'stripe_last_event_created' => $identity['event_created'],
                    'stripe_last_event_priority' => $priority,
                    'stripe_last_event_id' => $identity['event_id'],
                ];

                $existing
                    ? $existing->update($state)
                    : Subscription::create($state + ['stripe_subscription_id' => $subId]);

                $this->syncUserTier(User::find($userId));
            },
            function (string $stateResult) use (
                $event, $identity, $invoice, $invoiceId, $subId, $userId, $plan, $amountPaid, $priority, $revenueEligible, $existingRevenue
            ): void {
                // Ledger en la MISMA transacción que el estado. Nunca se llega aquí
                // con identidad inválida o timestamp ausente (el núcleo corta antes).
                $this->recordInvoiceRevenue(
                    $identity['event_id'], $invoice, $invoiceId, $subId, $userId, $plan,
                    $amountPaid, $identity['event_created'], $priority, $stateResult,
                    $revenueEligible, $existingRevenue,
                );
            },
            // Dedupe por factura DENTRO de la transacción y ANTES de mutar: dos
            // event IDs distintos para la misma invoice no pueden tocar el estado.
            $invoiceId,
            createsRow: true,
        );

        if (in_array($result, ['stale', 'missing_provider_timestamp', 'invalid_provider_event'], true)) {
            Log::channel('payments')->info(
                '[stripe] estado de invoice.paid ignorado por ordenamiento seguro.',
                [
                    'stripe_event_id' => $identity['event_id'],
                    'stripe_invoice_id' => $invoiceId,
                    'stripe_subscription_id' => (string) $subId,
                    'ordering' => $result === 'stale' ? 'ignored_stale' : $result,
                ],
            );
        }
    }

    private function recordInvoiceRevenue(
        string $eventId,
        object $invoice,
        string $invoiceId,
        string $subId,
        int $userId,
        string $plan,
        int $amountPaid,
        int $eventCreated,
        ?int $priority,
        string $stateResult,
        bool $revenueEligible,
        ?RevenueEvent $existingRevenue = null,
    ): string {
        if (! $revenueEligible) {
            return 'ignored_invalid_or_zero_amount';
        }

        $existingRevenue ??= $this->findInvoiceRevenue($invoiceId);
        if ($existingRevenue) {
            return 'duplicate_invoice';
        }

        $revenue = RevenueEvent::firstOrCreate(
            ['stripe_invoice_id' => $invoiceId],
            [
                // Helper estricto compartido: un plan fuera de premium/premium_plus
                // aborta de forma reintentable en vez de caer a subscription_premium.
                'category' => $this->subscriptionRevenueCategory($plan),
                'gross_usd' => $amountPaid / 100,
                'platform_usd' => $amountPaid / 100, // el fund se descuenta en la distribución mensual
                'user_id' => $userId ?: null,
                'stripe_event_id' => $eventId,
                'stripe_object_id' => $invoiceId,
                'meta' => [
                    'subscription' => $subId,
                    'plan' => $plan,
                    'invoice_id' => $invoiceId,
                    'payment_intent_id' => $this->stripeReferenceId($invoice->payment_intent ?? null),
                    'charge_id' => $this->stripeReferenceId($invoice->charge ?? null),
                    'event_created' => $eventCreated,
                    'event_priority' => $priority,
                    // Vocabulario estable del ledger: el núcleo devuelve 'synced',
                    // que aquí conserva su etiqueta contable histórica 'applied'.
                    'ordering' => match ($stateResult) {
                        'stale' => 'ignored_stale',
                        'synced' => 'applied',
                        default => $stateResult,
                    },
                ],
            ],
        );

        if ($revenue->wasRecentlyCreated && $plan === 'premium_plus' && $userId > 0) {
            $this->grantPlusMonthlyCoins($userId, $invoice, $invoiceId, $subId);
        }

        return $revenue->wasRecentlyCreated ? 'recorded' : 'duplicate_invoice';
    }

    private function grantPlusMonthlyCoins(int $userId, object $invoice, string $invoiceId, string $subId): void
    {
        $coins = (int) PlatformSettings::get('subs.plus_monthly_coins');
        if ($coins <= 0) {
            return;
        }

        $reason = $invoice->billing_reason ?? null;
        if (is_string($reason) && ! in_array($reason, ['subscription_create', 'subscription_cycle'], true)) {
            return;
        }

        $this->wallets->move(
            $userId,
            'reward',
            $coins,
            WalletService::PLAN_BONUS_TYPE,
            'plus_bonus:'.$invoiceId,
            ['invoice' => $invoiceId, 'subscription' => $subId, 'plan' => 'premium_plus'],
        );
    }

    private function reversePlanBonus(int $userId, ?string $invoiceId, string $eventId, string $kind): void
    {
        if ($userId <= 0 || ! $invoiceId) {
            return;
        }

        $grant = CoinTransaction::query()
            ->where('idempotency_key', 'plus_bonus:'.$invoiceId)
            ->where('user_id', $userId)
            ->where('type', WalletService::PLAN_BONUS_TYPE)
            ->first();

        if (! $grant || (int) $grant->amount <= 0) {
            return;
        }

        $this->wallets->reverse($userId, 'reward', (int) $grant->amount, 'refund', 'plus_bonus_reversal:'.$invoiceId, [
            'invoice' => $invoiceId,
            'reason' => $kind,
            'stripe_event_id' => $eventId,
            'plan_bonus' => true,
        ]);
    }

    public function upcomingRenewalAmount(string $stripeSubscriptionId): ?float
    {
        try {
            $preview = $this->stripe()->invoices->createPreview(['subscription' => $stripeSubscriptionId]);
        } catch (\Throwable $e) {
            Log::channel('payments')->info('[billing] No se pudo calcular el monto de la próxima renovación; se usa el precio del plan.', [
                'error' => $e::class,
            ]);

            return null;
        }

        $currency = strtolower((string) ($preview->currency ?? ''));
        $amount = (int) ($preview->amount_due ?? 0);

        return $currency === StripeCoinPurchase::CURRENCY && $amount > 0 ? $amount / 100 : null;
    }

    private function findInvoiceRevenue(string $invoiceId): ?RevenueEvent
    {
        return RevenueEvent::query()
            ->where(function ($query) use ($invoiceId) {
                $query->where('stripe_invoice_id', $invoiceId)
                    ->orWhere(function ($legacy) use ($invoiceId) {
                        $legacy->whereNull('stripe_invoice_id')
                            ->where('stripe_object_id', $invoiceId)
                            ->whereIn('category', ['subscription_premium', 'subscription_plus']);
                    });
            })
            ->first();
    }

    private function stripeReferenceId(mixed $reference): ?string
    {
        $id = is_string($reference)
            ? $reference
            : (is_object($reference) ? ($reference->id ?? null) : null);

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }

    /**
     * Fin del periodo actual de una suscripción, en cualquier versión de la API.
     *
     * Desde 2025-03-31.basil (y en la 2026-05-27.dahlia que fija stripe-php v20)
     * la Subscription ya no trae `current_period_end`: vive en cada item. Si el
     * objeto aún lo trae (versión antigua), manda ese valor. Con varios items se
     * toma el fin MÁS TEMPRANO: el acceso nunca se extiende más allá de lo que
     * cubre cada item. isset() evita el "Stripe Notice: Undefined property".
     */
    private function subscriptionPeriodEnd(object $stripeSub): ?int
    {
        if (isset($stripeSub->current_period_end)) {
            $legacy = (int) $stripeSub->current_period_end;

            return $legacy > 0 ? $legacy : null;
        }

        $items = $stripeSub->items->data ?? [];
        if (! is_iterable($items)) {
            return null;
        }

        $ends = [];
        foreach ($items as $item) {
            $end = isset($item->current_period_end) ? (int) $item->current_period_end : 0;
            if ($end > 0) {
                $ends[] = $end;
            }
        }

        return $ends === [] ? null : min($ends);
    }

    /**
     * Suscripción a la que pertenece una factura, en cualquier versión de la API.
     * Desde basil vive en `parent.subscription_details.subscription`; antes, en
     * `invoice.subscription`. Devuelve el valor crudo: el llamador lo valida.
     */
    private function invoiceSubscriptionReference(object $invoice): mixed
    {
        return $invoice->parent->subscription_details->subscription
            ?? $invoice->subscription
            ?? null;
    }

    /**
     * customer.subscription.created/updated/deleted.
     *
     * Delega TODO el ordenamiento en el núcleo común: no tiene transacción, ni locks,
     * ni comparación, ni casts de identidad propios. Aquí solo se extraen los datos
     * del evento, se normaliza el status, se calcula la prioridad y se prepara el
     * callback de mutación.
     */
    private function onSubscriptionChanged(\Stripe\Event $event, array $identity): void
    {
        $stripeSub = $event->data->object;

        // El ID de suscripción se valida ANTES del marcador y de la transacción.
        $subId = $this->validatedStripeSubscriptionId($stripeSub->id ?? null);
        if ($subId === null) {
            return;
        }

        $status = $this->normalizeSubscriptionStatus((string) $stripeSub->status);
        $cancelAtPeriodEnd = (bool) $stripeSub->cancel_at_period_end;
        $periodEnd = $this->subscriptionPeriodEnd($stripeSub);
        $priority = $this->subscriptionEventPriority($event->type, $status, $cancelAtPeriodEnd);

        $result = $this->runOrderedSubscriptionEvent(
            $event,
            $identity,
            $subId,
            $priority,
            $periodEnd,
            function (?Subscription $sub) use ($event, $identity, $status, $cancelAtPeriodEnd, $periodEnd, $priority): void {
                if (! $sub) {
                    // Sin fila local no se crea ninguna: el evento no trae usuario ni
                    // plan verificables (una cancelación, menos aún). El marcador ya
                    // conserva el ordenamiento (marker_only).
                    return;
                }

                $sub->update([
                    'status' => $status,
                    'cancel_at_period_end' => $cancelAtPeriodEnd,
                    'current_period_end' => $periodEnd ? now()->createFromTimestamp($periodEnd) : null,
                    'stripe_last_event_created' => $identity['event_created'],
                    'stripe_last_event_priority' => $priority,
                    'stripe_last_event_id' => $identity['event_id'],
                ]);

                $this->syncUserTier($sub->user);
                $this->recordSubscriptionEvent($event, $identity['event_id'], $sub, $status, $identity['event_created'], $priority, 'applied');
            },
            function (string $result) use ($event, $identity, $subId, $status, $priority): void {
                // Traza contable de un evento deliberadamente ignorado (dentro de la
                // misma transacción). Solo cuando existe fila local: sin ella el
                // marcador ya deja constancia (marker_only).
                if ($result !== 'stale') {
                    return;
                }

                $sub = Subscription::where('stripe_subscription_id', $subId)->first();
                if ($sub) {
                    $this->recordSubscriptionEvent($event, $identity['event_id'], $sub, $status, $identity['event_created'], $priority, 'ignored_stale');
                }
            },
        );

        if (in_array($result, ['stale', 'missing_provider_timestamp', 'invalid_provider_event'], true)) {
            Log::channel('payments')->info('[stripe] evento de suscripcion ignorado por ordenamiento seguro.', [
                'stripe_event_id' => $identity['event_id'],
                'stripe_subscription_id' => $subId,
                'event_created' => $identity['event_created'],
                'reason' => $result,
            ]);
        }
    }

    /**
     * Estado canónico ÚNICO para todas las rutas (checkout, invoice, subscription).
     * Solo `active` concede entitlement; el resto se PRESERVA tal cual en vez de
     * colapsarse a `canceled`, que borraba información operativa legítima
     * (unpaid/incomplete/paused no son lo mismo que una cancelación). Un estado
     * desconocido cae fail-closed a `canceled`: no concede y mantiene el dominio de
     * la columna acotado.
     */
    private function normalizeSubscriptionStatus(string $status): string
    {
        return match ($status) {
            'active', 'trialing' => 'active',
            'past_due' => 'past_due',
            'unpaid' => 'unpaid',
            'incomplete' => 'incomplete',
            'incomplete_expired' => 'incomplete_expired',
            'paused' => 'paused',
            'canceled', 'cancelled' => 'canceled',
            default => 'canceled',
        };
    }

    /**
     * Desempate fail-closed para eventos con el mismo segundo de Stripe:
     * estados sin acceso ganan a estados con acceso, una cancelacion programada
     * gana a su ausencia y deleted gana a updated/created.
     */
    private function subscriptionEventPriority(
        string $eventType,
        string $status,
        bool $cancelAtPeriodEnd,
    ): int {
        // Fail-closed por clase de entitlement: 'active' (concede) es el MENOS
        // prioritario; past_due conserva su escalón intermedio histórico; cualquier
        // otro estado sin entitlement (canceled, unpaid, incomplete,
        // incomplete_expired, paused, desconocido) gana los empates.
        $statusPriority = match ($status) {
            'active' => 100,
            'past_due' => 200,
            default => 300,
        };
        $cancelPriority = $cancelAtPeriodEnd ? 10 : 0;
        // checkout.session.completed es la señal de MENOR autoridad: nunca desplaza a
        // un deleted/updated del mismo segundo (cae en el default, igual que
        // invoice.paid y subscription.created).
        $typePriority = match ($eventType) {
            'customer.subscription.deleted' => 3,
            'customer.subscription.updated' => 2,
            default => 1,
        };

        return $statusPriority + $cancelPriority + $typePriority;
    }

    /**
     * ¿La prioridad es de un estado que concede acceso? Sigue la escala de
     * subscriptionEventPriority: active = 100 (+10 cancelación programada, +1..3
     * por tipo); past_due = 200 y el resto ≥ 300 no conceden.
     */
    private function grantsAccessPriority(?int $priority): bool
    {
        return $priority !== null && $priority >= 100 && $priority < 200;
    }

    private function subscriptionEventShouldApply(
        Subscription $sub,
        int $eventCreated,
        int $priority,
        string $eventId,
        ?int $periodEnd,
    ): bool {
        return $this->eventSupersedes(
            $sub->stripe_last_event_created,
            $sub->stripe_last_event_priority,
            $sub->current_period_end?->getTimestamp(),
            $sub->stripe_last_event_id,
            $eventCreated,
            $priority,
            $periodEnd,
            $eventId,
        );
    }

    /**
     * Comparador ÚNICO de ordenamiento (lo usan el marcador canónico y las columnas
     * de compatibilidad de `subscriptions`).
     *
     * Política:
     *   1. timestamp mayor → aplica; menor → stale;
     *   2. a igual timestamp, prioridad mayor → aplica; menor → stale;
     *   3. a igual timestamp y prioridad, el periodo NUNCA se acorta: un
     *      current_period_end menor es stale y uno mayor aplica (antes ganaba el más
     *      corto, lo que podía recortar una suscripción válida). Una revocación real
     *      llega con prioridad mayor, así que sigue pudiendo acortar por el paso 2;
     *   4. a igualdad total, desempate determinista por event.id — que solo aporta un
     *      orden estable, nunca cronología.
     */
    private function eventSupersedes(
        ?int $lastCreated,
        ?int $lastPriority,
        ?int $lastPeriodEnd,
        ?string $lastEventId,
        int $eventCreated,
        int $priority,
        ?int $periodEnd,
        string $eventId,
    ): bool {
        if ($lastCreated === null) {
            return true;
        }
        if ($eventCreated !== $lastCreated) {
            return $eventCreated > $lastCreated;
        }

        if ($lastPriority === null || $priority !== $lastPriority) {
            return $lastPriority === null || $priority > $lastPriority;
        }

        // Periodo desconocido = 0: nunca desplaza a un periodo conocido.
        $stored = $lastPeriodEnd ?? 0;
        $candidate = $periodEnd ?? 0;
        if ($candidate !== $stored) {
            return $candidate > $stored;
        }

        return strcmp($eventId, (string) $lastEventId) > 0;
    }

    /**
     * NÚCLEO ORDENADO ÚNICO por el que pasan checkout.session.completed,
     * invoice.paid y customer.subscription.*.
     *
     * 1. Exige event.created válido: ningún evento sin timestamp del proveedor puede
     *    crear una fila ni conceder entitlement (política idéntica exista o no la
     *    fila local).
     * 2. Garantiza el marcador canónico FUERA de la transacción (insertOrIgnore, sin
     *    excepción ⇒ nunca se consulta en una transacción PostgreSQL abortada).
     * 3. Dentro de la transacción bloquea el MARCADOR (mutex por suscripción: dos
     *    workers de la misma suscripción se serializan, así que la creación de la
     *    fila no puede colisionar) y también la Subscription si existe.
     * 4. Decide con el comparador canónico y solo entonces muta. Excepción acotada:
     *    sin fila local, un evento que la crea ($createsRow) la materializa aunque
     *    no supere a un marcador de clase activa (ver abajo); el marcador no retrocede.
     * 5. El marcador y el ledger se confirman en la MISMA transacción que el estado.
     *
     * @param  callable  $apply  fn(?Subscription $sub): void — muta cuando el evento aplica
     * @param  ?callable  $onResult  fn(string $result): void — ledger, dentro de la transacción
     * @param  bool  $createsRow  checkout/invoice.paid: escriben el estado VIVO y pueden crear la fila
     * @return string synced | stale | missing_provider_timestamp
     */
    private function runOrderedSubscriptionEvent(
        \Stripe\Event $event,
        array $identity,
        string $stripeSubId,
        int $priority,
        ?int $periodEnd,
        callable $apply,
        ?callable $onResult = null,
        ?string $invoiceId = null,
        bool $createsRow = false,
    ): string {
        $eventId = $identity['event_id'];
        $eventCreated = $identity['event_created'];

        $this->ensureSubscriptionMarker($stripeSubId);

        // Punto de extensión NO-OP en producción. Existe solo para que las pruebas
        // deterministas puedan alterar el estado EXACTAMENTE entre las lecturas
        // previas (sin lock) y la lectura bloqueada, sin debilitar ninguna lógica.
        $this->beforeOrderedTransaction($stripeSubId);

        try {
            return DB::transaction(function () use (
                $event, $eventId, $stripeSubId, $priority, $periodEnd, $eventCreated, $apply, $onResult, $invoiceId, $createsRow
            ): string {
                // ORDEN ÚNICO DE LOCKS: 1) marcador → 2) Subscription. Nunca a la
                // inversa (evita deadlocks entre flujos concurrentes).
                $marker = StripeSubscriptionEventMarker::where('stripe_subscription_id', $stripeSubId)
                    ->lockForUpdate()
                    ->first();

                if (! $marker) {
                    // ensureSubscriptionMarker debía haberlo creado: si no está, se
                    // falla explícitamente en vez de continuar con null.
                    throw new \RuntimeException('No se pudo garantizar el marcador de ordenamiento de Stripe.');
                }

                $sub = Subscription::where('stripe_subscription_id', $stripeSubId)
                    ->lockForUpdate()
                    ->first();

                // Siembra legacy BAJO LOCK: un marcador aún sin autoridad hereda el
                // ordenamiento de la fila existente (nunca degrada uno más nuevo).
                $this->seedMarkerFromLegacyRow($marker, $sub);

                // Dedupe bajo lock: si otro worker ya aplicó este event.id, se sale
                // sin segunda mutación, sin segundo tier y sin segundo ledger.
                if ($this->ledgerHasEvent($eventId)) {
                    return 'duplicate';
                }

                // Dedupe por FACTURA antes de mutar: dos event IDs distintos para la
                // misma stripe_invoice_id pasan el guard exterior, pero el segundo no
                // puede tocar estado, tier ni marcador.
                if ($invoiceId !== null && $this->findInvoiceRevenue($invoiceId)) {
                    return 'duplicate_invoice';
                }

                $applies = $this->eventSupersedes(
                    $marker->last_event_created,
                    $marker->last_event_priority,
                    $marker->last_current_period_end,
                    $marker->last_event_id,
                    $eventCreated,
                    $priority,
                    $periodEnd,
                    $eventId,
                );

                $result = 'stale';

                // MATERIALIZACIÓN: un customer.subscription.created/updated que llega
                // primero (mismo segundo con event.id mayor, o más nuevo) no tiene fila
                // que crear y solo avanza el marcador. Si eso bloqueara al checkout o al
                // invoice.paid, el usuario pagaría sin recibir Premium. Sin fila local,
                // estos eventos —que escriben el estado VIVO de Stripe— la crean SOLO si
                // marcador y evento son de clase activa: el acceso resultante es el que
                // ya dice el marcador y nunca se revive una cancelación ni un impago.
                $materializes = ! $applies
                    && $createsRow
                    && $sub === null
                    && $this->grantsAccessPriority($marker->last_event_priority)
                    && $this->grantsAccessPriority($priority);

                if ($applies) {
                    $apply($sub);

                    // El marcador canónico avanza SIEMPRE que el evento se aplica,
                    // exista o no fila local (una cancelación temprana queda
                    // registrada y bloquea a un checkout posterior más antiguo).
                    $marker->update([
                        'last_event_created' => $eventCreated,
                        'last_event_priority' => $priority,
                        'last_event_id' => $eventId,
                        'last_event_type' => (string) $event->type,
                        'last_current_period_end' => $periodEnd,
                    ]);

                    $result = 'synced';
                } elseif ($materializes) {
                    $apply(null);

                    // El marcador NO retrocede, y la fila nueva hereda su ordenamiento:
                    // las columnas de compatibilidad siguen sincronizadas con él.
                    $created = Subscription::where('stripe_subscription_id', $stripeSubId)->update([
                        'stripe_last_event_created' => $marker->last_event_created,
                        'stripe_last_event_priority' => $marker->last_event_priority,
                        'stripe_last_event_id' => $marker->last_event_id,
                    ]) > 0;

                    Log::channel('payments')->info('[stripe] fila materializada bajo un marcador activo sin fila local.', [
                        'stripe_event_id' => $eventId,
                        'stripe_subscription_id' => $stripeSubId,
                        'marker_event_id' => $marker->last_event_id,
                        'row_created' => $created,
                        'code' => 'materialized_under_active_marker',
                    ]);

                    $result = 'synced';
                }

                if ($onResult) {
                    $onResult($result);
                }

                return $result;
            });
        } catch (QueryException $e) {
            // Un 23505 del ledger aborta TODA la transacción (rollback completo). Ya
            // fuera de ella —nunca dentro— se confirma si el evento estaba procesado.
            if (! $this->isUniqueViolation($e)) {
                throw $e; // 40P01, 23502, 08006… se propagan sin ocultarse
            }

            if ($this->ledgerHasEvent($eventId)) {
                Log::channel('payments')->info('[stripe] evento ya procesado por otra entrega concurrente.', [
                    'stripe_event_id' => $eventId,
                    'code' => 'duplicate',
                ]);

                return 'duplicate';
            }

            throw $e;
        } catch (StripeAssociationMismatch $e) {
            // La transacción ya revirtió por completo. Es un evento NO aplicable, no
            // un fallo del servidor: resultado estable y 2xx (no 500 ni reintento
            // infinito). Otras excepciones siguen propagándose.
            Log::channel('payments')->warning('[stripe] asociación contradictoria bajo lock: evento no aplicado.', [
                'stripe_event_id' => $eventId,
                'code' => 'association_mismatch',
            ]);

            return 'association_mismatch';
        }
    }

    /**
     * ¿El ledger ya contiene este event.id? Punto ÚNICO de consulta (guard interno y
     * recuperación posterior a un 23505). Aislado como seam para poder simular en
     * tests una inserción concurrente sin debilitar la lógica de producción.
     */
    protected function ledgerHasEvent(string $eventId): bool
    {
        return RevenueEvent::where('stripe_event_id', $eventId)->exists();
    }

    /** Hook vacío: ver runOrderedSubscriptionEvent. No hace nada en producción. */
    protected function beforeOrderedTransaction(string $stripeSubId): void {}

    /**
     * Identidad del evento validada ESTRICTAMENTE (sin coerciones): `event.id` string
     * no vacío y de longitud razonable, `event.created` entero real > 0 (ni float, ni
     * bool, ni string numérico) y `stripe_subscription_id` string no vacío. Un evento
     * que no la cumple no puede mutar, marcar ni contabilizar nada.
     *
     * @return array{0:string,1:int}|null [eventId, eventCreated] o null si es inválido
     */
    private function validatedEventIdentity(\Stripe\Event $event): ?array
    {
        $id = $event->id ?? null;
        if (! is_string($id)) {
            return $this->denyInvalidIdentity('invalid_event_id');
        }

        $id = trim($id);

        // Vacío, excesivo o PURAMENTE NUMÉRICO. Un id como "123456" o "000001" no lo
        // genera Stripe (sus ids llevan prefijo, p. ej. evt_...) y no puede llegar al
        // guard global, a una consulta, al marcador, al ledger ni a un log. Se
        // comprueba sobre el string ya recortado y sin convertirlo a entero.
        if ($id === '' || strlen($id) > 120 || ctype_digit($id)) {
            return $this->denyInvalidIdentity('invalid_event_id');
        }

        // Entero REAL: sin coerciones. Rechaza float, bool, string numérico, string
        // vacío, texto, array, objeto, null, cero y negativos.
        $created = $event->created ?? null;
        if (is_bool($created) || ! is_int($created) || $created <= 0) {
            return $this->denyInvalidIdentity('invalid_event_created');
        }

        // El ID NORMALIZADO (recortado) es la única representación usada después:
        // guards, marcador, ledger, columnas legacy, desempates y logs.
        return ['event_id' => trim($id), 'event_created' => $created];
    }

    /**
     * ID de suscripción de Stripe validado. Se comprueba ANTES de cualquier retrieve,
     * marcador, transacción o contabilización.
     */
    private function validatedStripeSubscriptionId(mixed $stripeSubId): ?string
    {
        if (! is_string($stripeSubId)) {
            $this->denyInvalidIdentity('invalid_subscription_id_type');

            return null;
        }

        $trimmed = trim($stripeSubId);
        if ($trimmed === '' || strlen($trimmed) > 120) {
            $this->denyInvalidIdentity('invalid_subscription_id');

            return null;
        }

        return $trimmed;
    }

    private function denyInvalidIdentity(string $reason): ?array
    {
        Log::channel('payments')->warning('[stripe] identidad de evento inválida: no se aplica ni se contabiliza.', [
            'reason' => $reason,
            'code' => 'invalid_provider_event',
        ]);

        return null;
    }

    /**
     * Marcador sin autoridad todavía + fila legacy con marcadores válidos → hereda su
     * ordenamiento. Nunca degrada un marcador que ya contiene un evento.
     */
    private function seedMarkerFromLegacyRow(StripeSubscriptionEventMarker $marker, ?Subscription $sub): void
    {
        if ($marker->last_event_created !== null || ! $sub || $sub->stripe_last_event_created === null) {
            return;
        }

        $marker->update([
            'last_event_created' => $sub->stripe_last_event_created,
            'last_event_priority' => $sub->stripe_last_event_priority,
            'last_event_id' => $sub->stripe_last_event_id,
            'last_current_period_end' => $sub->current_period_end?->getTimestamp(),
        ]);
    }

    /**
     * ¿Es una violación de unicidad de PostgreSQL/SQLite? Se clasifica EXACTAMENTE
     * por SQLSTATE 23505 (PostgreSQL) o el equivalente de SQLite; cualquier otro
     * error de base se propaga sin ocultarse.
     */
    private function isUniqueViolation(QueryException $e): bool
    {
        // PDO expone el SQLSTATE como string, pero se compara de forma robusta.
        if ((string) $e->getCode() === '23505') {
            return true;
        }

        // SQLite (tests) no usa SQLSTATE 23505 para UNIQUE.
        return str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }

    /**
     * Garantiza que exista el marcador canónico ANTES de abrir la transacción de
     * decisión. Se usa insertOrIgnore (ON CONFLICT DO NOTHING): no lanza excepción,
     * así que jamás se consulta dentro de una transacción PostgreSQL abortada.
     *
     * Filas legacy: si ya existe una `subscriptions` con marcadores, el marcador se
     * inicializa CON esos valores para no perder el ordenamiento previo.
     */
    private function ensureSubscriptionMarker(string $stripeSubId): void
    {
        $legacy = Subscription::where('stripe_subscription_id', $stripeSubId)
            ->first(['stripe_last_event_created', 'stripe_last_event_priority', 'stripe_last_event_id', 'current_period_end']);

        StripeSubscriptionEventMarker::query()->insertOrIgnore([
            'stripe_subscription_id' => $stripeSubId,
            'last_event_created' => $legacy?->stripe_last_event_created,
            'last_event_priority' => $legacy?->stripe_last_event_priority,
            'last_event_id' => $legacy?->stripe_last_event_id,
            'last_current_period_end' => $legacy?->current_period_end?->getTimestamp(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // insertOrIgnore silencia también fallos no-unique: se CONFIRMA que el
        // marcador existe en vez de continuar y descubrirlo dentro del lock.
        if (! StripeSubscriptionEventMarker::where('stripe_subscription_id', $stripeSubId)->exists()) {
            throw new \RuntimeException('No se pudo crear el marcador de ordenamiento de Stripe.');
        }
    }

    private function recordSubscriptionEvent(
        \Stripe\Event $event,
        string $eventId,
        Subscription $sub,
        string $status,
        int $eventCreated,
        int $priority,
        string $orderingResult,
    ): void {
        RevenueEvent::create([
            'category' => 'other',
            'user_id' => $sub->user_id,
            'stripe_event_id' => $eventId,
            'stripe_object_id' => $sub->stripe_subscription_id,
            'meta' => [
                'type' => $event->type,
                'status' => $status,
                'event_created' => $eventCreated,
                'event_priority' => $priority,
                'ordering' => $orderingResult,
            ],
        ]);
    }

    /**
     * refund.created — FUENTE CANÓNICA de cada reversión individual.
     *
     * `refund.amount` es el importe de ESE refund (incremental), y `refund.id` es su
     * identidad financiera durable.
     */
    private function onRefundCreated(\Stripe\Event $event, array $identity): void
    {
        $refund = $event->data->object;
        $refundId = $this->stripeReferenceId($refund);
        $chargeId = $this->stripeReferenceId($refund->charge ?? null);

        if (! $refundId || ! $chargeId) {
            Log::channel('payments')->warning('[stripe] refund.created sin refund/charge: no se revierte.', [
                'stripe_event_id' => $identity['event_id'],
                'code' => 'not_applicable',
            ]);

            return;
        }

        // El cargo se recupera ANTES de la transacción; un fallo del proveedor sube y
        // el webhook responde 500 (reintentable) sin efectos parciales.
        $charge = $this->stripe()->charges->retrieve($chargeId);

        $this->applyReversal(
            $identity['event_id'], 'refund', 'refund_object', $refundId,
            $chargeId, $charge, (int) ($refund->amount ?? 0),
        );
    }

    /**
     * charge.refunded — señal ACUMULATIVA (compatibilidad/reconciliación).
     *
     * `charge.amount_refunded` es el total reembolsado del cargo, NO el importe de un
     * refund individual: se trata como objetivo ACUMULADO. Si los refunds ya se
     * procesaron vía refund.created, el delta efectivo es cero y no se contabiliza
     * otra vez. Identidad financiera: el propio charge (un cargo tiene un único total
     * reembolsado), lo que evita aplicar dos veces el mismo acumulado.
     */
    private function onRefund(\Stripe\Event $event, array $identity): void
    {
        $charge = $event->data->object;
        $chargeId = $this->stripeReferenceId($charge);

        if (! $chargeId) {
            return;
        }

        $this->applyReversal(
            $identity['event_id'], 'refund', 'refund_checkpoint', "charge_total:{$chargeId}",
            $chargeId, $charge, (int) ($charge->amount_refunded ?? 0), // ACUMULADO, no incremento
        );
    }

    /**
     * Puerta ÚNICA de toda reversión. Nada se escribe hasta que el cargo queda atado a
     * una COMPRA LOCAL INMUTABLE (o, para suscripciones, a una correlación válida).
     *
     * @param  object  $charge  objeto Charge de Stripe (recuperado o del propio evento)
     * @param  int  $requestedCents  importe del objeto, o acumulado si es checkpoint
     */
    private function applyReversal(
        string $eventId,
        string $kind,
        string $channel,
        string $reversalObjectId,
        string $chargeId,
        object $charge,
        int $requestedCents,
    ): void {
        // (1) Importe inválido: no se consume la identidad financiera, así que un
        // reenvío posterior con importe correcto SÍ podrá aplicarse.
        if ($requestedCents <= 0) {
            Log::channel('payments')->warning('[stripe] importe de reversión no positivo: evento inválido.', [
                'stripe_event_id' => $eventId,
                'kind' => $kind,
                'requested_amount_cents' => $requestedCents,
                'code' => 'invalid_provider_event',
            ]);

            return;
        }

        // (2) Vinculación con la compra inmutable. Resuelve ANTES de abrir el agregado.
        $binding = $this->resolveChargeBinding($charge, $chargeId, $eventId);

        if ($binding['outcome'] === 'foreign') {
            // Ni compra local ni marcadores ni correlación: el cargo no es nuestro.
            // NO abre agregado ni consume checkpoint: un refund válido posterior del
            // mismo charge debe poder aplicarse íntegro.
            Log::channel('payments')->info('[stripe] cargo ajeno a CharBook: se ignora sin efectos.', [
                'stripe_event_id' => $eventId,
                'code' => 'ignored_foreign_event',
            ]);

            return;
        }

        if ($binding['outcome'] === 'mismatch') {
            Log::channel('payments')->warning('[stripe] el evento contradice la compra local: sin efectos.', [
                'stripe_event_id' => $eventId,
                'reason' => $binding['reason'],
                'code' => 'association_mismatch',
            ]);

            return; // 2xx estable, cero efectos
        }

        if ($binding['outcome'] === 'reconcile') {
            Log::channel('payments')->warning('[stripe] reversión sin compra local reconciliada.', [
                'stripe_event_id' => $eventId,
                'reason' => $binding['reason'],
                'code' => 'reconciliation_required',
            ]);

            throw new UnresolvedStripePurchase('La reversión requiere reconciliación manual del cargo.');
        }

        $result = $this->reversePurchase($eventId, $kind, $channel, $reversalObjectId, $chargeId, $binding, $requestedCents);

        if ($binding['purchase'] === null && (int) $binding['total_coins'] === 0 && $result !== 'association_mismatch') {
            $this->reversePlanBonus(
                (int) $binding['user_id'],
                $this->stripeReferenceId($charge->invoice ?? null),
                $eventId,
                $kind,
            );
        }
    }

    /**
     * Ata un charge a su compra local inmutable.
     *
     * Prioridad: (1) compra por charge; (2) compra por PaymentIntent, completando el
     * charge de forma idempotente; (3) suscripción correlacionada por metadata;
     * (4) historia financiera sin reconciliar → reconciliación; (5) ajeno.
     *
     * NUNCA se usan `coin_packages.coins`/`bonus_coins` actuales: el catálogo es
     * editable y devolvería lo que el paquete vale HOY, no lo que se acreditó.
     *
     * @return array{outcome:string,reason:string,purchase:?StripeCoinPurchase,user_id:int,
     *               total_coins:int,original_amount_cents:int,currency:string,
     *               coin_package_id:?int,fingerprint:string,bind_charge:bool}
     */
    private function resolveChargeBinding(object $charge, string $chargeId, string $eventId): array
    {
        $meta = $this->chargeMetadata($charge);
        $chargeAmount = (int) ($charge->amount ?? 0);
        $chargeCurrency = is_string($charge->currency ?? null) && $charge->currency !== ''
            ? strtolower($charge->currency)
            : '';
        $paymentIntentId = $this->stripeReferenceId($charge->payment_intent ?? null);

        $markers = $this->charbookMarkers($meta);
        $bindCharge = false;

        $purchase = StripeCoinPurchase::where('stripe_charge_id', $chargeId)->first();

        // Correlación temporal por PaymentIntent: la compra nace en el checkout, cuando
        // el charge todavía no existe. Aquí se completa, nunca se inventa.
        if (! $purchase && $paymentIntentId) {
            $byIntent = StripeCoinPurchase::where('stripe_payment_intent_id', $paymentIntentId)->first();
            if ($byIntent && $byIntent->stripe_charge_id !== null && $byIntent->stripe_charge_id !== $chargeId) {
                return $this->bindingOutcome('mismatch', 'payment_intent_con_otro_charge');
            }
            if ($byIntent) {
                $purchase = $byIntent;
                $bindCharge = true;
            }
        }

        if ($purchase) {
            // La compra manda: importe, moneda, usuario y monedas salen de ella.
            if ($chargeAmount > 0 && (int) $purchase->original_amount_cents !== $chargeAmount) {
                return $this->bindingOutcome('mismatch', 'importe_distinto_de_la_compra');
            }
            if ($chargeCurrency !== '' && strtolower((string) $purchase->currency) !== $chargeCurrency) {
                return $this->bindingOutcome('mismatch', 'moneda_distinta_de_la_compra');
            }
            if ($markers['user_id'] > 0 && $markers['user_id'] !== (int) $purchase->user_id) {
                return $this->bindingOutcome('mismatch', 'usuario_distinto_de_la_compra');
            }
            // El paquete solo se contrasta si la compra conserva cuál fue: su FK es
            // `nullOnDelete`, y borrar el catálogo no puede bloquear un reembolso.
            $historicalPackage = $purchase->historicalPackageId();
            if ($markers['package_id'] > 0 && $historicalPackage !== null && $markers['package_id'] !== $historicalPackage) {
                return $this->bindingOutcome('mismatch', 'paquete_distinto_de_la_compra');
            }
            if ((int) $purchase->total_coins <= 0 || (int) $purchase->original_amount_cents <= 0) {
                return $this->bindingOutcome('reconcile', 'compra_con_snapshot_invalido');
            }

            return [
                'outcome' => 'ok',
                'reason' => '',
                'purchase' => $purchase,
                'user_id' => (int) $purchase->user_id,
                'total_coins' => (int) $purchase->total_coins,
                'original_amount_cents' => (int) $purchase->original_amount_cents,
                'currency' => strtolower((string) $purchase->currency),
                'coin_package_id' => $purchase->coin_package_id === null ? null : (int) $purchase->coin_package_id,
                'historical_package_id' => $historicalPackage,
                'fingerprint' => $purchase->associationFingerprint(),
                'bind_charge' => $bindCharge,
            ];
        }

        // Suscripción: no entrega monedas, así que no hay snapshot de compra. Pero la
        // metadata POR SÍ SOLA no autoriza efectos financieros: hace falta correlación
        // local verificable contra entidades que ya tenemos.
        if ($markers['kind'] === 'subscription') {
            return $this->resolveSubscriptionBinding($charge, $markers, $chargeAmount, $chargeCurrency);
        }

        // Sin compra local: ¿hay marcadores nuestros o historia financiera del cargo?
        if ($markers['any']) {
            return $this->bindingOutcome('reconcile', 'marcadores_sin_compra_local');
        }
        if ($this->chargeHasFinancialHistory($chargeId)) {
            return $this->bindingOutcome('reconcile', 'historia_financiera_sin_compra');
        }

        return $this->bindingOutcome('foreign', 'sin_compra_ni_marcadores');
    }

    /**
     * Reversión de una SUSCRIPCIÓN. `kind=subscription` + `charbook_user_id` en la
     * metadata NO basta: hay que verificar la correlación contra entidades locales.
     *
     * Se exige, con lo que el objeto Charge realmente trae:
     *   1. `charge.customer` presente y correspondiente a un `users.stripe_customer_id`;
     *   2. si la metadata nombra un usuario, debe ser ESE mismo usuario;
     *   3. una `Subscription` local del usuario (conocemos su suscripción);
     *   4. si `charge.invoice` ya dejó un RevenueEvent local, debe ser del mismo usuario;
     *   5. sin `package_id` (contradictorio), con importe positivo y moneda admitida.
     *
     * Si algo contradice → association_mismatch (2xx, cero efectos).
     * Si no puede verificarse → reconciliación fail-closed y reintentable.
     *
     * @param  array{any:bool,kind:string,user_id:int,package_id:int}  $markers
     * @return array<string,mixed>
     */
    private function resolveSubscriptionBinding(
        object $charge, array $markers, int $chargeAmount, string $chargeCurrency
    ): array {
        if ($markers['package_id'] > 0) {
            return $this->bindingOutcome('mismatch', 'suscripcion_con_paquete');
        }

        $customerId = $this->stripeReferenceId($charge->customer ?? null);
        if (! $customerId) {
            return $this->bindingOutcome('reconcile', 'suscripcion_sin_customer');
        }

        $user = User::where('stripe_customer_id', $customerId)->first();
        if (! $user) {
            return $this->bindingOutcome('reconcile', 'customer_sin_usuario_local');
        }

        if ($markers['user_id'] > 0 && $markers['user_id'] !== (int) $user->id) {
            return $this->bindingOutcome('mismatch', 'usuario_distinto_del_customer');
        }

        if (! Subscription::where('user_id', $user->id)->exists()) {
            return $this->bindingOutcome('reconcile', 'sin_suscripcion_local');
        }

        $invoiceId = $this->stripeReferenceId($charge->invoice ?? null);
        if ($invoiceId) {
            $invoiceOwner = RevenueEvent::where('stripe_invoice_id', $invoiceId)->value('user_id');
            if ($invoiceOwner !== null && (int) $invoiceOwner !== (int) $user->id) {
                return $this->bindingOutcome('mismatch', 'invoice_de_otro_usuario');
            }
        }

        if ($chargeAmount <= 0) {
            return $this->bindingOutcome('reconcile', 'suscripcion_sin_importe');
        }
        if ($chargeCurrency !== '' && $chargeCurrency !== StripeCoinPurchase::CURRENCY) {
            return $this->bindingOutcome('mismatch', 'suscripcion_en_otra_moneda');
        }

        return [
            'outcome' => 'ok',
            'reason' => '',
            'purchase' => null,
            'user_id' => (int) $user->id,
            'total_coins' => 0, // una suscripción no devuelve monedas
            'original_amount_cents' => $chargeAmount,
            'currency' => $chargeCurrency ?: StripeCoinPurchase::CURRENCY,
            'coin_package_id' => null,
            'historical_package_id' => null,
            'fingerprint' => StripeCoinPurchase::fingerprintFor(
                null, (int) $user->id, $chargeAmount, $chargeCurrency ?: StripeCoinPurchase::CURRENCY, 0,
            ),
            'bind_charge' => false,
        ];
    }

    /** @return array{outcome:string,reason:string,purchase:null,user_id:int,total_coins:int,original_amount_cents:int,currency:string,coin_package_id:null,fingerprint:string,bind_charge:bool} */
    private function bindingOutcome(string $outcome, string $reason): array
    {
        return [
            'outcome' => $outcome, 'reason' => $reason, 'purchase' => null, 'user_id' => 0,
            'total_coins' => 0, 'original_amount_cents' => 0, 'currency' => '',
            'coin_package_id' => null, 'historical_package_id' => null,
            'fingerprint' => '', 'bind_charge' => false,
        ];
    }

    /**
     * Marcadores de CharBook en la metadata del cargo. Solo sirven para LOCALIZAR y
     * CONTRASTAR: nunca sustituyen a la compra local.
     *
     * @return array{any:bool,kind:string,user_id:int,package_id:int}
     */
    private function charbookMarkers(array $meta): array
    {
        $kind = is_string($meta['kind'] ?? null) ? trim($meta['kind']) : '';
        $rawUser = $meta['charbook_user_id'] ?? null;
        $rawPackage = $meta['package_id'] ?? null;
        $hasUser = is_scalar($rawUser) && trim((string) $rawUser) !== '';
        $hasPackage = is_scalar($rawPackage) && trim((string) $rawPackage) !== '';

        return [
            'any' => $kind !== '' || $hasUser || $hasPackage,
            'kind' => in_array($kind, self::REVERSAL_KINDS, true) ? $kind : '',
            'user_id' => $hasUser && ctype_digit(trim((string) $rawUser)) ? (int) trim((string) $rawUser) : 0,
            'package_id' => $hasPackage && ctype_digit(trim((string) $rawPackage)) ? (int) trim((string) $rawPackage) : 0,
        ];
    }

    /**
     * ¿Este cargo dejó ya rastro financiero (reversiones, eventos contables o
     * movimientos de monedero) sin una compra local que lo respalde?
     *
     * Un `stripe_payment_reversals` vacío NO demuestra que no haya historia: las
     * reversiones anteriores a estas tablas solo dejaron RevenueEvent y CoinTransaction.
     */
    private function chargeHasFinancialHistory(string $chargeId): bool
    {
        return StripePaymentReversal::where('stripe_charge_id', $chargeId)->exists()
            || RevenueEvent::where('meta->charge_id', $chargeId)->exists()
            || CoinTransaction::where('meta->charge', $chargeId)->exists()
            || $this->chargeHasCreatorClawback($chargeId);
    }

    /**
     * Clawbacks de Creator Coins de este cargo. Las filas nuevas llevan el charge en
     * `meta.charge`; las legacy solo se reconocen por la clave durable
     * `clawback:{kind}:{objectId}:{creatorId}`, cuyo objectId es `charge_total:{charge}`
     * en el canal acumulativo.
     */
    private function chargeHasCreatorClawback(string $chargeId): bool
    {
        return CreatorCoinTransaction::where('source', 'clawback')
            ->where(function ($q) use ($chargeId) {
                $q->where('meta->charge', $chargeId)
                    ->orWhere('idempotency_key', 'like', '%charge_total:'.$chargeId.'%');
            })
            ->exists();
    }

    /** Disputa (chargeback): se trata como reversión del cargo asociado. */
    private function onDispute(\Stripe\Event $event, array $identity): void
    {
        $dispute = $event->data->object;
        $amount = (int) ($dispute->amount ?? 0);
        $chargeId = $this->stripeReferenceId($dispute->charge ?? null);

        // El CHARGE REAL es obligatorio: sin él no hay importe original ni metadata
        // validada, así que no puede completarse una reversión. Ya no existe el
        // catch amplio que absorbía cualquier fallo y seguía con dispute.metadata:
        // eso permitía responder 2xx con la reversión incompleta.
        if (! $chargeId) {
            Log::channel('payments')->warning('[stripe] dispute sin charge: requiere reconciliación, no se revierte.', [
                'stripe_event_id' => $identity['event_id'],
                'code' => 'unresolved_purchase_retryable',
            ]);

            throw new UnresolvedStripePurchase('La disputa no referencia ningún charge.');
        }

        // Un fallo temporal (timeout, red, 5xx) sube y el webhook responde 500
        // reintentable, SIN efectos. Un charge inexistente se clasifica aparte.
        try {
            $charge = $this->stripe()->charges->retrieve($chargeId);
        } catch (InvalidRequestException $e) {
            Log::channel('payments')->warning('[stripe] dispute: el charge no existe; requiere reconciliación.', [
                'stripe_event_id' => $identity['event_id'],
                'code' => 'unresolved_purchase_retryable',
                'exception' => $e::class,
            ]);

            throw new UnresolvedStripePurchase('El charge de la disputa no existe en Stripe.');
        }

        $meta = $this->chargeMetadata($charge);

        // La metadata del DISPUTE no decide nada: si contradice a la del charge, se
        // aborta sin efectos financieros (association_mismatch, 2xx).
        $disputeMeta = isset($dispute->metadata)
            ? ($dispute->metadata instanceof \Stripe\StripeObject ? $dispute->metadata->toArray() : (array) $dispute->metadata)
            : [];

        foreach (['charbook_user_id', 'package_id'] as $field) {
            if (isset($disputeMeta[$field], $meta[$field])
                && (string) $disputeMeta[$field] !== (string) $meta[$field]) {
                Log::channel('payments')->warning('[stripe] dispute: la metadata contradice la del charge; sin efectos.', [
                    'stripe_event_id' => $identity['event_id'],
                    'field' => $field,
                    'code' => 'association_mismatch',
                ]);

                return; // 2xx estable, cero efectos
            }
        }

        // `dispute.amount` es el importe que reclama ESTA disputa, NO un objetivo
        // acumulado del cargo. Tratarlo como objetivo hacía que una disputa parcial
        // posterior a un refund no aplicara nada (o aplicara de menos): ahora es
        // INCREMENTAL y el tope 0..100 % lo garantiza el agregado bajo lock.
        $disputeId = $this->stripeReferenceId($dispute) ?? (string) $dispute->id;

        $this->applyReversal(
            $identity['event_id'], 'dispute', 'dispute', $disputeId,
            $chargeId, $charge, $amount, // incremental
        );
    }

    /** Extrae la metadata de un charge como array plano. */
    private function chargeMetadata($charge): array
    {
        if (! isset($charge->metadata)) {
            return [];
        }

        return $charge->metadata instanceof \Stripe\StripeObject
            ? $charge->metadata->toArray()
            : (array) $charge->metadata;
    }

    /**
     * Aplica una reversión (refund o disputa) sobre un cargo, en CENTAVOS ENTEROS.
     *
     * ORDEN ÚNICO DE LOCKS:
     *   1. StripeChargeReversalState por stripe_charge_id  ← exclusión mutua real
     *   2. StripePaymentReversal por (kind, stripe_object_id)
     *   3. wallet del comprador (WalletService)
     *   4. earnings del creador, ordenadas por id (CreatorLedgerService)
     *
     * @param  string  $channel  refund_object | refund_checkpoint | dispute
     * @param  array<string,mixed>  $binding  resultado de resolveChargeBinding (compra inmutable)
     * @param  int  $requestedCents  importe del objeto (incremental) o acumulado del checkpoint
     */
    private function reversePurchase(
        string $eventId,
        string $kind,
        string $channel,
        string $reversalObjectId,
        string $chargeId,
        array $binding,
        int $requestedCents,
    ): string {
        $originalAmountCents = (int) $binding['original_amount_cents'];
        $userId = (int) $binding['user_id'];

        // Sin importe original no hay base aritmética: un cargo de 0 NO es "100 %".
        if ($originalAmountCents <= 0) {
            Log::channel('payments')->warning('[stripe] importe original inválido: no se revierte.', [
                'stripe_event_id' => $eventId,
                'code' => 'provider_event_invalid',
            ]);

            throw new UnresolvedStripePurchase('El cargo original no tiene importe válido.');
        }

        // ANTES de abrir el agregado: si el cargo dejó rastro financiero previo sin
        // estado reconciliado, no se empieza de cero. Un agregado nuevo ignorando la
        // historia permitiría revertir otra vez el 100 %.
        if (! StripeChargeReversalState::where('stripe_charge_id', $chargeId)->exists()
            && $this->chargeHasFinancialHistory($chargeId)) {
            Log::channel('payments')->warning('[stripe] historia de reversión sin estado agregado: reconciliar.', [
                'stripe_event_id' => $eventId,
                'charge' => $chargeId,
                'code' => 'reconciliation_required',
            ]);

            throw new UnresolvedStripePurchase('El cargo tiene historia de reversión sin agregado reconciliado.');
        }

        // La fila agregada debe EXISTIR antes de la transacción: un lockForUpdate
        // sobre un conjunto vacío no protege futuras inserciones.
        $this->ensureChargeState($chargeId, $binding);

        try {
            $result = DB::transaction(function () use (
                $eventId, $kind, $channel, $reversalObjectId, $chargeId, $binding,
                $requestedCents, $originalAmountCents, $userId
            ): string {
                // 1) LOCK AGREGADO: serializa TODAS las reversiones de este cargo.
                $state = StripeChargeReversalState::where('stripe_charge_id', $chargeId)
                    ->lockForUpdate()
                    ->first();

                if (! $state) {
                    throw new \RuntimeException('No se pudo garantizar el estado agregado del cargo.');
                }

                // 1b) Estados LEGACY del commit anterior: sin compra ni huella.
                if ($state->association_fingerprint === null) {
                    $this->adoptLegacyChargeState($state, $binding, $eventId, $chargeId);
                }

                // 1c) HUELLA INMUTABLE: compra, usuario, importe, moneda, monedas y
                // paquete deben coincidir con los del primer evento. Ya no se conserva
                // en silencio la asociación inicial sin compararla.
                if (! hash_equals((string) $state->association_fingerprint, (string) $binding['fingerprint'])) {
                    Log::channel('payments')->warning('[stripe] el cargo cambió de asociación entre eventos.', [
                        'stripe_event_id' => $eventId,
                        'charge' => $chargeId,
                        'code' => 'association_mismatch',
                    ]);

                    return 'association_mismatch'; // 2xx, cero efectos, agregado intacto
                }

                // Completa el charge de la compra correlacionada por PaymentIntent.
                if ($binding['bind_charge'] && $binding['purchase'] instanceof StripeCoinPurchase) {
                    $this->bindPurchaseCharge($binding['purchase']->id, $chargeId, $eventId);
                }

                // 2) LOCK del objeto financiero.
                $existing = StripePaymentReversal::where('kind', $kind)
                    ->where('stripe_object_id', $reversalObjectId)
                    ->lockForUpdate()
                    ->first();

                // Objetos INMUTABLES (refund.created, dispute): reaparecer es reentrega.
                if ($existing && $channel !== 'refund_checkpoint') {
                    return 'duplicate_object';
                }

                // 3) Delta del canal, en centavos.
                [$appliedCents, $noDeltaResult] = $this->channelDeltaCents($state, $channel, $requestedCents);

                if ($appliedCents <= 0) {
                    // Sin delta financiero, pero SÍ queda rastro durable: la identidad
                    // se registra para que una reentrega posterior la reconozca.
                    if (! $existing) {
                        StripePaymentReversal::create($this->reversalRow(
                            $kind, $reversalObjectId, $chargeId, $binding, $eventId,
                            $requestedCents, $originalAmountCents, 0, 0.0, 0, $noDeltaResult,
                        ));
                    }

                    // Se persisten los agregados informativos aunque no haya delta,
                    // para que el ORDEN de llegada no altere el total final.
                    $state->save();

                    return $noDeltaResult;
                }

                // 4) Monedas por aritmética ENTERA sobre el acumulado (sin floats).
                $newTotalCents = $state->total_applied_cents + $appliedCents;
                $deltaCoins = 0;
                // Monedas del SNAPSHOT de la compra, jamás del catálogo actual.
                $purchasedCoins = (int) $binding['total_coins'];
                if ($purchasedCoins > 0 && $userId > 0) {
                    // MISMA regla de redondeo que el clawback del creador.
                    $targetCoins = CreatorLedgerService::proportionalCoins($purchasedCoins, $newTotalCents, $originalAmountCents);
                    $deltaCoins = max(0, $targetCoins - $state->applied_coins);
                }

                // Clave de idempotencia por IDENTIDAD FINANCIERA; el checkpoint puede
                // avanzar, así que incluye el acumulado alcanzado.
                $reversalKey = "{$kind}:{$reversalObjectId}";
                if ($channel === 'refund_checkpoint') {
                    $reversalKey .= "@{$newTotalCents}";
                }

                RevenueEvent::create([
                    'category' => 'other',
                    'gross_usd' => -round($appliedCents / 100, 2),
                    'platform_usd' => -round($appliedCents / 100, 2),
                    'user_id' => $userId ?: null,
                    'stripe_event_id' => $eventId,
                    'stripe_object_id' => $reversalObjectId,
                    // Los campos internos PREVALECEN sobre la metadata del proveedor.
                    'meta' => array_merge($this->safeReversalMeta($binding), [
                        'type' => $kind,
                        'channel' => $channel,
                        'stripe_object_id' => $reversalObjectId,
                        'charge_id' => $chargeId,
                        'requested_amount_cents' => $requestedCents,
                        'applied_amount_cents' => $appliedCents,
                        'total_applied_cents' => $newTotalCents,
                        'original_amount_cents' => $originalAmountCents,
                    ]),
                ]);

                if ($deltaCoins > 0) {
                    $this->wallets->reverse($userId, 'premium', $deltaCoins, 'refund', $reversalKey, [
                        'type' => $kind,
                        'object' => $reversalObjectId,
                        'charge' => $chargeId,
                    ]);
                }

                if ($purchasedCoins > 0 && $userId > 0) {
                    // Clawback acumulativo por CENTAVOS aplicados (no por float).
                    $this->creatorLedger->clawbackBuyerUnlockEarnings(
                        $userId,
                        $newTotalCents,
                        $originalAmountCents,
                        $reversalKey,
                        // El charge queda en la meta: la detección de historia previa
                        // no puede depender solo de la clave de idempotencia.
                        ['event' => $eventId, 'kind' => $kind, 'object' => $reversalObjectId, 'charge' => $chargeId],
                    );
                }

                // 5) Fila de reversión: se CREA para objetos inmutables, se ACTUALIZA
                // para el checkpoint acumulativo. applied_fraction es DERIVADA.
                $appliedFraction = round($appliedCents / $originalAmountCents, 6);
                if ($existing) {
                    $existing->update([
                        'stripe_event_id' => $eventId,
                        'provider_amount_cents' => max((int) $existing->provider_amount_cents, $requestedCents),
                        'applied_amount_cents' => (int) $existing->applied_amount_cents + $appliedCents,
                        'applied_fraction' => round((float) $existing->applied_fraction + $appliedFraction, 6),
                        'applied_coins' => (int) $existing->applied_coins + $deltaCoins,
                        'status' => 'cumulative_advanced',
                    ]);
                } else {
                    StripePaymentReversal::create($this->reversalRow(
                        $kind, $reversalObjectId, $chargeId, $binding, $eventId,
                        $requestedCents, $originalAmountCents, $appliedCents, $appliedFraction, $deltaCoins,
                        $newTotalCents >= $originalAmountCents ? 'applied' : 'partially_applied',
                    ));
                }

                // 6) Agregado: acumulados y tope 0 <= total <= original.
                $state->total_applied_cents = min($originalAmountCents, $newTotalCents);
                $state->applied_coins += $deltaCoins;
                $state->status = $state->total_applied_cents >= $originalAmountCents
                    ? 'fully_reversed'
                    : 'partially_reversed';
                $state->save();

                // 'cumulative_advanced' solo cuando un checkpoint YA existente avanzó;
                // el primero de un cargo se contabiliza como una reversión normal.
                return $existing
                    ? 'cumulative_advanced'
                    : ($newTotalCents >= $originalAmountCents ? 'applied' : 'partially_applied');
            });
        } catch (QueryException $e) {
            // Catch FUERA de DB::transaction: al llegar aquí el rollback ya es
            // completo, así que estas consultas no corren en una transacción abortada.
            return $this->resolveUniqueViolation($e, $kind, $reversalObjectId, $chargeId, $eventId);
        }

        // Éxito registrado SOLO tras el commit (nunca dentro de la transacción).
        Log::channel('payments')->info("[stripe] {$kind} {$reversalObjectId} → {$result}.", [
            'stripe_event_id' => $eventId,
            'charge' => $chargeId,
            'requested_amount_cents' => $requestedCents,
        ]);

        return $result;
    }

    /**
     * Delta en centavos por canal, actualizando los agregados informativos.
     *
     * - refund_object: suma al total de objetos conocidos.
     * - refund_checkpoint: eleva el máximo informado (nunca lo degrada).
     * - El objetivo del canal refund es max(objetos, checkpoint), de modo que
     *   checkpoint→objeto y objeto→checkpoint producen el MISMO total sin duplicar.
     * - dispute: INCREMENTAL — dispute.amount es lo que pide ESE dispute, no un
     *   objetivo acumulado del cargo.
     *
     * @return array{0:int,1:string} [centavos a aplicar, resultado cuando es 0]
     */
    private function channelDeltaCents(StripeChargeReversalState $state, string $channel, int $requestedCents): array
    {
        $remaining = $state->remainingCents();
        $requestedCents = max(0, $requestedCents);

        if ($channel === 'dispute') {
            // INCREMENTAL: cada dispute.id aporta SU importe, nunca un objetivo del
            // cargo. El tope es lo que queda por revertir.
            $applied = min($requestedCents, $remaining);
            $state->dispute_applied_cents += $applied;

            return [$applied, 'already_fully_reversed'];
        }

        if ($channel === 'refund_object') {
            $state->refund_objects_cents += $requestedCents;
        } else {
            $previous = $state->refund_checkpoint_cents;
            $state->refund_checkpoint_cents = max($previous, $requestedCents);

            if ($state->refund_checkpoint_cents === $previous) {
                // Igual (reentrega) o inferior (fuera de orden): jamás degrada.
                return [0, $requestedCents < $previous ? 'cumulative_stale' : 'cumulative_duplicate'];
            }
        }

        $delta = max(0, $state->refundTargetCents() - $state->refund_applied_cents);
        $applied = min($delta, $remaining);

        if ($applied > 0) {
            $state->refund_applied_cents += $applied;
        }

        return [$applied, $channel === 'refund_checkpoint' ? 'cumulative_duplicate' : 'already_fully_reversed'];
    }

    /**
     * Garantiza la fila agregada del cargo ANTES de la transacción de decisión, ya
     * vinculada a la compra inmutable y con su huella de asociación.
     *
     * El conflicto se DIRIGE a `stripe_charge_id`: si chocara cualquier otro unique de
     * la tabla, la excepción se propaga en vez de silenciarse. La existencia se
     * CONFIRMA explícitamente en vez de darla por hecha.
     *
     * @param  array<string,mixed>  $binding
     */
    private function ensureChargeState(string $chargeId, array $binding): void
    {
        $this->insertOnConflictDoNothing('stripe_charge_reversal_states', [
            'stripe_charge_id' => $chargeId,
            'stripe_coin_purchase_id' => $binding['purchase']?->id,
            'association_fingerprint' => $binding['fingerprint'],
            'user_id' => $binding['user_id'] ?: null,
            'coin_package_id' => $binding['coin_package_id'],
            'original_amount_cents' => (int) $binding['original_amount_cents'],
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ], ['stripe_charge_id']);

        if (! StripeChargeReversalState::where('stripe_charge_id', $chargeId)->exists()) {
            throw new \RuntimeException('No se pudo crear el estado agregado del cargo.');
        }
    }

    /**
     * Estados creados por el commit anterior: sin compra ni huella.
     *
     *  A) SIN MOVIMIENTOS (total 0 y ninguna reversión aplicada al cargo) → se vinculan
     *     a la compra dentro de la MISMA transacción y bajo el lock del agregado.
     *  B) CON MOVIMIENTOS → jamás se enlazan automáticamente: no hay forma de saber a
     *     qué compra pertenecía lo ya aplicado. Reconciliación manual.
     *
     * @param  array<string,mixed>  $binding
     */
    private function adoptLegacyChargeState(
        StripeChargeReversalState $state, array $binding, string $eventId, string $chargeId
    ): void {
        $hasMovements = (int) $state->total_applied_cents !== 0
            || (int) $state->applied_coins !== 0
            || (int) $state->refund_applied_cents !== 0
            || (int) $state->dispute_applied_cents !== 0
            || StripePaymentReversal::where('stripe_charge_id', $chargeId)->exists();

        if ($hasMovements) {
            Log::channel('payments')->warning('[stripe] estado agregado legacy con movimientos: reconciliar.', [
                'stripe_event_id' => $eventId,
                'charge' => $chargeId,
                'code' => 'reconciliation_required',
            ]);

            throw new UnresolvedStripePurchase('El estado agregado legacy ya tiene movimientos sin compra asociada.');
        }

        $state->forceFill([
            'stripe_coin_purchase_id' => $binding['purchase']?->id,
            'association_fingerprint' => $binding['fingerprint'],
            'user_id' => $binding['user_id'] ?: null,
            'coin_package_id' => $binding['coin_package_id'],
            'original_amount_cents' => (int) $binding['original_amount_cents'],
        ])->save();
    }

    /**
     * Completa `stripe_charge_id` de una compra correlacionada por PaymentIntent.
     * Idempotente y fail-closed: si otra entrega ya la ató a un charge distinto, no se
     * sobrescribe nada.
     */
    private function bindPurchaseCharge(int $purchaseId, string $chargeId, string $eventId): void
    {
        DB::transaction(function () use ($purchaseId, $chargeId, $eventId) {
            $purchase = StripeCoinPurchase::whereKey($purchaseId)->lockForUpdate()->first();
            if (! $purchase) {
                return;
            }

            // Reentrega con el MISMO charge: idempotente. Con otro: contradicción.
            if ($purchase->stripe_charge_id !== null) {
                if ($purchase->stripe_charge_id !== $chargeId) {
                    Log::channel('payments')->warning('[stripe] el pago apunta a un charge distinto del ya registrado.', [
                        'stripe_event_id' => $eventId,
                        'code' => 'association_mismatch',
                    ]);
                }

                return;
            }

            // SEPARACIÓN DE CONCEPTOS. Una señal de Charge/PaymentIntent es solo una
            // ASOCIACIÓN autoritativa: fija la referencia write-once. Que Stripe haya
            // cobrado lo dice `payment_status` de la Session; ACREDITAR es competencia
            // del fulfillment. Por eso `confirmed` solo se alcanza si la compra YA está
            // cumplida; si no lo está, el estado no se toca y las monedas se acreditan
            // después, cuando llegue la Session pagada.
            $promote = $purchase->isFulfilled()
                && $purchase->status === StripeCoinPurchase::STATUS_PENDING_CHARGE;

            StripeCoinPurchase::whereKey($purchaseId)
                ->whereNull('stripe_charge_id')
                ->update(array_filter([
                    'stripe_charge_id' => $chargeId,
                    'status' => $promote ? StripeCoinPurchase::STATUS_CONFIRMED : null,
                    'updated_at' => now(),
                ], fn ($v) => $v !== null));
        });
    }

    /**
     * Completa el charge de una compra que nació `pending_charge` (métodos de pago
     * asíncronos, donde el Charge aún no existía al cerrar el checkout).
     *
     * Acepta tres señales autoritativas y las trata igual: `charge.succeeded`
     * (el propio charge), `payment_intent.succeeded` (`latest_charge`) y
     * `checkout.session.async_payment_succeeded` (por sesión). El enlace es
     * IDEMPOTENTE y no acredita monedas: eso ya ocurrió en el checkout.
     */
    private function onAuthoritativeChargeSignal(Event $event, array $identity): void
    {
        $object = $event->data->object;

        // `charge.succeeded` trae el propio Charge; `payment_intent.succeeded` expone
        // `latest_charge`. Una Checkout Session NO tiene `latest_charge`: su charge se
        // resuelve Session → payment_intent → PaymentIntent.latest_charge, y eso lo
        // hace `authoritativeChargeOfIntent` en la ruta de cumplimiento.
        $chargeId = $event->type === 'charge.succeeded'
            ? $this->stripeReferenceId($object)
            : $this->stripeReferenceId($object->latest_charge ?? null);

        $intentId = $event->type === 'payment_intent.succeeded'
            ? $this->stripeReferenceId($object)
            : $this->stripeReferenceId($object->payment_intent ?? null);

        $purchase = $intentId
            ? StripeCoinPurchase::where('stripe_payment_intent_id', $intentId)->first()
            : null;

        // Sin compra local no hay nada que enlazar: el cargo no es nuestro.
        if (! $purchase || ! $chargeId) {
            return;
        }

        // La moneda del objeto autoritativo debe coincidir con el snapshot.
        $currency = $this->authoritativeCurrency($object->currency ?? null);
        if ($currency !== null && $currency !== strtolower((string) $purchase->currency)) {
            Log::channel('payments')->warning('[stripe] la moneda del pago contradice la compra: no se enlaza.', [
                'stripe_event_id' => $identity['event_id'],
                'code' => 'association_mismatch',
            ]);

            return;
        }

        $this->bindPurchaseCharge($purchase->id, $chargeId, $identity['event_id']);
    }

    /**
     * Moneda autoritativa del proveedor: código ISO-4217 de tres letras, en
     * minúsculas. Devuelve null si falta o no tiene el formato esperado; NO existe
     * ningún valor por defecto.
     */
    private function authoritativeCurrency(mixed $currency): ?string
    {
        if (! is_string($currency)) {
            return null;
        }

        $normalized = strtolower(trim($currency));

        return preg_match('/^[a-z]{3}$/', $normalized) === 1 ? $normalized : null;
    }

    /**
     * Charge autoritativo de un PaymentIntent. Se llama SIEMPRE fuera de
     * `DB::transaction` (ninguna llamada externa dentro de una transacción local).
     *
     * Un pago asíncrono todavía no tiene charge: eso NO es un error, la compra queda
     * en `pending_charge`. Un fallo temporal del proveedor tampoco corrompe nada: se
     * devuelve "sin charge" y un evento posterior lo enlazará.
     *
     * @return array{0:?string,1:?string} [charge id, currency del intent]
     */
    private function authoritativeChargeOfIntent(?string $paymentIntentId, string $eventId): array
    {
        if (! $paymentIntentId) {
            return [null, null];
        }

        try {
            $intent = $this->stripe()->paymentIntents->retrieve($paymentIntentId);
        } catch (ApiConnectionException $e) {
            // RED / TIMEOUT: transitorio por definición. Deja la compra pendiente de
            // charge; un evento autoritativo posterior la completará.
            Log::channel('payments')->info('[stripe] la API no respondió; compra pendiente de charge.', [
                'stripe_event_id' => $eventId,
                'exception' => $e::class,
                'code' => 'charge_pending_api_unreachable',
            ]);

            return [null, null];
        } catch (InvalidRequestException $e) {
            // ESTA llamada pide el PAYMENT INTENT, no el Charge. Por tanto un HTTP 404
            // o un `resource_missing` significan que falta el PaymentIntent, y eso es
            // siempre sospechoso: cuenta de Stripe equivocada, recurso de otro entorno,
            // identificador contradictorio o parámetro incorrecto. NUNCA es «el charge
            // todavía no está disponible».
            //
            // El caso temporal legítimo es otro y NO pasa por aquí: el PaymentIntent se
            // recupera bien y su `latest_charge` viene vacío — ahí sí se deja
            // `pending_charge`, más abajo, sin ninguna excepción de por medio.
            Log::channel('payments')->error('[stripe] el PaymentIntent no se pudo resolver: revisar cuenta, entorno o identificador.', [
                'stripe_event_id' => $eventId,
                'http_status' => $e->getHttpStatus(),
                'stripe_code' => $e->getStripeCode(),
                'stripe_param' => $e->getStripeParam(),
                'code' => 'payment_intent_unresolved_propagated',
            ]);

            throw $e;
        }
        // NADA MÁS se captura. AuthenticationException, PermissionException,
        // RateLimitException, IdempotencyException, UnexpectedValueException, TypeError,
        // Error y cualquier excepción de programación SE PROPAGAN: convertirlas en
        // «charge pendiente» devolvería un 200 silencioso ante una credencial caducada,
        // un permiso mal configurado o un bug, en lugar de reintento y alerta.

        // IDENTIDAD OBLIGATORIA. El id devuelto debe existir y coincidir EXACTAMENTE
        // con el solicitado. Antes bastaba con que no fuera distinto, así que un id
        // ausente, null o vacío pasaba de largo y se decidía con un objeto anónimo.
        // También se comprueba la FORMA: si no es un PaymentIntent, no sirve.
        $returnedId = $this->stripeReferenceId($intent);
        $shapeIsValid = ($intent->object ?? null) === 'payment_intent';

        if ($returnedId === null || $returnedId === '' || $returnedId !== $paymentIntentId || ! $shapeIsValid) {
            Log::channel('payments')->error('[stripe] el PaymentIntent devuelto no es el solicitado.', [
                'stripe_event_id' => $eventId,
                'returned_object' => is_string($intent->object ?? null) ? $intent->object : null,
                'identity_matches' => $returnedId === $paymentIntentId,
                'code' => 'payment_intent_identity_mismatch',
            ]);

            throw new UnresolvedStripePurchase('El PaymentIntent devuelto no es el solicitado.');
        }

        return [
            // CASO TEMPORAL ACEPTABLE: el PaymentIntent es válido pero su Charge aún no
            // existe. `null` deja la compra en `pending_charge` de forma controlada.
            $this->stripeReferenceId($intent->latest_charge ?? null),
            $this->authoritativeCurrency($intent->currency ?? null),
        ];
    }

    /**
     * INSERT con conflicto DIRIGIDO a columnas concretas. Un `ON CONFLICT DO NOTHING`
     * sin objetivo silencia el choque de CUALQUIER unique de la fila; así solo se
     * silencia el esperado y cualquier otro se propaga como QueryException.
     *
     * PostgreSQL y SQLite (3.24+) comparten esta sintaxis y el entrecomillado doble.
     *
     * @param  array<string,mixed>  $row
     * @param  list<string>  $conflictColumns
     * @return int 1 si insertó, 0 si chocó con el conflicto esperado
     */
    private function insertOnConflictDoNothing(string $table, array $row, array $conflictColumns): int
    {
        $columns = implode(', ', array_map(fn ($c) => '"'.$c.'"', array_keys($row)));
        $placeholders = implode(', ', array_fill(0, count($row), '?'));
        $target = implode(', ', array_map(fn ($c) => '"'.$c.'"', $conflictColumns));

        return DB::affectingStatement(
            "insert into \"{$table}\" ({$columns}) values ({$placeholders}) on conflict ({$target}) do nothing",
            array_values($row),
        );
    }

    /**
     * Persiste el SNAPSHOT inmutable de la compra.
     *
     * Idempotencia DIRIGIDA a `stripe_checkout_session_id`. Si el conflicto es ese, se
     * relee la compra y se COMPARA campo a campo: solo es idempotente si todo coincide.
     * Un choque en `stripe_payment_intent_id` o `stripe_charge_id` (mismo pago atado a
     * otra sesión) NO se silencia: propaga 23505 y acaba en reconciliación.
     *
     * @param  array<string,mixed>  $row
     */
    private function recordCoinPurchase(array $row): StripeCoinPurchase
    {
        $safeMeta = $row['safe_meta'] ?? null;

        $inserted = $this->insertOnConflictDoNothing('stripe_coin_purchases', array_merge($row, [
            'safe_meta' => $safeMeta === null ? null : json_encode($safeMeta),
            'created_at' => now(),
            'updated_at' => now(),
        ]), ['stripe_checkout_session_id']);

        $purchase = StripeCoinPurchase::where('stripe_checkout_session_id', $row['stripe_checkout_session_id'])->first();

        if (! $purchase) {
            throw new \RuntimeException('No se pudo registrar la compra de monedas.');
        }

        if ($inserted === 0) {
            $this->assertPurchaseMatches($purchase, $row);
        }

        return $purchase;
    }

    /**
     * Tras un conflicto de Checkout Session, la compra existente debe ser IDÉNTICA.
     * Cualquier divergencia significa que la misma sesión pretende acreditar algo
     * distinto: reconciliación, nunca "repetición válida".
     *
     * @param  array<string,mixed>  $row
     */
    private function assertPurchaseMatches(StripeCoinPurchase $purchase, array $row): void
    {
        $comparisons = [
            'user_id' => (int) $purchase->user_id,
            'original_amount_cents' => (int) $purchase->original_amount_cents,
            'base_coins' => (int) $purchase->base_coins,
            'bonus_coins' => (int) $purchase->bonus_coins,
            'total_coins' => (int) $purchase->total_coins,
            'original_coin_package_id' => $purchase->historicalPackageId(),
            'currency' => strtolower((string) $purchase->currency),
            'stripe_payment_intent_id' => $purchase->stripe_payment_intent_id,
        ];

        foreach ($comparisons as $field => $stored) {
            $incoming = $row[$field] ?? null;
            if ($field === 'currency' && is_string($incoming)) {
                $incoming = strtolower($incoming);
            }
            if ($incoming !== null && $stored !== $incoming) {
                Log::channel('payments')->warning('[stripe] la sesión de checkout contradice la compra ya registrada.', [
                    'field' => $field,
                    'stripe_checkout_session_id' => $row['stripe_checkout_session_id'],
                    'code' => 'association_mismatch',
                ]);

                throw new UnresolvedStripePurchase("La compra existente no coincide en {$field}.");
            }
        }

        // El charge solo puede COMPLETARSE, jamás cambiar.
        $incomingCharge = $row['stripe_charge_id'] ?? null;
        if ($incomingCharge !== null && $purchase->stripe_charge_id !== null
            && $purchase->stripe_charge_id !== $incomingCharge) {
            throw new UnresolvedStripePurchase('La compra existente está atada a otro charge.');
        }
    }

    /**
     * Identificador EXACTO del constraint único violado, por driver.
     *
     * PostgreSQL nombra el constraint en el mensaje; SQLite nombra tabla y columnas.
     * Se normalizan a una clave comparable. Sin nombre exacto no hay clasificación:
     * antes bastaba un `str_contains` del nombre de tabla, que podía confundir el
     * unique de otra tabla con la identidad financiera.
     */
    private function uniqueConstraintIdentifier(QueryException $e): ?string
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        if ((string) $e->getCode() === '23505'
            && preg_match('/unique constraint "([^"]+)"/i', $message, $m) === 1) {
            return $m[1];
        }

        if (preg_match('/UNIQUE constraint failed:\s*(.+?)(?:\s*\(|$)/i', $message, $m) === 1) {
            $columns = array_values(array_filter(array_map('trim', explode(',', $m[1]))));
            $table = explode('.', $columns[0])[0] ?? '';
            $names = array_map(fn ($c) => explode('.', $c)[1] ?? $c, $columns);

            return $table.':'.implode(',', $names);
        }

        return null;
    }

    /**
     * Traduce un conflicto único a `duplicate_object` SOLO si se cumple todo a la vez:
     * el constraint es EXACTAMENTE el de la identidad financiera, la sentencia era un
     * INSERT sobre `stripe_payment_reversals`, y esa identidad existe tras el rollback.
     *
     * Cualquier otro unique — RevenueEvent, CoinTransaction, clawback del creador, la
     * compra o el agregado por cargo — se RELANZA: convertirlo en duplicate_object
     * daría por aplicada una reversión que nunca se escribió.
     */
    private function resolveUniqueViolation(
        QueryException $e, string $kind, string $reversalObjectId, string $chargeId, string $eventId
    ): string {
        $constraint = $this->uniqueConstraintIdentifier($e);
        $expected = self::REVERSAL_IDENTITY_CONSTRAINTS[DB::getDriverName()] ?? null;
        $sql = strtolower((string) $e->getSql());

        $isIdentityConflict = $constraint !== null
            && $expected !== null
            && hash_equals($expected, $constraint)
            && str_contains($sql, 'insert into')
            && str_contains($sql, 'stripe_payment_reversals');

        if (! $isIdentityConflict) {
            Log::channel('payments')->warning('[stripe] conflicto de base no atribuible a la identidad financiera.', [
                'stripe_event_id' => $eventId,
                'charge' => $chargeId,
                'constraint' => $constraint,
                'code' => 'reconciliation_required',
            ]);

            throw $e; // 23502, 40P01, 08006, otros unique…
        }

        if ($this->paymentReversalExists($kind, $reversalObjectId)) {
            Log::channel('payments')->info('[stripe] reversión ya aplicada por otra entrega concurrente.', [
                'stripe_event_id' => $eventId,
                'kind' => $kind,
                'stripe_object_id' => $reversalObjectId,
                'code' => 'duplicate_object',
            ]);

            return 'duplicate_object';
        }

        throw $e;
    }

    /**
     * ¿Existe ya esta IDENTIDAD FINANCIERA exacta? Exige kind y stripe_object_id
     * simultáneamente. Se consulta tras el rollback de un 23505; en producción es una
     * consulta real (los tests la sustituyen con una subclase para simular al worker
     * que ganó la carrera).
     */
    protected function paymentReversalExists(string $kind, string $objectId): bool
    {
        return StripePaymentReversal::where('kind', $kind)
            ->where('stripe_object_id', $objectId)
            ->exists();
    }

    /**
     * Fila del ledger durable de reversiones. Todos los datos de asociación salen del
     * BINDING (compra inmutable), nunca de la metadata del proveedor.
     *
     * @param  array<string,mixed>  $binding
     */
    private function reversalRow(
        string $kind, string $objectId, ?string $chargeId, array $binding,
        string $eventId, int $providerCents, int $originalCents, int $appliedCents,
        float $appliedFraction, int $appliedCoins, string $status,
    ): array {
        return [
            'kind' => $kind,
            'stripe_object_id' => $objectId,
            'stripe_charge_id' => $chargeId ?: $objectId,
            'user_id' => $binding['user_id'] ?: null,
            'coin_package_id' => $binding['coin_package_id'],
            'stripe_event_id' => $eventId,
            'provider_amount_cents' => max(0, $providerCents),
            'original_amount_cents' => max(0, $originalCents),
            'applied_amount_cents' => max(0, $appliedCents),
            'applied_fraction' => $appliedFraction,
            'applied_coins' => $appliedCoins,
            'status' => $status,
            'meta' => $this->safeReversalMeta($binding),
        ];
    }

    /**
     * Metadatos de auditoría derivados de la COMPRA LOCAL, no del proveedor. Antes se
     * copiaba una allowlist de la metadata de Stripe; ahora ni siquiera eso: la
     * asociación la fija la compra inmutable.
     *
     * @param  array<string,mixed>  $binding
     */
    private function safeReversalMeta(array $binding): array
    {
        return array_filter([
            'coin_purchase_id' => $binding['purchase']?->id,
            'package_id' => $binding['historical_package_id'] === null ? null : (string) $binding['historical_package_id'],
            'charbook_user_id' => $binding['user_id'] ? (string) $binding['user_id'] : null,
            'purchased_coins' => (int) $binding['total_coins'],
            'currency' => $binding['currency'] !== '' ? $binding['currency'] : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * price ID de Stripe → plan interno. ÚNICA fuente del mapeo (PlatformSettings,
     * configurable sin deploy). Fail-closed: un price vacío o no reconocido devuelve
     * null; nunca se adivina un plan ni se usa metadata como fallback.
     */
    public function planFromStripePrice(?string $priceId): ?string
    {
        if (! is_string($priceId) || trim($priceId) === '') {
            return null;
        }

        // Se recogen TODAS las coincidencias y se exige exactamente una: si la
        // configuración tuviera el mismo price en ambos planes, el price es ambiguo
        // y NO se resuelve (antes ganaba premium_plus por comprobarse primero).
        $matches = [];
        foreach (['premium' => 'subs.premium_price_id', 'premium_plus' => 'subs.premium_plus_price_id'] as $plan => $key) {
            $configured = PlatformSettings::get($key);
            if (is_string($configured) && $configured !== '' && hash_equals($configured, $priceId)) {
                $matches[$plan] = true;
            }
        }

        return count($matches) === 1 ? array_key_first($matches) : null;
    }

    /**
     * plan interno → categoría de RevenueEvent. Estricto: cualquier valor fuera de
     * premium/premium_plus aborta de forma reintentable en vez de caer por un "else"
     * a subscription_premium. Único helper para checkout e invoice.paid.
     *
     * @throws UnresolvedStripeSubscriptionPlan
     */
    private function subscriptionRevenueCategory(string $plan): string
    {
        return match ($plan) {
            'premium' => 'subscription_premium',
            'premium_plus' => 'subscription_plus',
            default => throw new UnresolvedStripeSubscriptionPlan(
                'Plan no reconocido: no se puede categorizar el ingreso.'
            ),
        };
    }

    /**
     * Plan VIGENTE derivado del objeto Subscription actual de Stripe (sus items),
     * nunca de metadata. Fail-closed: sin items, con un price desconocido o con
     * varios items que resuelven a planes distintos (ambiguo) devuelve null y el
     * llamador NO muta el plan local.
     */
    public function planFromStripeSubscription(object $stripeSub): ?string
    {
        $items = $stripeSub->items->data ?? [];

        // Sin items no hay tarifa que verificar.
        if (! is_array($items) && ! $items instanceof \Traversable) {
            return null;
        }

        $plans = [];
        $count = 0;

        foreach ($items as $item) {
            $count++;
            // SOLO el price actual: se elimina el fallback a item.plan.id, que es la
            // API legacy y podía aceptar en silencio una tarifa distinta de la vigente.
            $price = $item->price ?? null;
            $priceId = is_string($price) ? $price : ($price->id ?? null);
            $plan = $this->planFromStripePrice(is_string($priceId) ? $priceId : null);

            // TODOS los items deben resolverse: uno desconocido (o sin price.id) hace
            // la suscripción no resoluble en lugar de ignorarse en silencio, porque
            // podría ser justo el que define lo que se está cobrando.
            if ($plan === null) {
                return null;
            }

            $plans[$plan] = true;
        }

        // Cero items → no resuelto. Varios items que resuelven al MISMO plan se
        // aceptan; si resuelven a planes distintos (premium y premium_plus) es
        // ambiguo → no resuelto.
        return $count > 0 && count($plans) === 1 ? array_key_first($plans) : null;
    }

    /**
     * Plan autoritativo del objeto vivo o excepción reintentable. Única puerta por la
     * que puede pasar un plan hacia una mutación o hacia la contabilidad: garantiza
     * que solo 'premium' o 'premium_plus' continúan (un valor desconocido nunca cae
     * por el "else" y se contabiliza como Premium).
     *
     * @throws UnresolvedStripeSubscriptionPlan
     */
    private function resolvePlanOrFail(object $stripeSub, string $stripeSubId, int $userId, ?string $eventId = null): string
    {
        $plan = $this->planFromStripeSubscription($stripeSub);

        if (! in_array($plan, ['premium', 'premium_plus'], true)) {
            // Sin price ID ni customer ID en el log (nada sensible): basta el id de
            // suscripción para corregir la configuración de precios y reintentar.
            Log::channel('payments')->warning('[stripe] price no resoluble: evento no aplicado, se permite reintento.', [
                'stripe_event_id' => $eventId,
                'stripe_subscription_id' => $stripeSubId,
                'user_id' => $userId,
                'code' => 'unresolved_plan_retryable',
            ]);

            throw new UnresolvedStripeSubscriptionPlan(
                'No se pudo resolver el plan de la suscripción desde el price de Stripe.'
            );
        }

        return $plan;
    }

    /** Mantiene users.subscription_tier (legacy) sincronizado con la tabla subscriptions. */
    public function syncUserTier(?User $user): void
    {
        if (! $user) {
            return;
        }
        $plans = Subscription::where('user_id', $user->id)
            ->where('status', 'active')
            ->pluck('plan');

        $tier = $plans->contains('premium_plus') ? 'premium_plus'
            : ($plans->contains('premium') ? 'premium' : 'free');

        $user->update(['subscription_tier' => $tier]);
    }

    // =====================================================
    // Stripe Connect Express (creadores)
    // =====================================================

    /**
     * stripe-php emite un aviso de deprecación (trigger_error) en el namespace
     * v1 Accounts ("use Accounts v2") y Laravel lo convierte en excepción.
     * Las cuentas v1 + Express siguen plenamente soportadas: ejecutamos la
     * llamada con los avisos de deprecación silenciados, sin tocar errores reales.
     */
    private function withoutDeprecationNoise(callable $fn): mixed
    {
        set_error_handler(fn () => true, E_DEPRECATED | E_USER_DEPRECATED | E_USER_NOTICE | E_USER_WARNING);
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    /** Crea (si hace falta) la cuenta Express y devuelve el link de onboarding/KYC. */
    public function connectOnboardingLink(User $creator, string $returnUrl, string $refreshUrl): string
    {
        $this->assertLiveTransactionsEnabled();

        if (! $creator->stripe_account_id) {
            $creator->update(['stripe_account_id' => $this->createConnectAccount($creator)]);
        }

        try {
            $link = $this->createConnectAccountLink((string) $creator->stripe_account_id, $returnUrl, $refreshUrl);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            if (! $this->connectAccountGone($e)) {
                throw $e;
            }

            $this->replaceGoneConnectAccount($creator, $e);
            $link = $this->createConnectAccountLink((string) $creator->stripe_account_id, $returnUrl, $refreshUrl);
        }

        return $link->url;
    }

    private function createConnectAccount(User $creator): string
    {
        // Forma moderna (sin 'type' deprecado): cuenta con dashboard Express,
        // la plataforma asume fees/pérdidas — equivalente a Connect Express.
        $country = strtoupper((string) (PlatformSettings::get('payouts.connect_country') ?? ''));
        $account = $this->withoutDeprecationNoise(fn () => $this->stripe()->accounts->create(array_filter([
            'controller' => [
                'stripe_dashboard' => ['type' => 'express'],
                'fees' => ['payer' => 'application'],
                'losses' => ['payments' => 'application'],
            ],
            'country' => preg_match('/^[A-Z]{2}$/', $country) ? $country : null,
            'business_type' => 'individual',
            'email' => $creator->email,
            'capabilities' => ['transfers' => ['requested' => true]],
            'metadata' => ['charbook_user_id' => $creator->id],
        ], fn ($value) => $value !== null)));

        return (string) $account->id;
    }

    private function createConnectAccountLink(string $accountId, string $returnUrl, string $refreshUrl): object
    {
        return $this->withoutDeprecationNoise(fn () => $this->stripe()->accountLinks->create([
            'account' => $accountId,
            'type' => 'account_onboarding',
            'return_url' => $returnUrl,
            'refresh_url' => $refreshUrl,
            'collection_options' => ['fields' => 'eventually_due', 'future_requirements' => 'include'],
        ]));
    }

    private function connectAccountGone(\Stripe\Exception\ApiErrorException $e): bool
    {
        return ($e instanceof \Stripe\Exception\PermissionException || $e instanceof InvalidRequestException)
            && in_array($e->getStripeCode(), ['account_invalid', 'resource_missing'], true);
    }

    private function replaceGoneConnectAccount(User $creator, \Stripe\Exception\ApiErrorException $e): void
    {
        $previous = (string) $creator->stripe_account_id;
        $this->assertConnectAccountReplaceable($creator->id, false);
        $this->assertConnectReplacementsBelowLimit($creator->id);

        $replacement = $this->createConnectAccount($creator);

        $replaced = DB::transaction(function () use ($creator, $previous, $replacement) {
            $this->assertConnectAccountReplaceable($creator->id, true);

            return User::whereKey($creator->id)
                ->where('stripe_account_id', $previous)
                ->update(['stripe_account_id' => $replacement]) === 1;
        });

        $creator->refresh();

        Log::channel('payments')->warning($replaced
            ? '[stripe] cuenta Connect inaccesible reemplazada al reconectar.'
            : '[stripe] reconexión simultánea: se conserva la cuenta que ya la reemplazó.', [
                'user_id' => $creator->id,
                'previous_stripe_account_id' => $previous,
                'stripe_account_id' => $creator->stripe_account_id,
                'unused_stripe_account_id' => $replaced ? null : $replacement,
                'stripe_code' => $e->getStripeCode(),
            ]);

        if (! $replaced) {
            return;
        }

        AuditLogger::logSystem(
            'creator.stripe_reconnect',
            'user',
            $creator->id,
            $creator->name,
            'La cuenta de Stripe anterior ya no era accesible con la clave actual y el creador conectó una nueva.',
            ['stripe_account_id' => $previous],
            ['stripe_account_id' => $replacement],
        );

        $this->recordConnectAlert(
            'stripe.connect_account_replaced',
            'high',
            'Un creador conectó una cuenta de Stripe nueva',
            'Su cuenta de Stripe anterior ya no era accesible con la clave actual, así que conectó una nueva y deberá verificar su identidad otra vez. Si pasa con varios creadores a la vez, la clave de Stripe puede estar mal.',
            'Revisa Admin → Auditoría (creator.stripe_reconnect): ahí está la cuenta anterior por si hay que restaurarla.',
            $creator->id,
        );
    }

    private function assertConnectAccountReplaceable(int $creatorId, bool $lock): void
    {
        $payouts = Payout::where('creator_id', $creatorId);
        if ($lock) {
            $payouts->lockForUpdate();
        }

        $this->assertNoOpenPayout($payouts->pluck('status')->all());

        if ($lock) {
            app(CreatorLedgerService::class)->lockWallet($creatorId);
            $this->assertNoOpenPayout(Payout::where('creator_id', $creatorId)->pluck('status')->all());
        }
    }

    private function assertNoOpenPayout(array $statuses): void
    {
        if (array_intersect($statuses, ['requested', 'processing'])) {
            throw ValidationException::withMessages([
                'connect' => ['Tienes un retiro en proceso. Cuando termine podrás conectar tu cuenta de Stripe de nuevo.'],
            ]);
        }
    }

    private function assertConnectReplacementsBelowLimit(int $creatorId): void
    {
        $recent = DB::table('admin_audit_logs')
            ->where('action', 'creator.stripe_reconnect')
            ->where('created_at', '>=', now()->subDay())
            ->count();
        if ($recent < 3) {
            return;
        }

        $this->recordConnectAlert(
            'stripe.connect_replacements_paused',
            'critical',
            'Reconexiones de Stripe en pausa',
            'Varios creadores perdieron el acceso a su cuenta de Stripe en las últimas 24 horas. Se pausaron las reconexiones automáticas porque eso suele indicar que la clave de Stripe está mal.',
            'Verifica STRIPE_SECRET. Las cuentas anteriores están en Admin → Auditoría (creator.stripe_reconnect).',
            $creatorId,
        );

        throw ValidationException::withMessages([
            'connect' => ['No pudimos conectar tu cuenta de Stripe en este momento. Inténtalo más tarde.'],
        ]);
    }

    private function recordConnectAlert(string $code, string $severity, string $title, string $message, string $action, int $userId): void
    {
        try {
            app(\App\Services\Alerts\AlertCenter::class)->record($code, $severity, 'stripe', $title, $message, $action, 'payouts', ['user_id' => $userId]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function connectStatus(User $creator): array
    {
        if (! $creator->stripe_account_id) {
            return ['connected' => false, 'payouts_enabled' => false, 'requirements_due' => []];
        }

        try {
            $account = $this->withoutDeprecationNoise(fn () => $this->stripe()->accounts->retrieve($creator->stripe_account_id));
        } catch (\Stripe\Exception\ApiErrorException $e) {
            if (! $this->connectAccountGone($e)) {
                throw $e;
            }

            Log::channel('payments')->warning('[stripe] cuenta Connect inaccesible: se pide reconectar.', [
                'user_id' => $creator->id,
                'stripe_account_id' => $creator->stripe_account_id,
                'stripe_code' => $e->getStripeCode(),
            ]);

            \App\Models\CreatorWallet::firstOrCreate(['user_id' => $creator->id])
                ->update(['payouts_enabled' => false]);

            $this->recordConnectAlert(
                'stripe.connect_account_unreachable',
                'medium',
                'Cuenta de Stripe de un creador inaccesible',
                'Stripe indica que la clave actual no puede acceder a la cuenta de cobro de un creador; se le pidió conectarla de nuevo. Si pasa con varios creadores a la vez, revisa que STRIPE_SECRET sea la clave correcta de la plataforma.',
                'Revisa el registro de pagos (payments) y la configuración de Stripe.',
                $creator->id,
            );

            return [
                'connected' => false,
                'payouts_enabled' => false,
                'requirements_due' => [],
                'reconnect_required' => true,
                'message' => 'No pudimos acceder a tu cuenta de Stripe. Conéctala de nuevo para recibir tus retiros.',
            ];
        }

        // Sincroniza el flag local
        \App\Models\CreatorWallet::firstOrCreate(['user_id' => $creator->id])
            ->update(['payouts_enabled' => (bool) $account->payouts_enabled]);

        return [
            'connected' => true,
            'payouts_enabled' => (bool) $account->payouts_enabled,
            'details_submitted' => (bool) $account->details_submitted,
            'requirements_due' => $account->requirements->currently_due ?? [],
            'requirements_eventually_due' => $account->requirements->eventually_due ?? [],
            'requirements_pending' => $account->requirements->pending_verification ?? [],
            'disabled_reason' => $account->requirements->disabled_reason ?? null,
        ];
    }

    public function platformBalance(): ?array
    {
        try {
            $balance = $this->stripe()->balance->retrieve();
        } catch (\Throwable) {
            return null;
        }

        $rows = fn ($list) => collect((array) ($list ?? []))
            ->mapWithKeys(fn ($row) => [strtolower((string) ($row->currency ?? '')) => (int) ($row->amount ?? 0)])
            ->filter(fn ($amount, $currency) => $currency !== '')
            ->all();

        return [
            'available' => $rows($balance->available ?? []),
            'pending' => $rows($balance->pending ?? []),
        ];
    }

    private function onConnectAccountUpdated(\Stripe\Event $event): void
    {
        $account = $event->data->object;
        $user = User::where('stripe_account_id', $account->id)->first();
        if ($user) {
            \App\Models\CreatorWallet::firstOrCreate(['user_id' => $user->id])
                ->update(['payouts_enabled' => (bool) $account->payouts_enabled]);
        }
    }

    /** Ejecuta el retiro vía Transfer a la cuenta Connect del creador. */
    public function processPayout(Payout $payout): Payout
    {
        $this->assertLiveTransactionsEnabled();

        $payouts = app(PayoutService::class);
        $payout = $payout->fresh() ?? $payout;

        if ($payout->status !== 'processing') {
            return $payout;
        }

        $creator = $payout->creator;
        if (! $creator?->stripe_account_id) {
            if (str_starts_with((string) $payout->failure_reason, PayoutService::UNCONFIRMED_PREFIX)) {
                return $payouts->markUnconfirmed($payout, 'El creador ya no tiene Stripe Connect configurado.');
            }

            return $payouts->markFailed($payout, 'El creador no tiene Stripe Connect configurado.');
        }

        $group = "charbook-payout-{$payout->id}";

        try {
            $existing = $this->stripe()->transfers->all(['transfer_group' => $group, 'limit' => 1]);
        } catch (\Throwable $e) {
            return $payouts->markUnconfirmed($payout, 'No se pudo consultar Stripe: '.class_basename($e));
        }

        try {
            $transfer = $existing->data[0] ?? null;

            if (! $transfer) {
                if (app(AccountStatusService::class)->effectiveStatus($creator) !== User::ACCOUNT_ACTIVE) {
                    return $payouts->markOnHold($payout, 'La cuenta del creador no está activa.');
                }

                $currency = strtolower((string) ($payout->currency ?: 'usd'));
                $amount = $payout->amount_local !== null
                    ? (int) round(((float) $payout->amount_local) * 100)
                    : (int) round(((float) $payout->amount_usd - (float) $payout->fee_usd) * 100);

                if ($amount <= 0) {
                    return $payouts->markFailed($payout, 'El monto del retiro no es válido.');
                }

                $balance = $this->platformBalance();
                if ($balance === null) {
                    return $payouts->markWaitingFunds($payout, 'No se pudo consultar el saldo de Stripe.');
                }
                $available = (int) ($balance['available'][$currency] ?? 0);
                if ($available < $amount) {
                    return $payouts->markWaitingFunds($payout, sprintf(
                        'Saldo disponible en Stripe: %s de %s %s.',
                        number_format($available / 100, 2),
                        number_format($amount / 100, 2),
                        strtoupper($currency),
                    ));
                }

                $transfer = $this->stripe()->transfers->create([
                    'amount' => $amount,
                    'currency' => $currency,
                    'destination' => $creator->stripe_account_id,
                    'transfer_group' => $group,
                    'metadata' => ['charbook_payout_id' => $payout->id, 'creator_id' => $creator->id],
                ], [
                    'idempotency_key' => "charbook-payout-{$payout->id}-a{$payout->attempt}",
                ]);
            }
        } catch (\Stripe\Exception\ApiErrorException $e) {
            if ($e->getStripeCode() === 'balance_insufficient') {
                return $payouts->markWaitingFunds($payout, 'Stripe indicó saldo insuficiente.', true);
            }

            $status = (int) $e->getHttpStatus();
            if ($status >= 400 && $status < 500 && ! in_array($status, [409, 429], true)) {
                return $payouts->markFailed($payout, $e->getMessage());
            }

            return $payouts->markUnconfirmed($payout, $e->getMessage());
        } catch (\Throwable $e) {
            return $payouts->markUnconfirmed($payout, class_basename($e));
        }

        return $payouts->markPaid($payout, (string) $transfer->id);
    }
}
