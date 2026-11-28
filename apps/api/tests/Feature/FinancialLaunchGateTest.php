<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureLegalAccepted;
use App\Models\CreatorWallet;
use App\Models\Payout;
use App\Models\StripeCoinPurchase;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinancialLaunchGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.live_transactions_enabled' => false]);
    }

    public function test_checkout_is_unavailable_without_creating_a_stripe_purchase(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->withoutMiddleware(EnsureLegalAccepted::class);

        $this->postJson('/api/billing/checkout', [])
            ->assertStatus(503)
            ->assertJsonPath('code', 'financial_operations_disabled');

        $this->assertSame(0, StripeCoinPurchase::count());
    }

    public function test_creator_withdrawal_is_unavailable_without_debiting_the_wallet(): void
    {
        $creator = User::factory()->create();
        $wallet = CreatorWallet::create(['user_id' => $creator->id, 'available_coins' => 3000]);
        Sanctum::actingAs($creator);
        $this->withoutMiddleware(EnsureLegalAccepted::class);

        $this->postJson('/api/me/creator/payouts')
            ->assertStatus(503)
            ->assertJsonPath('code', 'financial_operations_disabled');

        $this->assertSame(0, Payout::count());
        $this->assertSame(3000, (int) $wallet->fresh()->available_coins);
    }

    public function test_financial_schedulers_do_not_run_while_the_gate_is_closed(): void
    {
        $month = now()->subMonthNoOverflow()->format('Y-m');

        $this->artisan('charbook:creator-fund', ['month' => $month])
            ->assertSuccessful()
            ->expectsOutput('Operaciones financieras desactivadas; no se liquidó el fondo de creadores.');
        $this->artisan('charbook:creator-payouts')
            ->assertSuccessful()
            ->expectsOutput('Operaciones financieras desactivadas; no se enviaron ni procesaron retiros.');
    }

    public function test_stripe_transfer_service_fails_closed_even_when_called_directly(): void
    {
        $this->expectException(\RuntimeException::class);

        app(StripeService::class)->processPayout(new Payout);
    }
}
