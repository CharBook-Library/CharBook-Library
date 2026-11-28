<?php

namespace Tests\Feature;

use App\Models\RevenueEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Stripe\Event;
use Tests\TestCase;

class StripeWebhookOrderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_older_subscription_event_cannot_overwrite_a_newer_state(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan' => 'premium',
            'stripe_subscription_id' => 'sub_ordering_test',
            'status' => 'past_due',
        ]);

        $newer = $this->subscriptionEvent(
            id: 'evt_subscription_newer',
            type: 'customer.subscription.updated',
            created: 2_000,
            status: 'active',
        );
        $older = $this->subscriptionEvent(
            id: 'evt_subscription_older',
            type: 'customer.subscription.deleted',
            created: 1_000,
            status: 'canceled',
        );

        $service = app(StripeService::class);
        $service->handleWebhook($newer);
        $service->handleWebhook($older);

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $this->assertSame(
            'ignored_stale',
            RevenueEvent::where('stripe_event_id', $older->id)->firstOrFail()->meta['ordering'],
        );
    }

    public function test_new_cancellation_cannot_be_undone_by_an_older_active_event(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_cancel_new',
            type: 'customer.subscription.deleted',
            created: 2_000,
            status: 'canceled',
        ));
        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_active_old',
            type: 'customer.subscription.updated',
            created: 1_000,
            status: 'active',
        ));

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    public function test_newer_event_is_applied_after_an_older_event(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_active_old_first',
            type: 'customer.subscription.created',
            created: 1_000,
            status: 'active',
        ));
        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_cancel_new_second',
            type: 'customer.subscription.deleted',
            created: 2_000,
            status: 'canceled',
        ));

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertSame('free', $user->fresh()->subscription_tier);
        $this->assertSame(2_000, $subscription->fresh()->stripe_last_event_created);
    }

    public function test_repeated_event_id_remains_idempotent(): void
    {
        [, $subscription] = $this->subscriptionFixture();
        $event = $this->subscriptionEvent(
            id: 'evt_repeated',
            type: 'customer.subscription.updated',
            created: 1_500,
            status: 'active',
        );

        $service = app(StripeService::class);
        $service->handleWebhook($event);
        $service->handleWebhook($event);

        $this->assertSame(1, RevenueEvent::where('stripe_event_id', $event->id)->count());
        $this->assertSame('evt_repeated', $subscription->fresh()->stripe_last_event_id);
    }

    public function test_simulated_competing_events_always_finish_with_the_newest_state(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        foreach ([300, 100, 500, 200, 400] as $created) {
            $service->handleWebhook($this->subscriptionEvent(
                id: "evt_competing_{$created}",
                type: $created === 500 ? 'customer.subscription.deleted' : 'customer.subscription.updated',
                created: $created,
                status: $created === 500 ? 'canceled' : 'active',
            ));
        }

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertSame(500, $subscription->fresh()->stripe_last_event_created);
        $this->assertSame('free', $user->fresh()->subscription_tier);
    }

    public function test_existing_subscription_without_ordering_metadata_accepts_first_valid_event(): void
    {
        [$user, $subscription] = $this->subscriptionFixture();
        $this->assertNull($subscription->stripe_last_event_created);

        $event = $this->subscriptionEvent(
            id: 'evt_first_valid',
            type: 'customer.subscription.created',
            created: 750,
            status: 'active',
        );
        app(StripeService::class)->handleWebhook($event);

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame(750, $subscription->stripe_last_event_created);
        $this->assertSame('evt_first_valid', $subscription->stripe_last_event_id);
        $this->assertSame('premium', $user->fresh()->subscription_tier);
    }

    public function test_stale_webhook_returns_success_without_changing_subscription(): void
    {
        Config::set('services.stripe.webhook_secret', null);
        [$user, $subscription] = $this->subscriptionFixture();
        $service = app(StripeService::class);

        $service->handleWebhook($this->subscriptionEvent(
            id: 'evt_http_newer',
            type: 'customer.subscription.updated',
            created: 2_000,
            status: 'active',
            cancelAtPeriodEnd: true,
            currentPeriodEnd: 4_000,
        ));

        $response = $this->postJson('/api/webhooks/stripe', $this->subscriptionEventPayload(
            id: 'evt_http_stale',
            type: 'customer.subscription.deleted',
            created: 1_000,
            status: 'canceled',
            cancelAtPeriodEnd: false,
            currentPeriodEnd: 2_000,
        ));

        $response->assertOk()->assertJson(['received' => true]);
        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertSame(4_000, $subscription->current_period_end->getTimestamp());
        $this->assertSame('premium', $user->fresh()->subscription_tier);
        $this->assertSame(
            'ignored_stale',
            RevenueEvent::where('stripe_event_id', 'evt_http_stale')->firstOrFail()->meta['ordering'],
        );
    }

    public function test_same_timestamp_uses_fail_closed_tie_breaking(): void
    {
        $service = app(StripeService::class);

        $arrivalOrders = [
            'active_first' => [
                ['active', 'customer.subscription.updated'],
                ['canceled', 'customer.subscription.deleted'],
            ],
            'canceled_first' => [
                ['canceled', 'customer.subscription.deleted'],
                ['active', 'customer.subscription.updated'],
            ],
        ];

        foreach ($arrivalOrders as $case => $events) {
            $stripeSubscriptionId = "sub_same_time_{$case}";
            [$user, $subscription] = $this->subscriptionFixture($stripeSubscriptionId);

            foreach ($events as $index => [$status, $type]) {
                $service->handleWebhook($this->subscriptionEvent(
                    id: "evt_same_time_{$case}_{$index}",
                    type: $type,
                    created: 1_000,
                    status: $status,
                    stripeSubscriptionId: $stripeSubscriptionId,
                ));
            }

            $this->assertSame('canceled', $subscription->fresh()->status);
            $this->assertSame('free', $user->fresh()->subscription_tier);
        }
    }

    public function test_ordering_columns_are_nullable_and_migration_is_reversible(): void
    {
        $columns = [
            'stripe_last_event_created',
            'stripe_last_event_priority',
            'stripe_last_event_id',
        ];
        [, $subscription] = $this->subscriptionFixture('sub_nullable_ordering');

        foreach ($columns as $column) {
            $this->assertTrue(Schema::hasColumn('subscriptions', $column));
            $this->assertNull($subscription->{$column});
        }

        $migration = require database_path(
            'migrations/2026_07_20_160000_add_stripe_event_ordering_to_subscriptions.php',
        );

        try {
            $migration->down();

            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn('subscriptions', $column));
            }
        } finally {
            if (! Schema::hasColumn('subscriptions', $columns[0])) {
                $migration->up();
            }
        }

        $subscription->refresh();
        foreach ($columns as $column) {
            $this->assertTrue(Schema::hasColumn('subscriptions', $column));
            $this->assertNull($subscription->{$column});
        }
    }

    private function subscriptionEvent(
        string $id,
        string $type,
        int $created,
        string $status,
        bool $cancelAtPeriodEnd = false,
        int $currentPeriodEnd = 3_000,
        string $stripeSubscriptionId = 'sub_ordering_test',
    ): Event {
        return Event::constructFrom($this->subscriptionEventPayload(
            $id,
            $type,
            $created,
            $status,
            $cancelAtPeriodEnd,
            $currentPeriodEnd,
            $stripeSubscriptionId,
        ));
    }

    private function subscriptionEventPayload(
        string $id,
        string $type,
        int $created,
        string $status,
        bool $cancelAtPeriodEnd = false,
        int $currentPeriodEnd = 3_000,
        string $stripeSubscriptionId = 'sub_ordering_test',
    ): array {
        return [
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
        ];
    }

    /** @return array{User, Subscription} */
    private function subscriptionFixture(string $stripeSubscriptionId = 'sub_ordering_test'): array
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
