<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\CoinPackage;
use App\Models\CoinTransaction;
use App\Models\CreatorCoinTransaction;
use App\Models\CreatorFundDistribution;
use App\Models\CreatorFundReversal;
use App\Models\CreatorFundShare;
use App\Models\CreatorWallet;
use App\Models\ReadingEvent;
use App\Models\RevenueEvent;
use App\Models\StripeCoinPurchase;
use App\Models\Subscription;
use App\Models\SubscriptionRead;
use App\Models\Unlock;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AdRewardService;
use App\Services\CreatorLedgerService;
use App\Services\PlatformSettings;
use App\Services\ReadingEventService;
use App\Services\RevenueMath;
use App\Services\UnlockService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class MonetizationBehaviorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('scout.driver', null);
        Config::set('services.stripe.webhook_secret', null);

        foreach (PlatformSettings::DEFAULTS as $key => $value) {
            PlatformSettings::set($key, $value);
        }
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    public function test_wallet_moves_are_idempotent_and_refuse_negative_balances(): void
    {
        $user = User::factory()->create();
        $wallets = app(WalletService::class);

        $first = $wallets->move($user->id, 'premium', 100, 'purchase', 'wallet-test');
        $retry = $wallets->move($user->id, 'premium', 100, 'purchase', 'wallet-test');

        $this->assertTrue($first->is($retry));
        $this->assertSame(100, Wallet::firstWhere('user_id', $user->id)->premium_balance);
        $this->assertSame(1, CoinTransaction::where('idempotency_key', 'wallet-test')->count());

        $this->expectException(ValidationException::class);
        $wallets->move($user->id, 'premium', -101, 'unlock', 'wallet-negative');
    }

    public function test_reward_caps_limit_daily_grants_and_ad_sessions(): void
    {
        $user = User::factory()->create();
        PlatformSettings::set('rewards.daily_cap', 3);
        PlatformSettings::set('rewards.weekly_cap', 50);
        PlatformSettings::set('rewards.ad_daily_cap', 1);
        PlatformSettings::set('rewards.per_ad', 2);

        $wallets = app(WalletService::class);
        $this->assertSame(2, $wallets->creditRewardCapped($user->id, 2, 'daily_login', 'daily-1'));
        $this->assertSame(1, $wallets->creditRewardCapped($user->id, 2, 'achievement', 'daily-2'));
        $this->assertSame(0, $wallets->creditRewardCapped($user->id, 2, 'achievement', 'daily-3'));

        $ads = app(AdRewardService::class);
        $session = $ads->createSession($user, 'reward_screen');
        // trusted: true = confirmación ya verificada (aquí probamos el cap, no el gate SSV).
        $result = $ads->confirm($session->nonce, [], trusted: true);

        $this->assertSame(0, $result['granted']);
        $this->assertTrue($result['capped']);

        $this->expectException(ValidationException::class);
        $ads->createSession($user, 'reward_screen');
    }

    /**
     * Regresión (Fase 9): una confirmación de anuncio SIN verificar la firma del
     * proveedor NUNCA acredita monedas. El servicio es fail-closed: sin `trusted`
     * lanza y no toca la sesión ni la billetera.
     */
    public function test_ad_confirm_rejects_unverified_ssv_by_default(): void
    {
        $user = User::factory()->create();
        $ads = app(AdRewardService::class);
        $session = $ads->createSession($user, 'reward_screen');

        try {
            $ads->confirm($session->nonce); // sin trusted → debe rechazar
            $this->fail('confirm() debió rechazar una confirmación no verificada.');
        } catch (ValidationException) {
            // esperado
        }

        $this->assertSame('pending', $session->fresh()->status);
        $this->assertSame(0, (int) (Wallet::firstWhere('user_id', $user->id)?->reward_balance ?? 0));
    }

    /**
     * Regresión (Fase 9): el callback SSV es público y el nonce ya lo tiene el
     * cliente. Sin un verificador real de firma (NullAdSsvVerifier) y con el
     * bypass de dev apagado (como en producción), el endpoint responde 403 y NO
     * acredita nada. Esto cierra el "monedas gratis sin ver el anuncio".
     */
    public function test_ssv_callback_is_fail_closed_without_verified_signature(): void
    {
        PlatformSettings::set('ads.dev_autoconfirm', false); // simula producción

        $user = User::factory()->create();
        $session = app(AdRewardService::class)->createSession($user, 'reward_screen');

        $this->getJson('/api/ads/ssv-callback?custom_data=' . $session->nonce)
            ->assertStatus(403)
            ->assertJson(['ok' => false]);

        $this->assertSame('pending', $session->fresh()->status);
        $this->assertSame(0, (int) (Wallet::firstWhere('user_id', $user->id)?->reward_balance ?? 0));
    }

    public function test_unlock_early_access_uses_only_premium_and_creates_pending_creator_earnings(): void
    {
        [$reader, $creator, $book, $chapter] = $this->paidChapterFixture([
            'coin_price' => 10,
            'early_access_until' => now()->addDay(),
        ]);

        app(WalletService::class)->move($reader->id, 'premium', 100, 'purchase', 'premium-seed');
        app(WalletService::class)->move($reader->id, 'reward', 100, 'admin_adjust', 'reward-seed');

        $result = app(UnlockService::class)->unlock(
            $reader,
            $book,
            collect([$chapter]),
            'single',
            null,
            10,
            'unlock-early',
        );

        $wallet = Wallet::firstWhere('user_id', $reader->id);
        $creatorWallet = CreatorWallet::firstWhere('user_id', $creator->id);
        $creatorTx = CreatorCoinTransaction::firstWhere('creator_id', $creator->id);

        $this->assertSame(['premium' => 10, 'reward' => 0, 'total' => 10], $result['paid']);
        $this->assertSame(90, $wallet->premium_balance);
        $this->assertSame(100, $wallet->reward_balance);
        $this->assertSame(1, Unlock::where('user_id', $reader->id)->where('chapter_id', $chapter->id)->count());
        $this->assertNotNull($creatorWallet);
        $this->assertSame($creatorTx->amount, $creatorWallet->pending_coins);
        $this->assertSame(0, $creatorWallet->available_coins);
        $this->assertSame('pending', $creatorTx->status);
        $this->assertTrue($creatorTx->available_at->greaterThan(now()));
    }

    public function test_premium_plus_grants_early_access_and_unlimited_catalog_access(): void
    {
        [$reader, , $book, $chapter] = $this->paidChapterFixture([
            'coin_price' => 20,
            'early_access_until' => now()->addDay(),
        ]);

        Subscription::create([
            'user_id' => $reader->id,
            'plan' => 'premium_plus',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        $earlyAccess = app(UnlockService::class)->chapterAccess($reader, $book, $chapter);
        $this->assertTrue($earlyAccess['access']);
        $this->assertSame('subscription', $earlyAccess['reason']);

        $chapter->update(['early_access_until' => null]);
        $book->update(['in_unlimited_catalog' => true]);

        $catalogAccess = app(UnlockService::class)->chapterAccess($reader, $book->fresh(), $chapter->fresh());
        $this->assertTrue($catalogAccess['access']);
        $this->assertSame('subscription', $catalogAccess['reason']);
    }

    public function test_premium_reads_paid_chapters_but_not_early_access(): void
    {
        // Política nueva (tarea G): Premium lee TODO lo de pago sin paywall, pero
        // el ACCESO ANTICIPADO es exclusivo de Premium Plus.
        [$reader, , $book, $chapter] = $this->paidChapterFixture(['coin_price' => 30]);

        Subscription::create([
            'user_id' => $reader->id,
            'plan' => 'premium',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        // Capítulo de pago normal → acceso por suscripción.
        $access = app(UnlockService::class)->chapterAccess($reader, $book, $chapter);
        $this->assertTrue($access['access']);
        $this->assertSame('subscription', $access['reason']);

        // El mismo capítulo en ventana de acceso anticipado → Premium NO entra.
        $chapter->update(['early_access_until' => now()->addDay()]);
        $early = app(UnlockService::class)->chapterAccess($reader->fresh(), $book->fresh(), $chapter->fresh());
        $this->assertFalse($early['access']);
        $this->assertSame('early_access', $early['reason']);
    }

    public function test_usuario_sin_plan_si_ve_paywall(): void
    {
        [$reader, , $book, $chapter] = $this->paidChapterFixture(['coin_price' => 30]);

        $access = app(UnlockService::class)->chapterAccess($reader, $book, $chapter);
        $this->assertFalse($access['access']);
        $this->assertSame('paywall', $access['reason']);
        // El paywall ofrece la espera gratis (alternativa a pagar con monedas).
        $this->assertTrue($access['wait_available']);
    }

    public function test_wait_unlock_lets_free_reader_open_chapter_after_waiting(): void
    {
        PlatformSettings::set('unlocks.wait_hours', 48);
        [$reader, , $book, $chapter] = $this->paidChapterFixture(['coin_price' => 10]);
        $service = app(UnlockService::class);

        // 1) El paywall ofrece esperar 48 h gratis.
        $a1 = $service->chapterAccess($reader, $book, $chapter);
        $this->assertFalse($a1['access']);
        $this->assertTrue($a1['wait_available']);
        $this->assertSame(48, $a1['wait_hours']);
        $this->assertNull($a1['wait_until']);

        // 2) Reservar: arranca el contador pero sigue bloqueado.
        $wait = $service->startWait($reader, $book, $chapter);
        $a2 = $service->chapterAccess($reader, $book, $chapter);
        $this->assertFalse($a2['access']);
        $this->assertNotNull($a2['wait_until']);

        // startWait es idempotente: no reinicia el contador.
        $this->assertTrue($wait->is($service->startWait($reader, $book, $chapter)));

        // 3) Pasado el tiempo: acceso gratis y permanente.
        $wait->update(['unlocks_at' => now()->subMinute()]);
        $a3 = $service->chapterAccess($reader, $book, $chapter);
        $this->assertTrue($a3['access']);
        $this->assertSame('wait', $a3['reason']);
    }

    public function test_wait_unlock_not_offered_on_early_access(): void
    {
        [$reader, , $book, $chapter] = $this->paidChapterFixture([
            'coin_price' => 10,
            'early_access_until' => now()->addDay(),
        ]);

        $access = app(UnlockService::class)->chapterAccess($reader, $book, $chapter);
        $this->assertFalse($access['access']);
        $this->assertSame('early_access', $access['reason']);
        $this->assertFalse($access['wait_available']);
    }

    public function test_wait_unlock_endpoint_starts_timer(): void
    {
        [$reader, , , $chapter] = $this->paidChapterFixture(['coin_price' => 10]);
        Sanctum::actingAs($reader);

        $this->postJson("/api/chapters/{$chapter->id}/wait-unlock")
            ->assertCreated()
            ->assertJsonStructure(['unlocks_at', 'wait_hours']);

        $this->assertDatabaseHas('chapter_wait_unlocks', [
            'user_id' => $reader->id,
            'chapter_id' => $chapter->id,
        ]);
    }

    public function test_sequential_gate_locks_chapters_after_a_locked_paid_chapter(): void
    {
        $reader = User::factory()->create();
        $author = Author::create(['name' => 'QA Seq']);
        $book = Book::create([
            'title' => 'QA Seq Book',
            'description' => 'Fixture for sequential paywall.',
            'author_id' => $author->id,
            'access_type' => 'premium',
            'language' => 'es',
            'is_published' => true,
            'work_format' => 'serie',
            'monetization' => ['free_chapters' => 0, 'packs' => [3], 'pack_discount_pct' => []],
        ]);

        // 1,2 gratis · 3 pago · 4 gratis · 5 pago · 6 gratis
        $ch = [];
        foreach ([1 => 0, 2 => 0, 3 => 10, 4 => 0, 5 => 10, 6 => 0] as $n => $p) {
            $ch[$n] = Chapter::create([
                'book_id' => $book->id, 'number' => $n, 'title' => "C{$n}", 'body' => 'x',
                'position' => $n, 'is_published' => true, 'coin_price' => $p,
            ]);
        }

        $svc = app(UnlockService::class);
        $book = $book->fresh();
        $reason = fn ($n) => $svc->chapterAccess($reader, $book, $ch[$n])['reason'];
        $can = fn ($n) => $svc->chapterAccess($reader, $book, $ch[$n])['access'];

        // Inicio: 1,2 libres; 3 es la puerta; 4,5,6 bloqueados en cadena.
        $this->assertTrue($can(1));
        $this->assertTrue($can(2));
        $this->assertFalse($can(3));
        $this->assertSame('paywall', $reason(3));
        $this->assertSame('locked_sequential', $reason(4));
        $this->assertSame('locked_sequential', $reason(6));
        $this->assertSame(3, $svc->chapterAccess($reader, $book, $ch[4])['gate_number']);

        // Pagar la puerta (cap 3): la puerta avanza al 5; el 4 (gratis) se abre solo.
        Unlock::create(['user_id' => $reader->id, 'book_id' => $book->id, 'chapter_id' => $ch[3]->id, 'source' => 'single']);
        $svc->resetAccessCache();
        $this->assertTrue($can(3));
        $this->assertTrue($can(4));
        $this->assertFalse($can(5));
        $this->assertSame('paywall', $reason(5));
        $this->assertSame('locked_sequential', $reason(6));

        // Pagar la nueva puerta (cap 5): el 6 se abre.
        Unlock::create(['user_id' => $reader->id, 'book_id' => $book->id, 'chapter_id' => $ch[5]->id, 'source' => 'single']);
        $svc->resetAccessCache();
        $this->assertTrue($can(5));
        $this->assertTrue($can(6));
    }

    public function test_subscriber_bypasses_sequential_gate(): void
    {
        $reader = User::factory()->create();
        Subscription::create([
            'user_id' => $reader->id, 'plan' => 'premium', 'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);
        $author = Author::create(['name' => 'QA Seq2']);
        $book = Book::create([
            'title' => 'QA Seq2 Book', 'description' => '...', 'author_id' => $author->id,
            'access_type' => 'premium', 'language' => 'es', 'is_published' => true, 'work_format' => 'serie',
            'monetization' => ['free_chapters' => 0],
        ]);
        $paid = Chapter::create(['book_id' => $book->id, 'number' => 1, 'title' => 'C1', 'body' => 'x', 'position' => 1, 'is_published' => true, 'coin_price' => 10]);
        $free = Chapter::create(['book_id' => $book->id, 'number' => 2, 'title' => 'C2', 'body' => 'x', 'position' => 2, 'is_published' => true, 'coin_price' => 0]);

        $svc = app(UnlockService::class);
        $this->assertNull($svc->firstLockedGate($reader, $book->fresh()));
        $this->assertTrue($svc->chapterAccess($reader, $book->fresh(), $free)['access']);
        $this->assertTrue($svc->chapterAccess($reader, $book->fresh(), $paid)['access']);
    }

    public function test_manual_subscription_tier_alone_does_not_grant_access(): void
    {
        // Fail-closed: users.subscription_tier (grant manual o caché stale) SIN una
        // fila Subscription vigente NO concede acceso. Antes era un bypass: el tier
        // resucitaba el plan en activePlan() aunque no hubiera suscripción válida.
        [$reader, , $book, $chapter] = $this->paidChapterFixture([
            'coin_price' => 20,
            'early_access_until' => now()->addDay(),
        ]);
        $reader->forceFill(['subscription_tier' => 'premium_plus'])->save();
        $this->assertSame(0, Subscription::where('user_id', $reader->id)->count());

        $access = app(UnlockService::class)->chapterAccess($reader->fresh(), $book, $chapter);

        $this->assertFalse($access['access']);
        $this->assertNotSame('subscription', $access['reason']);
    }

    public function test_reading_events_enforce_monotonic_progress_and_reward_book_completion_once(): void
    {
        [$reader, , $book, $chapter] = $this->paidChapterFixture(['coin_price' => 0]);
        $skippedChapter = Chapter::create([
            'book_id' => $book->id,
            'number' => 2,
            'title' => 'Skipped QA Chapter',
            'body' => 'Body',
            'position' => 2,
            'is_published' => false,
            'coin_price' => 0,
        ]);
        PlatformSettings::set('reading.min_seconds_per_chapter', 40);
        PlatformSettings::set('rewards.book_complete', 2);

        $service = app(ReadingEventService::class);

        $skipped = $service->record($reader, $book->id, $skippedChapter->id, 'chapter_complete', 40, 100);
        $this->assertFalse($skipped->is_valid);

        $this->assertTrue($service->record($reader, $book->id, $chapter->id, 'chapter_open', 0, 0)->is_valid);
        $this->assertTrue($service->record($reader, $book->id, $chapter->id, 'chapter_25', 10, 25)->is_valid);
        $this->assertTrue($service->record($reader, $book->id, $chapter->id, 'chapter_50', 20, 50)->is_valid);
        $this->assertTrue($service->record($reader, $book->id, $chapter->id, 'chapter_75', 30, 75)->is_valid);
        $this->assertTrue($service->record($reader, $book->id, $chapter->id, 'chapter_complete', 40, 95)->is_valid);

        $wallet = Wallet::firstWhere('user_id', $reader->id);
        $this->assertSame(2, $wallet->reward_balance);
        $this->assertSame(1, CoinTransaction::where('type', 'book_complete')->count());
    }

    public function test_creator_earnings_release_from_pending_to_available(): void
    {
        $creator = User::factory()->create();
        PlatformSettings::set('payouts.hold_days', 1);

        $ledger = app(CreatorLedgerService::class);
        $tx = $ledger->creditPending($creator->id, 25, 'unlock', null, 'creator-pending');
        $tx->update(['available_at' => now()->subMinute()]);

        $this->assertSame(1, $ledger->releaseMatured());

        $wallet = CreatorWallet::firstWhere('user_id', $creator->id);
        $this->assertSame(0, $wallet->pending_coins);
        $this->assertSame(25, $wallet->available_coins);
        $this->assertSame('available', $tx->fresh()->status);
    }

    /**
     * El doble HTTP es FAIL-CLOSED: solo conoce el PaymentIntent que este test espera.
     * Cualquier otra llamada revienta en vez de devolver una respuesta genérica que
     * enmascararía una salida a red real.
     *
     * @dataProvider unexpectedStripeCalls
     */
    public function test_the_http_double_rejects_unexpected_calls(string $method, string $url, array $params): void
    {
        $double = new MonetizationIntentStubHttpClient;

        $this->expectException(\RuntimeException::class);
        $double->request($method, $url, [], $params, false);
    }

    public static function unexpectedStripeCalls(): array
    {
        $expected = 'https://api.stripe.com/v1/payment_intents/'.MonetizationIntentStubHttpClient::EXPECTED_INTENT;

        return [
            'método POST en vez de GET' => ['post', $expected, []],
            'método DELETE' => ['delete', $expected, []],
            'endpoint adicional /v1/transfers' => ['get', 'https://api.stripe.com/v1/transfers', []],
            'PaymentIntent distinto' => ['get', 'https://api.stripe.com/v1/payment_intents/pi_otro', []],
            'ruta desconocida' => ['get', 'https://api.stripe.com/v1/no_existe', []],
            'charges (no esperado aquí)' => ['get', 'https://api.stripe.com/v1/charges/ch_qa_coin_package', []],
            'payload inesperado' => ['get', $expected, ['expand' => ['latest_charge']]],
        ];
    }

    public function test_the_http_double_answers_the_expected_call_with_a_realistic_intent(): void
    {
        $double = new MonetizationIntentStubHttpClient;

        [$body, $status] = $double->request(
            'get',
            'https://api.stripe.com/v1/payment_intents/'.MonetizationIntentStubHttpClient::EXPECTED_INTENT,
            [], [], false,
        );

        $payload = json_decode($body, true);
        $this->assertSame(200, $status);
        $this->assertSame('payment_intent', $payload['object']);
        $this->assertSame(MonetizationIntentStubHttpClient::EXPECTED_INTENT, $payload['id']);
        $this->assertSame('ch_qa_coin_package', $payload['latest_charge']);
        $this->assertSame('succeeded', $payload['status']);
    }

    public function test_stripe_coin_package_webhook_is_idempotent(): void
    {
        // Resolver el charge autoritativo consulta la API: sin doble, la llamada real
        // fallaría y —con el endurecimiento nuevo— se propagaría en vez de silenciarse.
        ApiRequestor::setHttpClient(new MonetizationIntentStubHttpClient);
        Config::set('services.stripe.secret', 'unit-test-only-not-a-stripe-key');

        $reader = User::factory()->create();
        $package = CoinPackage::create([
            'name' => 'QA Pack',
            'coins' => 100,
            'bonus_coins' => 20,
            'price_usd' => 1.99,
            'is_active' => true,
            'sort' => 1,
        ]);

        // SNAPSHOT LOCAL congelado al crear la Checkout Session. Sin él no se acredita
        // nada: el webhook ya no reconstruye la compra desde la metadata.
        StripeCoinPurchase::create([
            'stripe_checkout_session_id' => 'cs_qa_coin_package',
            'stripe_payment_intent_id' => 'pi_qa_coin_package',
            'user_id' => $reader->id,
            'coin_package_id' => $package->id,
            'original_coin_package_id' => $package->id,
            'original_amount_cents' => 199,
            'currency' => 'usd',
            'base_coins' => 100,
            'bonus_coins' => 20,
            'total_coins' => 120,
            'status' => StripeCoinPurchase::STATUS_PENDING_PAYMENT,
        ]);

        $payload = [
            'id' => 'evt_qa_coin_package',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            // Stripe siempre envía `created`; el webhook valida la identidad del
            // evento antes de usar ninguno de sus campos.
            'created' => 1_700_000_000,
            'data' => [
                'object' => [
                    'id' => 'cs_qa_coin_package',
                    'object' => 'checkout.session',
                    'amount_total' => 199,
                    // La moneda es AUTORITATIVA (política: solo USD) y el pago debe
                    // estar CONFIRMADO: `unpaid` no acredita monedas.
                    'currency' => 'usd',
                    'payment_status' => 'paid',
                    'payment_intent' => 'pi_qa_coin_package',
                    'metadata' => [
                        'kind' => 'coin_package',
                        'charbook_user_id' => (string) $reader->id,
                        'package_id' => (string) $package->id,
                    ],
                ],
            ],
        ];

        $this->postJson('/api/webhooks/stripe', $payload)->assertOk();
        $this->postJson('/api/webhooks/stripe', $payload)->assertOk();

        $this->assertSame(120, Wallet::firstWhere('user_id', $reader->id)->premium_balance);
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_qa_coin_package')->count());
        $this->assertSame(1, CoinTransaction::where('idempotency_key', 'stripe:cs_qa_coin_package')->count());
    }

    public function test_creator_fund_pays_what_a_purchase_would_from_the_subscription_money(): void
    {
        [$reader, $creator, $book, $chapter] = $this->paidChapterFixture(['coin_price' => 20]);
        $quiet = User::factory()->create();
        $month = now()->subMonthNoOverflow()->format('Y-m');

        foreach ([$reader, $quiet] as $subscriber) {
            $this->subscriptionRevenue($subscriber, 'subscription_premium', 4.99);
        }
        $this->subscriptionRead($reader, $book, $chapter, 20, $month);

        $this->artisan('charbook:creator-fund', ['month' => $month])->assertSuccessful();
        $this->artisan('charbook:creator-fund', ['month' => $month])->assertSuccessful();

        $expectedMicro = (int) floor(20 * (100 - 10) / 100 * RevenueMath::netUsdPerCoin() * 70 / 100 * 1_000_000);
        $wallet = CreatorWallet::firstWhere('user_id', $creator->id);
        $distribution = CreatorFundDistribution::firstWhere('month', $month);

        $this->assertSame($expectedMicro, $wallet->pending_coins * 10_000 + $wallet->earnings_carry_micro);
        $this->assertSame('credited', $distribution->status);
        $this->assertSame(20, $distribution->total_points);
        $this->assertEqualsWithDelta(2 * RevenueMath::netUsd(4.99, true) * 0.5, (float) $distribution->pool_usd, 0.01);
        $this->assertSame(1, CreatorCoinTransaction::where('idempotency_key', "fund:{$month}:{$creator->id}")->count());
        $this->assertSame(1, RevenueEvent::where('category', 'creator_fund')->count());
    }

    public function test_a_heavy_reader_splits_only_their_own_subscription_money(): void
    {
        [$reader, $creatorA, $bookA, $chapterA] = $this->paidChapterFixture(['coin_price' => 50]);
        $creatorB = User::factory()->create(['creator_status' => 'approved']);
        $bookB = Book::create([
            'title' => 'QA Monetization Book B',
            'description' => 'Second fixture book.',
            'author_id' => $bookA->author_id,
            'creator_id' => $creatorB->id,
            'access_type' => 'premium',
            'language' => 'es',
            'is_published' => true,
            'work_format' => 'serie',
        ]);
        $farmer = User::factory()->create();
        $month = now()->subMonthNoOverflow()->format('Y-m');

        $this->subscriptionRevenue($reader, 'subscription_plus', 9.99);
        $this->subscriptionRead($reader, $bookA, $chapterA, 1500, $month);
        $this->subscriptionRead($reader, $bookB, null, 500, $month);
        $this->subscriptionRead($farmer, $bookB, null, 1500, $month);

        $this->artisan('charbook:creator-fund', ['month' => $month])->assertSuccessful();

        $poolMicro = (int) floor(RevenueMath::netUsd(9.99, true) * 50 / 100 * 1_000_000);
        $credited = fn (User $creator) => (fn ($w) => $w ? $w->pending_coins * 10_000 + $w->earnings_carry_micro : 0)(CreatorWallet::firstWhere('user_id', $creator->id));

        $this->assertSame(intdiv($poolMicro * 1500, 2000), $credited($creatorA));
        $this->assertSame(intdiv($poolMicro * 500, 2000), $credited($creatorB));
        $this->assertLessThanOrEqual($poolMicro, $credited($creatorA) + $credited($creatorB));
        $this->assertSame(2, CreatorFundShare::where('subscriber_id', $reader->id)->count());
        $this->assertSame(2, RevenueEvent::where('category', 'creator_fund')->count());
    }

    public function test_the_creator_fund_never_runs_for_an_unfinished_month(): void
    {
        $this->artisan('charbook:creator-fund', ['month' => now()->format('Y-m')])->assertFailed();
        $this->assertSame(0, CreatorFundDistribution::count());
    }

    public function test_subscribers_reading_paid_chapters_are_recorded_once_per_month(): void
    {
        [$reader, $creator, $book, $chapter] = $this->paidChapterFixture(['coin_price' => 15]);
        Subscription::create([
            'user_id' => $reader->id,
            'plan' => 'premium',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);
        $outsider = User::factory()->create();

        Sanctum::actingAs($reader);
        $this->getJson("/api/books/{$book->slug}/chapters/{$chapter->number}")->assertOk();
        $this->getJson("/api/books/{$book->slug}/chapters/{$chapter->number}")->assertOk();

        Sanctum::actingAs($creator);
        $this->getJson("/api/books/{$book->slug}/chapters/{$chapter->number}")->assertStatus(402);

        Sanctum::actingAs($outsider);
        $this->getJson("/api/books/{$book->slug}/chapters/{$chapter->number}")->assertStatus(402);

        $this->assertSame(1, SubscriptionRead::count());
        $read = SubscriptionRead::first();
        $this->assertSame($reader->id, (int) $read->user_id);
        $this->assertSame($creator->id, (int) $read->creator_id);
        $this->assertSame(15, $read->weight_coins);
        $this->assertSame(now()->format('Y-m'), $read->period);
        $this->assertSame('premium', $read->plan);
    }

    public function test_a_refunded_subscription_pays_no_creator(): void
    {
        [$reader, $creator, $book, $chapter] = $this->paidChapterFixture(['coin_price' => 20]);
        $month = now()->subMonthNoOverflow()->format('Y-m');
        $this->subscriptionRevenue($reader, 'subscription_premium', 4.99);
        $this->subscriptionRead($reader, $book, $chapter, 20, $month);
        $this->subscriptionReversal($reader, 499, now()->subMonthNoOverflow()->startOfMonth()->addDays(10));

        $this->artisan('charbook:creator-fund', ['month' => $month])->assertSuccessful();

        $wallet = CreatorWallet::firstWhere('user_id', $creator->id);
        $this->assertSame(0, (int) ($wallet?->pending_coins ?? 0) * 10_000 + (int) ($wallet?->earnings_carry_micro ?? 0));
        $this->assertSame(0, CreatorFundShare::count());
        $reversal = CreatorFundReversal::firstOrFail();
        $this->assertSame($reversal->reduction_micro_usd, $reversal->netted_micro_usd);
        $this->assertSame(0, $reversal->clawed_micro_usd);
        $distribution = CreatorFundDistribution::firstWhere('month', $month);
        $this->assertSame('0.00', (string) $distribution->pool_usd);
        $this->assertGreaterThan(0, $distribution->breakdown['gross_pool_usd']);
    }

    public function test_a_refund_after_the_payout_takes_the_money_back_from_the_creator(): void
    {
        [$reader, $creator, $book, $chapter] = $this->paidChapterFixture(['coin_price' => 20]);
        $earlier = now()->subMonthsNoOverflow(2);
        $earlierMonth = $earlier->format('Y-m');
        $this->subscriptionRevenue($reader, 'subscription_premium', 4.99, $earlier->copy()->startOfMonth()->addDays(3));
        $this->subscriptionRead($reader, $book, $chapter, 20, $earlierMonth);

        $this->artisan('charbook:creator-fund', ['month' => $earlierMonth])->assertSuccessful();

        $paid = CreatorWallet::firstWhere('user_id', $creator->id);
        $gems = (int) $paid->pending_coins;
        $carry = (int) $paid->earnings_carry_micro;
        $this->assertGreaterThan(0, $gems);
        $credit = CreatorCoinTransaction::where('idempotency_key', "fund:{$earlierMonth}:{$creator->id}")->firstOrFail();
        $this->assertTrue($credit->available_at->greaterThan(now()->addDays(34)));

        $this->subscriptionReversal($reader, 499, now());
        $this->artisan('charbook:creator-fund', ['month' => now()->subMonthNoOverflow()->format('Y-m')])->assertSuccessful();

        $after = CreatorWallet::firstWhere('user_id', $creator->id);
        $this->assertSame(0, (int) $after->pending_coins);
        $this->assertSame(0, (int) $after->available_coins);
        $this->assertSame($carry, (int) $after->earnings_carry_micro);
        $this->assertSame(1, CreatorCoinTransaction::where('creator_id', $creator->id)->where('source', 'clawback')->count());
        $this->assertSame($gems * 10_000, CreatorFundReversal::firstOrFail()->clawed_micro_usd);

        $this->artisan('charbook:creator-fund', ['month' => now()->subMonthNoOverflow()->format('Y-m')])->assertSuccessful();
        $this->assertSame(1, CreatorFundReversal::count());
    }

    private function subscriptionReversal(User $subscriber, int $cents, \DateTimeInterface $at): void
    {
        $event = RevenueEvent::create([
            'category' => 'other',
            'gross_usd' => -round($cents / 100, 2),
            'platform_usd' => -round($cents / 100, 2),
            'user_id' => $subscriber->id,
            'meta' => [
                'charbook_user_id' => (string) $subscriber->id,
                'purchased_coins' => 0,
                'currency' => 'usd',
                'type' => 'refund',
                'applied_amount_cents' => $cents,
                'total_applied_cents' => $cents,
                'original_amount_cents' => $cents,
            ],
        ]);
        $event->forceFill(['created_at' => $at])->save();
    }

    private function subscriptionRevenue(User $subscriber, string $category, float $gross, ?\DateTimeInterface $at = null): void
    {
        $event = RevenueEvent::create([
            'category' => $category,
            'gross_usd' => $gross,
            'platform_usd' => $gross,
            'user_id' => $subscriber->id,
        ]);
        $event->forceFill(['created_at' => $at ?? now()->subMonthNoOverflow()->startOfMonth()->addDays(3)])->save();
    }

    private function subscriptionRead(User $subscriber, Book $book, ?Chapter $chapter, int $weight, string $month): void
    {
        SubscriptionRead::forceCreate([
            'user_id' => $subscriber->id,
            'book_id' => $book->id,
            'chapter_id' => $chapter?->id,
            'creator_id' => $book->creator_id,
            'period' => $month,
            'content_key' => $chapter ? 'c:'.$chapter->id : 'w:'.$book->id,
            'weight_coins' => $weight,
            'plan' => 'premium',
        ]);
    }

    public function test_secure_file_routes_return_json_401_and_require_access(): void
    {
        [, , $book] = $this->paidChapterFixture(['coin_price' => 10]);
        $book->update([
            'access_type' => 'premium',
            'file_path' => 'books/protected.epub',
            'file_type' => 'epub',
        ]);

        $this->getJson("/api/books/{$book->slug}/secure-file")
            ->assertUnauthorized()
            ->assertJsonStructure(['message']);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/books/{$book->slug}/secure-file")
            ->assertForbidden()
            ->assertJsonStructure(['message']);
    }

    private function paidChapterFixture(array $chapterOverrides = []): array
    {
        $reader = User::factory()->create();
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $author = Author::create(['name' => 'QA Author']);

        $book = Book::create([
            'title' => 'QA Monetization Book',
            'description' => 'Fixture book for monetization tests.',
            'author_id' => $author->id,
            'creator_id' => $creator->id,
            'access_type' => 'premium',
            'language' => 'es',
            'is_published' => true,
            'work_format' => 'serie',
            'monetization' => [
                'free_chapters' => 0,
                'packs' => [3, 5, 10],
                'pack_discount_pct' => ['3' => 5],
            ],
            'in_unlimited_catalog' => (bool) ($chapterOverrides['in_unlimited_catalog'] ?? false),
        ]);

        $chapter = Chapter::create(array_merge([
            'book_id' => $book->id,
            'number' => 1,
            'title' => 'QA Chapter',
            'body' => 'Body',
            'position' => 1,
            'is_published' => true,
            'coin_price' => 10,
            'early_access_until' => null,
        ], array_diff_key($chapterOverrides, ['in_unlimited_catalog' => true])));

        return [$reader, $creator, $book->fresh(), $chapter->fresh()];
    }
}

/**
 * Doble del HttpClient del SDK para el checkout de monedas.
 *
 * Sin él, resolver el PaymentIntent intentaría una llamada REAL a Stripe. Antes eso
 * se tragaba como «charge pendiente»; ahora un fallo de la API se propaga, así que el
 * doble es obligatorio para ejercer el camino feliz.
 */
final class MonetizationIntentStubHttpClient implements ClientInterface
{
    /** ÚNICO PaymentIntent que este test espera resolver. */
    public const EXPECTED_INTENT = 'pi_qa_coin_package';

    /** @var list<string> Llamadas atendidas, para poder afirmar sobre ellas. */
    public array $calls = [];

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $verb = strtoupper((string) $method);
        $path = (string) (parse_url((string) $absUrl, PHP_URL_PATH) ?? '');
        $this->calls[] = "{$verb} {$path}";

        // FAIL-CLOSED. Este doble NO tiene respuesta genérica ni salida a red: solo
        // conoce el único endpoint que el test necesita. Cualquier otro método, ruta,
        // identificador o payload revienta la prueba en el acto, en lugar de devolver
        // un `{"id":"obj_qa","object":"object"}` que enmascararía una llamada real o
        // un cambio de comportamiento del servicio.
        if ($verb !== 'GET') {
            throw new \RuntimeException("Doble HTTP: método inesperado {$verb} sobre {$path}.");
        }

        if ($path !== '/v1/payment_intents/'.self::EXPECTED_INTENT) {
            throw new \RuntimeException("Doble HTTP: ruta inesperada {$verb} {$path}.");
        }

        if (! empty($params)) {
            throw new \RuntimeException('Doble HTTP: no se esperaban parámetros al recuperar el PaymentIntent.');
        }

        // Forma REALISTA de un PaymentIntent liquidado.
        return [json_encode([
            'id' => self::EXPECTED_INTENT,
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'currency' => 'usd',
            'amount' => 199,
            'amount_received' => 199,
            'latest_charge' => 'ch_qa_coin_package',
        ]), 200, []];
    }
}
