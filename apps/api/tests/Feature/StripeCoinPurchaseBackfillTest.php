<?php

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeCoinPurchase;
use App\Models\User;
use App\Models\Wallet;
use App\Support\CoinPurchaseLedgerEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Backfill determinista de `fulfilled_at` para compras anteriores a esa columna.
 *
 * Sin backfill, toda fila histórica queda con `fulfilled_at NULL` y una reentrega de
 * `checkout.session.completed` crearía un SEGUNDO RevenueEvent positivo sobre una
 * compra ya acreditada. La evidencia durable es el par CoinTransaction
 * (`idempotency_key = stripe:{session}`) + RevenueEvent (`stripe_object_id = session`).
 *
 * Ninguna prueba de este archivo demuestra concurrencia de PostgreSQL.
 */
class StripeCoinPurchaseBackfillTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::create(2026, 8, 4, 12, 0, 0, 'UTC');
        Carbon::setTestNow($this->now);
        Config::set('services.stripe.secret', 'sk_test_backfill');
        Config::set('services.stripe.webhook_secret', null);

        // Sin doble del HttpClient, recuperar el PaymentIntent lanzaría una excepción de
        // autenticación que —correctamente— YA NO se traga como «charge pendiente».
        ApiRequestor::setHttpClient(new BackfillIntentStubHttpClient);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function buyer(): array
    {
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'premium_balance' => 120, 'reward_balance' => 0]);
        $package = CoinPackage::create([
            'name' => 'Pack histórico', 'coins' => 100, 'bonus_coins' => 20,
            'price_usd' => 1.99, 'is_active' => true, 'sort' => 1,
        ]);

        return [$user, $package];
    }

    /** Compra tal y como la dejaba el código anterior: sin `fulfilled_at`. */
    private function legacyPurchase(User $user, CoinPackage $package, string $status, string $session = 'cs_hist'): StripeCoinPurchase
    {
        return StripeCoinPurchase::create([
            'stripe_checkout_session_id' => $session,
            'stripe_payment_intent_id' => 'pi_'.$session,
            'stripe_charge_id' => $status === StripeCoinPurchase::STATUS_CONFIRMED ? 'ch_'.$session : null,
            'user_id' => $user->id,
            'coin_package_id' => $package->id,
            'original_coin_package_id' => $package->id,
            'original_amount_cents' => 199,
            'currency' => 'usd',
            'base_coins' => 100, 'bonus_coins' => 20, 'total_coins' => 120,
            'status' => $status,
        ]);
    }

    /** Huella de acreditación que dejaba el flujo antiguo. */
    private function ledgerFor(User $user, string $session, bool $revenue = true, bool $coinTx = true): void
    {
        if ($revenue) {
            RevenueEvent::create([
                'category' => 'coin_purchase',
                'gross_usd' => 1.99, 'platform_usd' => 1.99,
                'user_id' => $user->id,
                'stripe_event_id' => 'evt_hist_'.$session,
                'stripe_object_id' => $session,
            ]);
        }
        if ($coinTx) {
            CoinTransaction::create([
                'user_id' => $user->id,
                'currency' => 'premium',
                'amount' => 120,
                'balance_after' => 120,
                'type' => 'purchase',
                'idempotency_key' => "stripe:{$session}",
                'created_at' => $this->now->copy()->subDays(3),
                'updated_at' => $this->now->copy()->subDays(3),
            ]);
        }
    }

    /** Ejecuta el backfill sobre los datos ya sembrados. */
    private function runBackfill(): void
    {
        $migration = require database_path('migrations/2026_08_03_140000_backfill_coin_purchase_fulfilment.php');
        $migration->up();
    }

    public function test_historical_row_with_matching_ledger_is_marked_fulfilled(): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);
        $this->ledgerFor($user, 'cs_hist');

        $this->runBackfill();

        $purchase = $purchase->fresh();
        $this->assertNotNull($purchase->fulfilled_at, 'Se marca como cumplida.');
        $this->assertSame(
            $this->now->copy()->subDays(3)->toDateTimeString(),
            $purchase->fulfilled_at->toDateTimeString(),
            'La fecha sale de la evidencia real, no se inventa.',
        );
        $this->assertSame(StripeCoinPurchase::BACKFILL_LEDGER, $purchase->fulfilment_backfill);
    }

    public function test_historical_pending_charge_already_credited_is_marked_fulfilled(): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_PENDING_CHARGE);
        $this->ledgerFor($user, 'cs_hist');

        $this->runBackfill();

        $purchase = $purchase->fresh();
        $this->assertNotNull($purchase->fulfilled_at);
        $this->assertSame(StripeCoinPurchase::BACKFILL_LEDGER, $purchase->fulfilment_backfill);
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_CHARGE, $purchase->status, 'El estado no se toca.');
    }

    /** @dataProvider incompleteLedgers */
    public function test_historical_row_without_conclusive_ledger_is_flagged(bool $revenue, bool $coinTx): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);
        if ($revenue || $coinTx) {
            $this->ledgerFor($user, 'cs_hist', $revenue, $coinTx);
        }

        $this->runBackfill();

        $purchase = $purchase->fresh();
        $this->assertNull($purchase->fulfilled_at, 'No se inventa una fecha de cumplimiento.');
        $this->assertSame(StripeCoinPurchase::BACKFILL_CONFLICT, $purchase->fulfilment_backfill);
    }

    public static function incompleteLedgers(): array
    {
        return [
            'sin ledger alguno' => [false, false],
            'solo RevenueEvent (contradictorio)' => [true, false],
            'solo CoinTransaction (contradictorio)' => [false, true],
        ];
    }

    /** @dataProvider untouchedStatuses */
    public function test_rows_that_were_never_credited_are_left_untouched(string $status): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, $status);

        $this->runBackfill();

        $purchase = $purchase->fresh();
        $this->assertNull($purchase->fulfilled_at);
        $this->assertNull($purchase->fulfilment_backfill, 'Ni siquiera se marcan: nunca se acreditaron.');
        $this->assertSame($status, $purchase->status);
    }

    public static function untouchedStatuses(): array
    {
        return [
            'pending_payment' => [StripeCoinPurchase::STATUS_PENDING_PAYMENT],
            'payment_failed' => [StripeCoinPurchase::STATUS_PAYMENT_FAILED],
            'failed' => [StripeCoinPurchase::STATUS_FAILED],
        ];
    }

    /**
     * La evidencia debe coincidir SIN AMBIGÜEDAD. Coincidencia parcial, otro usuario,
     * otras monedas, otro importe, duplicados, tipo incorrecto o una clave de
     * idempotencia meramente parecida NO son evidencia: son `evidence_conflict`.
     *
     * @dataProvider ambiguousEvidence
     */
    public function test_ambiguous_evidence_is_never_accepted_as_credited(string $scenario): void
    {
        [$user, $package] = $this->buyer();
        $other = User::factory()->create();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);

        $revenue = fn (array $o = []) => RevenueEvent::create(array_merge([
            'category' => 'coin_purchase', 'gross_usd' => 1.99, 'platform_usd' => 1.99,
            'user_id' => $user->id, 'stripe_event_id' => 'evt_'.uniqid(), 'stripe_object_id' => 'cs_hist',
        ], $o));

        $coin = fn (array $o = []) => CoinTransaction::create(array_merge([
            'user_id' => $user->id, 'currency' => 'premium', 'amount' => 120, 'balance_after' => 120,
            'type' => 'purchase', 'idempotency_key' => 'stripe:cs_hist',
            'created_at' => $this->now->copy()->subDays(3), 'updated_at' => $this->now->copy()->subDays(3),
        ], $o));

        match ($scenario) {
            'coin_tx_de_otro_usuario' => [$revenue(), $coin(['user_id' => $other->id])],
            'revenue_de_otro_usuario' => [$revenue(['user_id' => $other->id]), $coin()],
            'monedas_distintas' => [$revenue(), $coin(['amount' => 999])],
            'importe_distinto' => [$revenue(['gross_usd' => 49.99]), $coin()],
            'moneda_de_monedero_distinta' => [$revenue(), $coin(['currency' => 'reward'])],
            'tipo_incorrecto' => [$revenue(), $coin(['type' => 'ad_reward'])],
            'revenue_duplicado' => [$revenue(), $revenue(), $coin()],
            'clave_parecida' => [$revenue(), $coin(['idempotency_key' => 'stripe:cs_hist_extra'])],
        };

        $this->runBackfill();

        $fresh = $purchase->fresh();
        $this->assertSame(StripeCoinPurchase::BACKFILL_CONFLICT, $fresh->fulfilment_backfill, $scenario);
        $this->assertNull($fresh->fulfilled_at, 'Nunca se inventa una fecha de cumplimiento.');
    }

    public static function ambiguousEvidence(): array
    {
        return [
            'CoinTransaction de otro usuario' => ['coin_tx_de_otro_usuario'],
            'RevenueEvent de otro usuario' => ['revenue_de_otro_usuario'],
            'monedas distintas' => ['monedas_distintas'],
            'importe financiero distinto' => ['importe_distinto'],
            'moneda de monedero distinta' => ['moneda_de_monedero_distinta'],
            'tipo de CoinTransaction incorrecto' => ['tipo_incorrecto'],
            'RevenueEvent duplicado' => ['revenue_duplicado'],
            'idempotency_key parecida pero no exacta' => ['clave_parecida'],
        ];
    }

    /**
     * FECHA AUTORITATIVA del ledger: sin una fecha presente, interpretable y válida en
     * la CoinTransacción, no hay `ledger_confirmed` — `fulfilled_at` quedaría
     * inventado. Nunca se usa `created_at` de la compra como respaldo, y una fecha
     * ilegible jamás aborta la migración entera: la fila queda en conflicto.
     *
     * @dataProvider invalidLedgerDates
     */
    public function test_an_invalid_ledger_date_is_evidence_conflict(mixed $createdAt): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);

        $tx = (object) [
            'user_id' => $user->id, 'currency' => 'premium', 'amount' => 120,
            'type' => 'purchase', 'idempotency_key' => 'stripe:cs_hist', 'created_at' => $createdAt,
        ];
        $revenue = (object) [
            'user_id' => $user->id, 'category' => 'coin_purchase',
            'gross_usd' => 1.99, 'stripe_object_id' => 'cs_hist',
        ];

        $verdict = CoinPurchaseLedgerEvidence::evaluate(
            (object) $purchase->fresh()->getAttributes(), [$tx], [$revenue],
        );

        $this->assertSame(CoinPurchaseLedgerEvidence::VERDICT_CONFLICT, $verdict['verdict']);
        $this->assertContains('coin_transaction_con_fecha_invalida', $verdict['reasons']);
        $this->assertNull($verdict['fulfilled_at'], 'Jamás se inventa una fecha.');
    }

    public static function invalidLedgerDates(): array
    {
        return [
            'null' => [null],
            'string vacío' => [''],
            'solo espacios' => ['   '],
            'fecha imposible 0000-00-00' => ['0000-00-00 00:00:00'],
            // Codex reprodujo esto: Carbon lo «reparaba» a 2026-03-02 en silencio.
            '30 de febrero' => ['2026-02-30 10:00:00'],
            'mes 13' => ['2026-13-01 10:00:00'],
            'día 00' => ['2026-08-00 10:00:00'],
            'hora 25' => ['2026-08-01 25:00:00'],
            'minutos 60' => ['2026-08-01 10:60:00'],
            'segundos 60' => ['2026-08-01 10:00:60'],
            'formato arbitrario' => ['no-es-una-fecha'],
            'año absurdo' => ['9999-99-99'],
            'año 1900 fuera de rango' => ['1900-08-01 09:30:00'],
            'año 2300 fuera de rango' => ['2300-08-01 09:30:00'],
            'tipo inesperado (array)' => [[]],
            'tipo inesperado (int)' => [12345],
            'tipo inesperado (objeto)' => [new \stdClass],
        ];
    }

    /**
     * El rango de años se aplica IGUAL a `DateTimeInterface` que a strings: antes ese
     * camino se saltaba la comprobación por completo.
     *
     * @dataProvider outOfRangeDateTimeObjects
     */
    public function test_a_datetime_out_of_range_is_evidence_conflict(string $iso): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);

        $verdict = CoinPurchaseLedgerEvidence::evaluate(
            (object) $purchase->fresh()->getAttributes(),
            [$this->ledgerCandidate($user, new \DateTimeImmutable($iso, new \DateTimeZone('UTC')))],
            [$this->revenueCandidate($user)],
        );

        $this->assertSame(CoinPurchaseLedgerEvidence::VERDICT_CONFLICT, $verdict['verdict']);
        $this->assertContains('coin_transaction_con_fecha_invalida', $verdict['reasons']);
        $this->assertNull($verdict['fulfilled_at']);
    }

    public static function outOfRangeDateTimeObjects(): array
    {
        return [
            'año 1900' => ['1900-08-01 09:30:00'],
            'año 2300' => ['2300-08-01 09:30:00'],
        ];
    }

    /**
     * ZONA HORARIA: el offset se APLICA, no se descarta. `09:30:00-06:00` son las
     * `15:30:00` UTC, y así se guarda.
     *
     * @dataProvider timezoneConversions
     */
    public function test_the_offset_is_converted_to_utc(mixed $createdAt, string $expected): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);

        $verdict = CoinPurchaseLedgerEvidence::evaluate(
            (object) $purchase->fresh()->getAttributes(),
            [$this->ledgerCandidate($user, $createdAt)],
            [$this->revenueCandidate($user)],
        );

        $this->assertSame(CoinPurchaseLedgerEvidence::VERDICT_LEDGER, $verdict['verdict']);
        $this->assertSame($expected, $verdict['fulfilled_at']);
    }

    public static function timezoneConversions(): array
    {
        return [
            'PostgreSQL sin offset (se asume UTC)' => ['2026-08-01 09:30:00', '2026-08-01 09:30:00'],
            'ISO-8601 con offset -06:00' => ['2026-08-01T09:30:00-06:00', '2026-08-01 15:30:00'],
            'ISO-8601 en Zulu' => ['2026-08-01T09:30:00Z', '2026-08-01 09:30:00'],
            'con fracción de segundo' => ['2026-08-01 09:30:00.123456', '2026-08-01 09:30:00'],
        ];
    }

    /** Candidata de CoinTransaction con la fecha indicada. */
    private function ledgerCandidate(User $user, mixed $createdAt): object
    {
        return (object) [
            'user_id' => $user->id, 'currency' => 'premium', 'amount' => 120,
            'type' => 'purchase', 'idempotency_key' => 'stripe:cs_hist', 'created_at' => $createdAt,
        ];
    }

    private function revenueCandidate(User $user): object
    {
        return (object) [
            'user_id' => $user->id, 'category' => 'coin_purchase',
            'gross_usd' => '1.99', 'stripe_object_id' => 'cs_hist',
        ];
    }

    public function test_a_valid_ledger_date_is_normalised_for_both_drivers(): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);

        $tx = (object) [
            'user_id' => $user->id, 'currency' => 'premium', 'amount' => 120,
            'type' => 'purchase', 'idempotency_key' => 'stripe:cs_hist',
            'created_at' => '2026-08-01T09:30:00+00:00', // ISO-8601 con zona
        ];
        $revenue = (object) [
            'user_id' => $user->id, 'category' => 'coin_purchase',
            'gross_usd' => 1.99, 'stripe_object_id' => 'cs_hist',
        ];

        $verdict = CoinPurchaseLedgerEvidence::evaluate(
            (object) $purchase->fresh()->getAttributes(), [$tx], [$revenue],
        );

        $this->assertSame(CoinPurchaseLedgerEvidence::VERDICT_LEDGER, $verdict['verdict']);
        // Normalizada a `Y-m-d H:i:s`, formato que aceptan PostgreSQL y SQLite.
        $this->assertSame('2026-08-01 09:30:00', $verdict['fulfilled_at']);
    }

    // ═══════════════ Conversión USD → centavos enteros ═══════════════

    /**
     * La comparación financiera es en CENTAVOS ENTEROS, dígito a dígito: se acabó la
     * tolerancia de medio centavo. Más de dos decimales es ambiguo y se rechaza, no se
     * redondea en silencio.
     *
     * @dataProvider usdConversions
     */
    public function test_usd_to_cents_is_exact(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, CoinPurchaseLedgerEvidence::usdToCents($value));
    }

    public static function usdConversions(): array
    {
        return [
            // Enteros y strings decimales normales.
            'entero 1' => [1, 100],
            'string "1"' => ['1', 100],
            'string "1.0"' => ['1.0', 100],
            'string "1.00"' => ['1.00', 100],
            'string "01.00" con cero a la izquierda' => ['01.00', 100],
            'float 1.01' => [1.01, 101],
            'string "1.01"' => ['1.01', 101],
            'importe exacto float' => [1.99, 199],
            'string decimal válido' => ['1.99', 199],
            'entero 2' => [2, 200],
            'un decimal' => ['1.9', 190],
            'cero' => [0, 0],
            'negativo' => ['-1.99', -199],
            // Precisión residual: Codex reprodujo que estos se colaban.
            'float 1.00000001' => [1.00000001, null],
            'float 1.99000001' => [1.99000001, null],
            'float 1.001' => [1.001, null],
            'medio centavo 1.005' => [1.005, null],
            'medio centavo 1.995' => [1.995, null],
            'string "1.001"' => ['1.001', null],
            'más de dos decimales' => ['1.990001', null],
            // Notación científica: rechazada como string, aceptada como valor float.
            'string "1e2"' => ['1e2', null],
            'float 1e2 (es 100.0)' => [1e2, 10000],
            // Desbordamiento: comprobado ANTES de multiplicar.
            'PHP_INT_MAX' => [PHP_INT_MAX, null],
            'PHP_INT_MAX como string' => ['9223372036854775807', null],
            'decimal mayor que PHP_INT_MAX' => ['99999999999999999999.00', null],
            // Tipos y valores imposibles.
            'string vacío' => ['', null],
            'espacios alrededor' => [' 1.99 ', null],
            'coma decimal' => ['1,99', null],
            'basura' => ['unos dólares', null],
            'null' => [null, null],
            'boolean true' => [true, null],
            'boolean false' => [false, null],
            'array' => [[], null],
            'objeto' => [new \stdClass, null],
            'INF' => [INF, null],
            '-INF' => [-INF, null],
            'NAN' => [NAN, null],
        ];
    }

    // ═══════════════ Límite exacto de PHP_INT_MAX ═══════════════

    /**
     * El límite se decide con aritmética de STRINGS contra `(string) PHP_INT_MAX`:
     * `92233720368547758.07` cabe justo, un centavo más ya no. Nada se convierte a int
     * ni a float antes de demostrar que cabe.
     *
     * @dataProvider integerLimitCases
     */
    public function test_usd_to_cents_respects_the_exact_integer_limit(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, CoinPurchaseLedgerEvidence::usdToCents($value));
    }

    public static function integerLimitCases(): array
    {
        return [
            'límite exacto PHP_INT_MAX' => ['92233720368547758.07', PHP_INT_MAX],
            'un centavo por encima' => ['92233720368547758.08', null],
            'dos centavos por encima' => ['92233720368547758.09', null],
            'un centavo por debajo' => ['92233720368547758.06', PHP_INT_MAX - 1],
            'PHP_INT_MAX como dólares (int)' => [PHP_INT_MAX, null],
            'PHP_INT_MAX como string de dólares' => ['9223372036854775807', null],
            'treinta dígitos' => ['999999999999999999999999999999.99', null],
            'negativo en el límite' => ['-92233720368547758.07', -PHP_INT_MAX],
        ];
    }

    public function test_usd_to_cents_handles_a_pathologically_long_string(): void
    {
        // Miles de dígitos: se rechaza por longitud, sin excepción ni conversión.
        $this->assertNull(CoinPurchaseLedgerEvidence::usdToCents(str_repeat('9', 5000).'.99'));
        $this->assertNull(CoinPurchaseLedgerEvidence::usdToCents(str_repeat('1', 100000)));
    }

    // ═══════════════ Independencia de serialize_precision ═══════════════

    /**
     * El resultado NO puede depender del ajuste global `serialize_precision`. Antes se
     * usaba `var_export()`, cuya salida cambia con esa opción: con 53, `1.99` se
     * imprimía como `1.9899999999999999` y habría devuelto null.
     *
     * @dataProvider serializePrecisionSettings
     */
    public function test_usd_to_cents_is_independent_of_serialize_precision(string $precision): void
    {
        $original = ini_get('serialize_precision');

        try {
            ini_set('serialize_precision', $precision);

            $this->assertSame(199, CoinPurchaseLedgerEvidence::usdToCents(1.99));
            $this->assertSame(101, CoinPurchaseLedgerEvidence::usdToCents(1.01));
            $this->assertSame(10000, CoinPurchaseLedgerEvidence::usdToCents(100.0));
            $this->assertNull(CoinPurchaseLedgerEvidence::usdToCents(1.00000001));
            $this->assertNull(CoinPurchaseLedgerEvidence::usdToCents(1.99000001));
            $this->assertNull(CoinPurchaseLedgerEvidence::usdToCents(1.005));
            $this->assertNull(CoinPurchaseLedgerEvidence::usdToCents(1.995));
        } finally {
            ini_set('serialize_precision', $original === false ? '-1' : $original);
        }
    }

    public static function serializePrecisionSettings(): array
    {
        return [
            'serialize_precision = -1' => ['-1'],
            'serialize_precision = 53' => ['53'],
            'serialize_precision = 17' => ['17'],
        ];
    }

    /**
     * `usdToCents()` es una función TOTAL: para cualquier entrada devuelve un int o
     * null, sin TypeError, ValueError, warning ni desbordamiento.
     */
    public function test_usd_to_cents_never_throws_for_any_input(): void
    {
        $inputs = [
            1, 0, -1, PHP_INT_MAX, PHP_INT_MIN, 1.99, 1.00000001, 1e2, 1e300, -1e300,
            INF, -INF, NAN, null, true, false, '', ' ', '1', '1.00', '01.00', '1,99',
            '1e2', '-0.00', '9223372036854775807', '99999999999999999999.99',
            'unos dólares', "\x00", str_repeat('9', 40), [], ['a' => 1], new \stdClass,
            new \DateTimeImmutable, fn () => 1,
        ];

        foreach ($inputs as $input) {
            $result = CoinPurchaseLedgerEvidence::usdToCents($input);
            $this->assertTrue(
                $result === null || is_int($result),
                'usdToCents debe devolver int o null para: '.get_debug_type($input),
            );
        }
    }

    /** @dataProvider centComparisons */
    public function test_amount_comparison_is_digit_exact(mixed $grossUsd, bool $confirmed): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED); // 199 centavos

        $tx = (object) [
            'user_id' => $user->id, 'currency' => 'premium', 'amount' => 120,
            'type' => 'purchase', 'idempotency_key' => 'stripe:cs_hist', 'created_at' => (string) $this->now,
        ];
        $revenue = (object) [
            'user_id' => $user->id, 'category' => 'coin_purchase',
            'gross_usd' => $grossUsd, 'stripe_object_id' => 'cs_hist',
        ];

        $verdict = CoinPurchaseLedgerEvidence::evaluate(
            (object) $purchase->fresh()->getAttributes(), [$tx], [$revenue],
        );

        $this->assertSame(
            $confirmed ? CoinPurchaseLedgerEvidence::VERDICT_LEDGER : CoinPurchaseLedgerEvidence::VERDICT_CONFLICT,
            $verdict['verdict'],
        );
    }

    public static function centComparisons(): array
    {
        return [
            'importe exacto' => [1.99, true],
            'un centavo mayor' => [2.00, false],
            'un centavo menor' => [1.98, false],
            'medio centavo (antes pasaba por tolerancia)' => [1.995, false],
            'más de dos decimales' => ['1.9899', false],
            'string decimal exacto' => ['1.99', true],
            'valor inválido' => ['n/a', false],
        ];
    }

    /**
     * Una CoinTransaction duplicada con la MISMA clave es imposible hoy: la columna
     * `idempotency_key` es unique. La defensa del evaluador se comprueba, por tanto,
     * pasándole directamente dos candidatas — así el día que ese unique falte, el
     * backfill seguirá negándose a dar la compra por acreditada.
     */
    public function test_duplicate_coin_transactions_are_rejected_by_the_evaluator(): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);

        $tx = (object) [
            'user_id' => $user->id, 'currency' => 'premium', 'amount' => 120,
            'type' => 'purchase', 'idempotency_key' => 'stripe:cs_hist', 'created_at' => (string) $this->now,
        ];
        $revenue = (object) [
            'user_id' => $user->id, 'category' => 'coin_purchase',
            'gross_usd' => 1.99, 'stripe_object_id' => 'cs_hist',
        ];

        $verdict = CoinPurchaseLedgerEvidence::evaluate(
            (object) $purchase->fresh()->getAttributes(),
            [$tx, $tx],       // dos candidatas con la misma clave
            [$revenue],
        );

        $this->assertSame(CoinPurchaseLedgerEvidence::VERDICT_CONFLICT, $verdict['verdict']);
        $this->assertContains('coin_transaction_duplicada', $verdict['reasons']);
        $this->assertNull($verdict['fulfilled_at']);
    }

    public function test_complete_and_unique_evidence_uses_the_wallet_credit_date(): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);
        $this->ledgerFor($user, 'cs_hist');

        $this->runBackfill();

        $fresh = $purchase->fresh();
        $this->assertSame(StripeCoinPurchase::BACKFILL_LEDGER, $fresh->fulfilment_backfill);
        // FECHA AUTORITATIVA: la del movimiento de monedero, no la de la compra.
        $this->assertSame(
            $this->now->copy()->subDays(3)->format('Y-m-d H:i:s'),
            $fresh->fulfilled_at->format('Y-m-d H:i:s'),
        );
        $this->assertNotEquals($fresh->created_at, $fresh->fulfilled_at);
    }

    public function test_redelivery_after_backfill_does_not_credit_twice(): void
    {
        [$user, $package] = $this->buyer();
        $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);
        $this->ledgerFor($user, 'cs_hist');
        $this->runBackfill();

        $this->postJson('/api/webhooks/stripe', Event::constructFrom([
            'id' => 'evt_redelivery', 'object' => 'event', 'type' => 'checkout.session.completed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'cs_hist', 'object' => 'checkout.session', 'amount_total' => 199,
                'currency' => 'usd', 'payment_status' => 'paid', 'payment_intent' => 'pi_cs_hist',
                'metadata' => ['kind' => 'coin_package', 'charbook_user_id' => (string) $user->id],
            ]],
        ])->toArray())->assertOk();

        $this->assertSame(120, (int) Wallet::firstWhere('user_id', $user->id)->premium_balance, 'Sin doble crédito.');
        $this->assertSame(1, RevenueEvent::count(), 'Sin segundo RevenueEvent.');
        $this->assertSame(1, CoinTransaction::count());
    }

    public function test_a_conflicted_historical_row_refuses_automatic_fulfilment(): void
    {
        [$user, $package] = $this->buyer();
        $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);
        // Sin evidencia: el backfill la marca como conflicto.
        $this->runBackfill();
        $this->assertSame(StripeCoinPurchase::BACKFILL_CONFLICT, StripeCoinPurchase::sole()->fulfilment_backfill);

        $this->postJson('/api/webhooks/stripe', Event::constructFrom([
            'id' => 'evt_conflict', 'object' => 'event', 'type' => 'checkout.session.completed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'cs_hist', 'object' => 'checkout.session', 'amount_total' => 199,
                'currency' => 'usd', 'payment_status' => 'paid', 'payment_intent' => 'pi_cs_hist',
                'metadata' => ['kind' => 'coin_package', 'charbook_user_id' => (string) $user->id],
            ]],
        ])->toArray())->assertStatus(500);

        $this->assertSame(120, (int) Wallet::firstWhere('user_id', $user->id)->premium_balance);
        $this->assertSame(0, RevenueEvent::count());
        $this->assertNull(StripeCoinPurchase::sole()->fulfilled_at);
    }

    // ═══════════════ Doble HTTP fail-closed ═══════════════

    /**
     * El doble solo atiende la petición REAL que estas pruebas necesitan. Cualquier
     * desviación revienta en vez de devolver algo genérico o salir a red.
     *
     * @dataProvider unauthorisedBackfillCalls
     */
    public function test_the_backfill_double_rejects_unauthorised_calls(string $method, string $url, array $params): void
    {
        $double = new BackfillIntentStubHttpClient;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Doble HTTP: llamada no autorizada/');
        $double->request($method, $url, [], $params, false);
    }

    public static function unauthorisedBackfillCalls(): array
    {
        $base = 'https://api.stripe.com'.BackfillIntentStubHttpClient::EXPECTED_PATH;

        return [
            'método POST' => ['post', $base, []],
            'método DELETE' => ['delete', $base, []],
            'parámetros adicionales' => ['get', $base, ['expand' => ['latest_charge']]],
            'parámetros distintos' => ['get', $base, ['limit' => 1]],
            'ID incorrecto' => ['get', 'https://api.stripe.com/v1/payment_intents/pi_otro', []],
            'sufijo de ruta' => ['get', $base.'/garbage', []],
            'query inesperada' => ['get', $base.'?expand[]=latest_charge', []],
            'endpoint distinto' => ['get', 'https://api.stripe.com/v1/charges/ch_cs_hist', []],
            '/v1/transfers' => ['post', 'https://api.stripe.com/v1/transfers', []],
            'host inesperado' => ['get', 'https://evil.example.com'.BackfillIntentStubHttpClient::EXPECTED_PATH, []],
        ];
    }

    public function test_the_backfill_double_answers_the_authorised_call(): void
    {
        $double = new BackfillIntentStubHttpClient;

        [$body, $status] = $double->request(
            'get',
            'https://api.stripe.com'.BackfillIntentStubHttpClient::EXPECTED_PATH,
            [], [], false,
        );

        $payload = json_decode($body, true);
        $this->assertSame(200, $status);
        $this->assertSame('payment_intent', $payload['object']);
        $this->assertSame(BackfillIntentStubHttpClient::EXPECTED_INTENT, $payload['id']);
        $this->assertSame('ch_cs_hist', $payload['latest_charge']);
    }

    // ═══════════════ Lote integral: una fila válida y otra corrupta ═══════════════

    /**
     * Cableado REAL del backfill sobre DOS compras del mismo lote. La fila con fecha
     * corrupta no puede abortar la migración ni impedir que la válida se procese, y
     * jamás debe inventar una fecha ni caer en `StripeCoinPurchase.created_at`.
     */
    public function test_a_batch_with_one_valid_and_one_corrupt_row_processes_both(): void
    {
        [$user, $package] = $this->buyer();

        // Compra A — evidencia completa y fecha válida.
        $valid = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED, 'cs_hist');
        $this->ledgerFor($user, 'cs_hist');

        // Compra B — evidencia estructuralmente idéntica, pero con `created_at`
        // imposible (30 de febrero) escrito por Query Builder para saltarse los casts.
        $corrupt = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED, 'cs_corrupta');
        $this->ledgerFor($user, 'cs_corrupta');
        DB::table('coin_transactions')
            ->where('idempotency_key', 'stripe:cs_corrupta')
            ->update(['created_at' => '2026-02-30 10:00:00']);

        $walletBefore = (int) Wallet::firstWhere('user_id', $user->id)->premium_balance;

        $this->runBackfill(); // UNA sola ejecución para las dos filas

        // Compra A: confirmada con la fecha REAL del movimiento de monedero.
        $a = $valid->fresh();
        $this->assertSame(StripeCoinPurchase::BACKFILL_LEDGER, $a->fulfilment_backfill);
        $this->assertNotNull($a->fulfilled_at);
        $this->assertSame(
            $this->now->copy()->subDays(3)->format('Y-m-d H:i:s'),
            $a->fulfilled_at->format('Y-m-d H:i:s'),
        );

        // Compra B: en conflicto, sin fecha inventada y sin usar su propio created_at.
        $b = $corrupt->fresh();
        $this->assertSame(StripeCoinPurchase::BACKFILL_CONFLICT, $b->fulfilment_backfill);
        $this->assertNull($b->fulfilled_at, 'Nunca se inventa una fecha.');
        $this->assertNotNull($b->created_at, 'La fila conserva su propio created_at…');

        // Y el monedero no se movió: el backfill solo marca, nunca acredita.
        $this->assertSame($walletBefore, (int) Wallet::firstWhere('user_id', $user->id)->premium_balance);
    }

    public function test_backfill_is_reentrant(): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);
        $this->ledgerFor($user, 'cs_hist');

        // Una fila NUEVA ya cumplida por el flujo normal: el backfill no la toca.
        $native = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED, 'cs_nueva');
        $native->forceFill(['fulfilled_at' => $this->now])->save();

        $this->runBackfill();
        $fulfilledAt = $purchase->fresh()->fulfilled_at;
        $this->runBackfill(); // reejecución: idempotente

        $this->assertSame(StripeCoinPurchase::BACKFILL_LEDGER, $purchase->fresh()->fulfilment_backfill);
        $this->assertEquals($fulfilledAt, $purchase->fresh()->fulfilled_at, 'La fecha no cambia al reejecutar.');
        $this->assertNull($native->fresh()->fulfilment_backfill, 'La fila nativa no entra en el backfill.');
    }

    public function test_backfill_recreates_a_missing_index_without_touching_the_column(): void
    {
        // Aplicación interrumpida: columna creada, índice no. `hasColumn` por sí solo
        // daría el esquema por completo.
        DB::getSchemaBuilder()->table('stripe_coin_purchases', function ($table) {
            $table->dropIndex(['fulfilment_backfill']);
        });
        $this->assertNotContains(
            'stripe_coin_purchases_fulfilment_backfill_index',
            array_column(DB::getSchemaBuilder()->getIndexes('stripe_coin_purchases'), 'name'),
        );

        $this->runBackfill();

        $this->assertContains(
            'stripe_coin_purchases_fulfilment_backfill_index',
            array_column(DB::getSchemaBuilder()->getIndexes('stripe_coin_purchases'), 'name'),
            'El índice se recrea sin volver a añadir la columna.',
        );
    }

    // ═══════════════ Rollback conservador ═══════════════

    public function test_rollback_without_financial_marks_drops_the_column(): void
    {
        $migration = require database_path('migrations/2026_08_03_140000_backfill_coin_purchase_fulfilment.php');
        $migration->down();

        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('stripe_coin_purchases', 'fulfilment_backfill'));
    }

    /**
     * Con evidencia financiera el rollback es DELIBERADAMENTE no reversible: aborta en
     * voz alta. Limpiar `fulfilled_at` reabriría compras ya acreditadas a una segunda
     * acreditación, y borrar `evidence_conflict` perdería la lista de reconciliación.
     * Preservar la evidencia vale más que un `down()` cómodo.
     *
     * @dataProvider financialMarks
     */
    public function test_rollback_with_financial_marks_aborts(bool $withLedger): void
    {
        [$user, $package] = $this->buyer();
        $purchase = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);
        if ($withLedger) {
            $this->ledgerFor($user, 'cs_hist');
        }
        $this->runBackfill();

        $expected = $withLedger ? StripeCoinPurchase::BACKFILL_LEDGER : StripeCoinPurchase::BACKFILL_CONFLICT;
        $this->assertSame($expected, $purchase->fresh()->fulfilment_backfill);
        $before = $purchase->fresh()->fulfilled_at;

        $migration = require database_path('migrations/2026_08_03_140000_backfill_coin_purchase_fulfilment.php');

        try {
            $migration->down();
            $this->fail('El rollback debe abortar cuando hay marcas financieras.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Rollback abortado', $e->getMessage());
        }

        $fresh = $purchase->fresh();
        $this->assertEquals($before, $fresh->fulfilled_at, 'No se pierde fulfilled_at.');
        $this->assertSame($expected, $fresh->fulfilment_backfill, 'No se pierde el marcador.');
        $this->assertTrue(DB::getSchemaBuilder()->hasColumn('stripe_coin_purchases', 'fulfilment_backfill'));
    }

    public static function financialMarks(): array
    {
        return [
            'con ledger_confirmed' => [true],
            'con evidence_conflict' => [false],
        ];
    }

    public function test_rollback_after_a_new_purchase_and_redelivery_preserves_everything(): void
    {
        [$user, $package] = $this->buyer();
        $historical = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED);
        $this->ledgerFor($user, 'cs_hist');
        $this->runBackfill();

        // Compra nueva cumplida por el flujo normal después del backfill.
        $native = $this->legacyPurchase($user, $package, StripeCoinPurchase::STATUS_CONFIRMED, 'cs_nueva');
        $native->forceFill(['fulfilled_at' => $this->now])->save();

        $migration = require database_path('migrations/2026_08_03_140000_backfill_coin_purchase_fulfilment.php');

        try {
            $migration->down();
            $this->fail('El rollback debe abortar.');
        } catch (\RuntimeException) {
            // esperado
        }

        $this->assertNotNull($historical->fresh()->fulfilled_at, 'La histórica conserva su fecha.');
        $this->assertNotNull($native->fresh()->fulfilled_at, 'La nueva conserva la suya.');
        $this->assertSame(120, (int) Wallet::firstWhere('user_id', $user->id)->premium_balance, 'Sin doble acreditación.');
    }
}

