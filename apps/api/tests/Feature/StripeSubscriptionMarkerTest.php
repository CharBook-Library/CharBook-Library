<?php

namespace Tests\Feature;

use App\Models\RevenueEvent;
use App\Models\StripeSubscriptionEventMarker;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Stripe\ApiRequestor;
use Stripe\Event;
use Tests\TestCase;

/**
 * Ordenamiento PERSISTENTE de eventos de suscripción.
 *
 * El marcador (stripe_subscription_event_markers) es la autoridad canónica y existe
 * por stripe_subscription_id aunque todavía NO exista la fila `subscriptions`: así un
 * customer.subscription.deleted/updated que llega antes que el checkout deja rastro y
 * bloquea a un evento posterior más antiguo, que antes podía crear la fila activa y
 * revivir una suscripción cancelada.
 *
 * Hermético: el HttpClient del SDK se sustituye por un doble; reloj congelado.
 */
class StripeSubscriptionMarkerTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_PREMIUM = 'price_premium_marker';
    private const PRICE_PLUS = 'price_plus_marker';
    private const SUB_ID = 'sub_marker';

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::create(2026, 8, 1, 12, 0, 0, 'UTC');
        Carbon::setTestNow($this->now);

        Config::set('services.stripe.secret', 'sk_test_marker');
        Config::set('services.stripe.webhook_secret', null);
        PlatformSettings::set('subs.premium_price_id', self::PRICE_PREMIUM);
        PlatformSettings::set('subs.premium_plus_price_id', self::PRICE_PLUS);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Carbon::setTestNow();
        RevenueEvent::flushEventListeners();
        parent::tearDown();
    }

    private function user(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'subscription_tier' => 'free',
            'stripe_customer_id' => 'cus_marker',
        ], $attrs));
    }

    /** Doble del SDK con la Subscription "viva". */
    private function stripeReturns(array $overrides = []): MarkerStubHttpClient
    {
        $client = new MarkerStubHttpClient(array_merge([
            'id' => self::SUB_ID,
            'object' => 'subscription',
            'status' => 'active',
            'customer' => 'cus_marker',
            'current_period_end' => $this->now->copy()->addMonth()->getTimestamp(),
            'cancel_at_period_end' => false,
            'metadata' => [],
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PLUS, 'object' => 'price']],
            ]],
        ], $overrides));
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    private function handle(Event $event): void
    {
        app(StripeService::class)->handleWebhook($event);
    }

    /** customer.subscription.* con el timestamp indicado. */
    private function subscriptionEvent(
        string $type,
        mixed $created,
        string $status = 'canceled',
        ?int $periodEnd = null,
        mixed $id = 'evt_sub',
        mixed $createdOverride = null,
        mixed $subId = self::SUB_ID,
    ): Event {
        return Event::constructFrom([
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'created' => $createdOverride ?? $created,
            'data' => ['object' => [
                'id' => $subId,
                'object' => 'subscription',
                'status' => $status,
                'cancel_at_period_end' => $status !== 'active',
                'current_period_end' => $periodEnd,
            ]],
        ]);
    }

    /** $created/$id se inyectan CRUDOS para poder probar identidades inválidas. */
    private function checkoutEvent(User $user, mixed $created, mixed $id = 'evt_checkout'): Event
    {
        return Event::constructFrom([
            'id' => $id,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => $created,
            'data' => ['object' => [
                'id' => 'cs_1',
                'object' => 'checkout.session',
                'subscription' => self::SUB_ID,
                'customer' => 'cus_marker',
                'metadata' => ['kind' => 'subscription', 'charbook_user_id' => (string) $user->id],
            ]],
        ]);
    }

    private function invoiceEvent(User $user, mixed $created, mixed $id = 'evt_invoice'): Event
    {
        return Event::constructFrom([
            'id' => $id,
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => $created,
            'data' => ['object' => [
                'id' => "in_{$id}",
                'object' => 'invoice',
                'customer' => 'cus_marker',
                'subscription' => self::SUB_ID,
                'amount_paid' => 999,
                'paid' => true,
                'status' => 'paid',
            ]],
        ]);
    }

    /** QueryException con el SQLSTATE indicado (PDOException expone $code público). */
    private function queryException(string $message, ?string $sqlState = null): QueryException
    {
        $previous = new \PDOException($message);
        if ($sqlState !== null) {
            // PDO rellena el SQLSTATE en $code (protegida en Exception).
            $code = new \ReflectionProperty(\Exception::class, 'code');
            $code->setAccessible(true);
            $code->setValue($previous, $sqlState);
        }

        return new QueryException('pgsql', 'insert into x', [], $previous);
    }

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

    private function marker(): ?StripeSubscriptionEventMarker
    {
        return StripeSubscriptionEventMarker::where('stripe_subscription_id', self::SUB_ID)->first();
    }

    // ═══════════════ Eventos sin fila local NO se pierden ═══════════════

    public function test_deleted_without_local_row_persists_marker(): void
    {
        // (3) Una cancelación previa a la existencia de la fila deja marcador.
        $this->handle($this->subscriptionEvent('customer.subscription.deleted', $this->now->getTimestamp() + 100));

        $marker = $this->marker();
        $this->assertNotNull($marker, 'El evento debe dejar marcador aunque no exista Subscription.');
        $this->assertSame($this->now->getTimestamp() + 100, $marker->last_event_created);
        $this->assertSame('customer.subscription.deleted', $marker->last_event_type);
        $this->assertSame(0, Subscription::count());
    }

    public function test_newer_cancellation_without_row_blocks_older_checkout(): void
    {
        // (1) EL CASO CRÍTICO: cancelación más nueva sin fila → un checkout ANTERIOR
        // no puede crear la fila ni conceder acceso.
        $user = $this->user();
        $this->handle($this->subscriptionEvent('customer.subscription.deleted', $this->now->getTimestamp() + 100));

        $this->stripeReturns();
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));

        $this->assertSame(0, Subscription::count(), 'Un checkout antiguo no debe crear la fila.');
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertSame('customer.subscription.deleted', $this->marker()->last_event_type);
    }

    public function test_newer_update_without_row_blocks_older_checkout(): void
    {
        // (2) Igual con customer.subscription.updated más nuevo.
        $user = $this->user();
        $this->handle($this->subscriptionEvent(
            'customer.subscription.updated',
            $this->now->getTimestamp() + 100,
            'unpaid',
            null,
            'evt_updated_newer',
        ));

        $this->stripeReturns();
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));

        $this->assertSame(0, Subscription::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    public function test_newer_checkout_supersedes_older_marker(): void
    {
        // (4) Un checkout MÁS NUEVO sí supera un marcador antiguo.
        $user = $this->user();
        $this->handle($this->subscriptionEvent('customer.subscription.deleted', $this->now->getTimestamp() - 100));

        $this->stripeReturns();
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));

        $this->assertSame(1, Subscription::count());
        $this->assertSame('premium_plus', Subscription::first()->plan);
        $this->assertSame('premium_plus', $user->fresh()->subscription_tier);
        $this->assertSame('evt_checkout', $this->marker()->last_event_id);
    }

    public function test_older_invoice_does_not_create_row_against_newer_marker(): void
    {
        // (5) invoice.paid antiguo frente a marcador de cancelación más nuevo.
        $user = $this->user();
        $this->handle($this->subscriptionEvent('customer.subscription.deleted', $this->now->getTimestamp() + 100));

        $this->stripeReturns();
        $this->handle($this->invoiceEvent($user, $this->now->getTimestamp()));

        $this->assertSame(0, Subscription::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertSame('customer.subscription.deleted', $this->marker()->last_event_type);
    }

    // ═══════════════ Materialización bajo un marcador activo sin fila ═══════════════

    public function test_same_second_active_created_with_higher_event_id_does_not_block_checkout(): void
    {
        // Mismo segundo, misma prioridad y mismo periodo: antes decidía el event.id y,
        // si el de created ordenaba después, el checkout quedaba stale → cobro sin
        // Premium. Ahora la fila se crea y el marcador no retrocede.
        $user = $this->user();
        $ts = $this->now->getTimestamp();
        $period = $this->now->copy()->addMonth()->getTimestamp();
        $this->handle($this->subscriptionEvent('customer.subscription.created', $ts, 'active', $period, 'evt_z_created'));

        $this->stripeReturns();
        $this->handle($this->checkoutEvent($user, $ts, 'evt_a_checkout'));

        $row = Subscription::where('stripe_subscription_id', self::SUB_ID)->firstOrFail();
        $this->assertSame('premium_plus', $row->plan);
        $this->assertSame('active', $row->status);
        $this->assertSame($period, $row->current_period_end?->getTimestamp());
        $this->assertSame('premium_plus', $user->fresh()->subscription_tier);

        $marker = $this->marker();
        $this->assertSame('evt_z_created', $marker->last_event_id, 'El marcador no debe retroceder.');
        $this->assertSame($marker->last_event_created, $row->stripe_last_event_created);
        $this->assertSame($marker->last_event_priority, $row->stripe_last_event_priority);
        $this->assertSame($marker->last_event_id, $row->stripe_last_event_id);
    }

    public function test_newer_active_update_without_row_does_not_block_older_checkout(): void
    {
        // Stripe no garantiza el orden de entrega: un updated activo más nuevo puede
        // procesarse antes que el checkout. Sin fila, eso no puede dejarlo sin Premium.
        $user = $this->user();
        $newer = $this->now->getTimestamp() + 100;
        $this->handle($this->subscriptionEvent(
            'customer.subscription.updated',
            $newer,
            'active',
            $this->now->copy()->addMonth()->getTimestamp(),
            'evt_updated_newer',
        ));

        $this->stripeReturns();
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));

        $this->assertSame(1, Subscription::count());
        $this->assertSame('premium_plus', $user->fresh()->subscription_tier);
        $this->assertSame($newer, $this->marker()->last_event_created);
        $this->assertSame('evt_updated_newer', $this->marker()->last_event_id);
    }

    public function test_newer_active_marker_does_not_block_older_invoice_without_row(): void
    {
        $user = $this->user();
        $this->handle($this->subscriptionEvent(
            'customer.subscription.created',
            $this->now->getTimestamp() + 100,
            'active',
            $this->now->copy()->addMonth()->getTimestamp(),
            'evt_created_newer',
        ));

        $this->stripeReturns([
            'metadata' => ['charbook_user_id' => (string) $user->id],
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']],
            ]],
        ]);
        $this->handle($this->invoiceEvent($user, $this->now->getTimestamp()));

        $this->assertSame(1, Subscription::count());
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $this->assertSame(1, RevenueEvent::where('stripe_invoice_id', 'in_evt_invoice')->count());
        $this->assertSame('evt_created_newer', $this->marker()->last_event_id);
    }

    public function test_same_second_past_due_marker_still_blocks_checkout(): void
    {
        // La materialización solo cubre marcadores que conceden acceso: un estado
        // sin acceso (past_due) del mismo segundo sigue ganando, fail-closed.
        $user = $this->user();
        $ts = $this->now->getTimestamp();
        $this->handle($this->subscriptionEvent('customer.subscription.updated', $ts, 'past_due', null, 'evt_past_due'));

        $this->stripeReturns();
        $this->handle($this->checkoutEvent($user, $ts));

        $this->assertSame(0, Subscription::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertSame('evt_past_due', $this->marker()->last_event_id);
    }

    public function test_repeated_materializing_checkout_is_a_stable_duplicate(): void
    {
        $user = $this->user();
        $ts = $this->now->getTimestamp();
        $this->handle($this->subscriptionEvent('customer.subscription.created', $ts + 100, 'active', null, 'evt_created_newer'));

        $this->stripeReturns();
        $checkout = $this->checkoutEvent($user, $ts);
        $this->handle($checkout);
        $this->handle($checkout);

        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_checkout')->count());
    }

    // ═══════════════ event.created ausente o inválido ═══════════════

    public function test_checkout_without_event_created_does_not_create_or_grant(): void
    {
        // (6) Sin timestamp del proveedor no se crea fila ni se concede acceso.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, 0));

        $this->assertSame(0, Subscription::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertNull($this->marker()?->last_event_created);
    }

    public function test_invoice_without_event_created_does_not_create_or_grant(): void
    {
        // (7) Misma política para invoice.paid.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->invoiceEvent($user, 0));

        $this->assertSame(0, Subscription::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    // ═══════════════ PostgreSQL: clasificación 23505 ═══════════════

    public function test_unique_violation_classifier_accepts_only_23505(): void
    {
        // (8)(9) Solo un 23505 (o el UNIQUE de SQLite) cuenta como colisión; cualquier
        // otro error de base se propaga en vez de ocultarse.
        $service = app(StripeService::class);
        $classify = new \ReflectionMethod($service, 'isUniqueViolation');

        $this->assertTrue(
            $classify->invoke($service, $this->queryException('duplicate key value violates unique constraint', '23505')),
            'PostgreSQL 23505 es una colisión de unicidad.'
        );
        $this->assertTrue(
            $classify->invoke($service, $this->queryException('UNIQUE constraint failed: subscriptions.stripe_subscription_id')),
            'SQLite expresa el UNIQUE en el mensaje.'
        );
        $this->assertFalse(
            $classify->invoke($service, $this->queryException('null value in column violates not-null constraint', '23502')),
            '23502 no es una colisión de unicidad.'
        );
        $this->assertFalse(
            $classify->invoke($service, $this->queryException('deadlock detected', '40P01')),
            'Un deadlock debe propagarse, no tratarse como colisión.'
        );
        $this->assertFalse(
            $classify->invoke($service, $this->queryException('connection refused', '08006')),
            'Un fallo de conexión debe propagarse.'
        );
    }

    public function test_marker_creation_never_throws_on_repeat(): void
    {
        // (10) ensureSubscriptionMarker usa insertOrIgnore: repetirlo no lanza, así que
        // JAMÁS se consulta dentro de una transacción PostgreSQL abortada.
        $service = app(StripeService::class);
        $ensure = new \ReflectionMethod($service, 'ensureSubscriptionMarker');

        $ensure->invoke($service, self::SUB_ID);
        $ensure->invoke($service, self::SUB_ID);
        $ensure->invoke($service, self::SUB_ID);

        $this->assertSame(1, StripeSubscriptionEventMarker::where('stripe_subscription_id', self::SUB_ID)->count());
    }

    public function test_two_creators_end_with_a_single_subscription(): void
    {
        // (11) Dos entregas del mismo checkout (ids distintos) → una sola fila.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp(), 'evt_a'));
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp() + 1, 'evt_b'));

        $this->assertSame(1, Subscription::where('stripe_subscription_id', self::SUB_ID)->count());
        $this->assertSame(1, StripeSubscriptionEventMarker::count());
    }

    public function test_legacy_row_seeds_marker_without_losing_ordering(): void
    {
        // (12) Una fila legacy (con stripe_last_event_*) inicializa el marcador con
        // esos valores, de modo que no pierde su ordenamiento previo.
        $user = $this->user();
        Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium_plus',
            'status' => 'canceled',
            'stripe_subscription_id' => self::SUB_ID,
            'current_period_end' => $this->now->copy()->addDays(2),
            'stripe_last_event_created' => $this->now->getTimestamp() + 500,
            'stripe_last_event_priority' => 313,
            'stripe_last_event_id' => 'evt_legacy',
        ]);

        $this->stripeReturns();
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));

        $marker = $this->marker();
        $this->assertSame($this->now->getTimestamp() + 500, $marker->last_event_created);
        $this->assertSame('evt_legacy', $marker->last_event_id);
        // El checkout antiguo no pudo aplicar.
        $this->assertSame('canceled', Subscription::first()->status);
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    // ═══════════════ Desempate: el periodo nunca se acorta ═══════════════

    public function test_equal_timestamp_and_priority_shorter_period_is_stale(): void
    {
        // (13) Mismo ts/prioridad + periodo MENOR → stale (antes lo acortaba).
        $user = $this->user();
        $ts = $this->now->getTimestamp();
        $long = $this->now->copy()->addMonth()->getTimestamp();
        $short = $this->now->copy()->addDays(2)->getTimestamp();

        $this->handle($this->subscriptionEvent('customer.subscription.updated', $ts, 'active', $long, 'evt_1'));
        $this->handle($this->subscriptionEvent('customer.subscription.updated', $ts, 'active', $short, 'evt_2'));

        $this->assertSame($long, $this->marker()->last_current_period_end);
    }

    public function test_equal_timestamp_and_priority_longer_period_applies(): void
    {
        // (14) Mismo ts/prioridad + periodo MAYOR → aplica.
        $ts = $this->now->getTimestamp();
        $short = $this->now->copy()->addDays(2)->getTimestamp();
        $long = $this->now->copy()->addMonth()->getTimestamp();

        $this->handle($this->subscriptionEvent('customer.subscription.updated', $ts, 'active', $short, 'evt_1'));
        $this->handle($this->subscriptionEvent('customer.subscription.updated', $ts, 'active', $long, 'evt_2'));

        $this->assertSame($long, $this->marker()->last_current_period_end);
    }

    public function test_higher_priority_can_revoke_with_shorter_period(): void
    {
        // (15) Una revocación real (mayor prioridad) SÍ puede acortar.
        $ts = $this->now->getTimestamp();
        $long = $this->now->copy()->addMonth()->getTimestamp();
        $short = $this->now->copy()->subDay()->getTimestamp();

        $this->handle($this->subscriptionEvent('customer.subscription.updated', $ts, 'active', $long, 'evt_1'));
        $this->handle($this->subscriptionEvent('customer.subscription.deleted', $ts, 'canceled', $short, 'evt_2'));

        $this->assertSame($short, $this->marker()->last_current_period_end);
        $this->assertSame('customer.subscription.deleted', $this->marker()->last_event_type);
    }

    // ═══════════════ item.plan.id ya no se acepta ═══════════════

    public function test_item_plan_id_without_price_is_rejected(): void
    {
        // (16) Sin item.price.id no se resuelve, aunque item.plan.id sea reconocido.
        $user = $this->user();
        $this->stripeReturns(['items' => ['object' => 'list', 'data' => [
            ['id' => 'si_1', 'object' => 'subscription_item', 'plan' => ['id' => self::PRICE_PLUS, 'object' => 'plan']],
        ]]]);

        try {
            $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));
            $this->fail('Se esperaba UnresolvedStripeSubscriptionPlan.');
        } catch (\App\Services\UnresolvedStripeSubscriptionPlan $e) {
            // esperado
        }

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::count());
    }

    // ═══════════════ Atomicidad estado + tier + ledger ═══════════════

    public function test_ledger_failure_rolls_back_subscription_and_tier(): void
    {
        // (18)(19) Si la creación del RevenueEvent falla, la Subscription y el tier
        // deben revertirse: no puede quedar estado confirmado sin ledger.
        $user = $this->user();
        $this->stripeReturns();

        RevenueEvent::creating(function (): void {
            throw new \RuntimeException('ledger caido');
        });

        try {
            $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));
            $this->fail('Se esperaba el fallo del ledger.');
        } catch (\RuntimeException $e) {
            $this->assertSame('ledger caido', $e->getMessage());
        }

        $this->assertSame(0, Subscription::count(), 'La Subscription debe revertirse.');
        $this->assertSame('free', $user->fresh()->subscription_tier, 'El tier debe revertirse.');
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_same_event_repeated_is_stable_duplicate(): void
    {
        // (20) El mismo evento repetido no muta dos veces y responde estable.
        $user = $this->user();
        $this->stripeReturns();
        $event = $this->checkoutEvent($user, $this->now->getTimestamp());

        $this->handle($event);
        $this->handle($event);

        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_checkout')->count());
    }

    // ═══════════════ Orden único de locks: marcador → Subscription ═══════════════

    /**
     * Orden de adquisición observado en el log de consultas. En SQLite `FOR UPDATE`
     * no se emite, pero el ORDEN de los SELECT sobre cada tabla sí es observable y es
     * exactamente lo que evita el deadlock: marcador primero, Subscription después.
     * (Limitación declarada: esto NO reproduce locks reales de PostgreSQL.)
     *
     * @return list<string> tablas en el orden en que se consultaron
     */
    private function lockOrderDuring(callable $fn): array
    {
        $order = [];
        // RefreshDatabase ya envuelve el test en una transacción: el nivel BASE es el
        // de partida y solo cuentan las consultas por encima de él, es decir las de
        // la transacción del webhook.
        $baseLevel = \Illuminate\Support\Facades\DB::transactionLevel();

        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$order, $baseLevel): void {
            // Solo cuentan las adquisiciones DENTRO de la transacción: las lecturas
            // previas sin lock (resolución de usuario/asociación) no participan en el
            // orden de bloqueo y no pueden provocar deadlocks.
            if (\Illuminate\Support\Facades\DB::transactionLevel() <= $baseLevel) {
                return;
            }

            foreach (['stripe_subscription_event_markers', 'subscriptions'] as $table) {
                if (str_contains($query->sql, "select * from \"{$table}\"")
                    && ! in_array($table, $order, true)) {
                    $order[] = $table;
                }
            }
        });

        $fn();

        return $order;
    }

    public function test_invoice_locks_marker_before_subscription(): void
    {
        // (1) invoice.paid con fila existente adquiere el marcador ANTES que la
        // Subscription (antes lo hacía al revés: riesgo de deadlock).
        $user = $this->user(['subscription_tier' => 'premium']);
        Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => self::SUB_ID,
            'current_period_end' => $this->now->copy()->addMonth(),
        ]);
        $this->stripeReturns(['items' => ['object' => 'list', 'data' => [
            ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']],
        ]]]);

        $order = $this->lockOrderDuring(fn () => $this->handle(
            $this->invoiceEvent($user, $this->now->getTimestamp() + 60, 'evt_lock_order')
        ));

        $markerAt = array_search('stripe_subscription_event_markers', $order, true);
        $subAt = array_search('subscriptions', $order, true);

        $this->assertNotFalse($markerAt, 'Debe consultarse el marcador.');
        $this->assertNotFalse($subAt, 'Debe consultarse la Subscription.');
        $this->assertLessThan($subAt, $markerAt, 'El marcador debe bloquearse ANTES que la Subscription.');
    }

    public function test_checkout_locks_marker_before_subscription(): void
    {
        $user = $this->user();
        $this->stripeReturns();

        $order = $this->lockOrderDuring(fn () => $this->handle(
            $this->checkoutEvent($user, $this->now->getTimestamp())
        ));

        $markerAt = array_search('stripe_subscription_event_markers', $order, true);
        $subAt = array_search('subscriptions', $order, true);

        $this->assertNotFalse($markerAt);
        $this->assertNotFalse($subAt);
        $this->assertLessThan($subAt, $markerAt);
    }

    // ═══════════════ Invoice: status VIVO, nunca active fijo ═══════════════

    /** invoice.paid con el status vivo indicado en la suscripción de Stripe. */
    private function invoicePaidWithLiveStatus(User $user, string $liveStatus, string $eventId): void
    {
        $this->stripeReturns([
            'status' => $liveStatus,
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']],
            ]],
        ]);

        $this->handle($this->invoiceEvent($user, $this->now->getTimestamp() + 50, $eventId));
    }

    /**
     * Un invoice pagado NO reactiva una suscripción que Stripe reporta como no
     * activa: se guarda el status real y no se concede entitlement.
     *
     * @dataProvider nonActiveLiveStatuses
     */
    public function test_paid_invoice_does_not_reactivate_non_active_subscription(string $liveStatus): void
    {
        $user = $this->user(['subscription_tier' => 'premium']);
        Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => self::SUB_ID,
            'current_period_end' => $this->now->copy()->addMonth(),
        ]);

        $this->invoicePaidWithLiveStatus($user, $liveStatus, 'evt_inv_'.$liveStatus);

        $this->assertSame($liveStatus, Subscription::first()->status, "El status vivo {$liveStatus} debe guardarse.");
        $this->assertSame('free', $user->fresh()->subscription_tier, 'No debe conceder entitlement.');
        $this->assertNull(app(\App\Services\UnlockService::class)->activePlan($user->fresh()));
    }

    public static function nonActiveLiveStatuses(): array
    {
        return [
            'canceled' => ['canceled'],
            'paused' => ['paused'],
            'unpaid' => ['unpaid'],
            'incomplete' => ['incomplete'],
        ];
    }

    // ═══════════════ Identidad del evento estrictamente validada ═══════════════

    /**
     * event.created inválido (float, bool, string numérico, vacío, negativo…) no
     * puede crear, conceder, marcar NI contabilizar.
     *
     * @dataProvider invalidEventCreatedValues
     */
    public function test_invalid_event_created_is_rejected_everywhere(mixed $created): void
    {
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, $created));

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::count(), 'Un evento inválido nunca contabiliza.');
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertNull($this->marker()?->last_event_created);
    }

    public static function invalidEventCreatedValues(): array
    {
        return [
            'float' => [1700000000.5],
            'true' => [true],
            'false' => [false],
            'string numérico' => ['1700000000'],
            'string vacío' => [''],
            'texto' => ['ayer'],
            'cero' => [0],
            'negativo' => [-5],
            'null' => [null],
        ];
    }

    public function test_invalid_invoice_event_never_records_revenue(): void
    {
        // (13) Un invoice con timestamp inválido no llega a recordInvoiceRevenue.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->invoiceEvent($user, 'no-es-un-timestamp'));

        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, Subscription::count());
    }

    /** @dataProvider invalidEventIds */
    public function test_invalid_event_id_is_rejected(mixed $id): void
    {
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp(), $id));

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::count());
    }

    public static function invalidEventIds(): array
    {
        return [
            'vacío' => [''],
            'solo espacios' => ['   '],
            'numérico' => [12345],
            'demasiado largo' => [str_repeat('e', 121)],
        ];
    }

    public function test_empty_subscription_id_is_rejected(): void
    {
        // (12) subscription ID vacío → ni marcador ni fila ni revenue.
        $user = $this->user();
        $this->stripeReturns();

        $event = $this->checkoutEvent($user, $this->now->getTimestamp());
        $event->data->object->subscription = '   ';
        $this->handle($event);

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, StripeSubscriptionEventMarker::count());
        $this->assertSame(0, RevenueEvent::count());
    }

    // ═══════════════ Invoice sin fila: una sola transacción ═══════════════

    public function test_invoice_without_row_creates_state_tier_and_revenue_together(): void
    {
        // (2) Sin fila local, el invoice aplicable crea estado, tier y revenue.
        $user = $this->user();
        $this->stripeReturns([
            // Sin fila local, la asociación exige el usuario correlacionado en la
            // metadata viva y con ese customer ya persistido.
            'metadata' => ['charbook_user_id' => (string) $user->id],
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']],
            ]],
        ]);

        $this->handle($this->invoiceEvent($user, $this->now->getTimestamp()));

        $this->assertSame(1, Subscription::count());
        $this->assertSame('premium', Subscription::first()->plan);
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $this->assertSame(1, RevenueEvent::where('category', 'subscription_premium')->count());
    }

    public function test_ledger_failure_rolls_back_invoice_without_row(): void
    {
        // (3) Si el ledger falla, se revierten fila, tier y marcador.
        $user = $this->user();
        $this->stripeReturns([
            // Sin fila local, la asociación exige el usuario correlacionado en la
            // metadata viva y con ese customer ya persistido.
            'metadata' => ['charbook_user_id' => (string) $user->id],
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']],
            ]],
        ]);

        RevenueEvent::creating(function (): void {
            throw new \RuntimeException('ledger caido');
        });

        try {
            $this->handle($this->invoiceEvent($user, $this->now->getTimestamp()));
            $this->fail('Se esperaba el fallo del ledger.');
        } catch (\RuntimeException $e) {
            $this->assertSame('ledger caido', $e->getMessage());
        }

        $this->assertSame(0, Subscription::count(), 'La fila debe revertirse.');
        $this->assertSame('free', $user->fresh()->subscription_tier, 'El tier debe revertirse.');
        $this->assertSame(0, RevenueEvent::count());
        $this->assertNull($this->marker()?->last_event_created, 'El marcador debe revertirse.');
    }

    // ═══════════════ Dedupe concurrente y 23505 ═══════════════

    public function test_second_worker_with_same_event_id_is_duplicate_without_500(): void
    {
        // (14) Simula que B pasó el guard exterior: el guard interno bajo lock lo
        // detiene sin segunda mutación, sin excepción unique y sin 500.
        $user = $this->user();
        $this->stripeReturns();
        $event = $this->checkoutEvent($user, $this->now->getTimestamp());

        $this->handle($event);
        $planAfterFirst = Subscription::first()->plan;
        $markerAfterFirst = $this->marker()->last_event_id;

        // Segunda entrega del MISMO event.id (el guard exterior ya no lo evita
        // porque forzamos la llamada al núcleo de nuevo).
        $this->handle($event);

        $this->assertSame(1, Subscription::count());
        $this->assertSame($planAfterFirst, Subscription::first()->plan);
        $this->assertSame($markerAfterFirst, $this->marker()->last_event_id);
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_checkout')->count());
    }

    // ═══════════════ Seed legacy del marcador ═══════════════

    public function test_empty_marker_is_seeded_from_legacy_row_under_lock(): void
    {
        // (17) Marcador ya existente pero vacío + fila legacy → se inicializa.
        $user = $this->user();
        Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium_plus',
            'status' => 'canceled',
            'stripe_subscription_id' => self::SUB_ID,
            'current_period_end' => $this->now->copy()->addDays(2),
            'stripe_last_event_created' => $this->now->getTimestamp() + 500,
            'stripe_last_event_priority' => 313,
            'stripe_last_event_id' => 'evt_legacy',
        ]);
        StripeSubscriptionEventMarker::create(['stripe_subscription_id' => self::SUB_ID]); // vacío

        $this->stripeReturns();
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));

        $marker = $this->marker();
        $this->assertSame($this->now->getTimestamp() + 500, $marker->last_event_created);
        $this->assertSame('evt_legacy', $marker->last_event_id);
        $this->assertSame('canceled', Subscription::first()->status, 'El checkout antiguo no aplicó.');
    }

    public function test_marker_with_newer_event_is_not_degraded_by_legacy_row(): void
    {
        // (18) Marcador nuevo + fila legacy vieja → el marcador NO se degrada.
        $user = $this->user();
        Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => self::SUB_ID,
            'current_period_end' => $this->now->copy()->addMonth(),
            'stripe_last_event_created' => $this->now->getTimestamp() - 900,
            'stripe_last_event_priority' => 101,
            'stripe_last_event_id' => 'evt_legacy_viejo',
        ]);
        StripeSubscriptionEventMarker::create([
            'stripe_subscription_id' => self::SUB_ID,
            'last_event_created' => $this->now->getTimestamp() + 900,
            'last_event_priority' => 313,
            'last_event_id' => 'evt_marker_nuevo',
        ]);

        $this->stripeReturns();
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));

        $this->assertSame($this->now->getTimestamp() + 900, $this->marker()->last_event_created);
        $this->assertSame('evt_marker_nuevo', $this->marker()->last_event_id);
    }

    // ═══════════════ marker_only estable ═══════════════

    public function test_repeated_marker_only_event_is_stable(): void
    {
        // (20) Reenviar exactamente el mismo evento marker_only no vuelve a conceder,
        // no crea fila, no crea revenue y no reescribe el marcador (ni updated_at).
        $user = $this->user();
        $event = $this->subscriptionEvent('customer.subscription.deleted', $this->now->getTimestamp() + 100);

        $fields = ['last_event_created', 'last_event_priority', 'last_event_id', 'last_event_type', 'last_current_period_end'];

        $this->handle($event);
        $first = $this->marker()->only($fields);
        $firstUpdatedAt = $this->marker()->updated_at?->toIso8601String();

        // El reloj AVANZA: si el reenvío escribiera accidentalmente el marcador, su
        // updated_at cambiaría (con el reloj congelado el test no lo detectaría).
        Carbon::setTestNow($this->now->copy()->addMinute());

        $this->handle($event);

        $this->assertSame($first, $this->marker()->only($fields));
        $this->assertSame($firstUpdatedAt, $this->marker()->updated_at?->toIso8601String(), 'updated_at debe permanecer intacto pese al avance del reloj.');
        $this->assertSame(0, Subscription::count());
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertSame(0, RevenueEvent::where('stripe_event_id', 'evt_sub')->count());
    }

    // ═══════════════ ID normalizado como única representación ═══════════════

    public function test_trimmed_event_id_is_used_everywhere_and_dedupes(): void
    {
        // El id llega con espacios: marcador, ledger y columnas legacy deben guardar
        // exactamente el valor recortado, y un reenvío con el id limpio es el MISMO
        // evento.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp(), '  evt_valid_1  '));

        $this->assertSame('evt_valid_1', $this->marker()->last_event_id);
        $this->assertSame('evt_valid_1', Subscription::first()->stripe_last_event_id);
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_valid_1')->count());

        // Reenvío con el id ya limpio → duplicado, sin segunda mutación.
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp() + 5, 'evt_valid_1'));

        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_valid_1')->count());
        $this->assertSame(1, Subscription::count());
    }

    // ═══════════════ customer.subscription.* pasa por el núcleo ═══════════════

    public function test_subscription_event_seeds_marker_from_legacy_row_and_is_stale(): void
    {
        // El seed legacy (antes ausente en esta ruta) hace que un updated ANTIGUO
        // quede stale y no degrade plan, status, periodo ni tier.
        $user = $this->user(['subscription_tier' => 'premium_plus']);
        $row = Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium_plus',
            'status' => 'active',
            'stripe_subscription_id' => self::SUB_ID,
            'current_period_end' => $this->now->copy()->addMonth(),
            'stripe_last_event_created' => $this->now->getTimestamp() + 900,
            'stripe_last_event_priority' => 102,
            'stripe_last_event_id' => 'evt_legacy_reciente',
        ]);
        StripeSubscriptionEventMarker::create(['stripe_subscription_id' => self::SUB_ID]); // vacío
        $before = $this->entitlementSnapshot($row);

        $this->handle($this->subscriptionEvent(
            'customer.subscription.updated',
            $this->now->getTimestamp(), // ANTIGUO respecto al legacy
            'canceled',
            $this->now->copy()->subDay()->getTimestamp(),
            'evt_old_update',
        ));

        $this->assertSame($before, $this->entitlementSnapshot($row));
        $this->assertSame('premium_plus', $user->fresh()->subscription_tier);
        $this->assertSame('evt_legacy_reciente', $this->marker()->last_event_id);
    }

    /**
     * customer.subscription.* rechaza los mismos timestamps inválidos que checkout e
     * invoice: sin marcador, sin mutación, sin traza.
     *
     * @dataProvider invalidEventCreatedValues
     */
    public function test_subscription_event_rejects_invalid_created(mixed $created): void
    {
        $user = $this->user(['subscription_tier' => 'premium']);
        Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => self::SUB_ID,
            'current_period_end' => $this->now->copy()->addMonth(),
        ]);

        $this->handle($this->subscriptionEvent('customer.subscription.deleted', $created, 'canceled', null, 'evt_bad'));

        $this->assertSame('active', Subscription::first()->status, 'No debe mutar.');
        $this->assertSame(0, StripeSubscriptionEventMarker::count(), 'No debe crear marcador.');
        $this->assertSame(0, RevenueEvent::count(), 'No debe dejar traza.');
    }

    public function test_subscription_event_rejects_invalid_subscription_id_before_any_work(): void
    {
        $user = $this->user();
        $this->handle($this->subscriptionEvent(
            'customer.subscription.updated',
            $this->now->getTimestamp(),
            'canceled',
            null,
            'evt_bad_sub',
            null,
            '   ',
        ));

        $this->assertSame(0, StripeSubscriptionEventMarker::count());
        $this->assertSame(0, RevenueEvent::count());
    }

    // ═══════════════ Dos event IDs para la misma factura ═══════════════

    public function test_second_event_id_for_same_invoice_does_not_mutate(): void
    {
        // El segundo evento pasa el guard exterior (event.id distinto) pero el guard
        // por stripe_invoice_id, dentro de la transacción y ANTES de mutar, lo detiene.
        $user = $this->user();
        $this->stripeReturns([
            'metadata' => ['charbook_user_id' => (string) $user->id],
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']],
            ]],
        ]);

        $this->handle($this->invoiceEvent($user, $this->now->getTimestamp(), 'evt_inv_a'));

        $planAfterFirst = Subscription::first()->plan;
        $markerAfterFirst = $this->marker()->only(['last_event_id', 'last_event_created']);
        $tierAfterFirst = $user->fresh()->subscription_tier;

        // MISMA factura (in_evt_inv_a), event.id distinto.
        $second = Event::constructFrom([
            'id' => 'evt_inv_b',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => $this->now->getTimestamp() + 100,
            'data' => ['object' => [
                'id' => 'in_evt_inv_a', // misma stripe_invoice_id
                'object' => 'invoice',
                'customer' => 'cus_marker',
                'subscription' => self::SUB_ID,
                'amount_paid' => 999,
                'paid' => true,
                'status' => 'paid',
            ]],
        ]);
        $this->handle($second);

        $this->assertSame($planAfterFirst, Subscription::first()->plan);
        $this->assertSame($tierAfterFirst, $user->fresh()->subscription_tier);
        $this->assertSame($markerAfterFirst, $this->marker()->only(['last_event_id', 'last_event_created']));
        $this->assertSame(1, RevenueEvent::whereIn('category', ['subscription_premium', 'subscription_plus'])->count());
    }

    // ═══════════════ Guard duplicate INTERNO (simulación determinista) ═══════════════

    /**
     * Simulación DETERMINISTA de un segundo worker que ya pasó el guard exterior: se
     * invoca el núcleo directamente con un RevenueEvent preexistente para ese
     * event.id. NO es concurrencia real de PostgreSQL.
     */
    public function test_internal_duplicate_guard_skips_apply_and_ledger(): void
    {
        $user = $this->user();
        RevenueEvent::create([
            'category' => 'other',
            'gross_usd' => 0,
            'user_id' => $user->id,
            'stripe_event_id' => 'evt_dup_interno',
        ]);

        $applyCalls = 0;
        $ledgerCalls = 0;

        $service = app(StripeService::class);
        $run = new \ReflectionMethod($service, 'runOrderedSubscriptionEvent');

        $result = $run->invoke(
            $service,
            $this->subscriptionEvent('customer.subscription.updated', $this->now->getTimestamp(), 'canceled', null, 'evt_dup_interno'),
            ['event_id' => 'evt_dup_interno', 'event_created' => $this->now->getTimestamp()],
            self::SUB_ID,
            300,
            null,
            function () use (&$applyCalls): void {
                $applyCalls++;
            },
            function () use (&$ledgerCalls): void {
                $ledgerCalls++;
            },
        );

        $this->assertSame('duplicate', $result);
        $this->assertSame(0, $applyCalls, 'El callback de mutación no debe ejecutarse.');
        $this->assertSame(0, $ledgerCalls, 'El callback de ledger no debe ejecutarse.');
        $this->assertNull($this->marker()->last_event_created, 'El marcador no debe avanzar.');
        $this->assertSame(0, Subscription::count());
    }

    /**
     * Guard INTERNO por stripe_invoice_id: simulación determinista de un segundo
     * worker que ya pasó el guard exterior (event.id distinto). El núcleo lo detiene
     * bajo el lock del marcador y ANTES de mutar. NO es concurrencia real.
     */
    public function test_internal_invoice_guard_skips_apply_and_ledger(): void
    {
        $user = $this->user();
        RevenueEvent::create([
            'category' => 'subscription_premium',
            'gross_usd' => 9.99,
            'user_id' => $user->id,
            'stripe_event_id' => 'evt_inv_primero',
            'stripe_invoice_id' => 'in_compartida',
        ]);

        $applyCalls = 0;
        $ledgerCalls = 0;

        $service = app(StripeService::class);
        $run = new \ReflectionMethod($service, 'runOrderedSubscriptionEvent');

        $result = $run->invoke(
            $service,
            $this->invoiceEvent($user, $this->now->getTimestamp(), 'evt_inv_segundo'),
            ['event_id' => 'evt_inv_segundo', 'event_created' => $this->now->getTimestamp()],
            self::SUB_ID,
            101,
            $this->now->copy()->addMonth()->getTimestamp(),
            function () use (&$applyCalls): void {
                $applyCalls++;
            },
            function () use (&$ledgerCalls): void {
                $ledgerCalls++;
            },
            'in_compartida', // misma factura, event.id distinto
        );

        $this->assertSame('duplicate_invoice', $result);
        $this->assertSame(0, $applyCalls, 'No debe mutar.');
        $this->assertSame(0, $ledgerCalls, 'No debe contabilizar otra vez.');
        $this->assertNull($this->marker()->last_event_created, 'El marcador no debe avanzar.');
        $this->assertSame(0, Subscription::count());
    }

    // ═══════════════ 23505 atravesando el flujo real ═══════════════

    public function test_ledger_unique_violation_becomes_duplicate_after_rollback(): void
    {
        // El ledger lanza 23505 DESPUÉS de que la transacción ya mutó: rollback
        // completo y, fuera de la transacción, el event.id existe → duplicate.
        $user = $this->user();
        $this->stripeReturns();

        // Fila preexistente con ese event.id: al reintentar la comprobación fuera de
        // la transacción, se encuentra y el resultado es duplicate.
        RevenueEvent::create([
            'category' => 'other',
            'gross_usd' => 0,
            'user_id' => $user->id,
            'stripe_event_id' => 'evt_23505_existente',
        ]);

        $applyCalls = 0;
        $service = app(StripeService::class);
        $run = new \ReflectionMethod($service, 'runOrderedSubscriptionEvent');

        $result = $run->invoke(
            $service,
            $this->subscriptionEvent('customer.subscription.updated', $this->now->getTimestamp(), 'canceled', null, 'evt_23505_existente'),
            ['event_id' => 'evt_23505_existente', 'event_created' => $this->now->getTimestamp()],
            self::SUB_ID,
            300,
            null,
            function () use (&$applyCalls): void {
                $applyCalls++;
            },
        );

        $this->assertSame('duplicate', $result);
        $this->assertSame(0, $applyCalls);
        $this->assertSame(0, Subscription::count());
        $this->assertNull($this->marker()->last_event_created);
    }

    /**
     * Un SQLSTATE que no es 23505 se propaga: no se traduce a duplicate ni se oculta.
     *
     * @dataProvider nonUniqueSqlStates
     */
    public function test_non_unique_sqlstate_is_rethrown(string $sqlState, string $message): void
    {
        $user = $this->user();
        $this->stripeReturns();

        RevenueEvent::creating(function () use ($sqlState, $message): void {
            throw $this->queryException($message, $sqlState);
        });

        try {
            $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));
            $this->fail("Se esperaba que {$sqlState} se propagara.");
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Laravel envuelve algunos SQLSTATE (40P01 → DeadlockException, que pierde
            // el código): lo esencial es que la excepción SE PROPAGA con su mensaje
            // original y NO se traduce a duplicate ni se oculta.
            $this->assertStringContainsString($message, $e->getMessage(), "{$sqlState} debe propagarse.");
        }

        // Nunca se traduce a duplicate: el ledger no se escribió.
        $this->assertSame(0, RevenueEvent::count());

        // El rollback completo se comprueba con los SQLSTATE no-concurrencia. Con un
        // error de concurrencia (40P01) Laravel NO revierte el savepoint de la
        // transacción anidada que RefreshDatabase mantiene abierta en tests; en
        // producción, sin esa transacción externa, el rollback sí es completo.
        if ($sqlState !== '40P01') {
            $this->assertSame(0, Subscription::count(), 'Rollback completo.');
            $this->assertSame('free', $user->fresh()->subscription_tier);
        }
    }

    public static function nonUniqueSqlStates(): array
    {
        return [
            '23502 not null' => ['23502', 'null value in column violates not-null constraint'],
            '40P01 deadlock' => ['40P01', 'deadlock detected'],
            '08006 connection' => ['08006', 'connection failure'],
        ];
    }

    // ═══════════════ MATRIZ COMPLETA DE TIPOS INVÁLIDOS (3 flujos) ═══════════════

    /** Los tres flujos que atraviesan el núcleo, con el mismo evento inválido. */
    private function dispatchInvalid(string $flow, mixed $eventId, mixed $created, mixed $subId): MarkerStubHttpClient
    {
        $user = $this->user();
        $client = $this->stripeReturns();

        $event = match ($flow) {
            'checkout' => Event::constructFrom([
                'id' => $eventId,
                'object' => 'event',
                'type' => 'checkout.session.completed',
                'created' => $created,
                'data' => ['object' => [
                    'id' => 'cs_1',
                    'object' => 'checkout.session',
                    'subscription' => $subId,
                    'customer' => 'cus_marker',
                    'metadata' => ['kind' => 'subscription', 'charbook_user_id' => (string) $user->id],
                ]],
            ]),
            'invoice' => Event::constructFrom([
                'id' => $eventId,
                'object' => 'event',
                'type' => 'invoice.paid',
                'created' => $created,
                'data' => ['object' => [
                    'id' => 'in_1',
                    'object' => 'invoice',
                    'customer' => 'cus_marker',
                    'subscription' => $subId,
                    'amount_paid' => 999,
                    'paid' => true,
                    'status' => 'paid',
                ]],
            ]),
            default => Event::constructFrom([
                'id' => $eventId,
                'object' => 'event',
                'type' => 'customer.subscription.updated',
                'created' => $created,
                'data' => ['object' => [
                    'id' => $subId,
                    'object' => 'subscription',
                    'status' => 'canceled',
                    'cancel_at_period_end' => true,
                    'current_period_end' => null,
                ]],
            ]),
        };

        $this->handle($event);

        return $client;
    }

    /** Ningún efecto: ni fila, ni tier, ni marcador, ni ledger. */
    private function assertNothingHappened(): void
    {
        $this->assertSame(0, Subscription::count(), 'cero Subscription');
        $this->assertSame(0, StripeSubscriptionEventMarker::count(), 'cero marcador');
        $this->assertSame(0, RevenueEvent::count(), 'cero RevenueEvent');
        $this->assertSame('free', User::first()->subscription_tier, 'cero tier');
    }

    /**
     * @dataProvider invalidEventIdMatrix
     */
    public function test_invalid_event_id_matrix_rejected_in_every_flow(mixed $eventId): void
    {
        foreach (['checkout', 'invoice', 'subscription'] as $flow) {
            $client = $this->dispatchInvalid($flow, $eventId, $this->now->getTimestamp(), self::SUB_ID);

            $this->assertSame([], $client->calls, "{$flow}: cero llamadas a Stripe.");
            $this->assertNothingHappened();
        }
    }

    public static function invalidEventIdMatrix(): array
    {
        return [
            'boolean true' => [true],
            'boolean false' => [false],
            'integer' => [12345],
            'float' => [1.5],
            'array' => [['evt']],
            'objeto' => [new \stdClass],
            'string vacío' => [''],
            'solo espacios' => ['    '],
            'mayor de 120' => [str_repeat('e', 121)],
        ];
    }

    /**
     * Un event.id PURAMENTE NUMÉRICO es inválido en los tres flujos: Stripe no lo
     * genera y no puede llegar al guard global, a una consulta, al marcador, al
     * ledger ni a un log. Se comprueba tras el trim, así que "  123456  " también.
     *
     * @dataProvider numericEventIds
     */
    public function test_purely_numeric_event_id_is_rejected_in_every_flow(string $eventId): void
    {
        foreach (['checkout', 'invoice', 'subscription'] as $flow) {
            $client = $this->dispatchInvalid($flow, $eventId, $this->now->getTimestamp(), self::SUB_ID);

            $this->assertSame([], $client->calls, "{$flow}: cero llamadas a Stripe.");
            $this->assertNothingHappened();
        }
    }

    public static function numericEventIds(): array
    {
        return [
            '123456' => ['123456'],
            'ceros a la izquierda' => ['000001'],
            'con espacios externos' => ['  123456  '],
            'un solo dígito' => ['7'],
        ];
    }

    public function test_numeric_event_id_triggers_zero_queries_and_zero_stripe_calls(): void
    {
        // AFIRMACIÓN PRECISA: no solo "ningún binding contiene el id" — se cuentan
        // TODAS las consultas emitidas durante el manejo del evento y deben ser CERO,
        // porque la identidad se rechaza antes del guard global.
        $user = $this->user();
        $client = $this->stripeReturns();
        $event = $this->checkoutEvent($user, $this->now->getTimestamp(), '987654');

        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql.' | '.json_encode($query->bindings);
        });

        $this->handle($event);

        $this->assertSame([], $queries, 'Cero consultas SQL: '.json_encode($queries));
        $this->assertSame([], $client->calls, 'Cero llamadas a Stripe.');
        $this->assertNothingHappened();
    }

    /**
     * @dataProvider invalidSubscriptionIdMatrix
     */
    public function test_invalid_subscription_id_matrix_rejected_before_stripe(mixed $subId): void
    {
        foreach (['checkout', 'invoice', 'subscription'] as $flow) {
            $client = $this->dispatchInvalid($flow, 'evt_'.$flow, $this->now->getTimestamp(), $subId);

            $this->assertSame([], $client->calls, "{$flow}: el subId inválido se rechaza ANTES del retrieve.");
            $this->assertNothingHappened();
        }
    }

    public static function invalidSubscriptionIdMatrix(): array
    {
        return [
            'boolean true' => [true],
            'boolean false' => [false],
            'integer' => [999],
            'float' => [9.99],
            'array' => [['sub_x']],
            'objeto sin id' => [new \stdClass],
            'string vacío' => [''],
            'solo espacios' => ['   '],
            'mayor de 120' => [str_repeat('s', 121)],
        ];
    }

    public function test_subscription_id_with_outer_spaces_is_trimmed_not_rejected(): void
    {
        // Contrato explícito: un subscription ID con espacios EXTERNOS se RECORTA
        // (no se rechaza) y se usa recortado en marcador y fila.
        $user = $this->user();
        $this->stripeReturns();

        $this->handle(Event::constructFrom([
            'id' => 'evt_sub_spaces',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'cs_1',
                'object' => 'checkout.session',
                'subscription' => '  '.self::SUB_ID.'  ',
                'customer' => 'cus_marker',
                'metadata' => ['kind' => 'subscription', 'charbook_user_id' => (string) $user->id],
            ]],
        ]));

        $this->assertSame(self::SUB_ID, $this->marker()->stripe_subscription_id);
        $this->assertSame(self::SUB_ID, Subscription::first()->stripe_subscription_id);
    }

    /**
     * @dataProvider invalidEventCreatedMatrix
     */
    public function test_invalid_event_created_matrix_rejected_in_every_flow(mixed $created): void
    {
        foreach (['checkout', 'invoice', 'subscription'] as $flow) {
            $this->dispatchInvalid($flow, 'evt_'.$flow, $created, self::SUB_ID);
            $this->assertNothingHappened();
        }
    }

    public static function invalidEventCreatedMatrix(): array
    {
        return [
            'null' => [null],
            'cero' => [0],
            'negativo' => [-1],
            'float' => [1700000000.5],
            'boolean true' => [true],
            'boolean false' => [false],
            'string numérico' => ['1700000000'],
            'string vacío' => [''],
            'texto' => ['ayer'],
            'array' => [[1700000000]],
            'objeto' => [new \stdClass],
        ];
    }

    // ═══════════════ 23505 tras superar el guard interno ═══════════════

    public function test_unique_violation_after_internal_guard_becomes_duplicate(): void
    {
        // Secuencia: el guard interno NO encuentra el event ID → se muta dentro de la
        // transacción → al crear el ledger otro worker ya lo insertó (23505) →
        // rollback completo → fuera de la transacción SÍ se encuentra → duplicate.
        $user = $this->user();
        $this->stripeReturns();

        // Seam: primera consulta (guard interno) false; la posterior al 23505, true.
        $service = new class(
            app(\App\Services\WalletService::class),
            app(\App\Services\CreatorLedgerService::class),
        ) extends StripeService {
            public int $checks = 0;

            protected function ledgerHasEvent(string $eventId): bool
            {
                return ++$this->checks > 1; // guard interno: false; recuperación: true
            }
        };
        $this->app->instance(StripeService::class, $service);

        RevenueEvent::creating(function () {
            throw $this->queryException('duplicate key value violates unique constraint', '23505');
        });

        $service->handleWebhook($this->checkoutEvent($user, $this->now->getTimestamp(), 'evt_23505_race'));

        $this->assertGreaterThanOrEqual(2, $service->checks, 'Debe consultarse antes y después del 23505.');
        $this->assertSame(0, Subscription::count(), 'Rollback: sin Subscription.');
        $this->assertSame('free', $user->fresh()->subscription_tier, 'Rollback: sin tier.');
        $this->assertNull($this->marker()?->last_event_created, 'Rollback: marcador sin avance.');
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_unique_violation_without_existing_event_is_rethrown(): void
    {
        // Mismo 23505 pero el event ID NO existe después del rollback: se relanza, no
        // se responde duplicate.
        $user = $this->user();
        $this->stripeReturns();

        RevenueEvent::creating(function () {
            throw $this->queryException('duplicate key value violates unique constraint', '23505');
        });

        try {
            $this->handle($this->checkoutEvent($user, $this->now->getTimestamp(), 'evt_23505_huerfano'));
            $this->fail('Se esperaba que el 23505 sin evento existente se relanzara.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->assertStringContainsString('duplicate key value', $e->getMessage());
        }

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, RevenueEvent::count());
    }

    // ═══════════════ Asociación contradictoria bajo lock ═══════════════

    public function test_locked_row_of_another_user_yields_association_mismatch_2xx(): void
    {
        // La lectura previa resuelve un usuario, pero la fila BLOQUEADA pertenece a
        // otro: sin mutación, sin marcador, sin revenue y respuesta 2xx estable.
        $owner = $this->user(['stripe_customer_id' => 'cus_marker']);
        $other = $this->user(['stripe_customer_id' => 'cus_marker']);

        $row = Subscription::create([
            'user_id' => $owner->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => self::SUB_ID,
            'current_period_end' => $this->now->copy()->addMonth(),
        ]);
        $before = $this->entitlementSnapshot($row);

        $this->stripeReturns([
            'metadata' => ['charbook_user_id' => (string) $owner->id],
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => self::PRICE_PREMIUM, 'object' => 'price']],
            ]],
        ]);

        // SEAM determinista: la lectura previa ya resolvió al owner y superó la
        // asociación; el hook cambia el dueño JUSTO antes de la transacción, así que
        // la fila BLOQUEADA pertenece a otro usuario y el callback lo detecta.
        // (Simulación determinista, NO concurrencia real de PostgreSQL.)
        $service = new class(
            app(\App\Services\WalletService::class),
            app(\App\Services\CreatorLedgerService::class),
        ) extends StripeService {
            public int $entered = 0;

            public ?int $newOwnerId = null;

            protected function beforeOrderedTransaction(string $stripeSubId): void
            {
                $this->entered++;
                \Illuminate\Support\Facades\DB::table('subscriptions')
                    ->where('stripe_subscription_id', $stripeSubId)
                    ->update(['user_id' => $this->newOwnerId]);
            }
        };
        $service->newOwnerId = $other->id;
        $this->app->instance(StripeService::class, $service);

        $response = $this->postJson('/api/webhooks/stripe', $this->invoiceEvent($owner, $this->now->getTimestamp() + 60, 'evt_assoc')->toArray());

        // Se entró realmente al núcleo (y por tanto se adquirió el marcador).
        $this->assertSame(1, $service->entered, 'Debe haberse alcanzado runOrderedSubscriptionEvent.');
        $this->assertNotNull($this->marker(), 'El marcador se garantizó.');

        $response->assertOk(); // 2xx estable, no 500 ni reintento infinito
        $this->assertSame($before['plan'], $row->fresh()->plan, 'Cero mutación de plan.');
        $this->assertSame($before['status'], $row->fresh()->status, 'Cero mutación de status.');
        $this->assertSame('free', $owner->fresh()->subscription_tier, 'Tier sin cambios.');
        $this->assertSame('free', $other->fresh()->subscription_tier);
        $this->assertNull($this->marker()->last_event_created, 'El marcador no avanza.');
        $this->assertSame(0, RevenueEvent::count(), 'Cero RevenueEvent.');
    }

    // ═══════════════ Modelo ═══════════════

    public function test_marker_model_uses_explicit_fillable(): void
    {
        // (21) Sin mass assignment irrestricto.
        $model = new StripeSubscriptionEventMarker;

        $this->assertSame([
            'stripe_subscription_id',
            'last_event_created',
            'last_event_priority',
            'last_event_id',
            'last_event_type',
            'last_current_period_end',
        ], $model->getFillable());
        $this->assertNotSame([], $model->getFillable());
    }

    // ═══════════════ Normalización única de status ═══════════════

    public function test_all_routes_normalize_status_identically(): void
    {
        // (17) checkout y subscription.updated guardan el MISMO valor normalizado.
        $user = $this->user();
        $this->stripeReturns(['status' => 'trialing']);
        $this->handle($this->checkoutEvent($user, $this->now->getTimestamp()));
        $this->assertSame('active', Subscription::first()->status, 'trialing → active en checkout.');

        $this->handle($this->subscriptionEvent(
            'customer.subscription.updated',
            $this->now->getTimestamp() + 10,
            'unpaid',
            $this->now->copy()->addMonth()->getTimestamp(),
            'evt_unpaid',
        ));
        $this->assertSame('unpaid', Subscription::first()->status, 'unpaid se preserva.');
    }
}

/**
 * Doble del HttpClient del SDK EXCLUSIVO de este archivo (nombre único). Evita
 * depender de una clase declarada en otro fichero de test y del orden de carga.
 */
final class MarkerStubHttpClient implements \Stripe\HttpClient\ClientInterface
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
