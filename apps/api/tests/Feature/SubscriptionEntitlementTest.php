<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\UnlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Contrato FAIL-CLOSED del entitlement de suscripción.
 *
 * Regla definitiva de activePlan(): una Subscription concede acceso ÚNICAMENTE si
 *   1. plan ∈ {premium, premium_plus};
 *   2. status canónico = active (Stripe normaliza active/trialing → active);
 *   3. current_period_end NO es NULL; y
 *   4. current_period_end > ahora (UTC), estricto.
 * Cualquier otra combinación → free/null (fecha NULL, == now, pasada, plan/status
 * desconocido, canceled, past_due, datos incompletos).
 *
 * `users.subscription_tier` es un caché DERIVADO y NUNCA concede por sí solo: no
 * puede revivir una suscripción vencida, cancelada o con fecha NULL. El grant
 * manual sin fila Subscription tampoco concede (deuda: entitlement manual
 * explícito y auditable, pendiente de diseño y migración propios).
 *
 * Reloj CONGELADO con Carbon::setTestNow para que la fecha de creación y la de
 * aserción no deriven entre sí.
 */
class SubscriptionEntitlementTest extends TestCase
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

    /** Crea una fila Subscription; por defecto válida (active, futura). */
    private function sub(User $user, string $plan, array $overrides = []): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $user->id,
            'plan' => $plan,
            'status' => 'active',
            'current_period_end' => $this->now->copy()->addMonth(),
        ], $overrides));
    }

    private function plan(User $user): ?string
    {
        return app(UnlockService::class)->activePlan($user->fresh());
    }

    // ═══════════════ Controles: suscripción real y vigente concede ═══════════════

    public function test_active_premium_subscription_grants_premium(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium');

        $this->assertSame('premium', $this->plan($user));
    }

    public function test_active_premium_plus_subscription_grants_premium_plus(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium_plus');

        $this->assertSame('premium_plus', $this->plan($user));
    }

    // ═══════════════ current_period_end NULL → inválido (regla nueva) ═══════════════

    public function test_null_period_end_premium_plus_with_stale_tier_is_free(): void
    {
        // (1) active + premium_plus + cpe NULL + subscription_tier=premium_plus → free.
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->sub($user, 'premium_plus', ['current_period_end' => null]);

        $this->assertNull($this->plan($user));
    }

    public function test_null_period_end_premium_is_free(): void
    {
        // (2) active + premium + cpe NULL → free.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium', ['current_period_end' => null]);

        $this->assertNull($this->plan($user));
    }

    public function test_only_active_rows_with_null_period_is_free(): void
    {
        // (11) varias filas active, todas con fecha NULL → free.
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->sub($user, 'premium', ['current_period_end' => null]);
        $this->sub($user, 'premium_plus', ['current_period_end' => null]);

        $this->assertNull($this->plan($user));
    }

    public function test_trialing_active_with_null_period_is_free(): void
    {
        // (9) trialing (ya normalizado a active) + cpe NULL → free.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium', ['current_period_end' => null]);

        $this->assertNull($this->plan($user));
    }

    // ═══════════════ Frontera temporal estricta ═══════════════

    public function test_period_end_exactly_now_is_free(): void
    {
        // (4) cpe == now → free (comparación estricta > now).
        $user = User::factory()->create(['subscription_tier' => 'premium']);
        $this->sub($user, 'premium', ['current_period_end' => $this->now->copy()]);

        $this->assertNull($this->plan($user));
    }

    public function test_period_end_one_second_after_now_grants(): void
    {
        // (5) cpe == now + 1s → activo.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium', ['current_period_end' => $this->now->copy()->addSecond()]);

        $this->assertSame('premium', $this->plan($user));
    }

    // ═══════════════ Plan / status no canónicos ═══════════════

    public function test_unknown_plan_with_future_period_is_free(): void
    {
        // (3) active + plan desconocido + fecha futura → free.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'gold');

        $this->assertNull($this->plan($user));
    }

    public function test_canceled_subscription_grants_nothing_despite_stale_tier(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->sub($user, 'premium_plus', ['status' => 'canceled']);

        $this->assertNull($this->plan($user));
    }

    public function test_past_due_subscription_grants_nothing_despite_stale_tier(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium']);
        $this->sub($user, 'premium', ['status' => 'past_due']);

        $this->assertNull($this->plan($user));
    }

    public function test_expired_subscription_grants_nothing_despite_stale_tier(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium']);
        $this->sub($user, 'premium', ['current_period_end' => $this->now->copy()->subDay()]);

        $this->assertNull($this->plan($user));
    }

    // ═══════════════ cancel_at_period_end: acceso hasta el fin del periodo ═══════════════

    public function test_cancel_at_period_end_with_future_period_still_grants(): void
    {
        // (6) active + cancel_at_period_end=true + fecha futura → activo hasta el fin.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium_plus', [
            'cancel_at_period_end' => true,
            'current_period_end' => $this->now->copy()->addMonth(),
        ]);

        $this->assertSame('premium_plus', $this->plan($user));
    }

    public function test_cancel_at_period_end_loses_access_when_clock_reaches_end(): void
    {
        // (7) al avanzar el reloj exactamente al final del periodo → free, aunque el
        // caché subscription_tier siga en premium_plus.
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $end = $this->now->copy()->addMonth();
        $this->sub($user, 'premium_plus', [
            'cancel_at_period_end' => true,
            'current_period_end' => $end,
        ]);

        $this->assertSame('premium_plus', $this->plan($user));

        Carbon::setTestNow($end); // reloj exactamente en current_period_end
        $this->assertNull($this->plan($user));
    }

    // ═══════════════ Trialing normalizado ═══════════════

    public function test_trialing_normalized_to_active_with_future_period_grants(): void
    {
        // (8) trialing → StripeService lo persiste como status='active' con la fecha
        // de fin de trial; futura → activo.
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium', ['current_period_end' => $this->now->copy()->addDays(7)]);

        $this->assertSame('premium', $this->plan($user));
    }

    // ═══════════════ Determinismo con múltiples filas (§5) ═══════════════

    public function test_highest_active_plan_wins_with_multiple_active_subscriptions(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'free']);
        $this->sub($user, 'premium');
        $this->sub($user, 'premium_plus');

        $this->assertSame('premium_plus', $this->plan($user));
    }

    public function test_valid_premium_and_null_plus_yields_premium(): void
    {
        // (10) premium válida + premium_plus active con fecha NULL → premium (la fila
        // plus con NULL es inválida y no asciende).
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->sub($user, 'premium');
        $this->sub($user, 'premium_plus', ['current_period_end' => null]);

        $this->assertSame('premium', $this->plan($user));
    }

    public function test_expired_plus_does_not_upgrade_active_premium(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->sub($user, 'premium');
        $this->sub($user, 'premium_plus', ['current_period_end' => $this->now->copy()->subDay()]);

        $this->assertSame('premium', $this->plan($user));
    }

    // ═══════════════ Grant manual sin fila / invitado ═══════════════

    public function test_manual_tier_without_subscription_is_free(): void
    {
        // (12) grant manual: subscription_tier=premium_plus, sin Subscription → free.
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->assertSame(0, Subscription::where('user_id', $user->id)->count());

        $this->assertNull($this->plan($user));
    }

    public function test_guest_has_no_plan(): void
    {
        $this->assertNull(app(UnlockService::class)->activePlan(null));
    }

    // ═══════════════ Los consumidores heredan el fail-closed ═══════════════

    public function test_entitlements_is_premium_plus_false_when_subscription_expired_despite_tier(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->sub($user, 'premium_plus', ['current_period_end' => $this->now->copy()->subDay()]);

        $this->assertFalse(Entitlements::isPremiumPlus($user->fresh()));
        $this->assertSame('free', Entitlements::plan($user->fresh()));
    }

    public function test_entitlements_read_no_locks_false_when_subscription_canceled_despite_tier(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium']);
        $this->sub($user, 'premium', ['status' => 'canceled']);

        $this->assertFalse(Entitlements::can($user->fresh(), 'read_no_locks'));
    }

    public function test_plus_feature_endpoint_denied_when_subscription_canceled_despite_tier(): void
    {
        $user = User::factory()->create(['subscription_tier' => 'premium_plus']);
        $this->sub($user, 'premium_plus', ['status' => 'canceled']);

        Sanctum::actingAs($user->fresh());
        $this->patchJson('/api/me/plus/voice', ['voice' => 'calida'])->assertForbidden();
    }
}
