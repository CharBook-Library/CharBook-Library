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
use App\Services\StripeService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Exception\RateLimitException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Compra de CharCoins: snapshot inmutable y cumplimiento.
 *
 * AUDITORÍA PREVIA: antes no existía NINGUNA columna que guardara `charge_id` ni
 * `payment_intent_id`; la única huella local era `revenue_events.stripe_object_id` con
 * el id de la Checkout Session, y las monedas se recalculaban desde `coin_packages`,
 * un catálogo editable.
 *
 * El doble del HttpClient ENRUTA POR ENDPOINT: cada ruta de la API devuelve el tipo de
 * objeto que devuelve Stripe de verdad (Checkout Session, PaymentIntent, Charge,
 * BalanceTransaction). Una Checkout Session NO tiene `latest_charge`: su charge se
 * resuelve Session → payment_intent → PaymentIntent.latest_charge.
 *
 * NINGUNA prueba de este archivo demuestra concurrencia de PostgreSQL: todas son
 * secuenciales y deterministas.
 */
class StripeCoinPurchaseSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    private StripeEndpointRouterStub $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::create(2026, 8, 4, 12, 0, 0, 'UTC');
        Carbon::setTestNow($this->now);
        Config::set('services.stripe.secret', 'sk_test_coin_purchase');
        Config::set('services.stripe.webhook_secret', null);

        $this->stripe = new StripeEndpointRouterStub;
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function buyer(int $balance = 0): array
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        Wallet::create(['user_id' => $user->id, 'premium_balance' => $balance, 'reward_balance' => 0]);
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

    /**
     * FLUJO REAL: crea la Checkout Session con el servicio (que congela el snapshot) y
     * devuelve la sesión tal y como la vería el webhook.
     */
    private function createSession(User $user, CoinPackage $package): array
    {
        app(StripeService::class)->checkoutCoinPackage($user, $package, 'https://ok', 'https://no');

        return $this->stripe->lastSession;
    }

    /** Evento de webhook a partir de una Checkout Session ya creada. */
    private function sessionEvent(
        array $session,
        string $type,
        string $eventId,
        string $paymentStatus = 'paid',
    ): Event {
        $session['payment_status'] = $paymentStatus;

        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => $type,
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => $session],
        ]);
    }

    private function webhook(Event $event): TestResponse
    {
        return $this->postJson('/api/webhooks/stripe', $event->toArray());
    }

    private function balance(User $user): int
    {
        return (int) Wallet::firstWhere('user_id', $user->id)->premium_balance;
    }

    // ═══════════════ Stubs realistas ═══════════════

    public function test_each_stripe_endpoint_returns_its_own_object_type(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $this->assertSame('checkout.session', $session['object']);
        $this->assertArrayNotHasKey('latest_charge', $session, 'Una Checkout Session no tiene latest_charge.');
        $this->assertArrayHasKey('payment_intent', $session);

        $client = app(StripeService::class);
        $intent = (new \ReflectionMethod($client, 'stripe'))->invoke($client)->paymentIntents->retrieve('pi_qa');
        $this->assertSame('payment_intent', $intent->object);
        $this->assertSame('ch_qa', $intent->latest_charge, 'El charge vive en el PaymentIntent.');

        $charge = (new \ReflectionMethod($client, 'stripe'))->invoke($client)->charges->retrieve('ch_qa');
        $this->assertSame('charge', $charge->object);
        $this->assertSame('txn_qa', $charge->balance_transaction);

        $txn = (new \ReflectionMethod($client, 'stripe'))->invoke($client)
            ->balanceTransactions->retrieve('txn_qa');
        $this->assertSame('balance_transaction', $txn->object);
    }

    /**
     * El router solo atiende coincidencias EXACTAS de método, path, id, query y
     * parámetros. Antes usaba `str_starts_with`, así que aceptaba familias enteras de
     * URLs —incluidos sufijos como `/pi_qa/garbage`— y podía enmascarar una llamada
     * nueva del servicio o una salida a red real.
     *
     * @dataProvider unauthorisedRouterCalls
     */
    public function test_the_endpoint_router_rejects_unauthorised_calls(string $method, string $url, array $params): void
    {
        $router = new StripeEndpointRouterStub;

        try {
            $router->request($method, $url, [], $params, false);
            $this->fail("El router debía rechazar {$method} {$url}.");
        } catch (\RuntimeException $e) {
            // La excepción explica método, URL y parámetros recibidos.
            $this->assertStringContainsString('Método recibido: '.strtoupper($method), $e->getMessage());
            $this->assertStringContainsString('URL recibida: '.$url, $e->getMessage());
            $this->assertStringContainsString('Parámetros recibidos:', $e->getMessage());
        }
    }

    public static function unauthorisedRouterCalls(): array
    {
        $api = 'https://api.stripe.com';
        $intent = $api.'/v1/payment_intents/'.StripeEndpointRouterStub::INTENT_ID;

        return [
            // Origen: esquema, host, puerto, credenciales y fragmento.
            'host evil.example' => ['get', 'https://evil.example/v1/payment_intents/pi_qa', []],
            'subdominio api.stripe.com.evil.example' => ['get', 'https://api.stripe.com.evil.example/v1/payment_intents/pi_qa', []],
            'host stripe.com a secas' => ['get', 'https://stripe.com/v1/payment_intents/pi_qa', []],
            'esquema http' => ['get', 'http://api.stripe.com/v1/payment_intents/pi_qa', []],
            'puerto inesperado' => ['get', 'https://api.stripe.com:444/v1/payment_intents/pi_qa', []],
            'URL sin host' => ['get', 'https:///v1/payment_intents/pi_qa', []],
            'URL relativa' => ['get', '/v1/payment_intents/pi_qa', []],
            'credenciales embebidas' => ['get', 'https://user:clave@api.stripe.com/v1/payment_intents/pi_qa', []],
            'fragmento inesperado' => ['get', $intent.'#frag', []],
            'query inesperada' => ['get', $intent.'?expand[]=latest_charge', []],

            // Método, path e identificadores.
            'POST con sufijo de basura' => ['post', $api.'/v1/payment_intents/pi_wrong/garbage', []],
            'GET cuando se esperaba POST (sessions)' => ['get', $api.'/v1/checkout/sessions', []],
            'GET cuando se esperaba POST (customers)' => ['get', $api.'/v1/customers', []],
            'POST cuando se esperaba GET (intent)' => ['post', $intent, []],
            'PaymentIntent ID incorrecto' => ['get', $api.'/v1/payment_intents/pi_otro', []],
            'Charge ID incorrecto' => ['get', $api.'/v1/charges/ch_otro', []],
            'BalanceTransaction ID incorrecto' => ['get', $api.'/v1/balance_transactions/txn_otro', []],
            'Session ID incorrecto en expire' => ['post', $api.'/v1/checkout/sessions/cs_otro/expire', []],
            'sufijo adicional en charges' => ['get', $api.'/v1/charges/'.StripeEndpointRouterStub::CHARGE_ID.'/refunds', []],
            'payload inesperado en GET' => ['get', $intent, ['expand' => ['latest_charge']]],
            'raíz conocida sin ruta reconocida' => ['get', $api.'/v1/payment_intents', []],
            'endpoint desconocido' => ['post', $api.'/v1/transfers', []],

            // Payload de /v1/customers.
            'customer vacío' => ['post', $api.'/v1/customers', []],
            'customer_extra' => ['post', $api.'/v1/customers', self::customerPayload(['nickname' => 'x'])],
            'customer sin name' => ['post', $api.'/v1/customers', self::customerPayload(drop: ['name'])],
            'customer con tipo incorrecto' => ['post', $api.'/v1/customers', self::customerPayload(['email' => 42])],
            'customer con metadata extra' => ['post', $api.'/v1/customers', self::customerPayload(['metadata' => ['charbook_user_id' => 1, 'ref' => 'x']])],

            // Payload de /v1/checkout/sessions.
            'session vacía' => ['post', $api.'/v1/checkout/sessions', []],
            'session_extra' => ['post', $api.'/v1/checkout/sessions', self::sessionPayload(['coupon' => 'FREE'])],
            'session con metadata extra' => ['post', $api.'/v1/checkout/sessions', self::sessionPayloadWithMetadata(['inyectado' => 'sí'])],
            'session con line_item adicional' => ['post', $api.'/v1/checkout/sessions', self::sessionPayloadWithExtraLineItem()],
            'session con clave extra en line_items' => ['post', $api.'/v1/checkout/sessions', self::sessionPayloadWithLineItemKey(['adjustable_quantity' => true])],
            'session con mode incorrecto' => ['post', $api.'/v1/checkout/sessions', self::sessionPayload(['mode' => 'subscription'])],
            'session con unit_amount string' => ['post', $api.'/v1/checkout/sessions', self::sessionPayloadWithLineItemKey(['price_data' => ['currency' => 'usd', 'unit_amount' => '199', 'product_data' => ['name' => 'x']]])],
            'session sin cancel_url' => ['post', $api.'/v1/checkout/sessions', self::sessionPayload(drop: ['cancel_url'])],
            'session con metadata desalineada' => ['post', $api.'/v1/checkout/sessions', self::sessionPayloadWithDivergentIntentMetadata()],
        ];
    }

    // ── Payloads legítimos de referencia, para derivar variantes corruptas ──

    /**
     * @param  array<string,mixed>  $overrides
     * @param  list<string>  $drop
     * @return array<string,mixed>
     */
    private static function customerPayload(array $overrides = [], array $drop = []): array
    {
        $payload = [
            'email' => 'comprador@example.test',
            'name' => 'Comprador QA',
            'metadata' => ['charbook_user_id' => 7],
        ];

        return array_diff_key(array_replace($payload, $overrides), array_flip($drop));
    }

    /** @return array<string,mixed> */
    private static function snapshotMetadata(): array
    {
        return [
            'kind' => 'coin_package',
            'charbook_user_id' => 7,
            'package_id' => 3,
            'base_coins' => 100,
            'bonus_coins' => 20,
            'total_coins' => 120,
            'amount_cents' => 199,
            'currency' => 'usd',
        ];
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @param  list<string>  $drop
     * @return array<string,mixed>
     */
    private static function sessionPayload(array $overrides = [], array $drop = []): array
    {
        $meta = self::snapshotMetadata();
        $payload = [
            'mode' => 'payment',
            'customer' => 'cus_qa',
            'line_items' => [[
                'price_data' => [
                    'currency' => 'usd',
                    'unit_amount' => 199,
                    'product_data' => ['name' => 'CharCoins · Pack QA'],
                ],
                'quantity' => 1,
            ]],
            'success_url' => 'https://ok',
            'cancel_url' => 'https://no',
            'metadata' => $meta,
            'payment_intent_data' => ['metadata' => $meta],
        ];

        return array_diff_key(array_replace($payload, $overrides), array_flip($drop));
    }

    /**
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private static function sessionPayloadWithMetadata(array $extra): array
    {
        $meta = array_replace(self::snapshotMetadata(), $extra);

        return self::sessionPayload(['metadata' => $meta, 'payment_intent_data' => ['metadata' => $meta]]);
    }

    /** @return array<string,mixed> */
    private static function sessionPayloadWithExtraLineItem(): array
    {
        $payload = self::sessionPayload();
        $payload['line_items'][] = $payload['line_items'][0];

        return $payload;
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private static function sessionPayloadWithLineItemKey(array $overrides): array
    {
        $payload = self::sessionPayload();
        $payload['line_items'][0] = array_replace($payload['line_items'][0], $overrides);

        return $payload;
    }

    /** El snapshot debe viajar idéntico por los dos caminos; aquí se desalinea a mano. */
    private static function sessionPayloadWithDivergentIntentMetadata(): array
    {
        $payload = self::sessionPayload();
        $payload['payment_intent_data']['metadata']['total_coins'] = 999;

        return $payload;
    }

    public function test_the_endpoint_router_answers_each_authorised_call(): void
    {
        $router = new StripeEndpointRouterStub;
        $api = 'https://api.stripe.com';

        [$intent] = $router->request('get', $api.'/v1/payment_intents/'.StripeEndpointRouterStub::INTENT_ID, [], [], false);
        $this->assertSame('payment_intent', json_decode($intent, true)['object']);

        [$charge] = $router->request('get', $api.'/v1/charges/'.StripeEndpointRouterStub::CHARGE_ID, [], [], false);
        $this->assertSame('charge', json_decode($charge, true)['object']);

        [$txn] = $router->request('get', $api.'/v1/balance_transactions/'.StripeEndpointRouterStub::BALANCE_TXN_ID, [], [], false);
        $this->assertSame('balance_transaction', json_decode($txn, true)['object']);

        [$customer] = $router->request('post', $api.'/v1/customers', [], self::customerPayload(), false);
        $this->assertSame('customer', json_decode($customer, true)['object']);

        [$session] = $router->request('post', $api.'/v1/checkout/sessions', [], self::sessionPayload(), false);
        $this->assertSame('checkout.session', json_decode($session, true)['object']);

        [$expired] = $router->request('post', $api.'/v1/checkout/sessions/'.StripeEndpointRouterStub::SESSION_ID.'/expire', [], [], false);
        $this->assertSame('expired', json_decode($expired, true)['status']);
    }

    /**
     * Las tres reproducciones que Codex señaló: antes devolvían HTTP 200 y ahora
     * revientan con un motivo explícito.
     */
    public function test_the_three_codex_reproductions_now_fail_closed(): void
    {
        $router = new StripeEndpointRouterStub;
        $api = 'https://api.stripe.com';

        $casos = [
            'wrong_host' => [
                fn () => $router->request('get', 'https://evil.example/v1/payment_intents/pi_qa', [], [], false),
                "host 'evil.example'",
            ],
            'customer_extra' => [
                fn () => $router->request('post', $api.'/v1/customers', [], self::customerPayload(['nickname' => 'x']), false),
                'claves no contempladas: nickname',
            ],
            'session_extra' => [
                fn () => $router->request('post', $api.'/v1/checkout/sessions', [], self::sessionPayload(['coupon' => 'FREE']), false),
                'claves no contempladas: coupon',
            ],
        ];

        foreach ($casos as $nombre => [$llamada, $fragmento]) {
            try {
                $llamada();
                $this->fail("El caso {$nombre} debía ser rechazado y devolvió respuesta.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($fragmento, $e->getMessage(), $nombre);
            }
        }

        // El host ajeno se rechaza ANTES de registrar nada; los otros dos llegan a
        // registrarse pero ninguno produce cuerpo: el doble jamás responde 200 a una
        // llamada fuera de contrato.
        $this->assertSame(['POST /v1/customers', 'POST /v1/checkout/sessions'], $router->calls);
    }

    // ═══════════════ Snapshot congelado al crear la sesión ═══════════════

    public function test_snapshot_is_frozen_when_the_session_is_created(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        // La fila existe ANTES de cualquier webhook, y sin monedas acreditadas.
        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $purchase->status);
        $this->assertNull($purchase->fulfilled_at);
        $this->assertSame(120, $purchase->total_coins);
        $this->assertSame(199, $purchase->original_amount_cents);
        $this->assertSame('usd', $purchase->currency);
        $this->assertSame($package->id, $purchase->original_coin_package_id);
        $this->assertSame(0, $this->balance($user), 'Nada acreditado antes de pagar.');

        // El snapshot viaja también en la metadata que escribimos nosotros.
        $this->assertSame('120', (string) $session['metadata']['total_coins']);
        $this->assertSame('199', (string) $session['metadata']['amount_cents']);
        $this->assertSame('usd', $session['metadata']['currency']);
    }

    public function test_editing_the_package_after_the_session_does_not_change_what_is_credited(): void
    {
        // Este es el motivo de congelar en la creación: entre la cotización y el
        // webhook, un administrador puede editar el paquete.
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $package->update(['coins' => 5000, 'bonus_coins' => 1000, 'price_usd' => 99.99]);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $this->assertSame(120, $this->balance($user), 'Se acredita lo cotizado, no lo que vale hoy.');
        $this->assertSame(120, StripeCoinPurchase::sole()->total_coins);
    }

    public function test_fulfilment_never_reads_the_coin_package_catalog(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $package->delete(); // el catálogo desaparece por completo

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $this->assertSame(120, $this->balance($user));
        $this->assertSame(120, StripeCoinPurchase::sole()->total_coins);
    }

    // ═══════════════ payment_status ═══════════════

    /**
     * `checkout.session.completed` llega con `payment_status = unpaid` en los métodos
     * de notificación diferida. Acreditar ahí entregaba monedas ANTES de cobrar.
     *
     * @dataProvider unpaidStatuses
     */
    public function test_unpaid_checkout_credits_nothing(string $status): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1', $status))->assertOk();

        $this->assertSame(0, $this->balance($user), 'Sin monedas.');
        $this->assertSame(0, RevenueEvent::count(), 'Sin RevenueEvent.');
        $this->assertSame(0, CoinTransaction::count(), 'Sin CoinTransaction.');
        $purchase = StripeCoinPurchase::sole();
        $this->assertNull($purchase->fulfilled_at);
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $purchase->status);
    }

    public static function unpaidStatuses(): array
    {
        return [
            'unpaid' => ['unpaid'],
            'sin payment_status' => [''],
            'valor inesperado' => ['processing'],
        ];
    }

    public function test_paid_checkout_credits_once(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $this->assertSame(120, $this->balance($user));
        $purchase = StripeCoinPurchase::sole();
        $this->assertNotNull($purchase->fulfilled_at);
        $this->assertSame(StripeCoinPurchase::STATUS_CONFIRMED, $purchase->status);
        $this->assertSame('ch_qa', $purchase->stripe_charge_id, 'Session → payment_intent → latest_charge.');
    }

    /**
     * `no_payment_required` es lo que Stripe usa cuando el total es CERO. Toda compra
     * de CharCoins tiene importe positivo (el checkout lo valida y el snapshot lo
     * congela), así que ese estado no puede corresponder a una compra legítima aquí:
     * no existe ningún caso documentado en CharBook y NO cumple.
     */
    public function test_no_payment_required_does_not_fulfil_a_positive_purchase(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1', 'no_payment_required'))
            ->assertOk();

        $this->assertSame(0, $this->balance($user), 'Sin monedas.');
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, CoinTransaction::count());
        $purchase = StripeCoinPurchase::sole();
        $this->assertNull($purchase->fulfilled_at);
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $purchase->status);
    }

    public function test_async_payment_succeeded_fulfils_the_pending_purchase(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        // (1) Sesión completada pero sin pagar: nada.
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1', 'unpaid'))->assertOk();
        $this->assertSame(0, $this->balance($user));

        // (2) El pago diferido se liquida: ahora sí.
        $this->webhook($this->sessionEvent($session, 'checkout.session.async_payment_succeeded', 'evt_2'))->assertOk();

        $this->assertSame(120, $this->balance($user));
        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(1, CoinTransaction::count());
        $purchase = StripeCoinPurchase::sole();
        $this->assertNotNull($purchase->fulfilled_at);
        $this->assertSame('ch_qa', $purchase->stripe_charge_id);
    }

    // ═══════════════ Cumplimiento exactamente una vez ═══════════════

    /**
     * Dos entregas de la MISMA sesión con Event IDs distintos no pueden crear dos
     * RevenueEvent positivos. La idempotencia del monedero no bastaba: la contabilidad
     * también debe ocurrir exactamente una vez.
     */
    public function test_redelivery_with_a_different_event_id_credits_and_books_once(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_2'))->assertOk();

        $this->assertSame(1, StripeCoinPurchase::count(), 'Un solo StripeCoinPurchase.');
        $this->assertSame(1, RevenueEvent::count(), 'Un solo RevenueEvent.');
        $this->assertSame(1, CoinTransaction::count(), 'Una sola CoinTransaction.');
        $this->assertSame(120, $this->balance($user), 'Un único crédito de wallet.');
    }

    public function test_completed_then_async_succeeded_credits_once(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();
        $this->webhook($this->sessionEvent($session, 'checkout.session.async_payment_succeeded', 'evt_2'))->assertOk();

        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(120, $this->balance($user));
    }

    // ═══════════════ Fallos de pago asíncrono ═══════════════

    /**
     * Solo `checkout.session.async_payment_failed` mata la SESIÓN (terminal). Un
     * `payment_intent.payment_failed` o `charge.failed` es el fallo de UN intento:
     * Stripe admite reintentar sobre el mismo PaymentIntent, así que deja la compra
     * en `payment_failed`, que todavía puede llegar a `paid`.
     *
     * @dataProvider paymentFailureSignals
     */
    public function test_payment_failure_leaves_the_documented_state(
        string $type, callable $objectFactory, string $expectedStatus
    ): void {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1', 'unpaid'))->assertOk();

        $this->webhook(Event::constructFrom([
            'id' => 'evt_fail', 'object' => 'event', 'type' => $type,
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => $objectFactory($session)],
        ]))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame($expectedStatus, $purchase->status);
        $this->assertNotNull($purchase->failed_at);
        $this->assertNull($purchase->fulfilled_at, 'Nunca se marcó como cumplida.');
        $this->assertSame(0, $this->balance($user), 'Sin monedero.');
        $this->assertSame(0, RevenueEvent::count(), 'Sin RevenueEvent positivo.');
        $this->assertSame(0, CoinTransaction::count(), 'Sin CoinTransaction.');
        $this->assertSame(0, CreatorCoinTransaction::count(), 'Sin Creator Ledger.');
    }

    public static function paymentFailureSignals(): array
    {
        return [
            'async_payment_failed → failed (terminal)' => [
                'checkout.session.async_payment_failed',
                fn (array $s) => $s + ['payment_status' => 'unpaid'],
                StripeCoinPurchase::STATUS_FAILED,
            ],
            'payment_intent.payment_failed → payment_failed (reintentable)' => [
                'payment_intent.payment_failed',
                fn (array $s) => ['id' => 'pi_qa', 'object' => 'payment_intent', 'currency' => 'usd', 'failure_code' => 'card_declined'],
                StripeCoinPurchase::STATUS_PAYMENT_FAILED,
            ],
            'charge.failed → payment_failed (reintentable)' => [
                'charge.failed',
                fn (array $s) => ['id' => 'ch_qa', 'object' => 'charge', 'currency' => 'usd', 'payment_intent' => 'pi_qa', 'failure_code' => 'do_not_honor'],
                StripeCoinPurchase::STATUS_PAYMENT_FAILED,
            ],
        ];
    }

    public function test_repeated_attempt_failures_stay_retryable(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        foreach (['evt_f1', 'evt_f2', 'evt_f3'] as $eventId) {
            $this->webhook(Event::constructFrom([
                'id' => $eventId, 'object' => 'event', 'type' => 'payment_intent.payment_failed',
                'created' => $this->now->getTimestamp(),
                'data' => ['object' => ['id' => 'pi_qa', 'object' => 'payment_intent', 'failure_code' => 'card_declined']],
            ]))->assertOk();
        }

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_PAYMENT_FAILED, $purchase->status);
        $this->assertTrue($purchase->isRetryable());
        $this->assertSame(0, $this->balance($user));
    }

    public function test_a_failed_attempt_can_still_be_paid_afterwards(): void
    {
        // Fallo de intento → el cliente reintenta con otra tarjeta → se cumple.
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $this->webhook(Event::constructFrom([
            'id' => 'evt_fail', 'object' => 'event', 'type' => 'payment_intent.payment_failed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => ['id' => 'pi_qa', 'object' => 'payment_intent', 'failure_code' => 'card_declined']],
        ]))->assertOk();
        $this->assertSame(StripeCoinPurchase::STATUS_PAYMENT_FAILED, StripeCoinPurchase::sole()->status);

        $this->webhook($this->sessionEvent($session, 'checkout.session.async_payment_succeeded', 'evt_ok'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_CONFIRMED, $purchase->status);
        $this->assertNotNull($purchase->fulfilled_at);
        $this->assertSame(120, $this->balance($user));
        $this->assertSame(1, RevenueEvent::count(), 'Un solo cumplimiento.');
    }

    public function test_a_definitively_failed_session_is_not_credited_by_a_later_redelivery(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1', 'unpaid'))->assertOk();

        $this->webhook(Event::constructFrom([
            'id' => 'evt_fail', 'object' => 'event', 'type' => 'checkout.session.async_payment_failed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => $session + ['payment_status' => 'unpaid']],
        ]))->assertOk();

        // Reentrega tardía de una sesión "pagada" sobre una sesión definitivamente
        // muerta: NO se acredita sin una transición permitida y documentada.
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_late'))->assertStatus(500);

        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(StripeCoinPurchase::STATUS_FAILED, StripeCoinPurchase::sole()->status);
    }

    public function test_a_failure_after_a_retry_success_does_not_duplicate_anything(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_ok'))->assertOk();

        // Llega tarde el fallo del intento anterior.
        $this->webhook(Event::constructFrom([
            'id' => 'evt_fail', 'object' => 'event', 'type' => 'payment_intent.payment_failed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => ['id' => 'pi_qa', 'object' => 'payment_intent', 'failure_code' => 'card_declined']],
        ]))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_CONFIRMED, $purchase->status, 'No se degrada.');
        $this->assertNull($purchase->failed_at);
        $this->assertSame(120, $this->balance($user));
        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(1, CoinTransaction::count());
    }

    // ═══════════════ Importe: validación estricta ═══════════════

    /**
     * `amount_total` debe existir, ser un ENTERO real y coincidir exactamente con lo
     * cotizado. Antes solo se comparaba dentro de `if ($amountTotal > 0)`, así que un
     * importe ausente, cero o no entero se colaba sin comparación alguna.
     *
     * @dataProvider invalidAmounts
     */
    public function test_invalid_amount_total_never_fulfils(mixed $amount): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $session['amount_total'] = $amount;

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_amt'))->assertStatus(500);

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $purchase->status, 'Estado intacto.');
        $this->assertNull($purchase->fulfilled_at, 'Sin fulfilled_at.');
        $this->assertNull($purchase->stripe_charge_id, 'Sin fijar Charge.');
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, CoinTransaction::count());
        $this->assertSame(0, $this->balance($user), 'Wallet intacta.');
    }

    public static function invalidAmounts(): array
    {
        // Solo valores que el transporte JSON preserva tal cual. Los tipos que el
        // round-trip JSON normaliza (float sin decimales, array, objeto) se comprueban
        // directamente contra el validador en `test_amount_validator_rejects_every_non_integer`.
        return [
            'null' => [null],
            'cero' => [0],
            'negativo' => [-199],
            'string numérico' => ['199'],
            'boolean' => [true],
            'superior al snapshot' => [200],
            'inferior al snapshot' => [198],
        ];
    }

    /**
     * Validación de tipo a nivel de unidad: `amount_total` debe ser un ENTERO real.
     * Aquí entran los valores que el transporte JSON no puede transmitir sin
     * normalizar (199.0 se serializa como 199, y arrays/objetos no son escalares).
     *
     * @dataProvider nonIntegerAmounts
     */
    public function test_amount_validator_rejects_every_non_integer(mixed $amount): void
    {
        $service = app(StripeService::class);
        $assert = new \ReflectionMethod($service, 'assertQuotedAmount');

        $this->expectException(\Throwable::class);
        $assert->invoke($service, $amount, 199, 'evt_unit');
    }

    public static function nonIntegerAmounts(): array
    {
        return [
            'null' => [null],
            'float exacto' => [199.0],
            'float con decimales' => [199.5],
            'string numérico' => ['199'],
            'string vacío' => [''],
            'true' => [true],
            'false' => [false],
            'array' => [[199]],
            'objeto' => [(object) ['amount' => 199]],
            'cero' => [0],
            'negativo' => [-199],
            'entero distinto' => [200],
        ];
    }

    public function test_amount_validator_accepts_only_the_exact_quoted_integer(): void
    {
        $service = app(StripeService::class);
        $assert = new \ReflectionMethod($service, 'assertQuotedAmount');

        $assert->invoke($service, 199, 199, 'evt_unit'); // no lanza
        $this->assertTrue(true, 'El entero exacto es el único aceptado.');
    }

    public function test_missing_amount_total_key_never_fulfils(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        unset($session['amount_total']); // la clave ni siquiera existe

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_amt'))->assertStatus(500);

        $this->assertNull(StripeCoinPurchase::sole()->fulfilled_at);
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, $this->balance($user));
    }

    public function test_a_valid_retry_after_an_invalid_amount_fulfils_exactly_once(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $bad = $session;
        $bad['amount_total'] = '199';
        $this->webhook($this->sessionEvent($bad, 'checkout.session.completed', 'evt_bad'))->assertStatus(500);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_good'))->assertOk();

        $this->assertSame(120, $this->balance($user));
        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(1, CoinTransaction::count());
    }

    // ═══════════════ Eventos de éxito fuera de orden ═══════════════

    private function intentSucceeded(string $eventId, string $charge = 'ch_qa'): Event
    {
        return Event::constructFrom([
            'id' => $eventId, 'object' => 'event', 'type' => 'payment_intent.succeeded',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => ['id' => 'pi_qa', 'object' => 'payment_intent', 'currency' => 'usd', 'latest_charge' => $charge]],
        ]);
    }

    private function chargeSucceeded(string $eventId, string $charge = 'ch_qa'): Event
    {
        return Event::constructFrom([
            'id' => $eventId, 'object' => 'event', 'type' => 'charge.succeeded',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => ['id' => $charge, 'object' => 'charge', 'currency' => 'usd', 'payment_intent' => 'pi_qa']],
        ]);
    }

    /**
     * Una señal de Charge/PaymentIntent es una ASOCIACIÓN autoritativa: puede fijar la
     * referencia write-once, pero NO acredita ni marca `confirmed` una compra que
     * todavía no se ha cumplido. Antes, esa señal llegando primero dejaba la compra en
     * `confirmed` sin monedas.
     *
     * @dataProvider outOfOrderSuccessFlows
     */
    public function test_out_of_order_success_events_fulfil_exactly_once(array $order): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        foreach ($order as $i => $step) {
            $event = match ($step) {
                'completed' => $this->sessionEvent($session, 'checkout.session.completed', "evt_{$i}"),
                'async' => $this->sessionEvent($session, 'checkout.session.async_payment_succeeded', "evt_{$i}"),
                'intent' => $this->intentSucceeded("evt_{$i}"),
                'charge' => $this->chargeSucceeded("evt_{$i}"),
            };
            $this->webhook($event)->assertOk();

            // Tras una señal autoritativa TEMPRANA la compra no puede quedar cumplida.
            if ($i === 0 && in_array($step, ['intent', 'charge'], true)) {
                $early = StripeCoinPurchase::sole();
                $this->assertNull($early->fulfilled_at, 'Una señal autoritativa no cumple por sí sola.');
                $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $early->status);
                $this->assertSame('ch_qa', $early->stripe_charge_id, 'Pero sí fija la referencia write-once.');
                $this->assertSame(0, $this->balance($user), 'Y no acredita monedas.');
            }
        }

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(1, StripeCoinPurchase::count());
        $this->assertSame(1, RevenueEvent::count(), 'Un RevenueEvent positivo.');
        $this->assertSame(1, CoinTransaction::count(), 'Una CoinTransaction.');
        $this->assertSame(120, $this->balance($user), 'Un único crédito.');
        $this->assertNotNull($purchase->fulfilled_at);
        $this->assertSame('ch_qa', $purchase->stripe_charge_id);
        $this->assertSame(StripeCoinPurchase::STATUS_CONFIRMED, $purchase->status, 'confirmed con Charge conocido.');
    }

    public static function outOfOrderSuccessFlows(): array
    {
        return [
            'A: intent → completed' => [['intent', 'completed']],
            'B: charge → completed' => [['charge', 'completed']],
            'C: completed → intent' => [['completed', 'intent']],
            'D: completed → charge' => [['completed', 'charge']],
            'E: async → señales repetidas' => [['async', 'intent', 'charge', 'intent']],
        ];
    }

    public function test_fulfilment_without_charge_stays_pending_charge(): void
    {
        // El PaymentIntent existe pero aún no tiene charge: se cumple igualmente y
        // queda `pending_charge`, no `confirmed`.
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->stripe->latestCharge = null;

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertNotNull($purchase->fulfilled_at, 'Cumplida…');
        $this->assertNull($purchase->stripe_charge_id);
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_CHARGE, $purchase->status, '…pero sin Charge.');
        $this->assertSame(120, $this->balance($user));

        // Y una señal posterior la promueve a `confirmed` sin re-acreditar.
        $this->webhook($this->chargeSucceeded('evt_2'))->assertOk();

        $purchase = StripeCoinPurchase::sole()->fresh();
        $this->assertSame(StripeCoinPurchase::STATUS_CONFIRMED, $purchase->status);
        $this->assertSame('ch_qa', $purchase->stripe_charge_id);
        $this->assertSame(120, $this->balance($user), 'Sin doble crédito.');
        $this->assertSame(1, RevenueEvent::count());
    }

    // ═══════════════ Serialización pago vs fallo (control de flujo determinista) ═══════════════

    /**
     * Simulación DETERMINISTA del control de flujo: se muta la fila justo después de la
     * lectura bloqueada, como haría otro worker que hubiese confirmado antes. Lo que se
     * comprueba es que el compare-and-set converge a un único resultado válido.
     *
     * NO es concurrencia real de PostgreSQL: SQLite no emite FOR UPDATE ni reproduce
     * carreras.
     */
    private function mutateOnLockedRead(callable $mutation, int $onNthRead = 1): void
    {
        $seen = 0;
        DB::listen(function ($query) use ($mutation, $onNthRead, &$seen): void {
            if (! str_contains($query->sql, 'select * from "stripe_coin_purchases"')
                || ! str_contains($query->sql, 'limit 1')) {
                return;
            }
            $seen++;
            if ($seen === $onNthRead) {
                $mutation();
            }
        });
    }

    public function test_success_converges_when_the_row_turns_failed_under_the_lock(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $id = StripeCoinPurchase::sole()->id;

        // La 2.ª lectura es la del LOCK dentro del reclamo (la 1.ª es la del snapshot):
        // así la decisión se toma con datos ya obsoletos y solo el compare-and-set
        // puede salvarla.
        $this->mutateOnLockedRead(function () use ($id) {
            DB::table('stripe_coin_purchases')->where('id', $id)
                ->where('status', StripeCoinPurchase::STATUS_PENDING_PAYMENT)
                ->update(['status' => StripeCoinPurchase::STATUS_FAILED, 'failed_at' => now()]);
        }, onNthRead: 2);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_race'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_FAILED, $purchase->status, 'El estado terminal gana.');
        $this->assertNull($purchase->fulfilled_at, 'El éxito no sobrescribe un failed terminal.');
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, $this->balance($user));
    }

    public function test_failure_converges_when_the_row_turns_fulfilled_under_the_lock(): void
    {
        [$user, $package] = $this->buyer();
        $this->createSession($user, $package);
        $id = StripeCoinPurchase::sole()->id;

        $this->mutateOnLockedRead(function () use ($id) {
            DB::table('stripe_coin_purchases')->where('id', $id)
                ->whereNull('fulfilled_at')
                ->update([
                    'fulfilled_at' => now(),
                    'status' => StripeCoinPurchase::STATUS_CONFIRMED,
                    'stripe_charge_id' => 'ch_qa',
                ]);
        });

        $this->webhook(Event::constructFrom([
            'id' => 'evt_fail_race', 'object' => 'event', 'type' => 'payment_intent.payment_failed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => ['id' => 'pi_qa', 'object' => 'payment_intent', 'failure_code' => 'card_declined']],
        ]))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_CONFIRMED, $purchase->status, 'No se degrada lo cumplido.');
        $this->assertNotNull($purchase->fulfilled_at);
        $this->assertNull($purchase->failed_at);
    }

    public function test_two_successes_credit_once(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_a'))->assertOk();
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_b'))->assertOk();

        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(1, CoinTransaction::count());
        $this->assertSame(120, $this->balance($user));
    }

    public function test_two_terminal_failures_converge_to_one_state(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        foreach (['evt_f1', 'evt_f2'] as $eventId) {
            $this->webhook(Event::constructFrom([
                'id' => $eventId, 'object' => 'event', 'type' => 'checkout.session.async_payment_failed',
                'created' => $this->now->getTimestamp(),
                'data' => ['object' => $session + ['payment_status' => 'unpaid']],
            ]))->assertOk();
        }

        $this->assertSame(StripeCoinPurchase::STATUS_FAILED, StripeCoinPurchase::sole()->status);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
    }

    // ═══════════════ Metadata ausente o contradictoria ═══════════════

    public function test_missing_metadata_does_not_abandon_a_paid_purchase(): void
    {
        // La fila local identifica al propietario: sin metadata NO se abandona una
        // compra ya pagada con un 200 silencioso.
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $session['metadata'] = [];

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_nometa'))->assertOk();

        $this->assertSame(120, $this->balance($user), 'Se acredita usando el snapshot local.');
        $this->assertSame(1, RevenueEvent::count());
        $this->assertNotNull(StripeCoinPurchase::sole()->fulfilled_at);
    }

    /** @dataProvider contradictoryMetadata */
    public function test_metadata_contradicting_the_local_purchase_is_fail_closed(array $meta): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $session['metadata'] = array_merge($session['metadata'], $meta);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_meta'))->assertStatus(500);

        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertNull(StripeCoinPurchase::sole()->fulfilled_at);
    }

    public static function contradictoryMetadata(): array
    {
        return [
            'otro usuario' => [['charbook_user_id' => '999999']],
            'otro paquete' => [['package_id' => '424242']],
            'otro kind' => [['kind' => 'subscription']],
            'usuario no numérico' => [['charbook_user_id' => 'admin']],
        ];
    }

    // ═══════════════ Errores de Stripe ═══════════════

    public function test_stripe_api_errors_leave_the_purchase_pending_charge(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->stripe->intentFailure = new ApiConnectionException('timeout');

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_net'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertNotNull($purchase->fulfilled_at, 'Se acredita igualmente…');
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_CHARGE, $purchase->status, '…y queda pendiente de charge.');
        $this->assertSame(120, $this->balance($user));
    }

    /**
     * CASO TEMPORAL ACEPTABLE — el ÚNICO que deja `pending_charge`: el PaymentIntent se
     * recupera correctamente y su `latest_charge` todavía no existe. No interviene
     * ninguna excepción.
     */
    public function test_a_valid_intent_without_charge_yet_stays_pending_charge(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->stripe->latestCharge = null;

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_sin_charge'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_CHARGE, $purchase->status);
        $this->assertNull($purchase->stripe_charge_id);
        $this->assertSame(120, $this->balance($user), 'El pago está confirmado: las monedas sí se acreditan.');
    }

    /**
     * `authoritativeChargeOfIntent()` pide el PAYMENT INTENT, no el Charge. Por tanto
     * un 404 o un `resource_missing` significan que falta el PaymentIntent: cuenta
     * equivocada, entorno equivocado o identificador contradictorio. Eso se PROPAGA;
     * jamás se disfraza de «charge pendiente» con un 200 silencioso.
     *
     * @dataProvider suspiciousIntentFailures
     */
    public function test_a_missing_or_suspicious_payment_intent_propagates(\Throwable $failure): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->stripe->intentFailure = $failure;

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_pi'))
            ->assertStatus(500);

        $this->assertSame(0, $this->balance($user), 'Sin efectos financieros.');
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, CoinTransaction::count());
        $purchase = StripeCoinPurchase::sole();
        $this->assertNull($purchase->fulfilled_at);
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $purchase->status);
    }

    public static function suspiciousIntentFailures(): array
    {
        return [
            'PaymentIntent inexistente (404 resource_missing)' => [
                InvalidRequestException::factory('No such payment_intent', 404, null, null, null, 'resource_missing'),
            ],
            'resource_missing sin parámetro' => [
                InvalidRequestException::factory('No such resource', 404, null, null, null, 'resource_missing'),
            ],
            'resource_missing sobre otro parámetro' => [
                InvalidRequestException::factory('No such customer', 404, null, null, null, 'resource_missing'),
            ],
            'cuenta o entorno equivocado' => [
                InvalidRequestException::factory(
                    'No such payment_intent; a similar object exists in test mode', 404, null, null, null, 'resource_missing',
                ),
            ],
            'parámetro inválido (400)' => [
                InvalidRequestException::factory('Invalid string', 400, null, null, null, 'parameter_invalid_string'),
            ],
        ];
    }

    /**
     * IDENTIDAD OBLIGATORIA del PaymentIntent: el id devuelto debe existir y coincidir
     * EXACTAMENTE. Antes bastaba con «no ser distinto», así que un id ausente, null o
     * vacío se colaba y se decidía sobre un objeto anónimo.
     *
     * @dataProvider brokenIntentIdentities
     */
    public function test_a_payment_intent_without_matching_identity_propagates(array $overrides): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->stripe->intentOverrides = $overrides;

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_identity'))
            ->assertStatus(500);

        // Cero efectos y ninguna referencia persistida.
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, CoinTransaction::count());
        $purchase = StripeCoinPurchase::sole();
        $this->assertNull($purchase->fulfilled_at);
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $purchase->status);
        $this->assertNull($purchase->stripe_charge_id, 'No se persiste ninguna referencia de Charge.');
    }

    public static function brokenIntentIdentities(): array
    {
        return [
            'id distinto' => [['id' => 'pi_de_otro_comercio']],
            'id null' => [['id' => null]],
            'id ausente' => [['__unset_id' => true]],
            'id vacío' => [['id' => '']],
            'objeto inesperado' => [['object' => 'charge']],
            'objeto ausente' => [['__unset_object' => true]],
        ];
    }

    public function test_a_matching_payment_intent_with_a_charge_confirms(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_ok'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_CONFIRMED, $purchase->status);
        $this->assertSame('ch_qa', $purchase->stripe_charge_id);
        $this->assertSame(120, $this->balance($user));
    }

    /**
     * Un error de PROGRAMACIÓN no puede disfrazarse de "charge pendiente": se propaga.
     *
     * @dataProvider unexpectedFailures
     */
    public function test_unexpected_errors_propagate_instead_of_becoming_pending_charge(\Throwable $failure): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->stripe->intentFailure = $failure;

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_bug'))->assertStatus(500);

        $purchase = StripeCoinPurchase::sole();
        $this->assertNull($purchase->fulfilled_at, 'No se acredita sobre un bug.');
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $purchase->status);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
    }

    public static function unexpectedFailures(): array
    {
        return [
            // Errores de programación.
            'TypeError' => [new \TypeError('argumento inesperado')],
            'Error' => [new \Error('fallo del motor')],
            'RuntimeException' => [new \RuntimeException('bug interno')],
            // Credenciales, permisos, cuota y configuración: NO son «charge pendiente».
            'AuthenticationException' => [AuthenticationException::factory('clave inválida', 401)],
            'PermissionException' => [PermissionException::factory('sin permiso', 403)],
            'RateLimitException' => [RateLimitException::factory('demasiadas peticiones', 429)],
            'UnexpectedValueException' => [new UnexpectedValueException('respuesta inesperada')],
        ];
    }

    // ═══════════════ Snapshot local durable: fail-closed ═══════════════

    public function test_checkout_fails_when_the_local_snapshot_cannot_be_persisted(): void
    {
        // Stripe crea la Session pero el insert local falla: NO puede devolverse una
        // URL de pago utilizable, porque el cliente pagaría sin identidad local.
        //
        // El fallo se provoca de forma REAL: ya existe una compra con el mismo
        // PaymentIntent, así que el unique de esa columna rompe la inserción (y no se
        // silencia, porque el conflicto está dirigido a `stripe_checkout_session_id`).
        [$user, $package] = $this->buyer();
        $bloqueo = StripeCoinPurchase::create([
            'stripe_payment_intent_id' => 'pi_qa',
            'stripe_checkout_session_id' => 'cs_previa',
            'user_id' => $user->id,
            'coin_package_id' => $package->id,
            'original_coin_package_id' => $package->id,
            'original_amount_cents' => 199,
            'currency' => 'usd',
            'base_coins' => 100, 'bonus_coins' => 20, 'total_coins' => 120,
            'status' => StripeCoinPurchase::STATUS_PENDING_PAYMENT,
        ]);

        $thrown = null;
        try {
            app(StripeService::class)->checkoutCoinPackage($user, $package, 'https://ok', 'https://no');
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(\RuntimeException::class, $thrown, 'El checkout debe abortar sin snapshot.');
        $this->assertStringContainsString('No se pudo preparar la compra', $thrown->getMessage());

        $this->assertSame(1, StripeCoinPurchase::count(), 'Solo la fila previa; no se creó otra.');
        $this->assertSame($bloqueo->id, StripeCoinPurchase::sole()->id);
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, CoinTransaction::count());
        $this->assertSame(0, $this->balance($user));
        // La Session huérfana se expira FUERA de toda transacción.
        $this->assertContains('POST /v1/checkout/sessions/cs_qa/expire', $this->stripe->calls);
    }

    public function test_a_redelivery_cannot_rebuild_a_purchase_that_was_never_authorised(): void
    {
        // Sesión sin snapshot local (nunca autorizada localmente): una entrega del
        // webhook NO puede fabricar la compra desde la metadata.
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'premium_balance' => 0, 'reward_balance' => 0]);

        $forged = [
            'id' => 'cs_forjada', 'object' => 'checkout.session', 'amount_total' => 199,
            'currency' => 'usd', 'payment_intent' => 'pi_forjado',
            'metadata' => [
                'kind' => 'coin_package', 'charbook_user_id' => (string) $user->id, 'package_id' => '1',
                'base_coins' => '100', 'bonus_coins' => '20', 'total_coins' => '120',
                'amount_cents' => '199', 'currency' => 'usd',
            ],
        ];

        foreach (['evt_1', 'evt_2'] as $eventId) {
            $this->webhook($this->sessionEvent($forged, 'checkout.session.completed', $eventId))->assertStatus(500);
        }

        $this->assertSame(0, StripeCoinPurchase::count(), 'No se fabrica compra desde metadata.');
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, CoinTransaction::count());
        $this->assertSame(0, $this->balance($user));
    }

    // ═══════════════ Atomicidad del cumplimiento ═══════════════

    public function test_a_failure_after_claiming_fulfilment_rolls_the_claim_back(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);

        // Falla DESPUÉS de reclamar `fulfilled_at`, dentro de la misma transacción.
        RevenueEvent::creating(fn () => throw new \RuntimeException('ledger caído'));

        try {
            $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_boom'))
                ->assertStatus(500);
        } finally {
            RevenueEvent::flushEventListeners();
        }

        $purchase = StripeCoinPurchase::sole();
        $this->assertNull($purchase->fulfilled_at, 'El reclamo se revirtió con la transacción.');
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $purchase->status);
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, CoinTransaction::count());
        $this->assertSame(0, $this->balance($user), 'Wallet intacta.');

        // Y el reintento posterior cumple EXACTAMENTE una vez.
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_retry'))->assertOk();

        $this->assertSame(120, $this->balance($user));
        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(1, CoinTransaction::count());
        $this->assertNotNull(StripeCoinPurchase::sole()->fulfilled_at);
    }

    public function test_failure_after_fulfilment_does_not_downgrade_the_purchase(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $this->webhook(Event::constructFrom([
            'id' => 'evt_fail', 'object' => 'event', 'type' => 'charge.failed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => ['id' => 'ch_qa', 'object' => 'charge', 'payment_intent' => 'pi_qa']],
        ]))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_CONFIRMED, $purchase->status, 'Revertir es cosa de refund/dispute.');
        $this->assertNull($purchase->failed_at);
        $this->assertSame(120, $this->balance($user));
    }

    // ═══════════════ Moneda: política USD ═══════════════

    /** @dataProvider unsupportedCurrencies */
    public function test_non_usd_checkout_fails_closed(mixed $currency): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $session['currency'] = $currency;

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_cur'))->assertStatus(500);

        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, CoinTransaction::count());
        $this->assertNull(StripeCoinPurchase::sole()->fulfilled_at);
    }

    public static function unsupportedCurrencies(): array
    {
        return [
            'eur' => ['eur'],
            'mxn' => ['mxn'],
            'jpy' => ['jpy'],
            'ausente' => [null],
            'vacía' => [''],
            'formato inválido' => ['dollars'],
        ];
    }

    public function test_payment_intent_in_another_currency_fails_closed(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->stripe->intentCurrency = 'eur'; // el intent contradice a la sesión

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_mix'))->assertStatus(500);

        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_amount_mismatch_with_the_quote_fails_closed(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $session['amount_total'] = 999; // se cobró algo distinto de lo cotizado

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_amt'))->assertStatus(500);

        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
    }

    // ═══════════════ Suscripción ≠ compra de monedas ═══════════════

    public function test_subscription_metadata_alone_creates_no_coin_effects(): void
    {
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'premium_balance' => 0, 'reward_balance' => 0]);

        $this->webhook(Event::constructFrom([
            'id' => 'evt_sub', 'object' => 'event', 'type' => 'checkout.session.completed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'cs_sub', 'object' => 'checkout.session', 'amount_total' => 999,
                'currency' => 'usd', 'payment_status' => 'paid',
                // Sin `subscription`: la rama de suscripción no puede mutar nada…
                'metadata' => ['kind' => 'subscription', 'charbook_user_id' => (string) $user->id],
            ]],
        ]))->assertOk();

        // …y desde luego no entrega monedas ni crea una compra de CharCoins.
        $this->assertSame(0, StripeCoinPurchase::count());
        $this->assertSame(0, CoinTransaction::count());
        $this->assertSame(0, $this->balance($user));
    }

    // ═══════════════ Inmutabilidad ═══════════════

    /** @dataProvider immutableFields */
    public function test_a_fulfilled_purchase_cannot_change_its_financial_fields(string $field, mixed $value): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertTrue($purchase->isFulfilled());

        $this->expectException(\RuntimeException::class);
        $purchase->update([$field => $value]);
    }

    public static function immutableFields(): array
    {
        return [
            'user_id' => ['user_id', 999999],
            'original_coin_package_id' => ['original_coin_package_id', 4242],
            'original_amount_cents' => ['original_amount_cents', 1],
            'currency' => ['currency', 'eur'],
            'base_coins' => ['base_coins', 1],
            'bonus_coins' => ['bonus_coins', 1],
            'total_coins' => ['total_coins', 99999],
            'stripe_checkout_session_id' => ['stripe_checkout_session_id', 'cs_otra'],
            'stripe_payment_intent_id' => ['stripe_payment_intent_id', 'pi_otro'],
        ];
    }

    public function test_fulfilled_at_can_never_be_cleared_or_moved(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $this->assertTrue($purchase->isFulfilled());

        // Limpiarlo reabriría una compra ya acreditada a una segunda acreditación.
        try {
            $purchase->update(['fulfilled_at' => null]);
            $this->fail('`fulfilled_at` no puede volver a null.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ya fue cumplida', $e->getMessage());
        }

        // Ni moverse a otra fecha.
        $this->expectException(\RuntimeException::class);
        $purchase->fresh()->update(['fulfilled_at' => $this->now->copy()->addDay()]);
    }

    public function test_the_backfill_marker_cannot_be_written_through_eloquent(): void
    {
        [$user, $package] = $this->buyer();
        $this->createSession($user, $package);
        $purchase = StripeCoinPurchase::sole();

        // No es fillable: una asignación en masa lo ignora por completo.
        $purchase->fill(['fulfilment_backfill' => StripeCoinPurchase::BACKFILL_LEDGER]);
        $this->assertNull($purchase->fulfilment_backfill, 'No es asignable en masa.');

        // Y una asignación directa queda bloqueada por el guard.
        $purchase->fulfilment_backfill = StripeCoinPurchase::BACKFILL_LEDGER;
        $this->expectException(\RuntimeException::class);
        $purchase->save();
    }

    public function test_a_conflict_marker_cannot_be_upgraded_through_eloquent(): void
    {
        [$user, $package] = $this->buyer();
        $this->createSession($user, $package);
        $purchase = StripeCoinPurchase::sole();
        DB::table('stripe_coin_purchases')->where('id', $purchase->id)
            ->update(['fulfilment_backfill' => StripeCoinPurchase::BACKFILL_CONFLICT]);

        $fresh = $purchase->fresh();
        $fresh->fulfilment_backfill = StripeCoinPurchase::BACKFILL_LEDGER;

        $this->expectException(\RuntimeException::class);
        $fresh->save();
    }

    public function test_a_conflicted_purchase_refuses_fulfilment(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        DB::table('stripe_coin_purchases')->where('stripe_checkout_session_id', 'cs_qa')
            ->update(['fulfilment_backfill' => StripeCoinPurchase::BACKFILL_CONFLICT]);

        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertStatus(500);

        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertNull(StripeCoinPurchase::sole()->fulfilled_at);
    }

    // ═══════════════ async_payment_succeeded y metadata ═══════════════

    /**
     * El evento diferido tiene la MISMA fuente autoritativa que `completed`: la fila
     * local. Una metadata incompleta no puede abandonar una compra ya cobrada.
     *
     * @dataProvider incompleteAsyncMetadata
     */
    public function test_async_payment_succeeded_fulfils_with_incomplete_metadata(array $meta): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $session['metadata'] = $this->resolveMeta($meta, $user, $package);

        $this->webhook($this->sessionEvent($session, 'checkout.session.async_payment_succeeded', 'evt_a'))->assertOk();

        $this->assertSame(120, $this->balance($user), 'Se acredita con el snapshot local.');
        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(1, CoinTransaction::count());
        $this->assertNotNull(StripeCoinPurchase::sole()->fulfilled_at);
    }

    public static function incompleteAsyncMetadata(): array
    {
        return [
            'metadata completamente ausente' => [[]],
            'sin kind' => [['charbook_user_id' => '{user}', 'package_id' => '{package}']],
            'sin charbook_user_id' => [['kind' => 'coin_package', 'package_id' => '{package}']],
            'sin package_id' => [['kind' => 'coin_package', 'charbook_user_id' => '{user}']],
            'metadata correcta' => [['kind' => 'coin_package', 'charbook_user_id' => '{user}', 'package_id' => '{package}']],
        ];
    }

    /** @dataProvider contradictoryAsyncMetadata */
    public function test_async_payment_succeeded_with_contradictory_metadata_is_fail_closed(array $meta): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $session['metadata'] = $this->resolveMeta($meta, $user, $package);

        $this->webhook($this->sessionEvent($session, 'checkout.session.async_payment_succeeded', 'evt_a'))
            ->assertStatus(500);

        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(0, CoinTransaction::count());
        $this->assertNull(StripeCoinPurchase::sole()->fulfilled_at);
    }

    public static function contradictoryAsyncMetadata(): array
    {
        return [
            'kind contradictorio' => [['kind' => 'subscription', 'charbook_user_id' => '{user}']],
            'usuario contradictorio' => [['kind' => 'coin_package', 'charbook_user_id' => '999999']],
            'package_id contradictorio' => [['kind' => 'coin_package', 'package_id' => '424242']],
        ];
    }

    public function test_repeated_async_payment_succeeded_credits_exactly_once(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $session['metadata'] = [];

        foreach (['evt_a1', 'evt_a2', 'evt_a3'] as $eventId) {
            $this->webhook($this->sessionEvent($session, 'checkout.session.async_payment_succeeded', $eventId))->assertOk();
        }

        $this->assertSame(120, $this->balance($user));
        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(1, CoinTransaction::count());
    }

    /** @param  array<string,string>  $meta */
    private function resolveMeta(array $meta, User $user, CoinPackage $package): array
    {
        return array_map(fn ($v) => match ($v) {
            '{user}' => (string) $user->id,
            '{package}' => (string) $package->id,
            default => $v,
        }, $meta);
    }

    public function test_a_fixed_charge_cannot_be_reassigned(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $this->expectException(\RuntimeException::class);
        StripeCoinPurchase::sole()->update(['stripe_charge_id' => 'ch_otro']);
    }

    public function test_safe_meta_cannot_replace_the_authoritative_fields(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $before = $purchase->associationFingerprint();

        // `safe_meta` sí es modificable, y por eso no decide nada.
        $purchase->update(['safe_meta' => ['coin_package_id' => 999999, 'total_coins' => 99999]]);

        $purchase = $purchase->fresh();
        $this->assertSame($package->id, $purchase->historicalPackageId());
        $this->assertSame(120, $purchase->total_coins);
        $this->assertSame($before, $purchase->associationFingerprint());
    }

    /**
     * Los campos financieros son inmutables DESDE LA CREACIÓN, no solo tras cumplirse:
     * una compra en `pending_payment` ya representa un precio cotizado al comprador.
     *
     * @dataProvider immutableFields
     */
    public function test_financial_fields_are_immutable_while_pending_payment(string $field, mixed $value): void
    {
        [$user, $package] = $this->buyer();
        $this->createSession($user, $package);

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame(StripeCoinPurchase::STATUS_PENDING_PAYMENT, $purchase->status);
        $this->assertNull($purchase->fulfilled_at);

        $this->expectException(\RuntimeException::class);
        $purchase->update([$field => $value]);
    }

    public function test_write_once_references_go_from_null_to_a_value_and_then_freeze(): void
    {
        [$user, $package] = $this->buyer();
        $this->createSession($user, $package);

        // El charge nace nulo y puede fijarse una vez…
        $purchase = StripeCoinPurchase::sole();
        $this->assertNull($purchase->stripe_charge_id);
        $purchase->update(['stripe_charge_id' => 'ch_fijado']);
        $this->assertSame('ch_fijado', $purchase->fresh()->stripe_charge_id);

        // …y a partir de ahí queda congelado.
        $this->expectException(\RuntimeException::class);
        $purchase->fresh()->update(['stripe_charge_id' => 'ch_otro']);
    }

    /** @dataProvider forbiddenStatusTransitions */
    public function test_forbidden_status_transitions_are_rejected(string $from, string $to): void
    {
        [$user, $package] = $this->buyer();
        $this->createSession($user, $package);
        $purchase = StripeCoinPurchase::sole();
        DB::table('stripe_coin_purchases')->where('id', $purchase->id)->update(['status' => $from]);

        $this->expectException(\RuntimeException::class);
        $purchase->fresh()->update(['status' => $to]);
    }

    public static function forbiddenStatusTransitions(): array
    {
        return [
            'failed → confirmed' => [StripeCoinPurchase::STATUS_FAILED, StripeCoinPurchase::STATUS_CONFIRMED],
            'failed → pending_charge' => [StripeCoinPurchase::STATUS_FAILED, StripeCoinPurchase::STATUS_PENDING_CHARGE],
            'failed → pending_payment' => [StripeCoinPurchase::STATUS_FAILED, StripeCoinPurchase::STATUS_PENDING_PAYMENT],
            'confirmed → pending_payment' => [StripeCoinPurchase::STATUS_CONFIRMED, StripeCoinPurchase::STATUS_PENDING_PAYMENT],
            'confirmed → failed' => [StripeCoinPurchase::STATUS_CONFIRMED, StripeCoinPurchase::STATUS_FAILED],
            'pending_charge → pending_payment' => [StripeCoinPurchase::STATUS_PENDING_CHARGE, StripeCoinPurchase::STATUS_PENDING_PAYMENT],
        ];
    }

    // ═══════════════ Paquete histórico ═══════════════

    public function test_purchase_snapshot_survives_package_deletion(): void
    {
        [$user, $package] = $this->buyer();
        $packageId = $package->id;
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();
        $before = StripeCoinPurchase::sole()->associationFingerprint();

        $package->delete();

        $purchase = StripeCoinPurchase::sole()->fresh();
        $this->assertNull($purchase->coin_package_id, 'La FK viva es nullOnDelete…');
        $this->assertSame($packageId, $purchase->original_coin_package_id, '…pero el id histórico no se toca.');
        $this->assertSame(120, $purchase->total_coins);
        $this->assertSame($before, $purchase->associationFingerprint(), 'La huella no cambia.');
    }

    public function test_fingerprint_detects_an_improper_modification(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        $purchase = StripeCoinPurchase::sole();
        $before = $purchase->associationFingerprint();

        foreach ([
            'total_coins' => 999,
            'original_amount_cents' => 99999,
            'currency' => 'eur',
            'original_coin_package_id' => 4242,
        ] as $field => $value) {
            $tampered = $purchase->replicate();
            $tampered->{$field} = $value;
            $this->assertNotSame($before, $tampered->associationFingerprint(), "La huella debe cambiar con {$field}.");
        }
    }

    // ═══════════════ Conflictos dirigidos ═══════════════

    public function test_two_purchases_cannot_share_a_charge(): void
    {
        [$user, $package] = $this->buyer();
        $row = [
            'stripe_charge_id' => 'ch_dup', 'user_id' => $user->id, 'coin_package_id' => $package->id,
            'original_amount_cents' => 199, 'currency' => 'usd',
            'base_coins' => 100, 'bonus_coins' => 20, 'total_coins' => 120,
        ];
        StripeCoinPurchase::create($row);

        $this->expectException(QueryException::class);
        StripeCoinPurchase::create($row);
    }

    public function test_charge_reversal_state_conflict_is_targeted_to_the_charge(): void
    {
        StripeChargeReversalState::create(['stripe_charge_id' => 'ch_unique', 'original_amount_cents' => 1000]);

        $this->expectException(QueryException::class);
        StripeChargeReversalState::create(['stripe_charge_id' => 'ch_unique', 'original_amount_cents' => 1000]);
    }

    public function test_payment_reversal_conflict_is_targeted_to_kind_and_object(): void
    {
        $row = ['kind' => 'refund', 'stripe_object_id' => 're_x', 'stripe_charge_id' => 'ch_x', 'status' => 'applied'];
        StripePaymentReversal::create($row);

        // Mismo object_id con otro kind SÍ se permite: la identidad son las dos columnas.
        StripePaymentReversal::create(array_merge($row, ['kind' => 'dispute']));
        $this->assertSame(2, StripePaymentReversal::count());

        $this->expectException(QueryException::class);
        StripePaymentReversal::create($row);
    }

    // ═══════════════ Usuario: la compra financiera no se borra en cascada ═══════════════

    public function test_deleting_a_user_with_purchases_is_blocked(): void
    {
        [$user, $package] = $this->buyer();
        $session = $this->createSession($user, $package);
        $this->webhook($this->sessionEvent($session, 'checkout.session.completed', 'evt_1'))->assertOk();

        StripeChargeReversalState::create([
            'stripe_charge_id' => 'ch_qa',
            'stripe_coin_purchase_id' => StripeCoinPurchase::sole()->id,
            'user_id' => $user->id,
            'original_amount_cents' => 199,
        ]);
        StripePaymentReversal::create([
            'kind' => 'refund', 'stripe_object_id' => 're_x', 'stripe_charge_id' => 'ch_qa',
            'user_id' => $user->id, 'status' => 'applied',
        ]);

        try {
            DB::table('users')->where('id', $user->id)->delete();
            $this->fail('El borrado físico del usuario debería estar restringido.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $purchase = StripeCoinPurchase::sole();
        $this->assertSame($user->id, $purchase->user_id, 'La compra permanece.');
        $this->assertSame(120, $purchase->total_coins, 'El snapshot permanece.');
        $this->assertSame(1, StripeChargeReversalState::count(), 'El agregado no queda huérfano.');
        $this->assertSame(1, StripePaymentReversal::count(), 'La reversión no queda huérfana.');
    }

    public function test_user_foreign_key_is_restrict_not_cascade(): void
    {
        $rule = collect(Schema::getForeignKeys('stripe_coin_purchases'))
            ->first(fn ($fk) => in_array('user_id', $fk['columns'], true));

        $this->assertNotNull($rule);
        $this->assertSame('restrict', strtolower((string) $rule['on_delete']));
    }

    // ═══════════════ Migraciones y constraints ═══════════════

    public function test_migrations_create_the_expected_schema_on_the_test_driver(): void
    {
        $this->assertTrue(Schema::hasTable('stripe_coin_purchases'));
        foreach (['original_coin_package_id', 'fulfilled_at', 'failed_at', 'failure_code'] as $column) {
            $this->assertTrue(Schema::hasColumn('stripe_coin_purchases', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('stripe_charge_reversal_states', 'stripe_coin_purchase_id'));
        $this->assertTrue(Schema::hasColumn('stripe_charge_reversal_states', 'association_fingerprint'));
    }

    public function test_postgres_check_constraints_are_declared_for_both_tables(): void
    {
        $this->assertSame(
            'total_applied_cents = refund_applied_cents + dispute_applied_cents',
            StripeChargeReversalState::CHECK_CONSTRAINTS['stripe_charge_reversal_states_total_is_sum_of_channels'],
        );
        $this->assertSame(
            'total_applied_cents <= original_amount_cents',
            StripeChargeReversalState::CHECK_CONSTRAINTS['stripe_charge_reversal_states_total_within_original'],
        );
        $this->assertSame(
            'total_coins = base_coins + bonus_coins',
            StripeCoinPurchase::CHECK_CONSTRAINTS['stripe_coin_purchases_total_coins_sum'],
        );
        $this->assertCount(9, StripeChargeReversalState::CHECK_CONSTRAINTS);
        $this->assertCount(5, StripeCoinPurchase::CHECK_CONSTRAINTS);
    }

    /**
     * `unsignedBigInteger` NO protege en PostgreSQL: es un bigint con signo. Esta
     * prueba documenta que el motor de tests tampoco lo hace y que la defensa real son
     * los CHECK de PostgreSQL más la auditoría. NO es una prueba de concurrencia.
     */
    public function test_unsigned_columns_alone_do_not_reject_negative_values(): void
    {
        $this->assertNotSame('pgsql', DB::getDriverName(), 'Esta prueba documenta el motor de tests.');

        DB::table('stripe_charge_reversal_states')->insert([
            'stripe_charge_id' => 'ch_negativo',
            'original_amount_cents' => 1000,
            'total_applied_cents' => -5,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('billing:audit-payment-reversals')
            ->expectsOutputToContain('agregado_con_valor_negativo')
            ->assertExitCode(1);
    }
}

/**
 * Doble del HttpClient del SDK que ENRUTA POR ENDPOINT: cada ruta devuelve el tipo de
 * objeto que devuelve Stripe de verdad. Un stub que responda lo mismo a todo permite
 * escribir pruebas que pasan contra objetos imposibles (p. ej. una Checkout Session con
 * `latest_charge`, que no existe).
 */
final class StripeEndpointRouterStub implements ClientInterface
{
    /** Origen EXACTO de la API de Stripe; cualquier otro esquema o host se rechaza. */
    public const SCHEME = 'https';

    public const HOST = 'api.stripe.com';

    /** Identificadores EXACTOS que este doble acepta; cualquier otro se rechaza. */
    public const INTENT_ID = 'pi_qa';

    public const CHARGE_ID = 'ch_qa';

    public const BALANCE_TXN_ID = 'txn_qa';

    public const SESSION_ID = 'cs_qa';

    /** @var list<string> */
    public array $calls = [];

    /** Última Checkout Session creada, tal y como la vería el webhook. */
    public array $lastSession = [];

    public string $intentCurrency = 'usd';

    public ?string $latestCharge = 'ch_qa';

    /** Id que devolverá el PaymentIntent (para simular identidad contradictoria). */
    public string $intentId = 'pi_qa';

    /**
     * Alteraciones del cuerpo del PaymentIntent, para probar identidades rotas.
     * `__unset_id` y `__unset_object` eliminan la clave por completo.
     *
     * @var array<string,mixed>
     */
    public array $intentOverrides = [];

    /** Excepción con la que debe fallar el retrieve de PaymentIntent, si procede. */
    public ?\Throwable $intentFailure = null;

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $verb = strtoupper((string) $method);
        $url = (string) $absUrl;
        $params = is_array($params) ? $params : [];

        // ORIGEN EXACTO antes que nada. `parse_url` solo devolvía path y query, así que
        // el doble atendía `https://evil.example/v1/payment_intents/pi_qa` como si fuera
        // Stripe: una fuga a un host arbitrario habría pasado inadvertida.
        $path = $this->assertStripeOrigin($verb, $url, $params);
        $this->calls[] = "{$verb} {$path}";

        // COINCIDENCIA EXACTA por endpoint: método, path completo (id incluido), query
        // y payload. Nada de `str_starts_with`, que aceptaba familias enteras de URLs
        // —incluidos sufijos como `/pi_qa/garbage`— y podía enmascarar una llamada
        // nueva del servicio.

        // POST /v1/customers  (creación del cliente)
        if ($path === '/v1/customers') {
            $this->expect($verb === 'POST', $verb, $url, $params, 'se esperaba POST');
            $this->expectShape($params, self::customerContract(), $verb, $url);

            return $this->ok(['id' => 'cus_qa', 'object' => 'customer']);
        }

        // POST /v1/checkout/sessions  (creación de la sesión)
        if ($path === '/v1/checkout/sessions') {
            $this->expect($verb === 'POST', $verb, $url, $params, 'se esperaba POST');
            $this->expectShape($params, self::sessionContract(), $verb, $url);

            // El snapshot debe viajar IDÉNTICO por los dos caminos que escribe CharBook;
            // si divergieran, un refund resolvería un paquete distinto al cobrado.
            $this->expect(
                $params['payment_intent_data']['metadata'] === $params['metadata'],
                $verb, $url, $params,
                'la metadata del PaymentIntent no coincide con la de la Session',
            );

            return $this->ok($this->sessionBody($params));
        }

        // POST /v1/checkout/sessions/{id}/expire  (sesión huérfana sin snapshot local)
        if ($path === '/v1/checkout/sessions/'.self::SESSION_ID.'/expire') {
            $this->expect($verb === 'POST', $verb, $url, $params, 'se esperaba POST');
            $this->expect($params === [], $verb, $url, $params, 'no se esperaban parámetros');

            return $this->ok([
                'id' => self::SESSION_ID,
                'object' => 'checkout.session',
                'status' => 'expired',
            ]);
        }

        // GET /v1/payment_intents/{id}
        if ($path === '/v1/payment_intents/'.self::INTENT_ID) {
            $this->expect($verb === 'GET', $verb, $url, $params, 'se esperaba GET');
            $this->expect($params === [], $verb, $url, $params, 'no se esperaban parámetros');

            if ($this->intentFailure) {
                throw $this->intentFailure;
            }

            return $this->ok($this->intentBody());
        }

        // GET /v1/charges/{id}
        if ($path === '/v1/charges/'.self::CHARGE_ID) {
            $this->expect($verb === 'GET', $verb, $url, $params, 'se esperaba GET');
            $this->expect($params === [], $verb, $url, $params, 'no se esperaban parámetros');

            return $this->ok($this->chargeBody());
        }

        // GET /v1/balance_transactions/{id}
        if ($path === '/v1/balance_transactions/'.self::BALANCE_TXN_ID) {
            $this->expect($verb === 'GET', $verb, $url, $params, 'se esperaba GET');
            $this->expect($params === [], $verb, $url, $params, 'no se esperaban parámetros');

            return $this->ok($this->balanceTransactionBody());
        }

        // Sin respuesta genérica, sin objeto placeholder y sin salida a red real.
        $this->reject($verb, $url, $params, 'endpoint o identificador no contemplado');
    }

    /**
     * Exige que la URL sea EXACTAMENTE del origen de Stripe y devuelve su path.
     *
     * Se comprueba el origen completo, no solo el host: `https` obligatorio, host
     * idéntico (`api.stripe.com.evil.example` no lo es), sin puerto explícito, sin
     * credenciales embebidas, sin fragmento y sin query. Una query solo sería
     * aceptable si un endpoint concreto la esperara; hoy ninguno lo hace.
     */
    private function assertStripeOrigin(string $verb, string $url, array $params): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            $this->reject($verb, $url, $params, 'URL no analizable');
        }

        foreach (['user' => 'usuario', 'pass' => 'contraseña'] as $key => $nombre) {
            if (isset($parts[$key])) {
                $this->reject($verb, $url, $params, "la URL lleva {$nombre} embebido");
            }
        }

        if (isset($parts['fragment'])) {
            $this->reject($verb, $url, $params, 'la URL lleva fragmento');
        }

        $scheme = $parts['scheme'] ?? null;
        if ($scheme !== self::SCHEME) {
            $this->reject($verb, $url, $params, sprintf(
                'esquema %s: solo se acepta %s',
                $scheme === null ? 'ausente (URL relativa)' : "'{$scheme}'",
                self::SCHEME,
            ));
        }

        $host = $parts['host'] ?? null;
        if ($host !== self::HOST) {
            $this->reject($verb, $url, $params, sprintf(
                'host %s: solo se acepta %s',
                $host === null || $host === '' ? 'ausente' : "'{$host}'",
                self::HOST,
            ));
        }

        if (isset($parts['port'])) {
            $this->reject($verb, $url, $params, 'puerto explícito no contemplado: '.$parts['port']);
        }

        if (isset($parts['query']) && $parts['query'] !== '') {
            $this->reject($verb, $url, $params, 'query inesperada: '.$parts['query']);
        }

        return (string) ($parts['path'] ?? '');
    }

    // ── Contratos EXACTOS de payload, derivados del flujo productivo real ──

    /** `StripeService::ensureCustomer()` envía exactamente estas tres claves. */
    private static function customerContract(): array
    {
        return [
            'email' => self::isString(),
            'name' => self::isString(),
            'metadata' => ['charbook_user_id' => self::isInt()],
        ];
    }

    /** El snapshot congelado al cotizar: ocho claves, ni una más. */
    private static function snapshotMetadataContract(): array
    {
        return [
            'kind' => self::isString('coin_package'),
            'charbook_user_id' => self::isInt(),
            'package_id' => self::isInt(),
            'base_coins' => self::isInt(),
            'bonus_coins' => self::isInt(),
            'total_coins' => self::isInt(),
            'amount_cents' => self::isInt(),
            'currency' => self::isString('usd'),
        ];
    }

    /**
     * `StripeService::checkoutCoinPackage()` envía exactamente estas siete claves.
     *
     * `line_items` se describe con la clave `0`: el comparador exige conjunto exacto
     * de claves también ahí, así que un segundo elemento aparece como clave `1` no
     * contemplada y se rechaza.
     *
     * Solo se contempla la variante `price_data`, que es la que produce el flujo del
     * test. Si algún día un paquete trajera `stripe_price_id`, el doble fallaría con
     * un motivo explícito en vez de aceptarlo a ciegas.
     */
    private static function sessionContract(): array
    {
        return [
            'mode' => self::isString('payment'),
            'customer' => self::isPrefixed('cus_'),
            'line_items' => [
                0 => [
                    'price_data' => [
                        'currency' => self::isString('usd'),
                        'unit_amount' => self::isInt(),
                        'product_data' => ['name' => self::isString()],
                    ],
                    'quantity' => self::isInt(),
                ],
            ],
            'success_url' => self::isHttpUrl(),
            'cancel_url' => self::isHttpUrl(),
            'metadata' => self::snapshotMetadataContract(),
            'payment_intent_data' => ['metadata' => self::snapshotMetadataContract()],
        ];
    }

    private static function isString(?string $exact = null): \Closure
    {
        return static function (mixed $v, string $p) use ($exact): ?string {
            if (! is_string($v)) {
                return "{$p} debía ser string y llegó ".get_debug_type($v);
            }
            if ($v === '') {
                return "{$p} llegó vacío";
            }
            if ($exact !== null && $v !== $exact) {
                return "{$p} debía valer '{$exact}' y vale '{$v}'";
            }

            return null;
        };
    }

    private static function isInt(): \Closure
    {
        return static function (mixed $v, string $p): ?string {
            // Estricto a propósito: '199' como string delataría una serialización
            // distinta a la que produce el servicio hoy.
            if (! is_int($v)) {
                return "{$p} debía ser int y llegó ".get_debug_type($v);
            }
            if ($v < 0) {
                return "{$p} no puede ser negativo (llegó {$v})";
            }

            return null;
        };
    }

    private static function isPrefixed(string $prefix): \Closure
    {
        return static function (mixed $v, string $p) use ($prefix): ?string {
            if (! is_string($v)) {
                return "{$p} debía ser string y llegó ".get_debug_type($v);
            }
            if (! str_starts_with($v, $prefix)) {
                return "{$p} debía empezar por '{$prefix}' y vale '{$v}'";
            }

            return null;
        };
    }

    private static function isHttpUrl(): \Closure
    {
        return static function (mixed $v, string $p): ?string {
            if (! is_string($v)) {
                return "{$p} debía ser string y llegó ".get_debug_type($v);
            }
            if (! str_starts_with($v, 'http://') && ! str_starts_with($v, 'https://')) {
                return "{$p} debía ser una URL http(s) y vale '{$v}'";
            }

            return null;
        };
    }

    /**
     * Comparación ESTRICTA y recursiva contra el contrato.
     *
     * Nada de `isset()` ni `array_key_exists()`: se exige que el conjunto de claves
     * coincida exactamente en cada nivel, de modo que una clave extra —metadata
     * inyectada, un line_item de más, un campo nuevo— se rechace igual que una
     * ausente. Devuelve el motivo del fallo, o null si el payload es legítimo.
     *
     * @param  array<array-key,mixed>  $contract
     */
    private static function mismatch(mixed $value, array $contract, string $path): ?string
    {
        if (! is_array($value)) {
            return ($path === '' ? 'el payload' : $path).' debía ser un array y llegó '.get_debug_type($value);
        }

        $donde = $path === '' ? 'el payload' : $path;

        $sobran = array_diff(array_keys($value), array_keys($contract));
        if ($sobran !== []) {
            return $donde.' trae claves no contempladas: '.implode(', ', array_map(strval(...), $sobran));
        }

        $faltan = array_diff(array_keys($contract), array_keys($value));
        if ($faltan !== []) {
            return $donde.' no trae las claves obligatorias: '.implode(', ', array_map(strval(...), $faltan));
        }

        foreach ($contract as $key => $rule) {
            $hijo = $path === '' ? (string) $key : "{$path}.{$key}";
            $motivo = is_array($rule)
                ? self::mismatch($value[$key], $rule, $hijo)
                : $rule($value[$key], $hijo);

            if ($motivo !== null) {
                return $motivo;
            }
        }

        return null;
    }

    /** @param  array<string,mixed>  $body */
    private function ok(array $body): array
    {
        return [json_encode($body), 200, []];
    }

    private function expect(bool $condition, string $verb, string $url, array $params, string $why): void
    {
        if (! $condition) {
            $this->reject($verb, $url, $params, $why);
        }
    }

    /** @param  array<array-key,mixed>  $contract */
    private function expectShape(array $params, array $contract, string $verb, string $url): void
    {
        $motivo = self::mismatch($params, $contract, '');
        if ($motivo !== null) {
            $this->reject($verb, $url, $params, 'payload fuera de contrato: '.$motivo);
        }
    }

    /** La excepción explica método, URL y parámetros recibidos. */
    private function reject(string $verb, string $url, array $params, string $why): never
    {
        throw new \RuntimeException(sprintf(
            'Doble HTTP: %s. Método recibido: %s. URL recibida: %s. Parámetros recibidos: %s.',
            $why,
            $verb,
            $url,
            json_encode($params) ?: '[]',
        ));
    }

    /** @param  array<string,mixed>  $params */
    private function sessionBody(array $params): array
    {
        // Se devuelve la metadata REALMENTE enviada: así el snapshot congelado por
        // el servicio viaja hasta el webhook, como en producción.
        $this->lastSession = [
            'id' => 'cs_qa',
            'object' => 'checkout.session',
            'mode' => 'payment',
            'amount_total' => (int) ($params['line_items'][0]['price_data']['unit_amount'] ?? 0),
            'currency' => (string) ($params['line_items'][0]['price_data']['currency'] ?? 'usd'),
            'payment_status' => 'unpaid',
            'payment_intent' => 'pi_qa',
            'customer' => 'cus_qa',
            'url' => 'https://checkout.stripe.test/cs_qa',
            'metadata' => array_map(fn ($v) => (string) $v, $params['metadata'] ?? []),
        ];

        return $this->lastSession;
    }

    private function intentBody(): array
    {
        $intent = [
            'id' => $this->intentId,
            'object' => 'payment_intent',
            'currency' => $this->intentCurrency,
            'status' => 'succeeded',
            'amount' => 199,
            'latest_charge' => $this->latestCharge,
        ];

        foreach ($this->intentOverrides as $key => $override) {
            match ($key) {
                '__unset_id' => $intent = array_diff_key($intent, ['id' => null]),
                '__unset_object' => $intent = array_diff_key($intent, ['object' => null]),
                default => $intent[$key] = $override,
            };
        }

        return $intent;
    }

    private function chargeBody(): array
    {
        return [
            'id' => self::CHARGE_ID,
            'object' => 'charge',
            'currency' => 'usd',
            'amount' => 199,
            'amount_refunded' => 0,
            'paid' => true,
            'payment_intent' => self::INTENT_ID,
            'balance_transaction' => self::BALANCE_TXN_ID,
            'metadata' => [],
        ];
    }

    private function balanceTransactionBody(): array
    {
        return [
            'id' => self::BALANCE_TXN_ID,
            'object' => 'balance_transaction',
            'currency' => 'usd',
            'amount' => 199,
            'fee' => 39,
            'net' => 160,
        ];
    }
}
