<?php

namespace Tests\Feature;

use App\Models\RevenueEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Laravel\Sanctum\Sanctum;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Formato de la API que fija stripe-php v20 (2026-05-27.dahlia), copiado de eventos
 * reales de modo test:
 *   - la Subscription ya no trae current_period_*: vive en cada item;
 *   - la Invoice ya no trae subscription/paid/payment_intent/charge: la suscripción
 *     está en parent.subscription_details.subscription.
 *
 * Antes, con este formato, el periodo quedaba en null y invoice.paid se descartaba
 * como "inválido": las renovaciones no extendían el acceso ni se contabilizaban.
 * Además, el checkout sin Price configurado cobraba un precio inline que el webhook
 * nunca podía reconocer (el usuario pagaba y no recibía Premium).
 */
class StripeCurrentApiShapeTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_PREMIUM = 'price_premium_dahlia';
    private const PRICE_PLUS = 'price_plus_dahlia';
    private const CUSTOMER = 'cus_dahlia';

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::create(2026, 11, 7, 10, 35, 0, 'UTC');
        Carbon::setTestNow($this->now);

        Config::set('services.stripe.secret', 'sk_test_current_api_shape');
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

    // ═══════════════ Fin de periodo desde los items ═══════════════

    public function test_checkout_activates_subscription_with_period_end_from_items(): void
    {
        $user = $this->user();
        $periodEnd = $this->now->copy()->addMonth()->getTimestamp();
        $this->stripeReturns($this->liveSubscription([$this->item(self::PRICE_PREMIUM, $periodEnd)]));

        $this->handle($this->checkoutEvent($user));

        $sub = Subscription::where('stripe_subscription_id', 'sub_dahlia')->firstOrFail();
        $this->assertSame('premium', $sub->plan);
        $this->assertSame('active', $sub->status);
        $this->assertSame($periodEnd, $sub->current_period_end?->getTimestamp());
        $this->assertSame('premium', $user->fresh()->subscription_tier);
    }

    public function test_subscription_updated_event_reads_period_end_from_items(): void
    {
        $user = $this->user();
        $sub = $this->localSubscription($user, 'active');
        $newEnd = $this->now->copy()->addMonths(2)->getTimestamp();

        $this->handle(Event::constructFrom([
            'id' => 'evt_sub_updated_dahlia',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'created' => $this->now->getTimestamp() + 10,
            'data' => ['object' => $this->liveSubscription(
                [$this->item(self::PRICE_PREMIUM, $newEnd)],
                ['cancel_at_period_end' => true],
            )],
        ]));

        $sub->refresh();
        $this->assertSame($newEnd, $sub->current_period_end?->getTimestamp());
        $this->assertTrue($sub->cancel_at_period_end);
        $this->assertSame('premium', $user->fresh()->subscription_tier);
    }

    public function test_period_end_uses_the_earliest_item_end(): void
    {
        $user = $this->user();
        $early = $this->now->copy()->addDays(10)->getTimestamp();
        $late = $this->now->copy()->addMonth()->getTimestamp();
        $this->stripeReturns($this->liveSubscription([
            $this->item(self::PRICE_PREMIUM, $late, 'si_late'),
            $this->item(self::PRICE_PREMIUM, $early, 'si_early'),
        ]));

        $this->handle($this->checkoutEvent($user));

        $this->assertSame(
            $early,
            Subscription::where('stripe_subscription_id', 'sub_dahlia')->firstOrFail()->current_period_end?->getTimestamp(),
        );
    }

    // ═══════════════ invoice.paid con parent.subscription_details ═══════════════

    public function test_invoice_paid_resolves_subscription_from_parent_and_renews(): void
    {
        $user = $this->user();
        $sub = $this->localSubscription($user, 'past_due');
        $renewedEnd = $this->now->copy()->addMonth()->getTimestamp();
        $this->stripeReturns($this->liveSubscription([$this->item(self::PRICE_PREMIUM, $renewedEnd)]));

        $this->handle(Event::constructFrom([
            'id' => 'evt_invoice_paid_dahlia',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => $this->now->getTimestamp() + 10,
            'data' => ['object' => [
                'id' => 'in_dahlia',
                'object' => 'invoice',
                'customer' => self::CUSTOMER,
                'status' => 'paid',
                'amount_paid' => 999,
                'parent' => [
                    'type' => 'subscription_details',
                    'subscription_details' => ['subscription' => 'sub_dahlia', 'metadata' => []],
                ],
            ]],
        ]));

        $sub->refresh();
        $this->assertSame('active', $sub->status);
        $this->assertSame($renewedEnd, $sub->current_period_end?->getTimestamp());
        $this->assertSame('premium', $user->fresh()->subscription_tier);

        $revenue = RevenueEvent::where('stripe_invoice_id', 'in_dahlia')->firstOrFail();
        $this->assertSame('9.99', $revenue->gross_usd);
        $this->assertSame('sub_dahlia', $revenue->meta['subscription']);
    }

    // ═══════════════ Checkout sin Price configurado ═══════════════

    public function test_checkout_without_configured_price_is_rejected_without_calling_stripe(): void
    {
        PlatformSettings::set('subs.premium_price_id', null);
        $client = $this->stripeReturns(['id' => 'cs_unused', 'object' => 'checkout.session', 'url' => 'https://checkout.test/unused']);
        Sanctum::actingAs($this->user());

        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])
            ->assertStatus(503)
            ->assertJsonPath('code', 'subscription_price_not_configured');

        $this->assertSame([], $client->calls);
    }

    public function test_checkout_uses_the_configured_price_never_inline_price_data(): void
    {
        $client = $this->stripeReturns(['id' => 'cs_ok', 'object' => 'checkout.session', 'url' => 'https://checkout.test/cs_ok']);
        Sanctum::actingAs($this->user());

        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])
            ->assertOk()
            ->assertJsonPath('url', 'https://checkout.test/cs_ok');

        $this->assertCount(1, $client->calls);
        $this->assertStringEndsWith('/v1/checkout/sessions', $client->calls[0]['url']);
        $lineItem = $client->calls[0]['params']['line_items'][0];
        $this->assertSame(self::PRICE_PLUS, $lineItem['price']);
        $this->assertArrayNotHasKey('price_data', $lineItem);
    }

    // ═══════════════ Helpers ═══════════════

    private function user(): User
    {
        return User::factory()->create([
            'subscription_tier' => 'free',
            'stripe_customer_id' => self::CUSTOMER,
        ]);
    }

    private function localSubscription(User $user, string $status): Subscription
    {
        return Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'status' => $status,
            'current_period_end' => $this->now->copy()->addDays(3),
            'stripe_subscription_id' => 'sub_dahlia',
        ]);
    }

    private function item(string $price, int $periodEnd, string $id = 'si_dahlia'): array
    {
        return [
            'id' => $id,
            'object' => 'subscription_item',
            'current_period_start' => $periodEnd - 30 * 86400,
            'current_period_end' => $periodEnd,
            'price' => ['id' => $price, 'object' => 'price'],
        ];
    }

    /** Subscription en formato dahlia: SIN current_period_* en la raíz. */
    private function liveSubscription(array $items, array $overrides = []): array
    {
        return array_merge([
            'id' => 'sub_dahlia',
            'object' => 'subscription',
            'status' => 'active',
            'customer' => self::CUSTOMER,
            'cancel_at_period_end' => false,
            'metadata' => [],
            'items' => ['object' => 'list', 'data' => $items],
        ], $overrides);
    }

    private function checkoutEvent(User $user): Event
    {
        return Event::constructFrom([
            'id' => 'evt_checkout_dahlia',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => $this->now->getTimestamp(),
            'data' => ['object' => [
                'id' => 'cs_dahlia',
                'object' => 'checkout.session',
                'mode' => 'subscription',
                'subscription' => 'sub_dahlia',
                'customer' => self::CUSTOMER,
                'payment_status' => 'paid',
                'payment_intent' => null,
                'metadata' => ['kind' => 'subscription', 'charbook_user_id' => (string) $user->id],
            ]],
        ]);
    }

    private function stripeReturns(array $response): CurrentApiShapeHttpClient
    {
        $client = new CurrentApiShapeHttpClient($response);
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    private function handle(Event $event): void
    {
        app(StripeService::class)->handleWebhook($event);
    }
}

/** Doble del SDK: devuelve siempre el mismo objeto y registra cada llamada. */
final class CurrentApiShapeHttpClient implements ClientInterface
{
    /** @var list<array{method:string,url:string,params:array}> */
    public array $calls = [];

    public function __construct(private readonly array $response) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $this->calls[] = ['method' => strtolower((string) $method), 'url' => (string) $absUrl, 'params' => (array) $params];

        return [json_encode($this->response, JSON_THROW_ON_ERROR), 200, []];
    }
}
