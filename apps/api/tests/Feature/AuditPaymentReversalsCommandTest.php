<?php

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinTransaction;
use App\Models\CreatorCoinTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeChargeReversalState;
use App\Models\StripeCoinPurchase;
use App\Models\StripePaymentReversal;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `billing:audit-payment-reversals` — reconciliación READ-ONLY.
 *
 * Un `stripe_payment_reversals` vacío NO demuestra que no haya historia: las
 * reversiones anteriores a estas tablas solo dejaron RevenueEvent y CoinTransaction.
 * El comando debe encontrarlas TODAS y no escribir jamás.
 */
class AuditPaymentReversalsCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private CoinPackage $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->package = CoinPackage::create([
            'name' => 'Pack auditoría',
            'coins' => 100,
            'bonus_coins' => 0,
            'price_usd' => 10.00,
            'is_active' => true,
            'sort' => 1,
        ]);
    }

    private function purchase(array $overrides = []): StripeCoinPurchase
    {
        // Una compra `confirmed`/`pending_charge` coherente lleva `fulfilled_at`: sin
        // él, la auditoría lo reporta (y con razón).
        $status = $overrides['status'] ?? StripeCoinPurchase::STATUS_CONFIRMED;
        if (! array_key_exists('fulfilled_at', $overrides)
            && in_array($status, StripeCoinPurchase::FULFILLED_STATUSES, true)) {
            $overrides['fulfilled_at'] = now();
        }

        return StripeCoinPurchase::create(array_merge([
            'stripe_charge_id' => 'ch_audit',
            'stripe_payment_intent_id' => 'pi_audit',
            'stripe_checkout_session_id' => 'cs_audit',
            'user_id' => $this->user->id,
            'coin_package_id' => $this->package->id,
            'original_amount_cents' => 1000,
            'currency' => 'usd',
            'base_coins' => 100,
            'bonus_coins' => 0,
            'total_coins' => 100,
            'status' => StripeCoinPurchase::STATUS_CONFIRMED,
        ], $overrides));
    }

    private function reversal(array $overrides = []): StripePaymentReversal
    {
        return StripePaymentReversal::create(array_merge([
            'kind' => 'refund',
            'stripe_object_id' => 're_'.uniqid(),
            'stripe_charge_id' => 'ch_audit',
            'user_id' => $this->user->id,
            'coin_package_id' => $this->package->id,
            'stripe_event_id' => 'evt_'.uniqid(),
            'provider_amount_cents' => 300,
            'original_amount_cents' => 1000,
            'applied_amount_cents' => 300,
            'applied_fraction' => 0.3,
            'applied_coins' => 30,
            'status' => 'partially_applied',
        ], $overrides));
    }

    private function state(array $overrides = []): StripeChargeReversalState
    {
        $purchase = $overrides['__purchase'] ?? null;
        unset($overrides['__purchase']);

        return StripeChargeReversalState::create(array_merge([
            'stripe_charge_id' => 'ch_audit',
            'stripe_coin_purchase_id' => $purchase?->id,
            'association_fingerprint' => $purchase?->associationFingerprint(),
            'user_id' => $this->user->id,
            'coin_package_id' => $this->package->id,
            'original_amount_cents' => 1000,
            'refund_objects_cents' => 300,
            'refund_applied_cents' => 300,
            'total_applied_cents' => 300,
            'applied_coins' => 30,
            'status' => 'partially_reversed',
        ], $overrides));
    }

    /** Sentencias de escritura ejecutadas mientras corre el callable. */
    private function writesDuring(callable $fn): array
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|truncate|alter|drop)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $fn();

        return $writes;
    }

    public function test_reports_no_findings_when_there_is_no_history(): void
    {
        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('Sin discrepancias')
            ->assertExitCode(0);
    }

    public function test_coherent_charge_passes_without_findings(): void
    {
        $purchase = $this->purchase();
        $this->reversal();
        $this->state(['__purchase' => $purchase]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('Sin discrepancias')
            ->assertExitCode(0);
    }

    public function test_reversal_without_aggregate_state_is_reported(): void
    {
        $this->purchase();
        $this->reversal();

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('reversales_sin_agregado')
            ->assertExitCode(1);
    }

    public function test_reversal_without_local_purchase_is_reported(): void
    {
        $this->reversal();

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('reversales_sin_compra')
            ->assertExitCode(1);
    }

    /**
     * HISTORIA LEGACY: el comando debe verla aunque no exista NINGUNA fila en
     * `stripe_payment_reversals`. Es el escenario que antes pasaba por "sin historia".
     *
     * @dataProvider legacyTraces
     */
    public function test_legacy_history_without_reversal_rows_is_reported(string $trace, string $expected): void
    {
        match ($trace) {
            'revenue_event' => RevenueEvent::create([
                'category' => 'other',
                'gross_usd' => -3.00,
                'platform_usd' => -3.00,
                'user_id' => $this->user->id,
                'stripe_event_id' => 'evt_legacy',
                'stripe_object_id' => 're_legacy',
                'meta' => ['type' => 'refund', 'charge_id' => 'ch_audit'],
            ]),
            'coin_transaction' => CoinTransaction::create([
                'user_id' => $this->user->id,
                'currency' => 'premium',
                'amount' => -30,
                'balance_after' => 70,
                'type' => 'refund',
                'idempotency_key' => 'refund:re_legacy',
                'meta' => ['type' => 'refund', 'object' => 're_legacy', 'charge' => 'ch_audit'],
            ]),
            'creator_clawback' => CreatorCoinTransaction::create([
                'creator_id' => User::factory()->create()->id,
                'amount' => -30,
                'status' => 'reversed',
                'source' => 'clawback',
                'idempotency_key' => 'clawback:refund:re_legacy:9',
                'meta' => ['charge' => 'ch_audit', 'reason' => 'buyer_refund'],
            ]),
        };

        $this->assertSame(0, StripePaymentReversal::count(), 'Sin filas nuevas: solo rastro legacy.');

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain($expected)
            ->assertExitCode(1);
    }

    public static function legacyTraces(): array
    {
        return [
            'RevenueEvent de refund' => ['revenue_event', 'historial_legacy_sin_agregado'],
            'CoinTransaction de refund' => ['coin_transaction', 'historial_legacy_sin_agregado'],
            'clawback de creador' => ['creator_clawback', 'historial_legacy_sin_agregado'],
        ];
    }

    /**
     * Un rastro financiero histórico SIN charge id no puede descartarse: descartarlo
     * producía un resultado "limpio" falso.
     *
     * @dataProvider legacyTracesWithoutCharge
     */
    public function test_legacy_history_without_charge_id_is_still_reported(string $trace): void
    {
        match ($trace) {
            'revenue_event' => RevenueEvent::create([
                'category' => 'other',
                'gross_usd' => -3.00,
                'platform_usd' => -3.00,
                'user_id' => $this->user->id,
                'stripe_event_id' => 'evt_sin_charge',
                'stripe_object_id' => 're_sin_charge',
                'meta' => ['type' => 'refund'], // sin charge_id
            ]),
            'coin_transaction' => CoinTransaction::create([
                'user_id' => $this->user->id,
                'currency' => 'premium',
                'amount' => -30,
                'balance_after' => 70,
                'type' => 'refund',
                'idempotency_key' => 'refund:re_sin_charge',
                'meta' => ['type' => 'refund', 'object' => 're_sin_charge'], // sin charge
            ]),
            'creator_clawback' => CreatorCoinTransaction::create([
                'creator_id' => User::factory()->create()->id,
                'amount' => -30,
                'status' => 'reversed',
                'source' => 'clawback',
                'idempotency_key' => 'clawback:refund:re_sin_charge:9',
                'meta' => ['reason' => 'buyer_refund'], // sin charge
            ]),
        };

        $this->assertSame(0, StripePaymentReversal::count());

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('(sin charge id)')
            ->assertExitCode(1);
    }

    public static function legacyTracesWithoutCharge(): array
    {
        return [
            'RevenueEvent sin charge_id' => ['revenue_event'],
            'CoinTransaction sin charge' => ['coin_transaction'],
            'clawback sin charge' => ['creator_clawback'],
        ];
    }

    public function test_over_reversal_beyond_the_charge_is_reported(): void
    {
        $purchase = $this->purchase();
        $this->reversal(['applied_amount_cents' => 700, 'applied_coins' => 70]);
        $this->reversal(['kind' => 'dispute', 'applied_amount_cents' => 700, 'applied_coins' => 70]);
        $this->state(['__purchase' => $purchase, 'total_applied_cents' => 1000, 'applied_coins' => 100, 'refund_applied_cents' => 1000]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('reversion_por_encima_del_cargo')
            ->assertExitCode(1);
    }

    public function test_aggregate_out_of_sync_with_rows_is_reported(): void
    {
        $purchase = $this->purchase();
        $this->reversal();
        $this->state(['__purchase' => $purchase, 'total_applied_cents' => 900, 'refund_applied_cents' => 900]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('agregado_descuadrado')
            ->assertExitCode(1);
    }

    public function test_total_not_equal_to_channel_sum_is_reported(): void
    {
        $purchase = $this->purchase();
        $this->reversal();
        $this->state(['__purchase' => $purchase, 'refund_applied_cents' => 100, 'dispute_applied_cents' => 100]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('total_no_es_suma_de_canales')
            ->assertExitCode(1);
    }

    public function test_state_without_association_is_reported(): void
    {
        // Estado creado por el commit anterior: sin compra ni huella.
        $this->purchase();
        $this->reversal();
        $this->state();

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('agregado_sin_asociacion')
            ->assertExitCode(1);
    }

    public function test_state_incompatible_with_the_local_purchase_is_reported(): void
    {
        $purchase = $this->purchase();
        $this->reversal();
        // La huella ya no corresponde: la asociación cambió.
        $this->state(['__purchase' => $purchase, 'association_fingerprint' => str_repeat('a', 64)]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('huella_incompatible_con_la_compra')
            ->assertExitCode(1);
    }

    public function test_multiple_users_or_packages_for_one_charge_are_reported(): void
    {
        $other = User::factory()->create();
        $this->purchase();
        $this->reversal();
        $this->reversal(['user_id' => $other->id, 'applied_amount_cents' => 0, 'applied_coins' => 0]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('charge_con_varios_usuarios')
            ->assertExitCode(1);
    }

    public function test_recent_pending_purchase_is_not_a_finding(): void
    {
        // Un pago asíncrono en curso NO es corrupción mientras dure la gracia.
        $this->purchase([
            'stripe_charge_id' => null,
            'status' => StripeCoinPurchase::STATUS_PENDING_CHARGE,
        ]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('Sin discrepancias')
            ->assertExitCode(0);
    }

    /**
     * Una compra a la espera del pago (sesión creada, aún sin cobrar) NO es un
     * hallazgo: es el estado normal entre abrir el checkout y confirmar el pago.
     *
     * @dataProvider waitingPurchaseStates
     */
    public function test_purchase_waiting_without_charge_is_not_a_finding(string $status): void
    {
        $purchase = $this->purchase(['stripe_charge_id' => null, 'status' => $status]);
        // Incluso muy antigua: `pending_payment` y `failed` son estados terminales o
        // de espera legítimos; la gracia solo aplica a `pending_charge`.
        $purchase->forceFill(['created_at' => now()->subMonth()])->save();

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('Sin discrepancias')
            ->assertExitCode(0);
    }

    public static function waitingPurchaseStates(): array
    {
        return [
            'pending_payment' => [StripeCoinPurchase::STATUS_PENDING_PAYMENT],
            'failed' => [StripeCoinPurchase::STATUS_FAILED],
        ];
    }

    public function test_expired_pending_purchase_is_reported(): void
    {
        $purchase = $this->purchase([
            'stripe_charge_id' => null,
            'status' => StripeCoinPurchase::STATUS_PENDING_CHARGE,
        ]);
        $purchase->forceFill(['created_at' => now()->subHours(48)])->save();

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('compra_pending_charge_vencida')
            ->assertExitCode(1);
    }

    public function test_unlinkable_pending_purchase_is_reported_immediately(): void
    {
        // Sin session ni payment intent no hay forma de enlazarla jamás.
        $this->purchase([
            'stripe_charge_id' => null,
            'stripe_payment_intent_id' => null,
            'stripe_checkout_session_id' => null,
            'status' => StripeCoinPurchase::STATUS_PENDING_CHARGE,
        ]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('compra_pending_charge_vencida')
            ->assertExitCode(1);
    }

    public function test_contradictory_pending_status_is_reported(): void
    {
        // Sin charge pero marcada como confirmada: contradictorio.
        $this->purchase([
            'stripe_charge_id' => null,
            'status' => StripeCoinPurchase::STATUS_CONFIRMED,
        ]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('compra_pending_charge_vencida')
            ->assertExitCode(1);
    }

    public function test_purchase_with_broken_coin_snapshot_is_reported(): void
    {
        // total_coins != base + bonus. En PostgreSQL lo impide un CHECK; en SQLite
        // (motor de los tests) lo detecta la auditoría.
        $this->purchase(['base_coins' => 100, 'bonus_coins' => 20, 'total_coins' => 100]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('compra_total_no_es_suma')
            ->assertExitCode(1);
    }

    public function test_unexpected_coin_rounding_is_reported(): void
    {
        // 300 de 1000 sobre 100 monedas = 30; el agregado dice 44.
        $purchase = $this->purchase();
        $this->reversal(['applied_coins' => 44]);
        $this->state(['__purchase' => $purchase, 'applied_coins' => 44]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('redondeo_de_monedas_inesperado')
            ->assertExitCode(1);
    }

    public function test_charge_option_limits_the_scope(): void
    {
        $purchase = $this->purchase();
        $this->reversal();
        $this->state(['__purchase' => $purchase]);
        $this->reversal(['stripe_charge_id' => 'ch_otro']); // sin agregado ni compra

        $this->artisan('billing:audit-payment-reversals', ['--charge' => 'ch_audit'])
            ->expectsOutputToContain('Sin discrepancias')
            ->assertExitCode(0);
    }

    // ═══════════════ Falsos resultados corregidos ═══════════════

    public function test_payment_failed_without_charge_is_not_a_finding(): void
    {
        // Un intento fallido es un estado de espera legítimo, no una contradicción.
        $this->purchase([
            'stripe_charge_id' => null,
            'status' => StripeCoinPurchase::STATUS_PAYMENT_FAILED,
            'failed_at' => now(),
            'failure_code' => 'card_declined',
        ]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('Sin discrepancias')
            ->assertExitCode(0);
    }

    public function test_confirmed_with_charge_but_without_fulfilled_at_is_reported(): void
    {
        $this->purchase(['fulfilled_at' => null]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('confirmed_sin_fulfilled_at')
            ->assertExitCode(1);
    }

    public function test_failed_with_fulfilled_at_is_reported(): void
    {
        $purchase = $this->purchase([
            'stripe_charge_id' => null,
            'status' => StripeCoinPurchase::STATUS_PENDING_PAYMENT,
        ]);
        // Estado imposible: fallida pero con cumplimiento registrado.
        DB::table('stripe_coin_purchases')->where('id', $purchase->id)->update([
            'status' => StripeCoinPurchase::STATUS_FAILED,
            'fulfilled_at' => now(),
        ]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('failed_con_fulfilled_at')
            ->assertExitCode(1);
    }

    public function test_historical_pending_charge_without_fulfilled_at_is_reported(): void
    {
        $this->purchase([
            'stripe_charge_id' => null,
            'status' => StripeCoinPurchase::STATUS_PENDING_CHARGE,
            'fulfilled_at' => null,
        ]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('pending_charge_sin_fulfilled_at')
            ->assertExitCode(1);
    }

    public function test_backfill_conflict_is_reported(): void
    {
        $purchase = $this->purchase();
        // `fulfilment_backfill` NO es fillable: solo lo escribe el backfill por Query
        // Builder, así que la prueba lo marca por la misma vía.
        DB::table('stripe_coin_purchases')->where('id', $purchase->id)
            ->update(['fulfilment_backfill' => StripeCoinPurchase::BACKFILL_CONFLICT]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('backfill_evidencia_conflictiva')
            ->assertExitCode(1);
    }

    public function test_a_conflict_marker_with_fulfilled_at_is_reported_as_incompatible(): void
    {
        $purchase = $this->purchase(); // el helper fija `fulfilled_at`
        DB::table('stripe_coin_purchases')->where('id', $purchase->id)
            ->update(['fulfilment_backfill' => StripeCoinPurchase::BACKFILL_CONFLICT]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('backfill_marcador_incompatible')
            ->assertExitCode(1);
    }

    public function test_a_ledger_confirmed_marker_without_evidence_is_reported(): void
    {
        // Marcada como acreditada pero SIN CoinTransaction ni RevenueEvent: la
        // auditoría recalcula la misma evidencia que exigió la migración y no la halla.
        $purchase = $this->purchase();
        DB::table('stripe_coin_purchases')->where('id', $purchase->id)
            ->update(['fulfilment_backfill' => StripeCoinPurchase::BACKFILL_LEDGER]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('backfill_evidencia_faltante')
            ->assertExitCode(1);
    }

    public function test_a_ledger_confirmed_marker_without_fulfilled_at_is_reported(): void
    {
        $purchase = $this->purchase(['fulfilled_at' => null]);
        DB::table('stripe_coin_purchases')->where('id', $purchase->id)
            ->update(['fulfilment_backfill' => StripeCoinPurchase::BACKFILL_LEDGER]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('backfill_fulfilled_at_ausente')
            ->assertExitCode(1);
    }

    public function test_a_fulfilled_status_without_marker_or_fulfilled_at_is_reported(): void
    {
        // Redelivery peligrosa: la próxima entrega la reclamaría y duplicaría la
        // contabilidad, porque no lleva marcador del backfill ni fecha de cumplimiento.
        $this->purchase(['status' => StripeCoinPurchase::STATUS_CONFIRMED, 'fulfilled_at' => null]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('backfill_conflict_no_reportado')
            ->assertExitCode(1);
    }

    /**
     * Un marcador que no sea EXACTAMENTE null, `ledger_confirmed` o `evidence_conflict`
     * es un estado que el sistema no sabe interpretar: nunca puede acabar en «Sin
     * discrepancias». Solo se imprime el id técnico y el valor, sin PII.
     *
     * @dataProvider unknownBackfillMarkers
     */
    public function test_an_unknown_backfill_marker_is_reported(string $marker): void
    {
        $purchase = $this->purchase();
        DB::table('stripe_coin_purchases')->where('id', $purchase->id)
            ->update(['fulfilment_backfill' => $marker]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('backfill_marcador_desconocido')
            ->assertExitCode(1);
    }

    public static function unknownBackfillMarkers(): array
    {
        return [
            'string desconocido' => ['algo_inventado'],
            'string vacío' => [''],
            'mayúsculas' => ['LEDGER_CONFIRMED'],
            'con espacios' => [' ledger_confirmed '],
            'conflicto en mayúsculas' => ['Evidence_Conflict'],
        ];
    }

    /** @dataProvider unknownMarkerFulfilmentStates */
    public function test_an_unknown_marker_is_reported_regardless_of_fulfilled_at(?bool $fulfilled): void
    {
        $purchase = $this->purchase($fulfilled ? [] : ['fulfilled_at' => null]);
        DB::table('stripe_coin_purchases')->where('id', $purchase->id)
            ->update(['fulfilment_backfill' => 'marcador_raro']);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('backfill_marcador_desconocido')
            ->assertExitCode(1);
    }

    public static function unknownMarkerFulfilmentStates(): array
    {
        return [
            'con fulfilled_at' => [true],
            'sin fulfilled_at' => [false],
        ];
    }

    /** @dataProvider knownBackfillMarkers */
    public function test_known_backfill_markers_are_not_reported_as_unknown(?string $marker): void
    {
        $purchase = $this->purchase();
        if ($marker !== null) {
            DB::table('stripe_coin_purchases')->where('id', $purchase->id)
                ->update(['fulfilment_backfill' => $marker]);
        }

        $this->artisan('billing:audit-payment-reversals')
            ->doesntExpectOutputToContain('backfill_marcador_desconocido')
            ->run();
    }

    public static function knownBackfillMarkers(): array
    {
        return [
            'null' => [null],
            'ledger_confirmed' => [StripeCoinPurchase::BACKFILL_LEDGER],
            'evidence_conflict' => [StripeCoinPurchase::BACKFILL_CONFLICT],
        ];
    }

    public function test_a_reversal_without_charge_id_does_not_disappear(): void
    {
        // Antes se agrupaba por `stripe_charge_id` y las filas nulas se filtraban:
        // desaparecían del informe.
        $this->reversal(['stripe_charge_id' => null]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('reversal_sin_charge_id')
            ->assertExitCode(1);
    }

    public function test_a_valid_subscription_reversal_does_not_require_a_coin_purchase(): void
    {
        // Una suscripción no entrega monedas: exigirle StripeCoinPurchase era un
        // falso positivo. Se reconoce por no llevar paquete ni monedas aplicadas.
        $this->reversal([
            'stripe_charge_id' => 'ch_sub',
            'coin_package_id' => null,
            'applied_coins' => 0,
        ]);
        StripeChargeReversalState::create([
            'stripe_charge_id' => 'ch_sub',
            'user_id' => $this->user->id,
            'original_amount_cents' => 1000,
            'refund_objects_cents' => 300,
            'refund_applied_cents' => 300,
            'total_applied_cents' => 300,
            'applied_coins' => 0,
            'association_fingerprint' => str_repeat('b', 64),
        ]);

        $this->artisan('billing:audit-payment-reversals')
            ->doesntExpectOutputToContain('reversales_sin_compra')
            ->expectsOutputToContain('Sin discrepancias')
            ->assertExitCode(0);
    }

    public function test_command_never_writes(): void
    {
        Wallet::create(['user_id' => $this->user->id, 'premium_balance' => 100, 'reward_balance' => 0]);
        $this->purchase();
        $this->reversal();
        $this->reversal(['stripe_charge_id' => 'ch_sin_estado']);
        RevenueEvent::create([
            'category' => 'other',
            'user_id' => $this->user->id,
            'stripe_event_id' => 'evt_legacy',
            'meta' => ['type' => 'refund', 'charge_id' => 'ch_legacy'],
        ]);

        $writes = $this->writesDuring(function () {
            $this->artisan('billing:audit-payment-reversals')->assertExitCode(1);
        });

        $this->assertSame([], $writes, 'La auditoría es estrictamente de solo lectura.');
    }
}
