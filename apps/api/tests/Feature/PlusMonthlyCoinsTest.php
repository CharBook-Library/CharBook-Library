<?php

namespace Tests\Feature;

use App\Models\CoinTransaction;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Wallet;
use App\Services\PlatformSettings;
use App\Services\StripeService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Laravel\Sanctum\Sanctum;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class PlusMonthlyCoinsTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER_ID = 'cus_plus_monthly';

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_paid_plus_invoice_grants_the_monthly_reward_coins_once(): void
    {
        $user = $this->plusSubscriber();
        $service = app(StripeService::class);

        $service->handleWebhook($this->invoiceEvent('evt_plus_paid', 'in_plus_1', 1_767_225_600));
        $service->handleWebhook($this->invoiceEvent('evt_plus_paid_retry', 'in_plus_1', 1_767_225_700));

        $wallet = Wallet::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(30, (int) $wallet->reward_balance);
        $this->assertSame(0, (int) $wallet->premium_balance);
        $this->assertSame(1, CoinTransaction::where('user_id', $user->id)->where('type', 'plan_bonus')->count());
    }

    public function test_a_proration_invoice_does_not_grant_but_each_paid_period_does(): void
    {
        $user = $this->plusSubscriber();
        $service = app(StripeService::class);

        $service->handleWebhook($this->invoiceEvent('evt_plus_first', 'in_plus_first', 1_767_225_600, 'subscription_create'));
        $service->handleWebhook($this->invoiceEvent('evt_plus_proration', 'in_plus_proration', 1_767_312_000, 'subscription_update'));
        $this->assertSame(30, (int) Wallet::where('user_id', $user->id)->value('reward_balance'));

        $service->handleWebhook($this->invoiceEvent('evt_plus_next_month', 'in_plus_next', 1_769_904_000));
        $this->assertSame(60, (int) Wallet::where('user_id', $user->id)->value('reward_balance'));
    }

    public function test_two_periods_paid_in_the_same_calendar_month_get_two_gifts(): void
    {
        $user = $this->plusSubscriber();
        $service = app(StripeService::class);

        $service->handleWebhook($this->invoiceEvent('evt_plus_late_retry', 'in_plus_october', 1_762_128_000));
        $service->handleWebhook($this->invoiceEvent('evt_plus_on_time', 'in_plus_november', 1_764_288_000));

        $this->assertSame(60, (int) Wallet::where('user_id', $user->id)->value('reward_balance'));
        $this->assertSame(2, CoinTransaction::where('user_id', $user->id)->where('type', 'plan_bonus')->count());
    }

    public function test_a_refunded_plus_payment_takes_its_gift_back_once(): void
    {
        $user = $this->plusSubscriber();
        $service = app(StripeService::class);
        $service->handleWebhook($this->invoiceEvent('evt_plus_refunded', 'in_plus_refunded', 1_767_225_600));
        $this->assertSame(30, (int) Wallet::where('user_id', $user->id)->value('reward_balance'));

        $reverse = new \ReflectionMethod(StripeService::class, 'reversePlanBonus');
        $reverse->invoke($service, $user->id, 'in_plus_refunded', 'evt_refund_1', 'refund');
        $reverse->invoke($service, $user->id, 'in_plus_refunded', 'evt_refund_2', 'dispute');
        $reverse->invoke($service, $user->id, 'in_other_invoice', 'evt_refund_3', 'refund');

        $this->assertSame(0, (int) Wallet::where('user_id', $user->id)->value('reward_balance'));
        $this->assertSame(1, CoinTransaction::where('user_id', $user->id)->where('idempotency_key', 'plus_bonus_reversal:in_plus_refunded')->count());
    }

    public function test_premium_invoices_do_not_grant_coins(): void
    {
        $user = $this->plusSubscriber(plan: 'premium');
        app(StripeService::class)->handleWebhook($this->invoiceEvent('evt_premium_paid', 'in_premium_1', 1_767_225_600));

        $this->assertSame(0, CoinTransaction::where('user_id', $user->id)->where('type', 'plan_bonus')->count());
    }

    public function test_the_amount_comes_from_the_setting_and_zero_turns_it_off(): void
    {
        PlatformSettings::set('subs.plus_monthly_coins', 0);
        $user = $this->plusSubscriber();
        app(StripeService::class)->handleWebhook($this->invoiceEvent('evt_plus_off', 'in_plus_off', 1_767_225_600));

        $this->assertSame(0, CoinTransaction::where('user_id', $user->id)->where('type', 'plan_bonus')->count());
    }

    public function test_the_plan_bonus_does_not_use_up_the_daily_or_weekly_reward_caps(): void
    {
        $user = User::factory()->create();
        $wallets = app(WalletService::class);
        $wallets->move($user->id, 'reward', 30, WalletService::PLAN_BONUS_TYPE, 'plus_monthly:test');

        $this->assertSame(0, $wallets->rewardEarnedToday($user->id));
        $this->assertSame(0, $wallets->rewardEarnedThisWeek($user->id));
        $this->assertSame(1, $wallets->creditRewardCapped($user->id, 1, 'daily_login', 'daily:test'));
    }

    public function test_public_plans_endpoint_reports_prices_and_the_plus_gift(): void
    {
        PlatformSettings::set('subs.plus_monthly_coins', 25);

        $this->getJson('/api/plans')
            ->assertOk()
            ->assertJsonPath('data.premium_plus.monthly_reward_coins', 25)
            ->assertJsonPath('data.premium.price_usd', 4.99)
            ->assertJsonPath('data.premium_plus.price_usd', 9.99)
            ->assertJsonPath('data.interval', 'month');
    }

    public function test_the_setting_only_accepts_small_amounts(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        Sanctum::actingAs($admin);

        $this->putJson('/api/admin/monetization/settings', ['settings' => ['subs.plus_monthly_coins' => 500]])
            ->assertUnprocessable();
        $this->putJson('/api/admin/monetization/settings', ['settings' => ['subs.plus_monthly_coins' => 40]])
            ->assertOk();
        $this->assertSame(40, (int) PlatformSettings::get('subs.plus_monthly_coins'));
    }

    private function plusSubscriber(string $plan = 'premium_plus'): User
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        Subscription::create([
            'user_id' => $user->id,
            'plan' => $plan,
            'stripe_subscription_id' => 'sub_plus_monthly',
            'status' => 'active',
        ]);

        Config::set('services.stripe.secret', 'sk_test_plus_monthly');
        PlatformSettings::set('subs.premium_price_id', 'price_premium_monthly_test');
        PlatformSettings::set('subs.premium_plus_price_id', 'price_plus_monthly_test');
        ApiRequestor::setHttpClient(new PlusMonthlyHttpClient([
            'id' => 'sub_plus_monthly',
            'object' => 'subscription',
            'status' => 'active',
            'customer' => self::CUSTOMER_ID,
            'current_period_end' => 1_800_000_000,
            'cancel_at_period_end' => false,
            'metadata' => [],
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_plus_monthly',
                    'object' => 'subscription_item',
                    'price' => [
                        'id' => $plan === 'premium_plus' ? 'price_plus_monthly_test' : 'price_premium_monthly_test',
                        'object' => 'price',
                    ],
                ]],
            ],
        ]));

        return $user;
    }

    private function invoiceEvent(string $eventId, string $invoiceId, int $created, string $billingReason = 'subscription_cycle'): Event
    {
        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => $created,
            'data' => [
                'object' => [
                    'id' => $invoiceId,
                    'object' => 'invoice',
                    'customer' => self::CUSTOMER_ID,
                    'subscription' => 'sub_plus_monthly',
                    'amount_paid' => 999,
                    'billing_reason' => $billingReason,
                    'paid' => true,
                    'status' => 'paid',
                    'payment_intent' => "pi_{$eventId}",
                    'charge' => "ch_{$eventId}",
                ],
            ],
        ]);
    }
}

final class PlusMonthlyHttpClient implements ClientInterface
{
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
        return [json_encode($this->subscription, JSON_THROW_ON_ERROR), 200, []];
    }
}
