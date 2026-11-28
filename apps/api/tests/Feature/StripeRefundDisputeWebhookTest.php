<?php

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinTransaction;
use App\Models\CreatorCoinTransaction;
use App\Models\CreatorWallet;
use App\Models\RevenueEvent;
use App\Models\StripeChargeReversalState;
use App\Models\StripeCoinPurchase;
use App\Models\StripePaymentReversal;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Wallet;
use App\Services\CreatorLedgerService;
use App\Services\StripeService;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * charge.refunded y charge.dispute.created.
 *
 * Estos webhooks revierten una compra de CharCoins: registran un RevenueEvent
 * negativo, devuelven (en negativo) las monedas del comprador y hacen clawback de
 * las ganancias de creador generadas por sus desbloqueos, proporcional a la
 * fracción reembolsada.
 *
 * FIXTURES: representan un reembolso/disputa TOTAL (amount_refunded == amount y
 * dispute.amount == charge.amount ⇒ fracción 1.0). No se inventa semántica de
 * refund parcial más allá de la fracción que el código ya calcula.
 *
 * Archivo AUTOCONTENIDO: define su propio doble del HttpClient del SDK con nombre
 * único; no depende de clases declaradas en otros ficheros de test ni del orden de
 * carga de PHPUnit.
 */
class StripeRefundDisputeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::create(2026, 8, 1, 12, 0, 0, 'UTC');
        Carbon::setTestNow($this->now);

        Config::set('services.stripe.secret', 'sk_test_refund_dispute');
        Config::set('services.stripe.webhook_secret', null);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Comprador con saldo conocido y su paquete de monedas. */
    private function buyerWithPackage(int $premiumBalance = 500): array
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        Wallet::create([
            'user_id' => $user->id,
            'premium_balance' => $premiumBalance,
            'reward_balance' => 0,
        ]);
        $package = CoinPackage::create([
            'name' => 'Pack QA',
            'coins' => 100,
            'bonus_coins' => 20,
            'price_usd' => 1.99,
            'is_active' => true,
            'sort' => 1,
        ]);

        return [$user, $package];
    }

    private function chargeMeta(User $user, CoinPackage $package): array
    {
        return [
            'kind' => 'coin_package',
            'charbook_user_id' => (string) $user->id,
            'package_id' => (string) $package->id,
        ];
    }

    /** charge.refunded TOTAL (amount_refunded == amount ⇒ fracción 1.0). */
    private function refundEvent(User $user, CoinPackage $package, mixed $eventId = 'evt_refund_1', mixed $created = null): Event
    {
        // charge.refunded no recupera el charge de la API, pero la compra local sigue
        // siendo obligatoria: es de donde salen usuario, importe y monedas.
        $this->coinPurchase($user, $package, 199);

        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'charge.refunded',
            'created' => $created ?? $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'ch_qa_refund',
                'object' => 'charge',
                'amount' => 199,
                'amount_refunded' => 199,
                'metadata' => $this->chargeMeta($user, $package),
            ]],
        ]);
    }

    /**
     * charge.dispute.created TOTAL (dispute.amount == charge.amount ⇒ fracción 1.0).
     *
     * SIEMPRE referencia un `charge` y el stub devuelve ese Charge real: el importe
     * original y la metadata se toman del cargo, nunca del propio dispute.
     */
    private function disputeEvent(User $user, CoinPackage $package, mixed $eventId = 'evt_dispute_1', mixed $created = null): Event
    {
        $this->stripeReturnsCharge($user, $package, 199);

        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'charge.dispute.created',
            'created' => $created ?? $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'dp_qa_dispute',
                'object' => 'dispute',
                'amount' => 199,
                'charge' => 'ch_qa_refund',
            ]],
        ]);
    }

    private function handle(Event $event): void
    {
        app(StripeService::class)->handleWebhook($event);
    }

    /**
     * refund.created — fuente CANÓNICA: `refund.amount` es incremental y `refund.id`
     * es la identidad financiera. El stub devuelve el charge original al recuperarlo.
     */
    private function refundCreatedEvent(string $refundId, int $amount, string $eventId, string $chargeId = 'ch_qa_refund'): Event
    {
        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'refund.created',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => $refundId,
                'object' => 'refund',
                'amount' => $amount,
                'charge' => $chargeId,
            ]],
        ]);
    }

    /**
     * Instala el doble que devuelve el charge original Y registra la COMPRA LOCAL
     * INMUTABLE correspondiente: sin ella ninguna reversión puede aplicarse.
     */
    private function stripeReturnsCharge(User $user, CoinPackage $package, int $amount = 1000): RefundDisputeStubHttpClient
    {
        $client = new RefundDisputeStubHttpClient([
            'id' => 'ch_qa_refund',
            'object' => 'charge',
            'amount' => $amount,
            'amount_refunded' => 0,
            'currency' => 'usd',
            'metadata' => $this->chargeMeta($user, $package),
        ]);
        ApiRequestor::setHttpClient($client);

        if ($amount > 0) {
            $this->coinPurchase($user, $package, $amount);
        }

        return $client;
    }

    /**
     * Snapshot inmutable de la compra: monedas REALMENTE acreditadas e importe real.
     * Por defecto refleja el paquete en el momento de comprar, pero los tests pueden
     * fijar otras cantidades para demostrar que editar el catálogo no altera nada.
     */
    private function coinPurchase(
        User $user,
        ?CoinPackage $package,
        int $amountCents,
        ?int $baseCoins = null,
        ?int $bonusCoins = null,
        string $chargeId = 'ch_qa_refund',
        string $currency = 'usd',
    ): StripeCoinPurchase {
        $base = $baseCoins ?? (int) ($package->coins ?? 0);
        $bonus = $bonusCoins ?? (int) ($package->bonus_coins ?? 0);

        return StripeCoinPurchase::updateOrCreate(
            ['stripe_charge_id' => $chargeId],
            [
                'stripe_payment_intent_id' => 'pi_'.$chargeId,
                'stripe_checkout_session_id' => 'cs_'.$chargeId,
                'user_id' => $user->id,
                'coin_package_id' => $package?->id,
                'original_amount_cents' => $amountCents,
                'currency' => $currency,
                'base_coins' => $base,
                'bonus_coins' => $bonus,
                'total_coins' => $base + $bonus,
                'status' => StripeCoinPurchase::STATUS_CONFIRMED,
                // Igual que en producción: el paquete histórico sobrevive al borrado.
                'safe_meta' => $package ? ['coin_package_id' => $package->id, 'package_name' => $package->name] : null,
            ],
        );
    }

    /** Paquete de 100 monedas exactas para aritmética limpia de fracciones. */
    private function buyerWithHundredCoinPackage(): array
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        Wallet::create(['user_id' => $user->id, 'premium_balance' => 500, 'reward_balance' => 0]);
        $package = CoinPackage::create([
            'name' => 'Pack 100',
            'coins' => 100,
            'bonus_coins' => 0,
            'price_usd' => 10.00,
            'is_active' => true,
            'sort' => 2,
        ]);

        return [$user, $package];
    }

    private function reversals(): \Illuminate\Support\Collection
    {
        return \App\Models\StripePaymentReversal::orderBy('id')->get();
    }

    private function balance(User $user): int
    {
        return (int) Wallet::firstWhere('user_id', $user->id)->premium_balance;
    }

    // ═══════════════ charge.refunded ═══════════════

    public function test_refund_reverses_coins_and_records_single_ledger(): void
    {
        [$user, $package] = $this->buyerWithPackage(500);

        $this->postJson('/api/webhooks/stripe', $this->refundEvent($user, $package)->toArray())->assertOk();

        // 100 + 20 bonus, fracción 1.0 → se revierten 120 monedas.
        $this->assertSame(380, $this->balance($user), 'Se descuentan las monedas del paquete.');

        $ledger = RevenueEvent::where('stripe_event_id', 'evt_refund_1')->get();
        $this->assertCount(1, $ledger, 'Exactamente un registro de reversión.');
        // charge.refunded es ACUMULATIVO: su identidad financiera es el total del cargo.
        $this->assertSame('charge_total:ch_qa_refund', $ledger[0]->stripe_object_id);
        $this->assertSame('ch_qa_refund', $ledger[0]->meta['charge_id'], 'El charge ID llega a su parámetro.');
        $this->assertSame('refund', $ledger[0]->meta['type']);
        // La auditoría se deriva de la COMPRA LOCAL, no de la metadata del proveedor.
        $this->assertSame(120, (int) $ledger[0]->meta['purchased_coins']);
        $this->assertSame((string) $user->id, $ledger[0]->meta['charbook_user_id']);
        $this->assertSame($user->id, $ledger[0]->user_id);
        $this->assertSame('-1.99', (string) $ledger[0]->gross_usd);
    }

    public function test_repeated_refund_event_is_idempotent(): void
    {
        [$user, $package] = $this->buyerWithPackage(500);
        $event = $this->refundEvent($user, $package);

        $this->postJson('/api/webhooks/stripe', $event->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $event->toArray())->assertOk();

        $this->assertSame(380, $this->balance($user), 'No se descuenta dos veces.');
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_refund_1')->count());
    }

    public function test_refund_event_id_with_spaces_is_normalized_and_dedupes(): void
    {
        [$user, $package] = $this->buyerWithPackage(500);

        $this->postJson('/api/webhooks/stripe', $this->refundEvent($user, $package, '  evt_refund_1  ')->toArray())->assertOk();

        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_refund_1')->count(), 'El ledger guarda el ID limpio.');
        $this->assertSame(0, RevenueEvent::where('stripe_event_id', '  evt_refund_1  ')->count());

        // Reenvío con el ID ya limpio → mismo evento, sin segunda reversión.
        $this->postJson('/api/webhooks/stripe', $this->refundEvent($user, $package, 'evt_refund_1')->toArray())->assertOk();

        $this->assertSame(380, $this->balance($user));
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_refund_1')->count());
    }

    public function test_invalid_refund_event_has_no_financial_effect(): void
    {
        [$user, $package] = $this->buyerWithPackage(500);
        $client = new RefundDisputeStubHttpClient;
        ApiRequestor::setHttpClient($client);

        // created inválido (string numérico) → identidad rechazada.
        $this->postJson('/api/webhooks/stripe', $this->refundEvent($user, $package, 'evt_refund_bad', '1700000000')->toArray())->assertOk();

        $this->assertSame(500, $this->balance($user), 'Cero cambio de saldo.');
        $this->assertSame(0, RevenueEvent::count(), 'Cero ledger.');
        $this->assertSame([], $client->calls, 'Cero llamadas externas.');
    }

    // ═══════════════ charge.dispute.created ═══════════════

    public function test_dispute_reverses_coins_and_records_single_ledger(): void
    {
        [$user, $package] = $this->buyerWithPackage(500);

        $this->postJson('/api/webhooks/stripe', $this->disputeEvent($user, $package)->toArray())->assertOk();

        $this->assertSame(380, $this->balance($user));

        $ledger = RevenueEvent::where('stripe_event_id', 'evt_dispute_1')->get();
        $this->assertCount(1, $ledger);
        $this->assertSame('dp_qa_dispute', $ledger[0]->stripe_object_id, 'La identidad financiera es el dispute ID.');
        $this->assertSame('dispute', $ledger[0]->meta['type']);
        $this->assertSame(120, (int) $ledger[0]->meta['purchased_coins'], 'Monedas del snapshot de compra.');
        $this->assertSame($user->id, $ledger[0]->user_id);
    }

    public function test_repeated_dispute_event_is_idempotent(): void
    {
        [$user, $package] = $this->buyerWithPackage(500);
        $event = $this->disputeEvent($user, $package);

        $this->postJson('/api/webhooks/stripe', $event->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $event->toArray())->assertOk();

        $this->assertSame(380, $this->balance($user));
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_dispute_1')->count());
    }

    public function test_dispute_event_id_with_spaces_is_normalized_and_dedupes(): void
    {
        [$user, $package] = $this->buyerWithPackage(500);

        $this->postJson('/api/webhooks/stripe', $this->disputeEvent($user, $package, '  evt_dispute_1  ')->toArray())->assertOk();
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_dispute_1')->count());

        $this->postJson('/api/webhooks/stripe', $this->disputeEvent($user, $package, 'evt_dispute_1')->toArray())->assertOk();

        $this->assertSame(380, $this->balance($user));
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_dispute_1')->count());
    }

    // ═══════════════ Refunds parciales INCREMENTALES ═══════════════

    public function test_two_partial_refunds_apply_incrementally_not_cumulatively(): void
    {
        // Compra de 1000 centavos / 100 monedas. Refund A 300 (30 %) y refund B 200
        // (20 %) → total interno 50 monedas, NO 30+50=80 ni 100.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_re_a')->toArray())->assertOk();
        $this->assertSame(470, $this->balance($user), 'Primer refund: 30 monedas.');

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_B', 200, 'evt_re_b')->toArray())->assertOk();
        $this->assertSame(450, $this->balance($user), 'Segundo refund: 20 adicionales (total 50).');

        $reversals = $this->reversals();
        $this->assertCount(2, $reversals);
        $this->assertSame([30, 20], $reversals->pluck('applied_coins')->all());
        $this->assertEqualsWithDelta(0.5, $reversals->sum('applied_fraction'), 0.000001);
    }

    public function test_cumulative_charge_refunded_does_not_reapply_processed_refunds(): void
    {
        // Tras procesar re_A (30 %) y re_B (20 %), un charge.refunded ACUMULATIVO de
        // 500/1000 no vuelve a aplicar nada: su objetivo (50 %) ya está cubierto.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_re_a')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_B', 200, 'evt_re_b')->toArray())->assertOk();

        $cumulative = Event::constructFrom([
            'id' => 'evt_charge_refunded',
            'object' => 'event',
            'type' => 'charge.refunded',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'ch_qa_refund',
                'object' => 'charge',
                'amount' => 1000,
                'amount_refunded' => 500, // acumulado, ya aplicado por los refunds
                'metadata' => $this->chargeMeta($user, $package),
            ]],
        ]);
        $this->postJson('/api/webhooks/stripe', $cumulative->toArray())->assertOk();

        $this->assertSame(450, $this->balance($user), 'No vuelve a descontar.');
        // El objetivo del canal refund es max(objetos, checkpoint) = 500, ya cubierto
        // por los refund objects: el checkpoint queda como duplicado sin delta.
        $this->assertSame('cumulative_duplicate', $this->reversals()->last()->status);
    }

    public function test_same_refund_id_with_different_event_id_is_duplicate_object(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_uno')->toArray())->assertOk();
        // MISMO refund.id, event.id DISTINTO: pasa el guard exterior pero no revierte.
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_dos')->toArray())->assertOk();

        $this->assertSame(470, $this->balance($user), 'Una sola reversión.');
        $this->assertCount(1, $this->reversals(), 'Identidad financiera única.');
    }

    public function test_refund_beyond_remaining_is_capped(): void
    {
        // Refund del 80 % seguido de otro del 80 %: el segundo solo aplica el 20 %.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 800, 'evt_a')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_B', 800, 'evt_b')->toArray())->assertOk();

        $this->assertSame(400, $this->balance($user), 'Tope del 100 %: 80 + 20 monedas.');
        $this->assertSame([80, 20], $this->reversals()->pluck('applied_coins')->all());
    }

    public function test_coin_transaction_uses_refund_id_as_idempotency_key(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_a')->toArray())->assertOk();

        $this->assertSame(1, \App\Models\CoinTransaction::where('idempotency_key', 'refund:re_A')->count(),
            'La clave se liga al refund.id, no al event.id.');
    }

    // ═══════════════ Refund + dispute del mismo cargo ═══════════════

    public function test_dispute_after_partial_refund_applies_only_the_remainder(): void
    {
        // Refund 30 % y disputa por el 100 % → la disputa aplica solo el 70 % restante.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_a')->toArray())->assertOk();

        $dispute = Event::constructFrom([
            'id' => 'evt_dp',
            'object' => 'event',
            'type' => 'charge.dispute.created',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'dp_1',
                'object' => 'dispute',
                'amount' => 1000,
                'charge' => 'ch_qa_refund',
                'metadata' => $this->chargeMeta($user, $package),
            ]],
        ]);
        $this->postJson('/api/webhooks/stripe', $dispute->toArray())->assertOk();

        $this->assertSame(400, $this->balance($user), '30 + 70 = 100 monedas, nunca 130.');
        $this->assertSame([30, 70], $this->reversals()->pluck('applied_coins')->all());
    }

    public function test_refund_after_total_dispute_reverses_nothing_more(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $dispute = Event::constructFrom([
            'id' => 'evt_dp',
            'object' => 'event',
            'type' => 'charge.dispute.created',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'dp_1', 'object' => 'dispute', 'amount' => 1000, 'charge' => 'ch_qa_refund',
                'metadata' => $this->chargeMeta($user, $package),
            ]],
        ]);
        $this->postJson('/api/webhooks/stripe', $dispute->toArray())->assertOk();
        $this->assertSame(400, $this->balance($user));

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_later', 300, 'evt_later')->toArray())->assertOk();

        $this->assertSame(400, $this->balance($user), 'La disputa total ya agotó el tope.');
        $this->assertSame('already_fully_reversed', $this->reversals()->last()->status);
    }

    // ═══════════════ Creator Ledger: clawback parcial acumulativo ═══════════════

    public function test_partial_clawbacks_accumulate_without_blocking_the_remainder(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $creator = User::factory()->create();
        \App\Models\CreatorWallet::create(['user_id' => $creator->id, 'pending_coins' => 100, 'available_coins' => 0]);
        \App\Models\CreatorCoinTransaction::create([
            'creator_id' => $creator->id,
            'amount' => 100,
            'status' => 'pending',
            'source' => 'unlock',
            'meta' => ['reader_id' => $user->id],
        ]);
        $this->stripeReturnsCharge($user, $package, 1000);

        // 30 % → clawback de 30.
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_a')->toArray())->assertOk();
        $first = \App\Models\CreatorCoinTransaction::where('source', 'clawback')->get();
        $this->assertCount(1, $first);
        $this->assertSame(-30, (int) $first[0]->amount);
        $this->assertSame('clawback:refund:re_A:'.$creator->id, $first[0]->idempotency_key);

        // 20 % adicional → clawback SOLO del delta (20), no bloqueado por el primero.
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_B', 200, 'evt_b')->toArray())->assertOk();
        $all = \App\Models\CreatorCoinTransaction::where('source', 'clawback')->orderBy('id')->get();
        $this->assertCount(2, $all);
        $this->assertSame(-20, (int) $all[1]->amount, 'Recupera la fracción pendiente.');
        $this->assertSame(-50, (int) $all->sum('amount'), 'Acumulado = 50 %.');

        // Reenvío del primero → cero segundo clawback (clave durable por refund).
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_a_bis')->toArray())->assertOk();
        $this->assertCount(2, \App\Models\CreatorCoinTransaction::where('source', 'clawback')->get());
    }

    // ═══════════════ Rollback: wallet, clawback y ledger atómicos ═══════════════

    public function test_wallet_failure_rolls_back_everything(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        \App\Models\CoinTransaction::creating(function (): void {
            throw new \RuntimeException('wallet caido');
        });

        try {
            $this->handle($this->refundCreatedEvent('re_A', 300, 'evt_a'));
            $this->fail('Se esperaba el fallo del wallet.');
        } catch (\RuntimeException $e) {
            $this->assertSame('wallet caido', $e->getMessage());
        }

        $this->assertSame(500, $this->balance($user), 'Saldo intacto.');
        $this->assertSame(0, RevenueEvent::count(), 'Sin ledger.');
        $this->assertCount(0, $this->reversals(), 'Sin registro de reversión.');
        \App\Models\CoinTransaction::flushEventListeners();
    }

    // ═══════════════ charge.refunded: checkpoint ACUMULATIVO que avanza ═══════════════

    /** charge.refunded con el acumulado indicado. */
    private function chargeRefundedEvent(User $user, CoinPackage $package, int $refunded, string $eventId, int $amount = 1000): Event
    {
        $this->coinPurchase($user, $package, $amount);

        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'charge.refunded',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'ch_qa_refund',
                'object' => 'charge',
                'amount' => $amount,
                'amount_refunded' => $refunded,
                'metadata' => $this->chargeMeta($user, $package),
            ]],
        ]);
    }

    public function test_cumulative_checkpoint_advances_from_30_to_50(): void
    {
        // Sin refund.created: dos charge.refunded acumulativos (300 → 500) deben
        // aplicar 30 y luego 20 monedas adicionales, NO quedar en duplicate_object.
        [$user, $package] = $this->buyerWithHundredCoinPackage();

        $this->postJson('/api/webhooks/stripe', $this->chargeRefundedEvent($user, $package, 300, 'evt_c1')->toArray())->assertOk();
        $this->assertSame(470, $this->balance($user));

        $this->postJson('/api/webhooks/stripe', $this->chargeRefundedEvent($user, $package, 500, 'evt_c2')->toArray())->assertOk();
        $this->assertSame(450, $this->balance($user), 'El checkpoint avanza: +20 monedas.');

        $checkpoint = $this->reversals()->firstWhere('stripe_object_id', 'charge_total:ch_qa_refund');
        $this->assertSame(50, (int) $checkpoint->applied_coins, 'Acumulado 50 en UNA fila checkpoint.');
        $this->assertSame('cumulative_advanced', $checkpoint->status);
        $this->assertEqualsWithDelta(0.5, (float) $checkpoint->applied_fraction, 0.000001);
    }

    public function test_out_of_order_cumulative_checkpoint_is_stale(): void
    {
        // 50 % y luego 30 %: el segundo no restaura monedas ni reduce acumulados.
        [$user, $package] = $this->buyerWithHundredCoinPackage();

        $this->postJson('/api/webhooks/stripe', $this->chargeRefundedEvent($user, $package, 500, 'evt_c1')->toArray())->assertOk();
        $this->assertSame(450, $this->balance($user));

        $this->postJson('/api/webhooks/stripe', $this->chargeRefundedEvent($user, $package, 300, 'evt_c2')->toArray())->assertOk();

        $this->assertSame(450, $this->balance($user), 'No restaura monedas.');
        $checkpoint = $this->reversals()->firstWhere('stripe_object_id', 'charge_total:ch_qa_refund');
        $this->assertSame(50, (int) $checkpoint->applied_coins, 'El acumulado no baja.');
        $this->assertSame(0, \App\Models\CreatorCoinTransaction::where('source', 'clawback')->count());
    }

    public function test_repeated_cumulative_target_is_duplicate(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();

        $this->postJson('/api/webhooks/stripe', $this->chargeRefundedEvent($user, $package, 500, 'evt_c1')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->chargeRefundedEvent($user, $package, 500, 'evt_c2')->toArray())->assertOk();

        $this->assertSame(450, $this->balance($user), 'Mismo objetivo → cero segunda reversión.');
        $this->assertSame(50, (int) $this->reversals()->firstWhere('stripe_object_id', 'charge_total:ch_qa_refund')->applied_coins);
    }

    public function test_refund_created_and_charge_refunded_coexist_without_double_counting(): void
    {
        // refund.created 30 % → charge.refunded 30 % (delta 0) → refund.created 20 %
        // → charge.refunded 50 % (delta 0). Total exacto: 50 %.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_a')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->chargeRefundedEvent($user, $package, 300, 'evt_c1')->toArray())->assertOk();
        $this->assertSame(470, $this->balance($user));

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_B', 200, 'evt_b')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->chargeRefundedEvent($user, $package, 500, 'evt_c2')->toArray())->assertOk();

        $this->assertSame(450, $this->balance($user), 'Total 50 %, ni más ni menos.');
        $this->assertEqualsWithDelta(0.5, $this->reversals()->sum('applied_fraction'), 0.000001);
    }

    // ═══════════════ Dispute: retrieve real y clasificación de fallos ═══════════════

    public function test_dispute_provider_failure_is_retryable_with_zero_effects(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        ApiRequestor::setHttpClient(new FailingRefundDisputeHttpClient(new \Stripe\Exception\ApiConnectionException('timeout')));

        $this->postJson('/api/webhooks/stripe', $this->disputeWithCharge($user, 'evt_dp_fail')->toArray())->assertStatus(500);

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
        $this->assertSame(0, \App\Models\CoinTransaction::count());
    }

    public function test_dispute_with_missing_charge_is_not_partial_success(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        ApiRequestor::setHttpClient(new FailingRefundDisputeHttpClient(
            new \Stripe\Exception\InvalidRequestException('No such charge')
        ));

        $this->postJson('/api/webhooks/stripe', $this->disputeWithCharge($user, 'evt_dp_missing')->toArray())->assertStatus(500);

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
    }

    public function test_dispute_without_charge_reference_does_not_reverse(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();

        $noCharge = Event::constructFrom([
            'id' => 'evt_dp_nocharge',
            'object' => 'event',
            'type' => 'charge.dispute.created',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'dp_x', 'object' => 'dispute', 'amount' => 1000,
                // Solo metadata embebida: ya NO basta para completar la reversión.
                'metadata' => $this->chargeMeta($user, $package),
            ]],
        ]);

        $this->postJson('/api/webhooks/stripe', $noCharge->toArray())->assertStatus(500);

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
    }

    public function test_dispute_metadata_contradicting_charge_is_association_mismatch(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $other = User::factory()->create();
        $this->stripeReturnsCharge($user, $package, 1000);

        $contradictory = Event::constructFrom([
            'id' => 'evt_dp_mismatch',
            'object' => 'event',
            'type' => 'charge.dispute.created',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'dp_y', 'object' => 'dispute', 'amount' => 1000, 'charge' => 'ch_qa_refund',
                'metadata' => ['charbook_user_id' => (string) $other->id],
            ]],
        ]);

        $this->postJson('/api/webhooks/stripe', $contradictory->toArray())->assertOk(); // 2xx estable

        $this->assertSame(500, $this->balance($user), 'Cero efectos financieros.');
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
    }

    /** Dispute que referencia un charge (el stub decide si se recupera o falla). */
    private function disputeWithCharge(User $user, string $eventId): Event
    {
        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'charge.dispute.created',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'dp_z', 'object' => 'dispute', 'amount' => 1000, 'charge' => 'ch_qa_refund',
            ]],
        ]);
    }

    // ═══════════════ Metadata manipulada ═══════════════

    public function test_provider_metadata_cannot_override_internal_fields(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $intruder = User::factory()->create();

        // La compra local dice la verdad; la metadata del proveedor miente.
        $this->coinPurchase($user, $package, 1000);

        // Metadata hostil: intenta sobrescribir TODOS los campos calculados.
        $client = new RefundDisputeStubHttpClient([
            'id' => 'ch_qa_refund',
            'object' => 'charge',
            'amount' => 1000,
            'currency' => 'usd',
            'metadata' => [
                'kind' => 'coin_package',
                'charbook_user_id' => (string) $user->id,
                'package_id' => (string) $package->id,
                'type' => 'HACKED',
                'fraction' => 0.99,
                'target_fraction' => 0.99,
                'applied_fraction' => 0.99,
                'applied_amount_cents' => 999999,
                'user_id' => $intruder->id,
                'stripe_object_id' => 'evil',
                'charge_id' => 'evil_charge',
                'reversed_coins' => 9999,
            ],
        ]);
        ApiRequestor::setHttpClient($client);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_meta', 300, 'evt_meta')->toArray())->assertOk();

        $ledger = RevenueEvent::where('stripe_event_id', 'evt_meta')->firstOrFail();
        $this->assertSame('refund', $ledger->meta['type'], 'type interno prevalece.');
        $this->assertSame('refund_object', $ledger->meta['channel'], 'canal interno prevalece.');
        $this->assertSame('re_meta', $ledger->meta['stripe_object_id']);
        $this->assertSame('ch_qa_refund', $ledger->meta['charge_id']);
        $this->assertSame(300, (int) $ledger->meta['applied_amount_cents']);
        $this->assertSame(300, (int) $ledger->meta['total_applied_cents']);
        $this->assertSame(1000, (int) $ledger->meta['original_amount_cents'], 'el importe original no lo decide la metadata.');
        $this->assertSame($user->id, $ledger->user_id, 'El user_id no lo decide la metadata.');
        $this->assertArrayNotHasKey('reversed_coins', $ledger->meta);
        $this->assertSame(470, $this->balance($user), 'Se aplica el 30 % real, no el 99 %.');
    }

    // ═══════════════ Rollback por cada escritura ═══════════════

    public function test_revenue_event_failure_rolls_back_everything(): void
    {
        // Falla la PRIMERA escritura: no debe quedar reversal, wallet ni ledger.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        RevenueEvent::creating(fn () => throw new \RuntimeException('revenue caido'));

        try {
            $this->handle($this->refundCreatedEvent('re_A', 300, 'evt_a'));
            $this->fail('Se esperaba el fallo del ledger.');
        } catch (\RuntimeException $e) {
            $this->assertSame('revenue caido', $e->getMessage());
        }

        $this->assertCount(0, $this->reversals());
        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, \App\Models\CoinTransaction::count());
        $this->assertSame(0, \App\Models\CreatorCoinTransaction::count());
        RevenueEvent::flushEventListeners();
    }

    public function test_creator_ledger_failure_rolls_back_everything(): void
    {
        // Falla DESPUÉS de RevenueEvent y del wallet: todo debe revertirse.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $creator = User::factory()->create();
        \App\Models\CreatorWallet::create(['user_id' => $creator->id, 'pending_coins' => 100, 'available_coins' => 0]);
        \App\Models\CreatorCoinTransaction::create([
            'creator_id' => $creator->id, 'amount' => 100, 'status' => 'pending',
            'source' => 'unlock', 'meta' => ['reader_id' => $user->id],
        ]);
        $this->stripeReturnsCharge($user, $package, 1000);

        \App\Models\CreatorCoinTransaction::creating(function ($tx) {
            if ($tx->source === 'clawback') {
                throw new \RuntimeException('clawback caido');
            }
        });

        try {
            $this->handle($this->refundCreatedEvent('re_A', 300, 'evt_a'));
            $this->fail('Se esperaba el fallo del clawback.');
        } catch (\RuntimeException $e) {
            $this->assertSame('clawback caido', $e->getMessage());
        }

        $this->assertCount(0, $this->reversals(), 'reversal revertido.');
        $this->assertSame(0, RevenueEvent::count(), 'RevenueEvent revertido.');
        $this->assertSame(500, $this->balance($user), 'Saldo restaurado.');
        $this->assertSame(0, \App\Models\CoinTransaction::count(), 'CoinTransaction revertida.');
        \App\Models\CreatorCoinTransaction::flushEventListeners();
    }

    public function test_reversal_row_failure_rolls_back_everything(): void
    {
        // Falla la ÚLTIMA escritura (la fila de reversión).
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        \App\Models\StripePaymentReversal::creating(fn () => throw new \RuntimeException('reversal caido'));

        try {
            $this->handle($this->refundCreatedEvent('re_A', 300, 'evt_a'));
            $this->fail('Se esperaba el fallo de la fila de reversión.');
        } catch (\RuntimeException $e) {
            $this->assertSame('reversal caido', $e->getMessage());
        }

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, \App\Models\CoinTransaction::count());
        \App\Models\StripePaymentReversal::flushEventListeners();
    }

    // ═══════════════ Pérdida de respuesta ═══════════════

    public function test_response_loss_retry_is_idempotent_for_refund(): void
    {
        // La reversión se confirmó, pero el proveedor no recibió la respuesta y
        // reenvía el MISMO refund con otro event ID.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_first')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_retry')->toArray())->assertOk();

        $this->assertSame(470, $this->balance($user), 'Un solo efecto durable.');
        $this->assertSame(1, \App\Models\CoinTransaction::where('idempotency_key', 'refund:re_A')->count());
        $this->assertCount(1, $this->reversals());
    }

    public function test_response_loss_retry_is_idempotent_for_dispute(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->disputeWithCharge($user, 'evt_first')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->disputeWithCharge($user, 'evt_retry')->toArray())->assertOk();

        $this->assertSame(400, $this->balance($user), 'Un solo efecto durable (100 monedas).');
        $this->assertSame(1, \App\Models\CoinTransaction::where('idempotency_key', 'dispute:dp_z')->count());
        $this->assertCount(1, $this->reversals());
    }

    public function test_dispute_idempotency_key_uses_dispute_id(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->disputeWithCharge($user, 'evt_dp')->toArray())->assertOk();

        $this->assertSame(1, \App\Models\CoinTransaction::where('idempotency_key', 'dispute:dp_z')->count());
    }

    // ═══════════════ 23505 sobre la identidad financiera ═══════════════

    /** QueryException con el SQLSTATE indicado (PDOException expone $code protegida). */
    private function queryException(string $message, string $sqlState): \Illuminate\Database\QueryException
    {
        $previous = new \PDOException($message);
        $code = new \ReflectionProperty(\Exception::class, 'code');
        $code->setAccessible(true);
        $code->setValue($previous, $sqlState);

        return new \Illuminate\Database\QueryException('pgsql', 'insert into stripe_payment_reversals', [], $previous);
    }

    /**
     * Servicio con `paymentReversalExists` controlado: simula al worker que ganó la
     * carrera y ya confirmó la identidad financiera. SIMULACIÓN DETERMINISTA del
     * control de flujo — no es concurrencia real de PostgreSQL.
     */
    private function serviceWithReversalLookup(bool $found, ?array &$seen = null): StripeService
    {
        $service = new class(
            app(\App\Services\WalletService::class),
            app(\App\Services\CreatorLedgerService::class),
        ) extends StripeService {
            public bool $found = false;

            public array $seen = [];

            protected function paymentReversalExists(string $kind, string $objectId): bool
            {
                $this->seen[] = [$kind, $objectId];

                return $this->found;
            }
        };
        $service->found = $found;
        $this->app->instance(StripeService::class, $service);
        $seen = &$service->seen;

        return $service;
    }

    /**
     * Hace que la creación de la fila de reversión lance el SQLSTATE dado.
     *
     * El mensaje por defecto nombra el constraint EXACTO de la identidad financiera en
     * la forma de SQLite (el driver de los tests): sin nombre exacto el conflicto ya no
     * se traduce a duplicate_object.
     */
    private function reversalInsertFailsWith(
        string $sqlState,
        string $message = 'UNIQUE constraint failed: stripe_payment_reversals.kind, stripe_payment_reversals.stripe_object_id',
    ): void {
        \App\Models\StripePaymentReversal::creating(function () use ($sqlState, $message) {
            throw $this->queryException($message, $sqlState);
        });
    }

    public function test_refund_unique_violation_becomes_duplicate_object_after_rollback(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $service = $this->serviceWithReversalLookup(true, $seen);

        // El guard inicial NO encuentra el objeto → se ejecutan mutaciones → la
        // creación de la fila lanza 23505 → rollback → la consulta posterior SÍ
        // encuentra la identidad exacta → duplicate_object.
        $this->reversalInsertFailsWith('23505');

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_race')->toArray())->assertOk();

        $this->assertSame([['refund', 're_A']], $service->seen, 'Se verifica kind + object_id exactos.');
        $this->assertSame(500, $this->balance($user), 'Wallet sin cambios.');
        $this->assertSame(0, RevenueEvent::count(), 'Sin RevenueEvent adicional.');
        $this->assertSame(0, \App\Models\CoinTransaction::count(), 'Sin CoinTransaction adicional.');
        $this->assertSame(0, \App\Models\CreatorCoinTransaction::count(), 'Sin segundo clawback.');
        $this->assertCount(0, $this->reversals(), 'Sin fila parcial.');
        \App\Models\StripePaymentReversal::flushEventListeners();
    }

    public function test_dispute_unique_violation_becomes_duplicate_object_after_rollback(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $service = $this->serviceWithReversalLookup(true, $seen);
        $this->reversalInsertFailsWith('23505');

        $this->postJson('/api/webhooks/stripe', $this->disputeWithCharge($user, 'evt_race_dp')->toArray())->assertOk();

        $this->assertSame([['dispute', 'dp_z']], $service->seen, 'Identidad exacta del dispute.');
        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, \App\Models\CoinTransaction::count());
        $this->assertCount(0, $this->reversals());
        \App\Models\StripePaymentReversal::flushEventListeners();
    }

    public function test_orphan_unique_violation_is_rethrown(): void
    {
        // 23505 pero la identidad exacta NO existe tras el rollback → se relanza.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $this->serviceWithReversalLookup(false);
        $this->reversalInsertFailsWith('23505');

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_orphan')->toArray())
            ->assertStatus(500);

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
        \App\Models\StripePaymentReversal::flushEventListeners();
    }

    /**
     * Otros SQLSTATE se propagan y NUNCA se convierten en duplicate_object.
     *
     * @dataProvider nonUniqueSqlStates
     */
    public function test_non_unique_sqlstates_are_propagated(string $sqlState, string $message): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        // Aunque la identidad "existiera", un SQLSTATE distinto no puede traducirse.
        $service = $this->serviceWithReversalLookup(true, $seen);
        $this->reversalInsertFailsWith($sqlState, $message);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_other')->toArray())
            ->assertStatus(500);

        $this->assertSame([], $service->seen, 'Ni siquiera se consulta la identidad.');

        // El rollback completo se comprueba con los SQLSTATE no-concurrencia: ante un
        // 40P01 Laravel NO revierte el savepoint de la transacción anidada que
        // RefreshDatabase mantiene abierta en tests. En producción, sin esa
        // transacción externa, el rollback sí es completo.
        if ($sqlState !== '40P01') {
            $this->assertSame(500, $this->balance($user), 'Rollback completo.');
            $this->assertSame(0, RevenueEvent::count());
        }
        \App\Models\StripePaymentReversal::flushEventListeners();
    }

    public static function nonUniqueSqlStates(): array
    {
        return [
            '23502 not null' => ['23502', 'null value in column violates not-null constraint'],
            '40P01 deadlock' => ['40P01', 'deadlock detected'],
            '08006 connection' => ['08006', 'connection failure'],
        ];
    }

    public function test_identity_match_requires_both_kind_and_object_id(): void
    {
        // El helper real exige AMBOS: una fila con el mismo object_id pero otro kind
        // no cuenta como la misma identidad financiera.
        \App\Models\StripePaymentReversal::create([
            'kind' => 'dispute',
            'stripe_object_id' => 're_A',
            'stripe_charge_id' => 'ch_qa_refund',
            'status' => 'applied',
        ]);

        $service = app(StripeService::class);
        $exists = new \ReflectionMethod($service, 'paymentReversalExists');

        $this->assertTrue($exists->invoke($service, 'dispute', 're_A'));
        $this->assertFalse($exists->invoke($service, 'refund', 're_A'), 'kind distinto → no coincide.');
        $this->assertFalse($exists->invoke($service, 'dispute', 're_B'), 'object_id distinto → no coincide.');
    }

    public function test_invalid_dispute_event_has_no_financial_effect(): void
    {
        [$user, $package] = $this->buyerWithPackage(500);
        $client = new RefundDisputeStubHttpClient;
        ApiRequestor::setHttpClient($client);

        // event.id puramente numérico → identidad rechazada.
        $this->postJson('/api/webhooks/stripe', $this->disputeEvent($user, $package, '123456')->toArray())->assertOk();

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame([], $client->calls);
    }

    // ═══════════════ Serialización por cargo (estado agregado) ═══════════════

    private function states(): Collection
    {
        return StripeChargeReversalState::orderBy('id')->get();
    }

    private function state(string $chargeId = 'ch_qa_refund'): StripeChargeReversalState
    {
        return StripeChargeReversalState::where('stripe_charge_id', $chargeId)->firstOrFail();
    }

    /** charge.refunded con acumulado explícito (canal CHECKPOINT). */
    private function checkpointEvent(User $user, CoinPackage $package, int $amount, int $refunded, string $eventId): Event
    {
        $this->coinPurchase($user, $package, $amount);

        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'charge.refunded',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'ch_qa_refund',
                'object' => 'charge',
                'amount' => $amount,
                'amount_refunded' => $refunded,
                'metadata' => $this->chargeMeta($user, $package),
            ]],
        ]);
    }

    /** charge.dispute.created con importe arbitrario (canal DISPUTE, incremental). */
    private function disputeAmountEvent(string $disputeId, int $amount, string $eventId): Event
    {
        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'charge.dispute.created',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => $disputeId, 'object' => 'dispute', 'amount' => $amount, 'charge' => 'ch_qa_refund',
            ]],
        ]);
    }

    public function test_charge_reversal_state_is_unique_per_charge(): void
    {
        // La exclusión mutua depende de que exista UNA sola fila por cargo: el unique
        // es lo que hace que `SELECT … FOR UPDATE` bloquee siempre la misma fila.
        StripeChargeReversalState::create([
            'stripe_charge_id' => 'ch_unique',
            'original_amount_cents' => 1000,
        ]);

        $this->expectException(QueryException::class);
        StripeChargeReversalState::create([
            'stripe_charge_id' => 'ch_unique',
            'original_amount_cents' => 1000,
        ]);
    }

    public function test_reversals_of_the_same_charge_share_one_state_row(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_a')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->disputeAmountEvent('dp_A', 200, 'evt_b')->toArray())->assertOk();

        $this->assertCount(1, $this->states(), 'Un cargo → una fila de serialización.');
        $this->assertSame(500, $this->state()->total_applied_cents);
        $this->assertSame(300, $this->state()->refund_applied_cents);
        $this->assertSame(200, $this->state()->dispute_applied_cents);
    }

    public function test_two_reversals_of_same_charge_cannot_exceed_full_amount(): void
    {
        // 700 de refund + 700 de disputa sobre un cargo de 1000 NO son 1400: el
        // agregado bloqueado impone el tope del 100 % (antes cada reversión leía un
        // conjunto vacío y ambas podían comprometer el importe completo).
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_big', 700, 'evt_r')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->disputeAmountEvent('dp_big', 700, 'evt_d')->toArray())->assertOk();

        $this->assertSame(1000, $this->state()->total_applied_cents, 'Nunca por encima del cargo.');
        $this->assertSame(100, $this->state()->applied_coins, 'Como máximo las monedas del paquete.');
        $this->assertSame(400, $this->balance($user), '500 − 100, no 500 − 140.');
        $this->assertSame(1000, (int) $this->reversals()->sum('applied_amount_cents'));
    }

    public function test_partial_dispute_after_refund_is_incremental(): void
    {
        // `dispute.amount` es lo que reclama ESA disputa, no un objetivo acumulado:
        // tras un refund del 30 %, una disputa de 200 añade otro 20 % (antes se
        // interpretaba como "objetivo 20 %", ya superado, y no aplicaba nada).
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_r')->toArray())->assertOk();
        $this->assertSame(470, $this->balance($user));

        $this->postJson('/api/webhooks/stripe', $this->disputeAmountEvent('dp_partial', 200, 'evt_d')->toArray())->assertOk();

        $this->assertSame(500, $this->state()->total_applied_cents);
        $this->assertSame(50, $this->state()->applied_coins);
        $this->assertSame(450, $this->balance($user), '30 % + 20 % = 50 monedas.');
    }

    public function test_dispute_after_full_refund_applies_nothing(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_full', 1000, 'evt_r')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->disputeAmountEvent('dp_after', 1000, 'evt_d')->toArray())->assertOk();

        $this->assertSame(1000, $this->state()->total_applied_cents);
        $this->assertSame(400, $this->balance($user), 'Solo las 100 monedas del paquete.');
        $this->assertSame('already_fully_reversed', $this->reversals()->last()->status);
    }

    /**
     * El objetivo del canal refund es max(objetos, checkpoint): los dos órdenes de
     * llegada convergen al MISMO total sin duplicar (antes charge.refunded tras
     * refund.created volvía a contabilizar el mismo importe).
     *
     * @dataProvider refundArrivalOrders
     */
    public function test_both_arrival_orders_reach_the_same_total(bool $checkpointFirst): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $object = $this->refundCreatedEvent('re_A', 300, 'evt_object');
        $checkpoint = $this->checkpointEvent($user, $package, 1000, 300, 'evt_checkpoint');

        foreach ($checkpointFirst ? [$checkpoint, $object] : [$object, $checkpoint] as $event) {
            $this->postJson('/api/webhooks/stripe', $event->toArray())->assertOk();
        }

        $this->assertSame(300, $this->state()->total_applied_cents, 'Se cuenta una sola vez.');
        $this->assertSame(30, $this->state()->applied_coins);
        $this->assertSame(470, $this->balance($user));
        $this->assertSame(300, (int) $this->reversals()->sum('applied_amount_cents'));
    }

    public static function refundArrivalOrders(): array
    {
        return [
            'refund.created primero' => [false],
            'charge.refunded primero' => [true],
        ];
    }

    // ═══════════════ Precisión entera ═══════════════

    public function test_three_tranches_reverse_exactly_all_coins(): void
    {
        // 333 + 333 + 334 de 1000: el redondeo half-up ENTERO por tramo suma
        // exactamente 100 monedas, sin deriva acumulada de coma flotante.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        foreach ([['re_1', 333], ['re_2', 333], ['re_3', 334]] as $i => [$id, $amount]) {
            $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent($id, $amount, "evt_t{$i}")->toArray())->assertOk();
        }

        $this->assertSame(1000, $this->state()->total_applied_cents);
        $this->assertSame(100, $this->state()->applied_coins, 'Ni 99 ni 101.');
        $this->assertSame(400, $this->balance($user));
        $this->assertSame([33, 34, 33], $this->reversals()->pluck('applied_coins')->all());
    }

    /**
     * Importes donde la fracción decimal(8,6) pierde información: los centavos
     * enteros siguen siendo exactos y las monedas se calculan sin desbordar.
     *
     * @dataProvider subCentCharges
     */
    public function test_tiny_fraction_keeps_exact_cents_without_coins(int $chargeCents): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, $chargeCents);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_tiny', 1, 'evt_tiny')->toArray())->assertOk();

        $row = $this->reversals()->sole();
        $this->assertSame(1, (int) $row->applied_amount_cents, 'El centavo se registra exacto.');
        $this->assertSame(0, (int) $row->applied_coins, 'Menos de media moneda → 0.');
        // decimal(8,6) no puede representar estas fracciones (5,0E-7 y 1,0E-8): la
        // columna queda en 0 o en el mínimo representable. Por eso NO es autoritativa.
        $this->assertLessThan(0.00001, (float) $row->applied_fraction, 'La fracción es derivada y pierde precisión.');
        $this->assertSame(1, $this->state()->total_applied_cents);
        $this->assertSame(500, $this->balance($user), 'Sin monedas devueltas.');
    }

    public static function subCentCharges(): array
    {
        return [
            '1 de 2.000.000' => [2_000_000],
            '1 de 99.999.999' => [99_999_999],
        ];
    }

    public function test_half_up_rounding_is_integer_and_matches_creator_clawback(): void
    {
        // 5 de 1000 sobre 100 monedas = 0,5 exacto → half-up = 1 moneda.
        $this->assertSame(1, CreatorLedgerService::proportionalCoins(100, 5, 1000));
        $this->assertSame(0, CreatorLedgerService::proportionalCoins(100, 4, 1000));
        $this->assertSame(100, CreatorLedgerService::proportionalCoins(100, 1000, 1000));
        $this->assertSame(100, CreatorLedgerService::proportionalCoins(100, 5000, 1000), 'Nunca por encima del total.');
        $this->assertSame(0, CreatorLedgerService::proportionalCoins(100, 1, 0), 'Original 0 → 0, jamás "todo".');
        $this->assertSame(0, CreatorLedgerService::proportionalCoins(100, -5, 1000));
    }

    // ═══════════════ Correlación fail-closed ═══════════════

    /**
     * Instala un charge con metadata arbitraria y SIN compra local: es el escenario de
     * correlación incompleta / cargo ajeno.
     */
    private function stripeReturnsChargeWithMeta(array $meta, int $amount = 1000): void
    {
        ApiRequestor::setHttpClient(new RefundDisputeStubHttpClient([
            'id' => 'ch_qa_refund',
            'object' => 'charge',
            'amount' => $amount,
            'amount_refunded' => 0,
            'currency' => 'usd',
            'metadata' => $meta,
        ]));
    }

    /**
     * Sustituye los marcadores {user} y {package} por ids reales del fixture.
     *
     * @param  array<string,string>  $meta
     * @return array<string,string>
     */
    private function resolveMetaPlaceholders(array $meta, User $user, CoinPackage $package): array
    {
        $resolved = [];
        foreach ($meta as $key => $value) {
            $resolved[$key] = match ($value) {
                '{user}' => (string) $user->id,
                '{package}' => (string) $package->id,
                default => $value,
            };
        }

        return $resolved;
    }

    /**
     * CONTRATO B — evento MARCADO como compra de CharBook pero incompleto o
     * contradictorio. Cero efectos de cualquier tipo y 500 reintentable: antes se
     * registraba el evento negativo y se omitían monedas y clawback, dejando un éxito
     * parcial permanente que ningún reintento corregía.
     *
     * @dataProvider incompleteCorrelations
     */
    public function test_incomplete_correlation_is_fail_closed(array $meta): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $creator = User::factory()->create();
        $this->unlockEarning($creator->id, $user->id, 100);
        $this->stripeReturnsChargeWithMeta($this->resolveMetaPlaceholders($meta, $user, $package));

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_bad', 300, 'evt_bad')->toArray())
            ->assertStatus(500);

        $this->assertSame(0, RevenueEvent::count(), 'Cero RevenueEvent.');
        $this->assertCount(0, $this->reversals(), 'Cero StripePaymentReversal.');
        $this->assertCount(0, $this->states(), 'Ni siquiera se abre el estado agregado.');
        $this->assertSame(0, CoinTransaction::count(), 'Cero CoinTransaction.');
        $this->assertSame(500, $this->balance($user), 'Wallet intacto.');
        $this->assertSame(0, CreatorCoinTransaction::where('source', 'clawback')->count(), 'Cero clawback.');
        $this->assertSame(100, (int) CreatorWallet::firstWhere('user_id', $creator->id)->pending_coins);
        $this->assertSame(
            0,
            StripePaymentReversal::where('stripe_object_id', 're_bad')->count(),
            'La identidad financiera NO queda consumida.',
        );
    }

    public static function incompleteCorrelations(): array
    {
        return [
            // kind ausente pero CON marcadores de CharBook: el tipo no se adivina.
            'kind ausente' => [['charbook_user_id' => '{user}', 'package_id' => '{package}']],
            'kind incorrecto' => [['kind' => 'gift_card', 'charbook_user_id' => '{user}', 'package_id' => '{package}']],
            'kind vacío' => [['kind' => '   ', 'charbook_user_id' => '{user}', 'package_id' => '{package}']],
            'coin_package sin user ID' => [['kind' => 'coin_package', 'package_id' => '{package}']],
            'coin_package sin package ID' => [['kind' => 'coin_package', 'charbook_user_id' => '{user}']],
            'usuario inexistente' => [['kind' => 'coin_package', 'charbook_user_id' => '999999', 'package_id' => '{package}']],
            'paquete inexistente' => [['kind' => 'coin_package', 'charbook_user_id' => '{user}', 'package_id' => '999999']],
            'user ID no numérico' => [['kind' => 'coin_package', 'charbook_user_id' => 'admin', 'package_id' => '{package}']],
            'package ID no numérico' => [['kind' => 'coin_package', 'charbook_user_id' => '{user}', 'package_id' => 'pro']],
            // Metadata PARCIAL: un solo marcador suelto no basta para correlacionar.
            'solo package_id' => [['package_id' => '{package}']],
            'solo charbook_user_id' => [['charbook_user_id' => '{user}']],
            'suscripción sin usuario' => [['kind' => 'subscription']],
        ];
    }

    public function test_subscription_charge_with_package_is_association_mismatch(): void
    {
        // CONTRADICTORIO: una suscripción no entrega monedas. 2xx estable sin efectos.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsChargeWithMeta([
            'kind' => 'subscription',
            'charbook_user_id' => (string) $user->id,
            'package_id' => (string) $package->id,
        ]);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_sub_bad', 300, 'evt_sub_bad')->toArray())
            ->assertOk();

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
        $this->assertCount(0, $this->states());
    }

    public function test_incomplete_correlation_does_not_consume_the_financial_identity(): void
    {
        // Tras el 500, el MISMO refund.id debe poder aplicarse entero cuando la
        // correlación se corrige: el fallo no puede dejar la identidad quemada.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsChargeWithMeta(['kind' => 'coin_package', 'charbook_user_id' => (string) $user->id]);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_retry', 300, 'evt_1')->toArray())
            ->assertStatus(500);

        $this->stripeReturnsCharge($user, $package, 1000);
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_retry', 300, 'evt_2')->toArray())->assertOk();

        $this->assertSame(470, $this->balance($user), 'La reversión se aplica completa al reintentar.');
        $this->assertSame(300, $this->state()->total_applied_cents);
        $this->assertCount(1, $this->reversals());
    }

    public function test_contradicting_event_does_not_touch_an_existing_charge_state(): void
    {
        // Un estado agregado ya abierto por una reversión válida no puede quedar
        // contaminado por un evento posterior que contradiga la compra.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $intruder = User::factory()->create();
        $this->stripeReturnsCharge($user, $package, 1000);
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_ok', 300, 'evt_ok')->toArray())->assertOk();
        $before = $this->state()->only(['total_applied_cents', 'refund_objects_cents', 'applied_coins', 'status']);

        // Mismo charge, otro comprador en la metadata → association_mismatch.
        $this->stripeReturnsChargeWithMeta([
            'kind' => 'coin_package',
            'charbook_user_id' => (string) $intruder->id,
            'package_id' => (string) $package->id,
        ]);
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_bad', 200, 'evt_bad')->toArray())
            ->assertOk();

        $this->assertSame($before, $this->state()->only(['total_applied_cents', 'refund_objects_cents', 'applied_coins', 'status']));
        $this->assertSame(470, $this->balance($user));
        $this->assertNull(Wallet::firstWhere('user_id', $intruder->id), 'El intruso ni siquiera estrena monedero.');
        $this->assertCount(1, $this->reversals(), 'La identidad re_bad no se consume.');
    }

    /**
     * CONTRATO A — evento AJENO a CharBook: ni compra local, ni marcadores, ni
     * correlación por PaymentIntent. Se ignora con 2xx y CERO efectos.
     *
     * Antes se le abría un estado agregado y se le anotaba un RevenueEvent negativo:
     * eso consumía remanente del cargo y podía impedir que un refund legítimo posterior
     * se aplicara entero.
     *
     * @dataProvider foreignCharges
     */
    public function test_foreign_charge_is_ignored_without_any_effect(array $meta): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsChargeWithMeta($meta);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_ext', 300, 'evt_ext')->toArray())->assertOk();

        $this->assertSame(500, $this->balance($user), 'Ningún monedero tocado.');
        $this->assertSame(0, RevenueEvent::count(), 'Sin evento contable local.');
        $this->assertSame(0, CoinTransaction::count());
        $this->assertCount(0, $this->states(), 'No se abre agregado ni se consume remanente.');
        $this->assertCount(0, $this->reversals());
    }

    public static function foreignCharges(): array
    {
        return [
            'metadata vacía' => [[]],
            'metadata de otro sistema' => [['order_ref' => 'A-1', 'source' => 'partner']],
        ];
    }

    public function test_foreign_event_does_not_consume_the_charge_before_a_valid_refund(): void
    {
        // (1) charge.refunded sin metadata ni compra local: se ignora por completo.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $foreign = Event::constructFrom([
            'id' => 'evt_foreign',
            'object' => 'event',
            'type' => 'charge.refunded',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'ch_qa_refund', 'object' => 'charge',
                'amount' => 1000, 'amount_refunded' => 300, 'currency' => 'usd', 'metadata' => [],
            ]],
        ]);
        $this->postJson('/api/webhooks/stripe', $foreign->toArray())->assertOk();

        $this->assertCount(0, $this->states(), 'No consume 300 centavos.');

        // (2) El cargo se reconcilia tarde: aparece la compra local (por ejemplo tras
        // una importación manual o un checkout procesado con retraso).
        $this->stripeReturnsCharge($user, $package, 1000);

        // (3) Ahora sí: la devolución completa se aplica íntegra.
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_late', 1000, 'evt_late')->toArray())->assertOk();

        $this->assertSame(1000, $this->state()->total_applied_cents);
        $this->assertSame(100, $this->state()->applied_coins);
        $this->assertSame(400, $this->balance($user), 'Se devuelven las 100 monedas completas.');
    }

    /**
     * CONTRATO C — reversión de SUSCRIPCIÓN.
     *
     * `kind=subscription` + `charbook_user_id` en la metadata NO basta por sí solo:
     * hace falta correlación local verificable (customer de Stripe ligado al usuario y
     * Subscription local). Con ella, se contabiliza el evento negativo CON usuario y
     * sin tocar monedero ni Creator Coins.
     */
    private function subscriptionCharge(User $user, array $overrides = []): void
    {
        ApiRequestor::setHttpClient(new RefundDisputeStubHttpClient(array_merge([
            'id' => 'ch_qa_refund',
            'object' => 'charge',
            'amount' => 1000,
            'amount_refunded' => 0,
            'currency' => 'usd',
            'customer' => 'cus_qa',
            'invoice' => 'in_qa',
            'metadata' => ['kind' => 'subscription', 'charbook_user_id' => (string) $user->id],
        ], $overrides)));
    }

    /** Usuario con customer de Stripe y Subscription local: correlación verificable. */
    private function subscriberWithLocalSubscription(): User
    {
        $user = User::factory()->create(['stripe_customer_id' => 'cus_qa']);
        Wallet::create(['user_id' => $user->id, 'premium_balance' => 500, 'reward_balance' => 0]);
        \App\Models\Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => 'active',
            'stripe_subscription_id' => 'sub_qa',
            'current_period_end' => $this->now->copy()->addMonth(),
        ]);

        return $user;
    }

    public function test_valid_subscription_charge_reverses_without_coins(): void
    {
        $user = $this->subscriberWithLocalSubscription();
        $this->subscriptionCharge($user);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_sub', 300, 'evt_sub')->toArray())->assertOk();

        $this->assertSame($user->id, RevenueEvent::firstOrFail()->user_id, 'El usuario sí se correlaciona.');
        $this->assertSame(500, $this->balance($user), 'Una suscripción no devuelve monedas.');
        $this->assertSame(0, CoinTransaction::count());
        $this->assertSame(0, (int) $this->reversals()->sole()->applied_coins);
        $this->assertSame(300, $this->state()->total_applied_cents);
    }

    /**
     * Sin correlación local verificable: fail-closed y reintentable, con CERO efectos.
     *
     * @dataProvider unverifiableSubscriptionCorrelations
     */
    public function test_subscription_without_verifiable_local_correlation_is_fail_closed(
        string $scenario, int $expectedStatus
    ): void {
        $user = $this->subscriberWithLocalSubscription();
        $other = User::factory()->create(['stripe_customer_id' => 'cus_otro']);

        match ($scenario) {
            'sin_subscription_local' => \App\Models\Subscription::query()->delete(),
            'customer_desconocido' => $this->subscriptionCharge($user, ['customer' => 'cus_fantasma']),
            'customer_de_otro_usuario' => $this->subscriptionCharge($user, ['customer' => 'cus_otro']),
            'invoice_de_otro_usuario' => RevenueEvent::create([
                'category' => 'subscription', 'user_id' => $other->id,
                'stripe_event_id' => 'evt_inv', 'stripe_invoice_id' => 'in_qa',
            ]),
            'sin_customer' => $this->subscriptionCharge($user, ['customer' => null]),
            'con_paquete' => $this->subscriptionCharge($user, [
                'metadata' => ['kind' => 'subscription', 'charbook_user_id' => (string) $user->id, 'package_id' => '7'],
            ]),
            'otra_moneda' => $this->subscriptionCharge($user, ['currency' => 'eur']),
        };

        if (! in_array($scenario, ['customer_desconocido', 'customer_de_otro_usuario', 'sin_customer', 'con_paquete', 'otra_moneda'], true)) {
            $this->subscriptionCharge($user);
        }

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_sub', 300, 'evt_sub')->toArray())
            ->assertStatus($expectedStatus);

        $this->assertCount(0, $this->states(), 'Sin StripeChargeReversalState.');
        $this->assertCount(0, $this->reversals(), 'Sin StripePaymentReversal.');
        $this->assertSame(0, CoinTransaction::count(), 'Sin CoinTransaction.');
        $this->assertSame(500, $this->balance($user), 'Wallet intacta.');
        $this->assertSame(0, CreatorCoinTransaction::count(), 'Sin Creator Ledger.');
        // Las reversiones se contabilizan con category 'other': no debe haber ninguna.
        $this->assertSame(0, RevenueEvent::where('category', 'other')->count(), 'Sin RevenueEvent de reversión.');
    }

    public static function unverifiableSubscriptionCorrelations(): array
    {
        return [
            // Reconciliación (500 reintentable): falta información local.
            'sin Subscription local' => ['sin_subscription_local', 500],
            'customer desconocido' => ['customer_desconocido', 500],
            'sin customer' => ['sin_customer', 500],
            // Contradicción (2xx estable, cero efectos).
            'customer de otro usuario' => ['customer_de_otro_usuario', 200],
            'invoice de otro usuario' => ['invoice_de_otro_usuario', 200],
            'suscripción con package_id' => ['con_paquete', 200],
            'suscripción en otra moneda' => ['otra_moneda', 200],
        ];
    }

    public function test_dispute_with_incomplete_correlation_is_fail_closed(): void
    {
        // El mismo contrato rige para el canal dispute, no solo para refunds.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsChargeWithMeta(['kind' => 'coin_package', 'package_id' => (string) $package->id]);

        $this->postJson('/api/webhooks/stripe', $this->disputeWithCharge($user, 'evt_dp_bad')->toArray())
            ->assertStatus(500);

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
        $this->assertCount(0, $this->states());
    }

    public function test_cumulative_checkpoint_with_incomplete_correlation_is_fail_closed(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();

        $incomplete = Event::constructFrom([
            'id' => 'evt_cp_bad',
            'object' => 'event',
            'type' => 'charge.refunded',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'ch_qa_refund',
                'object' => 'charge',
                'amount' => 1000,
                'amount_refunded' => 300,
                'metadata' => ['kind' => 'coin_package', 'charbook_user_id' => (string) $user->id],
            ]],
        ]);

        $this->postJson('/api/webhooks/stripe', $incomplete->toArray())->assertStatus(500);

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
        $this->assertCount(0, $this->states());
    }

    public function test_zero_original_amount_is_fail_closed(): void
    {
        // Un cargo de 0 NO es "100 % revertido": sin base aritmética no se revierte.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 0);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_zero', 300, 'evt_zero')->toArray())
            ->assertStatus(500);

        $this->assertSame(500, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
        $this->assertCount(0, $this->states());
    }

    public function test_inconsistent_charge_amount_between_events_is_association_mismatch(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_a')->toArray())->assertOk();

        // El mismo cargo informa ahora otro importe original. La COMPRA manda: se
        // rechaza sin efectos en vez de mezclar dos bases aritméticas.
        $contradictory = Event::constructFrom([
            'id' => 'evt_b',
            'object' => 'event',
            'type' => 'charge.refunded',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'ch_qa_refund', 'object' => 'charge', 'amount' => 2000,
                'amount_refunded' => 600, 'currency' => 'usd', 'metadata' => $this->chargeMeta($user, $package),
            ]],
        ]);
        $this->postJson('/api/webhooks/stripe', $contradictory->toArray())->assertOk();

        $this->assertSame(300, $this->state()->total_applied_cents, 'El estado no se contamina.');
        $this->assertSame(470, $this->balance($user));
        $this->assertCount(1, $this->reversals());
    }

    public function test_currency_mismatch_with_the_purchase_is_rejected(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->coinPurchase($user, $package, 1000, currency: 'eur');
        ApiRequestor::setHttpClient(new RefundDisputeStubHttpClient([
            'id' => 'ch_qa_refund', 'object' => 'charge', 'amount' => 1000,
            'amount_refunded' => 0, 'currency' => 'usd',
            'metadata' => $this->chargeMeta($user, $package),
        ]));

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_cur', 300, 'evt_cur')->toArray())->assertOk();

        $this->assertSame(500, $this->balance($user));
        $this->assertCount(0, $this->states());
        $this->assertSame(0, RevenueEvent::count());
    }

    // ═══════════════ 23505: constraint concreto ═══════════════

    /**
     * SOLO el unique de la identidad financiera puede volverse `duplicate_object`.
     * Cualquier otro constraint —agregado, compra, evento contable, monedero o
     * clawback— se relanza aunque la identidad "existiera": darlo por aplicado
     * cerraría una reversión que jamás se escribió.
     *
     * @dataProvider unrelatedUniqueConstraints
     */
    public function test_unrelated_unique_violations_are_rethrown(string $constraint): void
    {
        $service = $this->serviceWithReversalLookup(true, $seen);
        $resolve = new \ReflectionMethod($service, 'resolveUniqueViolation');
        $e = $this->queryException("UNIQUE constraint failed: {$constraint}", '23505');

        try {
            $resolve->invoke($service, $e, 'refund', 're_A', 'ch_qa_refund', 'evt_x');
            $this->fail("El conflicto de {$constraint} debe relanzarse.");
        } catch (QueryException $thrown) {
            $this->assertSame($e, $thrown);
        }

        $this->assertSame([], $service->seen, 'No se consulta la identidad financiera.');
    }

    public static function unrelatedUniqueConstraints(): array
    {
        return [
            'agregado por cargo' => ['stripe_charge_reversal_states.stripe_charge_id'],
            'compra por charge' => ['stripe_coin_purchases.stripe_charge_id'],
            'compra por payment intent' => ['stripe_coin_purchases.stripe_payment_intent_id'],
            'compra por sesión' => ['stripe_coin_purchases.stripe_checkout_session_id'],
            'evento contable' => ['revenue_events.stripe_event_id'],
            'monedero' => ['coin_transactions.idempotency_key'],
            'clawback del creador' => ['creator_coin_transactions.idempotency_key'],
            'misma tabla, otra columna' => ['stripe_payment_reversals.stripe_event_id'],
        ];
    }

    public function test_financial_identity_unique_violation_is_duplicate_object(): void
    {
        $service = $this->serviceWithReversalLookup(true, $seen);
        $resolve = new \ReflectionMethod($service, 'resolveUniqueViolation');
        $e = $this->queryException(
            'UNIQUE constraint failed: stripe_payment_reversals.kind, stripe_payment_reversals.stripe_object_id',
            '23505',
        );

        $this->assertSame('duplicate_object', $resolve->invoke($service, $e, 'refund', 're_A', 'ch_qa_refund', 'evt_x'));
        $this->assertSame([['refund', 're_A']], $service->seen);
    }

    public function test_constraint_identifier_is_extracted_per_driver(): void
    {
        // El nombre EXACTO se extrae de las dos formas reales: PostgreSQL lo nombra,
        // SQLite enumera tabla y columnas. Sin nombre exacto no hay clasificación.
        $service = app(StripeService::class);
        $identify = new \ReflectionMethod($service, 'uniqueConstraintIdentifier');

        $this->assertSame(
            'stripe_payment_reversals_kind_stripe_object_id_unique',
            $identify->invoke($service, $this->queryException(
                'duplicate key value violates unique constraint "stripe_payment_reversals_kind_stripe_object_id_unique"',
                '23505',
            )),
        );

        $this->assertSame(
            'stripe_payment_reversals:kind,stripe_object_id',
            $identify->invoke($service, $this->queryException(
                'UNIQUE constraint failed: stripe_payment_reversals.kind, stripe_payment_reversals.stripe_object_id',
                '23505',
            )),
        );

        $this->assertNull(
            $identify->invoke($service, $this->queryException('duplicate key value violates unique constraint', '23505')),
            'Sin nombre de constraint no se clasifica nada.',
        );
    }

    // ═══════════════ Orden de locks ═══════════════

    /**
     * Orden de adquisición DENTRO de la transacción de reversión. SQLite no emite
     * `FOR UPDATE` (su gramática lo compila a cadena vacía), así que aquí se verifica
     * la SECUENCIA de tablas; la cláusula de bloqueo se comprueba aparte contra la
     * gramática de PostgreSQL. Es una comprobación estructural determinista, NO
     * concurrencia real.
     */
    private function lockOrderDuring(callable $fn): array
    {
        $order = [];
        $baseLevel = DB::transactionLevel();

        DB::listen(function ($query) use (&$order, $baseLevel): void {
            if (DB::transactionLevel() <= $baseLevel) {
                return;
            }
            foreach (['stripe_charge_reversal_states', 'stripe_payment_reversals', 'wallets', 'creator_coin_transactions'] as $table) {
                if (str_contains($query->sql, "select * from \"{$table}\"") && ! in_array($table, $order, true)) {
                    $order[] = $table;
                }
            }
        });

        $fn();

        return $order;
    }

    public function test_lock_order_starts_with_the_charge_state(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $order = $this->lockOrderDuring(function () {
            $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_order')->toArray())->assertOk();
        });

        $this->assertNotEmpty($order);
        $this->assertSame('stripe_charge_reversal_states', $order[0], 'El agregado se bloquea PRIMERO.');
        $this->assertSame('stripe_payment_reversals', $order[1] ?? null, 'Después la identidad financiera.');
    }

    /** Ganancia de creador por un desbloqueo del comprador (base del clawback). */
    private function unlockEarning(int $creatorId, int $buyerId, int $coins): CreatorCoinTransaction
    {
        CreatorWallet::firstOrCreate(['user_id' => $creatorId], ['pending_coins' => 0, 'available_coins' => 0]);
        CreatorWallet::where('user_id', $creatorId)->increment('pending_coins', $coins);

        return CreatorCoinTransaction::create([
            'creator_id' => $creatorId,
            'amount' => $coins,
            'status' => 'pending',
            'source' => 'unlock',
            'available_at' => $this->now->copy()->addDays(7),
            'meta' => ['reader_id' => $buyerId],
        ]);
    }

    public function test_creator_earnings_are_selected_under_lock_in_id_order(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $creator = User::factory()->create();
        $this->unlockEarning($creator->id, $user->id, 40);
        $this->unlockEarning($creator->id, $user->id, 60);

        $sqls = [];
        DB::listen(function ($q) use (&$sqls): void {
            $sqls[] = $q->sql;
        });

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 500, 'evt_lock')->toArray())->assertOk();

        $locking = array_values(array_filter($sqls, fn ($sql) => str_contains($sql, 'from "creator_coin_transactions"')
            && str_contains($sql, '"id" in (')));

        $this->assertNotEmpty($locking, 'Las ganancias originales se releen por id.');
        $this->assertStringContainsString('order by "id" asc', $locking[0], 'Orden determinista → sin deadlock.');
    }

    public function test_postgres_lock_clause_is_for_update_ordered_by_id(): void
    {
        // La gramática de SQLite compila el lock a cadena vacía, así que la cláusula
        // real se comprueba con la gramática de PostgreSQL (sin conexión: `toSql()`
        // no toca el PDO).
        $pg = new PostgresConnection(
            fn () => throw new \RuntimeException('Esta conexión no debe abrirse.'),
            'charbook_grammar_check',
        );

        $sql = $pg->table('creator_coin_transactions')
            ->whereIn('id', [1, 2])
            ->orderBy('id')
            ->lockForUpdate()
            ->toSql();

        $this->assertStringContainsString('order by "id" asc', $sql);
        $this->assertStringContainsString('for update', $sql);

        $stateSql = $pg->table('stripe_charge_reversal_states')
            ->where('stripe_charge_id', 'ch_x')
            ->lockForUpdate()
            ->toSql();
        $this->assertStringContainsString('for update', $stateSql);
    }

    // ═══════════════ Snapshot de compra vs catálogo editable ═══════════════

    public function test_edited_coin_package_does_not_change_the_reversed_coins(): void
    {
        // La compra acreditó 100 + 20 = 120 monedas. Después el administrador sube el
        // paquete a 500 + 100: el reembolso debe devolver 120, jamás 600.
        [$user, $package] = $this->buyerWithPackage(500);
        $this->stripeReturnsCharge($user, $package, 1000);
        $this->assertSame(120, (int) StripeCoinPurchase::firstOrFail()->total_coins);

        $package->update(['coins' => 500, 'bonus_coins' => 100]);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_edit', 1000, 'evt_edit')->toArray())->assertOk();

        $this->assertSame(120, $this->state()->applied_coins, 'Las monedas salen del snapshot.');
        $this->assertSame(380, $this->balance($user), '500 − 120, no 500 − 600.');
    }

    public function test_deleted_coin_package_still_reverses_the_purchased_coins(): void
    {
        [$user, $package] = $this->buyerWithPackage(500);
        $this->stripeReturnsCharge($user, $package, 1000);
        $packageId = $package->id;
        $package->delete();

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_gone', 1000, 'evt_gone')->toArray())->assertOk();

        $this->assertSame(120, $this->state()->applied_coins, 'No depende de que el paquete exista.');
        $this->assertSame(380, $this->balance($user));
        $this->assertSame(
            (string) $packageId,
            $this->reversals()->sole()->meta['package_id'],
            'El paquete histórico se conserva para auditoría.',
        );
    }

    public function test_later_event_with_a_different_package_is_association_mismatch(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $other = CoinPackage::create([
            'name' => 'Otro', 'coins' => 500, 'bonus_coins' => 0,
            'price_usd' => 10.00, 'is_active' => true, 'sort' => 9,
        ]);
        $this->stripeReturnsCharge($user, $package, 1000);
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_ok', 300, 'evt_ok')->toArray())->assertOk();

        $this->stripeReturnsChargeWithMeta([
            'kind' => 'coin_package',
            'charbook_user_id' => (string) $user->id,
            'package_id' => (string) $other->id,
        ]);
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_other', 300, 'evt_other')->toArray())->assertOk();

        $this->assertSame(300, $this->state()->total_applied_cents, 'Nada nuevo se aplica.');
        $this->assertCount(1, $this->reversals());
    }

    // ═══════════════ Importes cero o negativos ═══════════════

    /** @dataProvider nonPositiveAmounts */
    public function test_non_positive_amounts_are_invalid_provider_events(string $type, int $amount): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $event = $type === 'dispute'
            ? $this->disputeAmountEvent('dp_zero', $amount, 'evt_zero')
            : $this->refundCreatedEvent('re_zero', $amount, 'evt_zero');

        $this->postJson('/api/webhooks/stripe', $event->toArray())->assertOk();

        $this->assertSame(500, $this->balance($user), 'Cero efectos financieros.');
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals(), 'No se crea fila terminal.');
        $this->assertCount(0, $this->states(), 'No se abre ni se modifica el agregado.');
    }

    public static function nonPositiveAmounts(): array
    {
        return [
            'refund cero' => ['refund', 0],
            'dispute cero' => ['dispute', 0],
            'refund negativo' => ['refund', -100],
            'dispute negativo' => ['dispute', -100],
        ];
    }

    public function test_zero_amount_does_not_consume_the_object_id(): void
    {
        // Tras el evento inválido, el MISMO refund.id con importe válido se aplica.
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_x', 0, 'evt_zero')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_x', 300, 'evt_real')->toArray())->assertOk();

        $this->assertSame(300, $this->state()->total_applied_cents);
        $this->assertSame(470, $this->balance($user));
        $this->assertCount(1, $this->reversals());
    }

    public function test_non_positive_amount_does_not_touch_an_existing_state(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_ok', 300, 'evt_ok')->toArray())->assertOk();
        $before = $this->state()->only(['total_applied_cents', 'refund_objects_cents', 'applied_coins']);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_zero', 0, 'evt_zero')->toArray())->assertOk();

        $this->assertSame($before, $this->state()->only(['total_applied_cents', 'refund_objects_cents', 'applied_coins']));
        $this->assertCount(1, $this->reversals());
    }

    // ═══════════════ Estados e historia del commit anterior ═══════════════

    /** Estado agregado tal y como lo creaba el commit previo: sin compra ni huella. */
    private function legacyState(array $overrides = []): StripeChargeReversalState
    {
        return StripeChargeReversalState::create(array_merge([
            'stripe_charge_id' => 'ch_qa_refund',
            'original_amount_cents' => 1000,
            'status' => 'open',
        ], $overrides));
    }

    public function test_empty_legacy_state_is_bound_to_the_purchase(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $legacy = $this->legacyState();
        $this->assertNull($legacy->association_fingerprint);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_a')->toArray())->assertOk();

        $state = $this->state();
        $this->assertSame($legacy->id, $state->id, 'Se reutiliza la fila legacy, no se crea otra.');
        $this->assertSame(StripeCoinPurchase::firstOrFail()->id, $state->stripe_coin_purchase_id);
        $this->assertNotNull($state->association_fingerprint);
        $this->assertSame(300, $state->total_applied_cents);
        $this->assertSame(470, $this->balance($user));
    }

    /** @dataProvider legacyStatesWithMovements */
    public function test_legacy_state_with_movements_requires_reconciliation(array $overrides): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $this->legacyState($overrides);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_a')->toArray())
            ->assertStatus(500);

        $this->assertSame(500, $this->balance($user), 'Cero efecto nuevo.');
        $this->assertSame(0, RevenueEvent::count());
        $this->assertCount(0, $this->reversals());
        $this->assertNull($this->state()->association_fingerprint, 'No se enlaza automáticamente.');
    }

    public static function legacyStatesWithMovements(): array
    {
        return [
            'con total aplicado' => [['total_applied_cents' => 300, 'refund_applied_cents' => 300]],
            'con monedas aplicadas' => [['applied_coins' => 30]],
            'con disputa aplicada' => [['dispute_applied_cents' => 200]],
        ];
    }

    /**
     * Historia financiera SIN agregado: no se empieza de cero, porque un agregado nuevo
     * permitiría revertir otra vez el 100 % del mismo cargo.
     *
     * @dataProvider legacyFinancialTraces
     */
    public function test_previous_financial_history_without_state_is_fail_closed(string $trace): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);

        match ($trace) {
            'reversal' => StripePaymentReversal::create([
                'kind' => 'refund', 'stripe_object_id' => 're_legacy', 'stripe_charge_id' => 'ch_qa_refund',
                'user_id' => $user->id, 'applied_amount_cents' => 300, 'applied_coins' => 30, 'status' => 'applied',
            ]),
            'revenue_event' => RevenueEvent::create([
                'category' => 'other', 'gross_usd' => -3.00, 'platform_usd' => -3.00, 'user_id' => $user->id,
                'stripe_event_id' => 'evt_legacy', 'stripe_object_id' => 're_legacy',
                'meta' => ['type' => 'refund', 'charge_id' => 'ch_qa_refund'],
            ]),
            'coin_transaction' => CoinTransaction::create([
                'user_id' => $user->id, 'currency' => 'premium', 'amount' => -30, 'balance_after' => 470,
                'type' => 'refund', 'idempotency_key' => 'refund:re_legacy',
                'meta' => ['type' => 'refund', 'object' => 're_legacy', 'charge' => 'ch_qa_refund'],
            ]),
        };

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_new', 1000, 'evt_new')->toArray())
            ->assertStatus(500);

        $this->assertSame(500, $this->balance($user), 'No se revierte otra vez.');
        $this->assertCount(0, $this->states(), 'No se crea un agregado vacío como si fuera nuevo.');
        $this->assertSame(0, StripePaymentReversal::where('stripe_object_id', 're_new')->count());
    }

    public static function legacyFinancialTraces(): array
    {
        return [
            'StripePaymentReversal previa' => ['reversal'],
            'RevenueEvent previo' => ['revenue_event'],
            'CoinTransaction previa' => ['coin_transaction'],
        ];
    }

    /**
     * Clawback histórico de Creator Coins sin agregado: también cuenta como historia.
     * Se reconoce por `meta.charge` (filas nuevas) y por la clave durable
     * `clawback:{kind}:charge_total:{charge}@…:{creatorId}` (filas legacy).
     *
     * @dataProvider legacyClawbackTraces
     */
    public function test_previous_creator_clawback_without_state_is_fail_closed(array $attributes): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $creator = User::factory()->create();

        CreatorCoinTransaction::create(array_merge([
            'creator_id' => $creator->id,
            'amount' => -30,
            'status' => 'reversed',
            'source' => 'clawback',
        ], $attributes));

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_new', 1000, 'evt_new')->toArray())
            ->assertStatus(500);

        $this->assertSame(500, $this->balance($user), 'No se revierte otra vez.');
        $this->assertCount(0, $this->states(), 'No se abre el agregado desde cero.');
        $this->assertSame(0, StripePaymentReversal::where('stripe_object_id', 're_new')->count());
    }

    public static function legacyClawbackTraces(): array
    {
        return [
            'con meta.charge' => [[
                'idempotency_key' => 'clawback:refund:re_legacy:9',
                'meta' => ['reason' => 'buyer_refund', 'charge' => 'ch_qa_refund'],
            ]],
            'solo con clave durable legacy' => [[
                'idempotency_key' => 'clawback:refund:charge_total:ch_qa_refund@300:9',
                'meta' => ['reason' => 'buyer_refund'],
            ]],
        ];
    }

    /**
     * ORDEN DE LOCKS DEL CREATOR LEDGER — inversión AB-BA corregida.
     *
     * `releaseMatured()` (job diario) bloqueaba primero `creator_wallets` y después
     * tocaba `creator_coin_transactions`; `clawbackBuyerUnlockEarnings()` (refund) lo
     * hacía al revés. Ahora ambos siguen el mismo orden:
     * (1) creator_coin_transactions por id ascendente → (2) creator_wallets.
     *
     * Comprobación ESTRUCTURAL y secuencial de la secuencia de tablas. NO demuestra
     * ausencia de deadlocks en PostgreSQL: SQLite no emite FOR UPDATE ni reproduce
     * carreras.
     */
    private function ledgerTableOrderDuring(callable $fn): array
    {
        $order = [];
        $baseLevel = DB::transactionLevel();

        DB::listen(function ($query) use (&$order, $baseLevel): void {
            if (DB::transactionLevel() <= $baseLevel) {
                return;
            }
            foreach (['creator_coin_transactions', 'creator_wallets'] as $table) {
                if (str_contains($query->sql, "select * from \"{$table}\"") && ! in_array($table, $order, true)) {
                    $order[] = $table;
                }
            }
        });

        $fn();

        return $order;
    }

    public function test_release_matured_locks_transactions_before_wallets(): void
    {
        $creator = User::factory()->create();
        $buyer = User::factory()->create();
        $earning = $this->unlockEarning($creator->id, $buyer->id, 40);
        $earning->forceFill(['available_at' => $this->now->copy()->subDay()])->save();

        $order = $this->ledgerTableOrderDuring(function () {
            app(CreatorLedgerService::class)->releaseMatured();
        });

        $this->assertSame(['creator_coin_transactions', 'creator_wallets'], $order);
    }

    public function test_clawback_uses_the_same_ledger_lock_order(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $creator = User::factory()->create();
        $this->unlockEarning($creator->id, $user->id, 100);

        $order = $this->ledgerTableOrderDuring(function () {
            $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_lock', 500, 'evt_lock')->toArray())
                ->assertOk();
        });

        $this->assertSame(['creator_coin_transactions', 'creator_wallets'], $order, 'Mismo orden que releaseMatured.');
    }

    public function test_creator_clawback_is_cumulative_across_refund_and_dispute(): void
    {
        [$user, $package] = $this->buyerWithHundredCoinPackage();
        $this->stripeReturnsCharge($user, $package, 1000);
        $creator = User::factory()->create();
        $this->unlockEarning($creator->id, $user->id, 100);

        $this->postJson('/api/webhooks/stripe', $this->refundCreatedEvent('re_A', 300, 'evt_r')->toArray())->assertOk();
        $this->postJson('/api/webhooks/stripe', $this->disputeAmountEvent('dp_A', 200, 'evt_d')->toArray())->assertOk();

        $clawed = CreatorCoinTransaction::where('source', 'clawback')->sum('amount');
        $this->assertSame(-50, (int) $clawed, '30 % y luego 20 % = 50, no 30 + 50.');
        $this->assertSame(50, (int) CreatorWallet::firstWhere('user_id', $creator->id)->pending_coins);
    }
}

/** Doble del HttpClient del SDK, exclusivo de este archivo (nombre único). */
final class RefundDisputeStubHttpClient implements ClientInterface
{
    /** @var list<string> */
    public array $calls = [];

    /** Cuerpo devuelto en cada retrieve (por defecto, un charge mínimo). */
    public function __construct(private readonly array $body = [
        'id' => 'ch_stub',
        'object' => 'charge',
        'amount' => 199,
        'metadata' => [],
    ]) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $this->calls[] = (string) $absUrl;

        return [json_encode($this->body, JSON_THROW_ON_ERROR), 200, []];
    }
}

/** Doble que simula un fallo del proveedor al recuperar objetos (timeout, 404…). */
final class FailingRefundDisputeHttpClient implements ClientInterface
{
    public function __construct(private readonly \Throwable $failure) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        throw $this->failure;
    }
}
