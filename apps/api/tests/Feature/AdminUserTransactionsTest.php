<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\CoinPackage;
use App\Models\RevenueEvent;
use App\Models\StripeCoinPurchase;
use App\Models\StripePaymentReversal;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminUserTransactionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('scout.driver', null);
        foreach (PlatformSettings::DEFAULTS as $key => $value) {
            PlatformSettings::set($key, $value);
        }
        foreach (['reader', 'moderator', 'admin', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_an_admin_sees_the_payments_subscriptions_and_coin_movements_of_a_user(): void
    {
        $reader = User::factory()->create(['name' => 'Lectora QA']);
        $package = CoinPackage::create(['name' => 'Cofre', 'coins' => 500, 'bonus_coins' => 50, 'price_usd' => 4.99, 'is_active' => true]);
        [$book, $chapter] = $this->bookWithChapter();
        $wallets = app(WalletService::class);

        StripeCoinPurchase::create([
            'stripe_checkout_session_id' => 'cs_test_paid',
            'stripe_payment_intent_id' => 'pi_test_paid',
            'stripe_charge_id' => 'ch_test_paid',
            'user_id' => $reader->id,
            'coin_package_id' => $package->id,
            'original_coin_package_id' => $package->id,
            'original_amount_cents' => 499,
            'currency' => 'usd',
            'base_coins' => 500,
            'bonus_coins' => 50,
            'total_coins' => 550,
            'status' => StripeCoinPurchase::STATUS_CONFIRMED,
            'safe_meta' => ['package_name' => 'Cofre'],
        ]);
        StripeCoinPurchase::create([
            'stripe_checkout_session_id' => 'cs_test_abandoned',
            'user_id' => $reader->id,
            'coin_package_id' => $package->id,
            'original_coin_package_id' => $package->id,
            'original_amount_cents' => 499,
            'currency' => 'usd',
            'base_coins' => 500,
            'bonus_coins' => 50,
            'total_coins' => 550,
            'status' => StripeCoinPurchase::STATUS_PENDING_PAYMENT,
            'safe_meta' => ['package_name' => 'Cofre'],
        ]);
        RevenueEvent::create([
            'category' => 'subscription_plus',
            'gross_usd' => 9.99,
            'platform_usd' => 9.99,
            'user_id' => $reader->id,
            'stripe_invoice_id' => 'in_test_plus',
            'stripe_object_id' => 'in_test_plus',
            'meta' => ['subscription' => 'sub_test_plus', 'plan' => 'premium_plus'],
        ]);
        RevenueEvent::create([
            'category' => 'subscription_plus',
            'gross_usd' => 0,
            'user_id' => $reader->id,
            'stripe_object_id' => 'cs_test_sub',
            'meta' => ['note' => 'checkout completado; importe en invoice.paid'],
        ]);
        Subscription::create([
            'user_id' => $reader->id,
            'plan' => 'premium_plus',
            'stripe_subscription_id' => 'sub_test_plus',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);
        StripePaymentReversal::create([
            'kind' => StripePaymentReversal::KIND_REFUND,
            'stripe_object_id' => 're_test_1',
            'stripe_charge_id' => 'ch_test_paid',
            'user_id' => $reader->id,
            'provider_amount_cents' => 499,
            'original_amount_cents' => 499,
            'applied_amount_cents' => 499,
            'applied_fraction' => 1,
            'applied_coins' => 550,
            'status' => 'applied',
        ]);

        $wallets->move($reader->id, 'premium', 550, 'purchase', 'stripe:cs_test_paid', ['package_id' => $package->id]);
        $wallets->move($reader->id, 'premium', -10, 'unlock', 'unlock-qa:p', ['book_id' => $book->id, 'chapters' => [$chapter->id]]);
        $wallets->move($reader->id, 'reward', 50, 'admin_adjust', 'gift-qa', ['admin_id' => 1, 'reason' => 'Compensación por soporte']);

        $admin = $this->actingAsRole('admin');

        $response = $this->getJson("/api/admin/users/{$reader->id}/transactions")
            ->assertOk()
            ->assertJsonPath('user.name', 'Lectora QA')
            ->assertJsonPath('summary.premium_balance', 540)
            ->assertJsonPath('summary.reward_balance', 50)
            ->assertJsonPath('summary.plan', 'premium_plus')
            ->assertJsonPath('summary.plan_label', 'Premium Plus')
            ->assertJsonPath('summary.coin_purchases.count', 1)
            ->assertJsonPath('summary.coin_purchases.usd', 4.99)
            ->assertJsonPath('summary.coin_purchases.coins', 550)
            ->assertJsonPath('summary.subscription_payments.count', 1)
            ->assertJsonPath('summary.subscription_payments.usd', 9.99)
            ->assertJsonPath('summary.reversals', 1)
            ->assertJsonPath('subscriptions.0.plan_label', 'Premium Plus')
            ->assertJsonPath('subscriptions.0.status_label', 'Activa')
            ->assertJsonPath('subscriptions.0.reference', 'sub_test_plus')
            ->assertJsonPath('reversals.0.kind_label', 'Reembolso')
            ->assertJsonPath('reversals.0.coins_removed', 550)
            ->assertJsonPath('movements.total', 3)
            ->json();

        $payments = collect($response['payments']);
        $this->assertCount(3, $payments);
        $paid = $payments->firstWhere('id', 'coins-'.StripeCoinPurchase::where('status', 'confirmed')->value('id'));
        $this->assertTrue($paid['paid']);
        $this->assertSame('Pagado y acreditado', $paid['status_label']);
        $this->assertSame('CharCoins · Cofre', $paid['description']);
        $this->assertSame(550, $paid['coins']);
        $this->assertContains(['label' => 'Cobro', 'value' => 'ch_test_paid'], $paid['references']);
        $abandoned = $payments->firstWhere('id', 'coins-'.StripeCoinPurchase::where('status', 'pending_payment')->value('id'));
        $this->assertFalse($abandoned['paid']);
        $this->assertSame('Pago iniciado, sin completar', $abandoned['status_label']);
        $invoice = $payments->firstWhere('kind', 'subscription_invoice');
        $this->assertSame('Suscripción Premium Plus', $invoice['description']);
        $this->assertSame(9.99, $invoice['amount_usd']);
        $this->assertContains(['label' => 'Factura', 'value' => 'in_test_plus'], $invoice['references']);

        $movements = collect($response['movements']['data']);
        $this->assertSame('Motivo: Compensación por soporte', $movements->firstWhere('type', 'admin_adjust')['detail']);
        $this->assertSame('Libro de prueba · capítulo 1', $movements->firstWhere('type', 'unlock')['detail']);
        $this->assertSame('Paquete Cofre', $movements->firstWhere('type', 'purchase')['detail']);
        $this->assertSame('Compra de CharCoins', $movements->firstWhere('type', 'purchase')['type_label']);

        $this->assertSame(1, DB::table('admin_audit_logs')
            ->where('action', 'user.transactions_view')
            ->where('admin_id', $admin->id)
            ->where('entity_id', $reader->id)
            ->count());
    }

    public function test_coin_movements_are_paginated(): void
    {
        $reader = User::factory()->create();
        $wallets = app(WalletService::class);
        for ($i = 1; $i <= 30; $i++) {
            $wallets->move($reader->id, 'reward', 1, 'admin_adjust', "qa-move-{$i}");
        }
        $this->actingAsRole('super_admin');

        $this->getJson("/api/admin/users/{$reader->id}/transactions")
            ->assertOk()
            ->assertJsonCount(25, 'movements.data')
            ->assertJsonPath('movements.current_page', 1)
            ->assertJsonPath('movements.last_page', 2)
            ->assertJsonPath('movements.total', 30);

        $this->getJson("/api/admin/users/{$reader->id}/transactions?page=2")
            ->assertOk()
            ->assertJsonCount(5, 'movements.data')
            ->assertJsonPath('movements.data.4.balance_after', 1);
    }

    public function test_moderators_readers_and_guests_cannot_see_user_transactions(): void
    {
        $reader = User::factory()->create();

        $this->getJson("/api/admin/users/{$reader->id}/transactions")->assertUnauthorized();

        $this->actingAsRole('moderator');
        $this->getJson("/api/admin/users/{$reader->id}/transactions")->assertForbidden();

        $this->actingAsRole('reader');
        $this->getJson("/api/admin/users/{$reader->id}/transactions")->assertForbidden();

        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'user.transactions_view')->count());
    }

    private function bookWithChapter(): array
    {
        $creator = User::factory()->create(['creator_status' => 'approved']);
        $author = Author::create(['name' => 'Autora QA']);
        $book = Book::create([
            'title' => 'Libro de prueba',
            'description' => 'Libro para probar movimientos.',
            'author_id' => $author->id,
            'creator_id' => $creator->id,
            'access_type' => 'premium',
            'language' => 'es',
            'is_published' => true,
            'work_format' => 'serie',
        ]);
        $chapter = Chapter::create([
            'book_id' => $book->id,
            'number' => 1,
            'title' => 'Uno',
            'body' => 'Texto',
            'position' => 1,
            'is_published' => true,
            'coin_price' => 10,
        ]);

        return [$book, $chapter];
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
