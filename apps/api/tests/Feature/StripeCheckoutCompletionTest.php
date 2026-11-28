<?php

namespace Tests\Feature;

use App\Models\RevenueEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use App\Services\UnresolvedStripeSubscriptionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * checkout.session.completed es SOLO una señal para sincronizar el estado ACTUAL de
 * la suscripción en Stripe. La metadata de la sesión (plan) NO es autoritativa: una
 * sesión antigua puede llegar tarde y degradaría el plan correcto.
 *
 * Todo hermético: el HttpClient del SDK se sustituye por un doble que devuelve el
 * objeto Subscription "vivo"; no hay llamadas reales a Stripe.
 */
class StripeCheckoutCompletionTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_PREMIUM = 'price_premium_test';
    private const PRICE_PLUS = 'price_plus_test';

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::create(2026, 7, 30, 12, 0, 0, 'UTC');
        Carbon::setTestNow($this->now);

        Config::set('services.stripe.secret', 'sk_test_checkout_completion');
        Config::set('services.stripe.webhook_secret', null);
        PlatformSettings::set('subs.premium_price_id', self::PRICE_PREMIUM);
        PlatformSettings::set('subs.premium_plus_price_id', self::PRICE_PLUS);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Instala el doble del SDK que devuelve la Subscription "viva" de Stripe. */
    private function stripeReturns(array $overrides = []): StubStripeHttpClient
    {
        $client = new StubStripeHttpClient(array_merge([
            'id' => 'sub_live',
            'object' => 'subscription',
            'status' => 'active',
            'customer' => 'cus_user',
            'current_period_end' => $this->now->copy()->addMonth()->getTimestamp(),
            'cancel_at_period_end' => false,
            'metadata' => [],
            'items' => [
                'object' => 'list',
                'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PLUS, 'object' => 'price']]],
            ],
        ], $overrides));
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    private function user(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'subscription_tier' => 'free',
            'stripe_customer_id' => 'cus_user',
        ], $attrs));
    }

    /** Evento checkout.session.completed de suscripción (metadata posiblemente stale). */
    private function checkoutEvent(User $user, array $meta = [], array $session = [], string $id = 'evt_checkout_1'): Event
    {
        return Event::constructFrom([
            'id' => $id,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => array_merge([
                'id' => 'cs_1',
                'object' => 'checkout.session',
                'subscription' => 'sub_live',
                'customer' => 'cus_user',
                'metadata' => array_merge([
                    'kind' => 'subscription',
                    'charbook_user_id' => (string) $user->id,
                ], $meta),
            ], $session)],
        ]);
    }

    private function handle(Event $event): void
    {
        app(StripeService::class)->handleWebhook($event);
    }

    private function localPlan(string $stripeSubId = 'sub_live'): ?string
    {
        return Subscription::where('stripe_subscription_id', $stripeSubId)->value('plan');
    }

    // ═══════════════ La metadata NO decide el plan ═══════════════

    public function test_stale_metadata_premium_does_not_downgrade_live_plus(): void
    {
        // (1) checkout antiguo dice premium; Stripe actual dice premium_plus.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, ['plan' => 'premium']));

        $this->assertSame('premium_plus', $this->localPlan());
        $this->assertSame('premium_plus', $user->fresh()->subscription_tier);
    }

    public function test_stale_metadata_plus_does_not_upgrade_live_premium(): void
    {
        // (2) metadata dice premium_plus; Stripe actual dice premium.
        $user = $this->user();
        $this->stripeReturns(['items' => [
            'object' => 'list',
            'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']]],
        ]]);

        $this->handle($this->checkoutEvent($user, ['plan' => 'premium_plus']));

        $this->assertSame('premium', $this->localPlan());
    }

    public function test_invalid_metadata_plan_is_ignored_live_price_decides(): void
    {
        // (3) metadata con plan inválido → se ignora; manda el price actual.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, ['plan' => 'diamante']));

        $this->assertSame('premium_plus', $this->localPlan());
    }

    public function test_missing_metadata_plan_still_syncs_from_stripe(): void
    {
        // (4) sin plan en metadata → la sincronización funciona igual.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user));

        $this->assertSame('premium_plus', $this->localPlan());
    }

    public function test_existing_plus_row_is_not_reverted_by_old_premium_metadata(): void
    {
        // (11)/(12)/(13) la fila local ya es Plus (p. ej. tras subscription.updated) y
        // llega tarde un checkout con metadata premium → sigue Plus.
        $user = $this->user();
        Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium_plus',
            'status' => 'active',
            'stripe_subscription_id' => 'sub_live',
            'current_period_end' => $this->now->copy()->addMonth(),
        ]);
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, ['plan' => 'premium']));

        $this->assertSame('premium_plus', $this->localPlan());
        $this->assertSame(1, Subscription::where('stripe_subscription_id', 'sub_live')->count());
    }

    // ═══════════════ Deduplicación e idempotencia ═══════════════

    public function test_duplicate_event_id_does_not_mutate_twice(): void
    {
        // (5) el mismo event.id se procesa una sola vez (ledger RevenueEvent).
        $user = $this->user();
        $this->stripeReturns();
        $event = $this->checkoutEvent($user, ['plan' => 'premium']);

        $this->handle($event);
        $this->handle($event);

        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_checkout_1')->count());
        $this->assertSame(1, Subscription::where('stripe_subscription_id', 'sub_live')->count());
        $this->assertSame('premium_plus', $this->localPlan());
    }

    public function test_two_events_same_created_different_ids_are_both_processed(): void
    {
        // (14) mismo event.created, IDs distintos → ninguno se descarta por orden
        // lexicográfico del id.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, [], [], 'evt_zzz'));
        $this->handle($this->checkoutEvent($user, [], ['id' => 'cs_2'], 'evt_aaa'));

        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_zzz')->count());
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_aaa')->count());
        $this->assertSame('premium_plus', $this->localPlan());
    }

    // ═══════════════ Asociación inconsistente → no muta ═══════════════

    public function test_missing_session_subscription_does_not_mutate(): void
    {
        // (6)
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, [], ['subscription' => null]));

        $this->assertSame(0, Subscription::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    public function test_subscription_of_another_customer_does_not_mutate(): void
    {
        // (7) la Subscription recuperada pertenece a otro customer.
        $user = $this->user();
        $this->stripeReturns(['customer' => 'cus_otro']);

        $this->handle($this->checkoutEvent($user));

        $this->assertSame(0, Subscription::count());
    }

    public function test_customer_not_matching_user_does_not_mutate(): void
    {
        // (8) el customer de la sesión no es el del usuario correlacionado.
        $user = $this->user(['stripe_customer_id' => 'cus_propio']);
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, [], ['customer' => 'cus_ajeno']));

        $this->assertSame(0, Subscription::count());
    }

    // ═══════════════ Price desconocido y error del proveedor ═══════════════

    /** Instantánea escalar de los campos de entitlement (comparable byte-for-byte). */
    private function entitlementSnapshot(Subscription $row): array
    {
        $row = $row->fresh();

        return [
            'plan' => $row->plan,
            'status' => $row->status,
            'current_period_end' => $row->current_period_end?->toIso8601String(),
            'cancel_at_period_end' => (bool) $row->cancel_at_period_end,
        ];
    }

    /** items con un único price desconocido. */
    private function unknownPriceItems(): array
    {
        return [
            'object' => 'list',
            'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => 'price_desconocido', 'object' => 'price']]],
        ];
    }

    public function test_unknown_price_does_not_touch_any_entitlement_field(): void
    {
        // (1 nuevo) La fila local NO cambia en NINGÚN campo de entitlement: ni plan,
        // ni status, ni periodo (no se extiende), ni cancel_at_period_end, ni el
        // caché de tier. El evento no se aplica y es reintentable.
        $user = $this->user(['subscription_tier' => 'premium_plus']);
        $row = Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium_plus',
            'status' => 'past_due',
            'stripe_subscription_id' => 'sub_live',
            'current_period_end' => $this->now->copy()->addDays(3),
            'cancel_at_period_end' => true,
        ]);
        $before = $this->entitlementSnapshot($row);

        // Stripe reporta active, periodo MUY futuro y price desconocido.
        $this->stripeReturns([
            'items' => $this->unknownPriceItems(),
            'current_period_end' => $this->now->copy()->addYear()->getTimestamp(),
            'cancel_at_period_end' => false,
        ]);

        $this->assertRetryable(fn () => $this->handle($this->checkoutEvent($user, ['plan' => 'premium'])));

        $this->assertSame($before, $this->entitlementSnapshot($row));
        $this->assertSame('premium_plus', $user->fresh()->subscription_tier); // syncUserTier no aplicado
        $this->assertSame(0, RevenueEvent::where('stripe_event_id', 'evt_checkout_1')->count());
    }

    public function test_ambiguous_items_do_not_mutate_anything(): void
    {
        // (2 nuevo) Dos items que resuelven a planes distintos → ambiguo → cero mutación.
        $user = $this->user();
        $row = Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => 'sub_live',
            'current_period_end' => $this->now->copy()->addDays(5),
        ]);
        $before = $this->entitlementSnapshot($row);
        $this->stripeReturns(['items' => [
            'object' => 'list',
            'data' => [
                ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']],
                ['id' => 'si_2', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PLUS, 'object' => 'price']],
            ],
        ]]);

        $this->assertRetryable(fn () => $this->handle($this->checkoutEvent($user, ['plan' => 'premium_plus'])));

        $this->assertSame($before, $this->entitlementSnapshot($row));
        $this->assertSame(0, RevenueEvent::where('stripe_event_id', 'evt_checkout_1')->count());
    }

    public function test_unknown_price_without_local_row_creates_nothing_and_no_ledger(): void
    {
        // (3 nuevo) Sin fila local: no se crea Subscription ni registro de dedupe, así
        // que el evento puede reintentarse tras corregir la configuración.
        $user = $this->user();
        $this->stripeReturns(['items' => $this->unknownPriceItems()]);

        $this->assertRetryable(fn () => $this->handle($this->checkoutEvent($user, ['plan' => 'premium'])));

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::where('stripe_event_id', 'evt_checkout_1')->count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    public function test_same_event_id_applies_after_price_is_configured(): void
    {
        // (4 nuevo) Ciclo completo: 1) price desconocido → retryable, sin ledger;
        // 2) se corrige la configuración; 3) el MISMO event.id se reenvía y se aplica;
        // 4) un tercer envío queda deduplicado sin mutar otra vez.
        $user = $this->user();
        $event = $this->checkoutEvent($user, ['plan' => 'premium']);

        $this->stripeReturns(['items' => [
            'object' => 'list',
            'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => 'price_nuevo_no_configurado', 'object' => 'price']]],
        ]]);
        $this->assertRetryable(fn () => $this->handle($event));
        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::where('stripe_event_id', 'evt_checkout_1')->count());

        // Se configura el price real y Stripe reenvía el mismo evento.
        PlatformSettings::set('subs.premium_plus_price_id', 'price_nuevo_no_configurado');
        $this->handle($event);

        $this->assertSame('premium_plus', $this->localPlan());
        $this->assertSame('premium_plus', $user->fresh()->subscription_tier);
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_checkout_1')->count());

        // Tercer envío: deduplicado, sin segunda mutación.
        $this->handle($event);
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_checkout_1')->count());
        $this->assertSame(1, Subscription::count());
    }

    // ═══════════════ invoice.paid: sin fallback inventado ═══════════════

    public function test_invoice_paid_with_unknown_price_and_no_local_row_does_not_attribute_premium(): void
    {
        // (5 nuevo) metadata dice premium, el price real es desconocido y no hay fila
        // local: no se crea Subscription, no se atribuye revenue a Premium y el evento
        // queda reintentable. La metadata se ignora por completo.
        $user = $this->user();
        ApiRequestor::setHttpClient(new StubStripeHttpClient([
            'id' => 'sub_live',
            'object' => 'subscription',
            'status' => 'active',
            'customer' => 'cus_user',
            'current_period_end' => $this->now->copy()->addMonth()->getTimestamp(),
            'cancel_at_period_end' => false,
            'metadata' => ['charbook_user_id' => (string) $user->id, 'plan' => 'premium'],
            'items' => $this->unknownPriceItems(),
        ]));

        $invoice = Event::constructFrom([
            'id' => 'evt_invoice_unknown',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'in_1',
                'object' => 'invoice',
                'customer' => 'cus_user',
                'subscription' => 'sub_live',
                'amount_paid' => 999,
                'paid' => true,
                'status' => 'paid',
            ]],
        ]);

        $this->assertRetryable(fn () => $this->handle($invoice));

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::whereIn('category', ['subscription_premium', 'subscription_plus'])->count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    public function test_invoice_paid_unknown_price_with_existing_row_mutates_nothing_then_retries(): void
    {
        // Política fail-closed de invoice.paid: aunque exista una fila Premium local,
        // un price no resoluble aborta el evento SIN mutar ni contabilizar. Tras
        // configurar el price, el MISMO event.id se procesa; un tercer envío queda
        // deduplicado.
        $user = $this->user(['subscription_tier' => 'premium']);
        $row = Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => 'sub_live',
            'current_period_end' => $this->now->copy()->addDays(4),
            'cancel_at_period_end' => false,
        ]);
        $before = $this->entitlementSnapshot($row);

        $stripeBody = [
            'id' => 'sub_live',
            'object' => 'subscription',
            'status' => 'active',
            'customer' => 'cus_user',
            'current_period_end' => $this->now->copy()->addYear()->getTimestamp(),
            'cancel_at_period_end' => false,
            'metadata' => ['charbook_user_id' => (string) $user->id, 'plan' => 'premium_plus'],
            'items' => [
                'object' => 'list',
                'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => 'price_sin_configurar', 'object' => 'price']]],
            ],
        ];
        ApiRequestor::setHttpClient(new StubStripeHttpClient($stripeBody));

        $invoice = Event::constructFrom([
            'id' => 'evt_invoice_retry',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'in_retry',
                'object' => 'invoice',
                'customer' => 'cus_user',
                'subscription' => 'sub_live',
                'amount_paid' => 1999,
                'paid' => true,
                'status' => 'paid',
            ]],
        ]);

        // 1) Price desconocido → retryable, cero mutación, cero revenue.
        $this->assertRetryable(fn () => $this->handle($invoice));

        $this->assertSame($before, $this->entitlementSnapshot($row));
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $this->assertSame(0, RevenueEvent::where('stripe_event_id', 'evt_invoice_retry')->count());
        $this->assertSame(0, RevenueEvent::whereIn('category', ['subscription_premium', 'subscription_plus', 'subscription_unresolved'])->count());

        // 2) Se configura el price real; Stripe reenvía el MISMO evento.
        PlatformSettings::set('subs.premium_price_id', 'price_sin_configurar');
        $this->handle($invoice);

        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_invoice_retry')->count());
        $this->assertSame(1, RevenueEvent::where('category', 'subscription_premium')->count());

        // 3) Tercer envío → deduplicado, sin segunda mutación.
        $this->handle($invoice);
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_invoice_retry')->count());
    }

    // ═══════════════ invoice.paid: el price vivo prevalece sobre el plan local ═══════════════

    /** invoice.paid con el price vivo indicado y metadata (ignorada). */
    private function invoicePaidWithLivePrice(User $user, string $livePriceId, string $metaPlan, string $eventId): void
    {
        ApiRequestor::setHttpClient(new StubStripeHttpClient([
            'id' => 'sub_live',
            'object' => 'subscription',
            'status' => 'active',
            'customer' => 'cus_user',
            'current_period_end' => $this->now->copy()->addMonth()->getTimestamp(),
            'cancel_at_period_end' => false,
            'metadata' => ['charbook_user_id' => (string) $user->id, 'plan' => $metaPlan],
            'items' => [
                'object' => 'list',
                'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => $livePriceId, 'object' => 'price']]],
            ],
        ]));

        $this->handle(Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => "in_{$eventId}",
                'object' => 'invoice',
                'customer' => 'cus_user',
                'subscription' => 'sub_live',
                'amount_paid' => 1999,
                'paid' => true,
                'status' => 'paid',
            ]],
        ]));
    }

    private function localRow(User $user, string $plan): Subscription
    {
        return Subscription::create([
            'user_id' => $user->id,
            'plan' => $plan,
            'status' => 'active',
            'stripe_subscription_id' => 'sub_live',
            'current_period_end' => $this->now->copy()->addDays(4),
        ]);
    }

    public function test_invoice_paid_live_plus_overrides_local_premium(): void
    {
        // (1)(4) local Premium + metadata Premium + Stripe vivo Plus → todo Plus.
        $user = $this->user(['subscription_tier' => 'premium']);
        $this->localRow($user, 'premium');

        $this->invoicePaidWithLivePrice($user, self::PRICE_PLUS, 'premium', 'evt_live_plus');

        $this->assertSame('premium_plus', $this->localPlan());
        $this->assertSame('premium_plus', $user->fresh()->subscription_tier);
        $this->assertSame(1, RevenueEvent::where('category', 'subscription_plus')->count());
        $this->assertSame(0, RevenueEvent::where('category', 'subscription_premium')->count());
    }

    public function test_invoice_paid_live_premium_overrides_local_plus(): void
    {
        // (2)(5) local Plus + metadata Plus + Stripe vivo Premium → todo Premium.
        $user = $this->user(['subscription_tier' => 'premium_plus']);
        $this->localRow($user, 'premium_plus');

        $this->invoicePaidWithLivePrice($user, self::PRICE_PREMIUM, 'premium_plus', 'evt_live_premium');

        $this->assertSame('premium', $this->localPlan());
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $this->assertSame(1, RevenueEvent::where('category', 'subscription_premium')->count());
        $this->assertSame(0, RevenueEvent::where('category', 'subscription_plus')->count());
    }

    public function test_invoice_paid_legacy_local_plan_is_corrected_by_live_price(): void
    {
        // (3) plan local legacy/desconocido + Stripe vivo Plus → prevalece Stripe y la
        // categoría es Plus (nunca cae por el "else" a Premium).
        $user = $this->user(['subscription_tier' => 'free']);
        $this->localRow($user, 'gold_legacy');

        $this->invoicePaidWithLivePrice($user, self::PRICE_PLUS, 'premium', 'evt_legacy');

        $this->assertSame('premium_plus', $this->localPlan());
        $this->assertSame(1, RevenueEvent::where('category', 'subscription_plus')->count());
        $this->assertSame(0, RevenueEvent::where('category', 'subscription_premium')->count());
    }

    // ═══════════════ Checkout participa en el ORDENAMIENTO ═══════════════

    /** Fila con marcadores de un evento posterior ya aplicado. */
    private function rowWithMarkers(User $user, array $attrs): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $user->id,
            'stripe_subscription_id' => 'sub_live',
        ], $attrs));
    }

    public function test_checkout_does_not_revive_a_newer_cancellation(): void
    {
        // (1) Una cancelación MÁS NUEVA ya aplicada gana: el checkout no restaura
        // active, ni extiende el periodo, ni cambia plan, tier o marcadores.
        $user = $this->user(['subscription_tier' => 'free']);
        $row = $this->rowWithMarkers($user, [
            'plan' => 'premium',
            'status' => 'canceled',
            'current_period_end' => $this->now->copy()->addDays(2),
            'cancel_at_period_end' => true,
            'stripe_last_event_created' => $this->now->getTimestamp() + 60, // más nuevo
            'stripe_last_event_priority' => 313,
            'stripe_last_event_id' => 'evt_deleted_newer',
        ]);
        $before = $this->entitlementSnapshot($row);
        $this->stripeReturns(); // vivo: active, Plus, periodo lejano

        $this->handle($this->checkoutEvent($user, ['plan' => 'premium_plus']));

        $this->assertSame($before, $this->entitlementSnapshot($row));
        $this->assertSame('free', $user->fresh()->subscription_tier); // (19) tier intacto
        $this->assertSame('evt_deleted_newer', $row->fresh()->stripe_last_event_id);
        // La decisión quedó registrada como stale, no como aplicada.
        $this->assertSame('stale', RevenueEvent::where('stripe_event_id', 'evt_checkout_1')->value('meta')['sync']);
    }

    public function test_checkout_does_not_override_a_newer_subscription_update(): void
    {
        // (2) subscription.updated más nuevo (a premium, periodo corto) prevalece.
        $user = $this->user(['subscription_tier' => 'premium']);
        $row = $this->rowWithMarkers($user, [
            'plan' => 'premium',
            'status' => 'active',
            'current_period_end' => $this->now->copy()->addDays(3),
            'cancel_at_period_end' => false,
            'stripe_last_event_created' => $this->now->getTimestamp() + 30,
            'stripe_last_event_priority' => 102,
            'stripe_last_event_id' => 'evt_updated_newer',
        ]);
        $before = $this->entitlementSnapshot($row);
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, ['plan' => 'premium_plus']));

        $this->assertSame($before, $this->entitlementSnapshot($row));
        $this->assertSame('premium', $user->fresh()->subscription_tier);
    }

    public function test_checkout_created_row_stores_ordering_markers(): void
    {
        // (3) La fila creada por checkout nace con marcadores...
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user));

        $row = Subscription::where('stripe_subscription_id', 'sub_live')->firstOrFail();
        $this->assertSame($this->now->getTimestamp(), $row->stripe_last_event_created);
        $this->assertSame('evt_checkout_1', $row->stripe_last_event_id);
        $this->assertNotNull($row->stripe_last_event_priority);

        // (4) ...y un customer.subscription.updated ANTIGUO no la modifica.
        $before = $this->entitlementSnapshot($row);
        $this->handle(Event::constructFrom([
            'id' => 'evt_old_update',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'created' => $this->now->getTimestamp() - 600,
            'data' => ['object' => [
                'id' => 'sub_live',
                'object' => 'subscription',
                'status' => 'canceled',
                'cancel_at_period_end' => true,
                'current_period_end' => $this->now->copy()->subDay()->getTimestamp(),
            ]],
        ]));

        $this->assertSame($before, $this->entitlementSnapshot($row));
        $this->assertSame('evt_checkout_1', $row->fresh()->stripe_last_event_id);
        $this->assertSame('premium_plus', $user->fresh()->subscription_tier);
    }

    // ═══════════════ Resolución de price: fail-closed estricto ═══════════════

    public function test_identical_price_ids_for_both_plans_are_ambiguous(): void
    {
        // (5) premium_price_id == premium_plus_price_id → ambiguo (antes ganaba Plus
        // por comprobarse primero) → retryable y cero mutación.
        PlatformSettings::set('subs.premium_price_id', 'price_igual');
        PlatformSettings::set('subs.premium_plus_price_id', 'price_igual');
        $user = $this->user();
        $this->stripeReturns(['items' => [
            'object' => 'list',
            'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => 'price_igual', 'object' => 'price']]],
        ]]);

        $this->assertRetryable(fn () => $this->handle($this->checkoutEvent($user)));

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    /**
     * (6)(7)(8)(9) Todo item debe resolverse: uno desconocido, dos planes distintos,
     * cero items o un price vacío hacen la suscripción no resoluble.
     */
    public function test_item_combinations_that_are_not_resolvable(): void
    {
        $known = ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PLUS, 'object' => 'price']];
        $unknown = ['id' => 'si_2', 'object' => 'subscription_item', 'price' => ['id' => 'price_desconocido', 'object' => 'price']];
        $premium = ['id' => 'si_3', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']];
        $empty = ['id' => 'si_4', 'object' => 'subscription_item', 'price' => ['id' => '', 'object' => 'price']];

        $cases = [
            'conocido + desconocido' => [$known, $unknown],
            'dos planes reconocidos' => [$known, $premium],
            'cero items' => [],
            'price vacío' => [$empty],
        ];

        foreach ($cases as $label => $items) {
            $user = $this->user();
            $this->stripeReturns(['items' => ['object' => 'list', 'data' => $items]]);

            $this->assertRetryable(
                fn () => $this->handle($this->checkoutEvent($user, [], [], 'evt_'.md5($label)))
            );
            $this->assertSame(0, Subscription::count(), "{$label}: no debe crear fila.");
            $this->assertSame(0, RevenueEvent::count(), "{$label}: no debe crear ledger.");
        }
    }

    public function test_repeated_items_resolving_to_same_plan_are_accepted(): void
    {
        // Varios items que resuelven al MISMO plan sí se aceptan.
        $item = ['object' => 'subscription_item', 'price' => ['id' => self::PRICE_PLUS, 'object' => 'price']];
        $user = $this->user();
        $this->stripeReturns(['items' => ['object' => 'list', 'data' => [
            ['id' => 'si_1'] + $item,
            ['id' => 'si_2'] + $item,
        ]]]);

        $this->handle($this->checkoutEvent($user));

        $this->assertSame('premium_plus', $this->localPlan());
    }

    // ═══════════════ Revenue del checkout: derivedPlan, nunca el local ═══════════════

    public function test_checkout_revenue_category_uses_live_plan_not_local_row(): void
    {
        // (10)(11) La fila local dice premium; el price vivo dice Plus → la categoría
        // del ledger es subscription_plus (jamás subscription_premium por defecto).
        $user = $this->user();
        Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => 'sub_live',
            'current_period_end' => $this->now->copy()->addDay(),
        ]);
        $this->stripeReturns(); // vivo: Plus

        $this->handle($this->checkoutEvent($user, ['plan' => 'premium']));

        $this->assertSame('subscription_plus', RevenueEvent::where('stripe_event_id', 'evt_checkout_1')->value('category'));
        $this->assertSame(0, RevenueEvent::where('category', 'subscription_premium')->count());
    }

    // ═══════════════ Asociación en invoice.paid ═══════════════

    /** invoice.paid con customers explícitos (factura vs suscripción viva). */
    private function invoicePaidWithCustomers(string $invoiceCustomer, string $subCustomer, int $metaUserId, string $eventId): void
    {
        ApiRequestor::setHttpClient(new StubStripeHttpClient([
            'id' => 'sub_live',
            'object' => 'subscription',
            'status' => 'active',
            'customer' => $subCustomer,
            'current_period_end' => $this->now->copy()->addMonth()->getTimestamp(),
            'cancel_at_period_end' => false,
            'metadata' => ['charbook_user_id' => (string) $metaUserId],
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']],
            ]],
        ]));

        $this->handle(Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => "in_{$eventId}",
                'object' => 'invoice',
                'customer' => $invoiceCustomer,
                'subscription' => 'sub_live',
                'amount_paid' => 999,
                'paid' => true,
                'status' => 'paid',
            ]],
        ]));
    }

    public function test_invoice_customer_not_matching_subscription_customer_mutates_nothing(): void
    {
        // (12) invoice.customer ≠ subscription.customer → cero mutación/revenue.
        $user = $this->user();
        $this->invoicePaidWithCustomers('cus_otro', 'cus_user', $user->id, 'evt_cust_mismatch');

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    public function test_invoice_customer_not_matching_user_mutates_nothing(): void
    {
        // (13) El usuario de la metadata no tiene ese customer persistido.
        $user = $this->user(['stripe_customer_id' => 'cus_user']);
        $this->invoicePaidWithCustomers('cus_ajeno', 'cus_ajeno', $user->id, 'evt_user_mismatch');

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_metadata_user_contradicting_local_row_mutates_nothing(): void
    {
        // (14) La metadata nombra a OTRO usuario que el dueño de la fila local: la
        // metadata no puede reatribuir el ingreso.
        $owner = $this->user(['stripe_customer_id' => 'cus_user']);
        $intruder = $this->user(['stripe_customer_id' => 'cus_user']);
        Subscription::create([
            'user_id' => $owner->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => 'sub_live',
            'current_period_end' => $this->now->copy()->addMonth(),
        ]);

        $this->invoicePaidWithCustomers('cus_user', 'cus_user', $intruder->id, 'evt_meta_intruder');

        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame('free', $owner->fresh()->subscription_tier);
        $this->assertSame('free', $intruder->fresh()->subscription_tier);
    }

    // ═══════════════ Fake estricto: una sola retrieve, URL exacta ═══════════════

    public function test_checkout_performs_exactly_one_retrieve_with_exact_url(): void
    {
        // (18) Una única llamada GET a /v1/subscriptions/sub_live.
        $user = $this->user();
        $client = $this->stripeReturns();

        $this->handle($this->checkoutEvent($user));

        $this->assertCount(1, $client->calls);
        $this->assertSame('get', $client->calls[0]['method']);
        $this->assertStringEndsWith('/v1/subscriptions/sub_live', $client->calls[0]['url']);
    }

    public function test_no_stripe_call_after_failed_association(): void
    {
        // Validaciones previas fallidas → ni siquiera se consulta a Stripe.
        $user = $this->user(['stripe_customer_id' => 'cus_persistido']);
        $client = $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, [], ['customer' => 'cus_distinto']));

        $this->assertSame([], $client->calls);
        $this->assertSame(0, Subscription::count());
    }

    // ═══════════════ Semántica de status intacta (fuera de checkout) ═══════════════

    /**
     * subscription.updated con estados no-active conserva su semántica (no se
     * colapsan a canceled) y ninguno concede entitlement.
     */
    public function test_subscription_updated_preserves_status_semantics(): void
    {
        foreach (['past_due', 'unpaid', 'incomplete', 'paused'] as $status) {
            $user = $this->user();
            $row = Subscription::create([
                'user_id' => $user->id,
                'plan' => 'premium',
                'status' => 'active',
                'stripe_subscription_id' => "sub_{$status}",
                'current_period_end' => $this->now->copy()->addMonth(),
            ]);

            $this->handle(Event::constructFrom([
                'id' => "evt_{$status}",
                'object' => 'event',
                'type' => 'customer.subscription.updated',
                'created' => $this->now->getTimestamp() + 10,
                'data' => ['object' => [
                    'id' => "sub_{$status}",
                    'object' => 'subscription',
                    'status' => $status,
                    'cancel_at_period_end' => false,
                    'current_period_end' => $this->now->copy()->addMonth()->getTimestamp(),
                ]],
            ]));

            // (15) el estado se PRESERVA exactamente (ya no se colapsa a canceled)...
            $this->assertSame($status, $row->fresh()->status, "{$status} debe conservarse.");
            // (16) ...y ninguno salvo active concede entitlement.
            $this->assertNull(app(\App\Services\UnlockService::class)->activePlan($user->fresh()));
        }
    }

    public function test_incomplete_expired_is_preserved_and_grants_nothing(): void
    {
        $user = $this->user();
        $row = Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => 'sub_ie',
            'current_period_end' => $this->now->copy()->addMonth(),
        ]);

        $this->handle(Event::constructFrom([
            'id' => 'evt_ie',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'created' => $this->now->getTimestamp() + 10,
            'data' => ['object' => [
                'id' => 'sub_ie',
                'object' => 'subscription',
                'status' => 'incomplete_expired',
                'cancel_at_period_end' => false,
                'current_period_end' => $this->now->copy()->addMonth()->getTimestamp(),
            ]],
        ]));

        $this->assertSame('incomplete_expired', $row->fresh()->status);
        $this->assertNull(app(\App\Services\UnlockService::class)->activePlan($user->fresh()));
    }

    public function test_unresolved_plan_returns_exact_http_500_from_webhook(): void
    {
        // (17) El endpoint del webhook devuelve EXACTAMENTE 500 (Stripe reintenta) y
        // no se muta ni se registra nada.
        $user = $this->user();
        $this->stripeReturns(['items' => [
            'object' => 'list',
            'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => 'price_desconocido', 'object' => 'price']]],
        ]]);

        $this->assertWebhookRetryable($this->checkoutEvent($user));

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    /** Ejecuta $fn y exige que lance (evento no aplicado → webhook retryable). */
    /**
     * Exige la excepción EXACTA de plan no resuelto (no un \Throwable cualquiera):
     * el evento no se aplicó y el webhook debe responder un status reintentable.
     */
    private function assertRetryable(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Se esperaba UnresolvedStripeSubscriptionPlan (evento no aplicado).');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->assertInstanceOf(UnresolvedStripeSubscriptionPlan::class, $e);
        }
    }

    /** El webhook HTTP devuelve exactamente 500 (Stripe reintenta) sin mutar. */
    private function assertWebhookRetryable(Event $event): void
    {
        $this->postJson('/api/webhooks/stripe', $event->toArray())->assertStatus(500);
    }

    public function test_stripe_retrieve_failure_does_not_mutate_and_allows_retry(): void
    {
        // (10) el retrieve falla → no muta, no usa metadata y la excepción sube para
        // que el webhook devuelva un status que Stripe reintenta.
        $user = $this->user();
        ApiRequestor::setHttpClient(new FailingStripeHttpClient);

        $this->expectException(\Throwable::class);

        try {
            $this->handle($this->checkoutEvent($user, ['plan' => 'premium_plus']));
        } finally {
            $this->assertSame(0, Subscription::count());
            $this->assertSame('free', $user->fresh()->subscription_tier);
        }
    }
}

/** Doble del HttpClient del SDK: devuelve siempre el objeto Subscription dado. */
final class StubStripeHttpClient implements ClientInterface
{
    /** @var list<array{method:string,url:string}> */
    public array $calls = [];

    public function __construct(private readonly array $subscription) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $this->calls[] = ['method' => strtolower((string) $method), 'url' => (string) $absUrl];

        return [json_encode($this->subscription, JSON_THROW_ON_ERROR), 200, []];
    }
}

/** Doble que simula un fallo del proveedor (500) para forzar el reintento. */
final class FailingStripeHttpClient implements ClientInterface
{
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        return [json_encode(['error' => ['type' => 'api_error', 'message' => 'stripe down']], JSON_THROW_ON_ERROR), 500, []];
    }
}
