<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * Compras/upgrades/downgrades de suscripción.
 *
 * FUENTE CANÓNICA: la decisión usa Entitlements::plan()/activePlan() (solo filas
 * Subscription vigentes), no users.subscription_tier. El upgrade Premium → Plus se
 * VINCULA a una fila concreta (Subscription::scopeUpgradablePremium) que se pasa a
 * StripeService; un fallo de upgrade responde 409/502 y NUNCA cae a checkout.
 *
 * Mocks ESTRICTOS de StripeService (once()/never()/args exactos incluida la
 * Subscription concreta) + reloj congelado. Suite hermética: sin red a Stripe.
 */
class BillingPlanChangeTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::create(2026, 7, 30, 12, 0, 0, 'UTC');
        Carbon::setTestNow($this->now);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sub(User $user, string $plan, array $overrides = []): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $user->id,
            'plan' => $plan,
            'status' => 'active',
            'current_period_end' => $this->now->copy()->addMonth(),
            'stripe_subscription_id' => 'sub_'.bin2hex(random_bytes(6)),
        ], $overrides));
    }

    /** Matcher: la Subscription concreta (por id) pasada al servicio. */
    private function exactRow(int $id)
    {
        return Mockery::on(fn ($s) => $s instanceof Subscription && $s->id === $id);
    }

    // ═══════════════ Upgrade: éxito, false, excepción ═══════════════

    public function test_upgrade_premium_to_plus_calls_upgrade_once_and_never_checkout(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $row = $this->sub($user, 'premium');

        $this->mock(StripeService::class, function ($m) use ($user, $row) {
            $m->shouldReceive('checkoutSubscription')->never();
            $m->shouldReceive('upgradeSubscriptionPlan')->once()
                ->with(Mockery::type(User::class), $this->exactRow($row->id), 'premium_plus')
                ->andReturn(true);
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])
            ->assertOk()
            ->assertJsonPath('upgraded', true)
            ->assertJsonPath('plan', 'premium_plus');
    }

    public function test_upgrade_returning_false_responds_502_and_never_checkout(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium');

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('checkoutSubscription')->never();
            $m->shouldReceive('upgradeSubscriptionPlan')->once()->andReturn(false);
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])
            ->assertStatus(502)
            ->assertJsonPath('code', 'subscription_upgrade_failed');
    }

    public function test_upgrade_throwing_responds_502_without_leaking_and_never_checkout(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium');
        $secret = 'sk_live_super_secret_internal_detail';

        $this->mock(StripeService::class, function ($m) use ($secret) {
            $m->shouldReceive('checkoutSubscription')->never();
            $m->shouldReceive('upgradeSubscriptionPlan')->once()
                ->andThrow(new \RuntimeException($secret));
        });

        Sanctum::actingAs($user);
        $response = $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])
            ->assertStatus(502)
            ->assertJsonPath('code', 'subscription_upgrade_failed');

        $this->assertStringNotContainsString($secret, $response->getContent());
    }

    // ═══════════════ Sin fila upgradable → 409 (nunca checkout) ═══════════════

    public function test_no_upgradable_subscription_responds_409_and_no_stripe(): void
    {
        // Premium canónico por el tier NO cuenta: sin Subscription válida → free →
        // ni siquiera entra al upgrade. Para forzar la rama premium sin fila
        // upgradable usamos una Premium válida SIN stripe_subscription_id.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium', ['stripe_subscription_id' => null]);

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->never();
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])
            ->assertStatus(409)
            ->assertJsonPath('code', 'subscription_upgrade_unavailable');
    }

    public function test_premium_with_empty_stripe_id_responds_409(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium', ['stripe_subscription_id' => '']);

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->never();
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])
            ->assertStatus(409)
            ->assertJsonPath('code', 'subscription_upgrade_unavailable');
    }

    // ═══════════════ Filas divergentes: se pasa la fila exacta correcta ═══════════════

    public function test_upgrade_binds_valid_row_when_newer_expired_exists(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $valid = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_valid', 'current_period_end' => $this->now->copy()->addDays(20)]);
        $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_expired', 'current_period_end' => $this->now->copy()->subDay()]);

        $this->mock(StripeService::class, function ($m) use ($valid) {
            $m->shouldReceive('checkoutSubscription')->never();
            $m->shouldReceive('upgradeSubscriptionPlan')->once()
                ->with(Mockery::type(User::class), $this->exactRow($valid->id), 'premium_plus')
                ->andReturn(true);
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])->assertOk();
    }

    public function test_upgrade_binds_valid_row_when_newer_null_period_exists(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $valid = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_valid']);
        $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_null', 'current_period_end' => null]);

        $this->mock(StripeService::class, function ($m) use ($valid) {
            $m->shouldReceive('checkoutSubscription')->never();
            $m->shouldReceive('upgradeSubscriptionPlan')->once()
                ->with(Mockery::type(User::class), $this->exactRow($valid->id), 'premium_plus')
                ->andReturn(true);
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])->assertOk();
    }

    public function test_upgrade_selects_furthest_period_of_two_valid_rows(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_near', 'current_period_end' => $this->now->copy()->addDays(10)]);
        $far = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_far', 'current_period_end' => $this->now->copy()->addDays(40)]);

        $this->mock(StripeService::class, function ($m) use ($far) {
            $m->shouldReceive('checkoutSubscription')->never();
            $m->shouldReceive('upgradeSubscriptionPlan')->once()
                ->with(Mockery::type(User::class), $this->exactRow($far->id), 'premium_plus')
                ->andReturn(true);
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])->assertOk();
    }

    // ═══════════════ Compra normal: checkout once, upgrade never ═══════════════

    public function test_normal_purchase_free_to_premium_calls_checkout_once(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->once()
                ->with(Mockery::type(User::class), 'premium', Mockery::type('string'), Mockery::type('string'))
                ->andReturn('https://stripe.test/checkout');
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])
            ->assertOk()
            ->assertJsonPath('url', 'https://stripe.test/checkout');
    }

    public function test_normal_purchase_free_to_plus_calls_checkout_once(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->once()
                ->with(Mockery::type(User::class), 'premium_plus', Mockery::type('string'), Mockery::type('string'))
                ->andReturn('https://stripe.test/checkout');
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])->assertOk();
    }

    // ═══════════════ Regresiones: tier stale/vencida/cancelada/NULL → free → compra ═══════════════

    public function test_stale_premium_plus_tier_without_subscription_allows_checkout(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->once()
                ->with(Mockery::type(User::class), 'premium_plus', Mockery::type('string'), Mockery::type('string'))
                ->andReturn('https://stripe.test/checkout');
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])->assertOk();
    }

    public function test_expired_subscription_allows_repurchase(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium']);
        $this->sub($user, 'premium', ['current_period_end' => $this->now->copy()->subDay()]);

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->once()
                ->with(Mockery::type(User::class), 'premium', Mockery::type('string'), Mockery::type('string'))
                ->andReturn('https://stripe.test/checkout');
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])->assertOk();
    }

    public function test_canceled_subscription_does_not_revive_by_tier(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->sub($user, 'premium_plus', ['status' => 'canceled']);

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->once()
                ->with(Mockery::type(User::class), 'premium_plus', Mockery::type('string'), Mockery::type('string'))
                ->andReturn('https://stripe.test/checkout');
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])->assertOk();
    }

    // ═══════════════ Duplicado / downgrade: ningún método de Stripe ═══════════════

    public function test_duplicate_active_plan_blocks_without_stripe(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium');

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->never();
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ya tienes este plan activo.');
    }

    public function test_downgrade_plus_to_premium_blocks_without_stripe(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium_plus');

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->never();
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($msg) => str_contains((string) $msg, 'Premium Plus'));
    }

    // ═══════════════ Una sola resolución: Plus válida prevalece; rango correcto ═══════════════

    public function test_valid_plus_prevails_over_premium_and_blocks_duplicate(): void
    {
        // Premium válida + Premium Plus válida coexisten: la canónica es Plus. No se
        // busca otra Premium ni se llama upgrade/checkout.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium');
        $this->sub($user, 'premium_plus');

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->never();
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ya tienes este plan activo.');
    }

    public function test_valid_plus_prevails_over_premium_and_blocks_downgrade(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium');
        $this->sub($user, 'premium_plus');

        $this->mock(StripeService::class, function ($m) {
            $m->shouldReceive('upgradeSubscriptionPlan')->never();
            $m->shouldReceive('checkoutSubscription')->never();
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium', 'accept_recurring' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($msg) => str_contains((string) $msg, 'Premium Plus'));
    }

    public function test_expired_plus_leaves_premium_as_canonical_for_upgrade(): void
    {
        // Premium Plus VENCIDA + Premium válida: la canónica es Premium; esa fila
        // exacta es la que llega al servicio.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium_plus', ['stripe_subscription_id' => 'sub_plus_exp', 'current_period_end' => $this->now->copy()->subDay()]);
        $premium = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_premium']);

        $this->mock(StripeService::class, function ($m) use ($premium) {
            $m->shouldReceive('checkoutSubscription')->never();
            $m->shouldReceive('upgradeSubscriptionPlan')->once()
                ->with(Mockery::type(User::class), $this->exactRow($premium->id), 'premium_plus')
                ->andReturn(true);
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])->assertOk();
    }

    public function test_null_period_plus_leaves_premium_as_canonical_for_upgrade(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium_plus', ['stripe_subscription_id' => 'sub_plus_null', 'current_period_end' => null]);
        $premium = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_premium']);

        $this->mock(StripeService::class, function ($m) use ($premium) {
            $m->shouldReceive('checkoutSubscription')->never();
            $m->shouldReceive('upgradeSubscriptionPlan')->once()
                ->with(Mockery::type(User::class), $this->exactRow($premium->id), 'premium_plus')
                ->andReturn(true);
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])->assertOk();
    }

    public function test_unknown_plan_excluded_premium_is_canonical_for_upgrade(): void
    {
        // Un plan desconocido, aun con fechas válidas, queda fuera de canonicalActive:
        // la canónica es la Premium, que es la fila que se actualiza.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'gold', ['stripe_subscription_id' => 'sub_gold']);
        $premium = $this->sub($user, 'premium', ['stripe_subscription_id' => 'sub_premium']);

        $this->mock(StripeService::class, function ($m) use ($premium) {
            $m->shouldReceive('checkoutSubscription')->never();
            $m->shouldReceive('upgradeSubscriptionPlan')->once()
                ->with(Mockery::type(User::class), $this->exactRow($premium->id), 'premium_plus')
                ->andReturn(true);
        });

        Sanctum::actingAs($user);
        $this->postJson('/api/billing/checkout', ['plan' => 'premium_plus', 'accept_recurring' => true])->assertOk();
    }
}
