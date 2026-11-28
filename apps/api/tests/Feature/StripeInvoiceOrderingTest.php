<?php

namespace Tests\Feature;

use App\Models\RevenueEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class StripeInvoiceOrderingTest extends TestCase
{
    use RefreshDatabase;

    /** Customer compartido por la factura y la suscripción (asociación consistente). */
    private const CUSTOMER_ID = 'cus_invoice_ordering';

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_old_invoice_paid_cannot_reactivate_a_newer_deleted_subscription(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_deleted_newer',
            type: 'customer.subscription.deleted',
            created: 2_000,
            status: 'canceled',
            currentPeriodEnd: 6_000,
        ));
        $this->fakeStripeSubscription(status: 'canceled', currentPeriodEnd: 6_000);

        $service->handleWebhook($this->invoiceEvent(
            id: 'evt_invoice_paid_older_after_delete',
            type: 'invoice.paid',
            created: 1_000,
        ));

        $subscription->refresh();
        $this->assertSame('canceled', $subscription->status);
        $this->assertSame(6_000, $subscription->current_period_end?->getTimestamp());
        $this->assertSame(2_000, $subscription->stripe_last_event_created);
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $revenue = RevenueEvent::where(
            'stripe_invoice_id',
            'in_evt_invoice_paid_older_after_delete',
        )->firstOrFail();
        $this->assertSame('9.99', $revenue->gross_usd);
        $this->assertSame('ignored_stale', $revenue->meta['ordering']);
    }

    public function test_old_invoice_paid_cannot_replace_dates_from_a_newer_subscription_update(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_updated_newer',
            type: 'customer.subscription.updated',
            created: 2_000,
            status: 'active',
            cancelAtPeriodEnd: true,
            currentPeriodEnd: 6_000,
        ));
        $this->fakeStripeSubscription(status: 'active', currentPeriodEnd: 3_000);

        $service->handleWebhook($this->invoiceEvent(
            id: 'evt_invoice_paid_older_after_update',
            type: 'invoice.paid',
            created: 1_000,
        ));

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertSame(6_000, $subscription->current_period_end?->getTimestamp());
        $this->assertSame(2_000, $subscription->stripe_last_event_created);
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $this->assertSame(
            1,
            RevenueEvent::where('stripe_invoice_id', 'in_evt_invoice_paid_older_after_update')->count(),
        );
    }

    public function test_new_subscription_event_wins_after_an_older_invoice_paid(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);
        $this->fakeStripeSubscription(status: 'active', currentPeriodEnd: 3_000);

        $service->handleWebhook($this->invoiceEvent(
            id: 'evt_invoice_old_first',
            type: 'invoice.paid',
            created: 1_000,
        ));
        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_deleted_new_second',
            type: 'customer.subscription.deleted',
            created: 2_000,
            status: 'canceled',
            currentPeriodEnd: 4_000,
        ));

        $subscription->refresh();
        $this->assertSame('canceled', $subscription->status);
        $this->assertSame(4_000, $subscription->current_period_end?->getTimestamp());
        $this->assertSame(2_000, $subscription->stripe_last_event_created);
        $this->assertSame('evt_deleted_new_second', $subscription->stripe_last_event_id);
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertSame(1, RevenueEvent::where('stripe_event_id', 'evt_invoice_old_first')->count());
    }

    public function test_newer_valid_invoice_paid_updates_subscription_and_revenue(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_past_due_old',
            type: 'customer.subscription.updated',
            created: 1_000,
            status: 'past_due',
            currentPeriodEnd: 3_000,
        ));
        $this->fakeStripeSubscription(status: 'active', currentPeriodEnd: 5_000);

        $service->handleWebhook($this->invoiceEvent(
            id: 'evt_invoice_new_valid',
            type: 'invoice.paid',
            created: 2_000,
        ));

        $subscription->refresh();
        $revenue = RevenueEvent::where('stripe_event_id', 'evt_invoice_new_valid')->firstOrFail();
        $this->assertSame('active', $subscription->status);
        $this->assertSame(5_000, $subscription->current_period_end?->getTimestamp());
        $this->assertSame(2_000, $subscription->stripe_last_event_created);
        $this->assertSame('evt_invoice_new_valid', $subscription->stripe_last_event_id);
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $this->assertSame('applied', $revenue->meta['ordering']);
        $this->assertSame('in_evt_invoice_new_valid', $revenue->stripe_invoice_id);
        $this->assertSame('9.99', $revenue->gross_usd);
    }

    public function test_repeated_invoice_event_id_remains_idempotent(): void
    {
        [, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);
        $httpClient = $this->fakeStripeSubscription(status: 'active', currentPeriodEnd: 4_000);
        $event = $this->invoiceEvent(
            id: 'evt_invoice_repeated',
            type: 'invoice.paid',
            created: 1_000,
        );

        $service->handleWebhook($event);
        $service->handleWebhook($event);

        $this->assertSame(1, RevenueEvent::where('stripe_event_id', $event->id)->count());
        $this->assertSame(1, $httpClient->requestCount);
        $this->assertSame('evt_invoice_repeated', $subscription->fresh()->stripe_last_event_id);
    }

    public function test_accounted_invoice_webhook_repeat_returns_success_without_duplicate_revenue(): void
    {
        Config::set('services.stripe.webhook_secret', null);
        [, $subscription] = $this->subscriptionFixture();
        $httpClient = $this->fakeStripeSubscription(status: 'active', currentPeriodEnd: 4_000);
        $payload = $this->invoiceEventPayload(
            id: 'evt_invoice_http_repeated',
            type: 'invoice.paid',
            created: 1_000,
            invoiceId: 'in_http_repeated',
        );

        $this->postJson('/api/webhooks/stripe', $payload)
            ->assertOk()
            ->assertJson(['received' => true]);
        $this->postJson('/api/webhooks/stripe', $payload)
            ->assertOk()
            ->assertJson(['received' => true]);

        $this->assertSame(1, RevenueEvent::where('stripe_invoice_id', 'in_http_repeated')->count());
        $this->assertSame(1, $httpClient->requestCount);
        $this->assertSame('evt_invoice_http_repeated', $subscription->fresh()->stripe_last_event_id);
    }

    public function test_stale_invoice_webhook_returns_success_without_state_changes_and_records_revenue_once(): void
    {
        Config::set('services.stripe.webhook_secret', null);
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_http_subscription_newer',
            type: 'customer.subscription.updated',
            created: 2_000,
            status: 'active',
            cancelAtPeriodEnd: true,
            currentPeriodEnd: 6_000,
        ));
        $this->fakeStripeSubscription(status: 'active', currentPeriodEnd: 3_000);

        $response = $this->postJson('/api/webhooks/stripe', $this->invoiceEventPayload(
            id: 'evt_http_invoice_stale',
            type: 'invoice.paid',
            created: 1_000,
        ));

        $response->assertOk()->assertJson(['received' => true]);
        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertSame(6_000, $subscription->current_period_end?->getTimestamp());
        $this->assertSame(2_000, $subscription->stripe_last_event_created);
        $this->assertSame('evt_http_subscription_newer', $subscription->stripe_last_event_id);
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $revenue = RevenueEvent::where('stripe_event_id', 'evt_http_invoice_stale')->firstOrFail();
        $this->assertSame('in_evt_http_invoice_stale', $revenue->stripe_invoice_id);
        $this->assertSame('ignored_stale', $revenue->meta['ordering']);
    }

    public function test_existing_subscription_without_ordering_timestamp_accepts_first_invoice(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        foreach ([
            'stripe_last_event_created',
            'stripe_last_event_priority',
            'stripe_last_event_id',
        ] as $column) {
            $this->assertTrue(Schema::hasColumn('subscriptions', $column));
            $this->assertNull($subscription->{$column});
        }
        $this->fakeStripeSubscription(status: 'active', currentPeriodEnd: 4_000);

        $service->handleWebhook($this->invoiceEvent(
            id: 'evt_invoice_first_legacy',
            type: 'invoice.paid',
            created: 1_000,
        ));

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame(4_000, $subscription->current_period_end?->getTimestamp());
        $this->assertSame(1_000, $subscription->stripe_last_event_created);
        $this->assertSame('evt_invoice_first_legacy', $subscription->stripe_last_event_id);
        $this->assertSame('premium', $user->fresh()->subscription_tier);
    }

    public function test_same_timestamp_uses_fail_closed_tie_breaking_for_invoice_paid(): void
    {
        $service = app(StripeService::class);
        $arrivalOrders = [
            'invoice_first' => ['invoice', 'deleted'],
            'deleted_first' => ['deleted', 'invoice'],
        ];

        foreach ($arrivalOrders as $case => $order) {
            $stripeSubscriptionId = "sub_invoice_tie_{$case}";
            [$user, $subscription] = $this->subscriptionFixture($stripeSubscriptionId);
            $this->fakeStripeSubscription(
                status: 'active',
                currentPeriodEnd: 6_000,
                stripeSubscriptionId: $stripeSubscriptionId,
            );

            foreach ($order as $index => $kind) {
                $event = $kind === 'invoice'
                    ? $this->invoiceEvent(
                        id: "evt_tie_invoice_{$case}_{$index}",
                        type: 'invoice.paid',
                        created: 2_000,
                        stripeSubscriptionId: $stripeSubscriptionId,
                    )
                    : $this->subscriptionEvent(
                        id: "evt_tie_deleted_{$case}_{$index}",
                        type: 'customer.subscription.deleted',
                        created: 2_000,
                        status: 'canceled',
                        currentPeriodEnd: 6_000,
                        stripeSubscriptionId: $stripeSubscriptionId,
                    );

                $service->handleWebhook($event);
            }

            $this->assertSame('canceled', $subscription->fresh()->status);
            $this->assertSame('free', $user->fresh()->subscription_tier);
        }
    }

    public function test_two_event_ids_for_the_same_invoice_create_one_revenue_event(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_same_invoice_cancel_newer',
            type: 'customer.subscription.deleted',
            created: 3_000,
            status: 'canceled',
            currentPeriodEnd: 6_000,
        ));
        $this->fakeStripeSubscription(status: 'canceled', currentPeriodEnd: 6_000);

        foreach ([1_000, 4_000] as $index => $created) {
            $service->handleWebhook($this->invoiceEvent(
                id: "evt_same_invoice_delivery_{$index}",
                type: 'invoice.paid',
                created: $created,
                invoiceId: 'in_shared_accounting_fact',
            ));
        }

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertSame(
            1,
            RevenueEvent::where('stripe_invoice_id', 'in_shared_accounting_fact')->count(),
        );
        $this->assertSame(
            0,
            RevenueEvent::where('stripe_event_id', 'evt_same_invoice_delivery_1')->count(),
        );
    }

    public function test_zero_amount_or_incomplete_invoice_does_not_create_revenue(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_invalid_invoice_cancel_newer',
            type: 'customer.subscription.deleted',
            created: 3_000,
            status: 'canceled',
            currentPeriodEnd: 6_000,
        ));
        $this->fakeStripeSubscription(status: 'canceled', currentPeriodEnd: 6_000);

        $service->handleWebhook($this->invoiceEvent(
            id: 'evt_invoice_zero_amount',
            type: 'invoice.paid',
            created: 1_000,
            invoiceId: 'in_zero_amount',
            amountPaid: 0,
        ));
        $service->handleWebhook($this->invoiceEvent(
            id: 'evt_invoice_incomplete',
            type: 'invoice.paid',
            created: 1_100,
            invoiceId: 'in_incomplete',
            amountPaid: 999,
            paid: false,
            status: 'open',
        ));

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertSame(
            0,
            RevenueEvent::whereIn('stripe_invoice_id', ['in_zero_amount', 'in_incomplete'])->count(),
        );
    }

    public function test_legacy_invoice_revenue_is_not_counted_again(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);
        RevenueEvent::create([
            'category' => 'subscription_premium',
            'gross_usd' => 9.99,
            'platform_usd' => 9.99,
            'user_id' => $user->id,
            'stripe_event_id' => 'evt_legacy_invoice_original',
            'stripe_object_id' => 'in_legacy_invoice',
            'meta' => ['subscription' => 'sub_invoice_ordering'],
        ]);
        $this->fakeStripeSubscription(status: 'active', currentPeriodEnd: 6_000);

        $service->handleWebhook($this->invoiceEvent(
            id: 'evt_legacy_invoice_repeat',
            type: 'invoice.paid',
            created: 2_000,
            invoiceId: 'in_legacy_invoice',
        ));

        $this->assertSame('past_due', $subscription->fresh()->status);
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertSame(1, RevenueEvent::where('stripe_object_id', 'in_legacy_invoice')->count());
        $this->assertSame(0, RevenueEvent::where('stripe_event_id', 'evt_legacy_invoice_repeat')->count());
    }

    public function test_invoice_id_migration_is_nullable_and_reversible(): void
    {
        $legacy = RevenueEvent::create([
            'category' => 'other',
            'meta' => ['test' => 'legacy-null-invoice-id'],
        ]);
        $this->assertTrue(Schema::hasColumn('revenue_events', 'stripe_invoice_id'));
        $this->assertNull($legacy->stripe_invoice_id);

        $migration = require database_path(
            'migrations/2026_07_20_170000_add_stripe_invoice_id_to_revenue_events.php',
        );

        try {
            $migration->down();
            $this->assertFalse(Schema::hasColumn('revenue_events', 'stripe_invoice_id'));
        } finally {
            if (! Schema::hasColumn('revenue_events', 'stripe_invoice_id')) {
                $migration->up();
            }
        }

        $this->assertTrue(Schema::hasColumn('revenue_events', 'stripe_invoice_id'));
        $this->assertNull($legacy->fresh()->stripe_invoice_id);
    }

    public function test_invoice_payment_aliases_do_not_currently_mutate_subscriptions(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);
        $httpClient = $this->fakeStripeSubscription(status: 'active', currentPeriodEnd: 9_000);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_subscription_baseline',
            type: 'customer.subscription.updated',
            created: 2_000,
            status: 'active',
            cancelAtPeriodEnd: true,
            currentPeriodEnd: 6_000,
        ));

        foreach (['invoice.payment_succeeded', 'invoice.payment_failed'] as $index => $type) {
            $service->handleWebhook($this->invoiceEvent(
                id: "evt_invoice_alias_{$index}",
                type: $type,
                created: 1_000 + $index,
            ));
        }

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertSame(6_000, $subscription->current_period_end?->getTimestamp());
        $this->assertSame(2_000, $subscription->stripe_last_event_created);
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $this->assertSame(0, $httpClient->requestCount);
        $this->assertSame(
            0,
            RevenueEvent::whereIn('stripe_event_id', [
                'evt_invoice_alias_0',
                'evt_invoice_alias_1',
            ])->count(),
        );
    }

    private function fakeStripeSubscription(
        string $status,
        int $currentPeriodEnd,
        string $stripeSubscriptionId = 'sub_invoice_ordering',
    ): StripeInvoiceOrderingHttpClient {
        Config::set('services.stripe.secret', 'sk_test_invoice_ordering');
        // El plan facturado se deriva del price real del objeto vivo, así que el
        // doble debe exponer sus items igual que Stripe.
        PlatformSettings::set('subs.premium_price_id', 'price_premium_invoice_ordering');

        $client = new StripeInvoiceOrderingHttpClient([
            'id' => $stripeSubscriptionId,
            'object' => 'subscription',
            'status' => $status,
            'customer' => self::CUSTOMER_ID,
            'current_period_end' => $currentPeriodEnd,
            'cancel_at_period_end' => $status !== 'active',
            'metadata' => [],
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_invoice_ordering',
                    'object' => 'subscription_item',
                    'price' => ['id' => 'price_premium_invoice_ordering', 'object' => 'price'],
                ]],
            ],
        ]);
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    private function subscriptionEvent(
        string $id,
        string $type,
        int $created,
        string $status,
        bool $cancelAtPeriodEnd = false,
        int $currentPeriodEnd = 3_000,
        string $stripeSubscriptionId = 'sub_invoice_ordering',
    ): Event {
        return Event::constructFrom([
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'created' => $created,
            'data' => [
                'object' => [
                    'id' => $stripeSubscriptionId,
                    'object' => 'subscription',
                    'status' => $status,
                    'cancel_at_period_end' => $cancelAtPeriodEnd,
                    'current_period_end' => $currentPeriodEnd,
                ],
            ],
        ]);
    }

    private function invoiceEvent(
        string $id,
        string $type,
        int $created,
        string $stripeSubscriptionId = 'sub_invoice_ordering',
        ?string $invoiceId = null,
        int $amountPaid = 999,
        bool $paid = true,
        string $status = 'paid',
    ): Event {
        return Event::constructFrom($this->invoiceEventPayload(
            $id,
            $type,
            $created,
            $stripeSubscriptionId,
            $invoiceId,
            $amountPaid,
            $paid,
            $status,
        ));
    }

    private function invoiceEventPayload(
        string $id,
        string $type,
        int $created,
        string $stripeSubscriptionId = 'sub_invoice_ordering',
        ?string $invoiceId = null,
        int $amountPaid = 999,
        bool $paid = true,
        string $status = 'paid',
    ): array {
        $invoiceId ??= "in_{$id}";

        return [
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'created' => $created,
            'data' => [
                'object' => [
                    'id' => $invoiceId,
                    'object' => 'invoice',
                    'customer' => self::CUSTOMER_ID,
                    'subscription' => $stripeSubscriptionId,
                    'amount_paid' => $amountPaid,
                    'paid' => $paid,
                    'status' => $status,
                    'payment_intent' => "pi_{$id}",
                    'charge' => "ch_{$id}",
                ],
            ],
        ];
    }

    /** @return array{User, Subscription} */
    private function subscriptionFixture(string $stripeSubscriptionId = 'sub_invoice_ordering'): array
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'stripe_subscription_id' => $stripeSubscriptionId,
            'status' => 'past_due',
        ]);

        return [$user, $subscription];
    }
}

final class StripeInvoiceOrderingHttpClient implements ClientInterface
{
    public int $requestCount = 0;

    public function __construct(private readonly array $subscription) {}

    public function request(
        $method,
        $absUrl,
        $headers,
        $params,
        $hasFile,
        $apiMode = 'v1',
        $maxNetworkRetries = null,
    ): array {
        $this->requestCount++;

        return [
            json_encode($this->subscription, JSON_THROW_ON_ERROR),
            200,
            [],
        ];
    }
}