/**
 * Doble del HttpClient FAIL-CLOSED: solo conoce el PaymentIntent histórico que estas
 * pruebas necesitan. Sin respuesta genérica y sin salida a red: cualquier otro método,
 * ruta o identificador revienta la prueba en vez de enmascarar una llamada real.
 */
final class BackfillIntentStubHttpClient implements ClientInterface
{
    public const EXPECTED_INTENT = 'pi_cs_hist';

    public const EXPECTED_HOST = 'api.stripe.com';

    public const EXPECTED_PATH = '/v1/payment_intents/'.self::EXPECTED_INTENT;

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $verb = strtoupper((string) $method);
        $url = (string) $absUrl;
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
        $params = is_array($params) ? $params : [];

        // Coincidencia EXACTA de método, host, path (con el id incluido), ausencia de
        // query y ausencia de parámetros. Comprobar solo que la ruta «empieza por»
        // `/v1/payment_intents/` dejaba pasar sufijos, ids ajenos y payloads.
        $accepted = $verb === 'GET'
            && $host === self::EXPECTED_HOST
            && $path === self::EXPECTED_PATH
            && $query === ''
            && $params === [];

        if (! $accepted) {
            throw new \RuntimeException(sprintf(
                'Doble HTTP: llamada no autorizada. Método: %s. URL: %s. Parámetros: %s.',
                $verb,
                $url,
                json_encode($params) ?: '[]',
            ));
        }

        return [json_encode([
            'id' => self::EXPECTED_INTENT,
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'currency' => 'usd',
            'amount' => 199,
            'latest_charge' => 'ch_cs_hist',
        ]), 200, []];
    }
}
